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

    // ---- Dates: the hospital's calendar (Asia/Manila) ---------------------
    // "Today" is the date in Manila (as the server, config/db.php), whatever
    // the computer's own time zone is.
    function todayYmd() {
        try {
            return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
        } catch (e) {
            const d = new Date();
            return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        }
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
    // Today + n months (Manila), the day kept or the month's last day.
    function monthsPlus(n) {
        const t = todayYmd();
        const total = +t.substr(0, 4) * 12 + (+t.substr(5, 2) - 1) + n;
        const y = Math.floor(total / 12), m0 = total % 12;
        const last = new Date(y, m0 + 1, 0).getDate();
        return y + '-' + pad(m0 + 1) + '-' + pad(Math.min(+t.substr(8, 2), last));
    }
    function yearPlus(n) { return monthsPlus(12 * n); }
    // Calendar days from today (Manila) to the date (negative = past).
    function daysUntil(ymd) {
        const t = todayYmd();
        return Math.round((Date.UTC(+ymd.substr(0, 4), +ymd.substr(5, 2) - 1, +ymd.substr(8, 2)) - Date.UTC(+t.substr(0, 4), +t.substr(5, 2) - 1, +t.substr(8, 2))) / 86400000);
    }
    // Short-expiry minimum: under this many months left is flagged (12 for
    // donations and deliveries - includes/expiry_scan.php EXPIRY_SHORT_MONTHS,
    // passed in by the pages with setRules()).
    const RULES = { shortMonths: 12 };
    function setRules(r) {
        if (r && +r.shortMonths > 0) RULES.shortMonths = +r.shortMonths;
    }
    function shortLimit() { return monthsPlus(RULES.shortMonths); }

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

    // ---- GS1 parsing (2026-12-09: one parser for every input) --------------
    // Camera, USB scanner and typed text all go through parse():
    //   - a symbology identifier in front is dropped: ]C1 (GS1-128), ]e0
    //     (GS1 DataBar), ]d2 (GS1 DataMatrix), ]Q3 (GS1 QR), ]E0 (EAN)...
    //   - the group separator: the real GS character (\x1d), or spelled out
    //     by the scanner (<GS>, {GS}, [GS], |, the visible symbol U+241D)
    //   - the bracket text form "(01)...(17)...(10)..." (also what GS1
    //     DataBar Expanded gives) and the raw concatenated form
    //     "01...17...10..." (GS1-128 / DataMatrix)
    //   - AI 17 (expiry) YYMMDD: day "00" = the last day of that month; an
    //     impossible date (month 13, Feb 30) makes the WHOLE code refused -
    //     a wrong expiry must never be filled in.
    // Plain digits of an EAN-8 / UPC-A / EAN-13 / GTIN-14 length are read
    // FIRST as an ordinary barcode (check digit tested), so an EAN that
    // starts with "17" or "10" is never read as an expiry or a lot.
    const FIXED2 = { '00': 18, '01': 14, '02': 14, '03': 14, '11': 6, '12': 6, '13': 6, '15': 6, '16': 6, '17': 6, '20': 2 };
    // The AI starting at s[i]: { key, len (null = variable, ends at GS) } or null.
    function aiAt(s, i) {
        const two = s.substr(i, 2), three = s.substr(i, 3), four = s.substr(i, 4);
        if (FIXED2[two]) return { key: two, len: FIXED2[two] };
        if (/^(10|21|22|30|37|9\d)$/.test(two)) return { key: two, len: null };
        if (/^41[0-7]$/.test(three)) return { key: three, len: 13 };
        if (/^(24[0-3]|25[0-4]|40[0-3]|42[0-7]|71[0-5])$/.test(three)) return { key: three, len: null };
        if (/^3[1-6]\d\d$/.test(four)) return { key: four, len: 6 };      // weights / measures
        if (four === '7003') return { key: four, len: 10 };                // expiry date + time
        if (/^(7001|8005)$/.test(four)) return { key: four, len: four === '7001' ? 13 : 6 };
        if (/^(70\d\d|80\d\d)$/.test(four)) return { key: four, len: null };
        return null;
    }
    function yymmdd(v) {
        if (!/^\d{6}$/.test(v || '')) return null;
        const y = 2000 + +v.substr(0, 2), m = +v.substr(2, 2), d = +v.substr(4, 2);
        if (m < 1 || m > 12) return null;
        if (d === 0) return monthEnd(y, m - 1); // "00" = the end of that month
        const last = new Date(y, m, 0).getDate();
        return d > last ? null : y + '-' + pad(m) + '-' + pad(d);
    }
    function clean(v) {
        return String(v || '').replace(/[^\x20-\x7E]/g, '').trim();
    }

    // -> { g: result or null, why: '' or the reason it was refused }
    function parseDetail(code) {
        let s = String(code || '').trim();
        if (!s) return { g: null, why: 'empty' };
        s = s.replace(/^\][A-Za-z][0-9A-Za-z]/, '');                 // symbology identifier
        s = s.replace(/<GS>|\{GS\}|\[GS\]|\||␝/gi, GS);         // spelled-out separators
        s = s.replace(/^[\x1d\s]+|[\x1d\s]+$/g, '');                 // leading FNC1 / trailing GS
        if (/^\d+$/.test(s) && [8, 12, 13, 14].indexOf(s.length) !== -1) {
            if (!checkDigitOk(s)) return { g: null, why: 'check digit wrong' };
            return { g: { gtin: gtinKey(s), expiry: null, lot: null, mfg: null, oneD: true, code: s }, why: '' };
        }
        const ai = {};
        if (/^\(\d{2,4}\)/.test(s)) {
            // Bracket form: (01)04800361001234(17)280831(10)AMX24117
            const re = /\((\d{2,4})\)([^(]*)/g;
            let m;
            while ((m = re.exec(s))) ai[m[1]] = m[2].split(GS).join('').trim();
        } else if (/^\d{2}/.test(s)) {
            let i = 0;
            while (i < s.length) {
                if (s[i] === GS) { i++; continue; }
                const a = aiAt(s, i);
                if (!a || ai[a.key] !== undefined) break; // unknown, or the same AI twice: a misread - stop
                i += a.key.length;
                if (a.len) {
                    ai[a.key] = s.substr(i, a.len);
                    i += a.len;
                } else {
                    const end = s.indexOf(GS, i);
                    ai[a.key] = s.substring(i, end < 0 ? s.length : end);
                    i = end < 0 ? s.length : end + 1;
                }
            }
        }
        // A scanner that drops the GS after a lot: "...10LOT1217280831" -
        // the lot swallowed (17)YYMMDD. Split it back off when it is a real date.
        if (ai['10'] && !ai['17']) {
            const t = /^(.+?)17(\d{6})$/.exec(ai['10']);
            if (t && yymmdd(t[2])) { ai['10'] = t[1]; ai['17'] = t[2]; }
        }
        const gtin = /^\d{14}$/.test(ai['01'] || '') ? ai['01'] : null;
        if (gtin && !checkDigitOk(gtin)) return { g: null, why: 'check digit wrong' };
        let expiry = null;
        if (ai['17'] !== undefined) {
            expiry = yymmdd(ai['17']);
            if (!expiry) return { g: null, why: 'the expiry in the code (17)' + clean(ai['17']) + ' is not a real date' };
        }
        const out = {
            gtin: gtin,
            expiry: expiry,
            lot: clean(ai['10']).substr(0, 50) || null,
            mfg: yymmdd(ai['11']),
            oneD: false,
            code: gtin
        };
        if (!out.gtin && !out.expiry) return { g: null, why: 'not a product barcode' };
        return { g: out, why: '' };
    }
    function parse(code) { return parseDetail(code).g; }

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
        this.readOut = null; // 2026-12-10: what "Read expiry from label" found, waiting for "Matches the box"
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
        this.readOut = null;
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
    // a result panel under the pickers (2026-12-10):
    //   Expiry: May 2028 ✓ · Lot: 5D122 (check: could be 50122) · Mfd: May 2025 (not used)
    // with "What the camera read" (the raw text). NOTHING is filled until
    // the inspector presses "✓ Matches the box": then only the Month / Year
    // and the Lot box. Low-confidence values (a month digit corrected, no
    // EXP word, a letter that may be a digit in the lot) are amber.
    // opts.quiet (the automatic read after a camera scan): the panel only
    // shows when an EXPIRY was found (2026-12-18). That photo is usually the
    // barcode side, which has no Lot / Exp lines, so anything else it reads
    // is noise: a short note then points to "Read expiry from label".
    // A lot is only filled into an empty Lot box - never over one the
    // inspector typed. An expired or too-far date is shown, never filled.
    Line.prototype.applyLabelText = function (text, opts) {
        opts = opts || {};
        // opts.result: the voted reading from label-ocr.js (else the text is parsed here).
        const r = opts.result || (window.LabelOCR && window.LabelOCR.expiry ? window.LabelOCR.expiry(text) : null);
        this.ocrNote = '';
        if (opts.quiet && !(r && r.expiry)) {
            this.readOut = null;
            this.ocrNote = '<span class="i">The barcode side has no expiry date. Turn the box to the Lot / Exp. lines and press &ldquo;Read expiry from label&rdquo;, or pick the month and year.</span>';
            this.render();
            return;
        }
        this.readOut = {
            r: r || { expiry: null, mfd: null, lot: null, lotInfo: null, rejected: [] },
            raw: String(text || '').trim(),
            lot: r && r.lotInfo ? { value: r.lotInfo.value, alt: r.lotInfo.alt, ambiguous: r.lotInfo.ambiguous.slice() } : null
        };
        this.render();
        this.flash();
    };
    // What "Matches the box" would fill: the date (if usable) and the lot
    // (if the Lot box is still empty).
    Line.prototype.readUse = function () {
        const o = this.readOut, e = o ? o.r.expiry : null;
        let date = null, dateWhy = '';
        if (e) {
            const end = monthEnd(e.year, e.month);
            if (end < todayYmd()) dateWhy = 'expired';
            else if (e.year > +todayYmd().substr(0, 4) + 9) dateWhy = 'far';
            else date = { m: e.month, y: e.year, end: end };
        }
        const lot = o && o.lot && this.source !== 'scanned' && this.lotInput.value.trim() === '' ? o.lot.value : null;
        return { date: date, dateWhy: dateWhy, lot: lot };
    };
    Line.prototype.readHtml = function () {
        const o = this.readOut, r = o.r, use = this.readUse();
        const show = function (d) { return MONTHS[d.month] + ' ' + d.year; };
        const parts = [];
        if (r.expiry) {
            const said = esc(show(r.expiry));
            if (use.dateWhy === 'expired') parts.push('<span class="rd-bad">Expiry: ' + said + ' &mdash; already expired, not filled in. If it really is expired, set the condition to &ldquo;Expired / Near expiry&rdquo;.</span>');
            else if (use.dateWhy === 'far') parts.push('<span class="rd-bad">Expiry: ' + said + ' &mdash; too far away to be right, not filled in</span>');
            else if (r.expiry.low) parts.push('<span class="rd-low">Expiry: ' + said + ' <small>(check: ' + esc(r.expiry.why) + ')</small></span>');
            else parts.push('<span class="rd-ok">Expiry: ' + said + ' &#10003;</span>');
        } else {
            const rej = (r.rejected || [])[0];
            parts.push('<span class="rd-bad">Expiry: not found' + (rej ? ' <small>(read ' + esc(show(rej)) + ': ' + esc(rej.why) + ')</small>' : '') + '</span>');
        }
        if (o.lot) {
            const marked = o.lot.value.split('').map(function (c, i) { return o.lot.ambiguous.indexOf(i) !== -1 ? '<mark class="rd-amb">' + esc(c) + '</mark>' : esc(c); }).join('');
            const kept = this.source === 'scanned' ? ' <small>(scanned lot kept)</small>' : (!use.lot && this.lotInput.value.trim() !== '' && this.lotInput.value.trim().toUpperCase() !== o.lot.value ? ' <small>(Lot box already filled, not changed)</small>' : '');
            parts.push(o.lot.alt ?
                '<span class="rd-low">Lot: ' + marked + ' <small>(check: could be <button type="button" class="rd-alt" title="Use this instead">' + esc(o.lot.alt) + '</button>)</small>' + kept + '</span>' :
                '<span class="rd-ok">Lot: ' + marked + '</span>' + kept);
        }
        if (r.mfd) parts.push('<span class="rd-mfd">Mfd: ' + esc(show(r.mfd)) + ' (not used)</span>');
        const can = use.date || use.lot;
        return '<div class="exp-read" role="status"><div class="exp-read-h">Read from the label &middot; check against the box</div>' +
            '<div class="exp-read-l">' + parts.join(' <span class="rd-dot">&middot;</span> ') + '</div>' +
            '<div class="exp-read-acts">' + (can ? '<button type="button" class="exp-sug-ok rd-yes">&#10003; Matches the box</button>' : '') +
            (!r.expiry ? '<button type="button" class="exp-ocr rd-retry">&#128247; Try again</button>' : '') +
            '<button type="button" class="rd-no">' + (can ? 'Not right' : 'Close') + '</button></div>' +
            '<details class="nm-raw rd-raw"><summary>What the camera read</summary><pre>' + esc(o.raw || '(no text)') + '</pre></details></div>';
    };
    // "✓ Matches the box": fill the Month / Year and the Lot box.
    Line.prototype.readConfirm = function () {
        const use = this.readUse();
        if (use.date) {
            this.pick = { m: use.date.m, y: use.date.y };
            this.expiry = use.date.end;
            this.source = 'label';
            this.suggested = false;
        }
        if (use.lot) {
            this.lotInput.value = use.lot.substr(0, 50);
            this.markLot(false);
        }
        this.readOut = null;
        this.ocrNote = use.date ? '' : '<span class="w">&#9888; Pick the expiry month and year from the box.</span>';
        this.render();
        this.flash();
    };
    // After a camera scan of a plain retail barcode (2026-12-09): the frame
    // the camera saw is read in the background (label-ocr.js, Tesseract in
    // a worker - the page and the next scan aren't held up) for EXP / LOT
    // text. Only a suggestion, as above; skipped once the inspector starts
    // picking the month / year themselves.
    Line.prototype.autoReadLabel = function (frame) {
        if (!frame || this.expiry || this.ocrBusy || !window.LabelOCR || !window.LabelOCR.read) return;
        const self = this;
        this.ocrBusy = true;
        this.ocrNote = '<span class="i">&#8987; Reading expiry from the label&hellip;</span>';
        this.render();
        const done = function (got) {
            const text = got && typeof got === 'object' ? got.text : got;
            self.ocrBusy = false;
            const picking = self.pick.m !== '' || self.pick.y !== '';
            if (self.expiry || picking || text === null) {
                self.ocrNote = '';
                self.render();
                return;
            }
            self.applyLabelText(text, { quiet: true, result: got && got.result });
        };
        window.LabelOCR.read(frame, { detail: true }).then(done, function () { done(null); });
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
            const ocr = !this.expiry && !this.ocrBusy && !this.readOut && window.LabelOCR && window.LabelOCR.expiry && this.o.readLabel !== false;
            cell.innerHTML = '<div class="exp-my' + (this.suggested ? ' is-ocr' : '') + '"><select class="exp-m" aria-label="Expiry month"><option value="">Month</option>' +
                MONTHS.map(function (m, k) { return '<option value="' + k + '"' + (self.pick.m !== '' && +self.pick.m === k ? ' selected' : '') + '>' + m + '</option>'; }).join('') +
                '</select><select class="exp-y" aria-label="Expiry year"><option value="">Year</option>' + years + '</select></div>' +
                (this.suggested ? '<span class="exp-sug"><em class="exp-sug-tag">Read from label &middot; please check</em><button type="button" class="exp-sug-ok">&#10003; Matches the box</button></span>' : '') +
                (ocr ? '<button type="button" class="exp-ocr" title="Optional: reads the EXP date and LOT from a photo of the box">&#128247; Read expiry from label</button>' : '') +
                (this.ocrNote ? '<span class="exp-flag exp-ocr-note">' + this.ocrNote + '</span>' : '') +
                (this.readOut ? this.readHtml() : '') +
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
            const yes = cell.querySelector('.rd-yes'), no = cell.querySelector('.rd-no'), alt = cell.querySelector('.rd-alt');
            if (yes) yes.addEventListener('click', function () {
                self.readConfirm();
                const m = self.monthSelect();
                if (m) m.focus();
            });
            if (no) no.addEventListener('click', function () {
                self.readOut = null;
                self.render();
                const m = self.monthSelect();
                if (m) m.focus();
            });
            // "could be 50122": swap the lot suggestion (the marked letters stay marked).
            if (alt) alt.addEventListener('click', function () {
                const l = self.readOut.lot, v = l.value;
                l.value = l.alt;
                l.alt = v;
                self.render();
                const again = self.o.expCell.querySelector('.rd-alt');
                if (again) again.focus();
            });
            // "Try again" in the result panel (2026-12-18): close it and read again.
            const retry = cell.querySelector('.rd-retry');
            if (retry) retry.addEventListener('click', function () {
                self.readOut = null;
                self.render();
                const b = self.o.expCell.querySelector('.exp-ocr');
                if (b) b.click();
            });
            const btn = cell.querySelector('.exp-ocr:not(.rd-retry)');
            if (btn) btn.addEventListener('click', function () {
                window.LabelOCR.open({
                    mode: 'expiry',
                    title: 'Read expiry from label',
                    tip: 'Hold the side of the box with the Lot, Mfd. and Exp. lines facing the camera.',
                    orType: 'pick the month and year from the box',
                    onText: function (text, info) { self.applyLabelText(text, { result: info && info.result }); }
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
            } else if (this.expiry < shortLimit()) {
                html = '<span class="w">&#9888; Under ' + RULES.shortMonths + ' months left &mdash; flagged as short expiry</span>';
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
        this.o.srcCell.innerHTML = '<span class="exp-src ' + src[1] + '">' + src[0] + '</span>' + this.badge();
        return problem;
    };
    // Status badge once an expiry is set (2026-12-09), Manila dates - the
    // same rules as above, shown at a glance: Expired (can't go into stock),
    // Expires in N days (under the short-expiry minimum), OK.
    Line.prototype.badge = function () {
        if (!this.expiry) return '';
        const days = daysUntil(this.expiry);
        if (this.expiry < todayYmd()) return '<span class="exp-badge bad" title="Already expired - can\'t be accepted into stock">Expired</span>';
        if (this.expiry < shortLimit()) {
            const t = days === 0 ? 'Expires today' : 'Expires in ' + days + ' day' + (days === 1 ? '' : 's');
            return '<span class="exp-badge warn" title="Under ' + RULES.shortMonths + ' months left - flagged as short expiry">' + t + '</span>';
        }
        return '<span class="exp-badge ok" title="' + RULES.shortMonths + ' months or more left">OK</span>';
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
        if (this.expiry < shortLimit() && (current === 'good' || current === 'expired')) return 'short_expiry';
        if (this.expiry >= shortLimit() && (current === 'short_expiry' || current === 'expired')) return 'good';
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
    // 8-14 digits typed at scanner speed (every gap under 50 ms) count as
    // one complete scan 200 ms after the last digit, for scanners set up
    // with no Enter. Slow (hand) typing waits for Enter / Add (see take()).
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
        return parseDetail(code).why || 'not a product barcode';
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
        // Cooldown (2026-12-09): after a code is ACCEPTED, the same code is
        // ignored for 3 s (a scanner that fires twice, a box held under the
        // camera), so one box isn't added twice. Other codes are read at
        // once. A code typed by hand is meant, so it isn't held back.
        const COOLDOWN_MS = 3000;
        let lastOk = { key: '', t: 0 };
        function sameKey(raw) {
            const g = parse(raw);
            return g ? [g.gtin || '', g.expiry || '', g.lot || ''].join('|') : String(raw).trim();
        }
        function run(code, via, info) {
            dropPanel();
            const raw = String(code || '');
            if (!raw.trim()) return;
            const key = sameKey(raw);
            if (via !== 'typed' && key === lastOk.key && Date.now() - lastOk.t < COOLDOWN_MS) {
                say('info', 'Same code again within 3 seconds &mdash; ignored, so the box isn\'t added twice.');
                return 'ignored';
            }
            let r;
            try {
                r = handler(raw, via || 'scanner', info || {});
            } catch (err) {
                console.error('[ExpiryScan] scanner error while handling', JSON.stringify(raw), err);
                remember(raw, false);
                say('bad', '&#10007; Scanner error, please refresh (Ctrl+F5).');
                return;
            }
            remember(raw, r !== false);
            if (r !== false) lastOk = { key: key, t: Date.now() };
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

        // ---- Typed and scanned input (2026-12-09) ----
        // The box is a normal text box: no key is blocked, it is never made
        // read-only, and nothing clears or replaces it while someone types.
        // ENTER (or the form's submit: "Go" / "Done" on a phone keyboard, or
        // the Add button) takes whatever is in it, at any typing speed:
        // trimmed, and when it is a number, spaces and dashes removed
        // ("4 806520 350771" is how it's printed). Without Enter, a code is
        // taken by itself ONLY when it came in at scanner speed - every
        // character under 50 ms after the one before - 200 ms after the last
        // one (USB scanners set up with no Enter). Slow typing waits.
        // Typed by hand (slower than a scanner): a code that fails the check
        // digit stays in the box for correcting, and a code the page doesn't
        // know yet asks "Is this the number printed under the barcode?" first.
        // burstFrom = where the current run of scanner-speed characters
        // starts (every gap under 50 ms); freshFrom = where typing resumed
        // after a real pause (400 ms+). A scan that lands after text left in
        // the box (e.g. a kept typo) is taken from freshFrom on its own - so
        // an uneven scanner whose gaps sometimes pass 50 ms still gives its
        // whole code, not just the last run.
        const FAST_MS = 50, PAUSE_MS = 400;
        let timer = null, lastAt = 0, prevLen = 0, burstFrom = 0, freshFrom = 0;
        function normalized(v) {
            const t = String(v || '').trim();
            const digits = t.replace(/[\s-]+/g, '');
            return /^\d+$/.test(digits) ? digits : t;
        }
        function clearBox() {
            input.value = '';
            prevLen = 0;
            burstFrom = 0;
            freshFrom = 0;
        }
        // The last 6+ characters came in at scanner speed: a scanner's code.
        function scannerTail() {
            const tail = input.value.slice(burstFrom).trim();
            return tail.length >= 6 ? tail : '';
        }
        function take(how) { // how: 'burst' (no Enter) | 'submit'
            clearTimeout(timer);
            timer = null;
            const tail = scannerTail();
            const typed = !tail; // a person, not a scanner
            const code = normalized(typed ? input.value : input.value.slice(freshFrom));
            if (!code) return;
            if (!typed) {
                clearBox();
                run(code, 'scanner');
                return;
            }
            const g = parse(code);
            const key = g ? gtinKey(g.gtin) : '';
            if (!g || (!g.expiry && !key)) {
                // Kept in the box (cursor at the end) to be corrected.
                dropPanel();
                remember(code, false);
                say('bad', '&#10007; ' + esc(shown(code)) + ' doesn\'t look like a valid barcode. Check the numbers under the barcode.');
                input.focus({ preventScroll: true });
                const end = input.value.length;
                try { input.setSelectionRange(end, end); } catch (e) {}
                return;
            }
            // opts.confirmTyped === false (2026-12-09, Link barcodes): no check for a
            // typed code - picking the medicine is the check there.
            if (key && opts.confirmTyped !== false && typeof opts.isKnown === 'function' && !opts.isKnown(key)) {
                askNumber(code, g, 'typed');
                return;
            }
            clearBox();
            run(code, 'typed');
        }
        const form = input.form;
        if (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                take('submit');
            });
        } else {
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    take('submit');
                }
            });
            const go = row.querySelector('[data-scan-go]');
            if (go) go.addEventListener('click', function () { take('submit'); input.focus(); });
        }
        input.addEventListener('input', function () {
            const now = Date.now(), len = input.value.length;
            if (len === 0 || prevLen === 0) {                                     // a new code starts
                burstFrom = 0;
                freshFrom = 0;
            } else if (now - lastAt >= FAST_MS) {                                 // a human-speed gap: a new run
                burstFrom = Math.min(prevLen, len);
                if (now - lastAt >= PAUSE_MS) freshFrom = burstFrom;              // ... after a real pause
            }
            lastAt = now;
            prevLen = len;
            clearTimeout(timer);
            timer = null;
            // Without Enter: only a run of 8-14 digits that came at scanner speed.
            if (/^\d{8,14}$/.test(input.value.slice(burstFrom).trim())) timer = setTimeout(function () { take('burst'); }, 200);
        });

        // ---- "Is this the number printed under the barcode?" ----
        // Before a NEW link (the page doesn't know the code yet): for a
        // camera read (after its 3 matching reads) - Yes / Rescan - and for
        // a code typed by hand - Yes / Edit. Known codes go straight through,
        // and so do USB-scanner reads.
        let panel = null;
        function dropPanel() {
            if (panel) { panel.remove(); panel = null; }
        }
        function grouped(d) { // as printed under an EAN-13 / UPC-A barcode
            if (d.length === 13) return d[0] + ' ' + d.substr(1, 6) + ' ' + d.substr(7);
            if (d.length === 12) return d[0] + ' ' + d.substr(1, 5) + ' ' + d.substr(6, 5) + ' ' + d[11];
            return d;
        }
        function askNumber(text, g, via, info) {
            const digits = g.oneD ? g.code : gtinKey(g.gtin);
            const cam = via === 'camera';
            dropPanel();
            panel = document.createElement('div');
            panel.className = 'exp-scan-confirm';
            panel.setAttribute('role', 'group');
            panel.setAttribute('aria-label', 'Check the number');
            panel.innerHTML = '<div class="exp-confirm-digits">' + esc(grouped(digits)) + '</div>' +
                '<p>Is this the number printed under the barcode?</p>' +
                '<div class="exp-confirm-acts"><button type="button" class="btn btn-primary" data-yes>&#10003; Yes</button>' +
                (cam ? '<button type="button" class="btn btn-secondary" data-rescan>Rescan</button>'
                    : '<button type="button" class="btn btn-secondary" data-edit>Edit</button>') + '</div>';
            fb.insertBefore(panel, status.nextSibling);
            say('wait', (cam ? '&#128247; The camera read' : 'You typed') + ' a code this page doesn\'t know yet &mdash; check it before it is linked to a medicine.');
            panel.querySelector('[data-yes]').addEventListener('click', function () {
                dropPanel();
                if (!cam) clearBox();
                run(text, via, info);
            });
            const again = panel.querySelector(cam ? '[data-rescan]' : '[data-edit]');
            again.addEventListener('click', function () {
                dropPanel();
                if (cam) {
                    openCamera();
                    return;
                }
                say('info', 'Correct the number, then press Enter.');
                input.focus({ preventScroll: true });
                const end = input.value.length;
                try { input.setSelectionRange(end, end); } catch (e) {}
            });
            panel.querySelector('[data-yes]').focus({ preventScroll: true });
        }
        function fromCamera(text, info) {
            const g = parse(text);
            const key = g ? gtinKey(g.gtin) : '';
            if (!g || !key || typeof opts.isKnown !== 'function' || opts.isKnown(key)) {
                run(text, 'camera', info);
                return;
            }
            askNumber(text, g, 'camera', info);
        }
        function openCamera() {
            dropPanel();
            let got = false;
            say('wait', '&#128247; Looking for a barcode&hellip; hold it flat, in good light.');
            camera(function (text, info) {
                got = true;
                fromCamera(text, info);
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
        // Typing again while the check is open: the new text wins.
        input.addEventListener('input', dropPanel);

        return {
            run: run,
            say: say,
            camera: openCamera
        };
    }

    // ---- Webcam scanner (backup for no USB scanner) -----------------------
    // Reads EAN-13, UPC-A, Code 128 / GS1-128 and GS1 DataBar (RSS-14,
    // Expanded) barcodes and the square 2D codes (DataMatrix, QR). NOT EAN-8 / UPC-E (2026-12-09): a laptop camera read
    // part of an EAN-13 (4806520350771) as the EAN-8 "05177110", whose check
    // digit happened to be right - short codes are what partial reads of
    // longer barcodes look like. Any 8-or-fewer-digit read is ignored here;
    // the USB scanner and typing still take 8-digit codes.
    // A code counts only when the SAME code is read 3 times in a row within
    // 2 seconds (onProgress(1 | 2) meanwhile). The highest resolution the
    // camera offers (at least 1280 x 720 when it can), and a wide, low scan
    // box (80% x 35%) that suits a striped barcode.
    //   camera(onCode(text, { format, frame: canvas of what the camera saw }),
    //          onClose(why: 'close' | 'type' | 'read'), onProgress(n))
    const NEED = 3, WITHIN_MS = 2000;
    let cam = null;
    function camera(onCode, onClose, onProgress) {
        const box = document.createElement('div');
        box.className = 'exp-cam-overlay';
        box.innerHTML = '<div class="exp-cam" role="dialog" aria-label="Scan with the camera">' +
            '<div class="exp-cam-head"><b>Hold the barcode or the square code inside the frame</b><button type="button" class="btn btn-secondary btn-sm" data-close>Close</button></div>' +
            '<p class="exp-cam-tip">Hold 15&ndash;20 cm away &middot; barcode lines vertical &middot; good light &middot; keep still</p>' +
            '<div class="exp-cam-view"><div id="expCamView" class="exp-cam-hires"></div></div>' +
            '<p class="exp-cam-msg" aria-live="polite">Starting the camera&hellip;</p>' +
            '<a href="#" class="exp-cam-type" data-type>Type the number instead</a></div>';
        document.body.appendChild(box);
        const msg = box.querySelector('.exp-cam-msg');
        let closed = false, done = false;
        // 2026-12-10: second decoder (zbar-wasm) for 1D barcodes; see zLoop() below.
        let zTimer = null, zBusy = false;
        // 2026-12-09: html5-qrcode decodes the scan box at its size ON SCREEN
        // (the camera frame is shrunk to it first). In a 528 px window that
        // left a GS1-128 with (01)(17)(10) about 1 px per bar - unreadable.
        // So the viewfinder is laid out HIRES_W px wide (what html5-qrcode
        // measures) and only shrunk to the window with a CSS transform: the
        // scan box is decoded at the camera's own resolution.
        const HIRES_W = 1280;
        const outer = box.querySelector('.exp-cam-view');
        const inner = box.querySelector('#expCamView');
        // 2026-12-19: a phone camera is portrait, so the picture came out
        // taller than the screen and pushed Close and the tips off it. Now
        // the picture is at most about half the screen tall: its top and
        // bottom are cropped, the middle (where the scan box is) stays in
        // view. Decoding is untouched (it reads the camera frames).
        function fit() {
            if (closed) return;
            const k = outer.clientWidth / HIRES_W;
            const h = inner.offsetHeight ? Math.round(inner.offsetHeight * k) : 0;
            const screenH = window.innerHeight || document.documentElement.clientHeight;
            const maxH = Math.max(220, Math.round(screenH * (screenH < 800 ? 0.42 : 0.5)));
            const shown = h ? Math.min(h, maxH) : 0;
            const shift = h > shown ? -Math.round((h - shown) / 2) : 0;
            inner.style.transform = 'translateY(' + shift + 'px) scale(' + k + ')';
            if (h) { outer.style.minHeight = '0'; outer.style.height = shown + 'px'; }
        }
        fit();
        window.addEventListener('resize', fit);
        new MutationObserver(function () {
            const v = inner.querySelector('video');
            if (v && !v.__fit) { v.__fit = true; v.addEventListener('loadedmetadata', fit); v.addEventListener('resize', fit); }
            fit();
        }).observe(inner, { childList: true, subtree: true });
        const close = function (why) {
            if (closed) return;
            closed = true;
            if (zTimer) { clearInterval(zTimer); zTimer = null; }
            const c = cam; cam = null;
            if (c) {
                // stop() throws (not just rejects) when the camera never started.
                try { c.stop().catch(function () {}).then(function () { try { c.clear(); } catch (e) {} }); }
                catch (e) { try { c.clear(); } catch (e2) {} }
            }
            window.removeEventListener('resize', fit);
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
        // GS1-128 is CODE_128 (with FNC1); GS1 DataBar is RSS_14 / RSS_EXPANDED.
        // Every read goes through the same GS1 parser (parse()).
        const formats = ['EAN_13', 'UPC_A', 'CODE_128', 'RSS_14', 'RSS_EXPANDED', 'DATA_MATRIX', 'QR_CODE'].map(function (k) { return F[k]; }).filter(function (v) { return v !== undefined; });
        const looking = 'Looking for a barcode… hold it flat, in good light.';

        function grabFrame() {
            const v = box.querySelector('#expCamView video');
            if (!v || !v.videoWidth) return null;
            try {
                const c = document.createElement('canvas');
                c.width = v.videoWidth;
                c.height = v.videoHeight;
                c.getContext('2d').drawImage(v, 0, 0);
                return c;
            } catch (e) { return null; }
        }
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
            // The frame the camera saw, for the label read after a plain
            // retail barcode (copied before the camera is closed).
            const frame = grabFrame();
            close('read');
            onCode(s, { format: fmtName, frame: frame });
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
                        return { width: Math.max(120, Math.floor(w * 0.8)), height: Math.max(80, Math.floor(h * 0.8)) };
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

        // 2026-12-10: html5-qrcode (ZXing) misses ordinary 1D barcodes from a
        // laptop camera unless the barcode fills most of the picture (tested:
        // a real EAN-13 box at normal distance was never read). zbar reads the
        // same frames reliably, so it runs alongside on the full video frame
        // about 5 times a second, for 1D codes only (EAN-13, UPC-A, CODE-128 /
        // GS1-128, DataBar). Square codes (DataMatrix, QR) stay with
        // html5-qrcode. Both feed onRead(), so the 3-matching-reads rule and the
        // short-code filter apply to both. Offline: assets/js/zbar-wasm.min.js
        // (@undecaf/zbar-wasm, LGPL-2.1, WebAssembly inlined).
        const ZMAP = { ZBAR_EAN13: 'EAN_13', ZBAR_UPCA: 'UPC_A', ZBAR_CODE128: 'CODE_128', ZBAR_DATABAR: 'RSS_14', ZBAR_DATABAR_EXP: 'RSS_EXPANDED', ZBAR_EAN8: 'EAN_8', ZBAR_UPCE: 'UPC_E' };
        if (window.zbarWasm && typeof window.zbarWasm.scanImageData === 'function') {
            const zCanvas = document.createElement('canvas');
            const zCtx = zCanvas.getContext('2d', { willReadFrequently: true });
            zTimer = setInterval(function () {
                if (zBusy || done || closed) return;
                const v = box.querySelector('#expCamView video');
                if (!v || !v.videoWidth) return;
                zBusy = true;
                try {
                    zCanvas.width = v.videoWidth;
                    zCanvas.height = v.videoHeight;
                    zCtx.drawImage(v, 0, 0);
                    window.zbarWasm.scanImageData(zCtx.getImageData(0, 0, zCanvas.width, zCanvas.height)).then(function (res) {
                        zBusy = false;
                        if (done || closed || !res) return;
                        for (let i = 0; i < res.length; i++) {
                            const f = ZMAP[res[i].typeName];
                            if (!f) continue; // QR and others: html5-qrcode handles them
                            onRead(res[i].decode(), { result: { format: { formatName: f } } });
                            break;
                        }
                    }, function () { zBusy = false; });
                } catch (e) { zBusy = false; }
            }, 200);
        }
    }

    window.ExpiryScan = { MONTHS: MONTHS, parse: parse, parseDetail: parseDetail, setRules: setRules, todayYmd: todayYmd, daysUntil: daysUntil, gtinKey: gtinKey, checkDigitOk: checkDigitOk, fmt: fmt, monthsLeft: monthsLeft, monthEnd: monthEnd, Line: Line, scanBar: scanBar, camera: camera, failReason: failReason, beep: beep, esc: esc };
})();
