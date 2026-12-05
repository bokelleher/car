<?php
/**
 * District Reports Editor — permanent menu entry.
 *
 * Nests "Reports Editor" under the "District" top-level item in both
 * menus (the item linked to /district-dashboard/, page 1935):
 *   - District Admin Menu (menu 18)
 *   - District Church Admin Menu (menu 231)
 *
 * Previously surfaced only in May via WP-Cron. District Church Admin
 * (e.g. Mary Cobb) now needs year-round access to review and correct
 * attendance reports across all churches, so the item is always present.
 *
 * On init we:
 *   1. Clear any legacy show/hide cron events.
 *   2. Ensure the nested menu item exists in each target menu (idempotent).
 */

if (!defined('ABSPATH')) {
    exit;
}

const ETNDI_DRE_PAGE_ID    = 4676;
const ETNDI_DRE_PAGE_URL   = '/district-reports-editor/';
const ETNDI_DRE_LINK_LABEL = 'Reports Editor';

/**
 * menu term_id => parent menu item's object_id (the page it points at).
 * Both menus nest under the item linked to the District Dashboard page.
 */
const ETNDI_DRE_MENU_PARENTS = [
    18  => 1935,
    231 => 1935,
];

// Legacy hook names, kept so we can clear any still-scheduled events.
const ETNDI_DRE_SHOW_HOOK = 'etndi_dre_show_menu';
const ETNDI_DRE_HIDE_HOOK = 'etndi_dre_hide_menu';

add_action('init', function () {
    // Clear legacy May/June cron schedule if present.
    wp_clear_scheduled_hook(ETNDI_DRE_SHOW_HOOK);
    wp_clear_scheduled_hook(ETNDI_DRE_HIDE_HOOK);

    etndi_dre_ensure_menu_items();
});

/**
 * Ensure the Reports Editor menu item exists under its configured parent
 * in each target menu. Idempotent — safe to run on every init.
 */
function etndi_dre_ensure_menu_items() {
    foreach (ETNDI_DRE_MENU_PARENTS as $menu_id => $parent_object_id) {
        if (etndi_dre_find_menu_item($menu_id)) {
            continue;
        }
        $parent_item_id = etndi_dre_find_item_by_object($menu_id, $parent_object_id);
        wp_update_nav_menu_item($menu_id, 0, [
            'menu-item-title'     => ETNDI_DRE_LINK_LABEL,
            'menu-item-object'    => 'page',
            'menu-item-object-id' => ETNDI_DRE_PAGE_ID,
            'menu-item-type'      => 'post_type',
            'menu-item-status'    => 'publish',
            'menu-item-parent-id' => $parent_item_id,
            'menu-item-position'  => 0,
        ]);
    }
}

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
