<?php
/**
 * CAR Church Event Submission Form Shortcode
 *
 * Shortcode: [church_event_form]
 *
 * Creates MEC events directly (post + meta + taxonomy + mec_dates occurrences)
 * to avoid MEC REST nonce / permissions issues and the Jan 1, 1970 date problem.
 *
 * @version 1.0.15
 * @date 2026-02-13
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('CAR_Church_Event_Form_Shortcode', false)) {

class CAR_Church_Event_Form_Shortcode {

    const VERSION = '1.0.15';

    public function __construct() {
        add_shortcode('church_event_form', [$this, 'render']);
        add_action('init', [$this, 'handle_submit'], 20);
    }

    public function render($atts = []) {
        if (!is_user_logged_in()) {
            return '<div class="etndi-error">Please log in to submit an event.</div>';
        }

        $user_id = get_current_user_id();

        // Only allow your intended roles (adjust as needed)
        if (!$this->user_can_submit($user_id)) {
            return '<div class="etndi-error">You do not have permission to submit events.</div>';
        }

        // Basic nonce
        $nonce = wp_create_nonce('car_church_event_form');

        // Pull church assignment (adjust meta key to match your site)
        $church_id = get_user_meta($user_id, 'assigned_church', true);

        // MEC category + location can be hard-coded defaults or user-selectable
        // Keep your known working IDs as defaults:
        $default_category_id = 224; // "Local"
        $default_location_id = 191; // Cookeville (example)

        $msg = '';
        if (!empty($_GET['car_event_msg'])) {
            $msg = sanitize_text_field($_GET['car_event_msg']);
        }

        ob_start();
        ?>
        <div class="etndi-events-wrapper">
            <h2 class="etndi-events-title">Submit Church Event</h2>

            <?php if ($msg === 'success'): ?>
                <div class="etndi-no-results" style="border-left-color:#2c5282;">Event submitted successfully.</div>
            <?php elseif ($msg === 'error'): ?>
                <div class="etndi-error">There was an error submitting your event. Check the logs.</div>
            <?php endif; ?>

            <form method="post" class="etndi-filter-form" style="grid-template-columns: 1fr;">
                <input type="hidden" name="car_event_nonce" value="<?php echo esc_attr($nonce); ?>">
                <input type="hidden" name="car_submit_event" value="1">

                <div class="etndi-filter-group">
                    <label for="event_title">Title</label>
                    <input type="text" id="event_title" name="event_title" required>
                </div>

                <div class="etndi-filter-group">
                    <label for="event_description">Description</label>
                    <?php
                    wp_editor('', 'event_description', [
                        'textarea_name' => 'event_description',
                        'media_buttons' => false,
                        'teeny' => true,
                        'textarea_rows' => 8,
                    ]);
                    ?>
                </div>

                <div class="etndi-filter-group">
                    <label for="event_date">Date</label>
                    <input type="date" id="event_date" name="event_date" required>
                </div>

                <div class="etndi-filter-group" style="display:grid; grid-template-columns: 1fr 1fr; gap:16px;">
                    <div>
                        <label for="start_time">Start Time</label>
                        <input type="time" id="start_time" name="start_time" required>
                    </div>
                    <div>
                        <label for="end_time">End Time</label>
                        <input type="time" id="end_time" name="end_time" required>
                    </div>
                </div>

                <div class="etndi-filter-group" style="display:grid; grid-template-columns: 1fr 1fr; gap:16px;">
                    <div>
                        <label for="mec_category_id">Category</label>
                        <input type="number" id="mec_category_id" name="mec_category_id" value="<?php echo esc_attr($default_category_id); ?>">
                        <small style="color:#718096;">MEC Category Term ID</small>
                    </div>
                    <div>
                        <label for="mec_location_id">Location</label>
                        <input type="number" id="mec_location_id" name="mec_location_id" value="<?php echo esc_attr($default_location_id); ?>">
                        <small style="color:#718096;">MEC Location Term ID</small>
                    </div>
                </div>

                <div class="etndi-filter-group">
                    <label>
                        <input type="checkbox" name="recurring" value="weekly">
                        Weekly recurring (for 52 weeks)
                    </label>
                </div>

                <div class="etndi-filter-actions" style="justify-content:flex-start;">
                    <button type="submit" class="etndi-btn-primary">Submit Event</button>
                </div>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    public function handle_submit() {
        if (empty($_POST['car_submit_event'])) return;

        if (!is_user_logged_in()) {
            $this->redirect_with('error');
        }

        $user_id = get_current_user_id();
        if (!$this->user_can_submit($user_id)) {
            $this->redirect_with('error');
        }

        if (empty($_POST['car_event_nonce']) || !wp_verify_nonce($_POST['car_event_nonce'], 'car_church_event_form')) {
            error_log('[CAR_EVENT_FORM] Nonce failed');
            $this->redirect_with('error');
        }

        $title = sanitize_text_field($_POST['event_title'] ?? '');
        $content = wp_kses_post($_POST['event_description'] ?? '');
        $date = sanitize_text_field($_POST['event_date'] ?? '');
        $start_time = sanitize_text_field($_POST['start_time'] ?? '');
        $end_time = sanitize_text_field($_POST['end_time'] ?? '');

        $category_id = intval($_POST['mec_category_id'] ?? 0);
        $location_id = intval($_POST['mec_location_id'] ?? 0);

        $repeat_weekly = (!empty($_POST['recurring']) && $_POST['recurring'] === 'weekly');

        if (!$title || !$date || !$start_time || !$end_time) {
            error_log('[CAR_EVENT_FORM] Missing required fields');
            $this->redirect_with('error');
        }

        // Build timestamps (site timezone)
        $tz = wp_timezone();
        try {
            $start_dt = new DateTime($date . ' ' . $start_time, $tz);
            $end_dt   = new DateTime($date . ' ' . $end_time, $tz);
        } catch (Exception $e) {
            error_log('[CAR_EVENT_FORM] DateTime parse failed: ' . $e->getMessage());
            $this->redirect_with('error');
        }

        $start_ts = $start_dt->getTimestamp();
        $end_ts   = $end_dt->getTimestamp();

        if ($end_ts <= $start_ts) {
            error_log('[CAR_EVENT_FORM] End time must be after start time');
            $this->redirect_with('error');
        }

        // 1) Create MEC event post
        $event_id = wp_insert_post([
            'post_type' => 'mec-events',
            'post_title' => $title,
            'post_content' => $content,
            'post_status' => 'publish',
            'post_author' => $user_id,
        ], true);

        if (is_wp_error($event_id) || !$event_id) {
            error_log('[CAR_EVENT_FORM] wp_insert_post failed: ' . (is_wp_error($event_id) ? $event_id->get_error_message() : 'unknown'));
            $this->redirect_with('error');
        }

        // 2) Set MEC category + location taxonomies if provided
        if ($category_id > 0 && taxonomy_exists('mec_category')) {
            wp_set_object_terms($event_id, [$category_id], 'mec_category', false);
        }

        if ($location_id > 0 && taxonomy_exists('mec_location')) {
            wp_set_object_terms($event_id, [$location_id], 'mec_location', false);
            update_post_meta($event_id, 'mec_location_id', $location_id);
        }

        // 3) Set MEC meta dates to avoid 1970 issue
        // Core meta used by MEC in list/admin views
        update_post_meta($event_id, 'mec_start_date', $start_dt->format('Y-m-d'));
        update_post_meta($event_id, 'mec_start_datetime', $start_dt->format('Y-m-d H:i:s'));
        update_post_meta($event_id, 'mec_end_datetime', $end_dt->format('Y-m-d H:i:s'));

        // Time pieces some skins use
        update_post_meta($event_id, 'mec_start_time_hour', $start_dt->format('g'));
        update_post_meta($event_id, 'mec_start_time_minutes', $start_dt->format('i'));
        update_post_meta($event_id, 'mec_start_time_ampm', $start_dt->format('A'));

        update_post_meta($event_id, 'mec_end_time_hour', $end_dt->format('g'));
        update_post_meta($event_id, 'mec_end_time_minutes', $end_dt->format('i'));
        update_post_meta($event_id, 'mec_end_time_ampm', $end_dt->format('A'));

        // Repeat status
        update_post_meta($event_id, 'mec_repeat_status', $repeat_weekly ? 1 : 0);
        update_post_meta($event_id, 'mec_repeat_type', $repeat_weekly ? 'weekly' : '');
        update_post_meta($event_id, 'mec_repeat_interval', $repeat_weekly ? 7 : 1);

        // mec_date array (MEC reads this in places)
        $mec_date = [
            'start' => ['date' => $start_dt->format('Y-m-d'), 'hour' => $start_dt->format('g'), 'minutes' => $start_dt->format('i'), 'ampm' => $start_dt->format('A')],
            'end'   => ['date' => $end_dt->format('Y-m-d'),   'hour' => $end_dt->format('g'),   'minutes' => $end_dt->format('i'),   'ampm' => $end_dt->format('A')],
            'repeat'=> ['status' => $repeat_weekly ? 1 : 0, 'type' => $repeat_weekly ? 'weekly' : '', 'interval' => $repeat_weekly ? 7 : 1, 'end' => 'never'],
            'allday'=> 0,
        ];
        update_post_meta($event_id, 'mec_date', $mec_date);

        // 4) Insert occurrences into mec_dates table (this is what makes MEC calendars behave)
        $this->insert_mec_dates($event_id, $start_dt, $end_dt, $repeat_weekly ? 52 : 1);

        error_log('[CAR_EVENT_FORM] Event created OK: ' . $event_id);
        $this->redirect_with('success');
    }

    private function insert_mec_dates($event_id, DateTime $start_dt, DateTime $end_dt, $count) {
        global $wpdb;

        $table = $wpdb->prefix . 'mec_dates';
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if ($exists !== $table) {
            error_log('[CAR_EVENT_FORM] mec_dates table not found: ' . $table);
            return;
        }

        // clear any existing rows (safety)
        $wpdb->delete($table, ['post_id' => $event_id], ['%d']);

        for ($i = 0; $i < $count; $i++) {
            $s = clone $start_dt;
            $e = clone $end_dt;

            if ($i > 0) {
                // weekly step
                $s->modify('+' . $i . ' week');
                $e->modify('+' . $i . ' week');
            }

            $data = [
                'post_id' => (int)$event_id,
                'dstart'  => $s->format('Y-m-d'),
                'dend'    => $e->format('Y-m-d'),
                'tstart'  => (int)$s->getTimestamp(),
                'tend'    => (int)$e->getTimestamp(),
                'status'  => 'publish',
                'public'  => 1,
            ];

            $wpdb->insert($table, $data, ['%d','%s','%s','%d','%d','%s','%d']);
        }
    }

    private function redirect_with($msg) {
        $url = remove_query_arg(['car_event_msg']);
        $url = add_query_arg('car_event_msg', $msg, $url);
        wp_safe_redirect($url);
        exit;
    }

    private function user_can_submit($user_id) {
        $u = get_userdata($user_id);
        if (!$u) return false;

        // Adjust to match your actual roles:
        $allowed = ['district_admin', 'church_admin', 'church_reporter'];
        foreach ($allowed as $r) {
            if (in_array($r, (array)$u->roles, true)) return true;
        }
        return false;
    }
}

} // class exists guard

if (class_exists('CAR_Church_Event_Form_Shortcode')) {
    new CAR_Church_Event_Form_Shortcode();
}
