/*
 * assets/js/label-ocr.js
 * Read a medicine box's label with the camera (2026-12-08) - an optional
 * helper for the Storage Inspector. Nothing is added by itself: the text
 * read only SUGGESTS values for the inspector to check and confirm.
 *
 * OCR is Tesseract.js (English), kept LOCALLY in assets/js/vendor/tesseract/
 * (tesseract.min.js, worker.min.js, the WebAssembly core with and without
 * SIMD, eng.traineddata.gz) so it works with no internet, like
 * html5-qrcode. It is loaded the first time the button is used; the
 * language file is then kept in the browser (IndexedDB) for next time.
 *
 *   LabelOCR.open({ onText(text, info), onCancel(), title, tip, orType, mode })
 *       Camera dialog (same look as the expiry-scan.js camera) with Capture
 *       and "Upload a photo", then "Reading the label..." with a progress bar.
 *       mode 'expiry' (2026-12-10, "Read expiry from label"): after the
 *       photo the inspector drags a box around the Lot / Mfd / Exp lines
 *       ("Mark the label", the last box is remembered) or taps "Use whole
 *       photo"; that part is cleaned up for dot-matrix print and read
 *       several ways (see readBest), and the best reading is returned.
 *       info = { result: LabelOCR.expiry(text), cropped: true|false }.
 *   LabelOCR.suggest(text, { names: [catalog names], forms: [Form options] })
 *       -> { strength, generic, genericFromCatalog, form }
 *   LabelOCR.read(canvas)  -> Promise of the text, no dialog (2026-12-09: the
 *       automatic read after a camera scan of a plain retail barcode; read
 *       the 'expiry' way since 2026-12-10)
 *   LabelOCR.expiry(text [, { today: Date }])  (2026-12-09, rewritten 2026-12-10)
 *       -> { month (0-11) | null, year | null, lot | null, dateText, low,
 *            expiry: { month, year, text, low, why } | null,
 *            mfd:    { month, year, text, low } | null   (never the expiry),
 *            lotInfo: { value, ambiguous: [char indexes], alt } | null,
 *            rejected: [{ month, year, text, why }], score }
 *       Keywords are matched allowing OCR slips (&XP.DATE, EKP, L0T,
 *       Datemid); dates as MM YYYY, MM/YYYY, MM/YY, MMYYYY, YYYY-MM,
 *       MON YYYY, DD MM YYYY, DD-MON-YYYY. Only suggestions.
 */
(function () {
    'use strict';

    const esc = function (s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); };

    // Folder of the vendor files, next to this script.
    const BASE = (function () {
        const s = typeof document !== 'undefined' ? document.currentScript : null;
        try { return new URL('vendor/tesseract/', s ? s.src : window.location.href).href; } catch (e) { return 'vendor/tesseract/'; }
    })();

    // ---- Tesseract (loaded on first use) ----------------------------------
    function simdSupported() {
        try {
            return WebAssembly.validate(new Uint8Array([0, 97, 115, 109, 1, 0, 0, 0, 1, 5, 1, 96, 0, 1, 123, 3, 2, 1, 0, 10, 10, 1, 8, 0, 65, 0, 253, 15, 253, 98, 11]));
        } catch (e) { return false; }
    }
    let libP = null;
    function loadLib() {
        if (window.Tesseract) return Promise.resolve();
        if (!libP) {
            libP = new Promise(function (ok, fail) {
                const s = document.createElement('script');
                s.src = BASE + 'tesseract.min.js';
                s.onload = function () { ok(); };
                s.onerror = function () { libP = null; fail(new Error('The label reader did not load (assets/js/vendor/tesseract/tesseract.min.js).')); };
                document.head.appendChild(s);
            });
        }
        return libP;
    }
    let workerP = null;
    let onProgress = null;
    let psmNow = '3'; // Tesseract's default page layout
    function getWorker() {
        if (!workerP) {
            psmNow = '3';
            workerP = loadLib().then(function () {
                return window.Tesseract.createWorker('eng', 1, {
                    workerPath: BASE + 'worker.min.js',
                    corePath: BASE + (simdSupported() ? 'tesseract-core-simd-lstm.wasm.js' : 'tesseract-core-lstm.wasm.js'),
                    langPath: BASE.replace(/\/$/, ''),
                    logger: function (m) { if (onProgress) onProgress(m); },
                    errorHandler: function () {}
                });
            });
            workerP.catch(function () { workerP = null; });
        }
        return workerP;
    }

    // One reading. psm: '3' automatic layout, '6' one block of text,
    // '11' scattered text (labels with gaps between the lines).
    async function recognize(canvas, progress, psm) {
        onProgress = progress;
        try {
            const worker = await getWorker();
            psm = psm || '3';
            if (psm !== psmNow) {
                await worker.setParameters({ tessedit_pageseg_mode: psm });
                psmNow = psm;
            }
            const res = await worker.recognize(canvas);
            return { text: (res && res.data && res.data.text) || '', conf: (res && res.data && res.data.confidence) || 0 };
        } finally {
            onProgress = null;
        }
    }

    // Readings run one after another on the one local Tesseract worker
    // (which works off the main thread, so the page goes on meanwhile).
    let queue = Promise.resolve();
    function enqueue(fn) {
        const p = queue.then(fn);
        queue = p.catch(function () {});
        return p;
    }

    // ---- Image prep -------------------------------------------------------
    function sizeOf(src) {
        return { w: src.videoWidth || src.naturalWidth || src.width, h: src.videoHeight || src.naturalHeight || src.height };
    }
    function canvasOf(w, h) {
        const c = document.createElement('canvas');
        c.width = w;
        c.height = h;
        return c;
    }

    // For "Read label with camera" (name / strength): grey, sized for OCR:
    // longest side 2000px, small photos doubled.
    function prepare(src) {
        const s = sizeOf(src);
        let k = Math.min(1, 2000 / Math.max(s.w, s.h));
        if (Math.max(s.w, s.h) < 1000) k = 2;
        const c = canvasOf(Math.round(s.w * k), Math.round(s.h * k));
        const x = c.getContext('2d', { willReadFrequently: true });
        x.drawImage(src, 0, 0, c.width, c.height);
        const img = x.getImageData(0, 0, c.width, c.height), d = img.data;
        let lo = 255, hi = 0;
        for (let i = 0; i < d.length; i += 4) {
            const g = (d[i] * 299 + d[i + 1] * 587 + d[i + 2] * 114) / 1000;
            d[i] = g;
            if (g < lo) lo = g;
            if (g > hi) hi = g;
        }
        const span = Math.max(1, hi - lo);
        for (let i = 0; i < d.length; i += 4) {
            const v = (d[i] - lo) * 255 / span; // stretch the contrast
            d[i] = d[i + 1] = d[i + 2] = v;
        }
        x.putImageData(img, 0, 0);
        return c;
    }

    // For the expiry (2026-12-10). Step 1, at once (the camera frame may be
    // reused): the marked part (or the whole frame) in grey, the contrast
    // stretched between the darkest and lightest 1% (auto-contrast).
    // crop: { x, y, w, h } in the source's pixels, or null.
    function grayOf(src, crop) {
        const s = sizeOf(src);
        let r = { x: 0, y: 0, w: s.w, h: s.h };
        if (crop) {
            const x0 = Math.max(0, Math.min(s.w - 1, Math.round(crop.x))), y0 = Math.max(0, Math.min(s.h - 1, Math.round(crop.y)));
            r = { x: x0, y: y0, w: Math.max(1, Math.min(s.w - x0, Math.round(crop.w))), h: Math.max(1, Math.min(s.h - y0, Math.round(crop.h))) };
        }
        const k0 = Math.min(1, Math.sqrt(4e6 / (r.w * r.h))); // a 12 MP photo is shrunk first
        const w = Math.max(1, Math.round(r.w * k0)), h = Math.max(1, Math.round(r.h * k0));
        const c = canvasOf(w, h);
        const x = c.getContext('2d', { willReadFrequently: true });
        x.drawImage(src, r.x, r.y, r.w, r.h, 0, 0, w, h);
        const d = x.getImageData(0, 0, w, h).data;
        const g = new Float32Array(w * h), hist = new Uint32Array(256);
        for (let p = 0, i = 0; p < g.length; p++, i += 4) {
            const v = (d[i] * 299 + d[i + 1] * 587 + d[i + 2] * 114) / 1000;
            g[p] = v;
            hist[v | 0]++;
        }
        const at = function (frac) {
            const want = g.length * frac;
            let n = 0;
            for (let v = 0; v < 256; v++) { n += hist[v]; if (n >= want) return v; }
            return 255;
        };
        const lo = at(0.01), hi = at(0.99), span = Math.max(1, hi - lo);
        for (let p = 0; p < g.length; p++) g[p] = Math.max(0, Math.min(255, (g[p] - lo) * 255 / span));
        return { g: g, w: w, h: h };
    }
    // Box blur of radius r ((2r+1) x (2r+1)): dot-matrix dots run into
    // each other and become solid strokes.
    function blurR(g, w, h, r) {
        const t = new Float32Array(g.length), o = new Float32Array(g.length), n = 2 * r + 1;
        for (let y = 0; y < h; y++) {
            const row = y * w;
            for (let x = 0; x < w; x++) {
                let s = 0;
                for (let i = -r; i <= r; i++) s += g[row + Math.max(0, Math.min(w - 1, x + i))];
                t[row + x] = s / n;
            }
        }
        for (let y = 0; y < h; y++) {
            for (let x = 0; x < w; x++) {
                let s = 0;
                for (let i = -r; i <= r; i++) s += t[Math.max(0, Math.min(h - 1, y + i)) * w + x];
                o[y * w + x] = s / n;
            }
        }
        return o;
    }
    // Local threshold (2026-12-18): each pixel against the mean of the
    // square around it (Bradley's method), so grey or dot-printed Lot / Exp
    // lines on a light box still turn black when the same photo has a dark
    // table or a coloured band in it - one threshold for the whole frame
    // drops them. Kept as grey (ink near 0, paper near 255) so the
    // enlarging below stays smooth; the final cut is then at 128.
    function localContrast(g, w, h) {
        const half = Math.max(8, Math.round(Math.min(w, h) / 24)), W1 = w + 1;
        const sat = new Float64Array(W1 * (h + 1));
        for (let y = 0; y < h; y++) {
            let row = 0;
            for (let x = 0; x < w; x++) {
                row += g[y * w + x];
                sat[(y + 1) * W1 + x + 1] = sat[y * W1 + x + 1] + row;
            }
        }
        const o = new Float32Array(g.length);
        for (let y = 0; y < h; y++) {
            const y0 = Math.max(0, y - half), y1 = Math.min(h, y + half + 1);
            for (let x = 0; x < w; x++) {
                const x0 = Math.max(0, x - half), x1 = Math.min(w, x + half + 1);
                const mean = (sat[y1 * W1 + x1] - sat[y0 * W1 + x1] - sat[y1 * W1 + x0] + sat[y0 * W1 + x0]) / ((x1 - x0) * (y1 - y0));
                o[y * w + x] = Math.max(0, Math.min(255, 128 + (g[y * w + x] - mean * 0.85) * 4));
            }
        }
        return o;
    }
    // Step 2: (blur), enlarged 2.5-3x (less for a whole photo, so it stays
    // under about 3000px / 7.5 MP), then black and white: Otsu's threshold
    // for the whole picture, or (local) each part against its surroundings.
    // Dark print on white.
    function binarize(gray, r, local) {
        const w = gray.w, h = gray.h;
        let g = r ? blurR(gray.g, w, h, r) : gray.g;
        if (local) g = localContrast(g, w, h);
        const c0 = canvasOf(w, h), x0 = c0.getContext('2d');
        const img0 = x0.createImageData(w, h), d0 = img0.data;
        for (let p = 0, i = 0; p < g.length; p++, i += 4) { d0[i] = d0[i + 1] = d0[i + 2] = g[p]; d0[i + 3] = 255; }
        x0.putImageData(img0, 0, 0);
        const k = Math.max(1, Math.min(3, 3000 / Math.max(w, h), Math.sqrt(7.5e6 / (w * h))));
        const W = Math.round(w * k), H = Math.round(h * k);
        const c = canvasOf(W, H), x = c.getContext('2d', { willReadFrequently: true });
        x.imageSmoothingEnabled = true;
        x.imageSmoothingQuality = 'high';
        x.drawImage(c0, 0, 0, W, H);
        const img = x.getImageData(0, 0, W, H), d = img.data;
        const hist = new Uint32Array(256);
        for (let i = 0; i < d.length; i += 4) hist[d[i]]++;
        // Otsu: the grey level that best splits ink from paper.
        const n = W * H;
        let sum = 0;
        for (let v = 0; v < 256; v++) sum += v * hist[v];
        let sumB = 0, wB = 0, best = 0, th = 128;
        for (let v = 0; v < 256 && !local; v++) {
            wB += hist[v];
            if (!wB) continue;
            const wF = n - wB;
            if (!wF) break;
            sumB += v * hist[v];
            const mB = sumB / wB, mF = (sum - sumB) / wF, between = wB * wF * (mB - mF) * (mB - mF);
            if (between > best) { best = between; th = v; }
        }
        let dark = 0;
        for (let i = 0; i < d.length; i += 4) if (d[i] <= th) dark++;
        const invert = !local && dark > n / 2; // light print on a dark band
        for (let i = 0; i < d.length; i += 4) {
            let v = d[i] <= th ? 0 : 255;
            if (invert) v = 255 - v;
            d[i] = d[i + 1] = d[i + 2] = v;
        }
        x.putImageData(img, 0, 0);
        return c;
    }

    // The expiry reading: blurred so dot-matrix dots join (radius 2, 1, 3
    // at the photo's own scale - how far apart the dots are depends on how
    // close the camera was) and not blurred, as one block (psm 6), then as
    // scattered text (psm 11). The readings VOTE: the one with the most
    // valid matches, plus the most other readings agreeing on its expiry,
    // wins (then Tesseract's own confidence). A dot-matrix 5 read as 3 is
    // still a valid month, so one reading alone is never trusted: it stops
    // early only once two readings agree on the expiry (and a lot is
    // found). If no other reading agrees with the expiry chosen, it is
    // flagged low confidence; a different lot read elsewhere is offered as
    // the "could be".
    // [blur radius, psm, local threshold]: local first (2026-12-18).
    const PLANS = [[2, '6', 1], [0, '6', 1], [1, '6', 1], [3, '6', 1], [2, '11', 1], [2, '6'], [0, '6'], [0, '11']];
    const expKey = function (r) { return r && r.expiry ? r.expiry.year * 12 + r.expiry.month : null; };
    async function readGray(gray, progress) {
        const pics = {}, all = [];
        for (let i = 0; i < PLANS.length; i++) {
            const r0 = PLANS[i][0], loc = PLANS[i][2] ? 1 : 0, key = r0 + '/' + loc;
            const pic = pics[key] || (pics[key] = binarize(gray, r0, loc));
            const res = await recognize(pic, progress ? function (m) { progress(m, i, PLANS.length); } : null, PLANS[i][1]);
            const r = expiry(res.text);
            all.push({ text: res.text, conf: res.conf, result: r, plan: (r0 ? 'blur ' + r0 : 'sharp') + (loc ? ', local' : '') + ', psm ' + PLANS[i][1] });
            const k = expKey(r);
            if (k !== null && r.lot && all.filter(function (c) { return expKey(c.result) === k; }).length >= 2) break;
        }
        let best = null;
        all.forEach(function (c) {
            const k = expKey(c.result);
            c.agree = k === null ? 0 : all.filter(function (o) { return expKey(o.result) === k; }).length;
            c.rank = c.result.score + Math.max(0, c.agree - 1) * 1.5;
            if (!best || c.rank > best.rank || (c.rank === best.rank && c.conf > best.conf)) best = c;
        });
        if (!best) return null;
        const r = best.result, bk = expKey(r);
        if (bk !== null && best.agree === 1) {
            const others = [];
            all.forEach(function (c) {
                const k = expKey(c.result);
                if (k !== null && k !== bk && others.indexOf(k) === -1) others.push(k);
            });
            if (others.length) {
                const show = function (k) { return MON_SHOW[k % 12] + ' ' + Math.floor(k / 12); };
                r.expiry.low = r.low = true;
                r.expiry.why = 'the readings differ: ' + [bk].concat(others).map(show).join(' / ');
            }
        }
        if (r.lotInfo && !r.lotInfo.alt) {
            const other = all.map(function (c) { return c.result.lot; }).find(function (l) { return l && l !== r.lot && l.length === r.lot.length; });
            if (other) {
                r.lotInfo.alt = other;
                r.lotInfo.ambiguous = [];
                for (let i = 0; i < other.length; i++) if (other[i] !== r.lot[i]) r.lotInfo.ambiguous.push(i);
            }
        }
        best.readings = all.length;
        return best;
    }

    // ---- Background read (2026-12-09) ------------------------------------
    // LabelOCR.read(canvas | image | video [, { detail: true }]) -> Promise
    // of the text (detail: { text, result }). No dialog: used after a camera
    // scan of a plain retail barcode, to look for EXP / LOT on the same
    // frame. The picture is copied at once.
    function read(src, o) {
        let gray;
        try { gray = grayOf(src, null); } catch (e) { return Promise.reject(e); }
        return enqueue(function () { return readGray(gray, null); }).then(function (b) {
            if (o && o.detail) return { text: b ? b.text : '', result: b ? b.result : null };
            return b ? b.text : '';
        });
    }

    // ---- The dialog -------------------------------------------------------
    const MARK_KEY = 'gabaymed.labelOcr.mark';
    function savedMark() {
        try {
            const r = JSON.parse(window.localStorage.getItem(MARK_KEY) || 'null');
            const ok = function (v) { return typeof v === 'number' && v >= 0 && v <= 1; };
            if (r && ok(r.x) && ok(r.y) && ok(r.w) && ok(r.h) && r.w >= 0.03 && r.h >= 0.02 && r.x + r.w <= 1.0001 && r.y + r.h <= 1.0001) return r;
        } catch (e) { /* no storage */ }
        return null;
    }
    function saveMark(r) {
        try { window.localStorage.setItem(MARK_KEY, JSON.stringify({ x: r.x, y: r.y, w: r.w, h: r.h })); } catch (e) { /* no storage */ }
    }

    function open(opts) {
        opts = opts || {};
        const forExpiry = opts.mode === 'expiry';
        const title = opts.title || 'Read label with camera';
        const tip = opts.tip || 'Hold the front of the box with the name and strength facing the camera.';
        const orType = opts.orType || 'type the name from the box';
        const box = document.createElement('div');
        box.className = 'exp-cam-overlay';
        box.innerHTML = '<div class="exp-cam ocr-cam" role="dialog" aria-modal="true" aria-label="' + esc(title) + '">' +
            '<div class="exp-cam-head"><b>' + esc(title) + '</b><button type="button" class="btn btn-secondary btn-sm" data-close>Close</button></div>' +
            '<p class="exp-cam-msg ocr-tip">' + esc(tip) + '</p>' +
            '<div class="exp-cam-view ocr-view"><video playsinline muted autoplay></video>' +
            '<div class="ocr-shot" hidden><canvas></canvas><div class="ocr-mark" hidden><div class="ocr-mark-box" hidden></div></div></div></div>' +
            '<div class="ocr-busy" hidden><span class="ocr-busy-t" aria-live="polite">Reading the label&hellip;</span><progress max="100" value="0"></progress></div>' +
            '<p class="exp-cam-msg ocr-msg" aria-live="polite">Starting the camera&hellip;</p>' +
            '<div class="ocr-acts"><button type="button" class="btn btn-primary" data-cap disabled>Capture</button>' +
            '<button type="button" class="btn btn-primary" data-crop hidden disabled>Read marked area</button>' +
            '<button type="button" class="btn btn-secondary" data-whole hidden>Use whole photo</button>' +
            '<button type="button" class="btn btn-secondary" data-retake hidden>Retake</button>' +
            '<label class="btn btn-secondary ocr-up">Upload a photo<input type="file" accept="image/*" hidden></label></div></div>';
        document.body.appendChild(box);
        const view = box.querySelector('.ocr-view'), video = box.querySelector('video');
        const wrap = box.querySelector('.ocr-shot'), shot = wrap.querySelector('canvas');
        const mark = box.querySelector('.ocr-mark'), mbox = box.querySelector('.ocr-mark-box');
        const msg = box.querySelector('.ocr-msg'), busy = box.querySelector('.ocr-busy'), bar = busy.querySelector('progress'), busyT = box.querySelector('.ocr-busy-t');
        const capBtn = box.querySelector('[data-cap]'), cropBtn = box.querySelector('[data-crop]'), wholeBtn = box.querySelector('[data-whole]');
        const retake = box.querySelector('[data-retake]'), file = box.querySelector('input[type=file]'), upLabel = box.querySelector('.ocr-up');
        let stream = null, working = false, closed = false, rect = null, drag = null;
        const opener = document.activeElement;

        function stopCam() {
            if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
            stream = null;
        }
        function close(cancelled) {
            if (closed) return;
            closed = true;
            stopCam();
            box.remove();
            document.removeEventListener('keydown', onKey);
            window.removeEventListener('resize', fitShot);
            if (opener && opener.focus && document.body.contains(opener)) opener.focus();
            if (cancelled && opts.onCancel) opts.onCancel();
        }
        function onKey(e) { if (e.key === 'Escape' && !working) close(true); }
        document.addEventListener('keydown', onKey);
        box.querySelector('[data-close]').addEventListener('click', function () { close(true); });
        box.addEventListener('click', function (e) { if (e.target === box && !working) close(true); });

        // The photo, shrunk to fit the dialog (the mark box sits over it).
        function fitShot() {
            if (wrap.hidden || !shot.width) return;
            const maxW = view.clientWidth || 528, maxH = Math.max(200, window.innerHeight * 0.55);
            const k = Math.min(maxW / shot.width, maxH / shot.height);
            const w = Math.round(shot.width * k) + 'px', h = Math.round(shot.height * k) + 'px';
            shot.style.width = wrap.style.width = w;
            shot.style.height = wrap.style.height = h;
        }
        window.addEventListener('resize', fitShot);
        function showShot() {
            video.hidden = true;
            wrap.hidden = false;
            fitShot();
        }
        function setUpload(on) {
            file.disabled = !on;
            upLabel.classList.toggle('is-off', !on);
        }

        function startCam() {
            wrap.hidden = true;
            mark.hidden = true;
            video.hidden = false;
            retake.hidden = true;
            cropBtn.hidden = wholeBtn.hidden = true;
            capBtn.hidden = false;
            setUpload(true);
            if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                msg.innerHTML = 'The browser only allows the camera on <b>localhost</b> or <b>https://</b>. Use <b>Upload a photo</b>, or ' + esc(orType) + '.';
                video.hidden = true;
                return;
            }
            msg.textContent = 'Starting the camera…';
            navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1920 }, height: { ideal: 1080 } }, audio: false }).then(function (s) {
                if (closed) { s.getTracks().forEach(function (t) { t.stop(); }); return; }
                stream = s;
                video.srcObject = s;
                capBtn.disabled = false;
                msg.textContent = forExpiry ? 'Hold the label flat and still, close enough for the Lot / Mfd / Exp lines to be clear, then press Capture.' : 'Fill the frame with the label, keep it flat and still, then press Capture.';
                capBtn.focus();
            }).catch(function (err) {
                video.hidden = true;
                msg.textContent = 'Could not open the camera (' + (err && err.message ? err.message : err) + '). Use Upload a photo, or ' + orType + '.';
            });
        }

        // ---- "Mark the label" (expiry) ----
        function drawRect() {
            if (!rect) {
                mbox.hidden = true;
                cropBtn.disabled = true;
                return;
            }
            mbox.hidden = false;
            mbox.style.left = (rect.x * 100) + '%';
            mbox.style.top = (rect.y * 100) + '%';
            mbox.style.width = (rect.w * 100) + '%';
            mbox.style.height = (rect.h * 100) + '%';
            cropBtn.disabled = false;
        }
        function markPhase() {
            working = false;
            busy.hidden = true;
            capBtn.hidden = true;
            cropBtn.hidden = wholeBtn.hidden = false;
            retake.hidden = false;
            setUpload(true);
            mark.hidden = false;
            if (!rect) rect = savedMark();
            drawRect();
            msg.innerHTML = 'Drag a box around the <b>Lot / Mfd / Exp</b> lines' + (rect ? ' (or move the last box)' : '') + ', then press <b>Read marked area</b>. Or tap <b>Use whole photo</b>.';
            (rect ? cropBtn : wholeBtn).focus();
        }
        const clamp01 = function (v) { return Math.max(0, Math.min(1, v)); };
        function pointOf(e) {
            const r = mark.getBoundingClientRect();
            return { x: clamp01((e.clientX - r.left) / r.width), y: clamp01((e.clientY - r.top) / r.height) };
        }
        mark.addEventListener('pointerdown', function (e) {
            if (working) return;
            e.preventDefault();
            try { mark.setPointerCapture(e.pointerId); } catch (er) { /* old browser */ }
            const p = pointOf(e);
            if (rect && p.x >= rect.x && p.x <= rect.x + rect.w && p.y >= rect.y && p.y <= rect.y + rect.h) {
                drag = { move: true, dx: p.x - rect.x, dy: p.y - rect.y };
            } else {
                drag = { move: false, x0: p.x, y0: p.y, old: rect };
            }
        });
        mark.addEventListener('pointermove', function (e) {
            if (!drag) return;
            const p = pointOf(e);
            if (drag.move) {
                rect = { x: Math.max(0, Math.min(1 - rect.w, p.x - drag.dx)), y: Math.max(0, Math.min(1 - rect.h, p.y - drag.dy)), w: rect.w, h: rect.h };
            } else {
                rect = { x: Math.min(drag.x0, p.x), y: Math.min(drag.y0, p.y), w: Math.abs(p.x - drag.x0), h: Math.abs(p.y - drag.y0) };
            }
            drawRect();
        });
        const endDrag = function () {
            if (!drag) return;
            if (!drag.move && (!rect || rect.w < 0.03 || rect.h < 0.02)) rect = drag.old; // a tap: no change
            drag = null;
            drawRect();
        };
        mark.addEventListener('pointerup', endDrag);
        mark.addEventListener('pointercancel', endDrag);

        function failed(err) {
            working = false;
            busy.hidden = true;
            setUpload(true);
            msg.textContent = 'Couldn\'t read the label (' + (err && err.message ? err.message : err) + '). Try again, or ' + orType + '.';
            if (forExpiry && !wrap.hidden) {
                cropBtn.hidden = wholeBtn.hidden = false;
                cropBtn.disabled = !rect;
                wholeBtn.disabled = false;
                mark.hidden = false;
            }
            retake.hidden = false;
        }
        function startBusy() {
            working = true;
            capBtn.disabled = true;
            cropBtn.disabled = wholeBtn.disabled = true;
            setUpload(false);
            busy.hidden = false;
            bar.value = 0;
            busyT.textContent = 'Reading the label…';
            msg.textContent = 'The first time takes a little longer while the reader loads.';
        }
        const loading = function (m) { return Math.min(30, Math.max(bar.value, m.progress * 30)); };

        async function readExpiry(crop) {
            startBusy();
            mark.hidden = true;
            try {
                const gray = grayOf(shot, crop);
                const best = await enqueue(function () {
                    return readGray(gray, function (m, i, n) {
                        if (!m || typeof m.progress !== 'number') return;
                        if (m.status === 'recognizing text') {
                            bar.value = 30 + ((i + m.progress) / n) * 70;
                            busyT.textContent = 'Reading the label… (try ' + (i + 1) + ' of ' + n + ')';
                        } else {
                            bar.value = loading(m);
                        }
                    });
                });
                working = false;
                close(false);
                if (opts.onText) opts.onText(best ? best.text : '', { result: best ? best.result : expiry(''), cropped: !!crop, plan: best ? best.plan : '' });
            } catch (err) {
                failed(err);
            }
        }
        async function readPlain(src) {
            startBusy();
            try {
                const canvas = prepare(src);
                const res = await enqueue(function () {
                    return recognize(canvas, function (m) {
                        if (!m || typeof m.progress !== 'number') return;
                        // Loading (core, language) = first 30%, recognising = the rest.
                        bar.value = m.status === 'recognizing text' ? 30 + m.progress * 70 : loading(m);
                    }, '3');
                });
                working = false;
                close(false);
                if (opts.onText) opts.onText(res.text, {});
            } catch (err) {
                failed(err);
            }
        }
        function gotPhoto() {
            stopCam();
            showShot();
            retake.hidden = false;
            if (forExpiry) markPhase();
            else readPlain(shot);
        }

        capBtn.addEventListener('click', function () {
            if (!stream || !video.videoWidth) return;
            shot.width = video.videoWidth;
            shot.height = video.videoHeight;
            shot.getContext('2d').drawImage(video, 0, 0);
            gotPhoto();
        });
        cropBtn.addEventListener('click', function () {
            if (!rect || working) return;
            saveMark(rect);
            readExpiry({ x: rect.x * shot.width, y: rect.y * shot.height, w: rect.w * shot.width, h: rect.h * shot.height });
        });
        wholeBtn.addEventListener('click', function () { if (!working) readExpiry(null); });
        retake.addEventListener('click', function () { if (!working) startCam(); });
        file.addEventListener('change', function () {
            const f = file.files && file.files[0];
            file.value = '';
            if (!f) return;
            if (!/^image\//.test(f.type)) { msg.textContent = 'That file is not a photo. Choose a JPG or PNG picture of the box.'; return; }
            const url = URL.createObjectURL(f);
            const img = new Image();
            img.onload = function () {
                shot.width = img.naturalWidth;
                shot.height = img.naturalHeight;
                shot.getContext('2d').drawImage(img, 0, 0);
                URL.revokeObjectURL(url);
                gotPhoto();
            };
            img.onerror = function () { URL.revokeObjectURL(url); msg.textContent = 'Couldn\'t open that photo. Try another one.'; };
            img.src = url;
        });
        startCam();
    }

    // ---- What the text says -----------------------------------------------
    // OCR puts 0 for o, 1 for l, 5 for s inside words ("Paracetam0l").
    // Only words that start with a letter and are mostly letters ("500mg" stays).
    const fixWords = function (s) {
        return String(s || '').replace(/\b[A-Za-z][A-Za-z015]*[015][A-Za-z015]*/g, function (w) {
            const letters = w.replace(/[015]/g, '').length;
            return letters >= 3 && letters > w.length - letters ? w.replace(/0/g, 'o').replace(/1/g, 'l').replace(/5/g, 's') : w;
        });
    };
    const lettersOnly = function (s) { return fixWords(s).toLowerCase().replace(/[^a-z]+/g, ' ').trim(); };

    function lev(a, b) {
        if (a === b) return 0;
        const m = a.length, n = b.length;
        if (!m) return n;
        if (!n) return m;
        let prev = new Array(n + 1), cur = new Array(n + 1);
        for (let j = 0; j <= n; j++) prev[j] = j;
        for (let i = 1; i <= m; i++) {
            cur[0] = i;
            for (let j = 1; j <= n; j++) cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
            const t = prev; prev = cur; cur = t;
        }
        return prev[n];
    }

    // OCR mixes up O/0 and l/I/1 in numbers next to a unit ("5OO mg").
    function fixNumbers(s) {
        return s.replace(/[\dOoIl][\dOoIl.,]*(?=\s*(mcg|µg|ug|mg|ml|iu|g|%)(?![a-z]))/gi, function (t) {
            return /\d/.test(t) ? t.replace(/[Oo]/g, '0').replace(/[Il]/g, '1') : t;
        });
    }

    const NUM = '(\\d+(?:[.,]\\d+)?)';
    const STRENGTH_RE = new RegExp(NUM + '\\s*(mcg|µg|ug|mg|ml|iu|g|%)(?![a-z])(?:\\s*(?:/|per)\\s*' + NUM + '?\\s*(ml|g)(?![a-z]))?', 'gi');

    function strengthOf(text) {
        const all = [];
        let m;
        STRENGTH_RE.lastIndex = 0;
        while ((m = STRENGTH_RE.exec(text))) all.push(m);
        if (!all.length) return null;
        // A bare volume ("60 mL", "each 5 mL") is rarely the strength: prefer
        // the first mass / unit amount, else the first match.
        const best = all.find(function (x) { return x[2].toLowerCase() !== 'ml' || x[4]; }) || all[0];
        const n = function (v) { return String(v).replace(',', '.').replace(/^0+(?=\d)/, ''); };
        let u = best[2].toLowerCase();
        if (u === 'µg' || u === 'ug') u = 'mcg';
        let s = u === 'iu' ? n(best[1]) + ' IU' : n(best[1]) + u;
        if (best[4]) s += '/' + (best[3] && n(best[3]) !== '1' ? n(best[3]) : '') + best[4].toLowerCase();
        else if (u !== 'ml' && u !== '%') {
            // "Each 5 mL contains ... 250 mg" -> 250mg/5ml
            const each = /each\s+(\d+(?:[.,]\d+)?)\s*ml\b/i.exec(text);
            if (each) s += '/' + (n(each[1]) !== '1' ? n(each[1]) : '') + 'ml';
        }
        return { text: s, index: best.index, raw: best[0] };
    }

    // Catalog generic names: the part of the name before the strength
    // ("Amoxicillin trihydrate 500mg (Capsule)" -> "Amoxicillin trihydrate").
    function genericsOf(names) {
        const seen = {}, out = [];
        (names || []).forEach(function (name) {
            let g = String(name).replace(/\([^)]*\)\s*$/, '').split(/\s+(?=\d)/)[0];
            g = g.replace(/[\s,+\-]+$/, '').replace(/\s+/g, ' ').trim();
            const key = lettersOnly(g);
            if (key.length < 4 || seen[key]) return;
            seen[key] = 1;
            out.push({ name: g, key: key, words: key.split(' ').length });
        });
        return out;
    }

    const STOP = /^(each|contains?|tablets?|capsules?|caplets?|film|coated|oral|syrup|suspension|for|net|rx|only|mg|ml|mcg|per|and|the|of|with|usp|bp|vial|ampule|sachet|cream)$/i;

    function suggest(text, ctx) {
        ctx = ctx || {};
        const raw = fixWords(fixNumbers(String(text || '')));
        const lines = raw.split(/\n+/).map(function (l) { return l.trim(); }).filter(Boolean);
        const out = { strength: '', generic: '', genericFromCatalog: false, form: '' };

        const st = strengthOf(raw);
        let stLine = -1;
        if (st) {
            out.strength = st.text;
            let pos = 0;
            for (let i = 0; i < lines.length; i++) {
                const at = raw.indexOf(lines[i], pos);
                if (at <= st.index && st.index < at + lines[i].length) { stLine = i; break; }
                if (at >= 0) pos = at + lines[i].length;
            }
        }

        // 1) A catalog generic name written on the box (exact words, longest
        //    first; on the strength's line wins a tie), 2) the same allowing
        //    a few wrong letters, 3) the words just before the strength.
        const gens = genericsOf(ctx.names);
        const normLines = lines.map(lettersOnly);
        const hay = ' ' + normLines.join(' ') + ' ';
        let best = null;
        gens.forEach(function (g) {
            if (hay.indexOf(' ' + g.key + ' ') === -1) return;
            const onSt = stLine >= 0 && (' ' + normLines[stLine] + ' ').indexOf(' ' + g.key + ' ') !== -1;
            const score = g.key.length + (onSt ? 0.5 : 0);
            if (!best || score > best.score) best = { g: g, score: score };
        });
        if (!best) {
            normLines.forEach(function (l, li) {
                const words = l.split(' ').filter(Boolean);
                gens.forEach(function (g) {
                    if (g.key.length < 5 || g.words > words.length) return;
                    const allow = Math.floor(g.key.length / 6);
                    if (!allow) return;
                    for (let i = 0; i + g.words <= words.length; i++) {
                        const cand = words.slice(i, i + g.words).join(' ');
                        if (Math.abs(cand.length - g.key.length) > allow) continue;
                        const d = lev(cand, g.key);
                        if (d > allow) continue;
                        const score = g.key.length - d * 3 + (li === stLine ? 0.5 : 0);
                        if (!best || score > best.score) best = { g: g, score: score };
                    }
                });
            });
        }
        if (best) {
            out.generic = best.g.name;
            out.genericFromCatalog = true;
        } else if (stLine >= 0) {
            const before = lines[stLine].slice(0, Math.max(0, lines[stLine].indexOf(st.raw.split(/\s/)[0]))).split(/[^A-Za-z-]+/).filter(function (w) { return w.length >= 3 && !STOP.test(w); });
            let words = before.slice(-3);
            if (!words.length && stLine > 0) words = lines[stLine - 1].split(/[^A-Za-z-]+/).filter(function (w) { return w.length >= 3 && !STOP.test(w); }).slice(0, 3);
            if (words.length) out.generic = words.map(function (w) { return w.charAt(0).toUpperCase() + w.slice(1).toLowerCase(); }).join(' ');
        }

        // Form: the matching option of the Form list.
        const t = lettersOnly(raw);
        const FORM_WORDS = [
            [/\benteric coated\b/, 'enteric-coated tablet'], [/\boral drops?\b/, 'oral drops'], [/\beye drops?\b|\bophthalmic\b/, 'eye drops'],
            [/\bpowder for oral susp/, 'powder for oral suspension'], [/\bpowder for oral sol/, 'powder for oral solution'],
            [/\bpre filled syringe|\bprefilled syringe/, 'pre-filled syringe'], [/\bsolution for inhalation\b|\bnebules?\b/, 'solution for inhalation'],
            [/\binhaler\b|\bmdi\b|\bmetered dose/, 'mdi'], [/\binfusion\b/, 'iv infusion'], [/\bsuspension\b/, 'suspension'], [/\bsyrup\b/, 'syrup'],
            [/\bsachets?\b/, 'sachet'], [/\bsuppositor/, 'suppository'], [/\bamp(o)?ules?\b|\bampuls?\b/, 'ampule'], [/\bvials?\b/, 'vial'],
            [/\bcream\b/, 'cream'], [/\bointment\b/, 'ointment'], [/\bcapsules?\b|\bcaps\b/, 'capsule'], [/\btablets?\b|\btabs?\b|\bcaplets?\b/, 'tablet']
        ];
        const forms = ctx.forms || [];
        for (let i = 0; i < FORM_WORDS.length && !out.form; i++) {
            if (!FORM_WORDS[i][0].test(t)) continue;
            const want = FORM_WORDS[i][1];
            out.form = forms.find(function (f) { return f.toLowerCase() === want; }) || '';
        }
        return out;
    }

    // ---- Expiry, lot and manufacture date (rewritten 2026-12-10) ------------
    // Characters OCR mixes up: a swap between them costs half an edit.
    const CONF = {};
    ['E&', 'EF', 'E3', 'XK', 'O0', 'OD', 'OQ', '0D', '0Q', 'DQ', 'I1', 'IL', 'I|', 'I!', '1L', '1|', '1!', 'L|', 'S5', 'S$', '5$',
        'B8', 'G6', 'GC', 'Z2', 'FI', 'FP', 'MN', 'UV', 'HN'].forEach(function (p) { CONF[p] = 1; CONF[p[1] + p[0]] = 1; });

    // Edit distance to a keyword. Short keywords (4 letters or less) only
    // allow mix-up swaps cheaply - "LOW" is not "LOT", "MG" is not "MFG".
    function kwDist(a, kw) {
        const strict = kw.length <= 4, hard = strict ? 1.5 : 1;
        const m = a.length, n = kw.length;
        let prev = [], cur = [];
        for (let j = 0; j <= n; j++) prev[j] = j * hard;
        for (let i = 1; i <= m; i++) {
            cur = [i * hard];
            for (let j = 1; j <= n; j++) {
                const x = a[i - 1], y = kw[j - 1];
                const sub = x === y ? 0 : (CONF[x + y] ? 0.5 : hard);
                cur[j] = Math.min(prev[j] + hard, cur[j - 1] + hard, prev[j - 1] + sub);
            }
            prev = cur;
        }
        return prev[n];
    }
    const kwLimit = function (kw) { return kw.length <= 3 ? 1 : kw.length <= 5 ? 1.5 : 2; };

    const KEYWORDS = {
        exp: ['EXP', 'EXPD', 'EXD', 'EXPDATE', 'EXPDT', 'EXPIRY', 'EXPIRYDATE', 'EXPIRES', 'EXPIRATION', 'EXPIRATIONDATE', 'USEBEFORE', 'USEBY', 'BESTBEFORE'],
        lot: ['LOT', 'LOTNO', 'LOTNUMBER', 'BATCH', 'BATCHNO', 'BATCHNUMBER', 'BNO', 'LOTBATCH', 'BATCHLOT'],
        mfd: ['MFD', 'MFG', 'MFDDATE', 'MFGDATE', 'DATEMFD', 'DATEMFG', 'MFGDT', 'MANUFACTURED', 'MANUFACTURE', 'MANUFACTURING', 'MANUFACTUREDATE', 'MANUFACTURINGDATE', 'DATEOFMFG', 'DATEOFMANUFACTURE']
    };
    function kwMatch(s) {
        if (s.length < 2 || /^\d+$/.test(s)) return null;
        let best = null;
        Object.keys(KEYWORDS).forEach(function (type) {
            KEYWORDS[type].forEach(function (kw) {
                if (Math.abs(kw.length - s.length) > 2) return;
                const d = kwDist(s, kw);
                if (d <= kwLimit(kw) && (!best || d < best.d)) best = { type: type, kw: kw, d: d };
            });
        });
        return best;
    }

    // The keywords on one line: [{ type, at, end, kw, d }]. Up to 3 words
    // are joined ("EXP. DATE", "DATE MFD", "B. NO"); "EXP08/2028" is split.
    function keywordsIn(line) {
        const W = [];
        const re = /[A-Z0-9&|$!]+/g;
        let m;
        while ((m = re.exec(line))) {
            const w = m[0], pm = /^([A-Z&|$!]{2,})(\d[A-Z0-9]*)$/.exec(w);
            if (pm && kwMatch(pm[1])) {
                W.push({ w: pm[1], at: m.index, end: m.index + pm[1].length });
                W.push({ w: pm[2], at: m.index + pm[1].length, end: m.index + w.length });
            } else {
                W.push({ w: w, at: m.index, end: m.index + w.length });
            }
        }
        const out = [];
        for (let i = 0; i < W.length;) {
            let hit = null, used = 1;
            if (!/^\d+$/.test(W[i].w)) {
                for (let n = Math.min(3, W.length - i); n >= 1 && !hit; n--) {
                    let s = W[i].w, ok = true;
                    for (let j = i + 1; j < i + n; j++) {
                        if (/^\d{2,}$/.test(W[j].w) || W[j].at - W[j - 1].end > 3) { ok = false; break; }
                        s += W[j].w;
                    }
                    if (!ok) continue;
                    const k = kwMatch(s);
                    if (k) { hit = { type: k.type, kw: k.kw, d: k.d, at: W[i].at, end: W[i + n - 1].end }; used = n; }
                }
            }
            if (hit) out.push(hit);
            i += used;
        }
        return out;
    }

    // ---- Dates ----
    const MON = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
    const MONTH_FULL = ['JANUARY', 'FEBRUARY', 'MARCH', 'APRIL', 'MAY', 'JUNE', 'JULY', 'AUGUST', 'SEPTEMBER', 'OCTOBER', 'NOVEMBER', 'DECEMBER'];
    const MON_SHOW = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    // In the date part only: letters that are really digits.
    const L2D_DATE = { O: '0', Q: '0', D: '0', I: '1', L: '1', '|': '1', '!': '1', S: '5', B: '8', Z: '2' };
    // In a month name: digits that are really letters (AU6 -> AUG).
    const D2L_MON = { '0': 'O', '1': 'I', '5': 'S', '6': 'G', '8': 'B', '2': 'Z' };
    // A month digit that is likely misread: 9/0, 8/0, 6/0, 7/1.
    const SWAP = { '9': ['0'], '8': ['0'], '6': ['0'], '0': ['9', '8', '6'], '7': ['1'], '1': ['7'] };

    function dateTokens(s) {
        const out = [], re = /[A-Z0-9|!]+/g;
        let m, last = 0;
        while ((m = re.exec(s))) {
            const raw = m[0];
            let fix = raw;
            if (/\d/.test(raw) && /^[0-9OQDILSBZ|!]+$/.test(raw)) fix = raw.replace(/[OQDILSBZ|!]/g, function (c) { return L2D_DATE[c]; });
            // A year read as 28xx (2026-12-18): dot-printed zeros carry a
            // slash and read as 8 (2827). Taken as 20xx, flagged for checking.
            let yfix = '';
            if (/^28\d\d$/.test(fix)) { yfix = '20' + fix.slice(2); fix = yfix; }
            out.push({ raw: raw, fix: fix, yfix: yfix, num: /^\d+$/.test(fix), at: m.index, end: m.index + raw.length, sep: s.slice(last, m.index) });
            last = m.index + raw.length;
        }
        return out;
    }
    function monthName(raw) {
        if (raw.length < 3 || raw.length > 9 || (raw.match(/[A-Z]/g) || []).length < 2) return null;
        const t = raw.replace(/[0-9]/g, function (c) { return D2L_MON[c] || c; });
        if (/[^A-Z]/.test(t)) return null;
        let best = null, tie = false;
        for (let i = 0; i < 12; i++) {
            const full = MONTH_FULL[i];
            let d;
            if (t.length === 3) d = kwDist(t, MON[i]);
            else if (i === 8 && t === 'SEPT') d = 0;
            else d = t.length <= full.length ? kwDist(t, full.slice(0, t.length)) : kwDist(t, full);
            if (d > (t.length <= 5 ? 1 : 1.5)) continue;
            if (!best || d < best.d) { best = { m: i, d: d }; tie = false; } else if (d === best.d) tie = true;
        }
        if (!best || tie) return null;
        return { m: best.m, low: best.d > 0 || t !== raw };
    }
    // Month as two digits: valid, or valid after ONE likely misread (low).
    function monthNum(s) {
        const n = +s;
        if (s.length <= 2 && n >= 1 && n <= 12) return { m: n - 1, low: false };
        if (s.length !== 2) return null;
        const c = [];
        for (let i = 0; i < 2; i++) {
            (SWAP[s[i]] || []).forEach(function (r) {
                const t = i === 0 ? r + s[1] : s[0] + r;
                if (+t >= 1 && +t <= 12 && c.indexOf(t) === -1) c.push(t);
            });
        }
        return c.length === 1 ? { m: +c[0] - 1, low: true, fixed: c[0] } : null;
    }
    const isDay = function (t) { return t && t.num && t.fix.length <= 2 && +t.fix >= 1 && +t.fix <= 31; };
    const isY4 = function (t) { return t && t.num && /^20\d\d$/.test(t.fix); };
    const near = function (t) { return t && t.sep.length <= 3 && /^\s*[\/\-.,]?\s*$/.test(t.sep); };
    const hardSep = function (t) { return t && /^\s*[\/\-.]\s*$/.test(t.sep); };

    // The date starting at token k, or null.
    function dateAt(s, T, k) {
        const a = T[k], b = T[k + 1], c = T[k + 2];
        const mk = function (m0, y, n, low, why) {
            for (let i = k; i < k + n; i++) if (T[i].yfix) {
                low = true;
                why = (why ? why + '; ' : '') + 'the year reads "' + T[i].raw + '" - taken as ' + T[i].yfix;
            }
            return { month: m0, year: y, n: n, low: !!low, why: why || '', text: s.slice(T[k].at, T[k + n - 1].end) };
        };
        const misread = function (tok, mm) { return 'the month reads "' + tok.raw + '" - taken as ' + mm.fixed; };
        let mn, mm;
        // 31 AUG 2028 / 31-AUG-28
        if (isDay(a) && near(b) && (mn = monthName(b.raw)) && near(c) && c.num && (isY4(c) || c.fix.length === 2)) {
            return mk(mn.m, isY4(c) ? +c.fix : 2000 + +c.fix, 3, mn.low, mn.low ? 'the month reads "' + b.raw + '"' : '');
        }
        // AUG 2028 / AUG-28 / AUGUST 2028
        if (a && (mn = monthName(a.raw)) && near(b) && b.num && (isY4(b) || b.fix.length === 2)) {
            return mk(mn.m, isY4(b) ? +b.fix : 2000 + +b.fix, 2, mn.low, mn.low ? 'the month reads "' + a.raw + '"' : '');
        }
        // 2028-08 / 2028/08/31
        if (isY4(a) && hardSep(b) && b.num && b.fix.length <= 2 && (mm = monthNum(b.fix))) {
            const n = hardSep(c) && isDay(c) ? 3 : 2;
            return mk(mm.m, +a.fix, n, mm.low, mm.low ? misread(b, mm) : '');
        }
        // 31 08 2028 / 31/08/2028 / 31.08.28 (day first, as printed here)
        if (isDay(a) && near(b) && b.num && b.fix.length <= 2 && near(c) && (isY4(c) || (c && c.num && c.fix.length === 2 && hardSep(b) && hardSep(c))) && (mm = monthNum(b.fix)) && !mm.low) {
            return mk(mm.m, isY4(c) ? +c.fix : 2000 + +c.fix, 3, false, '');
        }
        // 08 2028 / 08/2028 / 08-2028 / 08.2028
        if (a && a.num && a.fix.length <= 2 && near(b) && isY4(b) && (mm = monthNum(a.fix))) {
            return mk(mm.m, +b.fix, 2, mm.low, mm.low ? misread(a, mm) : '');
        }
        // 08/28 / 08-28
        if (a && a.num && a.fix.length <= 2 && hardSep(b) && b.num && b.fix.length === 2 && (mm = monthNum(a.fix))) {
            return mk(mm.m, 2000 + +b.fix, 2, mm.low, mm.low ? misread(a, mm) : '');
        }
        // 082028
        if (a && a.num && /^\d\d20\d\d$/.test(a.fix) && (mm = monthNum(a.fix.slice(0, 2)))) {
            return mk(mm.m, +a.fix.slice(2), 1, mm.low, mm.low ? 'the month reads "' + a.raw.slice(0, 2) + '" - taken as ' + mm.fixed : '');
        }
        return null;
    }
    function datesIn(s) {
        const T = dateTokens(s), out = [];
        for (let k = 0; k < T.length; k++) {
            const d = dateAt(s, T, k);
            if (d) { out.push(d); k += d.n - 1; }
        }
        return out;
    }

    // ---- Lot ----
    const L2D_LOT = { D: '0', O: '0', Q: '0', I: '1', L: '1', S: '5', B: '8', Z: '2' };
    const D2L_LOT = { '0': 'O', '1': 'I', '5': 'S', '8': 'B', '2': 'Z' };
    // Letters are kept (5D122 stays 5D122). Marked for checking: a letter
    // OCR often mixes up with a digit (D/O/Q-0, I/L-1, S-5, B-8, Z-2) when
    // it sits between two digits, the lot is mostly digits (SD122) or all
    // its letters are such letters (SDL22); and such a digit between two
    // letters.
    function lotInfo(v) {
        const isD = function (c) { return c >= '0' && c <= '9'; }, isL = function (c) { return c >= 'A' && c <= 'Z'; };
        const digits = v.replace(/\D/g, '').length, letters = v.replace(/[^A-Z]/g, '');
        const mostlyDigits = digits * 2 > v.length || (letters !== '' && letters.split('').every(function (c) { return L2D_LOT[c]; }));
        const amb = [];
        let alt = '';
        for (let i = 0; i < v.length; i++) {
            const c = v[i], p = v[i - 1], n = v[i + 1];
            if (L2D_LOT[c] && (mostlyDigits || (p && n && isD(p) && isD(n)))) { amb.push(i); alt += L2D_LOT[c]; }
            else if (D2L_LOT[c] && p && n && isL(p) && isL(n)) { amb.push(i); alt += D2L_LOT[c]; }
            else alt += c;
        }
        return { value: v, ambiguous: amb, alt: amb.length ? alt : '' };
    }
    function lotValue(s) {
        const re = /[A-Z0-9][A-Z0-9\-\/]*/g;
        let m;
        while ((m = re.exec(s))) {
            const v = m[0].replace(/[\-\/]+$/, '');
            if (/^(NO|N0|NUMBER|NUM)$/.test(v)) continue;
            if (v.length >= 2 && v.length <= 20 && /\d/.test(v)) return v;
            return null;
        }
        return null;
    }

    function expiry(text, opts) {
        const now = (opts && opts.today) || new Date();
        const nowM = now.getFullYear() * 12 + now.getMonth();
        const lines = String(text || '').toUpperCase().replace(/[‐-―]/g, '-').split(/\r?\n|\r/);
        const L = lines.map(function (line) { return { text: line, kws: keywordsIn(line) }; });
        const usedLine = {}; // value lines taken by keywords above them
        const regionOf = function (li, k) {
            const kws = L[li].kws, next = kws[k + 1];
            return L[li].text.slice(kws[k].end, next ? next.at : L[li].text.length);
        };
        // A keyword's date: on its line, else (a header row "MFG DATE  EXP
        // DATE" with the values below) the same-numbered date on the next
        // line that has no keywords of its own.
        const dateFor = function (li, k) {
            const ds = datesIn(regionOf(li, k));
            if (ds.length) return ds[0];
            const dateKws = L[li].kws.filter(function (x) { return x.type !== 'lot'; });
            const rank = dateKws.indexOf(L[li].kws[k]);
            for (let lj = li + 1; lj <= li + 2 && lj < L.length; lj++) {
                if (L[lj].kws.length) break;
                const dl = datesIn(L[lj].text);
                if (!dl.length) continue;
                usedLine[lj] = 1;
                return dl[rank] || (dateKws.length === 1 ? dl[0] : null);
            }
            return null;
        };
        const out = { month: null, year: null, lot: null, dateText: '', low: false, expiry: null, mfd: null, lotInfo: null, rejected: [], score: 0 };
        const show = function (d) { return MON_SHOW[d.month] + ' ' + d.year; };

        // Manufacture date: noted, never used as the expiry.
        L.forEach(function (ln, li) {
            ln.kws.forEach(function (kw, k) {
                if (out.mfd || kw.type !== 'mfd') return;
                const d = dateFor(li, k);
                if (d && d.year >= 1990 && d.year * 12 + d.month <= nowM + 120) out.mfd = { month: d.month, year: d.year, text: d.text, low: d.low };
            });
        });
        const mfdM = out.mfd ? out.mfd.year * 12 + out.mfd.month : null;
        const check = function (d) {
            const dm = d.year * 12 + d.month;
            if (dm < nowM - 120 || dm > nowM + 120) return 'more than 10 years from today';
            if (mfdM !== null && dm <= mfdM) return 'not after the Mfd. date (' + show(out.mfd) + ')';
            return '';
        };
        const take = function (d, low, why) {
            out.expiry = { month: d.month, year: d.year, text: d.text, low: !!(low || d.low), why: why || d.why || '' };
        };
        // Expiry: the first date next to an EXP keyword that passes the checks.
        L.forEach(function (ln, li) {
            ln.kws.forEach(function (kw, k) {
                if (out.expiry || kw.type !== 'exp') return;
                const d = dateFor(li, k);
                if (!d) return;
                const bad = check(d);
                if (bad) out.rejected.push({ month: d.month, year: d.year, text: d.text, why: bad });
                else take(d, kw.d > 0 && d.low, d.why);
            });
        });
        // No EXP word read: one future date that isn't next to MFD / LOT is
        // offered, flagged low confidence.
        if (!out.expiry) {
            const free = [];
            L.forEach(function (ln, li) {
                if (usedLine[li]) return;
                const part = ln.kws.length ? ln.text.slice(0, ln.kws[0].at) : ln.text;
                datesIn(part).forEach(function (d) { free.push(d); });
            });
            const ok = free.filter(function (d) { const dm = d.year * 12 + d.month; return dm >= nowM && !check(d); });
            const keys = ok.map(function (d) { return d.year * 12 + d.month; }).filter(function (v, i, a) { return a.indexOf(v) === i; });
            if (keys.length === 1) take(ok[0], true, 'no EXP word was read next to it');
        }
        if (out.expiry) {
            out.month = out.expiry.month;
            out.year = out.expiry.year;
            out.dateText = out.expiry.text;
            out.low = out.expiry.low;
        }

        // Lot: the value after LOT / LOT NO. / BATCH / B.NO.
        L.forEach(function (ln, li) {
            ln.kws.forEach(function (kw, k) {
                if (out.lot || kw.type !== 'lot') return;
                let v = lotValue(regionOf(li, k));
                if (!v && li + 1 < L.length && !L[li + 1].kws.length) {
                    // Values on the line below: alone, or under a header row
                    // ("MFG DATE  EXP DATE  LOT NO") once its dates are taken out.
                    let below = L[li + 1].text;
                    if (ln.kws.length > 1) datesIn(below).forEach(function (d) { below = below.replace(d.text, ' '); });
                    v = lotValue(below);
                }
                if (v) {
                    out.lot = v;
                    out.lotInfo = lotInfo(v);
                }
            });
        });

        out.score = (out.expiry ? (out.expiry.low ? 2 : 3) : 0) + (out.lot ? (out.lotInfo.ambiguous.length ? 0.5 : 1) : 0) + (out.mfd ? 1 : 0);
        return out;
    }

    const api = { open: open, read: read, suggest: suggest, expiry: expiry, esc: esc };
    if (typeof window !== 'undefined') window.LabelOCR = api;
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
})();
