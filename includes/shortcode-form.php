<?php
// Attendance reporting form shortcode

/**
 * Render the attendance reporting form.
 *
 * This function now uses a month picker instead of a date picker. Users select
 * the month they are reporting for, and the system tracks when the report was
 * actually submitted separately.
 *
 * Key changes:
 * - Added report_month field (YYYY-MM format)
 * - Added date_reported field (when submitted)
 * - Reporters can select any past month (not future)
 * - Church admins can edit any past month's report
 * - Warning banner shows if previous month's report is missing (after 8th)
 *
 * @return string HTML markup for the form or an error message.
 */
function car_render_attendance_form() {
    // Require login.
    if (!is_user_logged_in()) {
        return '<p>You must be logged in to submit attendance.</p>';
    }

    $user_id   = get_current_user_id();
    $church_id = get_user_meta($user_id, 'assigned_church', true);
    if (!$church_id) {
        return '<p><strong>Error:</strong> No church assigned to your account.</p>';
    }

    // Determine if the current user is an administrator or church admin.
    $is_admin = current_user_can('church_admin') || current_user_can('administrator') || current_user_can('district_church_admin');

    // Begin output buffering.
    ob_start();

    $editing         = false;
    $existing_report = null;
    $current_month   = current_time('Y-m');
    
    // Fixed earliest selectable month
    $six_months_ago  = '2025-05';

    // Check if user has selected a month to edit
    $selected_month = isset($_GET['edit_month']) ? sanitize_text_field($_GET['edit_month']) : null;
    
    if ($selected_month) {
        // Load existing report for selected month
        $query = new WP_Query([
            'post_type'   => 'attendance_report',
            'post_status' => 'publish',
            'meta_query'  => [
                [
                    'key'   => 'church',
                    'value' => $church_id,
                ],
                [
                    'key'   => 'report_month',
                    'value' => $selected_month,
                ],
            ],
        ]);
        if ($query->have_posts()) {
            $editing         = true;
            $existing_report = $query->posts[0];
        }
    }
    
    // Get all existing report months for this church (to prevent duplicates)
    $existing_months = [];
    $existing_reports_query = new WP_Query([
        'post_type'      => 'attendance_report',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'meta_query'     => [
            [
                'key'   => 'church',
                'value' => $church_id,
            ],
        ],
    ]);
    
    if ($existing_reports_query->have_posts()) {
        foreach ($existing_reports_query->posts as $post) {
            $month = get_post_meta($post->ID, 'report_month', true);
            if ($month) {
                // If editing, don't include the current editing month in the blocked list
                if (!$editing || $month !== $selected_month) {
                    $existing_months[] = $month;
                }
            }
        }
    }
    wp_reset_postdata();
    
    // Find the best default month (most recent month without a report)
    $default_month = null;
    $months_since_cutoff = (int) ((strtotime(current_time('Y-m') . '-01') - strtotime('2025-05-01')) / (30.44 * 86400)) + 1;
    for ($i = 1; $i <= $months_since_cutoff; $i++) {
        $check_month = date('Y-m', strtotime("-{$i} month", current_time('timestamp')));
        if ($check_month < '2025-05') break;
        if (!in_array($check_month, $existing_months)) {
            $default_month = $check_month;
            break;
        }
    }
    
    // If all months have reports, default to previous month
    if (!$default_month) {
        $default_month = date('Y-m', strtotime('-1 month', current_time('timestamp')));
    }

    // Determine if the user should see a warning banner
    $show_warning = false;
    $warning_message = '';
    
    if (current_user_can('church_admin') || current_user_can('church_reporter') || current_user_can('district_church_admin')) {
        $current_day = (int) current_time('j'); // Day of month
        
        // Always check for previous month's report (the one that's due or overdue)
        $check_month = date('Y-m', strtotime('-1 month', current_time('timestamp')));
        $check_month_name = date('F Y', strtotime($check_month . '-01'));
        
        // Check if report exists for previous month
        $check_query = new WP_Query([
            'post_type'   => 'attendance_report',
            'post_status' => 'publish',
            'meta_query'  => [
                [
                    'key'   => 'church',
                    'value' => $church_id,
                ],
                [
                    'key'   => 'report_month',
                    'value' => $check_month,
                ],
            ],
        ]);
        
        if (!$check_query->have_posts()) {
            $show_warning = true;
            
            if ($current_day <= 7) {
                $warning_message = sprintf(
                    __('Your %s attendance report is due by the 8th. Please submit it as soon as possible.', 'church-attendance-reports'),
                    $check_month_name
                );
            } else {
                $warning_message = sprintf(
                    __('Your %s attendance report is past due. Please submit it immediately.', 'church-attendance-reports'),
                    $check_month_name
                );
            }
        }
        wp_reset_postdata();
    }

    // Get the most recent report to display
    $latest_query = new WP_Query([
        'post_type'      => 'attendance_report',
        'post_status'    => 'publish',
        'posts_per_page' => 1,
        'orderby'        => 'meta_value',
        'meta_key'       => 'report_month',
        'order'          => 'DESC',
        'meta_query'     => [
            [
                'key'   => 'church',
                'value' => $church_id,
            ],
        ],
    ]);
    $last_report_month = null;
    if ($latest_query->have_posts()) {
        $last_id           = $latest_query->posts[0]->ID;
        $last_report_month = get_post_meta($last_id, 'report_month', true);
    }
    wp_reset_postdata();

    // Build church name + friendly greeting.
    $church_name = '';
    if (!empty($church_id)) {
        $church_term = get_term((int) $church_id, 'church');
        if ($church_term && !is_wp_error($church_term)) {
            $church_name = $church_term->name;
        }
    }

    $current_user = wp_get_current_user();
    $first_name   = $current_user ? trim((string) $current_user->first_name) : '';
    $last_name    = $current_user ? trim((string) $current_user->last_name) : '';
    $full_name    = trim($first_name . ' ' . $last_name);
    if ($full_name === '') {
        $full_name = $current_user ? $current_user->display_name : '';
    }

    echo '<div class="car-dashboard-header">';
    echo '<h1 style="margin-top: 0;">' . esc_html($church_name ?: __('Report Attendance', 'church-attendance-reports')) . '</h1>';
    echo '<div style="margin-bottom: 15px;">';
    if ($full_name) {
        echo '<strong>' . sprintf(esc_html__('Hello %s!', 'church-attendance-reports'), esc_html($full_name)) . '</strong><br>';
    }
    echo esc_html__('Report attendance for your church.', 'church-attendance-reports') . '<br>';

    if (!empty($last_report_month)) {
        $last_ts = strtotime($last_report_month . '-01');
        $pretty  = $last_ts ? date_i18n('F Y', $last_ts) : $last_report_month;
        echo sprintf(
            esc_html__('Your last report was %s.', 'church-attendance-reports'),
            '<strong>' . esc_html($pretty) . '</strong>'
        );
    } else {
        echo esc_html__('Your church has not submitted a report yet.', 'church-attendance-reports');
    }
    echo '</div>';
    
    // Display status messages
    if (isset($_GET['report_status'])) {
        $status = sanitize_text_field($_GET['report_status']);
        
        if ($status === 'success') {
            echo '<div style="background-color: #d4edda; border-left: 4px solid #28a745; padding: 15px; margin-bottom: 15px;">';
            echo '<strong>✓ ' . esc_html__('Success!', 'church-attendance-reports') . '</strong> ';
            echo esc_html__('Your attendance report has been submitted.', 'church-attendance-reports');
            echo '</div>';
        } elseif ($status === 'updated') {
            echo '<div style="background-color: #d4edda; border-left: 4px solid #28a745; padding: 15px; margin-bottom: 15px;">';
            echo '<strong>✓ ' . esc_html__('Updated!', 'church-attendance-reports') . '</strong> ';
            echo esc_html__('Your attendance report has been updated.', 'church-attendance-reports');
            echo '</div>';
        } elseif ($status === 'invalid_month') {
            echo '<div style="background-color: #fee; border-left: 4px solid #dc3232; padding: 15px; margin-bottom: 15px;">';
            echo '<strong>' . esc_html__('Error:', 'church-attendance-reports') . '</strong> ';
            echo esc_html__('The selected month is not valid. Please select a month between May 2025 and the current month.', 'church-attendance-reports');
            echo '</div>';
        }
    }
    echo '</div>';

    // Display warning banner if needed
    if ($show_warning) {
        echo '<div style="background-color: #fffbe5; border-left: 4px solid #ffeb3b; padding: 15px; margin-bottom: 15px;">';
        echo '<strong>' . esc_html__('Reminder:', 'church-attendance-reports') . '</strong> ';
        echo esc_html($warning_message);
        echo '</div>';
    }

    ?>
    <form method="post" id="attendance-form">
        <input type="hidden" name="car_attendance_form_submitted" value="1">
        <?php wp_nonce_field('car_attendance_form', 'car_attendance_form_nonce'); ?>

        <?php if ($editing) : ?>
            <h3 style="margin-top: 0;"><?php echo esc_html__('Edit Attendance Report', 'church-attendance-reports'); ?></h3>
        <?php endif; ?>

        <label for="report_month" style="font-weight: bold; display: block; margin-bottom: 5px;">
            <?php esc_html_e('Report Month:', 'church-attendance-reports'); ?>
        </label>
        
        <select id="report_month"
                name="report_month"
                required
                style="padding: 8px; font-size: 1rem; border: 1px solid #ddd; border-radius: 4px; width: 100%; max-width: 300px; cursor: pointer;"
        >
            <?php
            // Generate months back to May 2025
            $selected_value = $editing ? get_post_meta($existing_report->ID, 'report_month', true) : $default_month;
            $months_to_show = (int) ((strtotime(current_time('Y-m') . '-01') - strtotime('2025-05-01')) / (30.44 * 86400)) + 1;
            
            for ($i = 1; $i <= $months_to_show; $i++) {
                $month_value = date('Y-m', strtotime("-{$i} month", current_time('timestamp')));
                if ($month_value < '2025-05') break;
                $month_timestamp = strtotime($month_value . '-01');
                $month_display = date_i18n('F Y', $month_timestamp);
                
                // Check if this month already has a report (and we're not editing it)
                $is_submitted = in_array($month_value, $existing_months);
                $is_selected = ($month_value === $selected_value);
                
                // Disable if already submitted (unless we're editing this specific month)
                $disabled = $is_submitted && !$is_selected ? 'disabled' : '';
                $style = $is_submitted && !$is_selected ? 'color: #999; font-style: italic;' : '';
                
                echo '<option value="' . esc_attr($month_value) . '" ' 
                    . ($is_selected ? 'selected' : '') . ' '
                    . $disabled . ' '
                    . 'style="' . esc_attr($style) . '">';
                
                if ($is_submitted && !$is_selected) {
                    echo esc_html($month_display) . ' ' . esc_html__('(Already submitted)', 'church-attendance-reports');
                } else {
                    echo esc_html($month_display);
                }
                
                echo '</option>';
            }
            ?>
        </select>
        
        <small style="color: #666; margin-top: 5px; display: block; margin-bottom: 20px;">
            <?php esc_html_e('Select the month you are reporting for (back to May 2025)', 'church-attendance-reports'); ?>
        </small>

        <table style="width: 100%; max-width: 600px; border-collapse: collapse;">
            <thead>
                <tr>
                    <td colspan="2" style="padding: 10px 12px 8px; font-weight: 700; color: #1a3a52; background-color: #e8f4f8; border-top: 2px solid #3aa6b9; border-bottom: 2px solid #3aa6b9; font-size: 12px; text-transform: uppercase; letter-spacing: 0.08em;">
                        <?php esc_html_e('Monthly Averages', 'church-attendance-reports'); ?>
                    </td>
                </tr>
                <tr style="background-color: #f5f5f5;">
                    <th style="padding: 8px 12px; text-align: center; border-bottom: 1px solid #ddd;"><?php esc_html_e('Category', 'church-attendance-reports'); ?></th>
                    <th style="padding: 8px 12px; text-align: center; border-bottom: 1px solid #ddd;"><?php esc_html_e('Month Average', 'church-attendance-reports'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php
                // Attendance average categories
                $categories = [
                    'in_person'    => __('Avg. In Person Worship', 'church-attendance-reports'),
                    'online'       => __('Avg. Online', 'church-attendance-reports'),
                    'discipleship' => __('Avg. Discipleship', 'church-attendance-reports'),
                    'acl'          => __('Care List', 'church-attendance-reports'),
                ];

                $totals = [];

                foreach ($categories as $key => $label) {
                    $meta_key = "attendance_{$key}";
                    $value    = '';
                    if ($editing) {
                        $value = get_post_meta($existing_report->ID, $meta_key, true);
                    }
                    $totals[$key] = $value !== '' ? intval($value) : 0;
                    echo '<tr>';
                    echo '<td>' . esc_html($label) . '</td>';
                    echo "<td><input type='number' name='attendance_{$key}' value='" . esc_attr($totals[$key]) . "' min='0' required class='attendance-field'></td>";
                    echo '</tr>';
                }
                ?>
                <tr>
                    <td colspan="2" style="padding: 10px 12px 8px; font-weight: 700; color: #1a3a52; background-color: #e8f4f8; border-top: 2px solid #3aa6b9; border-bottom: 2px solid #3aa6b9; font-size: 12px; text-transform: uppercase; letter-spacing: 0.08em;">
                        <?php esc_html_e('Monthly Counts', 'church-attendance-reports'); ?>
                    </td>
                </tr>
                <tr style="background-color: #f5f5f5;">
                    <th style="padding: 8px 12px; text-align: center; border-bottom: 1px solid #ddd;"><?php esc_html_e('Category', 'church-attendance-reports'); ?></th>
                    <th style="padding: 8px 12px; text-align: center; border-bottom: 1px solid #ddd;"><?php esc_html_e('Monthly Count', 'church-attendance-reports'); ?></th>
                </tr>
                <?php
                // Monthly count categories (raw totals, not averages — not included in attendance_total)
                $count_categories = [
                    'baptisms'    => __('Baptisms', 'church-attendance-reports'),
                    'salvations'  => __('Salvations', 'church-attendance-reports'),
                    'new_members' => __('New Members', 'church-attendance-reports'),
                ];

                foreach ($count_categories as $key => $label) {
                    $meta_key = "attendance_{$key}";
                    $value    = '';
                    if ($editing) {
                        $value = get_post_meta($existing_report->ID, $meta_key, true);
                    }
                    $totals[$key] = $value !== '' ? intval($value) : 0;
                    echo '<tr>';
                    echo '<td>' . esc_html($label) . '</td>';
                    echo "<td><input type='number' name='attendance_{$key}' value='" . esc_attr($totals[$key]) . "' min='0' required class='attendance-field'></td>";
                    echo '</tr>';
                }
                ?>
            </tbody>
        </table>

        <br>
        <button type="submit" class="button button-primary">
            <?php echo $editing ? esc_html__('Update Report', 'church-attendance-reports') : esc_html__('Submit Report', 'church-attendance-reports'); ?>
        </button>
    </form>

    <?php
    // Show version history if editing an existing report
    if ($editing) {
        $report_id      = $existing_report->ID;
        $report_month   = get_post_meta($report_id, 'report_month', true);
        $formatted_month = $report_month ? date_i18n('F Y', strtotime($report_month . '-01')) : esc_html__('Unknown Month', 'church-attendance-reports');

        $history = get_post_meta($report_id, 'version_history', true);
        if (!empty($history) && is_array($history)) {
            echo '<h3>' . sprintf(esc_html__('Version History for %s', 'church-attendance-reports'), $formatted_month) . '</h3>';
            echo '<table style="width: 100%; border-collapse: collapse;">';
            echo '<thead><tr style="background: #f5f5f5;">';
            echo '<th style="padding: 10px; text-align: left; border-bottom: 2px solid #ddd;">' . esc_html__('User', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: left; border-bottom: 2px solid #ddd;">' . esc_html__('Date', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd;">' . esc_html__('In-Person', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd;">' . esc_html__('Online', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd;">' . esc_html__('Discipleship', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd;">' . esc_html__('Care List', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd;">' . esc_html__('Baptisms', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd;">' . esc_html__('Salvations', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd;">' . esc_html__('New Members', 'church-attendance-reports') . '</th>';
            echo '<th style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd;">' . esc_html__('Total', 'church-attendance-reports') . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($history as $entry) {
                $timestamp    = $entry['timestamp'] ?? ($entry['date'] ?? '');
                $date_display = $timestamp ? date_i18n('M d, Y g:i A', strtotime($timestamp)) : esc_html__('Unknown date', 'church-attendance-reports');
                echo '<tr style="border-bottom: 1px solid #ddd;">';
                echo '<td style="padding: 10px;">' . esc_html($entry['user'] ?? esc_html__('Unknown', 'church-attendance-reports')) . '</td>';
                echo '<td style="padding: 10px;">' . esc_html($date_display) . '</td>';
                echo '<td style="padding: 10px; text-align: center;">' . esc_html($entry['in_person'] ?? '-') . '</td>';
                echo '<td style="padding: 10px; text-align: center;">' . esc_html($entry['online'] ?? '-') . '</td>';
                echo '<td style="padding: 10px; text-align: center;">' . esc_html($entry['discipleship'] ?? '-') . '</td>';
                echo '<td style="padding: 10px; text-align: center;">' . esc_html($entry['acl'] ?? '-') . '</td>';
                echo '<td style="padding: 10px; text-align: center;">' . esc_html($entry['baptisms'] ?? '-') . '</td>';
                echo '<td style="padding: 10px; text-align: center;">' . esc_html($entry['salvations'] ?? '-') . '</td>';
                echo '<td style="padding: 10px; text-align: center;">' . esc_html($entry['new_members'] ?? '-') . '</td>';
                echo '<td style="padding: 10px; text-align: center;">' . esc_html($entry['total'] ?? '-') . '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '<p style="color: green; margin-top: 15px;"><span style="font-size: 18px;">&#10003;</span> ';
        esc_html_e('This report has been edited.', 'church-attendance-reports');
        echo '</p>';
    }

    ?>
    <?php
    return ob_get_clean();
}
add_shortcode('church_attendance_form', 'car_render_attendance_form');

/**
 * Handle form submission.
 *
 * Now stores report_month and date_reported as separate fields.
 */
function car_handle_attendance_form_submission() {
    if (!isset($_POST['car_attendance_form_submitted'])) {
        return;
    }
    if (!wp_verify_nonce($_POST['car_attendance_form_nonce'], 'car_attendance_form')) {
        return;
    }
    $user_id   = get_current_user_id();
    $church_id = get_user_meta($user_id, 'assigned_church', true);
    if (!$church_id) {
        return;
    }
    
    $report_month  = sanitize_text_field($_POST['report_month']);
    $date_reported = current_time('Y-m-d');
    
    // Validate: check if month is within allowed range (May 2025 to current)
    $earliest_allowed = '2025-05';
    $current_month    = current_time('Y-m');
    
    if ($report_month < $earliest_allowed || $report_month > $current_month) {
        wp_redirect(add_query_arg('report_status', 'invalid_month'));
        exit;
    }
    
    $data  = [];
    $total = 0;
    foreach (['in_person', 'online', 'discipleship', 'acl'] as $key) {
        $val                   = max(0, intval($_POST["attendance_$key"] ?? 0));
        $data["attendance_$key"] = $val;
        $total                += $val;
    }
    $data['attendance_total'] = $total;

    // Monthly count fields — stored separately, NOT included in attendance_total
    foreach (['baptisms', 'salvations', 'new_members'] as $key) {
        $data["attendance_$key"] = max(0, intval($_POST["attendance_$key"] ?? 0));
    }

    // Find existing report for this month/church
    $existing = new WP_Query([
        'post_type'   => 'attendance_report',
        'post_status' => 'publish',
        'meta_query'  => [
            ['key' => 'church', 'value' => $church_id],
            ['key' => 'report_month', 'value' => $report_month],
        ],
    ]);
    
    if ($existing->have_posts()) {
        // Update existing report
        $report    = $existing->posts[0];
        $report_id = $report->ID;
        foreach ($data as $k => $v) {
            update_post_meta($report_id, $k, $v);
        }
        update_post_meta($report_id, 'date_reported', $date_reported);
        
        // Append to version history
        $history   = get_post_meta($report_id, 'version_history', true) ?: [];
        $history[] = [
            'user'         => wp_get_current_user()->user_login,
            'timestamp'    => current_time('mysql'),
            'in_person'    => $data['attendance_in_person'],
            'online'       => $data['attendance_online'],
            'discipleship' => $data['attendance_discipleship'],
            'acl'          => $data['attendance_acl'],
            'baptisms'     => $data['attendance_baptisms'],
            'salvations'   => $data['attendance_salvations'],
            'new_members'  => $data['attendance_new_members'],
            'total'        => $data['attendance_total'],
        ];
        update_post_meta($report_id, 'version_history', $history);
        update_post_meta($report_id, 'submitted_by', wp_get_current_user()->user_login);
        update_post_meta($report_id, 'submitted_at', current_time('mysql'));
        
        wp_redirect(add_query_arg('report_status', 'updated'));
        exit;
    } else {
        // Insert new report
        $new_id = wp_insert_post([
            'post_type'   => 'attendance_report',
            'post_status' => 'publish',
            'post_title'  => 'Attendance Report – ' . date('F Y', strtotime($report_month . '-01')),
        ]);
        
        foreach ($data as $k => $v) {
            update_post_meta($new_id, $k, $v);
        }
        update_post_meta($new_id, 'report_month', $report_month);
        update_post_meta($new_id, 'date_reported', $date_reported);
        update_post_meta($new_id, 'attendance_date', $report_month . '-01'); // For backward compatibility
        update_post_meta($new_id, 'church', $church_id);
        update_post_meta($new_id, 'submitted_by', wp_get_current_user()->user_login);
        update_post_meta($new_id, 'submitted_at', current_time('mysql'));
        
        // Initialize version history
        $history = [[
            'user'         => wp_get_current_user()->user_login,
            'timestamp'    => current_time('mysql'),
            'in_person'    => $data['attendance_in_person'],
            'online'       => $data['attendance_online'],
            'discipleship' => $data['attendance_discipleship'],
            'acl'          => $data['attendance_acl'],
            'baptisms'     => $data['attendance_baptisms'],
            'salvations'   => $data['attendance_salvations'],
            'new_members'  => $data['attendance_new_members'],
            'total'        => $data['attendance_total'],
        ]];
        update_post_meta($new_id, 'version_history', $history);
        
        wp_redirect(add_query_arg('report_status', 'success'));
        exit;
    }
}
add_action('init', 'car_handle_attendance_form_submission');