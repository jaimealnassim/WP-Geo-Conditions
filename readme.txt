=== Geo Conditions ===
Contributors: nahnuplugins
Tags: geolocation, bricks builder, element conditions, dynamic data, geo targeting, cache-safe
Requires at least: 6.3
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Geolocation-based element conditions, dynamic data tags, and geo-targeted content blocks. Cache-safe via AJAX. Built for Bricks Builder.

== Description ==

**Geo Conditions** lets you show or hide elements, swap content, and personalise pages based on the visitor's country, region, or city — without breaking your page cache.

Built first-class for **Bricks Builder**, with full support for Element Conditions, Dynamic Data tags, and cache-safe AJAX content blocks.

= How geo detection works =

Visitor location is resolved in priority order (configurable):

1. **Cloudflare** headers — zero latency, no API key needed if you're on Cloudflare
2. **Bunny.net CDN** headers — same, if you're using Bunny
3. **IP2Location.io API** — remote fallback, free tier includes 30,000 queries/month

Results are cached as WordPress transients per visitor IP and as a browser cookie, so the detection chain only runs once per visitor per session.

= Bricks Builder — Element Conditions =

In Bricks, open any element → Conditions → add a condition set → select the **Geolocation** group.

**Country Code** — is / is not / is one of / is not one of (comma-separated codes, e.g. `US,CA,GB`)
**Region / State** — is / is not / contains / does not contain
**City** — is / is not / contains / does not contain

= Bricks Builder — Dynamic Data Tags =

Use in any Bricks text or dynamic field:

* `{geo_country}` — two-letter country code, e.g. `KW`
* `{geo_country_name}` — full country name, e.g. `Kuwait`
* `{geo_region}` — region or state
* `{geo_city}` — city name
* `{geo_source}` — detection source: cloudflare, bunny, ip2location, or none
* `{geo_content:my-slug}` — renders the matching geo content block for this visitor

= Cache-Safe Content Blocks =

Create geo-targeted content blocks under **Geo Conditions → Content Rules**. Each rule set has a slug and a list of country-specific rules. The first matching rule wins; a rule with no countries set is the fallback.

Render in templates or pages using:

* `[geo_content id="my-slug" ajax="1"]` — AJAX shortcode (cache-safe)
* `<div data-geo-content="my-slug"></div>` — HTML data attribute (cache-safe)
* `[geo_content id="my-slug"]` — direct PHP render (not cache-safe)

The included `geo-loader.js` batches all geo elements into a single AJAX request on page load, applies content, and handles show/hide conditions — all without breaking your cache.

= Element Visibility via AJAX =

Add `data-geo-condition` to any element to show or hide it based on geo, without touching Bricks conditions:

`<div data-geo-condition='{"type":"country","compare":"in","value":"US,CA"}'>`

= Works with any cache plugin =

Geo Conditions is designed to be cache-transparent. All dynamic resolution runs through `admin-ajax.php` which is excluded from caching by WP Rocket, LiteSpeed Cache, W3TC, SiteGround, and most other cache plugins.

== Installation ==

1. Upload the `geo-conditions` folder to `/wp-content/plugins/`
2. Activate the plugin through the **Plugins** menu in WordPress
3. Go to **Geo Conditions → Settings** to configure your detection priority and optional IP2Location API key
4. Create your first content rule at **Geo Conditions → Content Rules**

= Recommended setup for best performance =

* Use Cloudflare (free plan is enough) — geo headers are added automatically, no API key needed
* Set detection priority to: Cloudflare → Bunny → IP2Location
* Leave the IP2Location key blank if you're on Cloudflare or Bunny — it won't be used

== Frequently Asked Questions ==

= Does this work without Cloudflare or Bunny? =

Yes. Set up an IP2Location.io API key (free tier: 30,000 queries/month) in Settings and it will be used as the fallback. Results are cached so you won't hit the API on every page load.

= Will this break my page cache? =

No. The plugin uses AJAX for all dynamic content and conditions. Your cache stores the page with placeholder elements; geo resolution happens client-side after load.

= Does it work with Bricks Builder's built-in cache? =

Yes. Because we hook into Bricks' native Element Conditions API, Bricks conditions are evaluated server-side on first render. For cached environments, use the AJAX approach (`ajax="1"` or `data-geo-content`).

= How do I target multiple countries? =

In Bricks Conditions, use the `is one of` comparator and enter comma-separated codes: `US,CA,GB`. In content rules, select multiple countries using the searchable dropdown.

= What country codes should I use? =

ISO 3166-1 alpha-2 codes — two capital letters, e.g. `US`, `GB`, `DE`, `KW`, `AU`. The content rule dropdowns have all countries listed.

= Can I use this outside Bricks? =

Yes. The `[geo_content]` shortcode and `data-geo-content` HTML attribute work in any WordPress context — Gutenberg, Elementor, Classic editor, widgets, or raw HTML.

== Screenshots ==

1. Bricks Builder Element Conditions — Geolocation group with country, region, and city options
2. Bricks Dynamic Data picker showing geo tags
3. Geo Content Rules editor with country-specific rules and a default fallback
4. Plugin Settings page with live geo preview and detection priority reordering

== Changelog ==

= 1.0.0 =
* Initial public release
* Bricks Builder Element Conditions (country, region, city)
* Bricks Dynamic Data tags (geo_country, geo_country_name, geo_region, geo_city, geo_source, geo_content)
* Geo Content Rules CPT with country-specific rules, fallback, and drag-to-reorder
* Cache-safe AJAX loader with batched requests
* data-geo-content and data-geo-condition HTML attributes
* Cloudflare, Bunny.net, and IP2Location.io detection chain
* Transient cache + browser cookie for near-zero overhead on repeat visits
* Searchable country multi-select (Select2) in rule editor
* Settings page with live geo preview and detection priority drag-reorder
* Debug mode with on-page geo bar (admin only)

== Upgrade Notice ==

= 1.0.0 =
Initial release. No upgrade steps required.
