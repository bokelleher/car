<?php
/**
 * SMS Reminder integration via Twilio - Monthly reporting reminders
 *
 * SMS Reminder Schedule:
 * - 1st of month: Send reminder to ALL church reporters and admins
 * - 8th of month: Send reminder to DELINQUENT reporters and admins (those who haven't submitted)
 *
 * Reports are due by the 8th of each month for the previous month.
 * Example: February 8th deadline for January's report
 */

/**
 * Ensure a 'weekly' cron schedule exists (keeping for compatibility).
 */
function car_add_weekly_cron_schedule($schedules) {
    if (!isset($schedules['weekly'])) {
        $schedules['weekly'] = [
            'interval' => 7 * DAY_IN_SECONDS,
            'display'  => __('Once Weekly', 'church-attendance-reports'),
        ];
    }
    return $schedules;
}
add_filter('cron_schedules', 'car_add_weekly_cron_schedule');

/**
 * Add daily cron schedule for checking reminders.
 */
function car_add_daily_cron_schedule($schedules) {
    if (!isset($schedules['daily'])) {
        $schedules['daily'] = [
            'interval' => DAY_IN_SECONDS,
            'display'  => __('Once Daily', 'church-attendance-reports'),
        ];
    }
    return $schedules;
}
add_filter('cron_schedules', 'car_add_daily_cron_schedule');

// Schedule the daily event to check for reminder dates
function car_schedule_daily_reminder_check() {
    if (!wp_next_scheduled('car_daily_reminder_check')) {
        wp_schedule_event(time(), 'daily', 'car_daily_reminder_check');
    }
}
add_action('init', 'car_schedule_daily_reminder_check');

// Hook the daily check to our reminder logic
add_action('car_daily_reminder_check', 'car_check_and_send_reminders');

/**
 * Check date and send appropriate reminders.
 */
function car_check_and_send_reminders() {
    $current_day = (int) current_time('j'); // Day of month (1-31)

    if ($current_day === 1) {
        // 1st of month: Send reminder to ALL
        car_send_sms_reminders(['mode' => 'all']);
    } elseif ($current_day === 8) {
        // 8th of month: Send reminder to DELINQUENT only
        car_send_sms_reminders(['mode' => 'delinquent']);
    }
}

/**
 * Admin utility page to run reminder tests on-demand.
 */
function car_sms_reminders_admin_menu() {
    add_submenu_page(
        'edit.php?post_type=attendance_report',
        __('Attendance Reminders', 'church-attendance-reports'),
        __('Reminders', 'church-attendance-reports'),
        'manage_options',
        'car-attendance-reminders',
        'car_render_sms_reminders_admin_page'
    );
}
add_action('admin_menu', 'car_sms_reminders_admin_menu');

function car_render_sms_reminders_admin_page() {
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = '';
    $notice_class = 'notice notice-success';

    if (!empty($_POST['car_sms_action'])) {
        check_admin_referer('car_sms_reminders');

        $action = sanitize_text_field(wp_unslash($_POST['car_sms_action']));
        $test_phone = '';
        if (!empty($_POST['car_test_phone'])) {
            $test_phone = sanitize_text_field(wp_unslash($_POST['car_test_phone']));
        }

        if ($action === 'test_single') {
            if (empty($test_phone)) {
                $current = wp_get_current_user();
                $test_phone = get_user_meta($current->ID, 'mobile_phone', true);
            }
            if (empty($test_phone)) {
                $notice_class = 'notice notice-error';
                $notice = __('No test phone number provided (and your user profile has no Mobile Phone set).', 'church-attendance-reports');
            } else {
                $sent = car_twilio_send_sms($test_phone, __('Test message: SMS reminders are configured correctly for Church Attendance Reports.', 'church-attendance-reports'), true);
                if ($sent) {
                    $notice = sprintf(__('Test message sent to %s', 'church-attendance-reports'), esc_html($test_phone));
                } else {
                    $notice_class = 'notice notice-error';
                    $notice = sprintf(__('Failed to send test message to %s. Check Twilio credentials and error log.', 'church-attendance-reports'), esc_html($test_phone));
                }
            }
        }

        if ($action === 'run_all') {
            $report = car_send_sms_reminders(['mode' => 'all', 'return_report' => true]);
            $notice = sprintf(
                __('Ran reminder job (ALL mode). Churches processed: %d. Messages attempted: %d. Errors: %d. Skipped after repeated failures: %d.', 'church-attendance-reports'),
                (int)($report['churches'] ?? 0),
                (int)($report['attempted'] ?? 0),
                (int)($report['errors'] ?? 0),
                (int)($report['skipped'] ?? 0)
            );
            if (!empty($report['errors'])) {
                $notice_class = 'notice notice-warning';
            }
        }

        if ($action === 'run_delinquent') {
            $report = car_send_sms_reminders(['mode' => 'delinquent', 'return_report' => true]);
            $notice = sprintf(
                __('Ran reminder job (DELINQUENT mode). Churches processed: %d. Messages attempted: %d. Errors: %d. Skipped after repeated failures: %d.', 'church-attendance-reports'),
                (int)($report['churches'] ?? 0),
                (int)($report['attempted'] ?? 0),
                (int)($report['errors'] ?? 0),
                (int)($report['skipped'] ?? 0)
            );
            if (!empty($report['errors'])) {
                $notice_class = 'notice notice-warning';
            }
        }
    }

    echo '<div class="wrap">';
    echo '<h1>' . esc_html__('Attendance Reminders', 'church-attendance-reports') . '</h1>';
    echo '<p>' . esc_html__('Use these tools to test SMS reminders via Twilio and to run the reminder job on-demand.', 'church-attendance-reports') . '</p>';

    if (!empty($notice)) {
        echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($notice) . '</p></div>';
    }

    echo '<h2>' . esc_html__('Send a single test SMS', 'church-attendance-reports') . '</h2>';
    echo '<form method="post">';
    wp_nonce_field('car_sms_reminders');
    echo '<input type="hidden" name="car_sms_action" value="test_single" />';
    echo '<p><label for="car_test_phone">' . esc_html__('Test phone number (optional). If blank, uses your profile Mobile Phone.', 'church-attendance-reports') . '</label></p>';
    echo '<p><input type="text" class="regular-text" id="car_test_phone" name="car_test_phone" placeholder="+1XXXXXXXXXX" /></p>';
    submit_button(__('Send Test SMS', 'church-attendance-reports'));
    echo '</form>';

    echo '<hr />';
    echo '<h2>' . esc_html__('Run reminder job now', 'church-attendance-reports') . '</h2>';

    echo '<h3>' . esc_html__('Send to ALL users', 'church-attendance-reports') . '</h3>';
    echo '<p>' . esc_html__('This sends reminders to all church reporters and admins (simulates 1st of month).', 'church-attendance-reports') . '</p>';
    echo '<form method="post">';
    wp_nonce_field('car_sms_reminders');
    echo '<input type="hidden" name="car_sms_action" value="run_all" />';
    submit_button(__('Send to All', 'church-attendance-reports'), 'secondary');
    echo '</form>';

    echo '<h3>' . esc_html__('Send to DELINQUENT users only', 'church-attendance-reports') . '</h3>';
    echo '<p>' . esc_html__('This sends reminders only to churches missing the previous month report (simulates 8th of month).', 'church-attendance-reports') . '</p>';
    echo '<form method="post">';
    wp_nonce_field('car_sms_reminders');
    echo '<input type="hidden" name="car_sms_action" value="run_delinquent" />';
    submit_button(__('Send to Delinquent', 'church-attendance-reports'), 'secondary');
    echo '</form>';

    echo '</div>';
}

/**
 * Send SMS reminders via Twilio.
 *
 * @param array $opts Options:
 *   - 'mode': 'all' (send to everyone) or 'delinquent' (send only to missing reports)
 *   - 'return_report': bool, return stats
 */
function car_send_sms_reminders($opts = []) {
    $opts = is_array($opts) ? $opts : [];
    $mode = $opts['mode'] ?? 'all';
    $return_report = !empty($opts['return_report']);

    $report = [
        'churches'   => 0,
        'attempted'  => 0,
        'errors'     => 0,
        'skipped'    => 0,
        'error_list' => [],
    ];

    // Direct link to the reporting page
    $report_url = trailingslashit(site_url('/report-attendance/'));

    // Fetch all churches
    $churches = get_terms([
        'taxonomy'   => 'church',
        'hide_empty' => false,
    ]);
    if (is_wp_error($churches) || empty($churches)) {
        return $return_report ? $report : null;
    }

    // Determine which month we're checking for
    $previous_month      = date('Y-m', strtotime('-1 month', current_time('timestamp')));
    $previous_month_name = date('F', strtotime($previous_month . '-01'));
    $current_month_name  = date('F', current_time('timestamp'));

    foreach ($churches as $church) {
        $report['churches']++;
        $church_id = $church->term_id;

        // Check if report exists for previous month
        $report_query = new WP_Query([
            'post_type'      => 'attendance_report',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'meta_query'     => [
                [
                    'key'   => 'church',
                    'value' => $church_id,
                ],
                [
                    'key'   => 'report_month',
                    'value' => $previous_month,
                ],
            ],
        ]);

        $has_report = $report_query->have_posts();
        wp_reset_postdata();

        // In 'delinquent' mode, skip churches that have submitted
        if ($mode === 'delinquent' && $has_report) {
            continue;
        }

        // Retrieve reporter(s) for this church
        $reporters = get_users([
            'role'       => 'church_reporter',
            'meta_key'   => 'assigned_church',
            'meta_value' => $church_id,
            'fields'     => ['ID', 'display_name', 'user_login'],
        ]);

        // Retrieve admin(s) for this church (both church_admin and district_church_admin)
        $admins = get_users([
            'role__in'   => ['church_admin', 'district_church_admin'],
            'meta_key'   => 'assigned_church',
            'meta_value' => $church_id,
            'fields'     => ['ID', 'display_name', 'user_login'],
        ]);

        // Build recipient list - both reporters AND admins
        $recipients = [];

        foreach ($reporters as $user) {
            $phone = get_user_meta($user->ID, 'mobile_phone', true);
            if (!empty($phone)) {
                $recipients[$phone] = ['user' => $user, 'type' => 'reporter'];
            }
        }

        foreach ($admins as $user) {
            $phone = get_user_meta($user->ID, 'mobile_phone', true);
            if (!empty($phone)) {
                $recipients[$phone] = ['user' => $user, 'type' => 'admin'];
            }
        }

        // Skip if no recipients
        if (empty($recipients)) {
            continue;
        }

        // Prepare message based on mode
        if ($mode === 'delinquent') {
            // 8th of month - overdue message
            $body = sprintf(
                __('Reminder: Your %s attendance report is now overdue. Please submit at your earliest convenience: %s', 'church-attendance-reports'),
                $previous_month_name,
                $report_url
            );
        } else {
            // 1st of month - friendly reminder
            $body = sprintf(
                __('Reminder: Please submit your %s attendance report by %s 8th: %s', 'church-attendance-reports'),
                $previous_month_name,
                $current_month_name,
                $report_url
            );
        }

        // Send message to each recipient via Twilio
        foreach ($recipients as $phone => $info) {
            if (car_sms_is_blocked($phone)) {
                $report['skipped']++;
                continue;
            }
            $report['attempted']++;
            $sent = car_twilio_send_sms($phone, $body);
            if (!$sent) {
                $report['errors']++;
                $report['error_list'][] = [
                    'church' => $church->name,
                    'to'     => $phone,
                    'error'  => 'Twilio send failed (check error log)',
                ];
            }
        }
    }

    return $return_report ? $report : null;
}