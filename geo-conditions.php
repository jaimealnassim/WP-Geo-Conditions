<?php
/**
 * Plugin Name: Geo Conditions
 * Plugin URI:  https://nahnuplugins.com
 * Description: Geolocation-based element conditions, dynamic data tags, and geo-targeted content. Works with Bricks Builder, Elementor, and any cache plugin via AJAX loading. Detection via Cloudflare, Bunny.net CDN headers, and IP2Location API fallback.
 * Version:     1.0.0
 * Author:      Nahnu Plugins
 * Author URI:  https://nahnuplugins.com
 * License:     GPL-2.0+
 * Text Domain: geo-conditions
 */

defined( 'ABSPATH' ) || exit;

// ── Constants ────────────────────────────────────────────────────────────────

define( 'GEO_CONDITIONS_VERSION',  '1.0.0' );
define( 'GEO_CONDITIONS_FILE',     __FILE__ );
define( 'GEO_CONDITIONS_DIR',      plugin_dir_path( __FILE__ ) );
define( 'GEO_CONDITIONS_URL',      plugin_dir_url( __FILE__ ) );
define( 'GEO_CONDITIONS_SLUG',     'geo-conditions' );

// ── Autoloader ───────────────────────────────────────────────────────────────

spl_autoload_register( function ( $class ) {
    $prefix = 'GeoConditions\\';
    if ( strncmp( $prefix, $class, strlen( $prefix ) ) !== 0 ) {
        return;
    }
    $relative = str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) );
    $file     = GEO_CONDITIONS_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', $relative ) ) . '.php';
    if ( file_exists( $file ) ) {
        require_once $file;
    }
} );

// ── Bootstrap ────────────────────────────────────────────────────────────────

/**
 * Main plugin bootstrap — singleton.
 */
final class Geo_Conditions_Plugin {

    private static ?self $instance = null;

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'plugins_loaded', [ $this, 'init' ] );
        // Bricks integration is deferred to 'init' so BRICKS_VERSION is
        // guaranteed to be defined regardless of plugin load order.
        add_action( 'init', [ $this, 'init_builder_integrations' ], 1 );
        register_activation_hook( GEO_CONDITIONS_FILE, [ $this, 'activate' ] );
        register_deactivation_hook( GEO_CONDITIONS_FILE, [ $this, 'deactivate' ] );
    }

    public function init(): void {
        // Core services (always loaded).
        GeoConditions\Geo_Detector::instance();
        GeoConditions\Geo_Cache::instance();
        GeoConditions\Ajax_Handler::instance();
        GeoConditions\Geo_Content_Manager::instance();
        GeoConditions\Shortcode::instance();
        GeoConditions\Settings_Page::instance();

        // Assets.
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_frontend' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin' ] );

        // i18n.
        load_plugin_textdomain( 'geo-conditions', false, dirname( plugin_basename( GEO_CONDITIONS_FILE ) ) . '/languages' );
    }

    /**
     * Instantiate builder integrations on 'init' (priority 1) so that all
     * plugins have finished their plugins_loaded callbacks and constants like
     * BRICKS_VERSION and ELEMENTOR_VERSION are guaranteed to be defined.
     * The Bricks conditions/dynamic-data filters are registered early enough
     * at priority 1 for Bricks to pick them up during its own init sequence.
     */
    public function init_builder_integrations(): void {
        if ( $this->is_bricks_active() ) {
            GeoConditions\Bricks_Conditions::instance();
            GeoConditions\Bricks_Dynamic_Tags::instance();
        }

        if ( $this->is_elementor_active() ) {
            GeoConditions\Elementor_Integration::instance();
        }
    }

    // ── Asset enqueueing ─────────────────────────────────────────────────────

    public function enqueue_frontend(): void {
        wp_enqueue_style(
            'geo-conditions',
            GEO_CONDITIONS_URL . 'assets/css/geo-conditions.css',
            [],
            GEO_CONDITIONS_VERSION
        );

        $settings = get_option( 'geo_conditions_settings', [] );

        wp_enqueue_script(
            'geo-conditions-loader',
            GEO_CONDITIONS_URL . 'assets/js/geo-loader.js',
            [],
            GEO_CONDITIONS_VERSION,
            true
        );

        wp_localize_script( 'geo-conditions-loader', 'geoConditions', [
            'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
            'nonce'          => wp_create_nonce( 'geo_conditions_frontend' ),
            'action'         => 'geo_conditions_render',
            'cookieName'     => \GeoConditions\Geo_Detector::COOKIE_NAME,
            'cookieMinutes'  => (int) ( $settings['cookie_duration'] ?? 1440 ),
            'debugMode'      => ! empty( $settings['debug_mode'] ) || ( defined( 'GEO_CONDITIONS_DEBUG' ) && GEO_CONDITIONS_DEBUG ),
        ] );
    }

    public function enqueue_admin( string $hook ): void {
        $allowed_hooks = [ 'toplevel_page_geo-conditions', 'geo-conditions_page_geo-conditions-content' ];

        // Also load on the Geo Content CPT add/edit screens.
        $is_geo_cpt = in_array( $hook, [ 'post.php', 'post-new.php' ], true ) && (
            ( isset( $_GET['post_type'] ) && $_GET['post_type'] === \GeoConditions\Geo_Content_Manager::POST_TYPE ) ||
            ( isset( $_GET['post'] ) && get_post_type( (int) $_GET['post'] ) === \GeoConditions\Geo_Content_Manager::POST_TYPE )
        );

        if ( ! in_array( $hook, $allowed_hooks, true ) && ! $is_geo_cpt ) {
            return;
        }

        wp_enqueue_media();

        // Select2 — used for the searchable country multi-select in Geo Content rules.
        // WordPress bundles select2 since 4.7; just enqueue it.
        wp_enqueue_style( 'select2' );
        wp_enqueue_script( 'select2' );

        wp_enqueue_style(
            'geo-conditions-admin',
            GEO_CONDITIONS_URL . 'assets/css/geo-conditions-admin.css',
            [],
            GEO_CONDITIONS_VERSION
        );
        wp_enqueue_script(
            'geo-conditions-admin',
            GEO_CONDITIONS_URL . 'assets/js/geo-admin.js',
            [ 'jquery' ],
            GEO_CONDITIONS_VERSION,
            true
        );
        wp_localize_script( 'geo-conditions-admin', 'geoConditionsAdmin', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'geo_conditions_admin' ),
        ] );
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    public function is_bricks_active(): bool {
        return defined( 'BRICKS_VERSION' );
    }

    public function is_elementor_active(): bool {
        return defined( 'ELEMENTOR_VERSION' );
    }

    // ── Lifecycle ────────────────────────────────────────────────────────────

    public function activate(): void {
        GeoConditions\Geo_Content_Manager::register_post_type();
        flush_rewrite_rules();

        // Set default options if not present.
        if ( ! get_option( 'geo_conditions_settings' ) ) {
            update_option( 'geo_conditions_settings', [
                'ip2location_api_key' => '',
                'cache_duration'      => 60,     // server transient, minutes
                'cookie_duration'     => 1440,   // browser cookie, minutes (24h default)
                'detection_priority'  => [ 'cloudflare', 'bunny', 'ip2location' ],
                'debug_mode'          => false,
            ] );
        }
    }

    public function deactivate(): void {
        flush_rewrite_rules();
        wp_clear_scheduled_hook( 'geo_conditions_cache_cleanup' );
    }
}

// ── Kick off ─────────────────────────────────────────────────────────────────

Geo_Conditions_Plugin::instance();

/**
 * Global helper — get the current visitor's geo data array.
 *
 * @return array{country_code:string, country_name:string, region:string, city:string, source:string}
 */
function geo_conditions_get_geo(): array {
    return GeoConditions\Geo_Detector::instance()->get_geo();
}
