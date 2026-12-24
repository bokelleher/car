<?php
/**
 * SMS delivery status
 *
 * Twilio accepts a message (HTTP 201) before the carrier has delivered it, so
 * car_twilio_send_sms() alone cannot tell whether a text arrived. This file
 * pulls the outcome from Twilio's message log every hour and remembers the
 * numbers whose most recent message failed. The User Roster shows them.
 *
 * Failures are keyed by phone number, not user, so correcting a user's number
 * clears the flag straight away. A later successful delivery clears it too.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const CAR_SMS_FAILURES_OPTION = 'car_sms_failures';

/** Reduce a phone number to digits with country code (US assumed). */
function car_sms_phone_key( $phone ): string {
    $digits = preg_replace( '/\D/', '', (string) $phone );
    return strlen( $digits ) === 10 ? '1' . $digits : $digits;
}

/** The current failure for a phone number, or null: [ 'code' => int, 'time' => int ]. */
function car_sms_get_failure( $phone ): ?array {
    $key = car_sms_phone_key( $phone );
    if ( $key === '' ) return null;
    $failures = get_option( CAR_SMS_FAILURES_OPTION, [] );
    return $failures[ $key ] ?? null;
}

/** Plain-language reason for a Twilio error code. */
function car_sms_failure_reason( int $code ): string {
    $reasons = [
        21211 => 'Invalid phone number',
        21408 => 'Country not enabled for texting',
        21610 => 'Opted out (replied STOP)',
        21614 => 'Not a mobile number',
        30003 => 'Phone unreachable or out of service',
        30004 => 'Message blocked',
        30005 => 'Unknown or inactive number',
        30006 => 'Landline or unreachable carrier',
        30007 => 'Filtered by carrier',
        30008 => 'Unknown carrier error',
    ];
    return $reasons[ $code ] ?? ( $code ? "Twilio error {$code}" : 'Not delivered' );
}

/**
 * Remember a number Twilio refused outright. These never reach the message
 * log. Other refusals (bad credentials, rate limits) are not the number's fault.
 */
function car_sms_record_rejection( $phone, int $code ): void {
    $key = car_sms_phone_key( $phone );
    if ( $key === '' || ! in_array( $code, [ 21211, 21408, 21610, 21614 ], true ) ) return;
    $failures         = get_option( CAR_SMS_FAILURES_OPTION, [] );
    $failures[ $key ] = [ 'code' => $code, 'time' => time() ];
    update_option( CAR_SMS_FAILURES_OPTION, $failures, false );
}

/**
 * Pull recent outcomes from Twilio and update the stored failures.
 * On any API error the stored failures are left untouched.
 */
function car_sms_sync_delivery_status( int $days = 60 ): bool {
    $sid   = get_option( 'twilio_account_sid' );
    $token = get_option( 'twilio_auth_token' );
    if ( empty( $sid ) || empty( $token ) ) return false;

    $url    = "https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json?PageSize=1000&DateSent%3E="
            . gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
    $latest = [];

    for ( $page = 0; $url && $page < 20; $page++ ) {
        $response = wp_remote_get( $url, [
            'headers' => [ 'Authorization' => 'Basic ' . base64_encode( "{$sid}:{$token}" ) ],
            'timeout' => 30,
        ] );
        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            error_log( 'CAR SMS delivery sync failed: ' . ( is_wp_error( $response )
                ? $response->get_error_message()
                : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) );
            return false;
        }
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        foreach ( $body['messages'] ?? [] as $m ) {
            // Only final outcomes count; queued/sent messages are still undecided.
            if ( strpos( $m['direction'], 'outbound' ) !== 0
                || ! in_array( $m['status'], [ 'delivered', 'failed', 'undelivered' ], true ) ) continue;
            $key  = car_sms_phone_key( $m['to'] );
            $time = (int) strtotime( $m['date_sent'] ?: $m['date_created'] );
            if ( ! isset( $latest[ $key ] ) || $time > $latest[ $key ]['time'] ) {
                $latest[ $key ] = [
                    'ok'   => $m['status'] === 'delivered',
                    'code' => (int) $m['error_code'],
                    'time' => $time,
                ];
            }
        }
        $url = empty( $body['next_page_uri'] ) ? '' : 'https://api.twilio.com' . $body['next_page_uri'];
    }

    $failures = get_option( CAR_SMS_FAILURES_OPTION, [] );
    foreach ( $latest as $key => $m ) {
        if ( isset( $failures[ $key ] ) && $failures[ $key ]['time'] > $m['time'] ) continue;
        if ( $m['ok'] ) {
            unset( $failures[ $key ] );
        } else {
            $failures[ $key ] = [ 'code' => $m['code'], 'time' => $m['time'] ];
        }
    }
    update_option( CAR_SMS_FAILURES_OPTION, $failures, false );
    return true;
}

add_action( 'car_sms_delivery_sync', function () { car_sms_sync_delivery_status(); } );

add_action( 'init', function () {
    if ( ! wp_next_scheduled( 'car_sms_delivery_sync' ) ) {
        wp_schedule_event( time(), 'hourly', 'car_sms_delivery_sync' );
    }
} );
