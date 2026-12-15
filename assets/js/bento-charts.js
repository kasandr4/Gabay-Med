/* assets/js/bento-charts.js
   Charts for the bento dashboards (2026-12-13, approved design
   docs/bento-dashboards-draft.html): admin/dashboard.php and
   pharmacist/dashboard.php. Plain inline SVG + vanilla JS, no library.

   Each chart is an element with a data- description, written by the PHP page:
     .bn-ring      data-pct, data-label, data-color, data-size
     .bn-area      data-values (JSON), data-labels (JSON), data-color, data-h,
                   data-unit, data-empty
     .bn-barchart  data-values, data-labels (short), data-names (full),
                   data-unit, data-empty
     .bn-donut     data-parts (JSON [[value, colour, name], ...]), data-size, data-empty
     [data-count]  number that counts up from 0 (its text is already the final number)
     [data-t]      shows a tooltip on hover, keyboard focus and tap
     [data-cut]    ...only while its text (or its .bn-cut child) is cut off
                   with an ellipsis, i.e. for long medicine names
   A chart with nothing to draw shows its data-empty line instead.
   Charts redraw when their card changes size (ResizeObserver). */
(function () {
    'use strict';
    var NS = 'http://www.w3.org/2000/svg';
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var uid = 0;

    function json(el, name, fallback) {
        try { return JSON.parse(el.getAttribute(name) || ''); } catch (e) { return fallback; }
    }
    function num(n) { return Number(n || 0).toLocaleString('en-PH'); }
    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function empty(el, fallback) {
        el.innerHTML = '<p class="bn-empty">' + esc(el.getAttribute('data-empty') || fallback || 'Nothing to show yet.') + '</p>';
    }

    /* ---------------- tooltip (hover, focus, tap) ---------------- */
    var tip = document.createElement('div');
    tip.className = 'bn-tip';
    tip.setAttribute('role', 'tooltip');
    tip.setAttribute('aria-hidden', 'true');
    document.body.appendChild(tip);
    var tipFor = null;

    function showTipAt(x, y, text) {
        tip.textContent = text;
        tip.classList.add('show');
        var w = tip.offsetWidth, h = tip.offsetHeight;
        var left = Math.min(Math.max(8, x + 12), window.innerWidth - w - 8);
        var top = y - h - 10;
        if (top < 8) top = y + 16;
        tip.style.left = left + 'px';
        tip.style.top = top + 'px';
    }
    function showTipFor(el) {
        var r = el.getBoundingClientRect();
        tipFor = el;
        showTipAt(r.left + r.width / 2 - 12, r.top, el.getAttribute('data-t'));
    }
    function hideTip() { tip.classList.remove('show'); tipFor = null; }

    // The [data-t] element under the pointer, or null when it has data-cut
    // and its text fits (nothing hidden, so no tooltip).
    function tipTarget(node) {
        var t = node && node.closest && node.closest('.bn-page [data-t]');
        if (t && t.hasAttribute('data-cut')) {
            var c = t.querySelector('.bn-cut') || t;
            if (c.scrollWidth <= c.clientWidth + 1) return null;
        }
        return t;
    }

    document.addEventListener('mousemove', function (e) {
        var t = tipTarget(e.target);
        if (t) { tipFor = t; showTipAt(e.clientX, e.clientY, t.getAttribute('data-t')); }
        else if (tipFor && !tipFor.closest('.bn-area')) hideTip();
    });
    document.addEventListener('focusin', function (e) {
        var t = tipTarget(e.target);
        if (t) showTipFor(t); else hideTip();
    });
    // Tap: show the tooltip; tap elsewhere to hide. (A tap on a chart inside
    // a link card shows the value instead of opening the page.)
    // A tap also fires a synthetic mousemove that already shows the tip, so
    // the toggle remembers the last TAPPED element rather than tipFor.
    var tapped = null;
    document.addEventListener('click', function (e) {
        var t = tipTarget(e.target);
        if (t && e.pointerType !== 'mouse' && (e.pointerType || window.matchMedia('(hover: none)').matches)) {
            e.preventDefault();
            if (tapped === t) { hideTip(); tapped = null; } else { showTipFor(t); tapped = t; }
            return;
        }
        tapped = null;
        if (!t) hideTip();
    }, true);
    window.addEventListener('scroll', hideTip, { passive: true });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hideTip(); });

    /* ---------------- ring ---------------- */
    function ring(el) {
        var pct = Math.max(0, Math.min(100, Math.round(+el.getAttribute('data-pct') || 0)));
        var label = el.getAttribute('data-label') || '';
        var color = el.getAttribute('data-color') || 'var(--gm-primary)';
        var max = +el.getAttribute('data-size') || 150;
        var avail = el.clientWidth || max;
        var size = Math.min(max, Math.max(64, avail));
        var c = size / 2, sw = Math.round(size * 0.087), r = c - sw / 2 - 4;
        var circ = 2 * Math.PI * r, off = circ * (1 - pct / 100);
        var first = !el.dataset.drawn;
        el.innerHTML = '<svg class="bn-ring-svg" width="' + size + '" height="' + size + '" viewBox="0 0 ' + size + ' ' + size + '" role="img" aria-label="' + pct + '% ' + esc(label) + '">' +
            '<circle cx="' + c + '" cy="' + c + '" r="' + r + '" fill="none" style="stroke:rgb(var(--gm-n-900-rgb) / .08)" stroke-width="' + sw + '"/>' +
            // The arc is drawn at its final length; on first draw it turns into place
            // while it fades in (.bn-spin: transform + opacity only, 2026-12-15).
            '<circle class="bn-ring-val' + (first && !reduced ? ' bn-spin' : '') + '" cx="' + c + '" cy="' + c + '" r="' + r + '" fill="none" style="stroke:' + color + '" stroke-width="' + sw + '" stroke-linecap="round" transform="rotate(-90 ' + c + ' ' + c + ')" stroke-dasharray="' + circ + '" stroke-dashoffset="' + off + '"/>' +
            '<text x="' + c + '" y="' + (c + 1) + '" text-anchor="middle" font-size="' + Math.round(size * 0.173) + '" font-weight="800" style="fill:var(--gm-n-900)" font-family="Inter, sans-serif">' + pct + '%</text>' +
            '<text x="' + c + '" y="' + (c + size * 0.14) + '" text-anchor="middle" font-size="12" font-weight="500" style="fill:var(--gm-n-600)" font-family="Inter, sans-serif">' + esc(label) + '</text></svg>';
        el.dataset.drawn = '1';
    }

    /* ---------------- area / line ---------------- */
    function area(el) {
        var data = json(el, 'data-values', []).map(Number);
        var labels = json(el, 'data-labels', []);
        var unit = el.getAttribute('data-unit') || '';
        var color = el.getAttribute('data-color') || 'var(--gm-green)';
        var H = +el.getAttribute('data-h') || 90;
        if (!data.length || data.every(function (v) { return !v; })) { empty(el); return; }
        var W = Math.max(60, Math.floor(el.clientWidth || 300));
        var pad = 6;
        var max = Math.max.apply(null, data), min = Math.min.apply(null, data);
        var top = max * 1.1, bot = min * 0.8;
        if (top - bot < 1) { top = max + 1; bot = 0; }
        var n = data.length, step = n > 1 ? (W - pad * 2) / (n - 1) : 0;
        var pts = data.map(function (v, i) { return [pad + i * step, pad + (H - pad * 2) * (1 - (v - bot) / (top - bot))]; });
        var d = pts.map(function (p, i) { return (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1); }).join(' ');
        var gid = 'bng' + (++uid);
        var total = data.reduce(function (a, b) { return a + b; }, 0);
        var hi = data.indexOf(max);
        var summary = (el.getAttribute('data-title') || 'Chart') + ': ' + num(total) + ' ' + unit + ' in all; highest ' + num(max) + ' on ' + (labels[hi] || '') + '; latest ' + num(data[n - 1]) + '.';
        var last = pts[n - 1];
        var first = !el.dataset.drawn;
        el.innerHTML = '<svg width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="' + esc(summary) + '">' +
            '<defs><linearGradient id="' + gid + '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" style="stop-color:' + color + '" stop-opacity=".22"/><stop offset="1" style="stop-color:' + color + '" stop-opacity="0"/></linearGradient></defs>' +
            // First draw: line and fill rise together from the baseline (.bn-draw:
            // transform + opacity only, like the bars grow).
            '<g' + (first && !reduced ? ' class="bn-draw"' : '') + '>' +
            '<path d="' + d + ' L' + last[0].toFixed(1) + ' ' + H + ' L' + pts[0][0].toFixed(1) + ' ' + H + 'Z" fill="url(#' + gid + ')"/>' +
            '<path d="' + d + '" fill="none" style="stroke:' + color + '" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/></g>' +
            '<circle class="bn-area-dot" cx="' + last[0] + '" cy="' + last[1] + '" r="5" style="fill:var(--gm-white);stroke:' + color + '" stroke-width="3"/></svg>';
        el.dataset.drawn = '1';
        var svg = el.querySelector('svg'), dot = el.querySelector('.bn-area-dot');
        function at(clientX, clientY) {
            var r = svg.getBoundingClientRect();
            var i = Math.round((clientX - r.left - pad) / (step || 1));
            i = Math.max(0, Math.min(n - 1, i));
            dot.setAttribute('cx', pts[i][0]); dot.setAttribute('cy', pts[i][1]);
            tipFor = el;
            showTipAt(clientX, clientY, (labels[i] || '') + ': ' + num(data[i]) + (unit ? ' ' + unit : ''));
        }
        function reset() { dot.setAttribute('cx', last[0]); dot.setAttribute('cy', last[1]); if (tipFor === el) hideTip(); }
        svg.addEventListener('pointermove', function (e) { at(e.clientX, e.clientY); });
        svg.addEventListener('pointerdown', function (e) { if (e.pointerType !== 'mouse') { e.preventDefault(); at(e.clientX, e.clientY); } });
        svg.addEventListener('click', function (e) { if (e.pointerType && e.pointerType !== 'mouse') e.preventDefault(); });
        svg.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') reset(); });
    }

    /* ---------------- vertical bars ---------------- */
    function bars(el) {
        var vals = json(el, 'data-values', []).map(Number);
        var labels = json(el, 'data-labels', []);
        var names = json(el, 'data-names', labels);
        var unit = el.getAttribute('data-unit') || '';
        if (!vals.length || vals.every(function (v) { return !v; })) { empty(el); return; }
        var max = Math.max.apply(null, vals), hi = vals.indexOf(max);
        el.innerHTML = '<div class="bn-bars">' + vals.map(function (v, i) {
            var t = names[i] + ': ' + num(v) + (unit ? ' ' + unit : '');
            return '<div class="bn-bar' + (i === hi ? ' bn-hi' : '') + '" tabindex="0" role="img" aria-label="' + esc(t) + '" data-t="' + esc(t) + '" style="height:' + Math.max(3, v / max * 100) + '%;animation-delay:' + (0.1 + i * 0.07).toFixed(2) + 's"><span aria-hidden="true">' + num(v) + '</span></div>';
        }).join('') + '</div><div class="bn-blab" aria-hidden="true">' + labels.map(function (n, i) {
            return '<span title="' + esc(names[i]) + '">' + esc(n) + '</span>';
        }).join('') + '</div>';
    }

    /* ---------------- donut ---------------- */
    function donut(el) {
        var parts = json(el, 'data-parts', []).filter(function (p) { return +p[0] > 0; });
        var total = parts.reduce(function (a, p) { return a + (+p[0]); }, 0);
        if (!total) { empty(el); return; }
        var max = +el.getAttribute('data-size') || 130;
        var avail = el.clientWidth || max;
        var size = Math.min(max, Math.max(64, avail));
        var sw = Math.round(size * 0.123), r = size / 2 - sw / 2 - 4, c = 2 * Math.PI * r, acc = 0;
        var gap = parts.length > 1 ? 2 : 0;
        var segs = parts.map(function (p) {
            var len = c * (+p[0]) / total;
            var t = p[2] + ': ' + num(p[0]);
            var s = '<circle cx="' + size / 2 + '" cy="' + size / 2 + '" r="' + r + '" fill="none" stroke-width="' + sw + '" stroke-dasharray="' + Math.max(0.5, len - gap) + ' ' + c + '" stroke-dashoffset="' + (-acc) + '" transform="rotate(-90 ' + size / 2 + ' ' + size / 2 + ')" data-t="' + esc(t) + '" tabindex="0" role="img" aria-label="' + esc(t) + '" style="cursor:default;stroke:' + p[1] + '"/>';
            acc += len;
            return s;
        }).join('');
        var center = el.getAttribute('data-center');
        el.innerHTML = '<svg width="' + size + '" height="' + size + '" viewBox="0 0 ' + size + ' ' + size + '">' + segs +
            (center ? '<text x="' + size / 2 + '" y="' + (size / 2 + 6) + '" text-anchor="middle" font-size="' + Math.round(size * 0.15) + '" font-weight="800" style="fill:var(--gm-n-900)" font-family="Inter, sans-serif">' + esc(center) + '</text>' : '') + '</svg>';
    }

    /* ---------------- count-up ---------------- */
    function countUp(root) {
        root.querySelectorAll('[data-count]').forEach(function (el) {
            var to = +el.getAttribute('data-count');
            if (!isFinite(to)) return;
            if (reduced || to === 0) { el.textContent = num(to); return; }
            var t0 = performance.now();
            (function f(now) {
                var t = Math.min(1, (now - t0) / 900), v = Math.round(to * (1 - Math.pow(1 - t, 3)));
                el.textContent = num(v);
                if (t < 1) requestAnimationFrame(f);
            })(t0);
        });
    }

    /* ---------------- draw + redraw on resize ---------------- */
    var kinds = { 'bn-ring': ring, 'bn-area': area, 'bn-barchart': bars, 'bn-donut': donut };
    function drawOne(el) {
        for (var k in kinds) if (el.classList.contains(k)) { kinds[k](el); return; }
    }
    function drawAll(root) {
        var els = root.querySelectorAll('.bn-ring, .bn-area, .bn-barchart, .bn-donut');
        els.forEach(drawOne);
        if (window.ResizeObserver) {
            var widths = new WeakMap();
            var ro = new ResizeObserver(function (entries) {
                entries.forEach(function (en) {
                    var w = Math.round(en.contentRect.width);
                    if (widths.get(en.target) === w) return;
                    var firstSeen = !widths.has(en.target);
                    widths.set(en.target, w);
                    if (!firstSeen) drawOne(en.target);
                });
            });
            els.forEach(function (el) {
                // bars are percent-based; only width-sized charts need redrawing
                if (!el.classList.contains('bn-barchart')) ro.observe(el);
            });
        }
    }

    function start() {
        var root = document.querySelector('.bn-page');
        if (!root) return;
        drawAll(root);
        countUp(root);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
