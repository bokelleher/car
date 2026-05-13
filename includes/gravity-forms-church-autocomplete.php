<?php
/**
 * Gravity Forms Church Autocomplete
 * 
 * Adds AJAX-powered autocomplete to the Church Affiliation field.
 * As users type, it searches the church taxonomy and displays matching results.
 * 
 * Installation:
 * 1. Place this file in: /wp-content/plugins/church-attendance-reports/includes/
 * 2. Place church-autocomplete.js in: /wp-content/plugins/church-attendance-reports/assets/js/
 * 3. Update CHURCH_FIELD_ID and FORM_ID below
 * 4. Add require_once to your main plugin file
 */

// Configuration - UPDATE THESE VALUES
if (!defined('CHURCH_FIELD_ID')) {
    define('CHURCH_FIELD_ID', 21); // Your Church Affiliation field ID
}
if (!defined('FORM_ID')) {
    define('FORM_ID', 1); // Your form ID
}

/**
 * Enqueue autocomplete scripts and styles
 */
function car_enqueue_church_autocomplete() {
    // Only load on pages with Gravity Forms
    if (!class_exists('GFCommon')) {
        return;
    }
    
    // Check if form is on the page
    global $post;
    if (!is_a($post, 'WP_Post')) {
        return;
    }
    
    if (!has_shortcode($post->post_content, 'gravityform')) {
        return;
    }
    
    // Enqueue jQuery UI Autocomplete
    wp_enqueue_script('jquery-ui-autocomplete');
    
    // Enqueue custom autocomplete script from plugin directory
    wp_enqueue_script(
        'car-church-autocomplete',
        plugins_url('../assets/js/church-autocomplete.js', __FILE__),
        array('jquery', 'jquery-ui-autocomplete'),
        '1.0.0',
        true
    );
    
    // Pass AJAX URL and field ID to JavaScript
    wp_localize_script('car-church-autocomplete', 'carAutocomplete', array(
        'ajaxurl' => admin_url('admin-ajax.php'),
        'formId' => FORM_ID,
        'fieldId' => CHURCH_FIELD_ID,
        'nonce' => wp_create_nonce('car_church_search')
    ));
    
    // Enqueue jQuery UI styles from WordPress core
    wp_enqueue_style('wp-jquery-ui-dialog');
    
    // Add comprehensive inline styles for beautiful autocomplete
    wp_add_inline_style('wp-jquery-ui-dialog', '
        /* Dropdown container */
        .ui-autocomplete {
            position: absolute;
            max-height: 400px;
            overflow-y: auto;
            overflow-x: hidden;
            z-index: 99999 !important;
            background: #ffffff;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
            padding: 4px 0;
            margin-top: 2px;
            list-style: none !important;
            list-style-type: none !important;
            list-style-position: outside !important;
            list-style-image: none !important;
        }
        
        /* Menu wrapper */
        .ui-menu {
            list-style: none !important;
            list-style-type: none !important;
            list-style-position: outside !important;
            list-style-image: none !important;
            padding: 0 !important;
            margin: 0 !important;
        }
        
        /* Individual menu items */
        .ui-menu-item {
            padding: 0 !important;
            margin: 0 !important;
            border: none !important;
            list-style: none !important;
            list-style-type: none !important;
            list-style-position: outside !important;
            list-style-image: none !important;
            display: block !important;
        }
        
        /* Remove ALL bullets */
        .ui-autocomplete li,
        .ui-menu-item,
        .ui-autocomplete li:before,
        .ui-menu-item:before {
            content: none !important;
            display: block !important;
            list-style: none !important;
            list-style-type: none !important;
            list-style-position: outside !important;
            list-style-image: none !important;
            background: none !important;
            padding-left: 0 !important;
            margin-left: 0 !important;
        }
        
        /* Item wrapper (the actual clickable link) */
        .ui-menu-item-wrapper {
            padding: 12px 16px;
            cursor: pointer;
            display: block;
            color: #374151;
            text-decoration: none;
            font-size: 15px;
            line-height: 1.5;
            transition: all 0.2s ease;
            border: none !important;
            background: transparent;
        }
        
        /* Hover state */
        .ui-menu-item-wrapper:hover {
            background-color: #f3f4f6;
            color: #1f2937;
        }
        
        /* Active/focused state */
        .ui-state-active,
        .ui-state-focus,
        .ui-menu-item-wrapper.ui-state-active,
        .ui-menu-item-wrapper.ui-state-focus {
            background-color: #2563eb !important;
            color: #ffffff !important;
            border: none !important;
            margin: 0 !important;
            font-weight: 500 !important;
        }
        
        /* Loading spinner */
        .church-autocomplete-loading {
            background-image: url("data:image/svg+xml,%3Csvg width=\'20\' height=\'20\' viewBox=\'0 0 20 20\' xmlns=\'http://www.w3.org/2000/svg\'%3E%3Ccircle cx=\'10\' cy=\'10\' r=\'8\' fill=\'none\' stroke=\'%232563eb\' stroke-width=\'2\'%3E%3Canimate attributeName=\'stroke-dasharray\' dur=\'1s\' values=\'1,200;100,200;100,200\' repeatCount=\'indefinite\'/%3E%3Canimate attributeName=\'stroke-dashoffset\' dur=\'1s\' values=\'0;-50;-100\' repeatCount=\'indefinite\'/%3E%3C/circle%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 12px center;
            background-size: 20px 20px;
            padding-right: 40px !important;
        }
        
        /* Gravity Forms specific overrides */
        .gform_wrapper .ui-autocomplete,
        .gform_wrapper .ui-menu,
        .gform_wrapper .ui-menu-item {
            list-style: none !important;
            list-style-type: none !important;
            list-style-image: none !important;
        }
        
        .gform_wrapper .ui-autocomplete li:before,
        .gform_wrapper .ui-menu-item:before {
            content: none !important;
            display: none !important;
        }
        
        /* Scrollbar styling for webkit browsers */
        .ui-autocomplete::-webkit-scrollbar {
            width: 8px;
        }
        
        .ui-autocomplete::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 4px;
        }
        
        .ui-autocomplete::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 4px;
        }
        
        .ui-autocomplete::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }
    ');
}
add_action('wp_enqueue_scripts', 'car_enqueue_church_autocomplete');

/**
 * AJAX handler for church search
 */
function car_ajax_search_churches() {
    // Verify nonce
    check_ajax_referer('car_church_search', 'nonce');
    
    // Get search term
    $search_term = isset($_GET['term']) ? sanitize_text_field($_GET['term']) : '';
    
    if (empty($search_term) || strlen($search_term) < 2) {
        wp_send_json_success(array());
        return;
    }
    
    // Search churches in taxonomy
    $args = array(
        'taxonomy'   => 'church',
        'hide_empty' => false,
        'search'     => $search_term,
        'number'     => 20, // Limit results
        'orderby'    => 'name',
        'order'      => 'ASC'
    );
    
    $churches = get_terms($args);
    
    $results = array();
    
    if (!is_wp_error($churches) && !empty($churches)) {
        foreach ($churches as $church) {
            $results[] = array(
                'id'    => $church->term_id,
                'label' => $church->name,
                'value' => $church->name
            );
        }
    }
    
    // If no exact matches, try broader search
    if (empty($results)) {
        $args['search'] = '*' . $search_term . '*';
        $churches = get_terms($args);
        
        if (!is_wp_error($churches) && !empty($churches)) {
            foreach ($churches as $church) {
                $results[] = array(
                    'id'    => $church->term_id,
                    'label' => $church->name,
                    'value' => $church->name
                );
            }
        }
    }
    
    wp_send_json_success($results);
}
add_action('wp_ajax_car_search_churches', 'car_ajax_search_churches');
add_action('wp_ajax_nopriv_car_search_churches', 'car_ajax_search_churches');

/**
 * Add data attribute to church field for easier targeting
 */
function car_add_church_field_attribute($field_content, $field, $value, $lead_id, $form_id) {
    // Only modify the church affiliation field
    if ($form_id == FORM_ID && $field->id == CHURCH_FIELD_ID) {
        $field_content = str_replace(
            'type=\'text\'',
            'type=\'text\' data-church-autocomplete=\'true\' autocomplete=\'off\'',
            $field_content
        );
    }
    return $field_content;
}
add_filter('gform_field_content', 'car_add_church_field_attribute', 10, 5);