/*
 * assets/js/expiry-scan.js
 * Expiry from the box (2026-10-14, 057_expiry_from_box.sql) - used by the
 * Storage Inspector's Inspect Deliveries and Receive Donations.
 *
 * No expiry is typed. Each line gets it one of two ways:
 *   Scanned           - the box's 2D code (GS1 DataMatrix) read by a USB 2D
 *                       scanner (it "types" into the Scan a box field and
 *                       presses Enter) or by the webcam (html5-qrcode, kept
 *                       in assets/js so it works offline).
 *   Picked from label - Month + Year dropdowns, as printed ("EXP 08/2028"),
 *                       saved as the last day of that month.
 * The medicine's shelf life only CHECKS the date: an expiry further away
 * than the shelf life blocks "Send to pharmacist" (usually a wrong scan or
 * a wrong pick). Same rules as includes/expiry_scan.php on the server.
 *
 * ORDINARY BARCODES (2026-12-09): a plain EAN-13 / UPC-A / EAN-8 (or a
 * 14-digit GTIN) with a correct check digit is accepted as the box's
 * PRODUCT CODE only - it finds the medicine; the expiry is then picked from
 * the label (or suggested by "Read expiry from label", label-ocr.js) and
 * the lot typed. Every product code is compared as its GTIN-14 (left-padded
 * with zeros: 4806520350771 -> 04806520350771), the same form the 2D codes
 * carry, so a medicine linked by its 1D barcode is found by its 2D code and
 * the other way round, whatever form the catalog stored it in.
 *
 *   ExpiryScan.parse(code)   -> { gtin, expiry, lot, mfg, oneD, code } or null
 *                               (oneD: a plain barcode, product code only;
 *                               code: the digits as printed under it)
 *   ExpiryScan.gtinKey(code) -> the product code as a GTIN-14 ('' if none)
 *   new ExpiryScan.Line(tr, opts) - one row's Lot / Expiry / Source cells
 *   ExpiryScan.scanBar(input, handler, opts) - the Scan box: Enter or a
 *       scanner-speed burst of digits, feedback line, beep, Last scans
 *   ExpiryScan.camera(onCode, onClose, onProgress) - webcam scanner (EAN-13,
 *       UPC-A, Code 128, DataMatrix, QR; the same code 3 times to count)
 */
(function () {
    'use strict';

    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const GS = '\x1d';
    const pad = function (n) { return String(n).padStart(2, '0'); };
    const esc = function (s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); };

    function todayYmd() {
        const d = new Date();
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }
    function monthEnd(y, m0) { // m0 = 0..11
        const d = new Date(y, m0 + 1, 0);
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }
    function fmt(ymd) {
        if (!ymd) return '';
        return MONTHS[+ymd.substr(5, 2) - 1] + ' ' + (+ymd.substr(8, 2)) + ', ' + ymd.substr(0, 4);
    }
    // Whole calendar months from today (Oct 14 -> Oct 31 = 0, -> Nov 30 = 1).
    function monthsLeft(ymd, today) {
        const t = today || todayYmd();
        return (+ymd.substr(0, 4) - +t.substr(0, 4)) * 12 + (+ymd.substr(5, 2) - +t.substr(5, 2));
    }
    function yearPlus(n) {
        const d = new Date(); d.setFullYear(d.getFullYear() + n);
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }

    // ---- Product codes ------------------------------------------------------
    // GS1 check digit (EAN-8, UPC-A, EAN-13, GTIN-14): from the right, the
    // digits before the check digit are weighted 3, 1, 3, 1...
    function checkDigitOk(digits) {
        if (!/^\d{8,14}$/.test(digits)) return false;
        let sum = 0;
        for (let i = digits.length - 2, w = 3; i >= 0; i--, w = 4 - w) sum += +digits[i] * w;
        return (10 - sum % 10) % 10 === +digits[digits.length - 1];
    }
    // The product code as a GTIN-14: digits, left-padded with zeros.
    function gtinKey(code) {
        const g = String(code || '').replace(/\D/g, '');
        if (g.length < 8 || g.length > 14) return '';
        return g.padStart(14, '0');
    }

    // ---- GS1 parsing ------------------------------------------------------
    // Fixed-length Application Identifiers we may meet on medicine boxes;
    // anything else is variable length, ending at a GS separator (or the end).
    const FIXED = { '00': 18, '01': 14, '02': 14, '11': 6, '12': 6, '13': 6, '15': 6, '16': 6, '17': 6, '20': 2 };
    const VARIABLE2 = { '10': 1, '21': 1, '22': 1, '30': 1, '37': 1, '90': 1, '91': 1, '92': 1 };

    function yymmdd(v) {
        if (!/^\d{6}$/.test(v || '')) return null;
        const y = 2000 + +v.substr(0, 2), m = +v.substr(2, 2), d = +v.substr(4, 2);
        if (m < 1 || m > 12) return null;
        if (d === 0) return monthEnd(y, m - 1); // "00" = the end of that month
        const last = new Date(y, m, 0).getDate();
        return d > last ? null : y + '-' + pad(m) + '-' + pad(d);
    }

    function parse(code) {
        let s = String(code || '').trim();
        if (!s) return null;
        s = s.replace(/^\][A-Za-z]\d/, '');             // symbology prefix (]d2, ]C1, ]Q3, ]E0)
        // An ordinary striped barcode (EAN-8, UPC-A, EAN-13, or a 14-digit
        // GTIN): only digits. Checked BEFORE the GS1 reading below, so an
        // EAN that happens to start with "17" or "10" is never read as an
        // expiry or a lot. A wrong check digit = a misread: refused.
        if (/^\d+$/.test(s) && [8, 12, 13, 14].indexOf(s.length) !== -1) {
            if (!checkDigitOk(s)) return null;
            return { gtin: gtinKey(s), expiry: null, lot: null, mfg: null, oneD: true, code: s };
        }
        s = s.replace(/<GS>|\{GS\}|\[GS\]|\|/gi, GS);   // scanners that spell the separator out
        const ai = {};
        if (s.indexOf('(') !== -1) {
            // Human-readable form: (01)04800361001234(17)280831(10)AMX24117
            const re = /\((\d{2,4})\)([^(]*)/g;
            let m;
            while ((m = re.exec(s))) ai[m[1]] = m[2].replace(new RegExp(GS, 'g'), '').trim();
        } else {
            let i = 0;
            while (i < s.length) {
                if (s[i] === GS) { i++; continue; }
                const two = s.substr(i, 2);
                let key = null, len = null;
                if (FIXED[two]) { key = two; len = FIXED[two]; }
                else if (VARIABLE2[two]) { key = two; }
                else if (/^(24[01]|71[0-5])$/.test(s.substr(i, 3))) { key = s.substr(i, 3); }
                else break;
                i += key.length;
                if (len) {
                    ai[key] = s.substr(i, len);
                    i += len;
                } else {
                    const end = s.indexOf(GS, i);
                    ai[key] = s.substring(i, end < 0 ? s.length : end);
                    i = end < 0 ? s.length : end + 1;
                }
            }
        }
        const out = {
            gtin: /^\d{14}$/.test(ai['01'] || '') ? ai['01'] : null,
            expiry: yymmdd(ai['17']),
            lot: (ai['10'] || '').replace(/[^\x20-\x7E]/g, '').trim().substr(0, 50) || null,
            mfg: yymmdd(ai['11']),
            oneD: false,
            code: null
        };
        if (out.gtin) out.code = out.gtin;
        return (out.gtin || out.expiry) ? out : null;
    }

    // ---- One row: Lot no. / Expiry / Source -------------------------------
    // opts: { lotCell, expCell, srcCell, shelf (months|null), knownLots
    //         ({LOT: ymd}), name, initial: {expiry, source, lot, gtin},
    //         onChange() }
    function Line(tr, opts) {
        this.tr = tr;
        this.o = opts;
        const init = opts.initial || {};
        this.expiry = init.expiry || null;
        this.source = init.source || null;
        this.gtin = init.gtin || null;
        this.suggested = false; // month / year suggested by "Read expiry from label", not confirmed yet
        this.ocrNote = '';
        // A draft saved before 2026-10-14 may have a typed date with no source:
        // it opens as a month / year pick of that date, to be checked again.
        if (this.expiry && this.source !== 'scanned') this.source = 'label';
        if (this.source === 'label' && this.expiry) {
            this.pick = { m: +this.expiry.substr(5, 2) - 1, y: +this.expiry.substr(0, 4) };
            this.expiry = monthEnd(this.pick.y, this.pick.m);
        } else {
            this.pick = { m: '', y: '' };
        }
        opts.lotCell.innerHTML = '<input type="text" class="ii-lot" maxlength="50" placeholder="optional" aria-label="Lot no."><em class="exp-sug-tag lot-sug" hidden>Read from label &middot; please check</em>';
        this.lotInput = opts.lotCell.querySelector('.ii-lot');
        this.lotTag = opts.lotCell.querySelector('.lot-sug');
        this.lotInput.value = init.lot || '';
        const self = this;
        this.lotInput.addEventListener('input', function (e) {
            if (e.isTrusted) self.markLot(false);
            self.changed();
        });
        this.render();
    }
    Line.prototype.lot = function () {
        const v = this.lotInput.value.trim();
        return v === '' ? null : v;
    };
    // The product code goes with the line whether the expiry was scanned or
    // picked (an ordinary barcode gives the code, the label the expiry).
    Line.prototype.value = function () {
        return { expiry_date: this.expiry || '', expiry_source: this.expiry ? this.source : '', lot_no: this.lot() || '', gtin: this.gtin || '' };
    };
    Line.prototype.flash = function () {
        this.tr.classList.remove('exp-just');
        void this.tr.offsetWidth;
        this.tr.classList.add('exp-just');
    };
    Line.prototype.setScanned = function (expiry, lot, gtin) {
        this.expiry = expiry;
        this.source = 'scanned';
        this.gtin = gtin || null;
        this.suggested = false;
        this.ocrNote = '';
        this.lotInput.value = lot || '';
        this.markLot(false);
        this.render();
        this.flash();
    };
    // An ordinary barcode: the product code only. The expiry stays as it is
    // (Not set on a new row) for the Month / Year pickers.
    Line.prototype.setProduct = function (gtin) {
        this.gtin = gtin || null;
        this.render();
        this.flash();
    };
    Line.prototype.monthSelect = function () {
        return this.o.expCell.querySelector('.exp-m');
    };
    Line.prototype.unpick = function () { // "Wrong date? Pick from label"
        this.expiry = null;
        this.source = null;
        this.gtin = null;
        this.suggested = false;
        this.pick = { m: '', y: '' };
        this.render();
    };
    Line.prototype.markLot = function (on) {
        this.lotInput.classList.toggle('is-ocr', on);
        this.lotTag.hidden = !on;
    };
    // "Read expiry from label": text from the camera (label-ocr.js) ->
    // Month / Year and Lot as SUGGESTIONS the inspector confirms.
    Line.prototype.applyLabelText = function (text) {
        const r = window.LabelOCR && window.LabelOCR.expiry ? window.LabelOCR.expiry(text) : null;
        const notes = [];
        const y0 = new Date().getFullYear();
        if (r && r.lot && this.source !== 'scanned') {
            this.lotInput.value = r.lot.substr(0, 50);
            this.markLot(true);
            notes.push('lot ' + esc(r.lot));
        }
        if (!r || r.month === null) {
            this.ocrNote = '<span class="w">&#9888; Couldn\'t find an expiry date next to EXP on the label' + (notes.length ? ' (filled in the ' + notes.join('') + ': please check)' : '') + '. Pick the month and year from the box.</span>';
        } else {
            const end = monthEnd(r.year, r.month);
            const said = esc(MONTHS[r.month] + ' ' + r.year);
            if (end < todayYmd()) {
                // Never filled in by itself: an expired box must be looked at.
                this.ocrNote = '<span class="b">&#9888; The label reads EXP ' + said + ' &mdash; already expired. Not filled in: check the box. If it really is expired, set the condition to "Expired / Near expiry".</span>';
            } else if (r.year > y0 + 9) {
                this.ocrNote = '<span class="b">&#9888; The label reads EXP ' + said + ', too far away to be right. Check the box and pick the month and year.</span>';
            } else {
                this.pick = { m: r.month, y: r.year };
                this.expiry = end;
                this.source = 'label';
                this.suggested = true;
                this.ocrNote = '';
            }
        }
        this.render();
        if (this.suggested) this.flash();
    };
    Line.prototype.render = function () {
        const self = this, cell = this.o.expCell;
        this.lotInput.readOnly = this.source === 'scanned';
        this.lotInput.title = this.source === 'scanned' ? 'Read from the box' : '';
        if (this.source === 'scanned' && this.expiry) {
            cell.innerHTML = '<input type="text" class="ii-exp-ro" readonly tabindex="-1" value="' + esc(fmt(this.expiry)) + '" aria-label="Expiry">' +
                '<a href="#" class="exp-unpick">Wrong date? Pick from label</a><span class="exp-flag"></span>';
            cell.querySelector('.exp-unpick').addEventListener('click', function (e) { e.preventDefault(); self.unpick(); });
        } else {
            // 2026-10-17: the year list starts at THIS year - an expiry in a
            // past year can't be picked (the server ignores one too).
            const y0 = new Date().getFullYear();
            if (self.pick.y !== '' && +self.pick.y < y0) { // an old draft pick
                self.pick = { m: self.pick.m, y: '' };
                self.expiry = null;
                self.source = null;
            }
            let years = '';
            for (let y = y0; y <= y0 + 9; y++) years += '<option value="' + y + '"' + (+self.pick.y === y ? ' selected' : '') + '>' + y + '</option>';
            const ocr = !this.expiry && window.LabelOCR && window.LabelOCR.expiry && this.o.readLabel !== false;
            cell.innerHTML = '<div class="exp-my' + (this.suggested ? ' is-ocr' : '') + '"><select class="exp-m" aria-label="Expiry month"><option value="">Month</option>' +
                MONTHS.map(function (m, k) { return '<option value="' + k + '"' + (self.pick.m !== '' && +self.pick.m === k ? ' selected' : '') + '>' + m + '</option>'; }).join('') +
                '</select><select class="exp-y" aria-label="Expiry year"><option value="">Year</option>' + years + '</select></div>' +
                (this.suggested ? '<span class="exp-sug"><em class="exp-sug-tag">Read from label &middot; please check</em><button type="button" class="exp-sug-ok">&#10003; Matches the box</button></span>' : '') +
                (ocr ? '<button type="button" class="exp-ocr" title="Optional: reads the EXP date and LOT from a photo of the box">&#128247; Read expiry from label</button>' : '') +
                (this.ocrNote ? '<span class="exp-flag exp-ocr-note">' + this.ocrNote + '</span>' : '') +
                '<span class="exp-flag"></span>';
            const ms = cell.querySelector('.exp-m'), ys = cell.querySelector('.exp-y');
            const pickChanged = function () {
                self.pick = { m: ms.value, y: ys.value };
                self.suggested = false; // chosen by the inspector now
                self.ocrNote = '';
                if (ms.value !== '' && ys.value !== '') {
                    self.expiry = monthEnd(+ys.value, +ms.value);
                    self.source = 'label';
                } else {
                    self.expiry = null;
                    self.source = null;
                }
                self.render();
                const again = self.o.expCell.querySelector(this === ms ? '.exp-m' : '.exp-y');
                if (again) again.focus();
            };
            ms.addEventListener('change', pickChanged);
            ys.addEventListener('change', pickChanged);
            const ok = cell.querySelector('.exp-sug-ok');
            if (ok) ok.addEventListener('click', function () {
                self.suggested = false;
                self.markLot(false);
                self.render();
                const m = self.monthSelect();
                if (m) m.focus();
            });
            const btn = cell.querySelector('.exp-ocr');
            if (btn) btn.addEventListener('click', function () {
                window.LabelOCR.open({
                    title: 'Read expiry from label',
                    tip: 'Hold the side of the box with the EXP date and LOT number facing the camera.',
                    orType: 'pick the month and year from the box',
                    onText: function (text) { self.applyLabelText(text); }
                });
            });
        }
        this.changed(true);
    };
    // The check under the date + the Source pill. Returns the problem that
    // blocks sending (null = none). $dateChanged: also re-pick the condition.
    Line.prototype.check = function () {
        const flag = this.o.expCell.querySelector('.exp-flag:not(.exp-ocr-note)');
        const shelf = this.o.shelf;
        let problem = null, html = '';
        if (!this.expiry) {
            problem = 'no expiry yet - scan the box or pick the month / year from its label';
        } else {
            const left = monthsLeft(this.expiry);
            const lot = this.lot();
            const onRecord = lot && this.o.knownLots ? this.o.knownLots[lot.toUpperCase()] : null;
            if (this.expiry < todayYmd()) {
                html = '<span class="b">&#10005; Already expired &mdash; not added to stock</span>';
            } else if (shelf && left > shelf) {
                problem = 'the expiry (' + fmt(this.expiry) + ') is ' + left + ' months away - longer than its ' + shelf + '-month shelf life. Check the box: the scan or the month / year picked may be wrong';
                html = '<span class="b">&#10005; Longer than its ' + shelf + '-month shelf life &mdash; check the box</span>';
            } else if (onRecord && onRecord !== this.expiry) {
                problem = 'lot ' + lot + ' is already in stock with expiry ' + fmt(onRecord) + ' - check the box';
                html = '<span class="b">&#10005; Lot ' + esc(lot) + ' is on record as ' + esc(fmt(onRecord)) + '</span>';
            } else if (this.expiry < yearPlus(1)) {
                html = '<span class="w">&#9888; Under 12 months left &mdash; flagged as short expiry</span>';
            } else {
                html = '<span class="g">&#10003; Within shelf life' + (shelf ? ' (' + shelf + ' mo)' : '') + '</span>';
            }
            // A date read by the camera is only a suggestion until confirmed.
            if (!problem && this.suggested) {
                problem = 'the expiry (' + MONTHS[+this.expiry.substr(5, 2) - 1] + ' ' + this.expiry.substr(0, 4) + ') was read from the label - check it against the box and press "Matches the box", or pick the month / year';
            }
        }
        if (flag) flag.innerHTML = html;
        const src = this.expiry ? (this.source === 'scanned' ? ['Scanned', 'src-scan'] : ['Picked from label', 'src-pick']) : ['Not set', 'src-none'];
        this.o.srcCell.innerHTML = '<span class="exp-src ' + src[1] + '">' + src[0] + '</span>';
        return problem;
    };
    Line.prototype.changed = function (dateChanged) {
        this.check();
        if (this.o.onChange) this.o.onChange(this, !!dateChanged);
    };
    // Condition to use for this expiry: past -> expired, under 12 months ->
    // short expiry, back to good once neither (same as before 2026-10-14).
    Line.prototype.conditionFor = function (current) {
        if (!this.expiry) return current;
        if (this.expiry < todayYmd()) return 'expired';
        if (this.expiry < yearPlus(1) && (current === 'good' || current === 'expired')) return 'short_expiry';
        if (this.expiry >= yearPlus(1) && (current === 'short_expiry' || current === 'expired')) return 'good';
        return current;
    };

    // ---- The "Scan a box" field ------------------------------------------
    // 2026-12-09: every scan gets visible feedback right under the box.
    //   bar = ExpiryScan.scanBar(input, handler, { result, failHint, isKnown })
    //   handler(code, via) -> false when the code can't be used (the bar
    //                         shows the red line); anything else = read.
    //   result: the page's message box - its first sentence is repeated on
    //           the green "Read" line.  failHint: "Try again or ...".
    //   isKnown(gtin14): true when the page already knows that product code
    //           (camera reads of an unknown code are checked first).
    //   bar.camera() opens the webcam scanner through the same handler.
    // A USB scanner "types" the code: Enter ends it, and so does a pause -
    // 8-14 digits typed at scanner speed (no gap over 60 ms) count as one
    // complete scan 200 ms after the last digit, for scanners set up with
    // no Enter. Slow (hand) typing still needs Enter.
    const MUTE_KEY = 'gabaymed.scanMute';
    let audio = null;
    function muted() {
        try { return window.localStorage.getItem(MUTE_KEY) === '1'; } catch (e) { return false; }
    }
    function beep(good) {
        if (muted()) return;
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            audio = audio || new Ctx();
            if (audio.state === 'suspended') audio.resume();
            const t = audio.currentTime, o = audio.createOscillator(), g = audio.createGain();
            o.type = good ? 'sine' : 'square';
            o.frequency.value = good ? 1046 : 220;
            g.gain.setValueAtTime(0.0001, t);
            g.gain.exponentialRampToValueAtTime(good ? 0.18 : 0.12, t + 0.01);
            g.gain.exponentialRampToValueAtTime(0.0001, t + (good ? 0.12 : 0.3));
            o.connect(g); g.connect(audio.destination);
            o.start(t); o.stop(t + (good ? 0.13 : 0.32));
        } catch (e) { /* no sound is fine */ }
    }
    // Why a code was refused, for the red line.
    function failReason(code) {
        const s = String(code || '').trim().replace(/^\][A-Za-z]\d/, '');
        if (/^\d+$/.test(s) && [8, 12, 13, 14].indexOf(s.length) !== -1) return 'check digit wrong';
        return 'not a product barcode';
    }
    function shown(code) {
        return String(code || '').replace(/[\x00-\x1f\x7f]/g, ' ').trim().substr(0, 60);
    }
    function isField(el) {
        return !!el && el !== document.body && (/^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName) || el.isContentEditable);
    }

    function scanBar(input, handler, opts) {
        opts = opts || {};
        const row = input.closest('.exp-scan-row') || input.parentNode;
        const fb = document.createElement('div');
        fb.className = 'exp-scan-fb';
        fb.innerHTML = '<p class="exp-scan-status" role="status" aria-live="polite">Ready: scan a box, or type the number under the barcode and press Enter.</p>' +
            '<button type="button" class="exp-scan-mute" aria-pressed="false"></button>' +
            '<div class="exp-scan-log" hidden><b>Last scans</b><ol></ol></div>';
        row.parentNode.insertBefore(fb, row.nextSibling);
        const status = fb.querySelector('.exp-scan-status');
        const muteBtn = fb.querySelector('.exp-scan-mute');
        const logBox = fb.querySelector('.exp-scan-log'), logList = logBox.querySelector('ol');
        const log = [];
        const showMute = function () {
            const m = muted();
            muteBtn.innerHTML = m ? '&#128263; Sound off' : '&#128266; Sound on';
            muteBtn.title = m ? 'Beep after each scan: off (click to turn on)' : 'Beep after each scan: on (click to mute)';
            muteBtn.setAttribute('aria-pressed', m ? 'true' : 'false');
        };
        muteBtn.addEventListener('click', function () {
            try { window.localStorage.setItem(MUTE_KEY, muted() ? '0' : '1'); } catch (e) {}
            showMute();
            input.focus({ preventScroll: true });
        });
        showMute();

        let flashT = null;
        function say(kind, html) { // kind: ok | bad | wait | info
            status.className = 'exp-scan-status ' + kind;
            status.innerHTML = html;
            if (kind === 'ok' || kind === 'bad') {
                input.classList.remove('scan-ok', 'scan-bad');
                void input.offsetWidth;
                input.classList.add(kind === 'ok' ? 'scan-ok' : 'scan-bad');
                clearTimeout(flashT);
                flashT = setTimeout(function () { input.classList.remove('scan-ok', 'scan-bad'); }, 900);
                beep(kind === 'ok');
            }
        }
        function remember(code, good) {
            const d = new Date();
            log.unshift({ t: pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds()), code: shown(code), good: good });
            log.length = Math.min(log.length, 5);
            logList.innerHTML = log.map(function (x) {
                return '<li class="' + (x.good ? 'ok' : 'bad') + '"><time>' + x.t + '</time> <code>' + esc(x.code) + '</code> ' + (x.good ? '&#10003;' : '&#10007;') + '</li>';
            }).join('');
            logBox.hidden = false;
        }
        // The first sentence of the page's message ("Barcode found: X." /
        // "Which medicine is this box?") for the green line.
        function resultText() {
            const box = opts.result;
            if (!box || box.hidden) return '';
            const t = box.innerText.replace(/\s+/g, ' ').replace(/^[✓✔]\s*/, '').trim();
            const ask = t.match(/Which (medicine|one) is this box\?/);
            if (ask) return ask[0];
            const first = t.match(/^.*?[.?!](\s|$)/);
            return (first ? first[0] : t).trim().substr(0, 110);
        }
        function run(code, via) {
            dropPanel();
            const raw = String(code || '');
            if (!raw.trim()) return;
            let r;
            try {
                r = handler(raw, via || 'scanner');
            } catch (err) {
                console.error('[ExpiryScan] scanner error while handling', JSON.stringify(raw), err);
                remember(raw, false);
                say('bad', '&#10007; Scanner error, please refresh (Ctrl+F5).');
                return;
            }
            remember(raw, r !== false);
            if (r === false) {
                say('bad', '&#10007; Couldn\'t read that code (' + failReason(raw) + '). Try again or ' + esc(opts.failHint || 'pick the medicine on the left') + '.');
            } else {
                const res = resultText();
                say('ok', '&#10003; Read: <b>' + esc(shown(raw)) + '</b>' + (res ? ' &middot; ' + esc(res) : ''));
            }
            // Back to the Scan box for the next box - unless the scan (or the
            // user) put the cursor in another field (Quantity, the search...).
            setTimeout(function () {
                if (!isField(document.activeElement) && !document.querySelector('.exp-cam-overlay')) input.focus({ preventScroll: true });
            }, 0);
        }

        let timer = null, lastAt = 0, slow = false, prevLen = 0;
        function take(via) {
            clearTimeout(timer);
            timer = null;
            const v = input.value;
            input.value = '';
            prevLen = 0;
            run(v, via);
        }
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                take('enter');
            }
        });
        input.addEventListener('input', function () {
            const now = Date.now(), len = input.value.length;
            if (prevLen === 0) slow = false;              // a new code starts
            else if (now - lastAt > 60) slow = true;      // a human-speed gap
            lastAt = now;
            prevLen = len;
            clearTimeout(timer);
            timer = null;
            if (!slow && /^\d{8,14}$/.test(input.value.trim())) timer = setTimeout(function () { take('scanner'); }, 200);
        });
        const btn = row.querySelector('[data-scan-go]');
        if (btn) btn.addEventListener('click', function () { take('enter'); });

        // ---- Camera reads (2026-12-09) ----
        // A camera read is only used after the camera saw the SAME code 3
        // times in a row (camera() below). A code the page doesn't know yet
        // (opts.isKnown(gtin14) false) would make a NEW link, so its digits
        // are shown big first: "Is this the number printed under the
        // barcode?" - Yes uses it, Rescan opens the camera again. Known codes
        // go straight through.
        let panel = null;
        function dropPanel() {
            if (panel) { panel.remove(); panel = null; }
        }
        function grouped(d) { // as printed under an EAN-13 / UPC-A barcode
            if (d.length === 13) return d[0] + ' ' + d.substr(1, 6) + ' ' + d.substr(7);
            if (d.length === 12) return d[0] + ' ' + d.substr(1, 5) + ' ' + d.substr(6, 5) + ' ' + d[11];
            return d;
        }
        function fromCamera(text) {
            const g = parse(text);
            const key = g ? gtinKey(g.gtin) : '';
            if (!g || !key || typeof opts.isKnown !== 'function' || opts.isKnown(key)) {
                run(text, 'camera');
                return;
            }
            const digits = g.oneD ? g.code : key;
            dropPanel();
            panel = document.createElement('div');
            panel.className = 'exp-scan-confirm';
            panel.setAttribute('role', 'group');
            panel.setAttribute('aria-label', 'Check the number the camera read');
            panel.innerHTML = '<div class="exp-confirm-digits">' + esc(grouped(digits)) + '</div>' +
                '<p>Is this the number printed under the barcode?</p>' +
                '<div class="exp-confirm-acts"><button type="button" class="btn btn-primary" data-yes>&#10003; Yes</button>' +
                '<button type="button" class="btn btn-secondary" data-rescan>Rescan</button></div>';
            fb.insertBefore(panel, status.nextSibling);
            say('wait', '&#128247; The camera read a code this page doesn\'t know yet &mdash; check it before it is linked to a medicine.');
            panel.querySelector('[data-yes]').addEventListener('click', function () {
                dropPanel();
                run(text, 'camera');
            });
            panel.querySelector('[data-rescan]').addEventListener('click', function () {
                dropPanel();
                openCamera();
            });
            panel.querySelector('[data-yes]').focus({ preventScroll: true });
        }
        function openCamera() {
            dropPanel();
            let got = false;
            say('wait', '&#128247; Looking for a barcode&hellip; hold it flat, in good light.');
            camera(function (text) {
                got = true;
                fromCamera(text);
            }, function (why) {
                if (got) return;
                if (why === 'type') {
                    say('info', 'Type the number printed under the barcode, then press Enter.');
                    input.focus();
                } else {
                    say('info', 'Camera closed &mdash; no code was read.');
                }
            }, function (n) {
                say('wait', '&#128247; Hold still&hellip; ' + n + '/3');
            });
        }
        // A scanner / typed code while the check is open: that one wins.
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter') dropPanel(); });
        input.addEventListener('input', dropPanel);

        return {
            run: run,
            say: say,
            camera: openCamera
        };
    }

    // ---- Webcam scanner (backup for no USB scanner) -----------------------
    // Reads EAN-13, UPC-A and Code 128 barcodes and the square 2D codes
    // (DataMatrix, QR). NOT EAN-8 / UPC-E (2026-12-09): a laptop camera read
    // part of an EAN-13 (4806520350771) as the EAN-8 "05177110", whose check
    // digit happened to be right - short codes are what partial reads of
    // longer barcodes look like. Any 8-or-fewer-digit read is ignored here;
    // the USB scanner and typing still take 8-digit codes.
    // A code counts only when the SAME code is read 3 times in a row within
    // 2 seconds (onProgress(1 | 2) meanwhile). The highest resolution the
    // camera offers (at least 1280 x 720 when it can), and a wide, low scan
    // box (80% x 35%) that suits a striped barcode.
    //   camera(onCode(text), onClose(why: 'close' | 'type' | 'read'), onProgress(n))
    const NEED = 3, WITHIN_MS = 2000;
    let cam = null;
    function camera(onCode, onClose, onProgress) {
        const box = document.createElement('div');
        box.className = 'exp-cam-overlay';
        box.innerHTML = '<div class="exp-cam" role="dialog" aria-label="Scan with the camera">' +
            '<div class="exp-cam-head"><b>Hold the barcode or the square code inside the frame</b><button type="button" class="btn btn-secondary btn-sm" data-close>Close</button></div>' +
            '<p class="exp-cam-tip">Hold 15&ndash;20 cm away &middot; barcode lines vertical &middot; good light &middot; keep still</p>' +
            '<div id="expCamView" class="exp-cam-view"></div>' +
            '<p class="exp-cam-msg" aria-live="polite">Starting the camera&hellip;</p>' +
            '<a href="#" class="exp-cam-type" data-type>Type the number instead</a></div>';
        document.body.appendChild(box);
        const msg = box.querySelector('.exp-cam-msg');
        let closed = false, done = false;
        const close = function (why) {
            if (closed) return;
            closed = true;
            const c = cam; cam = null;
            if (c) {
                // stop() throws (not just rejects) when the camera never started.
                try { c.stop().catch(function () {}).then(function () { try { c.clear(); } catch (e) {} }); }
                catch (e) { try { c.clear(); } catch (e2) {} }
            }
            box.remove();
            if (onClose) onClose(why || 'close');
        };
        box.querySelector('[data-close]').addEventListener('click', function () { close('close'); });
        box.querySelector('[data-type]').addEventListener('click', function (e) { e.preventDefault(); close('type'); });
        box.addEventListener('click', function (e) { if (e.target === box) close('close'); });
        if (!window.isSecureContext) {
            msg.innerHTML = 'The browser only allows the camera on <b>localhost</b> or <b>https://</b>. Open GabayMed on this computer (localhost), or use the USB scanner / type the number.';
            return;
        }
        if (!window.Html5Qrcode) {
            msg.textContent = 'The camera scanner did not load (assets/js/html5-qrcode.min.js). Use the USB scanner or type the number.';
            return;
        }
        const F = window.Html5QrcodeSupportedFormats || {};
        const formats = ['EAN_13', 'UPC_A', 'CODE_128', 'DATA_MATRIX', 'QR_CODE'].map(function (k) { return F[k]; }).filter(function (v) { return v !== undefined; });
        const looking = 'Looking for a barcode… hold it flat, in good light.';

        let streak = { code: null, n: 0, t0: 0 };
        function onRead(text, result) {
            if (done || closed) return;
            const fmtName = (result && result.result && result.result.format && result.result.format.formatName) || '';
            const s = String(text || '').trim();
            if (/^(EAN_8|UPC_E)$/.test(fmtName) || (/^\d+$/.test(s) && s.length <= 8)) {
                streak = { code: null, n: 0, t0: 0 };
                msg.textContent = 'Ignored a short code (' + s + ') — it is usually part of a longer barcode. Hold the whole barcode inside the frame.';
                return;
            }
            const now = Date.now();
            if (s !== streak.code || now - streak.t0 > WITHIN_MS) streak = { code: s, n: 1, t0: now };
            else streak.n++;
            if (streak.n < NEED) {
                msg.textContent = 'Hold still… ' + streak.n + '/' + NEED;
                if (onProgress) onProgress(streak.n);
                return;
            }
            done = true;
            close('read');
            onCode(s);
        }

        // At least 1280 x 720 if the camera can; any resolution if it can't.
        const sizes = [
            { width: { min: 1280, ideal: 1920 }, height: { min: 720, ideal: 1080 } },
            { width: { ideal: 1920 }, height: { ideal: 1080 } }
        ];
        function start(k) {
            try {
                cam = new window.Html5Qrcode('expCamView', { formatsToSupport: formats, verbose: false, experimentalFeatures: { useBarCodeDetectorIfSupported: true } });
                cam.start({ facingMode: 'environment' }, {
                    fps: 15,
                    qrbox: function (w, h) {
                        return { width: Math.max(120, Math.floor(w * 0.8)), height: Math.max(80, Math.floor(h * 0.35)) };
                    },
                    videoConstraints: Object.assign({ facingMode: { ideal: 'environment' } }, sizes[k])
                }, onRead, function () {}).then(function () {
                    if (!done && !closed && streak.n === 0) msg.textContent = looking;
                }).catch(function (err) {
                    if (closed) return;
                    if (k + 1 < sizes.length) {
                        const c = cam; cam = null;
                        try { c.clear(); } catch (e) {}
                        start(k + 1);
                        return;
                    }
                    msg.textContent = 'Could not open the camera (' + (err && err.message ? err.message : err) + '). Allow camera access, or use the USB scanner / type the number.';
                });
            } catch (err) {
                console.error('[ExpiryScan] camera error', err);
                msg.textContent = 'Scanner error, please refresh (Ctrl+F5).';
            }
        }
        start(0);
    }

    window.ExpiryScan = { MONTHS: MONTHS, parse: parse, gtinKey: gtinKey, checkDigitOk: checkDigitOk, fmt: fmt, monthsLeft: monthsLeft, monthEnd: monthEnd, Line: Line, scanBar: scanBar, camera: camera, failReason: failReason, beep: beep, esc: esc };
})();
