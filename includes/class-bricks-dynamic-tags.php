<?php
/**
 * Bricks_Dynamic_Tags — registers custom dynamic data tags for Bricks Builder.
 *
 * Tags:
 *   {geo_country}              → Two-letter country code, e.g. "US"
 *   {geo_country_name}         → Full country name, e.g. "United States"
 *   {geo_region}               → Region/state, e.g. "California"
 *   {geo_city}                 → City, e.g. "Los Angeles"
 *   {geo_source}               → Detection source: cloudflare|bunny|ip2location|none
 *   {geo_content:my-slug}      → Render a geo content rule block by slug
 *
 * @see https://academy.bricksbuilder.io/article/dynamic-data/
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Bricks_Dynamic_Tags {

    private static ?self $instance = null;

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Register tags in the Bricks dynamic data picker.
        add_filter( 'bricks/dynamic_tags_list', [ $this, 'register_tags' ] );

        // Render tags when Bricks processes them.
        add_filter( 'bricks/dynamic_data/render_tag',    [ $this, 'render_tag' ], 10, 3 );
        add_filter( 'bricks/dynamic_data/render_content', [ $this, 'render_content' ], 10, 3 );
    }

    // ── Tag registration ─────────────────────────────────────────────────────

    /**
     * Add our tags to the Bricks dynamic data picker dropdown.
     *
     * 'type' => 'text'  — shown in text/content contexts
     * 'type' => 'image' — shown in image element "Select dynamic data" dropdown
     *
     * @see https://academy.bricksbuilder.io/article/dynamic-data/
     */
    public function register_tags( array $tags ): array {
        $group = esc_html__( 'Geolocation', 'geo-conditions' );

        // ── Text tags ──────────────────────────────────────────────────────────
        $tags[] = [
            'name'  => '{geo_country}',
            'label' => esc_html__( 'Geo: Country Code', 'geo-conditions' ),
            'group' => $group,
            'type'  => 'text',
        ];
        $tags[] = [
            'name'  => '{geo_country_name}',
            'label' => esc_html__( 'Geo: Country Name', 'geo-conditions' ),
            'group' => $group,
            'type'  => 'text',
        ];
        $tags[] = [
            'name'  => '{geo_region}',
            'label' => esc_html__( 'Geo: Region / State', 'geo-conditions' ),
            'group' => $group,
            'type'  => 'text',
        ];
        $tags[] = [
            'name'  => '{geo_city}',
            'label' => esc_html__( 'Geo: City', 'geo-conditions' ),
            'group' => $group,
            'type'  => 'text',
        ];
        $tags[] = [
            'name'  => '{geo_source}',
            'label' => esc_html__( 'Geo: Detection Source', 'geo-conditions' ),
            'group' => $group,
            'type'  => 'text',
        ];

        // ── Content block tag (text/HTML) ──────────────────────────────────────
        // The user replaces "slug" with their actual geo content slug.
        $tags[] = [
            'name'  => '{geo_content:slug}',
            'label' => esc_html__( 'Geo: Content Block (by slug)', 'geo-conditions' ),
            'group' => $group,
            'type'  => 'text',
        ];

        // Note: {geo_image:slug} image tag is reserved for future use.

        return $tags;
    }

    // ── Tag rendering ─────────────────────────────────────────────────────────

    /**
     * Render a single dynamic tag.
     *
     * Bricks calls this filter with the full tag string. The $context array
     * includes a 'context' key ('text' or 'image') telling us what the element
     * expects — critical for image elements which need a URL, not HTML.
     *
     * @param string $tag     Full tag string, e.g. "{geo_country}".
     * @param mixed  $post    Current post (WP_Post or null).
     * @param array  $context Bricks context array; may contain ['context'] = 'text'|'image'.
     * @return mixed  Rendered value, or the original $tag if we don't handle it.
     */
    public function render_tag( $tag, $post, $context ) {
        // Strip braces and any Bricks filter suffixes (e.g. {geo_country:link}).
        $inner = trim( $tag, '{}' );
        $parts = explode( ':', $inner, 2 );
        $raw   = $parts[0];
        $arg   = $parts[1] ?? '';

        // Determine if Bricks is requesting an image URL (for Image elements).
        // Bricks passes context as array (['context'=>'image']) OR plain string ('image').
        $wants_image = ( is_array( $context ) && ( $context['context'] ?? '' ) === 'image' )
                    || ( is_string( $context ) && $context === 'image' );

        switch ( $raw ) {
            case 'geo_country':
                return $this->geo( 'country_code' );

            case 'geo_country_name':
                return $this->geo( 'country_name' );

            case 'geo_region':
                return $this->geo( 'region' );

            case 'geo_city':
                return $this->geo( 'city' );

            case 'geo_source':
                return $this->geo( 'source' );

            case 'geo_content':
                $slug = sanitize_key( $arg );
                if ( $wants_image ) {
                    // Bricks Image element: return attachment ID (int).
                    return $this->get_geo_image_id( $slug );
                }
                return $this->render_geo_content( $slug );

            case 'geo_image':
                // Bricks Image element: return attachment ID (int).
                // Bricks uses the ID with wp_get_attachment_image_src() internally.
                $slug = sanitize_key( $arg );
                return $this->get_geo_image_id( $slug );
        }

        return $tag; // Not ours — pass through unchanged.
    }

    /**
     * Walk through content strings and replace our tags.
     * Bricks calls this for text/HTML content that may contain tags inline.
     */
    public function render_content( string $content, $post, $context ): string {
        // Scalar geo value tags.
        $content = preg_replace_callback(
            '/\{geo_(country|country_name|region|city|source)\}/',
            function ( $matches ) {
                $field_map = [
                    'country'      => 'country_code',
                    'country_name' => 'country_name',
                    'region'       => 'region',
                    'city'         => 'city',
                    'source'       => 'source',
                ];
                return esc_html( $this->geo( $field_map[ $matches[1] ] ?? $matches[1] ) );
            },
            $content
        );

        // {geo_content:slug} — full HTML block.
        $content = preg_replace_callback(
            '/\{geo_content:([a-z0-9\-_]+)\}/',
            fn( $m ) => $this->render_geo_content( $m[1] ),
            $content
        );

        // {geo_image:slug} — image URL (useful inside text/HTML contexts).
        $content = preg_replace_callback(
            '/\{geo_image:([a-z0-9\-_]+)\}/',
            fn( $m ) => esc_url( $this->get_geo_image_url( $m[1] ) ),
            $content
        );

        return $content;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function geo( string $field ): string {
        $geo = Geo_Detector::instance()->get_geo();
        return (string) ( $geo[ $field ] ?? '' );
    }

    private function render_geo_content( string $slug ): string {
        $slug = sanitize_key( $slug );
        $geo  = Geo_Detector::instance()->get_geo();
        return Geo_Content_Manager::instance()->render_for_geo(
            $slug,
            $geo['country_code']
        );
    }

    /**
     * Get the attachment ID for the matching geo image rule.
     * Returns int ID for Bricks Image element dynamic data (render_tag context).
     * Bricks resolves the ID to a full srcset-aware <img> internally.
     * Returns 0 on no match.
     */
    private function get_geo_image_id( string $slug ): int {
        $slug = sanitize_key( $slug );
        if ( empty( $slug ) ) {
            return 0;
        }
        $geo = Geo_Detector::instance()->get_geo();
        return Geo_Content_Manager::instance()->get_image_id_for_geo(
            $slug,
            $geo['country_code']
        );
    }

    /**
     * Get the attachment URL for the matching geo image rule.
     * Used in render_content (text/HTML inline contexts).
     * Returns empty string on no match.
     */
    private function get_geo_image_url( string $slug ): string {
        $id = $this->get_geo_image_id( $slug );
        return $id ? (string) wp_get_attachment_url( $id ) : '';
    }
}
