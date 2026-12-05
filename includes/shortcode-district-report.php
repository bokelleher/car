<?php
/**
 * District Admin Report - Updated for month-based reporting
 * 
 * Missing Reports Logic:
 * - Days 1-7: Show churches missing previous month's report
 * - Day 8+: Show churches missing current month's report (previous month)
 */

function car_render_district_report() {
    if (!current_user_can('district_admin') && !current_user_can('administrator') && !in_array('district_church_admin', wp_get_current_user()->roles)) {
        return '<p>' . esc_html__('You do not have permission to view this page.', 'church-attendance-reports') . '</p>';
    }

    // Tell browsers and proxies never to cache this page —
    // it displays live attendance data that changes frequently.
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    }

    ob_start();

    echo '<h1>' . esc_html__('District Attendance Report', 'church-attendance-reports') . '</h1>';

    // Get all churches
    $churches = get_terms([
        'taxonomy'   => 'church',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ]);

    if (empty($churches) || is_wp_error($churches)) {
        echo '<p>' . esc_html__('No churches found.', 'church-attendance-reports') . '</p>';
        return ob_get_clean();
    }

    // Default month = the current reporting period (previous full month).
    $current_day    = (int) current_time('j');
    $default_month  = date('Y-m', strtotime('-1 month', current_time('timestamp')));

    // Build a 24-month dropdown ending at the default month (most recent first).
    $months = [];
    $cursor = strtotime($default_month . '-01');
    for ($i = 0; $i < 24; $i++) {
        $months[date('Y-m', $cursor)] = date('F Y', $cursor);
        $cursor = strtotime('-1 month', $cursor);
    }

    // Selected month comes from ?month=YYYY-MM; fall back to the default.
    $selected_month = isset($_GET['month']) ? sanitize_text_field(wp_unslash($_GET['month'])) : $default_month;
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $selected_month) || !isset($months[$selected_month])) {
        $selected_month = $default_month;
    }

    $check_month      = $selected_month;
    $check_month_name = date('F Y', strtotime($check_month . '-01'));
    $is_default_month = ($check_month === $default_month);

    if ($is_default_month) {
        $period_label = $current_day <= 7
            ? __('due by the 8th', 'church-attendance-reports')
            : __('past due (deadline was the 8th)', 'church-attendance-reports');
    } else {
        $period_label = __('historical view', 'church-attendance-reports');
    }

    // Month picker + reporting-period banner.
    echo '<div style="background-color: #e7f3ff; padding: 15px; margin-bottom: 20px; border-left: 4px solid #2196F3; display: flex; align-items: center; gap: 16px; flex-wrap: wrap;">';
    echo '<form method="get" style="margin: 0;">';
    echo '<label for="car-month-picker" style="font-weight: bold; margin-right: 8px;">' . esc_html__('Month:', 'church-attendance-reports') . '</label>';
    echo '<select id="car-month-picker" name="month" onchange="this.form.submit()">';
    foreach ($months as $val => $label) {
        echo '<option value="' . esc_attr($val) . '"' . selected($val, $selected_month, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select>';
    echo '</form>';
    echo '<span><strong>' . esc_html__('Reporting Period:', 'church-attendance-reports') . '</strong> ';
    echo esc_html($check_month_name);
    echo ' (' . esc_html($period_label) . ')</span>';
    echo '</div>';

    // Track missing and submitted churches
    $missing_churches = [];
    $submitted_churches = [];

    foreach ($churches as $church) {
        $church_id = $church->term_id;
        
        // Check if report exists for the check month
        $report_query = new WP_Query([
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

        if ($report_query->have_posts()) {
            $report = $report_query->posts[0];
            $submitted_churches[] = [
                'name'          => $church->name,
                'report_id'     => $report->ID,
                'report_month'  => get_post_meta($report->ID, 'report_month', true),
                'date_reported' => get_post_meta($report->ID, 'date_reported', true),
                'in_person'     => get_post_meta($report->ID, 'attendance_in_person', true),
                'online'        => get_post_meta($report->ID, 'attendance_online', true),
                'discipleship'  => get_post_meta($report->ID, 'attendance_discipleship', true),
                'acl'           => get_post_meta($report->ID, 'attendance_acl', true),
                'baptisms'      => get_post_meta($report->ID, 'attendance_baptisms', true),
                'salvations'    => get_post_meta($report->ID, 'attendance_salvations', true),
                'new_members'   => get_post_meta($report->ID, 'attendance_new_members', true),
                'total'         => get_post_meta($report->ID, 'attendance_total', true),
            ];
        } else {
            // Get reporter and admin contact info
            $reporters = get_users([
                'role'       => 'church_reporter',
                'meta_key'   => 'assigned_church',
                'meta_value' => $church_id,
            ]);
            
            $admins = get_users([
                'role__in'   => ['church_admin', 'district_church_admin'],
                'meta_key'   => 'assigned_church',
                'meta_value' => $church_id,
            ]);
            
            $contacts = [];
            foreach (array_merge($reporters, $admins) as $user) {
                $contacts[] = [
                    'name'  => $user->display_name,
                    'email' => $user->user_email,
                    'phone' => get_user_meta($user->ID, 'mobile_phone', true),
                ];
            }
            
            $missing_churches[] = [
                'name'     => $church->name,
                'contacts' => $contacts,
            ];
        }

        wp_reset_postdata();
    }

    // Display Missing Reports Section
    echo '<h2 style="color: #d32f2f;">' . esc_html__('Missing Reports', 'church-attendance-reports') . '</h2>';
    
    if (!empty($missing_churches)) {
        echo '<p>' . sprintf(
            esc_html__('%d churches have not submitted their %s report.', 'church-attendance-reports'),
            count($missing_churches),
            $check_month_name
        ) . '</p>';
        
        echo '<table style="width: 100%; border-collapse: collapse; margin-bottom: 30px;">';
        echo '<thead>';
        echo '<tr style="background-color: #ffebee;">';
        echo '<th style="padding: 10px; text-align: left; border-bottom: 2px solid #d32f2f;">' . esc_html__('Church', 'church-attendance-reports') . '</th>';
        echo '<th style="padding: 10px; text-align: left; border-bottom: 2px solid #d32f2f;">' . esc_html__('Contacts', 'church-attendance-reports') . '</th>';
        echo '</tr>';
        echo '</thead>';
        echo '<tbody>';
        
        foreach ($missing_churches as $church) {
            echo '<tr style="border-bottom: 1px solid #ddd;">';
            echo '<td style="padding: 10px;"><strong>' . esc_html($church['name']) . '</strong></td>';
            echo '<td style="padding: 10px;">';
            
            if (!empty($church['contacts'])) {
                foreach ($church['contacts'] as $contact) {
                    echo '<div style="margin-bottom: 5px;">';
                    echo esc_html($contact['name']);
                    if ($contact['email']) {
                        echo ' (<a href="mailto:' . esc_attr($contact['email']) . '">' . esc_html($contact['email']) . '</a>)';
                    }
                    if ($contact['phone']) {
                        echo ' | ' . esc_html($contact['phone']);
                    }
                    echo '</div>';
                }
            } else {
                echo '<em>' . esc_html__('No contacts found', 'church-attendance-reports') . '</em>';
            }
            
            echo '</td>';
            echo '</tr>';
        }
        
        echo '</tbody>';
        echo '</table>';
    } else {
        echo '<p style="color: #4caf50;"><strong>✓ ' . esc_html__('All churches have submitted their reports!', 'church-attendance-reports') . '</strong></p>';
    }

    // Display Submitted Reports Section
    echo '<h2 style="color: #4caf50;">' . esc_html__('Submitted Reports', 'church-attendance-reports') . '</h2>';
    
    if (!empty($submitted_churches)) {
        echo '<table id="car-submitted-reports" class="car-sortable" style="width: 100%; border-collapse: collapse;">';
        echo '<thead>';
        echo '<tr style="background-color: #f0f0f0;">';
        echo '<th data-sort="text" style="padding: 10px; text-align: left; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('Church', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="num" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('In-Person', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="num" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('Online', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="num" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('Discipleship', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="num" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('ACL', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="num" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('Baptisms', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="num" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('Salvations', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="num" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('New Members', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="num" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('Total', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '<th data-sort="date" style="padding: 10px; text-align: center; border-bottom: 2px solid #ddd; cursor: pointer;">' . esc_html__('Submitted', 'church-attendance-reports') . '<span class="car-sort-ind"></span></th>';
        echo '</tr>';
        echo '</thead>';
        echo '<tbody>';

        foreach ($submitted_churches as $church) {
            $date_display = $church['date_reported'] ? date_i18n('M j, Y', strtotime($church['date_reported'])) : __('Unknown', 'church-attendance-reports');
            $date_sort    = $church['date_reported'] ?: '';

            echo '<tr style="border-bottom: 1px solid #ddd;">';
            echo '<td style="padding: 10px;"><strong>' . esc_html($church['name']) . '</strong></td>';
            echo '<td style="padding: 10px; text-align: center;">' . esc_html($church['in_person']) . '</td>';
            echo '<td style="padding: 10px; text-align: center;">' . esc_html($church['online']) . '</td>';
            echo '<td style="padding: 10px; text-align: center;">' . esc_html($church['discipleship']) . '</td>';
            echo '<td style="padding: 10px; text-align: center;">' . esc_html($church['acl']) . '</td>';
            echo '<td style="padding: 10px; text-align: center;">' . esc_html($church['baptisms']) . '</td>';
            echo '<td style="padding: 10px; text-align: center;">' . esc_html($church['salvations']) . '</td>';
            echo '<td style="padding: 10px; text-align: center;">' . esc_html($church['new_members']) . '</td>';
            echo '<td style="padding: 10px; text-align: center;"><strong>' . esc_html($church['total']) . '</strong></td>';
            echo '<td data-sort-value="' . esc_attr($date_sort) . '" style="padding: 10px; text-align: center; font-size: 12px;">' . esc_html($date_display) . '</td>';
            echo '</tr>';
        }

        echo '</tbody>';
        echo '</table>';

        // Client-side sorter: click a header to sort ascending, click again for descending.
        echo <<<'SORTER'
<style>
    #car-submitted-reports th,
    #car-submitted-reports td { vertical-align: middle !important; line-height: 1.3 !important; }
    #car-submitted-reports th { position: relative; user-select: none; }
    #car-submitted-reports th:hover { background-color: #e6e6e6; }
    #car-submitted-reports .car-sort-ind { display: inline-block; width: 0.9em; margin-left: 4px; opacity: 0.4; font-size: 0.85em; }
    #car-submitted-reports th.car-sort-asc  .car-sort-ind::after { content: '\25B2'; opacity: 1; }
    #car-submitted-reports th.car-sort-desc .car-sort-ind::after { content: '\25BC'; opacity: 1; }
</style>
<script>
(function () {
    var table = document.getElementById('car-submitted-reports');
    if (!table) return;
    var tbody = table.tBodies[0];
    if (!tbody) return;

    function cellValue(row, idx) {
        var td = row.cells[idx];
        if (!td) return '';
        var v = td.getAttribute('data-sort-value');
        return v !== null ? v : td.textContent.trim();
    }

    function comparer(idx, type, asc) {
        return function (a, b) {
            var va = cellValue(a, idx);
            var vb = cellValue(b, idx);
            var cmp;
            if (type === 'num') {
                cmp = (parseFloat(va) || 0) - (parseFloat(vb) || 0);
            } else if (type === 'date' || type === 'month') {
                var da = Date.parse(va) || 0;
                var db = Date.parse(vb) || 0;
                cmp = da - db;
            } else {
                cmp = va.localeCompare(vb, undefined, { numeric: true, sensitivity: 'base' });
            }
            return asc ? cmp : -cmp;
        };
    }

    table.querySelectorAll('thead th').forEach(function (th, idx) {
        th.addEventListener('click', function () {
            var type = th.getAttribute('data-sort') || 'text';
            var asc  = !th.classList.contains('car-sort-asc');
            table.querySelectorAll('thead th').forEach(function (t) {
                t.classList.remove('car-sort-asc', 'car-sort-desc');
            });
            th.classList.add(asc ? 'car-sort-asc' : 'car-sort-desc');
            var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
            rows.sort(comparer(idx, type, asc));
            rows.forEach(function (r) { tbody.appendChild(r); });
        });
    });
})();
</script>
SORTER;
        
        // Summary statistics
        $total_in_person   = array_sum(array_column($submitted_churches, 'in_person'));
        $total_online      = array_sum(array_column($submitted_churches, 'online'));
        $total_discipleship = array_sum(array_column($submitted_churches, 'discipleship'));
        $total_acl         = array_sum(array_column($submitted_churches, 'acl'));
        $total_baptisms    = array_sum(array_column($submitted_churches, 'baptisms'));
        $total_salvations  = array_sum(array_column($submitted_churches, 'salvations'));
        $total_new_members = array_sum(array_column($submitted_churches, 'new_members'));
        $total_all         = array_sum(array_column($submitted_churches, 'total'));

        echo '<div style="margin-top: 20px; padding: 15px; background-color: #e3f2fd; border-left: 4px solid #2196F3;">';
        echo '<h3 style="margin-top: 0;">' . esc_html__('District Totals', 'church-attendance-reports') . '</h3>';
        echo '<p><strong>' . esc_html__('In-Person:', 'church-attendance-reports') . '</strong> ' . number_format($total_in_person) . '</p>';
        echo '<p><strong>' . esc_html__('Online:', 'church-attendance-reports') . '</strong> ' . number_format($total_online) . '</p>';
        echo '<p><strong>' . esc_html__('Discipleship:', 'church-attendance-reports') . '</strong> ' . number_format($total_discipleship) . '</p>';
        echo '<p><strong>' . esc_html__('ACL:', 'church-attendance-reports') . '</strong> ' . number_format($total_acl) . '</p>';
        echo '<p style="font-size: 18px;"><strong>' . esc_html__('Grand Total:', 'church-attendance-reports') . '</strong> ' . number_format($total_all) . '</p>';
        echo '<hr style="margin: 12px 0; border: none; border-top: 1px solid #b0d4f1;">';
        echo '<h4 style="margin: 0 0 8px;">' . esc_html__('Monthly Counts', 'church-attendance-reports') . '</h4>';
        echo '<p><strong>' . esc_html__('Baptisms:', 'church-attendance-reports') . '</strong> ' . number_format($total_baptisms) . '</p>';
        echo '<p><strong>' . esc_html__('Salvations:', 'church-attendance-reports') . '</strong> ' . number_format($total_salvations) . '</p>';
        echo '<p><strong>' . esc_html__('New Members:', 'church-attendance-reports') . '</strong> ' . number_format($total_new_members) . '</p>';
        echo '</div>';
    } else {
        echo '<p>' . esc_html__('No reports have been submitted yet.', 'church-attendance-reports') . '</p>';
    }

    return ob_get_clean();
}
add_shortcode('district_report', 'car_render_district_report');
add_shortcode('district_attendance_summary', 'car_render_district_report'); // Backward compatibility