<?php
/**
 * District Dashboard (Edit) — annual reconciliation tool.
 *
 * One row per church, one month at a time. District Admins may correct
 * past months or back-fill missing reports. Every save appends to the
 * report's version_history postmeta with source=district_dashboard_edit,
 * so the original submission is preserved for audit.
 */

add_shortcode('district_dashboard_edit', 'car_render_district_dashboard_edit');

function car_render_district_dashboard_edit() {
    $user = wp_get_current_user();
    $can_edit = current_user_can('administrator')
        || in_array('district_admin',        (array) $user->roles, true)
        || in_array('district_church_admin', (array) $user->roles, true);

    if (!$can_edit) {
        return '<p>' . esc_html__('You do not have permission to view this page.', 'church-attendance-reports') . '</p>';
    }

    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    }

    // Last 13 months ending with the previous full month (most recent first).
    $months = [];
    $cursor = strtotime(date('Y-m-01', current_time('timestamp')) . ' -1 month');
    for ($i = 0; $i < 13; $i++) {
        $months[date('Y-m', $cursor)] = date('F Y', $cursor);
        $cursor = strtotime('-1 month', $cursor);
    }

    $default_month  = array_key_first($months);
    $selected_month = isset($_GET['month']) ? sanitize_text_field(wp_unslash($_GET['month'])) : $default_month;
    if (!isset($months[$selected_month])) {
        $selected_month = $default_month;
    }

    $churches = get_terms([
        'taxonomy'   => 'church',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ]);

    if (is_wp_error($churches) || empty($churches)) {
        return '<p>' . esc_html__('No churches found.', 'church-attendance-reports') . '</p>';
    }

    $rows = [];
    foreach ($churches as $church) {
        $q = new WP_Query([
            'post_type'      => 'attendance_report',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'no_found_rows'  => true,
            'meta_query'     => [
                ['key' => 'church',       'value' => $church->term_id],
                ['key' => 'report_month', 'value' => $selected_month],
            ],
        ]);

        if ($q->have_posts()) {
            $r       = $q->posts[0];
            $history = get_post_meta($r->ID, 'version_history', true);
            $rows[]  = [
                'church_id'     => $church->term_id,
                'church_name'   => $church->name,
                'report_id'     => $r->ID,
                'in_person'     => (int) get_post_meta($r->ID, 'attendance_in_person',    true),
                'online'        => (int) get_post_meta($r->ID, 'attendance_online',       true),
                'discipleship'  => (int) get_post_meta($r->ID, 'attendance_discipleship', true),
                'acl'           => (int) get_post_meta($r->ID, 'attendance_acl',          true),
                'baptisms'      => (int) get_post_meta($r->ID, 'attendance_baptisms',     true),
                'salvations'    => (int) get_post_meta($r->ID, 'attendance_salvations',   true),
                'new_members'   => (int) get_post_meta($r->ID, 'attendance_new_members',  true),
                'total'         => (int) get_post_meta($r->ID, 'attendance_total',        true),
                'date_reported' => (string) get_post_meta($r->ID, 'date_reported',        true),
                'history'       => is_array($history) ? $history : [],
            ];
        } else {
            $rows[] = [
                'church_id'    => $church->term_id,
                'church_name'  => $church->name,
                'report_id'    => 0,
                'in_person'    => 0, 'online'    => 0, 'discipleship' => 0, 'acl'         => 0,
                'baptisms'     => 0, 'salvations'=> 0, 'new_members'  => 0, 'total'       => 0,
                'date_reported'=> '', 'history'  => [],
            ];
        }
        wp_reset_postdata();
    }

    $ajax_url = admin_url('admin-ajax.php');
    $nonce    = wp_create_nonce('car_district_edit');

    ob_start();
    ?>
    <div class="district-dashboard-edit">
        <h2 class="dde-title"><?php esc_html_e('District Dashboard — Edit Mode', 'church-attendance-reports'); ?></h2>
        <p class="dde-notice">
            <strong><?php esc_html_e('Annual reconciliation:', 'church-attendance-reports'); ?></strong>
            <?php esc_html_e('Edits made here update the official record. The original submission is preserved in the version history for audit.', 'church-attendance-reports'); ?>
        </p>

        <form method="get" class="dde-month-picker">
            <label for="dde-month"><?php esc_html_e('Month:', 'church-attendance-reports'); ?></label>
            <select id="dde-month" name="month" onchange="this.form.submit()">
                <?php foreach ($months as $val => $label) : ?>
                    <option value="<?php echo esc_attr($val); ?>" <?php selected($val, $selected_month); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
        </form>

        <table id="dde-table" class="widefat">
            <thead>
                <tr>
                    <th class="dde-col-church"><?php esc_html_e('Church', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('In-Person', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('Online', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('Discipleship', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('Care List', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('Baptisms', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('Salvations', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('New Members', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('Total', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('Status', 'church-attendance-reports'); ?></th>
                    <th><?php esc_html_e('History', 'church-attendance-reports'); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r) :
                $is_missing = !$r['report_id'];
                $edit_count = max(0, count($r['history']) - 1);
                $tip = '';
                if (!empty($r['history'])) {
                    $lines = [];
                    foreach ($r['history'] as $i => $v) {
                        $label   = $i === 0 ? 'Submitted' : 'Edited';
                        $who     = $v['user'] ?? 'unknown';
                        $when    = $v['timestamp'] ?? '';
                        $source  = !empty($v['source']) ? ' [' . $v['source'] . ']' : '';
                        $lines[] = sprintf('%s: %s on %s%s', $label, $who, $when, $source);
                    }
                    $tip = implode("\n", $lines);
                }
            ?>
                <tr class="<?php echo $is_missing ? 'dde-missing' : ''; ?>"
                    data-church-id="<?php echo (int) $r['church_id']; ?>"
                    data-report-id="<?php echo (int) $r['report_id']; ?>"
                    data-month="<?php echo esc_attr($selected_month); ?>">
                    <td class="dde-church"><strong><?php echo esc_html($r['church_name']); ?></strong></td>
                    <?php foreach (['in_person','online','discipleship','acl','baptisms','salvations','new_members'] as $f) : ?>
                        <td class="dde-cell" data-field="<?php echo esc_attr($f); ?>" data-value="<?php echo (int) $r[$f]; ?>"><?php echo (int) $r[$f]; ?></td>
                    <?php endforeach; ?>
                    <td class="dde-total"><strong><?php echo (int) $r['total']; ?></strong></td>
                    <td class="dde-status"><?php
                        if ($is_missing) {
                            echo '<span class="dde-status-missing">' . esc_html__('No report', 'church-attendance-reports') . '</span>';
                        } else {
                            echo esc_html($r['date_reported']);
                        }
                    ?></td>
                    <td class="dde-history"><?php if ($edit_count > 0) : ?>
                        <span class="dde-tip" title="<?php echo esc_attr($tip); ?>">&#9998; <?php echo (int) $edit_count; ?></span>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <script>
    (function(){
        const ajaxUrl       = <?php echo wp_json_encode($ajax_url); ?>;
        const nonce         = <?php echo wp_json_encode($nonce); ?>;
        const fields        = ['in_person','online','discipleship','acl','baptisms','salvations','new_members'];
        const totalFields   = ['in_person','online','discipleship','acl'];

        function makeEditable(row) {
            if (row.classList.contains('editing')) return;
            document.querySelectorAll('#dde-table tr.editing').forEach(makeReadOnly);
            row.classList.add('editing');
            row.querySelectorAll('.dde-cell').forEach(cell => {
                const value = cell.dataset.value;
                cell.innerHTML = '<input type="number" min="0" class="dde-input" value="' + value + '">';
            });
            const last = row.querySelector('.dde-history');
            last.dataset.original = last.innerHTML;
            const actions = document.createElement('div');
            actions.className = 'dde-actions';
            actions.innerHTML =
                '<button type="button" class="dde-save button button-primary">Save</button>' +
                '<button type="button" class="dde-cancel button">Cancel</button>';
            last.appendChild(actions);
            actions.querySelector('.dde-save').addEventListener('click', e => { e.stopPropagation(); saveRow(row); });
            actions.querySelector('.dde-cancel').addEventListener('click', e => { e.stopPropagation(); makeReadOnly(row); });
            const firstInput = row.querySelector('.dde-input');
            if (firstInput) { firstInput.focus(); firstInput.select(); }
        }

        function makeReadOnly(row) {
            row.classList.remove('editing');
            row.querySelectorAll('.dde-cell').forEach(cell => { cell.innerHTML = cell.dataset.value; });
            const last = row.querySelector('.dde-history');
            if (last.dataset.original !== undefined) {
                last.innerHTML = last.dataset.original;
                delete last.dataset.original;
            }
        }

        async function saveRow(row) {
            const updates = {};
            row.querySelectorAll('.dde-cell').forEach(cell => {
                const input = cell.querySelector('input');
                updates[cell.dataset.field] = Math.max(0, parseInt(input.value, 10) || 0);
            });

            const saveBtn = row.querySelector('.dde-save');
            saveBtn.disabled = true;
            saveBtn.textContent = 'Saving...';

            const body = new URLSearchParams({
                action:       'car_district_edit_save',
                _wpnonce:     nonce,
                church_id:    row.dataset.churchId,
                report_id:    row.dataset.reportId || '0',
                report_month: row.dataset.month,
            });
            for (const f of fields) body.append(f, updates[f]);

            try {
                const resp = await fetch(ajaxUrl, {
                    method:  'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body:    body
                });
                const data = await resp.json();
                if (!data.success) {
                    alert('Save failed: ' + (data.data || 'unknown error'));
                    saveBtn.disabled = false;
                    saveBtn.textContent = 'Save';
                    return;
                }
                row.querySelectorAll('.dde-cell').forEach(cell => {
                    cell.dataset.value = updates[cell.dataset.field];
                });
                row.dataset.reportId = data.data.report_id;
                row.classList.remove('dde-missing');
                let total = 0;
                for (const f of totalFields) total += updates[f];
                makeReadOnly(row);
                row.querySelector('.dde-total').innerHTML = '<strong>' + total + '</strong>';
                row.querySelector('.dde-status').textContent = data.data.date_reported || '';
                const histCell = row.querySelector('.dde-history');
                histCell.innerHTML = '';
                if (data.data.edit_count > 0) {
                    const span = document.createElement('span');
                    span.className   = 'dde-tip';
                    span.title       = data.data.history_tip || '';
                    span.textContent = '✎ ' + data.data.edit_count;
                    histCell.appendChild(span);
                }
                row.classList.add('dde-flash');
                setTimeout(() => row.classList.remove('dde-flash'), 1200);
            } catch (err) {
                console.error(err);
                alert('Save failed: network error');
                saveBtn.disabled = false;
                saveBtn.textContent = 'Save';
            }
        }

        document.querySelectorAll('#dde-table tbody tr').forEach(row => {
            row.style.cursor = 'pointer';
            row.addEventListener('click', e => {
                if (e.target.tagName === 'INPUT' || e.target.tagName === 'BUTTON' || e.target.closest('.dde-actions')) return;
                makeEditable(row);
            });
        });
    })();
    </script>

    <style>
        .district-dashboard-edit { font-size: 15px; }
        .district-dashboard-edit .dde-title { font-size: 1.5rem; line-height: 1.25; font-weight: 600; margin: 0 0 0.5em; color: inherit; }
        .district-dashboard-edit .dde-notice {
            background: #eef6ff; padding: 10px 14px; margin: 0 0 16px;
            border-radius: 4px; color: #1a3a5c;
        }
        .district-dashboard-edit .dde-month-picker { margin: 0 0 18px; }
        .district-dashboard-edit .dde-month-picker label { font-weight: bold; margin-right: 8px; }
        .district-dashboard-edit #dde-table { width: 100%; border-collapse: collapse; }
        .district-dashboard-edit #dde-table th,
        .district-dashboard-edit #dde-table td {
            padding: 8px 6px; border-bottom: 1px solid #e2e2e2; text-align: center; font-size: 14px;
        }
        .district-dashboard-edit #dde-table th { background: #f3f4f6; }
        .district-dashboard-edit #dde-table th.dde-col-church,
        .district-dashboard-edit #dde-table td.dde-church { text-align: left; }
        .district-dashboard-edit .dde-missing td { background: #fff4f4; }
        .district-dashboard-edit tr.editing td { background: #fffacd !important; }
        .district-dashboard-edit tr.dde-flash td { background: #d4edda !important; transition: background 0.6s; }
        .district-dashboard-edit tr:hover td { background: #f7faff; }
        .district-dashboard-edit .dde-status-missing { color: #b71c1c; font-weight: 600; }
        .district-dashboard-edit .dde-input {
            width: 70px; padding: 4px; border: 1px solid #ccc; border-radius: 3px;
        }
        .district-dashboard-edit .dde-actions {
            margin-top: 6px; display: flex; gap: 4px; justify-content: center;
        }
        .district-dashboard-edit .dde-actions button {
            padding: 2px 10px; font-size: 12px; cursor: pointer;
        }
        .district-dashboard-edit .dde-tip { cursor: help; }
    </style>
    <?php
    return ob_get_clean();
}

/**
 * AJAX save handler — updates an existing attendance_report or creates one
 * for (church, month). Appends a version_history entry tagged
 * source=district_dashboard_edit so the audit trail records both who did
 * the reconciliation edit and from where.
 */
function car_district_edit_save() {
    if (!is_user_logged_in()) {
        wp_send_json_error('Not logged in');
    }
    check_ajax_referer('car_district_edit', '_wpnonce');

    $user    = wp_get_current_user();
    $allowed = current_user_can('administrator')
        || in_array('district_admin',        (array) $user->roles, true)
        || in_array('district_church_admin', (array) $user->roles, true);
    if (!$allowed) {
        wp_send_json_error('Permission denied');
    }

    $church_id    = isset($_POST['church_id'])    ? (int) $_POST['church_id']                          : 0;
    $report_id    = isset($_POST['report_id'])    ? (int) $_POST['report_id']                          : 0;
    $report_month = isset($_POST['report_month']) ? sanitize_text_field(wp_unslash($_POST['report_month'])) : '';

    if (!$church_id || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $report_month)) {
        wp_send_json_error('Invalid input');
    }

    $church_term = get_term($church_id, 'church');
    if (!$church_term || is_wp_error($church_term)) {
        wp_send_json_error('Unknown church');
    }

    $fields = ['in_person','online','discipleship','acl','baptisms','salvations','new_members'];
    $values = [];
    foreach ($fields as $f) {
        $values[$f] = max(0, (int) ($_POST[$f] ?? 0));
    }
    $total = $values['in_person'] + $values['online'] + $values['discipleship'] + $values['acl'];

    $now      = current_time('mysql');
    $today    = current_time('Y-m-d');
    $username = $user->user_login;

    // Resolve canonical report_id if client didn't send one.
    if (!$report_id) {
        $existing = new WP_Query([
            'post_type'      => 'attendance_report',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'no_found_rows'  => true,
            'meta_query'     => [
                ['key' => 'church',       'value' => $church_id],
                ['key' => 'report_month', 'value' => $report_month],
            ],
        ]);
        if ($existing->have_posts()) {
            $report_id = $existing->posts[0]->ID;
        }
        wp_reset_postdata();
    }

    if ($report_id) {
        $post = get_post($report_id);
        if (!$post || $post->post_type !== 'attendance_report') {
            wp_send_json_error('Invalid report');
        }
        $stored_church = (int) get_post_meta($report_id, 'church',       true);
        $stored_month  = (string) get_post_meta($report_id, 'report_month', true);
        if ($stored_church !== $church_id || $stored_month !== $report_month) {
            wp_send_json_error('Report does not match church/month');
        }
    } else {
        $new_id = wp_insert_post([
            'post_type'   => 'attendance_report',
            'post_status' => 'publish',
            'post_title'  => 'Attendance Report – ' . date('F Y', strtotime($report_month . '-01')),
        ], true);
        if (is_wp_error($new_id) || !$new_id) {
            wp_send_json_error('Failed to create report');
        }
        $report_id = $new_id;
        update_post_meta($report_id, 'church',          $church_id);
        update_post_meta($report_id, 'report_month',    $report_month);
        update_post_meta($report_id, 'attendance_date', $report_month . '-01'); // back-compat
        update_post_meta($report_id, 'submitted_by',    $username);
        update_post_meta($report_id, 'submitted_at',    $now);
    }

    foreach ($fields as $f) {
        update_post_meta($report_id, 'attendance_' . $f, $values[$f]);
    }
    update_post_meta($report_id, 'attendance_total', $total);
    update_post_meta($report_id, 'date_reported',    $today);

    $history = get_post_meta($report_id, 'version_history', true);
    if (!is_array($history)) {
        $history = [];
    }
    $history[] = array_merge([
        'user'      => $username,
        'timestamp' => $now,
        'source'    => 'district_dashboard_edit',
        'total'     => $total,
    ], $values);
    update_post_meta($report_id, 'version_history', $history);

    wp_update_post(['ID' => $report_id, 'post_modified' => $now]);
    clean_post_cache($report_id);

    if (function_exists('car_purge_page_cache')) {
        car_purge_page_cache(home_url('/district-dashboard/'));
        car_purge_page_cache(home_url('/district-dashboard-edit/'));
    }

    $lines = [];
    foreach ($history as $i => $v) {
        $label   = $i === 0 ? 'Submitted' : 'Edited';
        $who     = $v['user']      ?? 'unknown';
        $when    = $v['timestamp'] ?? '';
        $source  = !empty($v['source']) ? ' [' . $v['source'] . ']' : '';
        $lines[] = sprintf('%s: %s on %s%s', $label, $who, $when, $source);
    }

    wp_send_json_success([
        'report_id'     => $report_id,
        'total'         => $total,
        'date_reported' => $today,
        'edit_count'    => max(0, count($history) - 1),
        'history_tip'   => implode("\n", $lines),
    ]);
}
add_action('wp_ajax_car_district_edit_save', 'car_district_edit_save');
