/**
 * geo-loader.js — Cache-safe geo content loader.
 *
 * PAGE LOAD FLOW:
 *   1. Check browser cookie → if fresh, skip AJAX for pure geo lookups.
 *   2. If page has [data-geo-content] or [data-geo-condition] elements,
 *      fire one batched AJAX POST to admin-ajax.php.
 *   3. Server resolves geo (Cloudflare → Bunny → IP2Location), renders
 *      content blocks, evaluates visibility conditions.
 *   4. JS swaps in HTML, shows/hides elements, writes cookie for next visit.
 *
 * On the NEXT page load the browser cookie is sent with the request, so
 * PHP can skip CDN headers + IP2Location entirely (Geo_Detector::from_cookie).
 * AJAX is still fired for dynamic content blocks — server rendering needed.
 *
 * @package GeoConditions
 */

(function () {
    'use strict';

    /* global geoConditions */
    if (typeof geoConditions === 'undefined') return;

    const { ajaxUrl, nonce, action, cookieName, cookieMinutes, debugMode } = geoConditions;

    // ── Cookie helpers ────────────────────────────────────────────────────────

    function readGeoCookie() {
        if (!cookieName) return null;
        const needle = encodeURIComponent(cookieName) + '=';
        for (const part of document.cookie.split('; ')) {
            if (part.startsWith(needle)) {
                try { return JSON.parse(atob(decodeURIComponent(part.slice(needle.length)))); }
                catch (_) { return null; }
            }
        }
        return null;
    }

    function writeGeoCookie(geo) {
        if (!cookieName || !cookieMinutes) return;
        const payload = btoa(JSON.stringify({
            cc: geo.country_code || '', cn: geo.country_name || '',
            r:  geo.region       || '', ci: geo.city         || '',
            s:  geo.source       || '',
        }));
        const expires = new Date(Date.now() + cookieMinutes * 60 * 1000).toUTCString();
        document.cookie = encodeURIComponent(cookieName) + '=' + encodeURIComponent(payload)
            + '; expires=' + expires + '; path=/; SameSite=Lax';
    }

    // ── Debug bar ─────────────────────────────────────────────────────────────

    function renderDebugBar(geo) {
        if (document.getElementById('geo-conditions-debug')) return;
        const esc = s => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
        const bar = document.createElement('div');
        bar.id = 'geo-conditions-debug';
        bar.innerHTML =
            '<strong>🌍 GeoConditions</strong> &nbsp;|&nbsp; ' +
            'Country: <code>' + esc(geo.country_code || geo.cc || '—') + '</code>' +
            ' (' + esc(geo.country_name || geo.cn || '—') + ') &nbsp;|&nbsp; ' +
            'Region: <code>' + esc(geo.region || geo.r || '—') + '</code> &nbsp;|&nbsp; ' +
            'City: <code>' + esc(geo.city || geo.ci || '—') + '</code> &nbsp;|&nbsp; ' +
            'Source: <code>' + esc(geo.source || geo.s || '—') + '</code>';
        Object.assign(bar.style, {
            position: 'fixed', bottom: '0', left: '0', right: '0',
            zIndex: '99999', background: '#23282d', color: '#eee',
            padding: '8px 16px', fontSize: '12px', fontFamily: 'monospace',
            boxShadow: '0 -2px 8px rgba(0,0,0,.4)',
        });
        document.body.appendChild(bar);
    }

    // ── Collect page elements ─────────────────────────────────────────────────

    const contentEls   = document.querySelectorAll('[data-geo-content]');
    const conditionEls = document.querySelectorAll('[data-geo-condition]');
    const imageEls     = document.querySelectorAll('[data-geo-image]');
    const hasContent    = contentEls.length > 0;
    const hasConditions = conditionEls.length > 0;
    const hasImages     = imageEls.length > 0;

    // ── Cookie fast path ──────────────────────────────────────────────────────

    const cookieGeo = readGeoCookie();

    if (cookieGeo && !hasContent && !hasConditions && !hasImages) {
        // Nothing dynamic on this page — cookie is enough.
        if (debugMode) renderDebugBar(cookieGeo);
        return;
    }

    // ── Loading state ─────────────────────────────────────────────────────────

    contentEls.forEach(el => el.classList.add('geo-content-loading'));
    imageEls.forEach(el => el.classList.add('geo-image-loading'));

    // ── Build AJAX payload ────────────────────────────────────────────────────

    const slugSet = new Set();
    contentEls.forEach(el => { const s = el.getAttribute('data-geo-content'); if (s) slugSet.add(s); });

    const imageSlugSet = new Set();
    imageEls.forEach(el => { const s = el.getAttribute('data-geo-image'); if (s) imageSlugSet.add(s); });

    const conditions = [];
    conditionEls.forEach(el => {
        const raw = el.getAttribute('data-geo-condition');
        if (!raw) return;
        try {
            const cond = JSON.parse(raw);
            if (!el.id) el.id = 'geo-cond-' + Math.random().toString(36).slice(2, 9);
            cond.element_id = el.id;
            conditions.push(cond);
        } catch (e) {
            if (debugMode) console.warn('[GeoConditions] Bad condition JSON on', el, e);
        }
    });

    const postBody = new URLSearchParams({
        action, nonce,
        request_geo:   '1',
        content_slugs: JSON.stringify([...slugSet]),
        image_slugs:   JSON.stringify([...imageSlugSet]),
        conditions:    JSON.stringify(conditions),
    });

    // ── AJAX request ──────────────────────────────────────────────────────────

    fetch(ajaxUrl, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: postBody.toString(),
    })
    .then(r => r.json())
    .then(json => {
        if (!json.success) {
            if (debugMode) console.warn('[GeoConditions] AJAX error:', json);
            return;
        }
        const data = json.data;

        // Write/refresh cookie — future page loads skip detection.
        if (data.geo && data.geo.country_code) writeGeoCookie(data.geo);

        if (debugMode && data.geo) renderDebugBar(data.geo);

        // Populate content placeholders.
        if (data.content) {
            contentEls.forEach(el => {
                const slug = el.getAttribute('data-geo-content');
                if (slug && typeof data.content[slug] !== 'undefined') {
                    el.innerHTML = data.content[slug];
                    el.classList.remove('geo-content-loading');
                    el.classList.add('geo-content-loaded');
                    el.dispatchEvent(new CustomEvent('geoContentLoaded', { bubbles: true, detail: { geo: data.geo } }));
                }
            });
        }

        // Swap geo-targeted images.
        if (data.images) {
            imageEls.forEach(el => {
                const slug = el.getAttribute('data-geo-image');
                if (!slug || !data.images[slug]) return;
                const img = data.images[slug];
                if (!img.url) return;

                // Find the <img> — either the element itself or a child.
                const imgTag = el.tagName === 'IMG' ? el : el.querySelector('img');
                if (imgTag) {
                    imgTag.src = img.url;
                    if (img.srcset) imgTag.srcset = img.srcset;
                    if (img.sizes)  imgTag.sizes  = img.sizes;
                    if (img.alt)    imgTag.alt    = img.alt;
                    if (img.width)  imgTag.width  = img.width;
                    if (img.height) imgTag.height = img.height;
                }

                // Also swap CSS background-image if set.
                const current = el.style.backgroundImage;
                if (current && current !== 'none') {
                    el.style.backgroundImage = 'url(' + img.url + ')';
                }

                el.classList.remove('geo-image-loading');
                el.classList.add('geo-image-loaded');
                el.dispatchEvent(new CustomEvent('geoImageLoaded', { bubbles: true, detail: { geo: data.geo, img } }));
            });
        }

        // Apply visibility conditions.
        if (data.visibility) {
            conditionEls.forEach(el => {
                if (!el.id || typeof data.visibility[el.id] === 'undefined') return;
                const show = data.visibility[el.id];
                el.style.display = show ? '' : 'none';
                el.setAttribute('aria-hidden', show ? 'false' : 'true');
                el.classList.toggle('geo-visible',  show);
                el.classList.toggle('geo-hidden',  !show);
                el.dispatchEvent(new CustomEvent('geoVisibilityResolved', {
                    bubbles: true, detail: { visible: show, geo: data.geo },
                }));
            });
        }
    })
    .catch(err => {
        if (debugMode) console.error('[GeoConditions] fetch failed:', err);
        contentEls.forEach(el => el.classList.remove('geo-content-loading'));
        imageEls.forEach(el => el.classList.remove('geo-image-loading'));
    });

})();
