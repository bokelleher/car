<?php
/**
 * District Reports Editor — annual menu visibility.
 *
 * The editor page (District Reports Editor) is only used during the May
 * reconciliation window. We surface it as a sub-item under "District" in
 * the District Admin Menu and under "My Church" in the District Church
 * Admin Menu on May 1, and remove it on June 1, recurring annually via
 * WP-Cron.
 *
 * Site timezone: America/Chicago.
 */

if (!defined('ABSPATH')) {
    exit;
}

const ETNDI_DRE_PAGE_ID    = 4676;
const ETNDI_DRE_PAGE_URL   = '/district-reports-editor/';
const ETNDI_DRE_LINK_LABEL = 'Reports Editor';

/**
 * Each entry: nav-menu term_id => the page ID of the menu item to nest
 * under. The parent menu item is resolved at runtime by matching object_id,
 * so a future rebuild of the parent doesn't break the nesting.
 *
 *   18  → District Admin Menu, nest under "District" (page 1935)
 *   231 → District Church Admin Menu, nest under "My Church" (page 1937)
 */
const ETNDI_DRE_MENU_PARENTS = [
    18  => 1935,
    231 => 1937,
];

const ETNDI_DRE_SHOW_HOOK = 'etndi_dre_show_menu';
const ETNDI_DRE_HIDE_HOOK = 'etndi_dre_hide_menu';

/**
 * Add a 'yearly' cron schedule (WordPress doesn't ship with one).
 */
add_filter('cron_schedules', function ($schedules) {
    if (!isset($schedules['yearly'])) {
        $schedules['yearly'] = [
            'interval' => YEAR_IN_SECONDS,
            'display'  => __('Once Yearly'),
        ];
    }
    return $schedules;
});

/**
 * Next UTC timestamp for a given month/day at 00:05 in site timezone.
 * If that moment already passed this year, returns next year.
 */
function etndi_dre_next_run($month, $day) {
    $tz   = wp_timezone();
    $now  = new DateTimeImmutable('now', $tz);
    $year = (int) $now->format('Y');
    $cand = new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:05:00', $year, $month, $day), $tz);
    if ($cand <= $now) {
        $cand = $cand->modify('+1 year');
    }
    return $cand->getTimestamp();
}

/**
 * Ensure both annual events are scheduled. Idempotent.
 */
add_action('init', function () {
    if (!wp_next_scheduled(ETNDI_DRE_SHOW_HOOK)) {
        wp_schedule_event(etndi_dre_next_run(5, 1), 'yearly', ETNDI_DRE_SHOW_HOOK);
    }
    if (!wp_next_scheduled(ETNDI_DRE_HIDE_HOOK)) {
        wp_schedule_event(etndi_dre_next_run(6, 1), 'yearly', ETNDI_DRE_HIDE_HOOK);
    }
});

/**
 * Show handler — add nested menu item to each target menu if missing.
 */
function etndi_dre_show_menu_items() {
    foreach (ETNDI_DRE_MENU_PARENTS as $menu_id => $parent_object_id) {
        if (etndi_dre_find_menu_item($menu_id)) {
            continue; // already present
        }
        $parent_item_id = etndi_dre_find_item_by_object($menu_id, $parent_object_id);
        wp_update_nav_menu_item($menu_id, 0, [
            'menu-item-title'     => ETNDI_DRE_LINK_LABEL,
            'menu-item-object'    => 'page',
            'menu-item-object-id' => ETNDI_DRE_PAGE_ID,
            'menu-item-type'      => 'post_type',
            'menu-item-status'    => 'publish',
            'menu-item-parent-id' => $parent_item_id, // 0 if parent not found → top-level fallback
            'menu-item-position'  => 0,               // append
        ]);
    }
}
add_action(ETNDI_DRE_SHOW_HOOK, 'etndi_dre_show_menu_items');

/**
 * Hide handler — remove our menu item from each target menu if present.
 */
function etndi_dre_hide_menu_items() {
    foreach (array_keys(ETNDI_DRE_MENU_PARENTS) as $menu_id) {
        while (($item_id = etndi_dre_find_menu_item($menu_id)) !== 0) {
            wp_delete_post($item_id, true);
        }
    }
}
add_action(ETNDI_DRE_HIDE_HOOK, 'etndi_dre_hide_menu_items');

/**
 * Find existing menu item pointing at the editor page within $menu_id.
 */
function etndi_dre_find_menu_item($menu_id) {
    return etndi_dre_find_item_by_object($menu_id, ETNDI_DRE_PAGE_ID);
}

/**
 * Find the menu-item post ID in $menu_id whose object_id matches $page_id.
 * Returns 0 if not found.
 */
function etndi_dre_find_item_by_object($menu_id, $page_id) {
    $items = wp_get_nav_menu_items($menu_id, ['post_status' => 'any']);
    if (!$items) {
        return 0;
    }
    foreach ($items as $item) {
        if ((int) $item->object_id === (int) $page_id && $item->object === 'page') {
            return (int) $item->ID;
        }
    }
    return 0;
}
