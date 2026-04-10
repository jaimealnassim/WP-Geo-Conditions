<?php
/**
 * Bricks_Conditions — registers a "Geolocation" condition group in Bricks Builder.
 *
 * Provides the following condition keys:
 *   geo_country   — visitor's two-letter country code
 *   geo_region    — visitor's region/state
 *   geo_city      — visitor's city
 *
 * All three are evaluated server-side using the same Geo_Detector chain
 * (Cloudflare → Bunny → IP2Location) that powers the rest of the plugin.
 *
 * ⚠️  Important cache caveat: Bricks evaluates element conditions on the
 * server during the initial render. If you are using a full-page cache plugin
 * the cached page will always reflect the geo of whoever first warmed the
 * cache entry. For cache-safe geo conditions use the AJAX/JS approach via
 * the [geo_content] shortcode or the data-geo-condition attributes instead.
 *
 * @see https://academy.bricksbuilder.io/article/element-conditions/
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Bricks_Conditions {

    private static ?self $instance = null;

    /** Our condition group name. */
    private const GROUP = 'geo_conditions';

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_filter( 'bricks/conditions/groups',  [ $this, 'register_group' ] );
        add_filter( 'bricks/conditions/options', [ $this, 'register_options' ] );
        add_filter( 'bricks/conditions/result',  [ $this, 'evaluate' ], 10, 3 );
    }

    // ── Registration ─────────────────────────────────────────────────────────

    public function register_group( array $groups ): array {
        $groups[] = [
            'name'  => self::GROUP,
            'label' => esc_html__( 'Geolocation', 'geo-conditions' ),
        ];
        return $groups;
    }

    public function register_options( array $options ): array {

        // ── Country ──────────────────────────────────────────────────────────
        $options[] = [
            'key'     => 'geo_country',
            'label'   => esc_html__( 'Country Code', 'geo-conditions' ),
            'group'   => self::GROUP,
            'compare' => [
                'type'    => 'select',
                'options' => [
                    '==' => esc_html__( 'is', 'geo-conditions' ),
                    '!=' => esc_html__( 'is not', 'geo-conditions' ),
                    'in'     => esc_html__( 'is one of (comma-sep)', 'geo-conditions' ),
                    'not_in' => esc_html__( 'is not one of (comma-sep)', 'geo-conditions' ),
                ],
                'placeholder' => esc_html__( 'is', 'geo-conditions' ),
            ],
            'value' => [
                'type'        => 'text',
                'placeholder' => 'US',
            ],
        ];

        // ── Region ───────────────────────────────────────────────────────────
        $options[] = [
            'key'     => 'geo_region',
            'label'   => esc_html__( 'Region / State', 'geo-conditions' ),
            'group'   => self::GROUP,
            'compare' => [
                'type'    => 'select',
                'options' => [
                    '==' => esc_html__( 'is', 'geo-conditions' ),
                    '!=' => esc_html__( 'is not', 'geo-conditions' ),
                    'contains'     => esc_html__( 'contains', 'geo-conditions' ),
                    'not_contains' => esc_html__( 'does not contain', 'geo-conditions' ),
                ],
                'placeholder' => esc_html__( 'is', 'geo-conditions' ),
            ],
            'value' => [
                'type'        => 'text',
                'placeholder' => 'California',
            ],
        ];

        // ── City ─────────────────────────────────────────────────────────────
        $options[] = [
            'key'     => 'geo_city',
            'label'   => esc_html__( 'City', 'geo-conditions' ),
            'group'   => self::GROUP,
            'compare' => [
                'type'    => 'select',
                'options' => [
                    '==' => esc_html__( 'is', 'geo-conditions' ),
                    '!=' => esc_html__( 'is not', 'geo-conditions' ),
                    'contains'     => esc_html__( 'contains', 'geo-conditions' ),
                    'not_contains' => esc_html__( 'does not contain', 'geo-conditions' ),
                ],
                'placeholder' => esc_html__( 'is', 'geo-conditions' ),
            ],
            'value' => [
                'type'        => 'text',
                'placeholder' => 'New York',
            ],
        ];

        return $options;
    }

    // ── Evaluation ───────────────────────────────────────────────────────────

    public function evaluate( bool $result, string $condition_key, array $condition ): bool {
        // Only handle our own condition keys.
        if ( ! in_array( $condition_key, [ 'geo_country', 'geo_region', 'geo_city' ], true ) ) {
            return $result;
        }

        $geo     = Geo_Detector::instance()->get_geo();
        $compare = $condition['compare'] ?? '==';
        $value   = trim( $condition['value'] ?? '' );

        $actual = match ( $condition_key ) {
            'geo_country' => strtoupper( $geo['country_code'] ?? '' ),
            'geo_region'  => $geo['region'] ?? '',
            'geo_city'    => $geo['city']   ?? '',
            default       => '',
        };

        return $this->compare( $actual, $compare, $value, $condition_key === 'geo_country' );
    }

    // ── Comparison logic ─────────────────────────────────────────────────────

    private function compare( string $actual, string $compare, string $value, bool $case_sensitive ): bool {
        $normalize = $case_sensitive
            ? fn( $s ) => strtoupper( trim( $s ) )
            : fn( $s ) => strtolower( trim( $s ) );

        $a = $normalize( $actual );
        $v = $normalize( $value );

        return match ( $compare ) {
            '==' => $a === $v,
            '!=' => $a !== $v,
            'in' => in_array(
                $a,
                array_map( $normalize, array_filter( array_map( 'trim', explode( ',', $value ) ) ) ),
                true
            ),
            'not_in' => ! in_array(
                $a,
                array_map( $normalize, array_filter( array_map( 'trim', explode( ',', $value ) ) ) ),
                true
            ),
            'contains'     => str_contains( $a, $v ),
            'not_contains' => ! str_contains( $a, $v ),
            default        => false,
        };
    }
}
