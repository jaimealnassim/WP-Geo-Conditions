<?php
/**
 * Shortcode — builder-agnostic geo content rendering.
 *
 * [geo_content id="my-slug"]
 *   Renders the matching geo content rule for the visitor's country/region.
 *   Works in any WordPress context: Gutenberg, Classic editor, Elementor
 *   text widgets, Bricks HTML elements, etc.
 *
 * [geo_country]          → outputs country code
 * [geo_country_name]     → outputs country name
 * [geo_region]           → outputs region
 * [geo_city]             → outputs city
 *
 * For AJAX/cache-safe rendering, wrap [geo_content] in a container with
 * the data attributes (handled by geo-loader.js):
 *
 *   <div data-geo-content="my-slug" class="geo-placeholder">
 *       <!-- AJAX-replaced by geo-loader.js -->
 *   </div>
 *
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Shortcode {

    private static ?self $instance = null;

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_shortcode( 'geo_content',      [ $this, 'sc_geo_content' ] );
        add_shortcode( 'geo_country',      [ $this, 'sc_geo_country' ] );
        add_shortcode( 'geo_country_name', [ $this, 'sc_geo_country_name' ] );
        add_shortcode( 'geo_region',       [ $this, 'sc_geo_region' ] );
        add_shortcode( 'geo_city',         [ $this, 'sc_geo_city' ] );
        add_shortcode( 'geo_content_ajax', [ $this, 'sc_geo_content_ajax' ] );
        add_shortcode( 'geo_debug',        [ $this, 'sc_geo_debug' ] );
    }

    // ── Shortcode handlers ────────────────────────────────────────────────────

    /**
     * [geo_content id="slug" ajax="0|1" placeholder="…"]
     *
     * Params:
     *   id          string  Required. Geo content slug.
     *   ajax        bool    If 1, render an AJAX wrapper instead (cache-safe).
     *   placeholder string  Placeholder text while AJAX loads (ajax=1 only).
     *   class       string  Extra CSS class on wrapper.
     */
    public function sc_geo_content( array $atts ): string {
        $atts = shortcode_atts( [
            'id'          => '',
            'ajax'        => '0',
            'placeholder' => '',
            'class'       => '',
        ], $atts, 'geo_content' );

        $slug = sanitize_key( $atts['id'] );
        if ( empty( $slug ) ) {
            return '';
        }

        // AJAX mode — emit a placeholder div that JS will populate.
        if ( filter_var( $atts['ajax'], FILTER_VALIDATE_BOOLEAN ) ) {
            return $this->ajax_wrapper( $slug, $atts['placeholder'], $atts['class'] );
        }

        // Direct PHP render (not cache-safe but fine without a cache plugin).
        $geo    = Geo_Detector::instance()->get_geo();
        $output = Geo_Content_Manager::instance()->render_for_geo( $slug, $geo['country_code'] );
        if ( empty( $output ) ) {
            return '';
        }

        $class = 'geo-content-wrap ' . sanitize_html_class( $atts['class'] );
        return '<div class="' . esc_attr( trim( $class ) ) . '">' . $output . '</div>';
    }

    /**
     * [geo_content_ajax id="slug" placeholder="…"]
     * Explicit AJAX-only version, always emits the placeholder wrapper.
     */
    public function sc_geo_content_ajax( array $atts ): string {
        $atts = shortcode_atts( [
            'id'          => '',
            'placeholder' => '',
            'class'       => '',
        ], $atts, 'geo_content_ajax' );

        $slug = sanitize_key( $atts['id'] );
        return $slug ? $this->ajax_wrapper( $slug, $atts['placeholder'], $atts['class'] ) : '';
    }

    public function sc_geo_country(): string {
        return esc_html( Geo_Detector::instance()->get_country_code() );
    }

    public function sc_geo_country_name(): string {
        return esc_html( Geo_Detector::instance()->get_geo()['country_name'] ?? '' );
    }

    public function sc_geo_region(): string {
        return esc_html( Geo_Detector::instance()->get_region() );
    }

    public function sc_geo_city(): string {
        return esc_html( Geo_Detector::instance()->get_city() );
    }

    // ── Debug shortcode ───────────────────────────────────────────────────────

    /**
     * [geo_debug id="slug"]
     *
     * Outputs a diagnostic table for a geo content slug.
     * Remove from production once debugging is complete.
     */
    public function sc_geo_debug( array $atts ): string {
        if ( ! current_user_can( 'manage_options' ) ) {
            return '<!-- geo_debug: admin only -->';
        }

        $atts = shortcode_atts( [ 'id' => '' ], $atts, 'geo_debug' );
        $slug = sanitize_key( $atts['id'] );

        $geo      = Geo_Detector::instance()->get_geo();
        $manager  = Geo_Content_Manager::instance();

        // Try to find the post.
        global $wpdb;
        $post_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_geo_content_slug' AND meta_value = %s LIMIT 1",
            $slug
        ) );
        $rules = $post_id ? get_post_meta( (int) $post_id, '_geo_content_rules', true ) : null;

        $image_id  = $manager->get_image_id_for_geo( $slug, $geo['country_code'] );
        $image_url = $image_id ? wp_get_attachment_url( $image_id ) : '';

        $out  = '<pre style="background:#111;color:#0f0;padding:12px;font-size:12px;text-align:left">';
        $out .= "=== geo_debug slug: {$slug} ===\n";
        $out .= "Country Code : " . ( $geo['country_code'] ?: '(empty)' ) . "\n";
        $out .= "Country Name : " . ( $geo['country_name'] ?: '(empty)' ) . "\n";
        $out .= "Source       : " . ( $geo['source'] ?: '(none)' ) . "\n";
        $out .= "Post ID      : " . ( $post_id ?: '(not found)' ) . "\n";
        $out .= "Rule count   : " . ( is_array( $rules ) ? count( $rules ) : '(none)' ) . "\n";
        if ( is_array( $rules ) ) {
            foreach ( $rules as $i => $rule ) {
                $out .= "  Rule[$i] type={$rule['type']} countries=\"{$rule['countries']}\" image_id=" . ( $rule['image_id'] ?? 0 ) . "\n";
            }
        }
        $out .= "Matched image_id : " . ( $image_id ?: '(none)' ) . "\n";
        $out .= "Image URL    : " . ( $image_url ?: '(empty)' ) . "\n";
        $out .= '</pre>';

        return $out;
    }

    /**
     * Emit a <div> that geo-loader.js will populate via AJAX.
     *
     * The JS reads data-geo-content and POSTs it to the AJAX handler, then
     * replaces innerHTML with the returned HTML.
     */
    private function ajax_wrapper( string $slug, string $placeholder, string $extra_class ): string {
        $class = trim( 'geo-content-ajax-wrap ' . sanitize_html_class( $extra_class ) );
        $ph    = $placeholder ? '<span class="geo-placeholder-text">' . esc_html( $placeholder ) . '</span>' : '';
        return sprintf(
            '<div class="%s" data-geo-content="%s" aria-live="polite">%s</div>',
            esc_attr( $class ),
            esc_attr( $slug ),
            $ph
        );
    }
}
