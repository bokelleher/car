<?php
/**
 * My Account shortcode for Church Attendance Reports.
 *
 * Provides a front-end form that allows a logged-in user to update
 * their email address, mobile phone number, and password. The form displays
 * the user's church affiliation as a read-only field with a tooltip
 * instructing them to contact the site administrator for changes.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Render the My Account form.
 *
 * @return string HTML for the account page.
 */
function car_my_account_shortcode() {
    // NEVER run in WP Admin
    if (is_admin()) {
        return '';
    }
    
    // Detect if we're in a widget/sidebar
    $in_widget = (doing_action('dynamic_sidebar') || did_action('get_sidebar'));
    
    // Widget version - just show a link
    if ($in_widget) {
        if (!is_user_logged_in()) {
            return '';
        }
        return '<a href="' . home_url('/my-account/') . '">My Account</a>';
    }
    
    // Full page version below
    // Require login. If not logged in, display a message.
    if (!is_user_logged_in()) {
        return '<div class="car-my-account"><p>Please log in to manage your account.</p></div>';
    }

    $user_id = get_current_user_id();
    $user    = wp_get_current_user();

    // Check if this is first login
    $first_login = isset($_GET['first_login']) && $_GET['first_login'] == '1';

    // Prepare message feedback variables
    $message  = '';
    $is_error = false;

    // Handle form submission
    if (isset($_POST['car_my_account_submit'])) {
        // Verify nonce for security
        if (!isset($_POST['car_my_account_nonce']) || !wp_verify_nonce($_POST['car_my_account_nonce'], 'car_my_account_update')) {
            $message  = 'Security check failed. Please try again.';
            $is_error = true;
        } else {
            $new_email  = isset($_POST['car_email']) ? sanitize_email($_POST['car_email']) : '';
            $new_mobile = isset($_POST['car_mobile_phone']) ? sanitize_text_field($_POST['car_mobile_phone']) : '';
            $new_password = isset($_POST['car_new_password']) ? $_POST['car_new_password'] : '';
            $confirm_password = isset($_POST['car_confirm_password']) ? $_POST['car_confirm_password'] : '';

            // Validate email
            if (!$new_email || !is_email($new_email)) {
                $message  = 'Please enter a valid email address.';
                $is_error = true;
            } else {
                // Ensure the email isn't used by another account
                $existing_id = email_exists($new_email);
                if ($existing_id && intval($existing_id) !== intval($user_id)) {
                    $message  = 'That email address is already in use.';
                    $is_error = true;
                }
            }

            // Validate password if provided
            if (!empty($new_password) || !empty($confirm_password)) {
                if ($new_password !== $confirm_password) {
                    $message  = 'Passwords do not match.';
                    $is_error = true;
                } elseif (strlen($new_password) < 8) {
                    $message  = 'Password must be at least 8 characters long.';
                    $is_error = true;
                }
            }

            // If there are no validation errors, attempt to update
            if (!$is_error) {
                // Update email only if it has changed
                if (strtolower($new_email) !== strtolower($user->user_email)) {
                    $result = wp_update_user([
                        'ID'         => $user_id,
                        'user_email' => $new_email,
                    ]);
                    if (is_wp_error($result)) {
                        $message  = $result->get_error_message();
                        $is_error = true;
                    }
                }

                // Update password if provided
                if (!$is_error && !empty($new_password)) {
                    $result = wp_update_user([
                        'ID'        => $user_id,
                        'user_pass' => $new_password,
                    ]);
                    if (is_wp_error($result)) {
                        $message  = $result->get_error_message();
                        $is_error = true;
                    } else {
                        // Mark first login as complete
                        update_user_meta($user_id, 'first_login_complete', true);
                    }
                }

                // Update mobile phone meta
                if (!$is_error) {
                    update_user_meta($user_id, 'mobile_phone', $new_mobile);
                    $message = 'Account updated successfully.';
                    
                    // If password was set on first login, show special message
                    if (!empty($new_password) && $first_login) {
                        $message = 'Welcome! Your password has been set and your account is ready to use.';
                    }
                }
            }
        }

        // Refresh user info after update
        $user = wp_get_current_user();
    }

    // Retrieve mobile phone meta
    $mobile_phone = get_user_meta($user_id, 'mobile_phone', true);

    // Determine church affiliation label
    $church_label = '—';
    $church_id = get_user_meta($user_id, 'assigned_church', true);
    if ($church_id) {
        $term = get_term($church_id, 'church');
        if ($term && !is_wp_error($term)) {
            $church_label = $term->name;
        }
    }

    // Build the form output
    ob_start();
    ?>
    <div class="car-my-account car-card" style="max-width:720px; margin: 0 auto;">
        <h1>My Account</h1>
        
        <?php if ($first_login && !$message) : ?>
            <div class="car-alert car-alert-warning" style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin-bottom: 20px; border-radius: 4px;">
                <strong>🎉 Welcome!</strong> Please set your password below to secure your account.
            </div>
        <?php endif; ?>
        
        <?php if ($message) : ?>
            <div class="car-alert <?php echo $is_error ? 'car-alert-error' : 'car-alert-success'; ?>">
                <?php echo esc_html($message); ?>
            </div>
        <?php endif; ?>
        
        <form method="post">
            <?php wp_nonce_field('car_my_account_update', 'car_my_account_nonce'); ?>
            
            <div class="car-field">
                <label for="car_email">Email</label>
                <input id="car_email" class="car-input" name="car_email" type="email" value="<?php echo esc_attr($user->user_email); ?>" required>
            </div>
            
            <div class="car-field">
                <label for="car_mobile_phone">Mobile Phone</label>
                <input id="car_mobile_phone" class="car-input" name="car_mobile_phone" type="text" value="<?php echo esc_attr($mobile_phone); ?>" placeholder="+1xxxxxxxxxx">
            </div>
            
            <div class="car-field">
                <label>Church Affiliation</label>
                <input type="text" class="car-input car-input-disabled" value="<?php echo esc_attr($church_label); ?>" disabled title="To change your church affiliation, email webmaster@etndi.org.">
                <small class="car-help">To change your church affiliation, email webmaster@etndi.org.</small>
            </div>
            
            <hr style="margin: 30px 0; border: none; border-top: 1px solid #e0e0e0;">
            
            <h3 id="password-section" style="margin-bottom: 15px;">
                <?php echo $first_login ? 'Set Your Password' : 'Change Password'; ?>
            </h3>
            
            <?php if ($first_login) : ?>
                <p style="color: #666; margin-bottom: 20px;">Create a secure password for your account (at least 8 characters).</p>
            <?php else : ?>
                <p style="color: #666; margin-bottom: 20px;">Leave blank to keep your current password.</p>
            <?php endif; ?>
            
            <div class="car-field">
                <label for="car_new_password">New Password</label>
                <input id="car_new_password" class="car-input" name="car_new_password" type="password" <?php echo $first_login ? 'required' : ''; ?> minlength="8">
            </div>
            
            <div class="car-field">
                <label for="car_confirm_password">Confirm Password</label>
                <input id="car_confirm_password" class="car-input" name="car_confirm_password" type="password" <?php echo $first_login ? 'required' : ''; ?> minlength="8">
            </div>
            
            <div class="car-field" style="margin-top: 18px;">
                <button type="submit" name="car_my_account_submit" value="1" class="car-btn">
                    <?php echo $first_login ? 'Set Password & Complete Setup' : 'Save Changes'; ?>
                </button>
            </div>
        </form>
    </div>
    
    <?php if ($first_login) : ?>
        <script>
        // Auto-scroll to password section on first login
        document.addEventListener('DOMContentLoaded', function() {
            setTimeout(function() {
                var passwordSection = document.getElementById('password-section');
                if (passwordSection) {
                    passwordSection.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    // Focus on password field
                    var passwordField = document.getElementById('car_new_password');
                    if (passwordField) {
                        passwordField.focus();
                    }
                }
            }, 500);
        });
        </script>
    <?php endif; ?>
    <?php
    return ob_get_clean();
}
add_shortcode('car_my_account', 'car_my_account_shortcode');