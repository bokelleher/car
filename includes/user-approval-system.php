<?php
/**
 * User Approval System for Access Request Form
 * 
 * Handles:
 * - Creating disabled user stubs from Gravity Forms submissions
 * - Admin approval queue
 * - Email + SMS notifications on approval
 * - Blocking login for non-approved users
 * - Preventing re-registration of rejected users
 * 
 * Installation:
 * 1. Place in: /wp-content/plugins/church-attendance-reports/includes/
 * 2. Add to main plugin file: require_once plugin_dir_path(__FILE__) . 'includes/user-approval-system.php';
 */

// Form configuration
define('ACCESS_REQUEST_FORM_ID', 1);
define('FIELD_NAME', 1);
define('FIELD_EMAIL', 2);
define('FIELD_MOBILE', 5);
define('FIELD_CHURCH', 21);
define('FIELD_ROLE', 16);

// Debug: Confirm file is loaded
error_log('CAR: user-approval-system.php loaded successfully');

/**
 * Migrate hardcoded Clearstream API key to database option
 * Runs once on plugin activation or when admin visits settings
 */
function car_migrate_clearstream_api_key() {
    // Check if already migrated
    if (get_option('car_clearstream_migrated')) {
        return;
    }
    
    // Get current value from database
    $current_value = get_option('clearstream_api_key');
    
    // If no value in database but constant is defined, migrate it
    if (empty($current_value) && defined('CAR_CLEARSTREAM_API_KEY')) {
        update_option('clearstream_api_key', CAR_CLEARSTREAM_API_KEY);
    }
    
    // Mark as migrated
    update_option('car_clearstream_migrated', true);
}
add_action('admin_init', 'car_migrate_clearstream_api_key');

/**
 * Get Clearstream API key from settings (with fallback to constant)
 */
if (!function_exists('car_get_clearstream_api_key')) {
    function car_get_clearstream_api_key() {
        $api_key = get_option('clearstream_api_key');
        
        // Fallback to constant if option is empty
        if (empty($api_key) && defined('CAR_CLEARSTREAM_API_KEY')) {
            $api_key = CAR_CLEARSTREAM_API_KEY;
        }
        
        return $api_key;
    }
}

/**
 * Handle Gravity Forms submission - Send verification code via Twilio
 */
function car_handle_access_request_submission($confirmation, $form, $entry, $ajax) {
    // Only process our access request form
    if ($form['id'] != ACCESS_REQUEST_FORM_ID) {
        return $confirmation;
    }
    
    // Get field values - Name field has subfields
    $first_name = rgar($entry, '1.3');  // First name subfield
    $last_name = rgar($entry, '1.6');   // Last name subfield
    $email = rgar($entry, FIELD_EMAIL);
    
    // Phone field with formatting - try multiple approaches
    $mobile = rgar($entry, FIELD_MOBILE); // Try base field
    if (empty($mobile)) {
        $mobile = rgar($entry, FIELD_MOBILE . '.full'); // Try .full
    }
    if (empty($mobile)) {
        $mobile = rgar($entry, (string)FIELD_MOBILE); // Try as string
    }
    
    $church_name = rgar($entry, FIELD_CHURCH);
    $requested_role = rgar($entry, FIELD_ROLE);
    
    // Validate required fields
    if (empty($first_name) || empty($last_name) || empty($email) || empty($mobile)) {
        error_log('CAR Verification: Missing required fields');
        return $confirmation;
    }
    
    // Check if email already exists
    $existing_user = get_user_by('email', $email);
    if ($existing_user) {
        $approval_status = get_user_meta($existing_user->ID, 'approval_status', true);
        if ($approval_status === 'rejected') {
            add_user_meta($existing_user->ID, 'rejection_reapply_attempt', current_time('mysql'), false);
        }
        // Don't proceed if user already exists - show error message
        return '<div class="gform_confirmation_message">This email address is already registered.</div>';
    }
    
    // Normalize phone number to E.164 format
    $phone_normalized = car_normalize_phone_number($mobile);
    if (!$phone_normalized) {
        error_log('CAR Verification: Invalid phone number format - ' . $mobile);
        return '<div class="gform_confirmation_message">Invalid phone number format. Please try again.</div>';
    }
    
    // Generate unique verification token
    $verification_token = wp_generate_password(32, false, false);
    
    // Store form data in transient (expires in 15 minutes)
    $form_data = array(
        'first_name' => $first_name,
        'last_name' => $last_name,
        'email' => $email,
        'mobile' => $phone_normalized,
        'church_name' => $church_name,
        'requested_role' => $requested_role,
        'timestamp' => time()
    );
    
    set_transient('car_verification_' . $verification_token, $form_data, 15 * MINUTE_IN_SECONDS);
    
    // Send verification code via Twilio Verify
    $result = car_twilio_send_verification($phone_normalized);
    
    if ($result['success']) {
        error_log("CAR Verification: Code sent to {$phone_normalized}, token: {$verification_token}");
        
        // Return redirect array for Gravity Forms to handle
        $verification_url = add_query_arg('token', $verification_token, home_url('/verify-phone/'));
        return array('redirect' => $verification_url);
    } else {
        error_log("CAR Verification: Failed to send code - " . $result['message']);
        return '<div class="gform_confirmation_message">Failed to send verification code. Please try again or contact support.</div>';
    }
}
add_filter('gform_confirmation_' . ACCESS_REQUEST_FORM_ID, 'car_handle_access_request_submission', 10, 4);

/**
 * Normalize phone number to E.164 format
 * Assumes US numbers if no country code provided
 */
function car_normalize_phone_number($phone) {
    // Remove all non-numeric characters
    $phone = preg_replace('/[^0-9]/', '', $phone);
    
    // If 10 digits, assume US and add +1
    if (strlen($phone) === 10) {
        return '+1' . $phone;
    }
    
    // If 11 digits starting with 1, add +
    if (strlen($phone) === 11 && substr($phone, 0, 1) === '1') {
        return '+' . $phone;
    }
    
    // If already has + return as is
    if (substr($phone, 0, 1) === '+') {
        return $phone;
    }
    
    // Invalid format
    return false;
}


/**
 * Block login for non-approved users
 */
function car_block_unapproved_user_login($user, $password) {
    if (is_wp_error($user)) {
        return $user;
    }
    
    $approval_status = get_user_meta($user->ID, 'approval_status', true);
    
    if ($approval_status === 'pending') {
        return new WP_Error(
            'pending_approval',
            __('<strong>ERROR</strong>: Your account is pending approval. You will receive an email and text message when approved.', 'church-attendance-reports')
        );
    }
    
    if ($approval_status === 'rejected') {
        return new WP_Error(
            'account_rejected',
            __('<strong>ERROR</strong>: Your access request was not approved. Please contact the administrator for more information.', 'church-attendance-reports')
        );
    }
    
    return $user;
}
add_filter('authenticate', 'car_block_unapproved_user_login', 30, 2);

/**
 * Add admin menu for user approvals
 * 
 * NOTE: Update PARENT_MENU_SLUG to match your main plugin menu slug
 * Common slugs: 'attendance-reports', 'car-reports', 'edit.php?post_type=attendance_report'
 */
function car_add_approval_menu() {
    error_log('CAR: car_add_approval_menu() function is running');
    
    // TODO: Update this to match your parent menu slug
    $parent_slug = 'edit.php?post_type=attendance_report'; // Try this first
    
    $result = add_submenu_page(
        $parent_slug,
        'Approve Users',
        'Approve Users',
        'manage_options',
        'car-approve-users',
        'car_render_approval_page'
    );
    
    error_log('CAR: add_submenu_page result: ' . var_export($result, true));
}
add_action('admin_menu', 'car_add_approval_menu', 100);

/**
 * Render the approval queue page
 */
function car_render_approval_page() {
    // Handle approval/rejection actions
    if (isset($_POST['car_approve_user']) && check_admin_referer('car_approve_user_' . $_POST['user_id'])) {
        $approved_role = isset($_POST['approved_role']) ? sanitize_text_field($_POST['approved_role']) : '';
        car_approve_user($_POST['user_id'], $approved_role);
        echo '<div class="notice notice-success"><p>User approved and notified!</p></div>';
    }
    
    if (isset($_POST['car_reject_user']) && check_admin_referer('car_reject_user_' . $_POST['user_id'])) {
        car_reject_user($_POST['user_id']);
        echo '<div class="notice notice-warning"><p>User rejected.</p></div>';
    }
    
    // Get pending users
    $pending_users = get_users(array(
        'meta_key' => 'approval_status',
        'meta_value' => 'pending',
        'orderby' => 'registered',
        'order' => 'DESC'
    ));
    
    // Get rejected users (for reference)
    $rejected_users = get_users(array(
        'meta_key' => 'approval_status',
        'meta_value' => 'rejected',
        'orderby' => 'registered',
        'order' => 'DESC',
        'number' => 10 // Only show recent 10
    ));
    
    // Available roles
    $available_roles = array(
        'church_admin' => 'Church Admin',
        'church_reporter' => 'Church Reporter',
        'church_viewer' => 'Church Viewer'
    );
    
    ?>
    <div class="wrap">
        <h1>Approve Users</h1>
        
        <h2>Pending Approvals (<?php echo count($pending_users); ?>)</h2>
        
        <?php if (empty($pending_users)): ?>
            <p>No pending user approvals.</p>
        <?php else: ?>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Mobile</th>
                        <th>Church</th>
                        <th>Requested Role</th>
                        <th>Request Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pending_users as $user): 
                        $mobile = get_user_meta($user->ID, 'mobile_phone', true);
                        $church_id = get_user_meta($user->ID, 'assigned_church', true);
                        $church = $church_id ? get_term($church_id, 'church') : null;
                        $requested_role = get_user_meta($user->ID, 'requested_role', true);
                        $request_date = get_user_meta($user->ID, 'request_date', true);
                    ?>
                        <tr>
                            <td><strong><?php echo esc_html($user->display_name); ?></strong></td>
                            <td><?php echo esc_html($user->user_email); ?></td>
                            <td><?php echo esc_html($mobile); ?></td>
                            <td><?php echo $church ? esc_html($church->name) : '<em>Unknown</em>'; ?></td>
                            <td>
                                <form method="post" style="display: inline-block; margin: 0;" id="approve-form-<?php echo $user->ID; ?>">
                                    <?php wp_nonce_field('car_approve_user_' . $user->ID); ?>
                                    <input type="hidden" name="user_id" value="<?php echo $user->ID; ?>">
                                    
                                    <select name="approved_role" class="role-select" style="margin-bottom: 5px;">
                                        <?php foreach ($available_roles as $role_slug => $role_name): ?>
                                            <option value="<?php echo esc_attr($role_slug); ?>" <?php selected($requested_role, $role_slug); ?>>
                                                <?php echo esc_html($role_name); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    
                                    <?php if ($requested_role && isset($available_roles[$requested_role])): ?>
                                        <div style="font-size: 11px; color: #666; margin-top: 2px;">
                                            <em>Requested: <?php echo esc_html($available_roles[$requested_role]); ?></em>
                                        </div>
                                    <?php endif; ?>
                                </form>
                            </td>
                            <td><?php echo $request_date ? date('M d, Y g:i A', strtotime($request_date)) : 'Unknown'; ?></td>
                            <td>
                                <button type="submit" form="approve-form-<?php echo $user->ID; ?>" name="car_approve_user" class="button button-primary" style="margin-bottom: 3px;">Approve</button>
                                <form method="post" style="display: inline;">
                                    <?php wp_nonce_field('car_reject_user_' . $user->ID); ?>
                                    <input type="hidden" name="user_id" value="<?php echo $user->ID; ?>">
                                    <button type="submit" name="car_reject_user" class="button button-secondary">Reject</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        
        <?php if (!empty($rejected_users)): ?>
            <h2 style="margin-top: 40px;">Recently Rejected (<?php echo count($rejected_users); ?>)</h2>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Church</th>
                        <th>Requested Role</th>
                        <th>Request Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rejected_users as $user): 
                        $church_id = get_user_meta($user->ID, 'assigned_church', true);
                        $church = $church_id ? get_term($church_id, 'church') : null;
                        $role = get_user_meta($user->ID, 'requested_role', true);
                        $request_date = get_user_meta($user->ID, 'request_date', true);
                    ?>
                        <tr style="opacity: 0.6;">
                            <td><?php echo esc_html($user->display_name); ?></td>
                            <td><?php echo esc_html($user->user_email); ?></td>
                            <td><?php echo $church ? esc_html($church->name) : '<em>Unknown</em>'; ?></td>
                            <td><?php echo esc_html(ucwords(str_replace('_', ' ', $role))); ?></td>
                            <td><?php echo $request_date ? date('M d, Y', strtotime($request_date)) : 'Unknown'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        
        <style>
            .role-badge {
                display: inline-block;
                padding: 4px 10px;
                background: #e8f4f8;
                border-radius: 3px;
                font-size: 12px;
                font-weight: 500;
            }
            .role-select {
                width: 100%;
                padding: 6px 10px;
                border: 2px solid #4c51bf;
                border-radius: 4px;
                font-size: 14px;
                font-weight: 500;
                background: white;
                color: #4c51bf;
            }
            .role-select:focus {
                outline: none;
                border-color: #3730a3;
                box-shadow: 0 0 0 3px rgba(76, 81, 191, 0.1);
            }
        </style>
    </div>
    <?php
}

/**
 * Approve a user
 */
function car_approve_user($user_id, $approved_role = '') {
    $user = get_userdata($user_id);
    if (!$user) {
        return false;
    }
    
    // Migrate old mobile_number to mobile_phone if needed
    $mobile_phone = get_user_meta($user_id, 'mobile_phone', true);
    if (empty($mobile_phone)) {
        $mobile_number = get_user_meta($user_id, 'mobile_number', true);
        if (!empty($mobile_number)) {
            update_user_meta($user_id, 'mobile_phone', $mobile_number);
            delete_user_meta($user_id, 'mobile_number');
        }
    }
    
    // Get requested role (fallback if approved_role not provided)
    $requested_role = get_user_meta($user_id, 'requested_role', true);
    
    // Use approved role if provided, otherwise use requested role
    $final_role = !empty($approved_role) ? $approved_role : $requested_role;
    
    // Store the approved role (may differ from requested)
    update_user_meta($user_id, 'approved_role', $final_role);
    
    // Update user role
    $user->set_role($final_role);
    
    // Update approval status
    update_user_meta($user_id, 'approval_status', 'approved');
    update_user_meta($user_id, 'approval_date', current_time('mysql'));
    
    // Generate magic link token (instead of sending password)
    $token = wp_generate_password(32, false, false); // No special chars for URL safety
    $expiry = time() + (24 * HOUR_IN_SECONDS); // 24 hour expiry
    
    update_user_meta($user_id, 'car_magic_token', $token);
    update_user_meta($user_id, 'car_magic_expiry', $expiry);
    
    // Send email notification with magic link
    car_send_approval_email($user, $token);
    
    // Send SMS notification
    car_send_approval_sms($user);
    
    return true;
}

/**
 * Reject a user
 */
function car_reject_user($user_id) {
    update_user_meta($user_id, 'approval_status', 'rejected');
    update_user_meta($user_id, 'rejection_date', current_time('mysql'));
    
    return true;
}

/**
 * Send approval email
 */
function car_send_approval_email($user, $token) {
    $magic_link = add_query_arg(array(
        'car_magic_login' => $token,
        'user_id' => $user->ID
    ), home_url());
    
    $site_name = get_bloginfo('name');
    $logo_url = 'https://etndi.org/wp-content/uploads/2026/01/cropped-NDI-4-Color-04.png';
    $current_year = date('Y');
    
    // Get the approved role
    $approved_role = get_user_meta($user->ID, 'approved_role', true);
    if (empty($approved_role)) {
        $approved_role = get_user_meta($user->ID, 'requested_role', true);
    }
    
    // Format role for display
    $role_display = ucwords(str_replace('_', ' ', $approved_role));
    
    $subject = "Your {$site_name} account has been approved!";
    
    // HTML Email Template - Using heredoc to avoid quote issues
    $message = <<<HTML
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <style>
            body {
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
                line-height: 1.6;
                color: #333;
                margin: 0;
                padding: 0;
                background-color: #f4f4f4;
            }
            .email-container {
                max-width: 600px;
                margin: 40px auto;
                background: #ffffff;
                border-radius: 8px;
                overflow: hidden;
                box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            }
            .email-header {
                background: linear-gradient(135deg, #4c51bf 0%, #553c9a 100%);
                padding: 40px 30px;
                text-align: center;
            }
            .email-header img {
                max-width: 200px;
                height: auto;
                margin-bottom: 20px;
                background: white;
                padding: 15px;
                border-radius: 8px;
            }
            .email-header h1 {
                color: #ffffff;
                font-size: 24px;
                margin: 0;
                font-weight: 600;
            }
            .email-body {
                padding: 40px 30px;
            }
            .email-body h2 {
                color: #4c51bf;
                font-size: 20px;
                margin: 0 0 20px 0;
            }
            .email-body p {
                margin: 0 0 15px 0;
                color: #555;
            }
            .info-box {
                background: #f8f9fa;
                border-left: 4px solid #4c51bf;
                padding: 15px;
                margin: 25px 0;
                border-radius: 4px;
            }
            .info-box strong {
                color: #4c51bf;
            }
            .cta-button {
                display: inline-block;
                background: #4c51bf;
                color: #ffffff !important;
                text-decoration: none;
                padding: 16px 40px;
                border-radius: 6px;
                font-weight: 600;
                margin: 25px 0;
                text-align: center;
                font-size: 16px;
            }
            .cta-button:hover {
                background: #3c3d8f;
            }
            .important-note {
                background: #fff3cd;
                border-left: 4px solid #ffc107;
                padding: 15px;
                margin: 25px 0;
                border-radius: 4px;
            }
            .important-note strong {
                color: #856404;
            }
            .security-note {
                background: #e3f2fd;
                border-left: 4px solid #2196f3;
                padding: 15px;
                margin: 25px 0;
                border-radius: 4px;
                font-size: 14px;
            }
            .email-footer {
                background: #f8f9fa;
                padding: 20px 30px;
                text-align: center;
                color: #888;
                font-size: 14px;
            }
            @media only screen and (max-width: 600px) {
                .email-container {
                    margin: 0;
                    border-radius: 0;
                }
                .email-header, .email-body, .email-footer {
                    padding: 20px 15px;
                }
            }
        </style>
    </head>
    <body>
        <div class="email-container">
            <div class="email-header">
                <img src="{$logo_url}" alt="{$site_name}">
                <h1>Account Approved!</h1>
            </div>
            
            <div class="email-body">
                <h2>Hello {$user->first_name},</h2>
                
                <p>Great news! Your access request for <strong>{$site_name}</strong> has been approved.</p>
                
                <div class="info-box">
                    <p style="margin: 0;"><strong>Your Role:</strong> {$role_display}</p>
                </div>
                
                <p>Click the button below to log in and set your password. This is a secure, one-time login link.</p>
                
                <div style="text-align: center;">
                    <a href="{$magic_link}" class="cta-button">Log In & Set Password</a>
                </div>
                
                <div class="security-note">
                    <p><strong>🔒 Secure Login Link</strong><br>
                    This link will log you in automatically and expires in 24 hours. You'll set your own password after logging in.</p>
                </div>
                
                <div class="important-note">
                    <p><strong>⚠️ Link Not Working?</strong> Copy and paste this URL into your browser:<br>
                    <a href="{$magic_link}" style="word-break: break-all; color: #4c51bf;">{$magic_link}</a></p>
                </div>
                
                <p>If you have any questions or need assistance, please do not hesitate to contact your administrator.</p>
                
                <p>Thank you!</p>
            </div>
            
            <div class="email-footer">
                <p>&copy; {$current_year} {$site_name}. All rights reserved.</p>
            </div>
        </div>
    </body>
    </html>
HTML;
    
    // Set headers for HTML email
    $headers = array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $site_name . ' <no_reply@etndi.org>'
    );
    
    wp_mail($user->user_email, $subject, $message, $headers);
}

/**
 * Send approval SMS via Clearstream
 */
function car_send_approval_sms($user) {
    $mobile = get_user_meta($user->ID, 'mobile_phone', true);
    if (empty($mobile)) {
        error_log('CAR User Approval SMS: No phone number for user ' . $user->ID);
        return false;
    }
    
    $site_name = get_bloginfo('name');
    
    // Format message (SMS-friendly, concise)
    $message = "Your {$site_name} account is approved! Check your email for a secure login link.";
    
    // Send via Twilio
    $result = car_twilio_send_sms($mobile, $message);
    
    if ($result) {
        error_log("CAR User Approval SMS: Sent to {$mobile}");
    } else {
        error_log("CAR User Approval SMS: Failed to send to {$mobile}");
    }
    
    return $result;
}

/**
 * Force password change on first login (DISABLED)
 * Now handled by magic link system which redirects to frontend My Account page
 */
// function car_force_password_change_on_first_login($user_login, $user) {
//     $approval_status = get_user_meta($user->ID, 'approval_status', true);
//     $first_login = get_user_meta($user->ID, 'first_login_complete', true);
//     
//     // If approved and haven't completed first login
//     if ($approval_status === 'approved' && !$first_login) {
//         // Redirect to password reset page
//         wp_redirect(admin_url('profile.php?first_login=1'));
//         exit;
//     }
// }
// add_action('wp_login', 'car_force_password_change_on_first_login', 10, 2);

/**
 * Mark first login as complete when password is changed
 */
function car_mark_first_login_complete($user_id) {
    if (isset($_GET['first_login']) && $_GET['first_login'] == '1') {
        update_user_meta($user_id, 'first_login_complete', true);
    }
}
add_action('profile_update', 'car_mark_first_login_complete');

/**
 * Handle magic link login
 */
function car_handle_magic_link_login() {
    // Check if magic login is requested
    if (!isset($_GET['car_magic_login']) || !isset($_GET['user_id'])) {
        return;
    }
    
    $token = sanitize_text_field($_GET['car_magic_login']);
    $user_id = absint($_GET['user_id']);
    
    // Validate user exists
    $user = get_userdata($user_id);
    if (!$user) {
        wp_die('Invalid login link. Please contact your administrator.', 'Invalid Link', array('response' => 403));
    }
    
    // Get stored token and expiry
    $stored_token = get_user_meta($user_id, 'car_magic_token', true);
    $expiry = get_user_meta($user_id, 'car_magic_expiry', true);
    
    // Validate token
    if (empty($stored_token) || $token !== $stored_token) {
        wp_die('This login link is invalid or has already been used. Please request a new one from your administrator.', 'Invalid Link', array('response' => 403));
    }
    
    // Check expiry
    if (empty($expiry) || time() > $expiry) {
        // Clean up expired token
        delete_user_meta($user_id, 'car_magic_token');
        delete_user_meta($user_id, 'car_magic_expiry');
        wp_die('This login link has expired (24 hours). Please contact your administrator for a new one.', 'Link Expired', array('response' => 403));
    }
    
    // Token is valid - delete it (one-time use)
    delete_user_meta($user_id, 'car_magic_token');
    delete_user_meta($user_id, 'car_magic_expiry');
    
    // Log the user in
    wp_set_current_user($user_id);
    wp_set_auth_cookie($user_id, true);
    do_action('wp_login', $user->user_login, $user);
    
    // Redirect to My Account page with first login flag
    // Note: Make sure you have a page with slug 'my-account' and the [car_my_account] shortcode
    $my_account_url = home_url('/my-account/');
    wp_redirect(add_query_arg('first_login', '1', $my_account_url));
    exit;
}
add_action('init', 'car_handle_magic_link_login', 1);

/**
 * Force password change notice on profile page (DISABLED)
 * Now using frontend My Account page instead
 * 
 * This function has been completely removed as we now use
 * the frontend My Account page for password changes.
 */

/**
 * Register Twilio API settings
 */
function car_register_twilio_settings() {
    error_log('CAR: car_register_twilio_settings() function is running');
    
    // Register Twilio Account SID
    register_setting('car_settings_group', 'twilio_account_sid', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
        'default' => ''
    ));
    
    // Register Twilio Auth Token
    register_setting('car_settings_group', 'twilio_auth_token', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
        'default' => ''
    ));
    
    // Register Twilio Verify Service SID
    register_setting('car_settings_group', 'twilio_verify_service_sid', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
        'default' => ''
    ));
    
    // Register Twilio Phone Number (for SMS)
    register_setting('car_settings_group', 'twilio_phone_number', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
        'default' => ''
    ));
    
    add_settings_section(
        'car_twilio_section',
        'Twilio SMS & Verification Settings',
        'car_twilio_section_callback',
        'car_attendance_settings'
    );
    
    add_settings_field(
        'twilio_account_sid',
        'Twilio Account SID',
        'car_twilio_account_sid_callback',
        'car_attendance_settings',
        'car_twilio_section'
    );
    
    add_settings_field(
        'twilio_auth_token',
        'Twilio Auth Token',
        'car_twilio_auth_token_callback',
        'car_attendance_settings',
        'car_twilio_section'
    );
    
    add_settings_field(
        'twilio_verify_service_sid',
        'Twilio Verify Service SID',
        'car_twilio_verify_service_sid_callback',
        'car_attendance_settings',
        'car_twilio_section'
    );
    
    add_settings_field(
        'twilio_phone_number',
        'Twilio Phone Number',
        'car_twilio_phone_number_callback',
        'car_attendance_settings',
        'car_twilio_section'
    );
    
    error_log('CAR: Twilio settings registered');
}
add_action('admin_init', 'car_register_twilio_settings');

/**
 * Section description
 */
function car_twilio_section_callback() {
    echo '<p>Configure Twilio for phone verification and SMS notifications. <a href="https://console.twilio.com" target="_blank">Get your credentials from Twilio Console</a>.</p>';
}

/**
 * Account SID field
 */
function car_twilio_account_sid_callback() {
    $value = get_option('twilio_account_sid', '');
    echo '<input type="text" name="twilio_account_sid" value="' . esc_attr($value) . '" class="regular-text" placeholder="ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" />';
    echo '<p class="description">Your Twilio Account SID from the Twilio Console.</p>';
}

/**
 * Auth Token field
 */
function car_twilio_auth_token_callback() {
    $value = get_option('twilio_auth_token', '');
    echo '<input type="password" name="twilio_auth_token" value="' . esc_attr($value) . '" class="regular-text" placeholder="your_auth_token" />';
    echo '<p class="description">Your Twilio Auth Token (keep this secret!).</p>';
}

/**
 * Verify Service SID field
 */
function car_twilio_verify_service_sid_callback() {
    $value = get_option('twilio_verify_service_sid', '');
    echo '<input type="text" name="twilio_verify_service_sid" value="' . esc_attr($value) . '" class="regular-text" placeholder="VAxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" />';
    echo '<p class="description">Your Twilio Verify Service SID. <a href="https://console.twilio.com/us1/develop/verify/services" target="_blank">Create one here</a>.</p>';
}

/**
 * Phone Number field
 */
function car_twilio_phone_number_callback() {
    $value = get_option('twilio_phone_number', '');
    echo '<input type="text" name="twilio_phone_number" value="' . esc_attr($value) . '" class="regular-text" placeholder="+15551234567" />';
    echo '<p class="description">Your Twilio phone number in E.164 format (e.g., +15551234567) for sending SMS.</p>';
}

/**
 * Send verification code via Twilio Verify
 * 
 * @param string $phone Phone number in E.164 format (e.g., +15551234567)
 * @return array Success status and message
 */
function car_twilio_send_verification($phone) {
    $account_sid = get_option('twilio_account_sid');
    $auth_token = get_option('twilio_auth_token');
    $service_sid = get_option('twilio_verify_service_sid');
    
    if (empty($account_sid) || empty($auth_token) || empty($service_sid)) {
        return array('success' => false, 'message' => 'Twilio not configured');
    }
    
    $url = "https://verify.twilio.com/v2/Services/{$service_sid}/Verifications";
    
    $data = array(
        'To' => $phone,
        'Channel' => 'sms'
    );
    
    $response = wp_remote_post($url, array(
        'headers' => array(
            'Authorization' => 'Basic ' . base64_encode("{$account_sid}:{$auth_token}"),
            'Content-Type' => 'application/x-www-form-urlencoded'
        ),
        'body' => $data,
        'timeout' => 30
    ));
    
    if (is_wp_error($response)) {
        error_log('CAR Twilio Verify: Send failed - ' . $response->get_error_message());
        return array('success' => false, 'message' => 'Failed to send verification code');
    }
    
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $status_code = wp_remote_retrieve_response_code($response);
    
    if ($status_code === 201 && isset($body['status']) && $body['status'] === 'pending') {
        error_log("CAR Twilio Verify: Code sent to {$phone}");
        return array('success' => true, 'message' => 'Verification code sent');
    }
    
    $error_message = isset($body['message']) ? $body['message'] : 'Unknown error';
    error_log("CAR Twilio Verify: Send failed - {$error_message}");
    return array('success' => false, 'message' => $error_message);
}

/**
 * Check verification code via Twilio Verify
 * 
 * @param string $phone Phone number in E.164 format
 * @param string $code 6-digit verification code
 * @return array Success status and message
 */
function car_twilio_check_verification($phone, $code) {
    $account_sid = get_option('twilio_account_sid');
    $auth_token = get_option('twilio_auth_token');
    $service_sid = get_option('twilio_verify_service_sid');
    
    if (empty($account_sid) || empty($auth_token) || empty($service_sid)) {
        return array('success' => false, 'message' => 'Twilio not configured');
    }
    
    $url = "https://verify.twilio.com/v2/Services/{$service_sid}/VerificationCheck";
    
    $data = array(
        'To' => $phone,
        'Code' => $code
    );
    
    $response = wp_remote_post($url, array(
        'headers' => array(
            'Authorization' => 'Basic ' . base64_encode("{$account_sid}:{$auth_token}"),
            'Content-Type' => 'application/x-www-form-urlencoded'
        ),
        'body' => $data,
        'timeout' => 30
    ));
    
    if (is_wp_error($response)) {
        error_log('CAR Twilio Verify: Check failed - ' . $response->get_error_message());
        return array('success' => false, 'message' => 'Failed to verify code');
    }
    
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $status_code = wp_remote_retrieve_response_code($response);
    
    if ($status_code === 200 && isset($body['status']) && $body['status'] === 'approved') {
        error_log("CAR Twilio Verify: Code verified for {$phone}");
        return array('success' => true, 'message' => 'Phone number verified');
    }
    
    $error_message = isset($body['message']) ? $body['message'] : 'Invalid code';
    error_log("CAR Twilio Verify: Check failed - {$error_message}");
    return array('success' => false, 'message' => $error_message);
}

/**
 * Send SMS via Twilio (for approval notifications)
 * 
 * @param string $phone Phone number in E.164 format
 * @param string $message Message to send
 * @param bool $force Send even if the number is blocked after repeated failures
 * @return bool Success status
 */
function car_twilio_send_sms($phone, $message, $force = false) {
    if (!$force && car_sms_is_blocked($phone)) {
        error_log("CAR Twilio SMS: Skipped {$phone} after repeated delivery failures");
        return false;
    }

    $account_sid = get_option('twilio_account_sid');
    $auth_token = get_option('twilio_auth_token');
    $from_number = get_option('twilio_phone_number');
    
    if (empty($account_sid) || empty($auth_token) || empty($from_number)) {
        error_log('CAR Twilio SMS: Not configured');
        return false;
    }
    
    $url = "https://api.twilio.com/2010-04-01/Accounts/{$account_sid}/Messages.json";
    
    $data = array(
        'From' => $from_number,
        'To' => $phone,
        'Body' => $message
    );
    
    $response = wp_remote_post($url, array(
        'headers' => array(
            'Authorization' => 'Basic ' . base64_encode("{$account_sid}:{$auth_token}"),
            'Content-Type' => 'application/x-www-form-urlencoded'
        ),
        'body' => $data,
        'timeout' => 30
    ));
    
    if (is_wp_error($response)) {
        error_log('CAR Twilio SMS: Send failed - ' . $response->get_error_message());
        return false;
    }
    
    $status_code = wp_remote_retrieve_response_code($response);
    
    if ($status_code === 201) {
        error_log("CAR Twilio SMS: Message sent to {$phone}");
        return true;
    }
    
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $error_message = isset($body['message']) ? $body['message'] : 'Unknown error';
    error_log("CAR Twilio SMS: Send failed - {$error_message}");
    car_sms_record_rejection($phone, (int) ($body['code'] ?? 0));
    return false;
}