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
 *   ExpiryScan.parse(code)   -> { gtin, expiry, lot, mfg } or null
 *   ExpiryScan.gtinKey(code) -> product code as stored in the catalog
 *   new ExpiryScan.Line(tr, opts) - one row's Lot / Expiry / Source cells
 *   ExpiryScan.scanBar(input, onCode), ExpiryScan.camera(onCode)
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
        s = s.replace(/^\][A-Za-z]\d/, '');             // symbology prefix (]d2, ]C1, ]Q3)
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
            mfg: yymmdd(ai['11'])
        };
        if (!out.gtin && !out.expiry) {
            // An ordinary striped barcode: product code only, no expiry.
            const digits = s.replace(/\D/g, '');
            if (/^\d{8,14}$/.test(s) ) out.gtin = digits;
        }
        return (out.gtin || out.expiry) ? out : null;
    }

    // Same as expiry_clean_gtin() in PHP: digits, a GTIN-14 starting with 0 becomes its EAN-13.
    function gtinKey(code) {
        let g = String(code || '').replace(/\D/g, '');
        if (g.length < 8 || g.length > 14) return '';
        if (g.length === 14 && g[0] === '0') g = g.substr(1);
        return g;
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
        // A draft saved before 2026-10-14 may have a typed date with no source:
        // it opens as a month / year pick of that date, to be checked again.
        if (this.expiry && this.source !== 'scanned') this.source = 'label';
        if (this.source === 'label' && this.expiry) {
            this.pick = { m: +this.expiry.substr(5, 2) - 1, y: +this.expiry.substr(0, 4) };
            this.expiry = monthEnd(this.pick.y, this.pick.m);
        } else {
            this.pick = { m: '', y: '' };
        }
        opts.lotCell.innerHTML = '<input type="text" class="ii-lot" maxlength="50" placeholder="optional" aria-label="Lot no.">';
        this.lotInput = opts.lotCell.querySelector('.ii-lot');
        this.lotInput.value = init.lot || '';
        const self = this;
        this.lotInput.addEventListener('input', function () { self.changed(); });
        this.render();
    }
    Line.prototype.lot = function () {
        const v = this.lotInput.value.trim();
        return v === '' ? null : v;
    };
    Line.prototype.value = function () {
        return { expiry_date: this.expiry || '', expiry_source: this.expiry ? this.source : '', lot_no: this.lot() || '', gtin: this.source === 'scanned' ? (this.gtin || '') : '' };
    };
    Line.prototype.setScanned = function (expiry, lot, gtin) {
        this.expiry = expiry;
        this.source = 'scanned';
        this.gtin = gtin || null;
        this.lotInput.value = lot || '';
        this.render();
        this.tr.classList.remove('exp-just');
        void this.tr.offsetWidth;
        this.tr.classList.add('exp-just');
    };
    Line.prototype.unpick = function () { // "Wrong date? Pick from label"
        this.expiry = null;
        this.source = null;
        this.gtin = null;
        this.pick = { m: '', y: '' };
        this.render();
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
            cell.innerHTML = '<div class="exp-my"><select class="exp-m" aria-label="Expiry month"><option value="">Month</option>' +
                MONTHS.map(function (m, k) { return '<option value="' + k + '"' + (self.pick.m !== '' && +self.pick.m === k ? ' selected' : '') + '>' + m + '</option>'; }).join('') +
                '</select><select class="exp-y" aria-label="Expiry year"><option value="">Year</option>' + years + '</select></div><span class="exp-flag"></span>';
            const ms = cell.querySelector('.exp-m'), ys = cell.querySelector('.exp-y');
            const pickChanged = function () {
                self.pick = { m: ms.value, y: ys.value };
                if (ms.value !== '' && ys.value !== '') {
                    self.expiry = monthEnd(+ys.value, +ms.value);
                    self.source = 'label';
                } else {
                    self.expiry = null;
                    self.source = null;
                }
                self.changed(true);
            };
            ms.addEventListener('change', pickChanged);
            ys.addEventListener('change', pickChanged);
        }
        this.changed(true);
    };
    // The check under the date + the Source pill. Returns the problem that
    // blocks sending (null = none). $dateChanged: also re-pick the condition.
    Line.prototype.check = function () {
        const flag = this.o.expCell.querySelector('.exp-flag');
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

    // ---- The "Scan a box" field (USB 2D scanner = keyboard + Enter) -------
    function scanBar(input, onCode) {
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                const v = input.value;
                input.value = '';
                if (v.trim()) onCode(v);
            }
        });
        const btn = input.parentNode.querySelector('[data-scan-go]');
        if (btn) btn.addEventListener('click', function () { const v = input.value; input.value = ''; if (v.trim()) onCode(v); input.focus(); });
    }

    // ---- Webcam scanner (backup for no USB scanner) -----------------------
    let cam = null;
    function camera(onCode) {
        const box = document.createElement('div');
        box.className = 'exp-cam-overlay';
        box.innerHTML = '<div class="exp-cam" role="dialog" aria-label="Scan with the camera">' +
            '<div class="exp-cam-head"><b>Hold the box\'s square code inside the frame</b><button type="button" class="btn btn-secondary btn-sm" data-close>Close</button></div>' +
            '<div id="expCamView" class="exp-cam-view"></div>' +
            '<p class="exp-cam-msg">Starting the camera&hellip;</p></div>';
        document.body.appendChild(box);
        const msg = box.querySelector('.exp-cam-msg');
        const close = function () {
            const c = cam; cam = null;
            if (c) {
                // stop() throws (not just rejects) when the camera never started.
                try { c.stop().catch(function () {}).then(function () { try { c.clear(); } catch (e) {} }); }
                catch (e) { try { c.clear(); } catch (e2) {} }
            }
            box.remove();
        };
        box.querySelector('[data-close]').addEventListener('click', close);
        box.addEventListener('click', function (e) { if (e.target === box) close(); });
        if (!window.isSecureContext) {
            msg.innerHTML = 'The browser only allows the camera on <b>localhost</b> or <b>https://</b>. Open GabayMed on this computer (localhost), or use the USB scanner / pick the month and year.';
            return;
        }
        if (!window.Html5Qrcode) {
            msg.textContent = 'The camera scanner did not load (assets/js/html5-qrcode.min.js). Use the USB scanner or pick the month and year.';
            return;
        }
        const F = window.Html5QrcodeSupportedFormats || {};
        const formats = ['DATA_MATRIX', 'QR_CODE', 'CODE_128', 'EAN_13'].map(function (k) { return F[k]; }).filter(function (v) { return v !== undefined; });
        cam = new window.Html5Qrcode('expCamView', { formatsToSupport: formats, verbose: false, experimentalFeatures: { useBarCodeDetectorIfSupported: true } });
        let done = false;
        cam.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 230, height: 230 } }, function (text) {
            if (done) return;
            done = true;
            close();
            onCode(text);
        }, function () {}).then(function () {
            msg.textContent = 'Small or shiny codes: tilt the box a little and move it closer or farther until it focuses.';
        }).catch(function (err) {
            msg.textContent = 'Could not open the camera (' + (err && err.message ? err.message : err) + '). Allow camera access, or use the USB scanner / pick the month and year.';
        });
    }

    window.ExpiryScan = { MONTHS: MONTHS, parse: parse, gtinKey: gtinKey, fmt: fmt, monthsLeft: monthsLeft, monthEnd: monthEnd, Line: Line, scanBar: scanBar, camera: camera, esc: esc };
})();