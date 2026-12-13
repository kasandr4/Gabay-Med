/* assets/js/id-card-viewer.js
   Front desk - ID Verification (2026-12-12, staff/id-verification.php).
   Shows an uploaded document AS A CARD (markup from $cardViewer in the page):

     .idc                 one viewer  [data-kind] [data-single] [data-noback]
                          [data-ratio] [data-maxh] [data-maxw]
       .idc-card          the card (focusable, role=button)
         .idc-face.idc-front / .idc-back   [data-side] [data-pdf]
           .idc-pan > img|iframe           zoom / pan / rotate happen here
           .idc-shine, .idc-tag
       [data-act=flip|zoom|out|in|rotate], .idc-zl, .idc-hint, [data-open]

   FLIP   click / Enter / Space / "Flip" button -> rotateY 180 (0.6 s; instant
          with prefers-reduced-motion). Not for a one-page document (MDR).
   TILT   mouse only: up to ~8 degrees toward the cursor with a soft shine,
          flat again on leave. Always on (2026-12-12: no on/off button). No tilt
          on touch screens, while zoomed, or with reduced motion.
   ZOOM   turns the tilt off; 1-4x by wheel, +/- buttons or keys, pinch; drag
          (mouse or finger) to move, kept inside the image edges. Off = 100%.
   ROTATE 90 degree steps for sideways photos (both sides; the card turns
          portrait / landscape with it).
   COMPARE  any button with [data-compare] opens one shared pop-up with two
          pictures side by side at the same height (data-a-src / -a-cap /
          -b-src / -b-cap / -title / -hint). Closes with the X, the
          background or Escape; focus stays inside and goes back to the button.
   Images keep their protected URLs (staff/id-file.php, patient-photo.php).
   Plain JS, no library. */
(function () {
    'use strict';

    var mqReduce = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
    var mqHover = window.matchMedia ? window.matchMedia('(hover: hover) and (pointer: fine)') : null;
    var reduced = function () { return !!(mqReduce && mqReduce.matches); };
    var canHover = function () { return !mqHover || mqHover.matches; };
    var MIN = 1, MAX = 4;

    function Viewer(root) {
        var s = {
            flipped: false, zoomMode: false, zoom: 1, pan: { x: 0, y: 0 }, rot: 0, rx: 0, ry: 0,
            ptrs: new Map(), drag: null, pinch: null
        };
        var card = root.querySelector('.idc-card');
        var scene = root.querySelector('.idc-scene');
        var faces = Array.prototype.slice.call(root.querySelectorAll('.idc-face'));
        var single = root.hasAttribute('data-single');
        var noBack = root.hasAttribute('data-noback');
        var kind = root.getAttribute('data-kind') || 'Document';
        var maxH = +root.getAttribute('data-maxh') || 440;
        var maxW = +root.getAttribute('data-maxw') || 620;
        var ratio = +root.getAttribute('data-ratio') || 1.586;
        var zl = root.querySelector('.idc-zl');
        var hint = root.querySelector('.idc-hint');
        var open = root.querySelector('[data-open]');
        var btn = {};
        root.querySelectorAll('[data-act]').forEach(function (b) { btn[b.getAttribute('data-act')] = b; });
        if (!card) return;

        var face = function () { return faces[s.flipped && faces[1] ? 1 : 0]; };
        var isPdf = function () { return face().hasAttribute('data-pdf'); };
        var hasMedia = function () { return !!face().querySelector('.idc-pan'); };
        var tiltActive = function () { return !s.zoomMode && !reduced() && canHover() && !isPdf(); };

        // Card shape from the front image (turned with Rotate).
        function layout() {
            var dr = s.rot % 180 ? 1 / ratio : ratio;
            card.style.aspectRatio = String(dr);
            scene.style.width = 'min(100%, ' + Math.round(Math.min(maxW, maxH * dr)) + 'px)';
        }
        var frontImg = root.querySelector('.idc-front img');
        if (frontImg) {
            var setRatio = function () {
                if (frontImg.naturalWidth && frontImg.naturalHeight) {
                    ratio = frontImg.naturalWidth / frontImg.naturalHeight;
                    layout();
                    clamp();
                    apply();
                }
            };
            if (frontImg.complete) setRatio();
            frontImg.addEventListener('load', setRatio);
        }

        function clamp() {
            var w = card.clientWidth, h = card.clientHeight;
            s.pan.x = Math.min(0, Math.max(w - w * s.zoom, s.pan.x));
            s.pan.y = Math.min(0, Math.max(h - h * s.zoom, s.pan.y));
        }
        function center() {
            var w = card.clientWidth, h = card.clientHeight;
            s.pan = { x: (w - w * s.zoom) / 2, y: (h - h * s.zoom) / 2 };
        }

        // 2026-12-12 (second fix): NO backface-visibility tricks any more.
        // With hardware acceleration Chromium/Opera drew the images on their
        // own layers and ignored backface-visibility: first the front showed
        // through mirrored, then the back came out blank. Now both sides face
        // the viewer and only the current one is visible; the flip turns the
        // card to edge-on (90 deg), swaps the side, and turns it back.
        function showFaces() {
            if (faces.length < 2) return;
            faces[0].style.visibility = s.flipped ? 'hidden' : 'visible';
            faces[1].style.visibility = s.flipped ? 'visible' : 'hidden';
        }
        var flipping = false, HALF = 300;

        function apply() {
            var w = card.clientWidth, h = card.clientHeight, sideways = s.rot % 180 !== 0;
            if (!flipping) card.style.transform = 'rotateX(' + s.rx + 'deg) rotateY(' + s.ry + 'deg)';
            showFaces();
            faces.forEach(function (f) {
                var pan = f.querySelector('.idc-pan');
                if (!pan) return;
                var m = pan.firstElementChild;
                if (f.hasAttribute('data-pdf')) return; // the PDF scrolls on its own
                pan.style.transform = 'translate(' + s.pan.x + 'px,' + s.pan.y + 'px) scale(' + s.zoom + ')';
                m.style.width = (sideways ? h : w) + 'px';
                m.style.height = (sideways ? w : h) + 'px';
                m.style.left = (sideways ? (w - h) / 2 : 0) + 'px';
                m.style.top = (sideways ? (h - w) / 2 : 0) + 'px';
                m.style.transform = 'rotate(' + s.rot + 'deg)';
            });
            var sideName = s.flipped ? 'back' : 'front';
            if (single) {
                card.setAttribute('aria-label', kind + '. Use Zoom to read the details.');
            } else {
                card.setAttribute('aria-label', kind + ', ' + sideName + (s.flipped && noBack ? ' (no back uploaded)' : '') + '. Press Enter to flip.');
            }
            if (btn.flip) btn.flip.textContent = s.flipped ? '↻ Flip to front' : '↻ Flip to back';
            if (zl) zl.textContent = Math.round(s.zoom * 100) + '%';
            var still = isPdf() || !hasMedia();
            if (btn.zoom) btn.zoom.disabled = still;
            if (btn.rotate) btn.rotate.disabled = still;
            if (btn.out) btn.out.disabled = s.zoom <= MIN;
            if (btn['in']) btn['in'].disabled = s.zoom >= MAX;
            if (open && face().getAttribute('data-side') && hasMedia()) {
                open.href = open.href.replace(/side=\w+/, 'side=' + face().getAttribute('data-side'));
            }
            setHint();
        }

        function setHint() {
            if (!hint) return;
            var t;
            if (s.zoomMode) {
                t = 'Drag to move around; scroll, pinch or ＋/− to zoom. Tilt is off while zoomed.';
            } else if (single) {
                t = 'Use Zoom to read the details, Rotate for a sideways photo.';
            } else if (noBack) {
                t = (tiltActive() ? 'Tilt follows the mouse. ' : '') + 'Only the front was uploaded. Use Zoom to read the details.';
            } else {
                t = (tiltActive() ? 'Tilt follows the mouse. ' : '') +
                    (canHover() ? 'Click' : 'Tap') + ' the card or press Flip to see the ' + (s.flipped ? 'front' : 'back') + '. ' +
                    (tiltActive() ? 'Zoom turns the tilt off so the text stays straight.' : 'Use Zoom to read the details.');
            }
            hint.textContent = t;
        }

        function flat() {
            s.rx = s.ry = 0;
            card.classList.remove('tilting');
        }

        function flip() {
            if (single || flipping) return;
            flat();
            var dir = s.flipped ? -1 : 1;
            var swap = function () {
                s.flipped = !s.flipped;
                if (isPdf() && s.zoomMode) setZoom(false);
                else if (s.zoomMode) center();
            };
            if (reduced()) { swap(); apply(); return; }
            flipping = true;
            // first half: turn to edge-on
            card.style.transition = 'transform ' + HALF + 'ms cubic-bezier(.4,0,1,1)';
            card.style.transform = 'rotateY(' + (90 * dir) + 'deg)';
            setTimeout(function () {
                swap();
                apply(); // shows the other side (card stays edge-on: flipping)
                // second half: from the other edge back to flat
                card.style.transition = 'none';
                card.style.transform = 'rotateY(' + (-90 * dir) + 'deg)';
                void card.offsetWidth; // apply the jump before animating
                card.style.transition = 'transform ' + HALF + 'ms cubic-bezier(0,0,.2,1)';
                card.style.transform = 'rotateX(0deg) rotateY(0deg)';
                setTimeout(function () {
                    flipping = false;
                    card.style.transition = '';
                    apply();
                }, HALF);
            }, HALF);
        }

        function setZoom(on) {
            s.zoomMode = on;
            root.classList.toggle('idc-zooming', on);
            if (btn.zoom) {
                btn.zoom.setAttribute('aria-pressed', String(on));
                btn.zoom.classList.toggle('on', on);
            }
            ['out', 'in'].forEach(function (k) { if (btn[k]) btn[k].hidden = !on; });
            if (zl) zl.hidden = !on;
            flat();
            if (on) {
                s.zoom = 2;
                center();
            } else {
                s.zoom = 1;
                s.pan = { x: 0, y: 0 };
            }
            apply();
        }

        function zoomTo(nz, cx, cy) {
            var w = card.clientWidth, h = card.clientHeight;
            cx = cx == null ? w / 2 : cx;
            cy = cy == null ? h / 2 : cy;
            nz = Math.min(MAX, Math.max(MIN, nz));
            s.pan.x = cx - (cx - s.pan.x) * nz / s.zoom;
            s.pan.y = cy - (cy - s.pan.y) * nz / s.zoom;
            s.zoom = nz;
            clamp();
            apply();
        }

        // --- events
        card.addEventListener('click', function () {
            if (!s.zoomMode) flip();
        });
        card.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                flip();
                return;
            }
            if (!s.zoomMode) return;
            var step = 40;
            var moves = { ArrowLeft: [step, 0], ArrowRight: [-step, 0], ArrowUp: [0, step], ArrowDown: [0, -step] };
            if (moves[e.key]) {
                e.preventDefault();
                s.pan.x += moves[e.key][0];
                s.pan.y += moves[e.key][1];
                clamp();
                apply();
            } else if (e.key === '+' || e.key === '=') {
                e.preventDefault();
                zoomTo(s.zoom + 0.5);
            } else if (e.key === '-' || e.key === '_') {
                e.preventDefault();
                zoomTo(s.zoom - 0.5);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                setZoom(false);
            }
        });
        card.addEventListener('wheel', function (e) {
            if (!s.zoomMode) return;
            e.preventDefault();
            var r = card.getBoundingClientRect();
            zoomTo(s.zoom + (e.deltaY < 0 ? 0.25 : -0.25), e.clientX - r.left, e.clientY - r.top);
        }, { passive: false });

        function startGesture() {
            var p = Array.from(s.ptrs.values());
            s.drag = s.pinch = null;
            if (p.length === 1) {
                s.drag = { x: p[0].x - s.pan.x, y: p[0].y - s.pan.y };
            } else if (p.length >= 2) {
                s.pinch = { d: Math.hypot(p[0].x - p[1].x, p[0].y - p[1].y) || 1, z: s.zoom };
            }
            card.classList.toggle('grabbing', p.length > 0);
        }
        card.addEventListener('pointerdown', function (e) {
            if (!s.zoomMode || e.button > 0) return;
            try { card.setPointerCapture(e.pointerId); } catch (x) { /* ignore */ }
            s.ptrs.set(e.pointerId, { x: e.clientX, y: e.clientY });
            startGesture();
            e.preventDefault();
        });
        card.addEventListener('pointermove', function (e) {
            if (s.ptrs.has(e.pointerId)) {
                s.ptrs.set(e.pointerId, { x: e.clientX, y: e.clientY });
                var p = Array.from(s.ptrs.values());
                if (s.pinch && p.length >= 2) {
                    var r = card.getBoundingClientRect();
                    var d = Math.hypot(p[0].x - p[1].x, p[0].y - p[1].y) || 1;
                    zoomTo(s.pinch.z * d / s.pinch.d, (p[0].x + p[1].x) / 2 - r.left, (p[0].y + p[1].y) / 2 - r.top);
                } else if (s.drag) {
                    s.pan.x = e.clientX - s.drag.x;
                    s.pan.y = e.clientY - s.drag.y;
                    clamp();
                    apply();
                }
                return;
            }
            if (e.pointerType !== 'mouse' || !tiltActive() || flipping) return;
            var b = card.getBoundingClientRect();
            var px = (e.clientX - b.left) / b.width, py = (e.clientY - b.top) / b.height;
            px = Math.min(1, Math.max(0, px));
            py = Math.min(1, Math.max(0, py));
            s.ry = (px - 0.5) * 16;
            s.rx = (0.5 - py) * 16;
            card.classList.add('tilting');
            faces.forEach(function (f) {
                var sh = f.querySelector('.idc-shine');
                if (!sh) return;
                sh.style.setProperty('--sx', px * 100 + '%');
                sh.style.setProperty('--sy', py * 100 + '%');
            });
            apply();
        });
        var endPtr = function (e) {
            if (!s.ptrs.has(e.pointerId)) return;
            s.ptrs.delete(e.pointerId);
            startGesture();
        };
        card.addEventListener('pointerup', endPtr);
        card.addEventListener('pointercancel', endPtr);
        card.addEventListener('pointerleave', function (e) {
            if (e.pointerType === 'mouse' && !s.zoomMode) {
                flat();
                apply();
            }
        });

        if (btn.flip) btn.flip.addEventListener('click', flip);
        if (btn.zoom) btn.zoom.addEventListener('click', function () { setZoom(!s.zoomMode); });
        if (btn.out) btn.out.addEventListener('click', function () { zoomTo(s.zoom - 0.5); });
        if (btn['in']) btn['in'].addEventListener('click', function () { zoomTo(s.zoom + 0.5); });
        if (btn.rotate) btn.rotate.addEventListener('click', function () {
            s.rot = (s.rot + 90) % 360;
            layout();
            if (s.zoomMode) clamp();
            apply();
        });
        var onMq = function () { flat(); apply(); };
        [mqReduce, mqHover].forEach(function (mq) {
            if (!mq) return;
            if (mq.addEventListener) mq.addEventListener('change', onMq);
            else if (mq.addListener) mq.addListener(onMq);
        });
        if (window.ResizeObserver) {
            new ResizeObserver(function () { clamp(); apply(); }).observe(card);
        } else {
            window.addEventListener('resize', function () { clamp(); apply(); });
        }

        layout();
        apply();
        return { root: root, state: s, flip: flip, setZoom: setZoom, zoomTo: zoomTo };
    }

    // --- Compare pop-up (one per page)
    var cmp = null, cmpFrom = null;

    function buildCompare() {
        cmp = document.createElement('div');
        cmp.className = 'idc-cmp';
        cmp.hidden = true;
        cmp.innerHTML =
            '<div class="idc-cmp-in" role="dialog" aria-modal="true" aria-labelledby="idcCmpTitle">' +
            '<div class="idc-cmp-head"><h4 id="idcCmpTitle"></h4>' +
            '<button type="button" class="idc-x" aria-label="Close the comparison">✕</button></div>' +
            '<div class="idc-cmp-row">' +
            '<figure><div class="idc-cmp-ph"><img alt="" draggable="false"></div><figcaption></figcaption></figure>' +
            '<figure><div class="idc-cmp-ph"><img alt="" draggable="false"></div><figcaption></figcaption></figure>' +
            '</div><p class="idc-cmp-hint"></p></div>';
        document.body.appendChild(cmp);
        cmp.addEventListener('click', function (e) {
            if (e.target === cmp) closeCompare();
        });
        cmp.querySelector('.idc-x').addEventListener('click', closeCompare);
        cmp.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                closeCompare();
            } else if (e.key === 'Tab') {
                // Keep focus inside the pop-up.
                var f = Array.prototype.slice.call(cmp.querySelectorAll('button, [href], [tabindex]:not([tabindex="-1"])'));
                var i = f.indexOf(document.activeElement);
                e.preventDefault();
                f[(i + (e.shiftKey ? -1 : 1) + f.length) % f.length].focus();
            }
        });
    }

    function openCompare(b) {
        if (!cmp) buildCompare();
        cmpFrom = b;
        var g = function (k) { return b.getAttribute('data-' + k) || ''; };
        cmp.querySelector('h4').textContent = g('title') || 'Compare';
        var imgs = cmp.querySelectorAll('img'), caps = cmp.querySelectorAll('figcaption');
        [['a', 0], ['b', 1]].forEach(function (p) {
            imgs[p[1]].src = g(p[0] + '-src');
            imgs[p[1]].alt = g(p[0] + '-cap');
            caps[p[1]].textContent = g(p[0] + '-cap');
        });
        var h = cmp.querySelector('.idc-cmp-hint');
        h.textContent = g('hint');
        h.hidden = !g('hint');
        cmp.hidden = false;
        document.documentElement.classList.add('idc-cmp-open');
        cmp.querySelector('.idc-x').focus();
    }

    function closeCompare() {
        if (!cmp || cmp.hidden) return;
        cmp.hidden = true;
        document.documentElement.classList.remove('idc-cmp-open');
        if (cmpFrom) cmpFrom.focus();
        cmpFrom = null;
    }

    var viewers = [];
    function init(scope) {
        (scope || document).querySelectorAll('.idc').forEach(function (el) {
            if (el.__idc) return;
            el.__idc = Viewer(el);
            viewers.push(el.__idc);
        });
        (scope || document).querySelectorAll('[data-compare]').forEach(function (b) {
            if (b.__idcCmp) return;
            b.__idcCmp = true;
            b.addEventListener('click', function () { openCompare(b); });
        });
    }

    window.IdCardViewer = { init: init, viewers: viewers, openCompare: openCompare, closeCompare: closeCompare };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { init(); });
    else init();
})();
