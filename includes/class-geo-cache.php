<?php
/**
 * Geo_Cache — transient-based geo data cache, keyed by visitor IP.
 *
 * Keeps API calls low and response times fast. Respects the configured
 * cache_duration setting (in minutes).
 *
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Geo_Cache {

    private static ?self $instance = null;

    /** Prefix for all transient keys. */
    private const PREFIX = 'geo_cond_';

    /** Max transient key length safe for WordPress. */
    private const MAX_KEY_LEN = 172;

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    // ── Public API ───────────────────────────────────────────────────────────

    /**
     * Retrieve cached geo data for the given IP.
     *
     * @return array|false  Geo array, or false on miss.
     */
    public function get( string $ip ): array|false {
        $key  = $this->make_key( $ip );
        $data = get_transient( $key );
        return is_array( $data ) ? $data : false;
    }

    /**
     * Store geo data for the given IP.
     */
    public function set( string $ip, array $geo ): void {
        $key      = $this->make_key( $ip );
        $duration = $this->get_cache_duration();
        set_transient( $key, $geo, $duration );
    }

    /**
     * Delete cached geo data for the given IP.
     */
    public function delete( string $ip ): void {
        delete_transient( $this->make_key( $ip ) );
    }

    /**
     * Flush ALL geo_conditions transients (called from settings page).
     * Uses a direct DB query since WordPress doesn't provide bulk transient deletion.
     */
    public function flush_all(): int {
        global $wpdb;

        $like    = $wpdb->esc_like( '_transient_' . self::PREFIX ) . '%';
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like
            )
        );

        // Also clear timeout rows.
        $like_timeout = $wpdb->esc_like( '_transient_timeout_' . self::PREFIX ) . '%';
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like_timeout
            )
        );

        return (int) $deleted;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function make_key( string $ip ): string {
        // Hash the IP so the transient key is always a safe, fixed length.
        $hashed = self::PREFIX . md5( $ip );
        return substr( $hashed, 0, self::MAX_KEY_LEN );
    }

    private function get_cache_duration(): int {
        $settings = get_option( 'geo_conditions_settings', [] );
        $minutes  = (int) ( $settings['cache_duration'] ?? 60 );
        return max( 1, $minutes ) * MINUTE_IN_SECONDS;
    }
}
