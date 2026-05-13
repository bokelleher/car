<?php
/**
 * AJAX Handler for Church Dashboard Reports
 * 
 * Provides JSON endpoint for fetching attendance reports
 * 
 * @package ChurchAttendanceReports
 * @since 1.1.5
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * AJAX handler to fetch all reports as JSON
 * Used by the church dashboard to populate the reports table
 */
function car_fetch_reports_json() {
    // Must be logged in
    if (!is_user_logged_in()) {
        wp_send_json_error('Not logged in', 401);
        return;
    }

    $user  = wp_get_current_user();
    $roles = (array) $user->roles;

    $is_district = in_array('district_admin', $roles) ||
                   in_array('district_church_admin', $roles) ||
                   current_user_can('administrator');

    $is_church_level = in_array('church_admin', $roles) ||
                       in_array('church_reporter', $roles) ||
                       in_array('church_viewer', $roles);

    if (!$is_district && !$is_church_level) {
        wp_send_json_error('Permission denied', 403);
        return;
    }

    // District-level roles see all reports; church-level roles see only their church
    $args = array(
        'post_type'      => 'attendance_report',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'meta_value',
        'meta_key'       => 'attendance_date',
        'order'          => 'DESC',
    );

    if (!$is_district) {
        $assigned_church = get_user_meta($user->ID, 'assigned_church', true);
        if (!$assigned_church) {
            wp_send_json_error('No church assigned to your account', 403);
            return;
        }
        $args['meta_query'] = array(
            array(
                'key'   => 'church',
                'value' => $assigned_church,
            ),
        );
    }

    $query = new WP_Query($args);
    $reports = array();
    
    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $post_id = get_the_ID();
            
            // Get all the meta data
            $church_id = get_post_meta($post_id, 'church', true);
            $attendance_date = get_post_meta($post_id, 'attendance_date', true);
            $in_person = get_post_meta($post_id, 'attendance_in_person', true);
            $online = get_post_meta($post_id, 'attendance_online', true);
            $discipleship = get_post_meta($post_id, 'attendance_discipleship', true);
            $acl = get_post_meta($post_id, 'attendance_acl', true);
            $baptisms = get_post_meta($post_id, 'attendance_baptisms', true);
            $salvations = get_post_meta($post_id, 'attendance_salvations', true);
            $new_members = get_post_meta($post_id, 'attendance_new_members', true);
            $total = get_post_meta($post_id, 'attendance_total', true);
            $submitted_by = get_post_meta($post_id, 'submitted_by', true);
            $submitted_at = get_post_meta($post_id, 'submitted_at', true);
            $report_month = get_post_meta($post_id, 'report_month', true);
            $version_history = get_post_meta($post_id, 'version_history', true);
            
            // Build the report object
            $report = array(
                'id' => $post_id,
                'church_id' => intval($church_id),
                'attendance_date' => $attendance_date,
                'report_month' => $report_month,
                'in_person' => intval($in_person),
                'online' => intval($online),
                'discipleship' => intval($discipleship),
                'acl' => intval($acl),
                'baptisms' => intval($baptisms),
                'salvations' => intval($salvations),
                'new_members' => intval($new_members),
                'total' => intval($total),
                'submitted_by' => $submitted_by,
                'submitted_at' => $submitted_at,
                'versions' => is_array($version_history) ? $version_history : array()
            );
            
            $reports[] = $report;
        }
        wp_reset_postdata();
    }
    
    // Return JSON response
    wp_send_json($reports);
}

// Register AJAX handlers — nopriv removed: report data requires login
add_action('wp_ajax_car_fetch_reports_json', 'car_fetch_reports_json');

/**
 * AJAX handler to update attendance report
 * Used by the church dashboard to save inline edits
 */
function car_update_attendance() {
    // Security check
    if (!is_user_logged_in()) {
        wp_send_json_error('Not logged in');
        return;
    }
    
    $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
    
    if (!$post_id) {
        wp_send_json_error('Invalid post ID');
        return;
    }
    
    // Check if post exists and user has permission
    $post = get_post($post_id);
    if (!$post || $post->post_type !== 'attendance_report') {
        wp_send_json_error('Invalid post');
        return;
    }
    
    // Check user permissions
    $user = wp_get_current_user();
    $can_edit = in_array('church_admin', $user->roles) ||
                in_array('church_reporter', $user->roles) ||
                in_array('district_church_admin', $user->roles) ||
                current_user_can('edit_attendance_reports');

    if (!$can_edit) {
        wp_send_json_error('Permission denied');
        return;
    }

    // Get the attendance values
    $in_person    = isset($_POST['in_person'])    ? intval($_POST['in_person'])    : 0;
    $online       = isset($_POST['online'])       ? intval($_POST['online'])       : 0;
    $discipleship = isset($_POST['discipleship']) ? intval($_POST['discipleship']) : 0;
    $acl          = isset($_POST['acl'])          ? intval($_POST['acl'])          : 0;
    $baptisms     = isset($_POST['baptisms'])     ? intval($_POST['baptisms'])     : 0;
    $salvations   = isset($_POST['salvations'])   ? intval($_POST['salvations'])   : 0;
    $new_members  = isset($_POST['new_members'])  ? intval($_POST['new_members'])  : 0;
    $username     = isset($_POST['username'])     ? sanitize_text_field($_POST['username']) : $user->user_login;

    // Total = attendance averages only (baptisms/salvations/new_members are separate counts)
    $total = $in_person + $online + $discipleship + $acl;

    // Get current version history
    $version_history = get_post_meta($post_id, 'version_history', true);
    if (!is_array($version_history)) {
        $version_history = array();
    }

    // Add new version to history
    $version_history[] = array(
        'user'         => $username,
        'timestamp'    => current_time('mysql'),
        'in_person'    => $in_person,
        'online'       => $online,
        'discipleship' => $discipleship,
        'acl'          => $acl,
        'baptisms'     => $baptisms,
        'salvations'   => $salvations,
        'new_members'  => $new_members,
        'total'        => $total,
    );

    // Update the post meta
    update_post_meta($post_id, 'attendance_in_person',    $in_person);
    update_post_meta($post_id, 'attendance_online',       $online);
    update_post_meta($post_id, 'attendance_discipleship', $discipleship);
    update_post_meta($post_id, 'attendance_acl',          $acl);
    update_post_meta($post_id, 'attendance_baptisms',     $baptisms);
    update_post_meta($post_id, 'attendance_salvations',   $salvations);
    update_post_meta($post_id, 'attendance_new_members',  $new_members);
    update_post_meta($post_id, 'attendance_total',        $total);
    update_post_meta($post_id, 'version_history',         $version_history);

    // Touch the post modified time so page caches know the content changed,
    // and clear WordPress's internal object cache for this post.
    wp_update_post(['ID' => $post_id, 'post_modified' => current_time('mysql')]);
    clean_post_cache($post_id);

    // Purge page-level caches for the district dashboard URL.
    // Supports WP Fastest Cache, W3 Total Cache, WP Super Cache, WP-Optimize,
    // LiteSpeed Cache, and Nginx Helper via their respective hooks/functions.
    $district_url = home_url('/district-dashboard/');
    car_purge_page_cache($district_url);

    // Return success
    wp_send_json_success(array(
        'message' => 'Report updated successfully',
        'post_id' => $post_id,
        'total' => $total
    ));
}

// Register the update handler — nopriv removed: edits require login
add_action('wp_ajax_car_update_attendance', 'car_update_attendance');

/**
 * Purge a specific page URL from common WordPress page cache plugins.
 * Called after attendance reports are edited so the district dashboard
 * reflects updated numbers immediately without a manual cache flush.
 *
 * @param string $url Full URL of the page to purge.
 */
function car_purge_page_cache($url) {
    // WP-Optimize — purge just the district dashboard URL, not the whole site
    if (class_exists('WPO_Page_Cache')) {
        WPO_Page_Cache::delete_single_post_cache(url_to_postid($url));
    } elseif (function_exists('wpo_cache_flush')) {
        wpo_cache_flush();
    }

    // WP Fastest Cache
    if (function_exists('wpfc_clear_post_cache_by_url')) {
        wpfc_clear_post_cache_by_url($url);
    }

    // W3 Total Cache
    if (function_exists('w3tc_pgcache_flush_url')) {
        w3tc_pgcache_flush_url($url);
    }

    // WP Super Cache
    if (function_exists('wp_cache_post_change')) {
        $post = get_page_by_path(trim(parse_url($url, PHP_URL_PATH), '/'));
        if ($post) wp_cache_post_change($post->ID);
    }

    // LiteSpeed Cache
    do_action('litespeed_purge_url', $url);

    // Nginx Helper
    do_action('rt_nginx_helper_purge_url', $url);

    // Cloudflare / generic purge hook other plugins may listen to
    do_action('car_after_report_updated', $url);
}