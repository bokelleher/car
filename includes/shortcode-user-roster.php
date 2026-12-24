<?php
/**
 * Frontend User Roster Shortcode
 *
 * Usage: [car_user_roster]
 *
 * View-only roster for district_admin and district_church_admin roles.
 * Mirrors the admin backend roster with full filtering and sorting,
 * but with no edit actions.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

add_shortcode( 'car_user_roster', 'car_user_roster_shortcode' );

function car_user_roster_shortcode(): string {

    // ── Access control ────────────────────────────────────────────────────────
    if ( ! is_user_logged_in() ) {
        return '<p class="car-roster-notice">You must be logged in to view the user roster.</p>';
    }

    $current_user = wp_get_current_user();
    $allowed      = [ 'district_admin', 'district_church_admin', 'administrator' ];

    if ( ! array_intersect( $allowed, (array) $current_user->roles ) ) {
        return '<p class="car-roster-notice">You do not have permission to view this page.</p>';
    }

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

    // ── Read GET params ───────────────────────────────────────────────────────
    $filter_role   = isset( $_GET['filter_role'] )   ? sanitize_text_field( $_GET['filter_role'] )   : '';
    $filter_church = isset( $_GET['filter_church'] ) ? intval( $_GET['filter_church'] )              : 0;
    $filter_status = isset( $_GET['filter_status'] ) ? sanitize_text_field( $_GET['filter_status'] ) : '';
    $filter_sms    = isset( $_GET['filter_sms'] ) && $_GET['filter_sms'] === 'failed';
    $search        = isset( $_GET['s'] )             ? sanitize_text_field( $_GET['s'] )             : '';
    $orderby       = isset( $_GET['orderby'] )       ? sanitize_text_field( $_GET['orderby'] )       : 'display_name';
    $order         = ( isset( $_GET['order'] ) && strtolower( $_GET['order'] ) === 'desc' ) ? 'desc' : 'asc';

    $native_sort_cols = [ 'display_name', 'user_email', 'user_registered' ];
    $php_sort_cols    = [ 'role', 'church', 'status' ];

    // ── WP_User_Query ─────────────────────────────────────────────────────────
    $query_args = [
        'number'  => -1,
        'orderby' => in_array( $orderby, $native_sort_cols ) ? $orderby : 'display_name',
        'order'   => strtoupper( $order ),
    ];

    if ( $filter_role ) {
        $query_args['role'] = $filter_role;
    } else {
        $query_args['role__in'] = array_keys( $role_labels );
    }

    if ( $search ) {
        $query_args['search']         = '*' . $search . '*';
        $query_args['search_columns'] = [ 'display_name', 'user_email', 'user_login' ];
    }

    if ( $filter_church > 0 && $filter_status ) {
        $query_args['meta_query'] = [
            'relation' => 'AND',
            [ 'key' => 'assigned_church', 'value' => $filter_church ],
            [ 'key' => 'approval_status', 'value' => $filter_status ],
        ];
    } elseif ( $filter_church > 0 ) {
        $query_args['meta_key']   = 'assigned_church';
        $query_args['meta_value'] = $filter_church;
    } elseif ( $filter_status ) {
        $query_args['meta_key']   = 'approval_status';
        $query_args['meta_value'] = $filter_status;
    }

    $users = ( new WP_User_Query( $query_args ) )->get_results();

    // ── Church term map ───────────────────────────────────────────────────────
    $all_terms = get_terms( [ 'taxonomy' => 'church', 'hide_empty' => false, 'orderby' => 'name' ] );
    $term_map  = [];
    if ( ! is_wp_error( $all_terms ) ) {
        foreach ( $all_terms as $t ) $term_map[ $t->term_id ] = $t->name;
    }

    // ── Enrich users ──────────────────────────────────────────────────────────
    $enriched = [];
    foreach ( $users as $user ) {
        $church_id   = (int) get_user_meta( $user->ID, 'assigned_church', true );
        $church_name = ( $church_id && isset( $term_map[ $church_id ] ) ) ? $term_map[ $church_id ] : '';
        $approval    = get_user_meta( $user->ID, 'approval_status', true ) ?: '';
        $mobile      = get_user_meta( $user->ID, 'mobile_phone', true )    ?: '';

        $user_role = '';
        foreach ( array_keys( $role_labels ) as $r ) {
            if ( in_array( $r, (array) $user->roles ) ) { $user_role = $r; break; }
        }

        $enriched[] = [
            'user'        => $user,
            'church_id'   => $church_id,
            'church_name' => $church_name,
            'approval'    => $approval,
            'mobile'      => $mobile,
            'sms_failure' => car_sms_get_failure( $mobile ),
            'role_slug'   => $user_role,
            'role_label'  => $role_labels[ $user_role ] ?? implode( ', ', $user->roles ),
        ];
    }

    if ( $filter_church === -1 ) {
        $enriched = array_values( array_filter( $enriched, fn( $r ) => empty( $r['church_name'] ) ) );
    }
    if ( $filter_sms ) {
        $enriched = array_values( array_filter( $enriched, fn( $r ) => $r['sms_failure'] ) );
    }

    // ── PHP sort ──────────────────────────────────────────────────────────────
    if ( in_array( $orderby, $php_sort_cols ) ) {
        usort( $enriched, function( $a, $b ) use ( $orderby, $order ) {
            switch ( $orderby ) {
                case 'role':   $va = $a['role_label'];  $vb = $b['role_label'];  break;
                case 'church': $va = $a['church_name']; $vb = $b['church_name']; break;
                case 'status': $va = $a['approval'];    $vb = $b['approval'];    break;
                default:       $va = $vb = '';
            }
            $cmp = strcasecmp( $va, $vb );
            return $order === 'desc' ? -$cmp : $cmp;
        } );
    }

    // ── URL helpers ───────────────────────────────────────────────────────────
    $base_url = get_permalink() ?: ( home_url( add_query_arg( [] ) ) );
    $base_url = strtok( $base_url, '?' ); // strip existing query string

    $current_params = array_filter( [
        'filter_role'   => $filter_role,
        'filter_church' => $filter_church ?: '',
        'filter_status' => $filter_status,
        'filter_sms'    => $filter_sms ? 'failed' : '',
        's'             => $search,
    ] );

    $sort_url = function( $col ) use ( $orderby, $order, $base_url, $current_params ) {
        $new_order = ( $col === $orderby && $order === 'asc' ) ? 'desc' : 'asc';
        return esc_url( add_query_arg( array_merge( $current_params, [ 'orderby' => $col, 'order' => $new_order ] ), $base_url ) );
    };

    $sort_icon = function( $col ) use ( $orderby, $order ) {
        if ( $col !== $orderby ) return '<span class="car-sort-icon inactive">⇅</span>';
        return $order === 'asc'
            ? '<span class="car-sort-icon">▲</span>'
            : '<span class="car-sort-icon">▼</span>';
    };

    $user_count     = count( $enriched );
    $no_church_count = count( array_filter( $enriched, fn( $r ) => empty( $r['church_name'] ) ) );
    $pending_count   = count( array_filter( $enriched, fn( $r ) => $r['approval'] === 'pending' ) );
    $sms_failed_count = count( array_filter( $enriched, fn( $r ) => $r['sms_failure'] ) );

    // ── Output ────────────────────────────────────────────────────────────────
    ob_start();
    ?>
    <div class="car-roster-wrap">

        <style>
            .car-roster-wrap {
                font-family: 'Segoe UI', system-ui, sans-serif;
                color: #1e293b;
                max-width: 100%;
            }
            .car-roster-header {
                display: flex;
                align-items: baseline;
                gap: 12px;
                margin-bottom: 24px;
            }
            .car-roster-header h2 {
                font-size: 1.6em;
                font-weight: 700;
                color: #1a3a52;
                margin: 0;
            }
            .car-roster-count {
                font-size: 13px;
                color: #64748b;
                font-weight: 400;
            }

            /* ── Filter bar ── */
            .car-roster-filters {
                display: flex;
                flex-wrap: wrap;
                gap: 12px;
                align-items: flex-end;
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                border-radius: 8px;
                padding: 16px 20px;
                margin-bottom: 20px;
            }
            .car-roster-filters label {
                display: block;
                font-size: 11px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                color: #64748b;
                margin-bottom: 5px;
            }
            .car-roster-filters input[type="text"],
            .car-roster-filters select {
                padding: 7px 11px;
                border: 1px solid #cbd5e1;
                border-radius: 6px;
                font-size: 13px;
                color: #1e293b;
                background: #fff;
                min-width: 160px;
            }
            .car-roster-filters input[type="text"]:focus,
            .car-roster-filters select:focus {
                outline: none;
                border-color: #1a3a52;
                box-shadow: 0 0 0 3px rgba(26,58,82,0.1);
            }
            .car-filter-btn {
                padding: 7px 18px;
                background: #1a3a52;
                color: #fff;
                border: none;
                border-radius: 6px;
                font-size: 13px;
                font-weight: 600;
                cursor: pointer;
                text-decoration: none;
                display: inline-block;
            }
            .car-filter-btn:hover { background: #2c5282; }
            .car-reset-btn {
                padding: 7px 14px;
                background: transparent;
                color: #64748b;
                border: 1px solid #cbd5e1;
                border-radius: 6px;
                font-size: 13px;
                cursor: pointer;
                text-decoration: none;
                display: inline-block;
            }
            .car-reset-btn:hover { background: #f1f5f9; color: #1e293b; }

            /* ── Table ── */
            .car-roster-table-wrap {
                overflow-x: auto;
                border-radius: 8px;
                border: 1px solid #e2e8f0;
                box-shadow: 0 1px 4px rgba(0,0,0,0.06);
            }
            .car-roster-table {
                width: 100%;
                border-collapse: collapse;
                font-size: 13.5px;
            }
            .car-roster-table thead tr {
                background: #1a3a52;
            }
            .car-roster-table thead th {
                padding: 13px 16px;
                color: #fff;
                font-weight: 600;
                font-size: 12px;
                text-transform: uppercase;
                letter-spacing: 0.04em;
                white-space: nowrap;
                text-align: left;
            }
            .car-roster-table thead th a {
                color: #fff;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 4px;
            }
            .car-roster-table thead th a:hover { color: #93c5fd; }
            .car-sort-icon { font-size: 10px; }
            .car-sort-icon.inactive { color: rgba(255,255,255,0.4); }

            .car-roster-table tbody tr {
                border-bottom: 1px solid #f1f5f9;
                transition: background 0.12s;
            }
            .car-roster-table tbody tr:hover { background: #f8fafc; }
            .car-roster-table tbody tr:last-child { border-bottom: none; }
            .car-roster-table tbody tr.car-row-warn { background: #fffbeb; }
            .car-roster-table tbody tr.car-row-warn:hover { background: #fef3c7; }

            .car-roster-table td {
                padding: 11px 16px;
                vertical-align: middle;
            }
            .car-cell-name strong { display: block; color: #1e293b; }
            .car-cell-name .car-mobile { font-size: 12px; color: #94a3b8; margin-top: 2px; }
            .car-cell-email a { color: #2c5282; text-decoration: none; font-size: 13px; }
            .car-cell-email a:hover { text-decoration: underline; }

            /* ── Badges ── */
            .car-badge {
                display: inline-block;
                padding: 3px 10px;
                border-radius: 20px;
                font-size: 11.5px;
                font-weight: 600;
                white-space: nowrap;
            }
            .car-badge-status-approved { background: #dcfce7; color: #166534; }
            .car-badge-status-pending  { background: #fef9c3; color: #854d0e; }
            .car-badge-status-rejected { background: #fee2e2; color: #991b1b; }
            .car-badge-status-empty    { background: #f3f4f6; color: #6b7280; }
            .car-badge-sms-failed { background: #fee2e2; color: #991b1b; margin-top: 5px; }
            .car-sms-reason { font-size: 11.5px; color: #991b1b; margin-top: 3px; }
            .car-no-church { color: #b45309; font-style: italic; font-size: 13px; }

            .car-cell-registered { color: #64748b; font-size: 12px; white-space: nowrap; }

            /* ── Alert bar ── */
            .car-roster-alert {
                margin-top: 16px;
                padding: 12px 18px;
                background: #fff8e1;
                border-left: 4px solid #f59e0b;
                border-radius: 4px;
                font-size: 13px;
                color: #1e293b;
            }
            .car-roster-alert a { color: #2c5282; }

            /* ── Empty state ── */
            .car-roster-empty {
                padding: 48px 20px;
                text-align: center;
                color: #94a3b8;
                font-style: italic;
            }

            /* ── Notice ── */
            .car-roster-notice {
                padding: 14px 18px;
                background: #fee2e2;
                color: #991b1b;
                border-radius: 6px;
                font-size: 14px;
            }

            @media (max-width: 768px) {
                .car-roster-filters { flex-direction: column; align-items: stretch; }
                .car-roster-filters input[type="text"],
                .car-roster-filters select { min-width: 100%; width: 100%; }
                .car-roster-table { font-size: 12px; }
                .car-roster-table td, .car-roster-table th { padding: 9px 10px; }
            }
        </style>

        <div class="car-roster-header">
            <h2>User Roster</h2>
            <span class="car-roster-count"><?php echo $user_count; ?> user<?php echo $user_count !== 1 ? 's' : ''; ?></span>
        </div>

        <?php /* ── Filter bar ── */ ?>
        <form method="GET" action="<?php echo esc_url( $base_url ); ?>" class="car-roster-filters">
            <input type="hidden" name="orderby" value="<?php echo esc_attr( $orderby ); ?>">
            <input type="hidden" name="order"   value="<?php echo esc_attr( $order ); ?>">

            <div>
                <label for="car-roster-search">Search</label>
                <input type="text" id="car-roster-search" name="s"
                       value="<?php echo esc_attr( $search ); ?>"
                       placeholder="Name or email…">
            </div>

            <div>
                <label for="car-roster-role">Role</label>
                <select id="car-roster-role" name="filter_role">
                    <option value="">All Roles</option>
                    <?php foreach ( $role_labels as $slug => $label ) : ?>
                        <option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $filter_role, $slug ); ?>>
                            <?php echo esc_html( $label ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="car-roster-church">Church</label>
                <select id="car-roster-church" name="filter_church">
                    <option value="">All Churches</option>
                    <option value="-1" <?php selected( $filter_church, -1 ); ?>>— No Church Assigned —</option>
                    <?php foreach ( $term_map as $tid => $tname ) : ?>
                        <option value="<?php echo esc_attr( $tid ); ?>" <?php selected( $filter_church, $tid ); ?>>
                            <?php echo esc_html( $tname ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="car-roster-status">Status</label>
                <select id="car-roster-status" name="filter_status">
                    <option value="">All Statuses</option>
                    <option value="approved" <?php selected( $filter_status, 'approved' ); ?>>Approved</option>
                    <option value="pending"  <?php selected( $filter_status, 'pending' ); ?>>Pending</option>
                    <option value="rejected" <?php selected( $filter_status, 'rejected' ); ?>>Rejected</option>
                </select>
            </div>

            <div style="display:flex;gap:8px;align-items:flex-end;">
                <button type="submit" class="car-filter-btn">Filter</button>
                <a href="<?php echo esc_url( $base_url ); ?>" class="car-reset-btn">Reset</a>
            </div>
        </form>

        <?php if ( empty( $enriched ) ) : ?>
            <div class="car-roster-empty">No users found matching your filters.</div>
        <?php else : ?>

        <div class="car-roster-table-wrap">
            <table class="car-roster-table">
                <thead>
                    <tr>
                        <th><a href="<?php echo $sort_url( 'display_name' ); ?>">Name <?php echo $sort_icon( 'display_name' ); ?></a></th>
                        <th><a href="<?php echo $sort_url( 'user_email' ); ?>">Email <?php echo $sort_icon( 'user_email' ); ?></a></th>
                        <th><a href="<?php echo $sort_url( 'role' ); ?>">Role <?php echo $sort_icon( 'role' ); ?></a></th>
                        <th><a href="<?php echo $sort_url( 'church' ); ?>">Church <?php echo $sort_icon( 'church' ); ?></a></th>
                        <th style="text-align:center;"><a href="<?php echo $sort_url( 'status' ); ?>">Status <?php echo $sort_icon( 'status' ); ?></a></th>
                        <th style="text-align:center;"><a href="<?php echo $sort_url( 'user_registered' ); ?>">Registered <?php echo $sort_icon( 'user_registered' ); ?></a></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $enriched as $row ) :
                        $user        = $row['user'];
                        $role_color  = $role_colors[ $row['role_slug'] ] ?? '#555';
                        $no_church   = empty( $row['church_name'] );

                        $status_class = match ( $row['approval'] ) {
                            'approved' => 'car-badge-status-approved',
                            'pending'  => 'car-badge-status-pending',
                            'rejected' => 'car-badge-status-rejected',
                            default    => 'car-badge-status-empty',
                        };
                        $status_label = $row['approval'] ? ucfirst( $row['approval'] ) : '—';
                    ?>
                    <tr class="<?php echo $no_church ? 'car-row-warn' : ''; ?>">

                        <td class="car-cell-name">
                            <strong><?php echo esc_html( $user->display_name ); ?></strong>
                            <?php if ( $row['mobile'] ) : ?>
                                <div class="car-mobile"><?php echo esc_html( $row['mobile'] ); ?></div>
                            <?php endif; ?>
                            <?php if ( $row['sms_failure'] ) : ?>
                                <span class="car-badge car-badge-sms-failed">SMS <?php echo car_sms_is_blocked( $row['mobile'] ) ? 'stopped' : 'failed'; ?></span>
                                <div class="car-sms-reason">
                                    <?php echo esc_html( car_sms_failure_reason( $row['sms_failure']['code'] ) . ' · ' . wp_date( 'M j, Y', $row['sms_failure']['time'] ) ); ?>
                                </div>
                            <?php endif; ?>
                        </td>

                        <td class="car-cell-email">
                            <a href="mailto:<?php echo esc_attr( $user->user_email ); ?>">
                                <?php echo esc_html( $user->user_email ); ?>
                            </a>
                        </td>

                        <td>
                            <span class="car-badge" style="
                                background: <?php echo esc_attr( $role_color ); ?>1a;
                                color: <?php echo esc_attr( $role_color ); ?>;
                                border: 1px solid <?php echo esc_attr( $role_color ); ?>44;
                            ">
                                <?php echo esc_html( $row['role_label'] ); ?>
                            </span>
                        </td>

                        <td>
                            <?php if ( $no_church ) : ?>
                                <span class="car-no-church">⚠ No church assigned</span>
                            <?php else : ?>
                                <?php echo esc_html( $row['church_name'] ); ?>
                            <?php endif; ?>
                        </td>

                        <td style="text-align:center;">
                            <span class="car-badge <?php echo $status_class; ?>">
                                <?php echo esc_html( $status_label ); ?>
                            </span>
                        </td>

                        <td class="car-cell-registered" style="text-align:center;">
                            <?php echo esc_html( date( 'M j, Y', strtotime( $user->user_registered ) ) ); ?>
                        </td>

                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ( $no_church_count || $pending_count || $sms_failed_count ) : ?>
        <div class="car-roster-alert">
            <?php if ( $no_church_count ) : ?>
                <strong>⚠ <?php echo $no_church_count; ?> user<?php echo $no_church_count !== 1 ? 's' : ''; ?> with no church assigned</strong>
                — <a href="<?php echo esc_url( add_query_arg( [ 'filter_church' => '-1' ], $base_url ) ); ?>">View them</a>
                <?php if ( $pending_count ) echo ' &nbsp;|&nbsp; '; ?>
            <?php endif; ?>
            <?php if ( $pending_count ) : ?>
                <strong>🕐 <?php echo $pending_count; ?> user<?php echo $pending_count !== 1 ? 's' : ''; ?> pending approval</strong>
                — <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=attendance_report&page=car-approve-users' ) ); ?>">Review in admin</a>
            <?php endif; ?>
            <?php if ( $sms_failed_count ) : ?>
                <?php if ( $no_church_count || $pending_count ) echo ' &nbsp;|&nbsp; '; ?>
                <strong><?php echo $sms_failed_count; ?> user<?php echo $sms_failed_count !== 1 ? 's' : ''; ?> with failed SMS delivery</strong>
                — <a href="<?php echo esc_url( add_query_arg( [ 'filter_sms' => 'failed' ], $base_url ) ); ?>">View them</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php endif; ?>
    </div>
    <?php

    return ob_get_clean();
}