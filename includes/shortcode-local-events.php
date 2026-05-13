<?php
/**
 * Church Events Display Shortcode
 * Professional design matching ETNDI Directory aesthetic
 * 
 * @version 3.1.1
 * @date 2026-02-12
 * 
 * CHANGELOG:
 * v3.1.1 - 2026-02-12 - Added class_exists guard to prevent fatal redeclaration error
 * v3.1.0 - 2026-02-12 - CRITICAL FIX: Output CSS directly in shortcode to ensure it loads
 * v3.0.0 - 2026-02-12 - Complete redesign to match ETNDI Directory CSS aesthetic
 * v2.1.0 - 2026-02-12 - Professional redesign: removed emojis, fixed spacing, centered layout
 * v2.0.0 - 2026-02-12 - Added pagination, date range filters, search
 * v1.0.0 - Initial version
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Prevent class redeclaration
if (!class_exists('CAR_Church_Events_Shortcode', false)) {

class CAR_Church_Events_Shortcode {
    
    const VERSION = '3.1.1';
    
    private static $styles_printed = false;
    
    public function __construct() {
        add_shortcode('church_events', [$this, 'render_church_events']);
    }
    
    public function render_church_events($atts) {
        $atts = shortcode_atts([
            'church_id' => '',
            'limit' => 10,
            'show_past' => false,
            'show_filters' => true,
            'show_search' => true,
            'show_pagination' => true
        ], $atts);
        
        $church_id = $atts['church_id'];
        if (empty($church_id) && is_user_logged_in()) {
            $church_id = get_user_meta(get_current_user_id(), 'assigned_church', true);
        }
        
        if (empty($church_id)) {
            return '<div class="etndi-error">No church specified.</div>';
        }
        
        $church = get_term($church_id, 'church');
        if (!$church || is_wp_error($church)) {
            return '<div class="etndi-error">Church not found.</div>';
        }
        
        $church_tag = $this->get_or_create_church_tag($church->name);
        if (!$church_tag) {
            return '<div class="etndi-error">Unable to load events.</div>';
        }
        
        // Get filter values from URL
        $paged = get_query_var('paged') ? get_query_var('paged') : (isset($_GET['event_page']) ? intval($_GET['event_page']) : 1);
        $per_page = isset($_GET['per_page']) ? intval($_GET['per_page']) : intval($atts['limit']);
        $date_filter = isset($_GET['date_filter']) ? sanitize_text_field($_GET['date_filter']) : 'upcoming';
        $search = isset($_GET['event_search']) ? sanitize_text_field($_GET['event_search']) : '';
        
        // Build query args
        $args = [
            'post_type' => 'mec-events',
            'posts_per_page' => $per_page,
            'paged' => $paged,
            'tax_query' => [
                [
                    'taxonomy' => 'post_tag',
                    'field' => 'term_id',
                    'terms' => $church_tag->term_id
                ]
            ],
            'meta_key' => 'mec_start_date',
            'orderby' => 'meta_value',
            'order' => 'ASC'
        ];
        
        // Add search
        if (!empty($search)) {
            $args['s'] = $search;
        }
        
        // Add date filtering
        $meta_query = [];
        
        switch ($date_filter) {
            case 'this_month':
                $start_date = date('Y-m-01');
                $end_date = date('Y-m-t');
                $meta_query[] = [
                    'key' => 'mec_start_date',
                    'value' => [$start_date, $end_date],
                    'compare' => 'BETWEEN',
                    'type' => 'DATE'
                ];
                break;
                
            case 'next_month':
                $start_date = date('Y-m-01', strtotime('+1 month'));
                $end_date = date('Y-m-t', strtotime('+1 month'));
                $meta_query[] = [
                    'key' => 'mec_start_date',
                    'value' => [$start_date, $end_date],
                    'compare' => 'BETWEEN',
                    'type' => 'DATE'
                ];
                break;
                
            case 'upcoming':
            default:
                if (!$atts['show_past']) {
                    $meta_query[] = [
                        'key' => 'mec_start_date',
                        'value' => date('Y-m-d'),
                        'compare' => '>=',
                        'type' => 'DATE'
                    ];
                }
                break;
                
            case 'past':
                $meta_query[] = [
                    'key' => 'mec_start_date',
                    'value' => date('Y-m-d'),
                    'compare' => '<',
                    'type' => 'DATE'
                ];
                $args['order'] = 'DESC';
                break;
        }
        
        if (!empty($meta_query)) {
            $args['meta_query'] = $meta_query;
        }
        
        $events = new WP_Query($args);
        
        ob_start();
        
        // Output styles once per page load
        if (!self::$styles_printed) {
            echo '<style>' . $this->get_inline_styles() . '</style>';
            self::$styles_printed = true;
        }
        ?>
        <div class="etndi-events-wrapper">
            
            <!-- Header -->
            <div class="etndi-events-header">
                <h2 class="etndi-events-title"><?php echo esc_html($church->name); ?> Events</h2>
                <span class="etndi-event-count"><?php echo $events->found_posts; ?> event<?php echo $events->found_posts !== 1 ? 's' : ''; ?> found</span>
            </div>
            
            <?php if ($atts['show_filters'] || $atts['show_search']) : ?>
            <!-- Filters -->
            <div class="etndi-events-filters">
                <form method="get" class="etndi-filter-form">
                    <!-- Preserve query vars -->
                    <?php foreach ($_GET as $key => $value) : 
                        if (!in_array($key, ['event_page', 'per_page', 'date_filter', 'event_search'])) : ?>
                        <input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($value); ?>">
                    <?php endif; endforeach; ?>
                    
                    <?php if ($atts['show_search']) : ?>
                    <div class="etndi-filter-group etndi-filter-search">
                        <label for="event_search">Search Events</label>
                        <input type="text" 
                               id="event_search" 
                               name="event_search" 
                               value="<?php echo esc_attr($search); ?>" 
                               placeholder="Search by title...">
                    </div>
                    <?php endif; ?>
                    
                    <?php if ($atts['show_filters']) : ?>
                    <div class="etndi-filter-group">
                        <label for="date_filter">Date Range</label>
                        <select name="date_filter" id="date_filter">
                            <option value="upcoming" <?php selected($date_filter, 'upcoming'); ?>>All Upcoming</option>
                            <option value="this_month" <?php selected($date_filter, 'this_month'); ?>>This Month</option>
                            <option value="next_month" <?php selected($date_filter, 'next_month'); ?>>Next Month</option>
                            <option value="past" <?php selected($date_filter, 'past'); ?>>Past Events</option>
                        </select>
                    </div>
                    
                    <div class="etndi-filter-group">
                        <label for="per_page">Show</label>
                        <select name="per_page" id="per_page">
                            <option value="5" <?php selected($per_page, 5); ?>>5</option>
                            <option value="10" <?php selected($per_page, 10); ?>>10</option>
                            <option value="20" <?php selected($per_page, 20); ?>>20</option>
                            <option value="50" <?php selected($per_page, 50); ?>>50</option>
                        </select>
                    </div>
                    <?php endif; ?>
                    
                    <div class="etndi-filter-actions">
                        <button type="submit" class="etndi-btn-primary">Apply Filters</button>
                        <a href="<?php echo strtok($_SERVER['REQUEST_URI'], '?'); ?>" class="etndi-btn-secondary">Clear</a>
                    </div>
                </form>
            </div>
            <?php endif; ?>
            
            <?php if (!$events->have_posts()) : ?>
                <div class="etndi-no-results">No events found matching your criteria.</div>
            <?php else : ?>
                <!-- Events Grid -->
                <div class="etndi-events-grid">
                    <?php while ($events->have_posts()) : $events->the_post(); 
                        $event_id = get_the_ID();
                        $start_date = get_post_meta($event_id, 'mec_start_date', true);
                        $start_hour = get_post_meta($event_id, 'mec_start_time_hour', true);
                        $start_minutes = get_post_meta($event_id, 'mec_start_time_minutes', true);
                        $start_ampm = get_post_meta($event_id, 'mec_start_time_ampm', true);
                        $is_recurring = get_post_meta($event_id, 'mec_repeat_status', true);
                    ?>
                    <div class="etndi-event-card">
                        <?php if (has_post_thumbnail()) : ?>
                            <div class="etndi-event-photo-wrapper">
                                <a href="<?php the_permalink(); ?>">
                                    <?php the_post_thumbnail('medium', ['class' => 'etndi-event-photo']); ?>
                                </a>
                                <?php if ($is_recurring) : ?>
                                    <span class="etndi-recurring-badge">Recurring</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        
                        <div class="etndi-event-info">
                            <h3 class="etndi-event-name">
                                <a href="<?php the_permalink(); ?>"><?php the_title(); ?></a>
                            </h3>
                            
                            <div class="etndi-event-meta">
                                <div class="etndi-event-date">
                                    <span class="etndi-meta-label">Date:</span>
                                    <span class="etndi-meta-value"><?php echo date('l, F j, Y', strtotime($start_date)); ?></span>
                                </div>
                                <?php if ($start_hour && $start_minutes !== '') : ?>
                                <div class="etndi-event-time">
                                    <span class="etndi-meta-label">Time:</span>
                                    <span class="etndi-meta-value"><?php echo $start_hour . ':' . str_pad($start_minutes, 2, '0', STR_PAD_LEFT) . ' ' . $start_ampm; ?></span>
                                </div>
                                <?php endif; ?>
                            </div>
                            
                            <?php if (get_the_excerpt()) : ?>
                                <div class="etndi-event-excerpt">
                                    <?php the_excerpt(); ?>
                                </div>
                            <?php endif; ?>
                            
                            <a href="<?php the_permalink(); ?>" class="etndi-event-link">View Details</a>
                        </div>
                    </div>
                    <?php endwhile; ?>
                </div>
                
                <?php if ($atts['show_pagination'] && $events->max_num_pages > 1) : ?>
                <!-- Pagination -->
                <div class="etndi-events-pagination">
                    <?php
                    $big = 999999999;
                    echo paginate_links([
                        'base' => str_replace($big, '%#%', esc_url(get_pagenum_link($big))),
                        'format' => '?event_page=%#%',
                        'current' => max(1, $paged),
                        'total' => $events->max_num_pages,
                        'prev_text' => '← Previous',
                        'next_text' => 'Next →',
                        'add_args' => [
                            'per_page' => $per_page,
                            'date_filter' => $date_filter,
                            'event_search' => $search
                        ],
                        'type' => 'list',
                        'end_size' => 2,
                        'mid_size' => 2
                    ]);
                    ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>
            
            <?php wp_reset_postdata(); ?>
        </div>
        <?php
        return ob_get_clean();
    }
    
    private function get_or_create_church_tag($church_name) {
        $tag = get_term_by('name', $church_name, 'post_tag');
        
        if (!$tag) {
            $result = wp_insert_term($church_name, 'post_tag');
            if (!is_wp_error($result)) {
                $tag = get_term($result['term_id'], 'post_tag');
            }
        }
        
        return $tag;
    }
    
    private function get_inline_styles() {
        return <<<CSS
/* Import Google Fonts */
@import url('https://fonts.googleapis.com/css2?family=Jost:wght@400;500;600;700&family=Open+Sans:wght@400;600;700&display=swap');

/* ETNDI Events - Matching Directory Aesthetic */

/* Color Variables */
:root {
    --etndi-navy: #1a3a52;
    --etndi-primary: #2c5282;
    --etndi-primary-light: #3182ce;
    --etndi-accent: #4299e1;
    --etndi-text-dark: #2d3748;
    --etndi-text-body: #4a5568;
    --etndi-text-muted: #718096;
    --etndi-bg-white: #ffffff;
    --etndi-bg-light: #f7fafc;
    --etndi-bg-gray: #edf2f7;
    --etndi-border: #e2e8f0;
    --etndi-shadow-sm: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px 0 rgba(0, 0, 0, 0.06);
    --etndi-shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
    --etndi-shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
    --etndi-font-heading: 'Jost', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    --etndi-font-body: 'Open Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
}

/* Wrapper */
.etndi-events-wrapper {
    font-family: var(--etndi-font-body);
    color: var(--etndi-text-body);
    line-height: 1.65;
    max-width: 1200px;
    margin: 40px auto 60px;
    padding: 0 20px;
}

/* Header */
.etndi-events-header {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    margin-bottom: 35px;
    padding-bottom: 20px;
    border-bottom: 3px solid var(--etndi-primary);
}

.etndi-events-title {
    font-family: var(--etndi-font-heading);
    font-size: 2.25rem;
    font-weight: 600;
    color: var(--etndi-navy);
    margin: 0;
    letter-spacing: -0.02em;
    line-height: 1.2;
}

.etndi-event-count {
    color: var(--etndi-text-muted);
    font-size: 1rem;
    font-weight: 500;
}

/* Filters */
.etndi-events-filters {
    background: var(--etndi-bg-light);
    padding: 30px;
    border-radius: 8px;
    margin-bottom: 40px;
    border: 1px solid var(--etndi-border);
}

.etndi-filter-form {
    display: grid;
    grid-template-columns: 2fr 1fr 1fr auto;
    gap: 20px;
    align-items: end;
}

.etndi-filter-group label {
    display: block;
    margin-bottom: 8px;
    font-weight: 600;
    color: var(--etndi-text-dark);
    font-size: 0.9rem;
}

.etndi-filter-group input[type="text"],
.etndi-filter-group select {
    width: 100%;
    padding: 10px 14px;
    border: 1px solid var(--etndi-border);
    border-radius: 6px;
    font-size: 1rem;
    font-family: var(--etndi-font-body);
    transition: all 0.2s ease;
    background: white;
}

.etndi-filter-group input[type="text"]:focus,
.etndi-filter-group select:focus {
    outline: none;
    border-color: var(--etndi-primary);
    box-shadow: 0 0 0 3px rgba(44, 82, 130, 0.1);
}

.etndi-filter-actions {
    display: flex;
    gap: 12px;
}

.etndi-btn-primary,
.etndi-btn-secondary {
    padding: 10px 24px;
    border-radius: 6px;
    font-size: 0.95rem;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    transition: all 0.2s ease;
    display: inline-block;
    font-family: var(--etndi-font-heading);
}

.etndi-btn-primary {
    background: var(--etndi-primary);
    color: white;
    border: none;
}

.etndi-btn-primary:hover {
    background: var(--etndi-primary-light);
    transform: translateY(-1px);
    box-shadow: var(--etndi-shadow-md);
}

.etndi-btn-secondary {
    background: white;
    color: var(--etndi-text-dark);
    border: 1px solid var(--etndi-border);
}

.etndi-btn-secondary:hover {
    background: var(--etndi-bg-light);
    border-color: var(--etndi-primary);
}

/* Events Grid */
.etndi-events-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
    gap: 28px;
    margin-bottom: 50px;
}

/* Event Card */
.etndi-event-card {
    background: var(--etndi-bg-white);
    border: 1px solid var(--etndi-border);
    border-radius: 8px;
    overflow: hidden;
    transition: all 0.2s ease;
    box-shadow: var(--etndi-shadow-sm);
}

.etndi-event-card:hover {
    transform: translateY(-4px);
    box-shadow: var(--etndi-shadow-lg);
    border-color: var(--etndi-primary-light);
}

.etndi-event-photo-wrapper {
    position: relative;
    overflow: hidden;
    background: var(--etndi-bg-light);
}

.etndi-event-photo {
    width: 100%;
    height: auto;
    aspect-ratio: 16/9;
    object-fit: cover;
    display: block;
    transition: transform 0.3s ease;
}

.etndi-event-card:hover .etndi-event-photo {
    transform: scale(1.05);
}

.etndi-recurring-badge {
    position: absolute;
    top: 12px;
    right: 12px;
    background: var(--etndi-primary);
    color: white;
    padding: 5px 12px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    font-family: var(--etndi-font-heading);
    text-transform: uppercase;
    letter-spacing: 0.03em;
}

.etndi-event-info {
    padding: 24px;
}

.etndi-event-name {
    font-family: var(--etndi-font-heading);
    font-size: 1.35rem;
    font-weight: 600;
    margin: 0 0 16px 0;
    color: var(--etndi-navy);
    line-height: 1.3;
    letter-spacing: -0.01em;
}

.etndi-event-name a {
    color: var(--etndi-navy);
    text-decoration: none;
    transition: color 0.2s ease;
}

.etndi-event-name a:hover {
    color: var(--etndi-primary-light);
}

.etndi-event-meta {
    margin-bottom: 16px;
    padding-bottom: 16px;
    border-bottom: 1px solid var(--etndi-border);
}

.etndi-event-date,
.etndi-event-time {
    display: flex;
    margin-bottom: 8px;
    font-size: 0.95rem;
}

.etndi-meta-label {
    font-weight: 600;
    color: var(--etndi-text-dark);
    min-width: 60px;
}

.etndi-meta-value {
    color: var(--etndi-text-body);
}

.etndi-event-excerpt {
    color: var(--etndi-text-body);
    line-height: 1.7;
    margin-bottom: 18px;
    font-size: 0.95rem;
}

.etndi-event-link {
    color: var(--etndi-accent);
    text-decoration: none;
    font-weight: 600;
    font-size: 0.95rem;
    transition: color 0.2s ease;
    display: inline-block;
}

.etndi-event-link:hover {
    color: var(--etndi-primary);
    text-decoration: underline;
}

/* No Results */
.etndi-no-results,
.etndi-error {
    padding: 40px 30px;
    background: var(--etndi-bg-light);
    border-left: 4px solid var(--etndi-primary);
    color: var(--etndi-text-body);
    border-radius: 6px;
    font-size: 1.05rem;
    text-align: center;
}

/* Pagination */
.etndi-events-pagination {
    margin-top: 50px;
    display: flex;
    justify-content: center;
}

.etndi-events-pagination ul {
    display: flex;
    gap: 8px;
    list-style: none;
    margin: 0;
    padding: 0;
    align-items: center;
}

.etndi-events-pagination li {
    margin: 0;
}

.etndi-events-pagination a,
.etndi-events-pagination span {
    display: inline-block;
    padding: 12px 18px;
    min-width: 48px;
    text-align: center;
    background: white;
    border: 1px solid var(--etndi-border);
    border-radius: 6px;
    color: var(--etndi-primary);
    text-decoration: none;
    font-weight: 600;
    font-size: 1rem;
    transition: all 0.2s ease;
    font-family: var(--etndi-font-heading);
}

.etndi-events-pagination a:hover {
    background: var(--etndi-primary);
    color: white;
    border-color: var(--etndi-primary);
    transform: translateY(-2px);
    box-shadow: var(--etndi-shadow-md);
}

.etndi-events-pagination .current {
    background: var(--etndi-primary);
    color: white;
    border-color: var(--etndi-primary);
}

.etndi-events-pagination .dots {
    border: none;
    background: transparent;
    color: var(--etndi-text-muted);
}

/* Responsive */
@media (max-width: 992px) {
    .etndi-filter-form {
        grid-template-columns: 1fr 1fr;
    }
    
    .etndi-filter-search {
        grid-column: 1 / -1;
    }
    
    .etndi-filter-actions {
        grid-column: 1 / -1;
    }
}

@media (max-width: 768px) {
    .etndi-events-wrapper {
        padding: 0 15px;
    }
    
    .etndi-events-title {
        font-size: 1.75rem;
    }
    
    .etndi-events-header {
        flex-direction: column;
        align-items: flex-start;
        gap: 8px;
    }
    
    .etndi-filter-form {
        grid-template-columns: 1fr;
    }
    
    .etndi-filter-actions {
        flex-direction: column;
        width: 100%;
    }
    
    .etndi-btn-primary,
    .etndi-btn-secondary {
        width: 100%;
        text-align: center;
    }
    
    .etndi-events-grid {
        grid-template-columns: 1fr;
        gap: 24px;
    }
    
    .etndi-events-pagination a,
    .etndi-events-pagination span {
        padding: 10px 14px;
        min-width: 42px;
        font-size: 0.9rem;
    }
}

@media (max-width: 480px) {
    .etndi-events-pagination .page-numbers:not(.prev):not(.next):not(.current) {
        display: none;
    }
    
    .etndi-events-pagination .current {
        display: inline-block;
    }
}
CSS;
    }
}

} // end class_exists('CAR_Church_Events_Shortcode')

// Only instantiate if class was successfully declared
if (class_exists('CAR_Church_Events_Shortcode')) {
    new CAR_Church_Events_Shortcode();
}