<?php
/**
 * Geo_Detector — resolves visitor geolocation via:
 *   1. Cloudflare CDN headers
 *   2. Bunny.net CDN headers
 *   3. Generic CDN/proxy headers
 *   4. IP2Location API (remote fallback)
 *   5. Graceful unknown fallback
 *
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Geo_Detector {

    private static ?self $instance = null;

    /** Cached result for this request. */
    private ?array $geo = null;

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    // ── Public API ───────────────────────────────────────────────────────────

    /**
     * Returns geo data for the current visitor.
     *
     * @return array{country_code:string, country_name:string, region:string, city:string, source:string}
     */
    public function get_geo(): array {
        if ( $this->geo !== null ) {
            return $this->geo;
        }

        $settings = get_option( 'geo_conditions_settings', [] );

        // 1. Browser cookie — fastest path, avoids all server-side lookups.
        //    The JS loader sets this after the first AJAX resolution.
        $geo = $this->from_cookie();
        if ( $geo !== null ) {
            $this->geo = $geo;
            return $this->geo;
        }

        // 2. Server-side transient cache (keyed by IP).
        $cache = Geo_Cache::instance();
        $ip    = $this->get_visitor_ip();
        $cached = $cache->get( $ip );
        if ( $cached !== false ) {
            $this->geo = $cached;
            return $this->geo;
        }

        // 3. Detection chain: Cloudflare → Bunny → IP2Location.
        $priority = $settings['detection_priority'] ?? [ 'cloudflare', 'bunny', 'ip2location' ];

        $geo = null;
        foreach ( $priority as $driver ) {
            $geo = $this->detect_via( $driver, $ip, $settings );
            if ( $geo !== null ) {
                break;
            }
        }

        // 4. Fallback: unknown.
        if ( $geo === null ) {
            $geo = $this->unknown( 'none' );
        }

        $cache->set( $ip, $geo );
        $this->geo = $geo;
        return $this->geo;
    }

    /**
     * Convenience: return just the two-letter country code, upper-case.
     */
    public function get_country_code(): string {
        return strtoupper( $this->get_geo()['country_code'] ?? '' );
    }

    /**
     * Convenience: return region/state.
     */
    public function get_region(): string {
        return $this->get_geo()['region'] ?? '';
    }

    /**
     * Convenience: return city.
     */
    public function get_city(): string {
        return $this->get_geo()['city'] ?? '';
    }

    // ── Detection drivers ────────────────────────────────────────────────────

    /** Cookie name written by geo-loader.js after first AJAX resolution. */
    public const COOKIE_NAME = 'geo_cond_v1';

    /**
     * Read geo data from the browser cookie set by geo-loader.js.
     * Cookie value is base64-encoded JSON: {cc,cn,r,ci,s}
     * Returns null on miss, invalid data, or expired (browser handles TTL).
     */
    private function from_cookie(): ?array {
        $raw = $_COOKIE[ self::COOKIE_NAME ] ?? '';
        if ( empty( $raw ) ) {
            return null;
        }

        $decoded = json_decode( base64_decode( $raw ), true );
        if ( ! is_array( $decoded ) || empty( $decoded['cc'] ) ) {
            return null;
        }

        return [
            'country_code' => strtoupper( sanitize_text_field( $decoded['cc'] ) ),
            'country_name' => sanitize_text_field( $decoded['cn'] ?? '' ),
            'region'       => sanitize_text_field( $decoded['r']  ?? '' ),
            'city'         => sanitize_text_field( $decoded['ci'] ?? '' ),
            'source'       => 'cookie',
        ];
    }

    private function detect_via( string $driver, string $ip, array $settings ): ?array {
        return match ( $driver ) {
            'cloudflare'   => $this->from_cloudflare(),
            'bunny'        => $this->from_bunny(),
            'ip2location'  => $this->from_ip2location( $ip, $settings['ip2location_api_key'] ?? '' ),
            default        => null,
        };
    }

    /**
     * Cloudflare headers:
     *   CF-IPCountry     → two-letter country code
     *   CF-IPCity        → city
     *   CF-Region        → region
     */
    private function from_cloudflare(): ?array {
        $country = $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '';
        if ( empty( $country ) || $country === 'XX' || $country === 'T1' ) {
            return null;
        }
        return [
            'country_code' => strtoupper( sanitize_text_field( $country ) ),
            'country_name' => $this->code_to_name( $country ),
            'region'       => sanitize_text_field( $_SERVER['HTTP_CF_REGION']  ?? '' ),
            'city'         => sanitize_text_field( $_SERVER['HTTP_CF_IPCITY']  ?? '' ),
            'source'       => 'cloudflare',
        ];
    }

    /**
     * Bunny.net CDN headers:
     *   CDN-PullZone-Country  → two-letter country code
     *   CDN-PullZone-City     → city
     *   CDN-PullZone-Region   → region
     *
     * Also checks alternate header names used by older Bunny configs.
     */
    private function from_bunny(): ?array {
        $country = $_SERVER['HTTP_CDN_PULLZONE_COUNTRY']
                ?? $_SERVER['HTTP_BUNNY_COUNTRY_CODE']
                ?? $_SERVER['HTTP_X_BUNNY_COUNTRY']
                ?? '';

        if ( empty( $country ) ) {
            return null;
        }

        $region = $_SERVER['HTTP_CDN_PULLZONE_REGION']
               ?? $_SERVER['HTTP_BUNNY_REGION']
               ?? '';

        $city = $_SERVER['HTTP_CDN_PULLZONE_CITY']
             ?? $_SERVER['HTTP_BUNNY_CITY']
             ?? '';

        return [
            'country_code' => strtoupper( sanitize_text_field( $country ) ),
            'country_name' => $this->code_to_name( $country ),
            'region'       => sanitize_text_field( $region ),
            'city'         => sanitize_text_field( $city ),
            'source'       => 'bunny',
        ];
    }

    /**
     * IP2Location.io API — only called if headers are absent.
     * Free tier: 30,000 queries/month.
     */
    private function from_ip2location( string $ip, string $api_key ): ?array {
        if ( empty( $api_key ) || empty( $ip ) || $ip === '127.0.0.1' ) {
            return null;
        }

        $url      = add_query_arg(
            [ 'key' => $api_key, 'ip' => $ip, 'format' => 'json' ],
            'https://api.ip2location.io/'
        );
        $response = wp_remote_get( $url, [ 'timeout' => 5, 'sslverify' => true ] );

        if ( is_wp_error( $response ) ) {
            error_log( '[GeoConditions] IP2Location error: ' . $response->get_error_message() );
            return null;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $body['country_code'] ) ) {
            return null;
        }

        return [
            'country_code' => strtoupper( $body['country_code'] ),
            'country_name' => $body['country_name']     ?? '',
            'region'       => $body['region_name']      ?? '',
            'city'         => $body['city_name']        ?? '',
            'source'       => 'ip2location',
        ];
    }

    // ── IP resolution ────────────────────────────────────────────────────────

    /**
     * Resolve the real visitor IP, respecting CDN proxy headers in order
     * of trustworthiness.
     */
    public function get_visitor_ip(): string {
        $headers = [
            'HTTP_CF_CONNECTING_IP',        // Cloudflare real IP
            'HTTP_X_BUNNY_CLIENTIP',        // Bunny.net real IP
            'HTTP_X_REAL_IP',               // nginx
            'HTTP_X_FORWARDED_FOR',         // generic proxy (may be comma-list)
            'REMOTE_ADDR',
        ];

        foreach ( $headers as $header ) {
            $value = $_SERVER[ $header ] ?? '';
            if ( empty( $value ) ) {
                continue;
            }
            // X-Forwarded-For can be "client, proxy1, proxy2" — take the first.
            $ip = trim( explode( ',', $value )[0] );
            if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
                return $ip;
            }
        }

        return '127.0.0.1';
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function unknown( string $source ): array {
        return [
            'country_code' => '',
            'country_name' => '',
            'region'       => '',
            'city'         => '',
            'source'       => $source,
        ];
    }

    /**
     * Minimal ISO-3166-1 alpha-2 → country name map.
     * Kept lightweight — extend as needed.
     */
    private function code_to_name( string $code ): string {
        $code = strtoupper( trim( $code ) );
        $map  = [
            'AF' => 'Afghanistan',       'AL' => 'Albania',            'DZ' => 'Algeria',
            'AR' => 'Argentina',         'AU' => 'Australia',          'AT' => 'Austria',
            'BE' => 'Belgium',           'BR' => 'Brazil',             'CA' => 'Canada',
            'CL' => 'Chile',             'CN' => 'China',              'CO' => 'Colombia',
            'HR' => 'Croatia',           'CZ' => 'Czech Republic',     'DK' => 'Denmark',
            'EG' => 'Egypt',             'FI' => 'Finland',            'FR' => 'France',
            'DE' => 'Germany',           'GR' => 'Greece',             'HK' => 'Hong Kong',
            'HU' => 'Hungary',           'IN' => 'India',              'ID' => 'Indonesia',
            'IE' => 'Ireland',           'IL' => 'Israel',             'IT' => 'Italy',
            'JP' => 'Japan',             'JO' => 'Jordan',             'KZ' => 'Kazakhstan',
            'KE' => 'Kenya',             'KW' => 'Kuwait',             'MY' => 'Malaysia',
            'MX' => 'Mexico',            'MA' => 'Morocco',            'NL' => 'Netherlands',
            'NZ' => 'New Zealand',       'NG' => 'Nigeria',            'NO' => 'Norway',
            'PK' => 'Pakistan',          'PE' => 'Peru',               'PH' => 'Philippines',
            'PL' => 'Poland',            'PT' => 'Portugal',           'QA' => 'Qatar',
            'RO' => 'Romania',           'RU' => 'Russia',             'SA' => 'Saudi Arabia',
            'SG' => 'Singapore',         'ZA' => 'South Africa',       'KR' => 'South Korea',
            'ES' => 'Spain',             'SE' => 'Sweden',             'CH' => 'Switzerland',
            'TW' => 'Taiwan',            'TH' => 'Thailand',           'TR' => 'Turkey',
            'UA' => 'Ukraine',           'AE' => 'United Arab Emirates','GB' => 'United Kingdom',
            'US' => 'United States',     'UY' => 'Uruguay',            'VN' => 'Vietnam',
        ];
        return $map[ $code ] ?? $code;
    }
}
