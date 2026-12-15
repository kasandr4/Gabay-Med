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

  /* ---------- the liquid edge (drawn coming in from the RIGHT; mirrored for the left) ----------
     Transform-only since 2026-12-15 (CLAUDE.md: animate only transform and
     opacity). The edge used to be redrawn as an SVG path every frame. Its
     shape is a straight edge plus a bulge of fixed profile sin(pi*y) whose
     depth grows and shrinks (sin(pi*t)), so it is now two pieces:
       - .pt-panel, a flat block that slides (translateX), and
       - .pt-bulge, the fixed bulge shape on its leading edge, stretched by
         scaleX from 0 (flat) to 1 (16% of the screen deep).
     Same path, same timing as the approved design. */
  var N = 40, BULGE = 0.16;
  function profile(side) {           // side 1: bulge to the right of its edge, -1: to the left
    var d = side > 0 ? 'M0 0' : 'M16 0';
    for (var i = 1; i <= N; i++) {
      var y = i * 100 / N, x = 16 * Math.sin(Math.PI * y / 100);
      d += ' L' + (side > 0 ? x : 16 - x).toFixed(2) + ' ' + y.toFixed(2);
    }
    return d + (side > 0 ? ' L0 100Z' : ' L16 100Z');
  }

  var dirFor = function (label) { return label === 'Log in' ? 'right' : 'left'; };

  /* ---------- styles (this file works on any page, whatever its CSS) ---------- */
  var css =
    '#ptWipe{position:fixed;inset:0;z-index:2147483000;pointer-events:none;visibility:hidden}' +
    '#ptWipe.on{visibility:visible;pointer-events:auto}' +
    '#ptWipe{overflow:hidden}' +
    '#ptWipe .pt-flip{position:absolute;inset:0}' +
    '#ptWipe .pt-panel{position:absolute;top:0;bottom:0;left:0;background:var(--gm-primary);will-change:transform}' +
    '#ptWipe .pt-bulge{position:absolute;top:0;height:100%;display:block;overflow:visible;will-change:transform}' +
    '#ptWipe .pt-bulge path{fill:var(--gm-primary)}' +
    // cover: bulge ahead of the panel (to its left); uncover: trailing behind (to its right)
    '#ptWipe .pt-cover .pt-bulge{right:100%;margin-right:-1px;transform-origin:100% 50%}' +
    '#ptWipe .pt-uncover .pt-bulge{left:100%;margin-left:-1px;transform-origin:0 50%}' +
    '#ptWipe .pt-lbl{position:absolute;inset:0;display:grid;place-items:center;color:var(--gm-white);' +
    "font-family:'Fraunces',Georgia,serif;font-weight:500;font-size:34px;opacity:0;transition:opacity .3s;padding:0 20px;text-align:center}" +
    '#ptWipe.on .pt-lbl.show{opacity:1}' +
    // arriving: everything but the wipe is hidden until it is in place
    'html.pt-arriving body{visibility:hidden}' +
    'html.pt-arriving #ptWipe{visibility:visible}' +
    'html.pt-arriving{background:var(--gm-primary)}';
  var styleEl = document.createElement('style');
  styleEl.textContent = css;
  (document.head || root).appendChild(styleEl);

  var wipe, wflip, wpanel, wbulge, wpath, wlbl, W = 0, mode = '';
  function build() {
    if (wipe) return;
    wipe = document.createElement('div');
    wipe.id = 'ptWipe';
    wipe.setAttribute('aria-hidden', 'true');
    wipe.innerHTML = '<div class="pt-flip"><div class="pt-panel"><svg class="pt-bulge" viewBox="0 0 16 100" preserveAspectRatio="none"><path d=""/></svg></div></div><div class="pt-lbl"></div>';
    wflip = wipe.querySelector('.pt-flip');
    wpanel = wipe.querySelector('.pt-panel');
    wbulge = wipe.querySelector('.pt-bulge');
    wpath = wipe.querySelector('path');
    wlbl = wipe.querySelector('.pt-lbl');
    document.body.appendChild(wipe);
  }
  function setDir(dir) { wflip.style.transform = dir === 'left' ? 'scaleX(-1)' : ''; }

  // Place the edge for step t (already eased) of 'cover' or 'uncover'.
  function draw(m, t) {
    if (m !== mode) {
      mode = m;
      W = wipe.clientWidth || window.innerWidth;
      wflip.className = 'pt-flip pt-' + m;
      wpath.setAttribute('d', profile(m === 'cover' ? -1 : 1));   // built once per mode, never animated
      wpanel.style.width = Math.ceil(W * (m === 'cover' ? 1.3 : 1.4)) + 'px';
      wbulge.style.width = Math.ceil(W * BULGE) + 'px';
    }
    var A = Math.sin(Math.PI * t);
    // edge position as a share of the width (the old path's numbers / 100)
    var x = m === 'cover' ? (100 - 112 * t) / 100 * W : 112 * (1 - t) / 100 * W - W * 1.4;
    wpanel.style.transform = 'translate3d(' + x.toFixed(1) + 'px,0,0)';
    wbulge.style.transform = 'scaleX(' + A.toFixed(4) + ')';
  }
  function clear() {
    root.classList.remove('pt-arriving');
    if (!wipe) return;
    wipe.classList.remove('on');
    wlbl.classList.remove('show');
    mode = '';
    wpanel.style.transform = 'translate3d(-200vw,0,0)';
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
    draw('cover', 1);
    wipe.classList.add('on');
    wlbl.classList.add('show');
    root.classList.remove('pt-arriving');
    var wait = Math.max(0, HOLD_MS - (Date.now() - arriving.at));
    setTimeout(function () {
      wlbl.classList.remove('show');
      tween(UNCOVER_MS, function (t) { draw('uncover', t); }).then(clear);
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
    draw('cover', 0);
    wipe.classList.add('on');
    tween(COVER_MS, function (t) { draw('cover', t); }).then(function () {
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
