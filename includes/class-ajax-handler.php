<?php
/**
 * Ajax_Handler — serves geo data and renders geo-targeted content via AJAX.
 *
 * Because pages are cached by plugins like WP Rocket, LiteSpeed Cache, etc.,
 * we can't resolve geo on the initial PHP request. Instead, the frontend JS
 * fires a POST request to this handler immediately after page load, and we:
 *
 *   1. Return the visitor's geo data (country, region, city, source).
 *   2. Render any requested geo content blocks by slug.
 *   3. Evaluate any element-level show/hide conditions the JS passes.
 *
 * Responses are JSON. We deliberately do NOT cache AJAX responses at the
 * WordPress level — caching plugins should exclude admin-ajax.php by default.
 *
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Ajax_Handler {

    private static ?self $instance = null;

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Both logged-in and non-logged-in visitors.
        add_action( 'wp_ajax_geo_conditions_render',        [ $this, 'handle_render' ] );
        add_action( 'wp_ajax_nopriv_geo_conditions_render', [ $this, 'handle_render' ] );

        // Admin-only: flush cache.
        add_action( 'wp_ajax_geo_conditions_flush_cache', [ $this, 'handle_flush_cache' ] );
    }

    // ── Handlers ─────────────────────────────────────────────────────────────

    /**
     * Main AJAX endpoint.
     *
     * Request body (JSON or POST fields):
     *   nonce         string   Required. WP nonce.
     *   request_geo   bool     If true, return geo data.
     *   content_slugs string[] Slugs of geo-content rules to render as HTML.
     *   image_slugs   string[] Slugs of geo-content rules to return as image URLs.
     *   conditions    array[]  [{element_id, country_codes[], compare}] for show/hide.
     *
     * Response:
     *   geo           array    Geo data for this visitor.
     *   content       object   {slug: rendered_html}
     *   images        object   {slug: image_url}
     *   visibility    object   {element_id: bool}
     */
    public function handle_render(): void {
        // 1. Verify nonce.
        $nonce = sanitize_text_field( $_POST['nonce'] ?? '' );
        if ( ! wp_verify_nonce( $nonce, 'geo_conditions_frontend' ) ) {
            wp_send_json_error( [ 'message' => 'Invalid nonce' ], 403 );
        }

        $detector = Geo_Detector::instance();
        $geo      = $detector->get_geo();
        $response = [];

        // 2. Geo data.
        $response['geo'] = $geo;

        // 3. Geo content blocks (HTML).
        $slugs = $this->parse_string_array( $_POST['content_slugs'] ?? [] );
        if ( ! empty( $slugs ) ) {
            $manager = Geo_Content_Manager::instance();
            $response['content'] = [];
            foreach ( $slugs as $slug ) {
                $rendered = $manager->render_for_geo( $slug, $geo['country_code'] );
                $response['content'][ $slug ] = $rendered;
            }
        }

        // 4. Geo image slugs — return attachment URL per slug for JS src-swap.
        $image_slugs = $this->parse_string_array( $_POST['image_slugs'] ?? [] );
        if ( ! empty( $image_slugs ) ) {
            $manager = Geo_Content_Manager::instance();
            $response['images'] = [];
            foreach ( $image_slugs as $slug ) {
                $image_id  = $manager->get_image_id_for_geo( $slug, $geo['country_code'] );
                $image_url = $image_id ? wp_get_attachment_url( $image_id ) : '';
                $full      = $image_id ? wp_get_attachment_image_src( $image_id, 'full' ) : null;
                $response['images'][ $slug ] = [
                    'url'    => $image_url ?: '',
                    'width'  => $full ? $full[1] : 0,
                    'height' => $full ? $full[2] : 0,
                    'srcset' => $image_id ? ( wp_get_attachment_image_srcset( $image_id, 'full' ) ?: '' ) : '',
                    'sizes'  => $image_id ? ( wp_get_attachment_image_sizes( $image_id, 'full' ) ?: '' ) : '',
                    'alt'    => $image_id ? ( get_post_meta( $image_id, '_wp_attachment_image_alt', true ) ?: '' ) : '',
                ];
            }
        }

        // 5. Element visibility conditions.
        $conditions = $this->parse_conditions( $_POST['conditions'] ?? '[]' );
        if ( ! empty( $conditions ) ) {
            $response['visibility'] = [];
            foreach ( $conditions as $cond ) {
                $el_id  = sanitize_key( $cond['element_id'] ?? '' );
                if ( empty( $el_id ) ) {
                    continue;
                }
                $response['visibility'][ $el_id ] = $this->evaluate_condition( $cond, $geo );
            }
        }

        wp_send_json_success( $response );
    }

    /**
     * Admin: flush geo transient cache.
     */
    public function handle_flush_cache(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
        }

        check_ajax_referer( 'geo_conditions_admin', 'nonce' );

        $count = Geo_Cache::instance()->flush_all();
        wp_send_json_success( [
            'message' => sprintf( __( 'Cache cleared (%d entries removed).', 'geo-conditions' ), $count ),
        ] );
    }

    // ── Condition evaluation ──────────────────────────────────────────────────

    /**
     * Evaluate a single condition object against the resolved geo.
     *
     * Condition shape:
     *   element_id   string
     *   type         'country'|'region'|'city'
     *   compare      '=='|'!='|'in'|'not_in'
     *   value        string|string[]
     */
    private function evaluate_condition( array $cond, array $geo ): bool {
        $type    = sanitize_key( $cond['type']    ?? 'country' );
        $compare = sanitize_key( $cond['compare'] ?? '==' );
        $value   = $cond['value'] ?? '';

        $actual = match ( $type ) {
            'country' => strtoupper( $geo['country_code'] ?? '' ),
            'region'  => strtolower( $geo['region']       ?? '' ),
            'city'    => strtolower( $geo['city']         ?? '' ),
            default   => '',
        };

        if ( in_array( $compare, [ 'in', 'not_in' ], true ) ) {
            $list   = array_map( 'strtoupper', (array) $value );
            $result = in_array( strtoupper( $actual ), $list, true );
            return $compare === 'not_in' ? ! $result : $result;
        }

        $value = is_array( $value ) ? ( $value[0] ?? '' ) : $value;
        return match ( $compare ) {
            '==' => strtoupper( $actual ) === strtoupper( $value ),
            '!=' => strtoupper( $actual ) !== strtoupper( $value ),
            default => false,
        };
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function parse_string_array( $raw ): array {
        if ( is_string( $raw ) ) {
            $decoded = json_decode( wp_unslash( $raw ), true );
            return is_array( $decoded ) ? array_map( 'sanitize_key', $decoded ) : [];
        }
        return is_array( $raw ) ? array_map( 'sanitize_key', $raw ) : [];
    }

    private function parse_conditions( $raw ): array {
        if ( is_string( $raw ) ) {
            $decoded = json_decode( wp_unslash( $raw ), true );
            return is_array( $decoded ) ? $decoded : [];
        }
        return is_array( $raw ) ? $raw : [];
    }
}
