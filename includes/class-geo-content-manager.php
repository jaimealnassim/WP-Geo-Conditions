<?php
/**
 * Geo_Content_Manager — Custom Post Type for geo-targeted content rules.
 *
 * Each "Geo Content" post stores:
 *   - A unique slug used in shortcodes/dynamic tags.
 *   - An ordered list of rules: [country_codes[], content_type, text/image_id].
 *   - A fallback content entry (no country restriction).
 *
 * Rules are evaluated top-to-bottom; the first match wins.
 *
 * @package GeoConditions
 */

namespace GeoConditions;

defined( 'ABSPATH' ) || exit;

final class Geo_Content_Manager {

    private static ?self $instance = null;

    public const POST_TYPE = 'geo_content';

    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'init', [ self::class, 'register_post_type' ] );
        add_action( 'add_meta_boxes', [ $this, 'add_meta_boxes' ] );
        add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save_meta' ] );

        // Admin list customisation.
        add_filter( 'manage_' . self::POST_TYPE . '_posts_columns',        [ $this, 'list_columns' ] );
        add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column',  [ $this, 'list_column_content' ], 10, 2 );
    }

    // ── CPT Registration ─────────────────────────────────────────────────────

    public static function register_post_type(): void {
        register_post_type( self::POST_TYPE, [
            'labels' => [
                'name'               => __( 'Geo Content',         'geo-conditions' ),
                'singular_name'      => __( 'Geo Content Rule',    'geo-conditions' ),
                'add_new_item'       => __( 'Add New Geo Content Rule', 'geo-conditions' ),
                'edit_item'          => __( 'Edit Geo Content Rule',    'geo-conditions' ),
                'menu_name'          => __( 'Geo Content',         'geo-conditions' ),
            ],
            'public'              => false,
            'show_ui'             => true,
            'show_in_menu'        => 'geo-conditions',   // sub-menu of our settings page
            'supports'            => [ 'title' ],
            'capability_type'     => 'post',
            'map_meta_cap'        => true,
            'rewrite'             => false,
            'query_var'           => false,
        ] );
    }

    // ── Meta Boxes ───────────────────────────────────────────────────────────

    public function add_meta_boxes(): void {
        add_meta_box(
            'geo_content_rules',
            __( 'Geo Content Rules', 'geo-conditions' ),
            [ $this, 'render_rules_meta_box' ],
            self::POST_TYPE,
            'normal',
            'high'
        );
        add_meta_box(
            'geo_content_slug',
            __( 'Content Slug (shortcode / dynamic tag key)', 'geo-conditions' ),
            [ $this, 'render_slug_meta_box' ],
            self::POST_TYPE,
            'side',
            'high'
        );
    }

    public function render_slug_meta_box( \WP_Post $post ): void {
        wp_nonce_field( 'geo_content_slug_nonce', 'geo_content_slug_nonce' );
        $slug = get_post_meta( $post->ID, '_geo_content_slug', true ) ?: sanitize_title( $post->post_title );
        echo '<p class="description">' . esc_html__( 'Use this slug in shortcodes and dynamic tags:', 'geo-conditions' ) . '</p>';
        echo '<code>[geo_content id="' . esc_attr( $slug ) . '"]</code><br><br>';
        echo '<label>' . esc_html__( 'Slug:', 'geo-conditions' ) . '<br>';
        echo '<input type="text" name="geo_content_slug" value="' . esc_attr( $slug ) . '" class="widefat" pattern="[a-z0-9\-_]+" required></label>';
        echo '<p class="description">' . esc_html__( 'Lowercase letters, numbers, hyphens, underscores only.', 'geo-conditions' ) . '</p>';
    }

    public function render_rules_meta_box( \WP_Post $post ): void {
        wp_nonce_field( 'geo_content_rules_nonce', 'geo_content_rules_nonce' );
        $rules = get_post_meta( $post->ID, '_geo_content_rules', true ) ?: [];
        $rules = is_array( $rules ) ? array_values( $rules ) : [];

        // Rule[0] is ALWAYS the default/fallback. Guarantee it exists.
        if ( empty( $rules ) ) {
            $rules[] = $this->empty_rule( true );
        } elseif ( ! isset( $rules[0] ) ) {
            array_unshift( $rules, $this->empty_rule( true ) );
        }
        // Ensure rule[0] is flagged as default (handles old data).
        $rules[0]['is_default'] = true;

        ?>
        <?php if ( ! wp_script_is( 'geo-select2-loaded', 'done' ) ) : ?>
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/css/select2.min.css">
        <script src="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/js/select2.min.js"></script>
        <?php wp_scripts()->done[] = 'geo-select2-loaded'; ?>
        <?php endif; ?>
        <style>
            .geo-rules-table { width:100%; border-collapse:collapse; }
            .geo-rules-table th, .geo-rules-table td { padding:8px 6px; vertical-align:top; border-bottom:1px solid #ddd; }
            .geo-rules-table th { background:#f9f9f9; font-weight:600; text-align:left; }
            .geo-rule-countries { width:240px; }
            .geo-rule-countries .select2-container { width:220px !important; }
            .geo-rule-countries .select2-selection--multiple { min-height:36px; border:1px solid #8c8f94; border-radius:3px; }
            .geo-rule-countries .select2-selection__choice { background:#f0f0f0; border:1px solid #ccc; border-radius:3px; font-size:12px; }
            .geo-rule-countries-note { font-size:11px; color:#888; margin-top:4px; }
            .geo-rule-type select { width:110px; }
            .geo-rule-content { min-width:280px; }
            .geo-image-preview { max-height:60px; display:block; margin-top:4px; }
            .geo-rule-actions button { margin-right:4px; }
            .geo-add-rule-btn { margin-top:10px; }
            .geo-rule-drag { cursor:grab; color:#aaa; padding-right:6px; font-size:16px; user-select:none; }
            .geo-default-row { background:#fffbf0 !important; }
            .geo-default-badge {
                display:inline-block; background:#f6821f; color:#fff;
                font-size:10px; font-weight:700; padding:2px 7px;
                border-radius:10px; letter-spacing:.5px; text-transform:uppercase;
                vertical-align:middle; margin-bottom:4px;
            }
            .geo-default-row td:first-child { color:#ccc; cursor:default; }
            .geo-rule-locked-note { font-size:11px; color:#888; font-style:italic; }
        </style>

        <p class="description" style="margin-bottom:12px">
            <?php esc_html_e( 'The first row is always the Default / Fallback — shown when no specific country rule matches. Add geo-specific rules below it; they are evaluated top-to-bottom and the first match wins.', 'geo-conditions' ); ?>
        </p>

        <table class="geo-rules-table" id="geo-rules-table">
            <thead>
                <tr>
                    <th style="width:28px"></th>
                    <th><?php esc_html_e( 'Countries', 'geo-conditions' ); ?><br><small><?php esc_html_e( 'search &amp; select', 'geo-conditions' ); ?></small></th>
                    <th><?php esc_html_e( 'Content (Text / HTML)', 'geo-conditions' ); ?></th>
                    <th style="width:80px"></th>
                </tr>
            </thead>
            <tbody id="geo-rules-tbody">
            <?php foreach ( $rules as $i => $rule ) : ?>
                <?php $this->render_rule_row( $i, $rule, $i === 0 ); ?>
            <?php endforeach; ?>
            </tbody>
        </table>

        <button type="button" class="button geo-add-rule-btn" id="geo-add-rule">
            + <?php esc_html_e( 'Add Geo Rule', 'geo-conditions' ); ?>
        </button>
        <p class="description" style="margin-top:6px"><?php esc_html_e( 'New rules are added below the default and evaluated before it.', 'geo-conditions' ); ?></p>

        <?php
        // Pre-render country <option> list once; shared by PHP rows and JS newRow().
        $country_options_html = '';
        foreach ( self::country_list() as $code => $name ) {
            $country_options_html .= '<option value="' . esc_attr( $code ) . '">' . esc_html( $code . ' — ' . $name ) . '</option>';
        }
        $country_options_js = json_encode( $country_options_html );
        ?>
        <script>
        jQuery(function($){
            var rowIndex = <?php echo count( $rules ); ?>;
            var countryOptions = <?php echo $country_options_js; ?>;

            // Init Select2 on a country <select> inside a given row element.
            function initSelect2($row) {
                $row.find('select.geo-country-select').select2({
                    placeholder: '<?php esc_html_e( 'Search countries…', 'geo-conditions' ); ?>',
                    width: '200px',
                    closeOnSelect: false,
                });
            }

            // Init Select2 on all existing PHP-rendered rows.
            $('#geo-rules-tbody tr').each(function(){ initSelect2($(this)); });

            function newRow(i) {
                var $tr = $(`<tr data-index="${i}" draggable="true">
                    <td class="geo-rule-drag">☰</td>
                    <td class="geo-rule-countries">
                        <select name="geo_rules[${i}][countries][]" class="geo-country-select" multiple>${countryOptions}</select>
                        <div class="geo-rule-countries-note"><?php esc_html_e( 'Type to search, click to select', 'geo-conditions' ); ?></div>
                    </td>
                    <td class="geo-rule-type" style="display:none">
                        <select name="geo_rules[${i}][type]" class="geo-type-select">
                            <option value="text"><?php esc_html_e( 'Text / HTML', 'geo-conditions' ); ?></option>
                        </select>
                    </td>
                    <td class="geo-rule-content">
                        <div class="geo-text-field"><textarea name="geo_rules[${i}][text]" rows="3" style="width:100%"></textarea></div>
                    </td>
                    <td class="geo-rule-actions">
                        <button type="button" class="button geo-remove-rule"><?php esc_html_e( 'Remove', 'geo-conditions' ); ?></button>
                    </td>
                </tr>`);
                return $tr;
            }

            // Add new rule.
            $('#geo-add-rule').on('click', function(){
                var $row = newRow(rowIndex++);
                $('#geo-rules-tbody').append($row);
                initSelect2($row);
            });

            // Remove any non-default row.
            $(document).on('click', '.geo-remove-rule', function(){
                var $row = $(this).closest('tr');
                if ($row.hasClass('geo-default-row')) return;
                $row.find('select.geo-country-select').select2('destroy');
                $row.remove();
            });

            // Drag-to-reorder (non-default rows only).
            var draggingRow = null;
            $(document).on('dragstart', 'tr[draggable="true"]:not(.geo-default-row)', function(e){
                draggingRow = this;
                e.originalEvent.dataTransfer.effectAllowed = 'move';
            });
            $(document).on('dragover', '#geo-rules-tbody tr:not(.geo-default-row)', function(e){
                e.preventDefault();
                e.originalEvent.dataTransfer.dropEffect = 'move';
            });
            $(document).on('drop', '#geo-rules-tbody tr:not(.geo-default-row)', function(e){
                e.preventDefault();
                if (draggingRow && draggingRow !== this) {
                    $(this).before(draggingRow);
                }
            });
            $(document).on('dragend', function(){ draggingRow = null; });
        });
        </script>
        <?php
    }

    /**
     * Render a single rule row.
     *
     * @param int   $i          Row index (0 = default/fallback).
     * @param array $rule       Rule data array.
     * @param bool  $is_default Whether this is the locked default row.
     */
    private function render_rule_row( int $i, array $rule, bool $is_default = false ): void {
        // Parse saved countries into an array for pre-selection.
        $saved_countries = array_filter( array_map( 'trim', explode( ',', strtoupper( $rule['countries'] ?? '' ) ) ) );
        $type      = $rule['type']     ?? 'text';
        $text      = $rule['text']     ?? '';
        $image_id  = (int) ( $rule['image_id']  ?? 0 );
        $image_alt = esc_attr( $rule['image_alt'] ?? '' );
        $image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';

        $row_class  = $is_default ? 'geo-default-row' : '';
        $draggable  = $is_default ? '' : 'draggable="true"';
        ?>
        <tr data-index="<?php echo $i; ?>" class="<?php echo $row_class; ?>" <?php echo $draggable; ?>>

            <!-- Drag handle — disabled for default row -->
            <td class="geo-rule-drag" <?php echo $is_default ? 'style="color:#ddd;cursor:default"' : ''; ?>>
                <?php echo $is_default ? '—' : '☰'; ?>
            </td>

            <!-- Country multi-select — disabled for default row -->
            <td class="geo-rule-countries">
                <?php if ( $is_default ) : ?>
                    <span class="geo-default-badge">Default / Fallback</span><br>
                    <span class="geo-rule-locked-note"><?php esc_html_e( 'Shown when no other rule matches', 'geo-conditions' ); ?></span>
                    <input type="hidden" name="geo_rules[<?php echo $i; ?>][countries][]" value="">
                    <input type="hidden" name="geo_rules[<?php echo $i; ?>][is_default]" value="1">
                <?php else : ?>
                    <select name="geo_rules[<?php echo $i; ?>][countries][]" class="geo-country-select" multiple>
                        <?php foreach ( self::country_list() as $code => $name ) : ?>
                            <option value="<?php echo esc_attr( $code ); ?>"
                                <?php echo in_array( $code, $saved_countries, true ) ? 'selected' : ''; ?>>
                                <?php echo esc_html( $code . ' — ' . $name ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="geo-rule-countries-note"><?php esc_html_e( 'Type to search, click to select', 'geo-conditions' ); ?></div>
                <?php endif; ?>
            </td>

            <!-- Content type — hidden, always text for now -->
            <td class="geo-rule-type" style="display:none">
                <select name="geo_rules[<?php echo $i; ?>][type]" class="geo-type-select">
                    <option value="text" <?php selected( $type, 'text' ); ?>><?php esc_html_e( 'Text / HTML', 'geo-conditions' ); ?></option>
                </select>
            </td>

            <!-- Content -->
            <td class="geo-rule-content">
                <textarea name="geo_rules[<?php echo $i; ?>][text]" rows="3" style="width:100%"><?php echo esc_textarea( $text ); ?></textarea>
            </td>

            <!-- Actions -->
            <td class="geo-rule-actions">
                <?php if ( ! $is_default ) : ?>
                    <button type="button" class="button geo-remove-rule"><?php esc_html_e( 'Remove', 'geo-conditions' ); ?></button>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    // ── Save ─────────────────────────────────────────────────────────────────

    public function save_meta( int $post_id ): void {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        // Slug.
        if (
            isset( $_POST['geo_content_slug_nonce'] ) &&
            wp_verify_nonce( sanitize_text_field( $_POST['geo_content_slug_nonce'] ), 'geo_content_slug_nonce' )
        ) {
            $slug = sanitize_title( $_POST['geo_content_slug'] ?? '' );
            update_post_meta( $post_id, '_geo_content_slug', $slug );
        }

        // Rules.
        if (
            isset( $_POST['geo_content_rules_nonce'] ) &&
            wp_verify_nonce( sanitize_text_field( $_POST['geo_content_rules_nonce'] ), 'geo_content_rules_nonce' )
        ) {
            $raw_rules = array_values( (array) ( $_POST['geo_rules'] ?? [] ) );
            $clean     = [];

            foreach ( $raw_rules as $idx => $rule ) {
                $type       = in_array( $rule['type'] ?? '', [ 'text', 'image' ], true ) ? $rule['type'] : 'text';
                $is_default = $idx === 0 || ! empty( $rule['is_default'] );
                // countries[] arrives as an array from the multi-select.
                $raw_countries = is_array( $rule['countries'] ?? null )
                    ? $rule['countries']
                    : explode( ',', (string) ( $rule['countries'] ?? '' ) );
                $countries_str = $is_default ? '' : implode( ',', array_filter( array_map(
                    fn( $c ) => strtoupper( preg_replace( '/[^A-Za-z]/', '', trim( $c ) ) ),
                    $raw_countries
                ) ) );
                $clean[] = [
                    'is_default' => $is_default,
                    'countries'  => $countries_str,
                    'type'       => $type,
                    'text'       => wp_kses_post( $rule['text']     ?? '' ),
                    'image_id'   => (int) ( $rule['image_id']  ?? 0 ),
                    'image_alt'  => sanitize_text_field( $rule['image_alt'] ?? '' ),
                ];
            }

            // Safety: if somehow no rules, create a blank default.
            if ( empty( $clean ) ) {
                $clean[] = $this->empty_rule( true );
            }

            // Guarantee rule[0] is always the default.
            $clean[0]['is_default'] = true;
            $clean[0]['countries']  = '';

            update_post_meta( $post_id, '_geo_content_rules', $clean );
        }
    }

    // ── Rendering ─────────────────────────────────────────────────────────────

    /**
     * Find the matching rule for a geo content slug and render it.
     *
     * @return string HTML output, or empty string if no match.
     */
    public function render_for_geo( string $slug, string $country_code ): string {
        $rule = $this->match_rule( $slug, $country_code );
        return $rule ? $this->render_rule( $rule ) : '';
    }

    private function render_rule( array $rule ): string {
        if ( $rule['type'] === 'image' ) {
            $image_id  = (int) ( $rule['image_id'] ?? 0 );
            $image_alt = esc_attr( $rule['image_alt'] ?? '' );
            if ( ! $image_id ) {
                return '';
            }
            return wp_get_attachment_image( $image_id, 'full', false, [ 'alt' => $image_alt, 'class' => 'geo-content-image' ] );
        }

        // Text / HTML.
        $text = $rule['text'] ?? '';
        return $text ? '<div class="geo-content-text">' . wp_kses_post( $text ) . '</div>' : '';
    }

    /**
     * Return the attachment ID for the matching image rule.
     * Used by Bricks {geo_image:slug} dynamic tag.
     * Returns the image_id from whichever rule matches (country-specific first,
     * then default fallback). Returns 0 if no rule has an image_id set.
     *
     * @return int  Attachment ID, or 0 on no match.
     */
    public function get_image_id_for_geo( string $slug, string $country_code ): int {
        $rule = $this->match_rule( $slug, $country_code, 'image' );
        if ( $rule && ! empty( $rule['image_id'] ) ) {
            return (int) $rule['image_id'];
        }
        // Fallback: try without type filter in case the matching rule is mixed-type.
        $rule = $this->match_rule( $slug, $country_code );
        return $rule ? (int) ( $rule['image_id'] ?? 0 ) : 0;
    }

    /**
     * Core matching engine.
     *
     * Rule[0] is always the default/fallback (is_default = true, countries = '').
     * Rules[1..n] are geo-specific and evaluated in order; first match wins.
     * If nothing matches, rule[0] is returned as the fallback.
     *
     * @param string      $slug         Geo content slug.
     * @param string      $country_code Two-letter ISO code.
     * @param string|null $type_filter  Optional: only match rules of this type ('text'|'image').
     * @return array|null Matched rule array, or null if no rules exist at all.
     */
    private function match_rule( string $slug, string $country_code, ?string $type_filter = null ): ?array {
        $post = $this->get_post_by_slug( $slug );
        if ( ! $post ) {
            return null;
        }

        $rules = get_post_meta( $post->ID, '_geo_content_rules', true ) ?: [];
        if ( ! is_array( $rules ) || empty( $rules ) ) {
            return null;
        }

        $rules        = array_values( $rules );
        $default_rule = $rules[0]; // Always the fallback.
        $country_code = strtoupper( trim( $country_code ) );

        // Walk geo-specific rules (index 1+).
        for ( $i = 1; $i < count( $rules ); $i++ ) {
            $rule      = $rules[ $i ];
            $rule_type = $rule['type'] ?? 'text';

            if ( $type_filter !== null && $rule_type !== $type_filter ) {
                continue;
            }

            $countries = array_filter( array_map( 'trim', explode( ',', strtoupper( $rule['countries'] ?? '' ) ) ) );

            if ( empty( $countries ) ) {
                continue; // Non-default rules must have at least one country.
            }
            if ( ! in_array( $country_code, $countries, true ) ) {
                continue;
            }

            return $rule; // First geo match wins.
        }

        // No geo-specific match — return the default/fallback (rule[0]).
        // The type filter does NOT block the fallback; callers that need a
        // specific type (e.g. get_image_id_for_geo) check the returned rule themselves.
        return $default_rule;
    }

    // ── Country list ─────────────────────────────────────────────────────────

    /**
     * ISO 3166-1 alpha-2 country list.
     * Keys are two-letter codes; values are English country names.
     *
     * @return array<string,string>
     */
    public static function country_list(): array {
        return [
            'AF' => 'Afghanistan',
            'AL' => 'Albania',
            'DZ' => 'Algeria',
            'AD' => 'Andorra',
            'AO' => 'Angola',
            'AG' => 'Antigua and Barbuda',
            'AR' => 'Argentina',
            'AM' => 'Armenia',
            'AU' => 'Australia',
            'AT' => 'Austria',
            'AZ' => 'Azerbaijan',
            'BS' => 'Bahamas',
            'BH' => 'Bahrain',
            'BD' => 'Bangladesh',
            'BB' => 'Barbados',
            'BY' => 'Belarus',
            'BE' => 'Belgium',
            'BZ' => 'Belize',
            'BJ' => 'Benin',
            'BT' => 'Bhutan',
            'BO' => 'Bolivia',
            'BA' => 'Bosnia and Herzegovina',
            'BW' => 'Botswana',
            'BR' => 'Brazil',
            'BN' => 'Brunei',
            'BG' => 'Bulgaria',
            'BF' => 'Burkina Faso',
            'BI' => 'Burundi',
            'CV' => 'Cabo Verde',
            'KH' => 'Cambodia',
            'CM' => 'Cameroon',
            'CA' => 'Canada',
            'CF' => 'Central African Republic',
            'TD' => 'Chad',
            'CL' => 'Chile',
            'CN' => 'China',
            'CO' => 'Colombia',
            'KM' => 'Comoros',
            'CG' => 'Congo',
            'CD' => 'Congo, Democratic Republic',
            'CR' => 'Costa Rica',
            'CI' => "Côte d'Ivoire",
            'HR' => 'Croatia',
            'CU' => 'Cuba',
            'CY' => 'Cyprus',
            'CZ' => 'Czech Republic',
            'DK' => 'Denmark',
            'DJ' => 'Djibouti',
            'DM' => 'Dominica',
            'DO' => 'Dominican Republic',
            'EC' => 'Ecuador',
            'EG' => 'Egypt',
            'SV' => 'El Salvador',
            'GQ' => 'Equatorial Guinea',
            'ER' => 'Eritrea',
            'EE' => 'Estonia',
            'SZ' => 'Eswatini',
            'ET' => 'Ethiopia',
            'FJ' => 'Fiji',
            'FI' => 'Finland',
            'FR' => 'France',
            'GA' => 'Gabon',
            'GM' => 'Gambia',
            'GE' => 'Georgia',
            'DE' => 'Germany',
            'GH' => 'Ghana',
            'GR' => 'Greece',
            'GD' => 'Grenada',
            'GT' => 'Guatemala',
            'GN' => 'Guinea',
            'GW' => 'Guinea-Bissau',
            'GY' => 'Guyana',
            'HT' => 'Haiti',
            'HN' => 'Honduras',
            'HU' => 'Hungary',
            'IS' => 'Iceland',
            'IN' => 'India',
            'ID' => 'Indonesia',
            'IR' => 'Iran',
            'IQ' => 'Iraq',
            'IE' => 'Ireland',
            'IL' => 'Israel',
            'IT' => 'Italy',
            'JM' => 'Jamaica',
            'JP' => 'Japan',
            'JO' => 'Jordan',
            'KZ' => 'Kazakhstan',
            'KE' => 'Kenya',
            'KI' => 'Kiribati',
            'KP' => 'Korea, North',
            'KR' => 'Korea, South',
            'XK' => 'Kosovo',
            'KW' => 'Kuwait',
            'KG' => 'Kyrgyzstan',
            'LA' => 'Laos',
            'LV' => 'Latvia',
            'LB' => 'Lebanon',
            'LS' => 'Lesotho',
            'LR' => 'Liberia',
            'LY' => 'Libya',
            'LI' => 'Liechtenstein',
            'LT' => 'Lithuania',
            'LU' => 'Luxembourg',
            'MG' => 'Madagascar',
            'MW' => 'Malawi',
            'MY' => 'Malaysia',
            'MV' => 'Maldives',
            'ML' => 'Mali',
            'MT' => 'Malta',
            'MH' => 'Marshall Islands',
            'MR' => 'Mauritania',
            'MU' => 'Mauritius',
            'MX' => 'Mexico',
            'FM' => 'Micronesia',
            'MD' => 'Moldova',
            'MC' => 'Monaco',
            'MN' => 'Mongolia',
            'ME' => 'Montenegro',
            'MA' => 'Morocco',
            'MZ' => 'Mozambique',
            'MM' => 'Myanmar',
            'NA' => 'Namibia',
            'NR' => 'Nauru',
            'NP' => 'Nepal',
            'NL' => 'Netherlands',
            'NZ' => 'New Zealand',
            'NI' => 'Nicaragua',
            'NE' => 'Niger',
            'NG' => 'Nigeria',
            'MK' => 'North Macedonia',
            'NO' => 'Norway',
            'OM' => 'Oman',
            'PK' => 'Pakistan',
            'PW' => 'Palau',
            'PA' => 'Panama',
            'PG' => 'Papua New Guinea',
            'PY' => 'Paraguay',
            'PE' => 'Peru',
            'PH' => 'Philippines',
            'PL' => 'Poland',
            'PT' => 'Portugal',
            'QA' => 'Qatar',
            'RO' => 'Romania',
            'RU' => 'Russia',
            'RW' => 'Rwanda',
            'KN' => 'Saint Kitts and Nevis',
            'LC' => 'Saint Lucia',
            'VC' => 'Saint Vincent and the Grenadines',
            'WS' => 'Samoa',
            'SM' => 'San Marino',
            'ST' => 'Sao Tome and Principe',
            'SA' => 'Saudi Arabia',
            'SN' => 'Senegal',
            'RS' => 'Serbia',
            'SC' => 'Seychelles',
            'SL' => 'Sierra Leone',
            'SG' => 'Singapore',
            'SK' => 'Slovakia',
            'SI' => 'Slovenia',
            'SB' => 'Solomon Islands',
            'SO' => 'Somalia',
            'ZA' => 'South Africa',
            'SS' => 'South Sudan',
            'ES' => 'Spain',
            'LK' => 'Sri Lanka',
            'SD' => 'Sudan',
            'SR' => 'Suriname',
            'SE' => 'Sweden',
            'CH' => 'Switzerland',
            'SY' => 'Syria',
            'TW' => 'Taiwan',
            'TJ' => 'Tajikistan',
            'TZ' => 'Tanzania',
            'TH' => 'Thailand',
            'TL' => 'Timor-Leste',
            'TG' => 'Togo',
            'TO' => 'Tonga',
            'TT' => 'Trinidad and Tobago',
            'TN' => 'Tunisia',
            'TR' => 'Turkey',
            'TM' => 'Turkmenistan',
            'TV' => 'Tuvalu',
            'UG' => 'Uganda',
            'UA' => 'Ukraine',
            'AE' => 'United Arab Emirates',
            'GB' => 'United Kingdom',
            'US' => 'United States',
            'UY' => 'Uruguay',
            'UZ' => 'Uzbekistan',
            'VU' => 'Vanuatu',
            'VE' => 'Venezuela',
            'VN' => 'Vietnam',
            'YE' => 'Yemen',
            'ZM' => 'Zambia',
            'ZW' => 'Zimbabwe',
        ];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function get_post_by_slug( string $slug ): ?\WP_Post {
        global $wpdb;
        $post_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_geo_content_slug' AND meta_value = %s LIMIT 1",
            $slug
        ) );
        return $post_id ? get_post( (int) $post_id ) : null;
    }

    private function empty_rule( bool $is_default = false ): array {
        return [
            'is_default' => $is_default,
            'countries'  => '',
            'type'       => 'text',
            'text'       => '',
            'image_id'   => 0,
            'image_alt'  => '',
        ];
    }

    // ── Admin list columns ────────────────────────────────────────────────────

    public function list_columns( array $columns ): array {
        return [
            'cb'       => $columns['cb'],
            'title'    => $columns['title'],
            'slug'     => __( 'Slug', 'geo-conditions' ),
            'rules'    => __( 'Rules', 'geo-conditions' ),
            'date'     => $columns['date'],
        ];
    }

    public function list_column_content( string $column, int $post_id ): void {
        if ( $column === 'slug' ) {
            $slug = get_post_meta( $post_id, '_geo_content_slug', true );
            echo '<code>' . esc_html( $slug ?: '—' ) . '</code>';
        }
        if ( $column === 'rules' ) {
            $rules = get_post_meta( $post_id, '_geo_content_rules', true ) ?: [];
            echo esc_html( count( $rules ) ) . ' ' . esc_html__( 'rule(s)', 'geo-conditions' );
        }
    }
}
