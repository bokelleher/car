<?php
/**
 * Admin User Roster
 *
 * Displays a filterable, sortable table of every user with their
 * role and church assignment. Accessible under:
 * Attendance Reports → User Roster
 */

if (!defined('ABSPATH')) exit;

// ── Register submenu ───────────────────────────────────────────────────────────
function car_add_user_roster_menu() {
    add_submenu_page(
        'edit.php?post_type=attendance_report',
        'User Roster',
        'User Roster',
        'manage_options',
        'car-user-roster',
        'car_render_user_roster'
    );
}
add_action('admin_menu', 'car_add_user_roster_menu', 20);

// ── Render page ────────────────────────────────────────────────────────────────
function car_render_user_roster() {

    // ── Role definitions ──────────────────────────────────────────────────────
    $role_labels = [
        'church_admin'          => 'Church Admin',
        'church_reporter'       => 'Church Reporter',
        'church_viewer'         => 'Church Viewer',
        'district_admin'        => 'District Admin',
        'district_church_admin' => 'District Church Admin',
        'administrator'         => 'Administrator',
    ];

    $role_colors = [
        'church_admin'          => '#1a3a52',
        'church_reporter'       => '#2c5282',
        'church_viewer'         => '#4a7aa7',
        'district_admin'        => '#6b3a9e',
        'district_church_admin' => '#553c9a',
        'administrator'         => '#b91c1c',
    ];

    // ── Filters & sort params from GET ────────────────────────────────────────
    $filter_role   = isset($_GET['filter_role'])   ? sanitize_text_field($_GET['filter_role'])   : '';
    $filter_church = isset($_GET['filter_church']) ? intval($_GET['filter_church'])               : 0;
    $filter_status = isset($_GET['filter_status']) ? sanitize_text_field($_GET['filter_status']) : '';
    $filter_sms    = isset($_GET['filter_sms']) && $_GET['filter_sms'] === 'failed';
    $search        = isset($_GET['s'])             ? sanitize_text_field($_GET['s'])              : '';
    $orderby       = isset($_GET['orderby'])       ? sanitize_text_field($_GET['orderby'])        : 'display_name';
    $order         = (isset($_GET['order']) && strtolower($_GET['order']) === 'desc') ? 'desc' : 'asc';

    // Columns WP_User_Query handles natively vs PHP-sorted
    $native_sort_cols = ['display_name', 'user_email', 'user_registered'];
    $php_sort_cols    = ['role', 'church', 'status'];

    // ── Build WP_User_Query ───────────────────────────────────────────────────
    $query_args = [
        'number'  => -1,
        'orderby' => in_array($orderby, $native_sort_cols) ? $orderby : 'display_name',
        'order'   => strtoupper($order),
    ];

    if ($filter_role) {
        $query_args['role'] = $filter_role;
    } else {
        $query_args['role__in'] = array_keys($role_labels);
    }

    if ($search) {
        $query_args['search']         = '*' . $search . '*';
        $query_args['search_columns'] = ['display_name', 'user_email', 'user_login'];
    }

    // Handle meta_query when both church and status filters are active
    if ($filter_church > 0 && $filter_status) {
        $query_args['meta_query'] = [
            'relation' => 'AND',
            ['key' => 'assigned_church',  'value' => $filter_church],
            ['key' => 'approval_status',  'value' => $filter_status],
        ];
    } elseif ($filter_church > 0) {
        $query_args['meta_key']   = 'assigned_church';
        $query_args['meta_value'] = $filter_church;
    } elseif ($filter_status) {
        $query_args['meta_key']   = 'approval_status';
        $query_args['meta_value'] = $filter_status;
    }

    $users = (new WP_User_Query($query_args))->get_results();

    // ── Build term_id → name lookup (avoids N+1 queries) ─────────────────────
    $all_terms = get_terms(['taxonomy' => 'church', 'hide_empty' => false, 'orderby' => 'name']);
    $term_map  = [];
    if (!is_wp_error($all_terms)) {
        foreach ($all_terms as $t) $term_map[$t->term_id] = $t->name;
    }

    // ── Enrich users with computed sortable fields ────────────────────────────
    $enriched = [];
    foreach ($users as $user) {
        $church_id   = (int) get_user_meta($user->ID, 'assigned_church', true);
        $church_name = ($church_id && isset($term_map[$church_id])) ? $term_map[$church_id] : '';
        $approval    = get_user_meta($user->ID, 'approval_status', true) ?: '';
        $mobile      = get_user_meta($user->ID, 'mobile_phone', true)    ?: '';

        $user_role = '';
        foreach (array_keys($role_labels) as $r) {
            if (in_array($r, (array) $user->roles)) { $user_role = $r; break; }
        }

        $enriched[] = [
            'user'        => $user,
            'church_id'   => $church_id,
            'church_name' => $church_name,
            'approval'    => $approval,
            'mobile'      => $mobile,
            'sms_failure' => car_sms_get_failure($mobile),
            'role_slug'   => $user_role,
            'role_label'  => $role_labels[$user_role] ?? implode(', ', $user->roles),
        ];
    }

    if ($filter_church === -1) {
        $enriched = array_values(array_filter($enriched, fn($r) => empty($r['church_name'])));
    }
    if ($filter_sms) {
        $enriched = array_values(array_filter($enriched, fn($r) => $r['sms_failure']));
    }

    // ── PHP-side sort for role / church / status ──────────────────────────────
    if (in_array($orderby, $php_sort_cols)) {
        usort($enriched, function($a, $b) use ($orderby, $order) {
            switch ($orderby) {
                case 'role':   $va = $a['role_label'];  $vb = $b['role_label'];  break;
                case 'church': $va = $a['church_name']; $vb = $b['church_name']; break;
                case 'status': $va = $a['approval'];    $vb = $b['approval'];    break;
                default:       $va = $vb = '';
            }
            $cmp = strcasecmp($va, $vb);
            return $order === 'desc' ? -$cmp : $cmp;
        });
    }

    // ── URL / sort helpers ────────────────────────────────────────────────────
    $base_url = admin_url('edit.php?post_type=attendance_report&page=car-user-roster');
    $params   = array_filter([
        'filter_role'   => $filter_role,
        'filter_church' => $filter_church ?: '',
        'filter_status' => $filter_status,
        'filter_sms'    => $filter_sms ? 'failed' : '',
        's'             => $search,
    ]);

    $sort_url = function($col) use ($orderby, $order, $base_url, $params) {
        $new_order = ($col === $orderby && $order === 'asc') ? 'desc' : 'asc';
        return esc_url(add_query_arg(array_merge($params, ['orderby' => $col, 'order' => $new_order]), $base_url));
    };

    $sort_icon = function($col) use ($orderby, $order) {
        if ($col !== $orderby) return '<span style="color:#aaa;font-size:10px;"> ⇅</span>';
        return $order === 'asc'
            ? '<span style="font-size:10px;"> ▲</span>'
            : '<span style="font-size:10px;"> ▼</span>';
    };

    $th = function($col, $label, $extra_style = '') use ($sort_url, $sort_icon) {
        return '<th style="padding:12px 16px;color:#fff;font-weight:600;white-space:nowrap;' . $extra_style . '">'
             . '<a href="' . $sort_url($col) . '" style="color:#fff;text-decoration:none;">'
             . esc_html($label) . $sort_icon($col)
             . '</a></th>';
    };

    ?>
    <div class="wrap">
        <h1 style="font-family:'Jost',sans-serif; color:#1a3a52; margin-bottom:20px;">
            User Roster
            <span style="font-size:14px; font-weight:400; color:#666; margin-left:12px;">
                <?php echo count($enriched); ?> user<?php echo count($enriched) !== 1 ? 's' : ''; ?>
            </span>
        </h1>

        <?php /* ── Filter bar ── */ ?>
        <form method="GET" style="margin-bottom:20px;display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
            <input type="hidden" name="post_type" value="attendance_report">
            <input type="hidden" name="page"      value="car-user-roster">
            <input type="hidden" name="orderby"   value="<?php echo esc_attr($orderby); ?>">
            <input type="hidden" name="order"     value="<?php echo esc_attr($order); ?>">

            <div>
                <label style="display:block;font-size:12px;font-weight:600;color:#555;margin-bottom:4px;">Search</label>
                <input type="text" name="s" value="<?php echo esc_attr($search); ?>"
                       placeholder="Name or email…"
                       style="width:200px;padding:6px 10px;border:1px solid #ddd;border-radius:4px;">
            </div>

            <div>
                <label style="display:block;font-size:12px;font-weight:600;color:#555;margin-bottom:4px;">Role</label>
                <select name="filter_role" style="padding:6px 10px;border:1px solid #ddd;border-radius:4px;">
                    <option value="">All Roles</option>
                    <?php foreach ($role_labels as $slug => $label): ?>
                        <option value="<?php echo esc_attr($slug); ?>" <?php selected($filter_role, $slug); ?>>
                            <?php echo esc_html($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label style="display:block;font-size:12px;font-weight:600;color:#555;margin-bottom:4px;">Church</label>
                <select name="filter_church" style="padding:6px 10px;border:1px solid #ddd;border-radius:4px;max-width:220px;">
                    <option value="">All Churches</option>
                    <option value="-1" <?php selected($filter_church, -1); ?>>— No Church Assigned —</option>
                    <?php foreach ($term_map as $tid => $tname): ?>
                        <option value="<?php echo esc_attr($tid); ?>" <?php selected($filter_church, $tid); ?>>
                            <?php echo esc_html($tname); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label style="display:block;font-size:12px;font-weight:600;color:#555;margin-bottom:4px;">Status</label>
                <select name="filter_status" style="padding:6px 10px;border:1px solid #ddd;border-radius:4px;">
                    <option value="">All Statuses</option>
                    <option value="approved" <?php selected($filter_status, 'approved'); ?>>Approved</option>
                    <option value="pending"  <?php selected($filter_status, 'pending'); ?>>Pending</option>
                    <option value="rejected" <?php selected($filter_status, 'rejected'); ?>>Rejected</option>
                </select>
            </div>

            <div style="display:flex;gap:8px;">
                <button type="submit" class="button button-primary"
                        style="background:#1a3a52;border-color:#1a3a52;padding:6px 16px;">Filter</button>
                <a href="<?php echo esc_url($base_url); ?>" class="button" style="padding:6px 16px;">Reset</a>
            </div>
        </form>

        <?php if (empty($enriched)): ?>
            <p style="color:#666;font-style:italic;">No users found matching your filters.</p>
        <?php else: ?>

        <table class="wp-list-table widefat fixed striped"
               style="border-radius:6px;overflow:hidden;border:1px solid #ddd;">
            <thead>
                <tr style="background:#1a3a52;">
                    <?php
                        echo $th('display_name',    'Name');
                        echo $th('user_email',      'Email');
                        echo $th('role',            'Role');
                        echo $th('church',          'Church');
                        echo $th('status',          'Status',      'text-align:center;');
                        echo $th('user_registered', 'Registered',  'text-align:center;');
                    ?>
                    <th style="padding:12px 16px;color:#fff;font-weight:600;text-align:center;width:80px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($enriched as $row):
                    $user       = $row['user'];
                    $role_color = $role_colors[$row['role_slug']] ?? '#555';
                    $no_church  = empty($row['church_name']);

                    $status_styles = [
                        'approved' => 'background:#dcfce7;color:#166534;',
                        'pending'  => 'background:#fef9c3;color:#854d0e;',
                        'rejected' => 'background:#fee2e2;color:#991b1b;',
                    ];
                    $status_style = $status_styles[$row['approval']] ?? 'background:#f3f4f6;color:#6b7280;';
                    $status_label = $row['approval'] ? ucfirst($row['approval']) : '—';
                ?>
                <tr style="<?php echo $no_church ? 'background:#fffbeb;' : ''; ?>">

                    <td style="padding:11px 16px;">
                        <strong><?php echo esc_html($user->display_name); ?></strong>
                        <?php if ($row['mobile']): ?>
                            <br><span style="font-size:12px;color:#888;"><?php echo esc_html($row['mobile']); ?></span>
                        <?php endif; ?>
                        <?php if ($row['sms_failure']): ?>
                            <br><span style="display:inline-block;margin-top:5px;padding:3px 10px;border-radius:12px;
                                             font-size:12px;font-weight:600;background:#fee2e2;color:#991b1b;">SMS <?php echo car_sms_is_blocked( $row['mobile'] ) ? 'stopped' : 'failed'; ?></span>
                            <br><span style="font-size:12px;color:#991b1b;">
                                <?php echo esc_html(car_sms_failure_reason($row['sms_failure']['code']) . ' · ' . wp_date('M j, Y', $row['sms_failure']['time'])); ?>
                            </span>
                        <?php endif; ?>
                    </td>

                    <td style="padding:11px 16px;font-size:13px;">
                        <a href="mailto:<?php echo esc_attr($user->user_email); ?>" style="color:#2c5282;">
                            <?php echo esc_html($user->user_email); ?>
                        </a>
                    </td>

                    <td style="padding:11px 16px;">
                        <span style="display:inline-block;padding:3px 10px;border-radius:12px;font-size:12px;
                                     font-weight:600;background:<?php echo esc_attr($role_color); ?>22;
                                     color:<?php echo esc_attr($role_color); ?>;
                                     border:1px solid <?php echo esc_attr($role_color); ?>44;">
                            <?php echo esc_html($row['role_label']); ?>
                        </span>
                    </td>

                    <td style="padding:11px 16px;font-size:13px;">
                        <?php if ($no_church): ?>
                            <span style="color:#b45309;font-style:italic;">⚠ No church assigned</span>
                        <?php else: ?>
                            <?php echo esc_html($row['church_name']); ?>
                        <?php endif; ?>
                    </td>

                    <td style="padding:11px 16px;text-align:center;">
                        <span style="display:inline-block;padding:3px 10px;border-radius:12px;
                                     font-size:12px;font-weight:600;<?php echo $status_style; ?>">
                            <?php echo esc_html($status_label); ?>
                        </span>
                    </td>

                    <td style="padding:11px 16px;text-align:center;font-size:12px;color:#666;">
                        <?php echo esc_html(date('M j, Y', strtotime($user->user_registered))); ?>
                    </td>

                    <td style="padding:11px 16px;text-align:center;">
                        <a href="<?php echo esc_url(get_edit_user_link($user->ID)); ?>"
                           class="button button-small" style="font-size:12px;padding:3px 10px;">Edit</a>
                    </td>

                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php
            $no_church_count = count(array_filter($enriched, fn($r) => empty($r['church_name'])));
            $pending_count   = count(array_filter($enriched, fn($r) => $r['approval'] === 'pending'));
            $sms_failed_count = count(array_filter($enriched, fn($r) => $r['sms_failure']));
        ?>
        <?php if ($no_church_count || $pending_count || $sms_failed_count): ?>
        <div style="margin-top:16px;padding:12px 16px;background:#fff8e1;
                    border-left:4px solid #f59e0b;border-radius:4px;font-size:13px;">
            <?php if ($no_church_count): ?>
                <strong>⚠ <?php echo $no_church_count; ?> user<?php echo $no_church_count !== 1 ? 's' : ''; ?> with no church assigned</strong>
                — <a href="<?php echo esc_url(add_query_arg(['filter_church' => '-1'], $base_url)); ?>">View them</a>
                <?php if ($pending_count) echo ' &nbsp;|&nbsp; '; ?>
            <?php endif; ?>
            <?php if ($pending_count): ?>
                <strong>🕐 <?php echo $pending_count; ?> user<?php echo $pending_count !== 1 ? 's' : ''; ?> pending approval</strong>
                — <a href="<?php echo esc_url(admin_url('edit.php?post_type=attendance_report&page=car-approve-users')); ?>">Review them</a>
            <?php endif; ?>
            <?php if ($sms_failed_count): ?>
                <?php if ($no_church_count || $pending_count) echo ' &nbsp;|&nbsp; '; ?>
                <strong><?php echo $sms_failed_count; ?> user<?php echo $sms_failed_count !== 1 ? 's' : ''; ?> with failed SMS delivery</strong>
                — <a href="<?php echo esc_url(add_query_arg(['filter_sms' => 'failed'], $base_url)); ?>">View them</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php endif; ?>
    </div>
    <?php
}