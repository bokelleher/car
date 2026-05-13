<?php
// Register custom roles
function car_add_custom_roles() {
    add_role('district_admin', 'District Admin', [
        'read' => true,
        'edit_posts' => false,
        'car_manage_churches' => true,
    ]);
    add_role('church_admin', 'Church Admin', [
        'read' => true,
        'edit_posts' => false,
        'car_manage_users' => true,
    ]);
    add_role('church_reporter', 'Church Reporter', [
        'read' => true,
        'edit_attendance_reports' => true,
    ]);
    add_role('church_viewer', 'Church Viewer', [
        'read' => true,
    ]);
    // Combined role: can report/edit their own church AND view district-wide totals
    add_role('district_church_admin', 'District Church Admin', [
        'read'                   => true,
        'edit_posts'             => false,
        'car_manage_churches'    => true,  // district-level access
        'car_manage_users'       => true,  // church-level access
        'edit_attendance_reports' => true,
    ]);
}
register_activation_hook(__FILE__, 'car_add_custom_roles');

// Also ensure the role exists on every init (handles post-activation upgrades)
add_action('init', function() {
    if (!get_role('district_church_admin')) {
        add_role('district_church_admin', 'District Church Admin', [
            'read'                    => true,
            'edit_posts'              => false,
            'car_manage_churches'     => true,
            'car_manage_users'        => true,
            'edit_attendance_reports' => true,
        ]);
    }
});
