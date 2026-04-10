<?php
/**
 * Elementor_Integration — Elementor dynamic tag and visibility condition stubs.
 *
 * Currently registers a Dynamic Tag group and three tags:
 *   - Geo Country Code
 *   - Geo Country Name
 *   - Geo Region
 *   - Geo City
 *   - Geo Content (block by slug)
 *
 * Elementor visibility conditions (show/hide widget based on geo) are
 * implemented via the elementor/widget/before_render_content filter.
 * For full "Element Display Conditions" integration, this will extend
 * Elementor Pro's conditions system if Elementor Pro >= 3.x is active.
 *
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Elementor_Integration {

    private static ?self $instance = null;

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Register dynamic tags after Elementor is fully loaded.
        add_action( 'elementor/dynamic_tags/register', [ $this, 'register_tags' ] );

        // Register the tag group.
        add_action( 'elementor/dynamic_tags/register_tags', [ $this, 'register_group' ] );

        // Elementor Pro display conditions (geo).
        if ( did_action( 'elementor_pro/init' ) || defined( 'ELEMENTOR_PRO_VERSION' ) ) {
            add_action( 'elementor_pro/display_conditions/register', [ $this, 'register_display_conditions' ] );
        }
    }

    public function register_group( $dynamic_tags ): void {
        \Elementor\Plugin::$instance->dynamic_tags->register_group( 'geo-conditions', [
            'title' => esc_html__( 'Geolocation', 'geo-conditions' ),
        ] );
    }

    public function register_tags( $dynamic_tags ): void {
        // Tags are defined below as inner classes.
        $dynamic_tags->register( new Elementor_Tag_Geo_Country() );
        $dynamic_tags->register( new Elementor_Tag_Geo_Country_Name() );
        $dynamic_tags->register( new Elementor_Tag_Geo_Region() );
        $dynamic_tags->register( new Elementor_Tag_Geo_City() );
        $dynamic_tags->register( new Elementor_Tag_Geo_Content() );
    }

    public function register_display_conditions( $conditions_manager ): void {
        // TODO: implement Elementor Pro display conditions.
        // $conditions_manager->register( new Elementor_Geo_Country_Condition() );
    }
}

// ── Elementor Dynamic Tag: Country Code ──────────────────────────────────────

class Elementor_Tag_Geo_Country extends \Elementor\Core\DynamicTags\Tag {
    public function get_name()  { return 'geo-country'; }
    public function get_title() { return esc_html__( 'Geo: Country Code', 'geo-conditions' ); }
    public function get_group() { return 'geo-conditions'; }
    public function get_categories() { return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ]; }
    public function render() { echo esc_html( Geo_Detector::instance()->get_country_code() ); }
}

// ── Elementor Dynamic Tag: Country Name ──────────────────────────────────────

class Elementor_Tag_Geo_Country_Name extends \Elementor\Core\DynamicTags\Tag {
    public function get_name()  { return 'geo-country-name'; }
    public function get_title() { return esc_html__( 'Geo: Country Name', 'geo-conditions' ); }
    public function get_group() { return 'geo-conditions'; }
    public function get_categories() { return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ]; }
    public function render() {
        $geo = Geo_Detector::instance()->get_geo();
        echo esc_html( $geo['country_name'] ?? '' );
    }
}

// ── Elementor Dynamic Tag: Region ────────────────────────────────────────────

class Elementor_Tag_Geo_Region extends \Elementor\Core\DynamicTags\Tag {
    public function get_name()  { return 'geo-region'; }
    public function get_title() { return esc_html__( 'Geo: Region / State', 'geo-conditions' ); }
    public function get_group() { return 'geo-conditions'; }
    public function get_categories() { return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ]; }
    public function render() { echo esc_html( Geo_Detector::instance()->get_region() ); }
}

// ── Elementor Dynamic Tag: City ───────────────────────────────────────────────

class Elementor_Tag_Geo_City extends \Elementor\Core\DynamicTags\Tag {
    public function get_name()  { return 'geo-city'; }
    public function get_title() { return esc_html__( 'Geo: City', 'geo-conditions' ); }
    public function get_group() { return 'geo-conditions'; }
    public function get_categories() { return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ]; }
    public function render() { echo esc_html( Geo_Detector::instance()->get_city() ); }
}

// ── Elementor Dynamic Tag: Geo Content ───────────────────────────────────────

class Elementor_Tag_Geo_Content extends \Elementor\Core\DynamicTags\Tag {
    public function get_name()  { return 'geo-content'; }
    public function get_title() { return esc_html__( 'Geo: Content Block', 'geo-conditions' ); }
    public function get_group() { return 'geo-conditions'; }
    public function get_categories() { return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ]; }

    protected function register_controls(): void {
        $this->add_control( 'slug', [
            'label'       => esc_html__( 'Content Slug', 'geo-conditions' ),
            'type'        => \Elementor\Controls_Manager::TEXT,
            'placeholder' => 'my-slug',
        ] );
    }

    public function render(): void {
        $slug = $this->get_settings( 'slug' );
        if ( empty( $slug ) ) {
            return;
        }
        $geo = Geo_Detector::instance()->get_geo();
        echo Geo_Content_Manager::instance()->render_for_geo( // phpcs:ignore
            sanitize_key( $slug ),
            $geo['country_code']
        );
    }
}
