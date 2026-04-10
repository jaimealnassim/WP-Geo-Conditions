<?php
/**
 * Settings_Page — admin settings UI under Tools > Geo Conditions.
 *
 * Settings stored in wp_options as 'geo_conditions_settings' (array):
 *   ip2location_api_key  string   IP2Location.io API key
 *   cache_duration       int      Minutes to cache geo per IP
 *   detection_priority   string[] Ordered driver list
 *   debug_mode           bool     Show geo debug bar on frontend
 *
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Settings_Page {

    private static ?self $instance = null;

    private const OPTION_KEY  = 'geo_conditions_settings';
    private const MENU_SLUG   = 'geo-conditions';
    private const NONCE_ACTION = 'geo_conditions_save_settings';

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
        add_action( 'admin_init', [ $this, 'handle_save' ] );
        add_action( 'admin_notices', [ $this, 'admin_notices' ] );
    }

    // ── Menu ─────────────────────────────────────────────────────────────────

    public function register_menu(): void {
        add_menu_page(
            __( 'Geo Conditions', 'geo-conditions' ),
            __( 'Geo Conditions', 'geo-conditions' ),
            'manage_options',
            self::MENU_SLUG,
            [ $this, 'render_settings_page' ],
            'dashicons-location-alt',
            81
        );

        // Sub-page: Geo Content CPT (handled by WP, but we add the menu link).
        add_submenu_page(
            self::MENU_SLUG,
            __( 'Geo Content Rules', 'geo-conditions' ),
            __( 'Content Rules', 'geo-conditions' ),
            'manage_options',
            'edit.php?post_type=' . Geo_Content_Manager::POST_TYPE
        );

        // Sub-page: Settings (default).
        add_submenu_page(
            self::MENU_SLUG,
            __( 'Settings', 'geo-conditions' ),
            __( 'Settings', 'geo-conditions' ),
            'manage_options',
            self::MENU_SLUG,
            [ $this, 'render_settings_page' ]
        );
    }

    // ── Save ─────────────────────────────────────────────────────────────────

    public function handle_save(): void {
        if (
            ! isset( $_POST['geo_conditions_save'] ) ||
            ! check_admin_referer( self::NONCE_ACTION )
        ) {
            return;
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $raw = $_POST['geo_conditions'] ?? [];

        $priority_raw = $raw['detection_priority'] ?? [];
        $allowed      = [ 'cloudflare', 'bunny', 'ip2location' ];
        $priority     = array_values( array_intersect( $priority_raw, $allowed ) );
        // Ensure all three are represented (append any missing at the end).
        foreach ( $allowed as $driver ) {
            if ( ! in_array( $driver, $priority, true ) ) {
                $priority[] = $driver;
            }
        }

        $settings = [
            'ip2location_api_key' => sanitize_text_field( $raw['ip2location_api_key'] ?? '' ),
            'cache_duration'      => max( 1, (int) ( $raw['cache_duration']  ?? 60 ) ),
            'cookie_duration'     => max( 1, (int) ( $raw['cookie_duration'] ?? 1440 ) ),
            'detection_priority'  => $priority,
            'debug_mode'          => ! empty( $raw['debug_mode'] ),
        ];

        update_option( self::OPTION_KEY, $settings );

        // Flush cache when settings change.
        Geo_Cache::instance()->flush_all();

        wp_redirect( add_query_arg( [ 'page' => self::MENU_SLUG, 'saved' => '1' ], admin_url( 'admin.php' ) ) );
        exit;
    }

    // ── Admin notices ─────────────────────────────────────────────────────────

    public function admin_notices(): void {
        $screen = get_current_screen();
        if ( ! $screen || $screen->id !== 'toplevel_page_' . self::MENU_SLUG ) {
            return;
        }

        if ( isset( $_GET['saved'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved. Geo cache cleared.', 'geo-conditions' ) . '</p></div>';
        }
    }

    // ── Render ────────────────────────────────────────────────────────────────

    public function render_settings_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $s        = get_option( self::OPTION_KEY, [] );
        $api_key  = esc_attr( $s['ip2location_api_key'] ?? '' );
        $duration = (int) ( $s['cache_duration']  ?? 60 );
        $cookie   = (int) ( $s['cookie_duration'] ?? 1440 );
        $priority = $s['detection_priority'] ?? [ 'cloudflare', 'bunny', 'ip2location' ];
        $debug    = ! empty( $s['debug_mode'] );

        // Live geo preview for this admin user.
        $geo = Geo_Detector::instance()->get_geo();

        $driver_labels = [
            'cloudflare'  => __( 'Cloudflare headers', 'geo-conditions' ),
            'bunny'       => __( 'Bunny.net headers', 'geo-conditions' ),
            'ip2location' => __( 'IP2Location API', 'geo-conditions' ),
        ];
        ?>
        <div class="wrap geo-conditions-settings">
            <h1><?php esc_html_e( 'Geo Conditions — Settings', 'geo-conditions' ); ?></h1>

            <!-- Live preview card -->
            <div class="geo-preview-card">
                <h3><?php esc_html_e( '🌍 Your current geo (live)', 'geo-conditions' ); ?></h3>
                <table class="form-table geo-preview-table">
                    <tr><th><?php esc_html_e( 'Country Code', 'geo-conditions' ); ?></th>
                        <td><code><?php echo esc_html( $geo['country_code'] ?: '—' ); ?></code></td></tr>
                    <tr><th><?php esc_html_e( 'Country Name', 'geo-conditions' ); ?></th>
                        <td><?php echo esc_html( $geo['country_name'] ?: '—' ); ?></td></tr>
                    <tr><th><?php esc_html_e( 'Region', 'geo-conditions' ); ?></th>
                        <td><?php echo esc_html( $geo['region'] ?: '—' ); ?></td></tr>
                    <tr><th><?php esc_html_e( 'City', 'geo-conditions' ); ?></th>
                        <td><?php echo esc_html( $geo['city'] ?: '—' ); ?></td></tr>
                    <tr><th><?php esc_html_e( 'Detection Source', 'geo-conditions' ); ?></th>
                        <td><span class="geo-source-badge geo-source-<?php echo esc_attr( $geo['source'] ); ?>">
                            <?php echo esc_html( $driver_labels[ $geo['source'] ] ?? $geo['source'] ); ?>
                        </span></td></tr>
                </table>
            </div>

            <form method="post" action="">
                <?php wp_nonce_field( self::NONCE_ACTION ); ?>
                <input type="hidden" name="geo_conditions_save" value="1">

                <h2><?php esc_html_e( 'Detection', 'geo-conditions' ); ?></h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Detection Priority', 'geo-conditions' ); ?></th>
                        <td>
                            <p class="description"><?php esc_html_e( 'Drag to reorder. First available source wins.', 'geo-conditions' ); ?></p>
                            <ol id="geo-priority-list" style="list-style:none;padding:0;max-width:320px">
                                <?php foreach ( $priority as $driver ) : ?>
                                    <li draggable="true" data-driver="<?php echo esc_attr( $driver ); ?>"
                                        style="padding:8px 12px;margin:4px 0;background:#f9f9f9;border:1px solid #ddd;cursor:grab;border-radius:3px">
                                        <input type="hidden" name="geo_conditions[detection_priority][]" value="<?php echo esc_attr( $driver ); ?>">
                                        ☰ <?php echo esc_html( $driver_labels[ $driver ] ?? $driver ); ?>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e( 'IP2Location API', 'geo-conditions' ); ?></h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="geo_ip2location_key"><?php esc_html_e( 'API Key', 'geo-conditions' ); ?></label></th>
                        <td>
                            <input type="text" id="geo_ip2location_key"
                                name="geo_conditions[ip2location_api_key]"
                                value="<?php echo $api_key; ?>"
                                class="regular-text">
                            <p class="description">
                                <?php printf(
                                    wp_kses( __( 'Get a free key at <a href="%s" target="_blank">ip2location.io</a>. Free tier: 30,000 queries/month. Only used when CDN headers are absent.', 'geo-conditions' ), [ 'a' => [ 'href' => [], 'target' => [] ] ] ),
                                    'https://www.ip2location.io/'
                                ); ?>
                            </p>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e( 'Cache', 'geo-conditions' ); ?></h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="geo_cache_duration"><?php esc_html_e( 'Server Cache Duration', 'geo-conditions' ); ?></label></th>
                        <td>
                            <input type="number" id="geo_cache_duration"
                                name="geo_conditions[cache_duration]"
                                value="<?php echo $duration; ?>"
                                min="1" max="10080" style="width:80px">
                            <?php esc_html_e( 'minutes', 'geo-conditions' ); ?>
                            <p class="description"><?php esc_html_e( 'How long geo data is cached server-side per IP via WordPress transients. Applies to PHP rendering, Bricks conditions, and dynamic tags. Default: 60 minutes.', 'geo-conditions' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="geo_cookie_duration"><?php esc_html_e( 'Browser Cookie Duration', 'geo-conditions' ); ?></label></th>
                        <td>
                            <input type="number" id="geo_cookie_duration"
                                name="geo_conditions[cookie_duration]"
                                value="<?php echo $cookie; ?>"
                                min="1" max="525600" style="width:80px">
                            <?php esc_html_e( 'minutes', 'geo-conditions' ); ?>
                            <p class="description"><?php
                                printf(
                                    esc_html__( 'After the first AJAX geo resolution, a cookie (%s) is written to the visitor\'s browser. On subsequent page loads this cookie is read server-side, skipping CDN headers and IP2Location entirely. Default: 1440 minutes (24 hours).', 'geo-conditions' ),
                                    '<code>' . esc_html( \GeoConditions\Geo_Detector::COOKIE_NAME ) . '</code>'
                                );
                            ?></p>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="2">
                            <button type="button" class="button" id="geo-flush-cache">
                                <?php esc_html_e( 'Flush Server Cache Now', 'geo-conditions' ); ?>
                            </button>
                            <span id="geo-flush-result" style="margin-left:10px;color:green"></span>
                            <p class="description"><?php esc_html_e( 'Clears all server-side geo transients. Visitors\' browser cookies are not affected.', 'geo-conditions' ); ?></p>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e( 'Developer', 'geo-conditions' ); ?></h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Debug Mode', 'geo-conditions' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="geo_conditions[debug_mode]" value="1" <?php checked( $debug ); ?>>
                                <?php esc_html_e( 'Show geo debug bar on frontend (visible to admins only)', 'geo-conditions' ); ?>
                            </label>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e( 'Usage', 'geo-conditions' ); ?></h2>
                <div class="geo-usage-box">
                    <h3><?php esc_html_e( 'Shortcodes', 'geo-conditions' ); ?></h3>
                    <table class="widefat striped">
                        <tbody>
                            <tr><td><code>[geo_content id="my-slug"]</code></td><td><?php esc_html_e( 'Render geo content block (PHP, not cache-safe)', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>[geo_content id="my-slug" ajax="1"]</code></td><td><?php esc_html_e( 'Render geo content via AJAX (cache-safe)', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>[geo_content_ajax id="my-slug" placeholder="Loading…"]</code></td><td><?php esc_html_e( 'AJAX wrapper with loading placeholder', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>[geo_country]</code></td><td><?php esc_html_e( 'Visitor country code (e.g. US)', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>[geo_country_name]</code></td><td><?php esc_html_e( 'Visitor country name', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>[geo_region]</code></td><td><?php esc_html_e( 'Visitor region/state', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>[geo_city]</code></td><td><?php esc_html_e( 'Visitor city', 'geo-conditions' ); ?></td></tr>
                        </tbody>
                    </table>

                    <h3><?php esc_html_e( 'Bricks Dynamic Tags', 'geo-conditions' ); ?></h3>
                    <table class="widefat striped">
                        <tbody>
                            <tr><td><code>{geo_country}</code></td><td><?php esc_html_e( 'Country code', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>{geo_country_name}</code></td><td><?php esc_html_e( 'Country name', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>{geo_region}</code></td><td><?php esc_html_e( 'Region/state', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>{geo_city}</code></td><td><?php esc_html_e( 'City', 'geo-conditions' ); ?></td></tr>
                            <tr><td><code>{geo_content:my-slug}</code></td><td><?php esc_html_e( 'Geo content block', 'geo-conditions' ); ?></td></tr>
                        </tbody>
                    </table>

                    <h3><?php esc_html_e( 'Cache-Safe AJAX HTML', 'geo-conditions' ); ?></h3>
                    <p class="description"><?php esc_html_e( 'Add this data attribute to any element — geo-loader.js will populate it after load:', 'geo-conditions' ); ?></p>
                    <pre style="background:#f0f0f0;padding:10px;overflow-x:auto">&lt;div data-geo-content="my-slug"&gt;&lt;/div&gt;</pre>
                </div>

                <?php submit_button( __( 'Save Settings', 'geo-conditions' ), 'primary', 'submit', true ); ?>
            </form>
        </div>

        <style>
            .geo-conditions-settings { max-width: 900px; }
            .geo-preview-card { background: #fff; border: 1px solid #ddd; padding: 16px 20px; margin: 16px 0; border-radius: 4px; max-width: 560px; }
            .geo-preview-card h3 { margin-top: 0; }
            .geo-preview-table th { padding: 6px 12px 6px 0; font-weight: 600; width: 140px; }
            .geo-preview-table td { padding: 6px 0; }
            .geo-source-badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 12px; font-weight: 600; }
            .geo-source-cloudflare  { background: #f6821f22; color: #f6821f; }
            .geo-source-bunny       { background: #ff691a22; color: #ff691a; }
            .geo-source-ip2location { background: #0073aa22; color: #0073aa; }
            .geo-source-none        { background: #ccc; color: #555; }
            .geo-usage-box { background: #fff; border: 1px solid #ddd; padding: 16px 20px; border-radius: 4px; }
            .geo-usage-box h3 { margin-top: 16px; }
            .geo-usage-box table { max-width: 700px; margin-bottom: 8px; }
            .geo-usage-box td code { white-space: nowrap; }
        </style>

        <script>
        jQuery(function($){
            // Drag-reorder detection priority list.
            var list = document.getElementById('geo-priority-list');
            var dragging;
            list.addEventListener('dragstart', function(e){ dragging = e.target.closest('li'); });
            list.addEventListener('dragover',  function(e){ e.preventDefault(); var li = e.target.closest('li'); if (li && li !== dragging) li.before(dragging); });

            // Flush cache button.
            $('#geo-flush-cache').on('click', function(){
                var $btn = $(this).prop('disabled', true).text('<?php esc_html_e( 'Clearing…', 'geo-conditions' ); ?>');
                $.post(ajaxurl, { action: 'geo_conditions_flush_cache', nonce: '<?php echo esc_js( wp_create_nonce( 'geo_conditions_admin' ) ); ?>' }, function(res){
                    $btn.prop('disabled', false).text('<?php esc_html_e( 'Flush Geo Cache Now', 'geo-conditions' ); ?>');
                    if (res.success) { $('#geo-flush-result').text(res.data.message); }
                });
            });
        });
        </script>
        <?php
    }
}
