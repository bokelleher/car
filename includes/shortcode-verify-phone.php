<?php
/**
 * Phone Verification Shortcode
 * 
 * Handles phone number verification after form submission.
 * Displays code input form, verifies with Twilio, creates user account.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handle verification form submission BEFORE page loads
 * This allows wp_redirect() to work properly
 */
function car_verify_phone_process() {
    // Check for verification token in URL
    $token = isset($_GET['token']) ? sanitize_text_field($_GET['token']) : '';
    
    if (empty($token)) {
        return;
    }
    
    // Get form data from transient
    $form_data = get_transient('car_verification_' . $token);
    
    if (!$form_data) {
        return;
    }
    
    // Handle resend code request
    if (isset($_POST['car_resend_submit'])) {
        if (isset($_POST['car_resend_nonce']) && wp_verify_nonce($_POST['car_resend_nonce'], 'car_resend_code')) {
            car_twilio_send_verification($form_data['mobile']);
            
            // Redirect back to same page with success message
            $redirect_url = add_query_arg(array(
                'token' => $token,
                'resent' => '1'
            ), home_url('/verify-phone/'));
            
            wp_redirect($redirect_url);
            exit;
        }
    }
    
    // Handle verification code submission
    if (isset($_POST['car_verify_submit'])) {
        if (!isset($_POST['car_verify_nonce']) || !wp_verify_nonce($_POST['car_verify_nonce'], 'car_verify_phone')) {
            error_log('CAR Verification: Nonce check failed');
            
            // Security check failed - redirect with error
            $redirect_url = add_query_arg(array(
                'token' => $token,
                'error' => 'security'
            ), home_url('/verify-phone/'));
            
            wp_redirect($redirect_url);
            exit;
        }
        
        $code = isset($_POST['verification_code']) ? sanitize_text_field($_POST['verification_code']) : '';
        
        if (empty($code)) {
            error_log('CAR Verification: Empty code submitted');
            
            // No code provided - redirect with error
            $redirect_url = add_query_arg(array(
                'token' => $token,
                'error' => 'empty'
            ), home_url('/verify-phone/'));
            
            wp_redirect($redirect_url);
            exit;
        }
        
        // Verify code with Twilio
        $result = car_twilio_check_verification($form_data['mobile'], $code);
        
        if ($result['success']) {
            // Code verified! Create user account
            $user_id = car_create_user_from_verification($form_data);
            
            if ($user_id && !is_wp_error($user_id)) {
                // Delete transient
                delete_transient('car_verification_' . $token);
                
                // Log success
                error_log("CAR Verification: User {$user_id} created successfully for {$form_data['email']}");
                
                // Redirect to success page
                wp_redirect(home_url('/registration-success/'));
                exit;
            } else {
                // User creation failed
                $error_msg = is_wp_error($user_id) ? $user_id->get_error_message() : 'Unknown error';
                error_log("CAR Verification: User creation failed - {$error_msg}");
                
                // Redirect with error
                $redirect_url = add_query_arg(array(
                    'token' => $token,
                    'error' => 'creation'
                ), home_url('/verify-phone/'));
                
                wp_redirect($redirect_url);
                exit;
            }
        } else {
            // Invalid verification code
            error_log("CAR Verification: Invalid code - " . ($result['message'] ?? 'Unknown error'));
            
            // Redirect with error
            $redirect_url = add_query_arg(array(
                'token' => $token,
                'error' => 'invalid'
            ), home_url('/verify-phone/'));
            
            wp_redirect($redirect_url);
            exit;
        }
    }
}
add_action('template_redirect', 'car_verify_phone_process');

/**
 * Render the verification form
 */
function car_verify_phone_shortcode() {
    // Don't run in admin
    if (is_admin()) {
        return '';
    }
    
    // Check for verification token
    $token = isset($_GET['token']) ? sanitize_text_field($_GET['token']) : '';
    
    if (empty($token)) {
        return '<div class="car-card" style="max-width:600px; margin: 40px auto; text-align:center;">
            <p>⚠️ Invalid verification link.</p>
            <p><a href="' . home_url() . '">Return to homepage</a></p>
        </div>';
    }
    
    // Get form data from transient
    $form_data = get_transient('car_verification_' . $token);
    
    if (!$form_data) {
        return '<div class="car-card" style="max-width:600px; margin: 40px auto; text-align:center;">
            <p>⚠️ Verification link expired or invalid.</p>
            <p>Verification links expire after 15 minutes. Please submit the form again.</p>
            <p><a href="' . home_url('/access-request/') . '">Return to registration form</a></p>
        </div>';
    }
    
    // Get error/success message from URL parameters
    $message = '';
    $is_error = false;
    
    if (isset($_GET['error'])) {
        $is_error = true;
        switch ($_GET['error']) {
            case 'security':
                $message = 'Security check failed. Please try again.';
                break;
            case 'empty':
                $message = 'Please enter the verification code.';
                break;
            case 'invalid':
                $message = 'Invalid verification code. Please check the code and try again.';
                break;
            case 'creation':
                $message = 'Phone verified successfully, but account creation failed. Please contact support.';
                break;
            default:
                $message = 'An error occurred. Please try again.';
        }
    }
    
    if (isset($_GET['resent'])) {
        $message = 'New verification code sent to your phone!';
        $is_error = false;
    }
    
    // Mask phone number for display
    $phone_display = car_mask_phone_number($form_data['mobile']);
    
    ob_start();
    ?>
    <div class="car-verify-phone car-card" style="max-width:600px; margin: 40px auto;">
        <div style="text-align: center; margin-bottom: 30px;">
            <div style="font-size: 48px; margin-bottom: 15px;">📱</div>
            <h1 style="margin: 0 0 10px 0; font-size: 28px;">Verify Your Phone Number</h1>
            <p style="color: #666; margin: 0;">We sent a 6-digit code to <strong><?php echo esc_html($phone_display); ?></strong></p>
        </div>
        
        <?php if ($message) : ?>
            <div class="car-alert <?php echo $is_error ? 'car-alert-error' : 'car-alert-success'; ?>" style="margin-bottom: 20px;">
                <?php echo esc_html($message); ?>
            </div>
        <?php endif; ?>
        
        <form method="post" id="verify-form">
            <?php wp_nonce_field('car_verify_phone', 'car_verify_nonce'); ?>
            
            <div style="margin-bottom: 25px;">
                <label for="verification_code" style="display: block; margin-bottom: 10px; font-weight: 600;">Enter Verification Code</label>
                <input 
                    type="text" 
                    id="verification_code" 
                    name="verification_code" 
                    class="car-input" 
                    style="text-align: center; font-size: 24px; letter-spacing: 8px; font-weight: bold;"
                    maxlength="6" 
                    pattern="[0-9]{6}" 
                    placeholder="000000"
                    autocomplete="one-time-code"
                    inputmode="numeric"
                    required
                    autofocus
                >
                <small style="display: block; margin-top: 8px; color: #666;">Code will verify automatically when you enter all 6 digits</small>
            </div>
            
            <!-- Hidden submit button for form submission -->
            <input type="hidden" name="car_verify_submit" value="1">
            
            <!-- Loading indicator (hidden by default) -->
            <div id="verify-loading" style="display: none; text-align: center; padding: 20px;">
                <div style="font-size: 32px; margin-bottom: 10px;">⏳</div>
                <p style="color: #666; font-weight: 600;">Verifying code...</p>
            </div>
        </form>
        
        <div style="text-align: center; margin-top: 25px; padding-top: 25px; border-top: 1px solid #e0e0e0;">
            <p style="margin: 0 0 15px 0; color: #666;">Didn't receive a code?</p>
            <form method="post" id="resend-form" style="display: inline;">
                <?php wp_nonce_field('car_resend_code', 'car_resend_nonce'); ?>
                <button type="submit" name="car_resend_submit" value="1" class="car-btn-secondary" style="padding: 10px 20px;">
                    🔄 Resend Code
                </button>
            </form>
        </div>
        
        <div style="text-align: center; margin-top: 20px;">
            <a href="<?php echo home_url('/access-request/'); ?>" style="color: #666; font-size: 14px;">← Go back to form</a>
        </div>
    </div>
    
    <style>
        .car-card {
            background: white;
            padding: 40px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        .car-input {
            width: 100%;
            padding: 12px;
            border: 2px solid #ddd;
            border-radius: 4px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        }
        .car-input:focus {
            outline: none;
            border-color: #4c51bf;
        }
        .car-btn {
            background: #4c51bf;
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-weight: 600;
            transition: background 0.2s;
        }
        .car-btn:hover {
            background: #3730a3;
        }
        .car-btn-secondary {
            background: white;
            color: #4c51bf;
            border: 2px solid #4c51bf;
            border-radius: 4px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.2s;
        }
        .car-btn-secondary:hover {
            background: #f7fafc;
        }
        .car-alert {
            padding: 15px;
            border-radius: 4px;
            border-left: 4px solid;
        }
        .car-alert-error {
            background: #fee;
            border-color: #c00;
            color: #800;
        }
        .car-alert-success {
            background: #efe;
            border-color: #0c0;
            color: #060;
        }
    </style>
    
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        var input = document.getElementById('verification_code');
        var form = document.getElementById('verify-form');
        var loading = document.getElementById('verify-loading');
        
        // Auto-submit when 6 digits entered
        input.addEventListener('input', function(e) {
            // Remove non-numeric
            this.value = this.value.replace(/[^0-9]/g, '');
            
            // Auto-submit when 6 digits
            if (this.value.length === 6) {
                // Make readonly (not disabled - disabled fields don't submit!)
                this.readOnly = true;
                loading.style.display = 'block';
                form.submit();
            }
        });
        
        // Handle paste
        input.addEventListener('paste', function(e) {
            e.preventDefault();
            var paste = (e.clipboardData || window.clipboardData).getData('text');
            var code = paste.replace(/[^0-9]/g, '').substring(0, 6);
            this.value = code;
            
            if (code.length === 6) {
                this.readOnly = true;
                loading.style.display = 'block';
                form.submit();
            }
        });
    });
    </script>
    <?php
    
    return ob_get_clean();
}
add_shortcode('car_verify_phone', 'car_verify_phone_shortcode');

/**
 * Mask phone number for display
 */
function car_mask_phone_number($phone) {
    // Format: (***) ***-7680
    if (strlen($phone) >= 10) {
        $last_four = substr($phone, -4);
        return '(***) ***-' . $last_four;
    }
    return '***-' . substr($phone, -4);
}

/**
 * Create user account after successful verification
 */
function car_create_user_from_verification($form_data) {
    // Convert role name to slug
    $role_map = array(
        'Church Admin' => 'church_admin',
        'Church Reporter' => 'church_reporter',
        'Church Viewer' => 'church_viewer'
    );
    
    $requested_role = $form_data['requested_role'];
    if (isset($role_map[$requested_role])) {
        $requested_role = $role_map[$requested_role];
    } else {
        $requested_role = strtolower(str_replace(' ', '_', $requested_role));
    }
    
    // Generate username from email
    $email_parts = explode('@', $form_data['email']);
    $username = str_replace('+', '_', $email_parts[0]);
    
    // Make username unique
    $username_base = $username;
    $counter = 1;
    while (username_exists($username)) {
        $username = $username_base . $counter;
        $counter++;
    }
    
    // Find church term
    $church_term = get_term_by('name', $form_data['church_name'], 'church');
    if (!$church_term) {
        $churches = get_terms(array(
            'taxonomy' => 'church',
            'name__like' => $form_data['church_name'],
            'hide_empty' => false
        ));
        if (!empty($churches)) {
            $church_term = $churches[0];
        }
    }
    
    // Generate password
    $password = wp_generate_password(12, true, true);
    
    // Create user
    $user_data = array(
        'user_login' => $username,
        'user_email' => $form_data['email'],
        'user_pass' => $password,
        'first_name' => $form_data['first_name'],
        'last_name' => $form_data['last_name'],
        'role' => 'subscriber',
        'display_name' => trim($form_data['first_name'] . ' ' . $form_data['last_name'])
    );
    
    $user_id = wp_insert_user($user_data);
    
    if (is_wp_error($user_id)) {
        error_log('CAR User Creation: Failed - ' . $user_id->get_error_message());
        return $user_id;
    }
    
    // Store metadata
    update_user_meta($user_id, 'mobile_phone', $form_data['mobile']);
    update_user_meta($user_id, 'phone_verified', true);
    update_user_meta($user_id, 'requested_role', $requested_role);
    update_user_meta($user_id, 'approval_status', 'pending');
    update_user_meta($user_id, 'request_date', current_time('mysql'));
    update_user_meta($user_id, 'temporary_password', $password);
    
    if ($church_term) {
        update_user_meta($user_id, 'assigned_church', $church_term->term_id);
    }
    
    return $user_id;
}