/* assets/js/page-transitions.js
 * The curved side wipe between the public pages (2026-12-14, approved design
 * docs/landing-draft). Replaces the old 280 ms fade.
 *
 *   - Only links with data-wipe="Label" use it. "Log in" comes in from the
 *     RIGHT; Create account / Get started / Register from the LEFT. A link
 *     can set the side itself with data-wipe-dir="left|right" (Back to home
 *     goes the other way). Every other link opens normally, with no fade.
 *   - Timings: 1100 ms cover, 970 ms with the label on screen, 1100 ms
 *     uncover. The cover runs on this page; the label and direction go into
 *     sessionStorage ("gm-wipe"), so the next page STARTS covered and
 *     uncovers itself.
 *   - Forms are never touched: a POST is never delayed.
 *   - Ctrl / Shift / Alt / Cmd-click, middle-click and target="_blank" open
 *     normally.
 *   - prefers-reduced-motion: no wipe; the link opens at once.
 *
 * Load it in the <head> (without defer) on pages a wipe can arrive at, so
 * the page is covered before it is painted. It is also safe at the end of
 * the <body>.
 */
(function () {
  'use strict';

  var KEY = 'gm-wipe';
  var COVER_MS = 1100, HOLD_MS = 970, UNCOVER_MS = 1100;
  var root = document.documentElement;

  var reduced = function () {
    return !!(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
  };
  var ease = function (t) { return t < .5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2; };
  function tween(ms, fn) {
    return new Promise(function (r) {
      var t0 = performance.now();
      (function f(n) {
        var t = Math.min(1, Math.max(0, (n - t0) / ms));
        fn(ease(t));
        if (t < 1) requestAnimationFrame(f); else r();
      })(t0);
    });
  }
  var store = {
    get: function () { try { return sessionStorage.getItem(KEY); } catch (e) { return null; } },
    set: function (v) { try { sessionStorage.setItem(KEY, v); } catch (e) { /* private mode: no wipe on arrival */ } },
    del: function () { try { sessionStorage.removeItem(KEY); } catch (e) { } }
  };

  /* ---------- the liquid edge (drawn coming in from the RIGHT; mirrored for the left) ---------- */
  var N = 40;
  function edgePts(x, t, sag) {
    var A = Math.sin(Math.PI * t), pts = [];
    for (var i = 0; i <= N; i++) {
      var y = i * 100 / N, u = y / 100;
      pts.push([x + sag * Math.sin(Math.PI * u) * 16 * A, y]);
    }
    return pts;
  }
  function curveThrough(p) {
    var d = ' L' + p[0][0].toFixed(2) + ' 0';
    for (var i = 1; i < p.length - 1; i++) {
      var x = p[i][0], y = p[i][1], nx = p[i + 1][0], ny = p[i + 1][1];
      d += ' Q' + x.toFixed(2) + ' ' + y.toFixed(2) + ' ' + ((x + nx) / 2).toFixed(2) + ' ' + ((y + ny) / 2).toFixed(2);
    }
    var l = p[p.length - 1];
    return d + ' L' + l[0].toFixed(2) + ' 100';
  }
  // cover: a curved edge sweeps in, bulging forward in the middle, until the screen is full
  var coverPath = function (t) { return 'M120 0' + curveThrough(edgePts(100 - 112 * t, t, -1)) + ' L120 100Z'; };
  // uncover: the trailing edge keeps sweeping the same way, sagging behind in the middle
  var uncoverPath = function (t) { return 'M-20 0' + curveThrough(edgePts(112 * (1 - t), t, 1)) + ' L-20 100Z'; };
  var dirFor = function (label) { return label === 'Log in' ? 'right' : 'left'; };

  /* ---------- styles (this file works on any page, whatever its CSS) ---------- */
  var css =
    '#ptWipe{position:fixed;inset:0;z-index:2147483000;pointer-events:none;visibility:hidden}' +
    '#ptWipe.on{visibility:visible;pointer-events:auto}' +
    '#ptWipe svg{width:100%;height:100%;display:block}' +
    '#ptWipe path{fill:#0B8FAC}' +
    '#ptWipe .pt-lbl{position:absolute;inset:0;display:grid;place-items:center;color:#fff;' +
    "font-family:'Fraunces',Georgia,serif;font-weight:500;font-size:34px;opacity:0;transition:opacity .3s;padding:0 20px;text-align:center}" +
    '#ptWipe.on .pt-lbl.show{opacity:1}' +
    // arriving: everything but the wipe is hidden until it is in place
    'html.pt-arriving body{visibility:hidden}' +
    'html.pt-arriving #ptWipe{visibility:visible}' +
    'html.pt-arriving{background:#0B8FAC}';
  var styleEl = document.createElement('style');
  styleEl.textContent = css;
  (document.head || root).appendChild(styleEl);

  var wipe, wsvg, wpath, wlbl;
  function build() {
    if (wipe) return;
    wipe = document.createElement('div');
    wipe.id = 'ptWipe';
    wipe.setAttribute('aria-hidden', 'true');
    wipe.innerHTML = '<svg viewBox="0 0 100 100" preserveAspectRatio="none"><path d=""/></svg><div class="pt-lbl"></div>';
    wsvg = wipe.querySelector('svg');
    wpath = wipe.querySelector('path');
    wlbl = wipe.querySelector('.pt-lbl');
    document.body.appendChild(wipe);
  }
  function setDir(dir) { wsvg.style.transform = dir === 'left' ? 'scaleX(-1)' : ''; }
  function clear() {
    root.classList.remove('pt-arriving');
    if (!wipe) return;
    wipe.classList.remove('on');
    wlbl.classList.remove('show');
    wpath.setAttribute('d', '');
  }

  /* ---------- arriving: start covered, then uncover ---------- */
  var arriving = null;
  var raw = store.get();
  if (raw) {
    store.del();
    try { arriving = JSON.parse(raw); } catch (e) { arriving = null; }
    // only a wipe that has just happened (not one from a tab left open)
    if (!arriving || typeof arriving.at !== 'number' || Date.now() - arriving.at > 8000 || reduced()) arriving = null;
  }
  if (arriving) {
    root.classList.add('pt-arriving');
    // whatever happens, never leave the page hidden
    setTimeout(clear, HOLD_MS + UNCOVER_MS + 2500);
  }

  function onReady() {
    // Older pages (auth.css / style.css) start with body opacity 0 for the
    // old fade: show them at once.
    document.body.classList.add('pt-visible');

    if (!arriving) return;
    build();
    setDir(arriving.dir === 'left' ? 'left' : 'right');
    wlbl.textContent = String(arriving.label || '').slice(0, 40);
    wpath.setAttribute('d', coverPath(1));
    wipe.classList.add('on');
    wlbl.classList.add('show');
    root.classList.remove('pt-arriving');
    var wait = Math.max(0, HOLD_MS - (Date.now() - arriving.at));
    setTimeout(function () {
      wlbl.classList.remove('show');
      tween(UNCOVER_MS, function (t) { wpath.setAttribute('d', uncoverPath(t)); }).then(clear);
    }, wait);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', onReady);
  else onReady();

  /* ---------- leaving: cover, then open the page ---------- */
  var busy = false;
  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0) return;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target.closest ? e.target.closest('a[data-wipe]') : null;
    if (!a || !a.href) return;
    if (a.target && a.target !== '_self') return;
    if (a.hasAttribute('download')) return;
    var url;
    try { url = new URL(a.href, location.href); } catch (err) { return; }
    if (url.origin !== location.origin) return;
    if (reduced()) return; // open at once

    e.preventDefault();
    if (busy) return;
    busy = true;
    var label = a.getAttribute('data-wipe') || 'GabayMed';
    var dir = a.getAttribute('data-wipe-dir') || dirFor(label);
    build();
    setDir(dir);
    wlbl.textContent = label;
    wipe.classList.add('on');
    tween(COVER_MS, function (t) { wpath.setAttribute('d', coverPath(t)); }).then(function () {
      wlbl.classList.add('show');
      store.set(JSON.stringify({ label: label, dir: dir, at: Date.now() }));
      location.href = url.href;
    });
  });

  // Back button after a wipe (page restored from the back/forward cache):
  // take the cover away instead of leaving the page stuck behind it.
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) {
      busy = false;
      store.del();
      clear();
      if (document.body) document.body.classList.add('pt-visible');
    }
  });
})();
