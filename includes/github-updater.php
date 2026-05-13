<?php
/**
 * GitHub Auto-Updater for Church Attendance Reports
 *
 * Checks the GitHub releases API for new versions and wires into
 * WordPress's built-in update system. Also serves the plugin's
 * README.md as the "View Details" content in the Plugins list.
 *
 * GitHub repo: https://github.com/bokelleher/car
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class CAR_GitHub_Updater {

    private string $plugin_slug;   // directory/file.php
    private string $plugin_file;   // absolute path to main plugin file
    private string $github_user  = 'bokelleher';
    private string $github_repo  = 'car';
    private string $version;

    // Transient TTLs
    private int $release_ttl = 12 * HOUR_IN_SECONDS;
    private int $readme_ttl  = 24 * HOUR_IN_SECONDS;

    public function __construct( string $plugin_file, string $version ) {
        $this->plugin_file = $plugin_file;
        $this->plugin_slug = plugin_basename( $plugin_file );
        $this->version     = $version;

        add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_for_update' ] );
        add_filter( 'plugins_api',                           [ $this, 'plugin_info' ], 20, 3 );
        add_filter( 'upgrader_source_selection',             [ $this, 'fix_directory_name' ], 10, 4 );
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function api_url( string $endpoint ): string {
        return "https://api.github.com/repos/{$this->github_user}/{$this->github_repo}/{$endpoint}";
    }

    private function raw_url( string $path ): string {
        return "https://raw.githubusercontent.com/{$this->github_user}/{$this->github_repo}/main/{$path}";
    }

    private function fetch_latest_release(): ?object {
        $cache_key = 'car_github_release_' . $this->github_repo;
        $cached    = get_transient( $cache_key );
        if ( $cached !== false ) {
            return $cached ?: null;
        }

        $response = wp_remote_get( $this->api_url( 'releases/latest' ), [
            'timeout' => 10,
            'headers' => [
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
            ],
        ] );

        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            set_transient( $cache_key, false, 30 * MINUTE_IN_SECONDS ); // short TTL on failure
            return null;
        }

        $release = json_decode( wp_remote_retrieve_body( $response ) );
        set_transient( $cache_key, $release, $this->release_ttl );
        return $release;
    }

    private function fetch_readme(): string {
        $cache_key = 'car_github_readme_' . $this->github_repo;
        $cached    = get_transient( $cache_key );
        if ( $cached !== false ) {
            return (string) $cached;
        }

        $response = wp_remote_get( $this->raw_url( 'README.md' ), [
            'timeout'    => 10,
            'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
        ] );

        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            set_transient( $cache_key, '', 30 * MINUTE_IN_SECONDS );
            return '';
        }

        $markdown = wp_remote_retrieve_body( $response );
        set_transient( $cache_key, $markdown, $this->readme_ttl );
        return $markdown;
    }

    /**
     * Very lightweight Markdown → HTML converter for the View Details panel.
     * Handles headings, bold, inline code, code blocks, and lists.
     */
    private function markdown_to_html( string $md ): string {
        $html = esc_html( $md );

        // Fenced code blocks
        $html = preg_replace( '/```[a-z]*\n([\s\S]*?)```/m', '<pre><code>$1</code></pre>', $html );

        // Headings
        $html = preg_replace( '/^### (.+)$/m', '<h4>$1</h4>', $html );
        $html = preg_replace( '/^## (.+)$/m',  '<h3>$1</h3>', $html );
        $html = preg_replace( '/^# (.+)$/m',   '<h2>$1</h2>', $html );

        // Bold
        $html = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $html );

        // Inline code
        $html = preg_replace( '/`(.+?)`/', '<code>$1</code>', $html );

        // Unordered list items
        $html = preg_replace( '/^[-*] (.+)$/m', '<li>$1</li>', $html );
        $html = preg_replace( '/(<li>.*<\/li>\n?)+/', '<ul>$0</ul>', $html );

        // Horizontal rules
        $html = preg_replace( '/^---+$/m', '<hr>', $html );

        // Paragraphs (double newlines)
        $html = preg_replace( '/\n{2,}/', '</p><p>', $html );

        return '<p>' . $html . '</p>';
    }

    // ── WordPress hooks ──────────────────────────────────────────────────────

    /**
     * Inject update data into the WordPress transient if a newer release exists.
     */
    public function check_for_update( object $transient ): object {
        if ( empty( $transient->checked ) ) {
            return $transient;
        }

        $release = $this->fetch_latest_release();
        if ( ! $release ) {
            return $transient;
        }

        // Strip leading 'v' from tag name
        $latest_version = ltrim( $release->tag_name ?? '', 'v' );

        if ( version_compare( $latest_version, $this->version, '>' ) ) {
            $plugin_dir = dirname( $this->plugin_slug ); // church-attendance-plugin

            $transient->response[ $this->plugin_slug ] = (object) [
                'slug'        => $plugin_dir,
                'plugin'      => $this->plugin_slug,
                'new_version' => $latest_version,
                'url'         => "https://github.com/{$this->github_user}/{$this->github_repo}",
                'package'     => $release->zipball_url ?? '',
                'icons'       => [],
                'banners'     => [],
                'requires'    => '6.0',
                'tested'      => '6.7',
                'requires_php'=> '8.0',
            ];
        }

        return $transient;
    }

    /**
     * Serve plugin info for the "View Details" modal in the Plugins list.
     */
    public function plugin_info( mixed $result, string $action, object $args ): mixed {
        if ( $action !== 'plugin_information' ) {
            return $result;
        }

        $plugin_dir = dirname( $this->plugin_slug ); // church-attendance-plugin
        if ( ( $args->slug ?? '' ) !== $plugin_dir ) {
            return $result;
        }

        $release  = $this->fetch_latest_release();
        $markdown = $this->fetch_readme();
        $sections = [];

        if ( $markdown ) {
            $sections['description'] = $this->markdown_to_html( $markdown );
        } else {
            $sections['description'] = '<p>See the full documentation at <a href="https://github.com/'
                . esc_attr( $this->github_user ) . '/' . esc_attr( $this->github_repo ) . '" target="_blank">GitHub</a>.</p>';
        }

        $latest_version = $release ? ltrim( $release->tag_name ?? '', 'v' ) : $this->version;

        $changelog = '';
        if ( $release && ! empty( $release->body ) ) {
            $changelog = $this->markdown_to_html( $release->body );
        }
        if ( $changelog ) {
            $sections['changelog'] = $changelog;
        }

        return (object) [
            'name'          => 'Church Attendance Reports',
            'slug'          => $plugin_dir,
            'version'       => $latest_version,
            'author'        => '<a href="https://github.com/' . esc_attr( $this->github_user ) . '/' . esc_attr( $this->github_repo ) . '">Bo Kelleher</a>',
            'author_profile'=> 'https://github.com/' . $this->github_user,
            'homepage'      => "https://github.com/{$this->github_user}/{$this->github_repo}",
            'requires'      => '6.0',
            'tested'        => '6.7',
            'requires_php'  => '8.0',
            'last_updated'  => $release ? date( 'Y-m-d', strtotime( $release->published_at ?? 'now' ) ) : date( 'Y-m-d' ),
            'sections'      => $sections,
            'download_link' => $release->zipball_url ?? '',
        ];
    }

    /**
     * GitHub zips extract to "user-repo-hash/" — rename to the correct plugin directory.
     */
    public function fix_directory_name( string $source, string $remote_source, object $upgrader, array $hook_extra ): string {
        if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->plugin_slug ) {
            return $source;
        }

        $correct_dir = trailingslashit( dirname( $source ) ) . dirname( $this->plugin_slug ) . '/';

        if ( $source !== $correct_dir ) {
            global $wp_filesystem;
            if ( $wp_filesystem->move( $source, $correct_dir ) ) {
                return $correct_dir;
            }
        }

        return $source;
    }
}

// Instantiate — pass the main plugin file and current version
new CAR_GitHub_Updater( CHURCH_ATTENDANCE_PLUGIN_FILE, CAR_PLUGIN_VERSION );
