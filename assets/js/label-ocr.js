/*
 * assets/js/label-ocr.js
 * Read a medicine box's label with the camera (2026-12-08) - an optional
 * helper for the Storage Inspector's "New medicine" form on Receive
 * Donations. Nothing is added by itself: the text read only fills the
 * form's fields for the inspector to check.
 *
 * OCR is Tesseract.js (English), kept LOCALLY in assets/js/vendor/tesseract/
 * (tesseract.min.js, worker.min.js, the WebAssembly core with and without
 * SIMD, eng.traineddata.gz) so it works with no internet, like
 * html5-qrcode. It is loaded the first time the button is used; the
 * language file is then kept in the browser (IndexedDB) for next time.
 *
 *   LabelOCR.open({ onText(text), onCancel(), title, tip, orType })
 *       Camera dialog (same look as the expiry-scan.js camera) with Capture
 *       and "Upload a photo", then "Reading the label..." with a progress bar.
 *       title / tip / orType: the dialog's heading, the hint under it and
 *       the "or ..." fallback in its messages (default: the New medicine
 *       wording).
 *   LabelOCR.suggest(text, { names: [catalog names], forms: [Form options] })
 *       -> { strength, generic, genericFromCatalog, form }
 *   LabelOCR.read(canvas)  -> Promise of the text, no dialog (2026-12-09: the
 *       automatic read after a camera scan of a plain retail barcode)
 *   LabelOCR.expiry(text)  (2026-12-09, "Read expiry from label")
 *       -> { month (0-11) | null, year | null, lot | null, dateText }
 *       The date next to EXP / EXPIRY / EXP. DATE / USE BEFORE (08/2028,
 *       08-28, AUG 2028, 2028-08, 31 AUG 2028, 31/08/2028) and the value
 *       after LOT / BATCH / LOT NO. Only suggestions for the inspector.
 */
(function () {
    'use strict';

    const esc = function (s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); };

    // Folder of the vendor files, next to this script.
    const BASE = (function () {
        const s = document.currentScript;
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
    function getWorker() {
        if (!workerP) {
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

    // Grey, sized for OCR: longest side 2000px, small photos doubled.
    function prepare(src) {
        const w0 = src.videoWidth || src.naturalWidth || src.width, h0 = src.videoHeight || src.naturalHeight || src.height;
        let k = Math.min(1, 2000 / Math.max(w0, h0));
        if (Math.max(w0, h0) < 1000) k = 2;
        const c = document.createElement('canvas');
        c.width = Math.round(w0 * k);
        c.height = Math.round(h0 * k);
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

    async function recognize(canvas, progress) {
        onProgress = progress;
        try {
            const worker = await getWorker();
            const res = await worker.recognize(canvas);
            return (res && res.data && res.data.text) || '';
        } finally {
            onProgress = null;
        }
    }

    // ---- Background read (2026-12-09) ------------------------------------
    // LabelOCR.read(canvas | image | video) -> Promise of the text. No
    // dialog: used after a camera scan of a plain retail barcode, to look for
    // EXP / LOT on the same frame. The picture is copied (prepare) at once;
    // reads run one after another on the one local Tesseract worker, which
    // works off the main thread, so scanning goes on meanwhile.
    let queue = Promise.resolve();
    function read(src) {
        let canvas;
        try { canvas = prepare(src); } catch (e) { return Promise.reject(e); }
        const p = queue.then(function () { return recognize(canvas, null); });
        queue = p.catch(function () {});
        return p;
    }

    // ---- The dialog -------------------------------------------------------
    function open(opts) {
        opts = opts || {};
        const title = opts.title || 'Read label with camera';
        const tip = opts.tip || 'Hold the front of the box with the name and strength facing the camera.';
        const orType = opts.orType || 'type the name from the box';
        const box = document.createElement('div');
        box.className = 'exp-cam-overlay';
        box.innerHTML = '<div class="exp-cam ocr-cam" role="dialog" aria-modal="true" aria-label="' + esc(title) + '">' +
            '<div class="exp-cam-head"><b>' + esc(title) + '</b><button type="button" class="btn btn-secondary btn-sm" data-close>Close</button></div>' +
            '<p class="exp-cam-msg ocr-tip">' + esc(tip) + '</p>' +
            '<div class="exp-cam-view ocr-view"><video playsinline muted autoplay></video><canvas hidden></canvas></div>' +
            '<div class="ocr-busy" hidden><span class="ocr-busy-t" aria-live="polite">Reading the label&hellip;</span><progress max="100" value="0"></progress></div>' +
            '<p class="exp-cam-msg ocr-msg">Starting the camera&hellip;</p>' +
            '<div class="ocr-acts"><button type="button" class="btn btn-primary" data-cap disabled>Capture</button>' +
            '<button type="button" class="btn btn-secondary" data-retake hidden>Retake</button>' +
            '<label class="btn btn-secondary ocr-up">Upload a photo<input type="file" accept="image/*" hidden></label></div></div>';
        document.body.appendChild(box);
        const video = box.querySelector('video'), shot = box.querySelector('canvas');
        const msg = box.querySelector('.ocr-msg'), busy = box.querySelector('.ocr-busy'), bar = busy.querySelector('progress'), busyT = box.querySelector('.ocr-busy-t');
        const capBtn = box.querySelector('[data-cap]'), retake = box.querySelector('[data-retake]'), file = box.querySelector('input[type=file]');
        let stream = null, working = false, closed = false;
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
            if (opener && opener.focus && document.body.contains(opener)) opener.focus();
            if (cancelled && opts.onCancel) opts.onCancel();
        }
        function onKey(e) { if (e.key === 'Escape' && !working) close(true); }
        document.addEventListener('keydown', onKey);
        box.querySelector('[data-close]').addEventListener('click', function () { close(true); });
        box.addEventListener('click', function (e) { if (e.target === box && !working) close(true); });

        function startCam() {
            shot.hidden = true;
            video.hidden = false;
            retake.hidden = true;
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
                msg.textContent = 'Fill the frame with the label, keep it flat and still, then press Capture.';
                capBtn.focus();
            }).catch(function (err) {
                video.hidden = true;
                msg.textContent = 'Could not open the camera (' + (err && err.message ? err.message : err) + '). Use Upload a photo, or ' + orType + '.';
            });
        }

        async function read(src) {
            working = true;
            capBtn.disabled = true;
            file.disabled = true;
            box.querySelector('.ocr-up').classList.add('is-off');
            busy.hidden = false;
            bar.value = 0;
            busyT.textContent = 'Reading the label…';
            msg.textContent = 'The first time takes a little longer while the reader loads.';
            try {
                const canvas = prepare(src);
                const text = await recognize(canvas, function (m) {
                    if (!m || typeof m.progress !== 'number') return;
                    // Loading (core, language) = first 30%, recognising = the rest.
                    bar.value = m.status === 'recognizing text' ? 30 + m.progress * 70 : Math.min(30, Math.max(bar.value, m.progress * 30));
                });
                working = false;
                close(false);
                if (opts.onText) opts.onText(text);
            } catch (err) {
                working = false;
                busy.hidden = true;
                file.disabled = false;
                box.querySelector('.ocr-up').classList.remove('is-off');
                retake.hidden = !stream && video.hidden;
                msg.textContent = 'Couldn\'t read the label (' + (err && err.message ? err.message : err) + '). Try again, or ' + orType + '.';
            }
        }

        capBtn.addEventListener('click', function () {
            if (!stream || !video.videoWidth) return;
            shot.width = video.videoWidth;
            shot.height = video.videoHeight;
            shot.getContext('2d').drawImage(video, 0, 0);
            stopCam();
            video.hidden = true;
            shot.hidden = false;
            retake.hidden = false;
            read(shot);
        });
        retake.addEventListener('click', function () { if (!working) startCam(); });
        file.addEventListener('change', function () {
            const f = file.files && file.files[0];
            file.value = '';
            if (!f) return;
            if (!/^image\//.test(f.type)) { msg.textContent = 'That file is not a photo. Choose a JPG or PNG picture of the box.'; return; }
            const url = URL.createObjectURL(f);
            const img = new Image();
            img.onload = function () {
                stopCam();
                video.hidden = true;
                shot.width = img.naturalWidth;
                shot.height = img.naturalHeight;
                shot.getContext('2d').drawImage(img, 0, 0);
                shot.hidden = false;
                URL.revokeObjectURL(url);
                read(img);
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

    // ---- Expiry and lot (for "Read expiry from label") ---------------------
    const MON = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
    const MON_RE = '(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)[A-Z]*';
    function year4(y) {
        const n = +y;
        return y.length === 2 ? 2000 + n : n;
    }
    // Every date shape found in a snippet: [{ index, len, month (0-11), year }].
    function datesIn(s) {
        const found = [];
        const add = function (re, fn) {
            let m;
            re.lastIndex = 0;
            while ((m = re.exec(s))) {
                const d = fn(m);
                if (d && d.month >= 0 && d.month <= 11 && d.year >= 2000 && d.year <= 2099) found.push({ index: m.index, len: m[0].length, month: d.month, year: d.year, text: m[0].trim() });
                if (m[0].length === 0) re.lastIndex++;
            }
        };
        // 31 AUG 2028 / 31-AUG-28
        add(new RegExp('\\b(\\d{1,2})[\\s\\-\\/.]*' + MON_RE + '[\\s\\-\\/.,]*((?:20)?\\d{2})\\b', 'g'), function (m) {
            return +m[1] >= 1 && +m[1] <= 31 ? { month: MON.indexOf(m[2]), year: year4(m[3]) } : null;
        });
        // AUG 2028 / AUG-28 / AUGUST 2028
        add(new RegExp('\\b' + MON_RE + '[\\s\\-\\/.,]*((?:20)?\\d{2})\\b', 'g'), function (m) {
            return { month: MON.indexOf(m[1]), year: year4(m[2]) };
        });
        // 2028-08 / 2028/08/31
        add(/\b(20\d{2})[\-\/.](\d{1,2})(?:[\-\/.]\d{1,2})?\b/g, function (m) {
            return { month: +m[2] - 1, year: +m[1] };
        });
        // 31/08/2028 / 31.08.28 (day first, as printed here: the middle is the month)
        add(/\b(\d{1,2})[\-\/.](\d{1,2})[\-\/.]((?:20)?\d{2})\b/g, function (m) {
            return +m[1] >= 1 && +m[1] <= 31 ? { month: +m[2] - 1, year: year4(m[3]) } : null;
        });
        // 08/2028 / 08 2028
        add(/\b(\d{1,2})[\-\/.\s](20\d{2})\b/g, function (m) {
            return { month: +m[1] - 1, year: +m[2] };
        });
        // 08/28 / 08-28
        add(/\b(\d{1,2})[\-\/.](\d{2})\b/g, function (m) {
            return { month: +m[1] - 1, year: 2000 + +m[2] };
        });
        return found;
    }
    // OCR mixes up O/0, I/l/1, B/8 and S/5 inside numbers: 0B/2O28 -> 08/2028.
    function fixDigits(s) {
        let prev;
        do {
            prev = s;
            s = s.replace(/(\d[\-\/.]?)[OQ]/g, '$10').replace(/[OQ]([\-\/.]?\d)/g, '0$1')
                 .replace(/(\d[\-\/.]?)[IL|]/g, '$11').replace(/[IL|]([\-\/.]?\d)/g, '1$1')
                 .replace(/(\d)B(?=[\-\/.]?\d|[\-\/.])/g, '$18').replace(/(\d)S(?=[\-\/.]?\d|[\-\/.])/g, '$15');
        } while (s !== prev);
        return s;
    }
    function expiry(text) {
        const out = { month: null, year: null, lot: null, dateText: '' };
        const t = String(text || '').toUpperCase().replace(/[‐-―]/g, '-').replace(/\s+/g, ' ');
        const kw = /\b(?:EXP(?:IRY|IRATION|IRES)?|EXD|USE\s*(?:BEFORE|BY)|BEST\s*BEFORE)\b\.?(?:\s*\.?\s*DATE\b)?\.?\s*[:.]?/g;
        let k;
        while (out.month === null && (k = kw.exec(t))) {
            let snip = t.substr(k.index + k[0].length, 32);
            const cut = snip.search(/\b(?:MFG|MFD|MANUF|MANUFACTURED|LOT|BATCH|B\.?\s?NO|REG|DR-?X)\b/);
            if (cut >= 0) snip = snip.substr(0, cut);
            const ds = datesIn(fixDigits(snip));
            if (!ds.length) continue;
            ds.sort(function (a, b) { return a.index - b.index || b.len - a.len; });
            out.month = ds[0].month;
            out.year = ds[0].year;
            out.dateText = ds[0].text;
        }
        const lotRe = /\b(?:LOT|BATCH)\s*(?:NO\b\.?|NUMBER\b|#)?\s*[:.#]?\s*([A-Z0-9][A-Z0-9\-\/]{1,19})/g;
        let l;
        while (!out.lot && (l = lotRe.exec(t))) {
            const v = l[1].replace(/[\-\/]+$/, '');
            if (!/^(NO|NUMBER|EXP|EXPIRY|MFG|MFD|DATE)$/.test(v) && v.length >= 2) out.lot = v;
        }
        return out;
    }

    window.LabelOCR = { open: open, read: read, suggest: suggest, expiry: expiry, esc: esc };
})();
