/* assets/js/photo-capture.js
 * Reusable camera pop-up + photo quality check for profile photos (2026-12-05).
 * Used by: register.php ("Your photo"), patient/profile.php ("Change photo"),
 * staff/walk-in.php ("Take photo" at the walk-in desk).
 *
 * <input capture="user"> only opens the camera on phones; on a laptop it
 * opens the file picker. This pop-up uses the camera on every device:
 *   - live video from navigator.mediaDevices.getUserMedia({ video: { facingMode: "user" } }),
 *     mirrored like a selfie, with a face guide over it
 *   - Capture -> the current frame, cropped to a centred square, is saved as
 *     a JPEG (canvas.toBlob, quality 0.9) and QUALITY-CHECKED (below). A good
 *     photo offers Retake / Use this photo; a bad one shows the reason and
 *     only Retake photo. Cancel (or Esc) closes it.
 *   - Use this photo -> the JPEG File goes to onUse(file); putInInput() puts
 *     it into the page's normal file input (DataTransfer) and fires "change",
 *     so the usual form upload and the server checks still apply
 *   - the camera is stopped (track.stop() on every track) whenever the
 *     pop-up closes, a photo is used, or the page is left
 *   - no camera / permission blocked -> the pop-up closes and onError(message)
 *   - no getUserMedia at all (old browser, or a plain-http address that
 *     isn't localhost) -> onFallback(), usually: click the capture="user" input
 *
 * The saved photo is NOT mirrored (it shows the face as others see it, which
 * is what staff compare with the ID); only the live preview is mirrored.
 *
 * QUALITY CHECK (checkFile): the photo is cropped to its centred square (what
 * is saved), drawn on white (PNG transparency) at CHECK_SIZE x CHECK_SIZE in
 * grayscale, then:
 *   brightness = average pixel value 0-255  -> too dark / too bright
 *   sharpness  = variance of the Laplacian   -> blurry
 *   size       = the ORIGINAL width / height -> too small
 * includes/profile_photos.php repeats the same checks with the same limits
 * and messages before saving (this one can be bypassed). The two resize a
 * little differently, so a photo right at a limit may pass here and fail
 * there (or the other way round).
 *
 * API:
 *   PhotoCapture.supported()                       -> bool (camera pop-up possible)
 *   PhotoCapture.open({ title, onUse(file), onError(message), onFallback() })
 *   PhotoCapture.checkFile(fileOrBlob)             -> Promise<{ ok, code, message, stats }>
 *   PhotoCapture.putInInput(input, file)           -> bool (fires "change")
 *   PhotoCapture.close()
 *   PhotoCapture.LIMITS, PhotoCapture.MESSAGES, PhotoCapture.MESSAGE_BLOCKED
 * Styles: assets/css/photo-capture.css. No libraries.
 */
(function () {
    'use strict';

    // ---- Quality limits: tune here (keep in step with includes/profile_photos.php) ----
    var LIMITS = {
        // The photo is checked at this size (after cropping to the centred
        // square). Blur scores depend on it, so change MIN_SHARPNESS with it.
        CHECK_SIZE: 256,
        // Average grayscale brightness (0 = black, 255 = white) of the square.
        // Below MIN_BRIGHTNESS the face is lost in shadow; above
        // MAX_BRIGHTNESS it is washed out (strong light, window behind).
        MIN_BRIGHTNESS: 60,
        MAX_BRIGHTNESS: 200,
        // Variance of the Laplacian (edge strength) at CHECK_SIZE. A sharp
        // face photo usually scores well over 100; camera shake or a bad
        // focus drops it under ~60. Raise to be stricter.
        MIN_SHARPNESS: 60,
        // Smallest ORIGINAL width and height in pixels; smaller can't show a
        // face clearly once it is made 600 x 600.
        MIN_SIDE: 300
    };
    var MESSAGES = {
        small: 'Too small — use a larger photo.',
        dark: 'Too dark — move to a brighter place and face the light.',
        bright: 'Too bright — avoid strong light behind or on your face.',
        blurry: 'Blurry — hold still and keep the camera steady.',
        unreadable: 'This photo could not be read. Please use a JPG or PNG picture.'
    };
    var MESSAGE_BLOCKED = 'Camera not available or blocked. Allow camera access in your browser, or use Upload a file.';
    var MAX_SIDE = 1024; // captured photos are at most this big; the server makes them 600 x 600

    // ---- Quality check ------------------------------------------------------

    /** Brightness + Laplacian variance of a square grayscale sample. */
    function measure(source, sw, sh) {
        var n = LIMITS.CHECK_SIZE;
        var c = document.createElement('canvas');
        c.width = n;
        c.height = n;
        var ctx = c.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = 'white'; // transparent PNG areas count as white (as on the server); a canvas can't read var()
        ctx.fillRect(0, 0, n, n);
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        var side = Math.min(sw, sh);
        ctx.drawImage(source, (sw - side) / 2, (sh - side) / 2, side, side, 0, 0, n, n);
        var px = ctx.getImageData(0, 0, n, n).data;
        var gray = new Float32Array(n * n), sum = 0;
        for (var i = 0, j = 0; i < gray.length; i++, j += 4) {
            var g = 0.299 * px[j] + 0.587 * px[j + 1] + 0.114 * px[j + 2];
            gray[i] = g;
            sum += g;
        }
        // Laplacian kernel [0 1 0; 1 -4 1; 0 1 0] over the inner pixels.
        var lsum = 0, lsq = 0, count = 0;
        for (var y = 1; y < n - 1; y++) {
            for (var x = 1; x < n - 1; x++) {
                var k = y * n + x;
                var lap = gray[k - n] + gray[k + n] + gray[k - 1] + gray[k + 1] - 4 * gray[k];
                lsum += lap;
                lsq += lap * lap;
                count++;
            }
        }
        var mean = lsum / count;
        return {
            brightness: Math.round(sum / gray.length * 10) / 10,
            sharpness: Math.round((lsq / count - mean * mean) * 10) / 10
        };
    }

    function verdict(width, height, stats) {
        var code = null;
        if (width < LIMITS.MIN_SIDE || height < LIMITS.MIN_SIDE) code = 'small';
        else if (stats.brightness < LIMITS.MIN_BRIGHTNESS) code = 'dark';
        else if (stats.brightness > LIMITS.MAX_BRIGHTNESS) code = 'bright';
        else if (stats.sharpness < LIMITS.MIN_SHARPNESS) code = 'blurry';
        stats.width = width;
        stats.height = height;
        return { ok: !code, code: code, message: code ? MESSAGES[code] : '', stats: stats };
    }

    /** Checks a File / Blob (JPG or PNG). Resolves { ok, code, message, stats }. */
    function checkFile(file) {
        return new Promise(function (resolve) {
            if (!file) { resolve({ ok: false, code: 'unreadable', message: MESSAGES.unreadable, stats: {} }); return; }
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                var w = img.naturalWidth, h = img.naturalHeight; // EXIF-turned by the browser
                var result;
                try {
                    result = verdict(w, h, measure(img, w, h));
                } catch (e) {
                    result = { ok: false, code: 'unreadable', message: MESSAGES.unreadable, stats: {} };
                }
                URL.revokeObjectURL(url);
                resolve(result);
            };
            img.onerror = function () {
                URL.revokeObjectURL(url);
                resolve({ ok: false, code: 'unreadable', message: MESSAGES.unreadable, stats: {} });
            };
            img.src = url;
        });
    }

    // ---- Camera pop-up ---------------------------------------------------------

    var dlg = null, video, canvas, titleEl, statusEl, reasonEl, hintEl, btnCapture, btnRetake, btnUse, btnCancel;
    var stream = null;
    var opts = {};
    var openSeq = 0;
    var shotBlob = null;

    function supported() {
        return !!(navigator.mediaDevices && typeof navigator.mediaDevices.getUserMedia === 'function'
            && window.HTMLDialogElement && window.DataTransfer && window.File
            && HTMLCanvasElement.prototype.toBlob);
    }

    function stopCamera() {
        if (stream) {
            stream.getTracks().forEach(function (t) { t.stop(); });
            stream = null;
        }
        if (video) {
            video.pause();
            video.srcObject = null;
        }
    }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text) n.textContent = text;
        return n;
    }

    function button(cls, text) {
        var b = el('button', 'pc-btn ' + cls, text);
        b.type = 'button';
        return b;
    }

    function build() {
        dlg = el('dialog', 'pc-dialog');
        dlg.setAttribute('aria-labelledby', 'pcTitle');

        var head = el('div', 'pc-head');
        titleEl = el('h2', 'pc-title', 'Take photo');
        titleEl.id = 'pcTitle';
        var x = button('pc-x', '×');
        x.setAttribute('aria-label', 'Close camera');
        x.addEventListener('click', close);
        head.appendChild(titleEl);
        head.appendChild(x);

        var stage = el('div', 'pc-stage');
        video = el('video', 'pc-video');
        video.setAttribute('playsinline', '');
        video.setAttribute('autoplay', '');
        video.muted = true;
        canvas = el('canvas', 'pc-shot');
        canvas.hidden = true;
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label', 'The photo you took');
        var guide = el('div', 'pc-guide');
        guide.setAttribute('aria-hidden', 'true');
        statusEl = el('p', 'pc-status', 'Starting the camera…');
        statusEl.setAttribute('role', 'status');
        stage.appendChild(video);
        stage.appendChild(canvas);
        stage.appendChild(guide);
        stage.appendChild(statusEl);

        reasonEl = el('p', 'pc-reason');
        reasonEl.setAttribute('role', 'alert');
        reasonEl.hidden = true;
        hintEl = el('p', 'pc-hint', 'Put your face inside the circle, look at the camera, and use a plain, bright background.');

        var foot = el('div', 'pc-foot');
        btnCancel = button('pc-secondary', 'Cancel');
        btnRetake = button('pc-secondary', 'Retake');
        btnCapture = button('pc-primary', 'Capture');
        btnUse = button('pc-primary', 'Use this photo');
        btnCancel.addEventListener('click', close);
        btnCapture.addEventListener('click', capture);
        btnRetake.addEventListener('click', retake);
        btnUse.addEventListener('click', use);
        foot.appendChild(btnCancel);
        foot.appendChild(btnRetake);
        foot.appendChild(btnCapture);
        foot.appendChild(btnUse);

        dlg.appendChild(head);
        dlg.appendChild(stage);
        dlg.appendChild(reasonEl);
        dlg.appendChild(hintEl);
        dlg.appendChild(foot);
        document.body.appendChild(dlg);

        // Esc / Cancel / x / Use: every way out stops the camera.
        dlg.addEventListener('close', function () {
            openSeq++;
            stopCamera();
            shotBlob = null;
        });
        // A click on the dimmed backdrop (outside the box) closes it too.
        dlg.addEventListener('click', function (e) {
            if (e.target !== dlg) return;
            var r = dlg.getBoundingClientRect();
            if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) close();
        });
    }

    // 'starting' | 'live' | 'checking' | 'good' | 'bad'
    function setMode(mode, reason) {
        var shot = mode === 'checking' || mode === 'good' || mode === 'bad';
        video.hidden = shot;
        canvas.hidden = !shot;
        dlg.classList.toggle('pc-has-shot', shot);
        dlg.classList.toggle('pc-bad', mode === 'bad');
        statusEl.hidden = mode !== 'starting' && mode !== 'checking';
        statusEl.textContent = mode === 'checking' ? 'Checking the photo…' : 'Starting the camera…';
        reasonEl.hidden = mode !== 'bad';
        reasonEl.textContent = mode === 'bad' ? reason : '';
        hintEl.hidden = mode === 'bad';
        btnCapture.hidden = shot;
        btnCapture.disabled = mode !== 'live';
        btnRetake.hidden = mode !== 'good' && mode !== 'bad';
        btnRetake.textContent = mode === 'bad' ? 'Retake photo' : 'Retake';
        btnRetake.classList.toggle('pc-primary', mode === 'bad');
        btnRetake.classList.toggle('pc-secondary', mode !== 'bad');
        btnUse.hidden = mode !== 'good';
    }

    function fail() {
        var cb = opts.onError;
        close();
        if (cb) cb(MESSAGE_BLOCKED);
    }

    function open(options) {
        opts = options || {};
        if (!supported()) {
            if (opts.onFallback) opts.onFallback();
            return;
        }
        if (!dlg) build();
        if (dlg.open) return;
        titleEl.textContent = opts.title || 'Take photo';
        shotBlob = null;
        setMode('starting');
        dlg.showModal();
        btnCancel.focus();
        var seq = ++openSeq;
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 1280 }, height: { ideal: 960 } }, audio: false })
            .then(function (s) {
                if (seq !== openSeq || !dlg.open) { // closed while asking for permission
                    s.getTracks().forEach(function (t) { t.stop(); });
                    return;
                }
                stream = s;
                video.srcObject = s;
                var ready = function () {
                    if (seq !== openSeq) return;
                    setMode('live');
                    btnCapture.focus();
                };
                if (video.readyState >= 2) ready();
                else video.addEventListener('loadeddata', ready, { once: true });
                var p = video.play();
                if (p && p.catch) p.catch(function () { /* autoplay attribute + muted covers it */ });
            })
            .catch(function () {
                if (seq === openSeq) fail();
            });
    }

    function capture() {
        var w = video.videoWidth, h = video.videoHeight;
        if (!w || !h) return;
        var side = Math.min(w, h);
        var out = Math.min(side, MAX_SIDE);
        canvas.width = out;
        canvas.height = out;
        // Centred square - the same area the square preview shows (object-fit: cover).
        canvas.getContext('2d').drawImage(video, (w - side) / 2, (h - side) / 2, side, side, 0, 0, out, out);
        setMode('checking');
        var seq = openSeq;
        // Check the JPEG that will actually be used (same as the page and
        // close to what the server receives).
        canvas.toBlob(function (blob) {
            if (seq !== openSeq) return;
            if (!blob) { fail(); return; }
            checkFile(blob).then(function (res) {
                if (seq !== openSeq) return;
                // The original size is the camera's frame, not the capped canvas.
                if (res.code === 'small' && side >= LIMITS.MIN_SIDE) res = { ok: true, code: null, message: '', stats: res.stats };
                if (res.ok) {
                    shotBlob = blob;
                    setMode('good');
                    btnUse.focus();
                } else {
                    shotBlob = null;
                    setMode('bad', res.message);
                    btnRetake.focus();
                }
            });
        }, 'image/jpeg', 0.9);
    }

    function retake() {
        shotBlob = null;
        setMode(stream ? 'live' : 'starting');
        btnCapture.focus();
    }

    function use() {
        if (!shotBlob) return;
        var file = new File([shotBlob], 'camera-photo.jpg', { type: 'image/jpeg', lastModified: Date.now() });
        var cb = opts.onUse;
        close();
        if (cb) cb(file);
    }

    function close() {
        openSeq++;
        stopCamera();
        shotBlob = null;
        if (dlg && dlg.open) dlg.close();
    }

    /** Puts a File into a file input (so it is uploaded with the form) and fires "change". */
    function putInInput(input, file) {
        if (!input || !file || !window.DataTransfer) return false;
        try {
            var dt = new DataTransfer();
            dt.items.add(file);
            input.files = dt.files;
        } catch (e) {
            return false;
        }
        input.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
    }

    window.addEventListener('pagehide', stopCamera);
    window.addEventListener('beforeunload', stopCamera);

    window.PhotoCapture = {
        supported: supported,
        open: open,
        close: close,
        checkFile: checkFile,
        putInInput: putInInput,
        LIMITS: LIMITS,
        MESSAGES: MESSAGES,
        MESSAGE_BLOCKED: MESSAGE_BLOCKED
    };
})();
