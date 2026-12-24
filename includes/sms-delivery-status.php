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
 * clears the flag straight away. A later successful delivery clears it too, as
 * does the person texting START to opt back in.
 *
 * After CAR_SMS_MAX_FAILURES failures in a row the site stops texting a number.
 * The "Send Test SMS" tool still can, so a working number can be restored.
 *
 * Stored per number: [ 'code' => int, 'time' => int, 'fails' => [ id => time ] ].
 * Failures are kept by message id so that re-reading the log never double counts.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const CAR_SMS_FAILURES_OPTION = 'car_sms_failures';
const CAR_SMS_MAX_FAILURES    = 3;

/** Reduce a phone number to digits with country code (US assumed). */
function car_sms_phone_key( $phone ): string {
    $digits = preg_replace( '/\D/', '', (string) $phone );
    return strlen( $digits ) === 10 ? '1' . $digits : $digits;
}

/** The current failure record for a phone number, or null. */
function car_sms_get_failure( $phone ): ?array {
    $key = car_sms_phone_key( $phone );
    if ( $key === '' ) return null;
    $failures = get_option( CAR_SMS_FAILURES_OPTION, [] );
    return $failures[ $key ] ?? null;
}

/** True once a number has failed too many times in a row to keep texting it. */
function car_sms_is_blocked( $phone ): bool {
    $failure = car_sms_get_failure( $phone );
    return $failure && count( $failure['fails'] ?? [] ) >= CAR_SMS_MAX_FAILURES;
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
 * log. Opt-outs (21610) do, so they are left to the sync to avoid counting
 * them twice. Other refusals (bad credentials, rate limits) are not the number's fault.
 */
function car_sms_record_rejection( $phone, int $code ): void {
    $key = car_sms_phone_key( $phone );
    if ( $key === '' || ! in_array( $code, [ 21211, 21408, 21614 ], true ) ) return;
    $now      = time();
    $failures = get_option( CAR_SMS_FAILURES_OPTION, [] );
    $fails    = $failures[ $key ]['fails'] ?? [];
    $fails[ uniqid( 'rejected-' ) ] = $now;
    $failures[ $key ] = [ 'code' => $code, 'time' => $now, 'fails' => $fails ];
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
    $failed = []; // number => message id => [ time, code ]
    $good   = []; // number => time it was last known to work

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
            $time = (int) strtotime( $m['date_sent'] ?: $m['date_created'] );
            if ( $m['direction'] === 'inbound' ) {
                if ( preg_match( '/^\s*(START|UNSTOP|YES)\s*$/i', (string) $m['body'] ) ) {
                    $key          = car_sms_phone_key( $m['from'] );
                    $good[ $key ] = max( $good[ $key ] ?? 0, $time );
                }
                continue;
            }
            // Only final outcomes count; queued/sent messages are still undecided.
            $key = car_sms_phone_key( $m['to'] );
            if ( $m['status'] === 'delivered' ) {
                $good[ $key ] = max( $good[ $key ] ?? 0, $time );
            } elseif ( in_array( $m['status'], [ 'failed', 'undelivered' ], true ) ) {
                $failed[ $key ][ $m['sid'] ] = [ $time, (int) $m['error_code'] ];
            }
        }
        $url = empty( $body['next_page_uri'] ) ? '' : 'https://api.twilio.com' . $body['next_page_uri'];
    }

    $failures = get_option( CAR_SMS_FAILURES_OPTION, [] );
    foreach ( array_keys( $failed + $good + $failures ) as $key ) {
        $entry = $failures[ $key ] ?? [ 'code' => 0, 'time' => 0 ];
        $fails = $entry['fails'] ?? [];
        foreach ( $failed[ $key ] ?? [] as $id => [ $time, $code ] ) {
            $fails[ $id ] = $time;
            if ( $time >= $entry['time'] ) {
                $entry['time'] = $time;
                $entry['code'] = $code;
            }
        }
        // Only failures since the number last worked count.
        $fails = array_filter( $fails, fn( $time ) => $time > ( $good[ $key ] ?? 0 ) );
        if ( $fails ) {
            $failures[ $key ] = [ 'code' => $entry['code'], 'time' => $entry['time'], 'fails' => $fails ];
        } else {
            unset( $failures[ $key ] );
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
