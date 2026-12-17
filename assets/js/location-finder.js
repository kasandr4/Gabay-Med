/* assets/js/location-finder.js
   GabayMed — "Find my address" (2026-09-30, panel revision: address from
   the patient's location).

   Sits inside an address picker ([data-address-picker], see
   assets/js/address-picker.js) as <div data-location-finder data-mode="...">:
     data-mode="full"   - "Use my current location" + "Search a place"
                          (Create Account, My Profile)
     data-mode="search" - "Search a place" only (front desk walk-in: the desk
                          computer's location isn't the patient's home)

   1. The location (phone GPS, with the browser's permission) or a search
      result puts a pin on a map; the pin can be dragged onto the exact house.
   2. The pin's spot is turned into an address (OpenStreetMap Nominatim) and
      handed to the address picker, which selects Region > Province >
      City / Municipality > Barangay from the official PSGC lists. Matched
      fields turn green; anything it couldn't match for sure (usually the
      barangay) turns amber for the patient to pick. Street and postal code
      are filled when the map knows them.
   3. The coordinates are used ONLY to fill in the address - they are never
      sent to GabayMed or saved (decision 2026-09-30, Data Privacy Act).

   Services (free, no key): map = Leaflet + OpenStreetMap tiles; address
   lookup = Nominatim (usage policy: at most 1 request per second (kept at 1.2 s), no
   search-as-you-type, credit "© OpenStreetMap contributors" - all kept
   here). The browser only allows location on https:// or localhost;
   elsewhere the location button explains that and search still works.
   If anything fails (offline, blocked), the normal dropdowns still work. */
(function () {
    'use strict';

    const NOMINATIM = 'https://nominatim.openstreetmap.org';
    const LEAFLET_JS = 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js';
    const LEAFLET_CSS = 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css';
    const LEAFLET_IMAGES = 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/images/';
    const TILES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    const CREDIT = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors';

    // ---- Styles (self-contained, like the other shared scripts) -----------
    function injectStyles() {
        if (document.getElementById('location-finder-styles')) return;
        const css = [
            '.lf-wrap{margin:0 0 14px}',
            '.lf-bar{display:flex;flex-wrap:wrap;gap:10px}',
            '.lf-locate{display:inline-flex;align-items:center;gap:8px;height:42px;padding:0 16px;border-radius:10px;border:1.5px solid var(--primary,var(--gm-primary));background:var(--gm-primary-50);color:var(--primary-dark,var(--gm-primary-600));font:inherit;font-size:14px;font-weight:600;cursor:pointer;white-space:nowrap}',
            '.lf-locate:disabled{opacity:.6;cursor:progress}',
            '.lf-search{flex:1 1 260px;display:flex;gap:6px;min-width:0}',
            '.lf-search input{flex:1;min-width:0;height:42px;padding:0 12px;border:1px solid var(--border,var(--gm-n-200));border-radius:10px;font:inherit;font-size:14px;background:var(--gm-white)}',
            '.lf-search input:focus{outline:none;border-color:var(--primary,var(--gm-primary));box-shadow:0 0 0 3px rgb(var(--gm-primary-rgb) / .12)}',
            '.lf-search button{height:42px;padding:0 14px;border-radius:10px;border:1px solid var(--border,var(--gm-n-200));background:var(--gm-white);font:inherit;font-size:14px;font-weight:600;cursor:pointer}',
            '.lf-results{list-style:none;margin:8px 0 0;padding:4px;border:1px solid var(--border,var(--gm-n-200));border-radius:10px;background:var(--gm-white);max-height:220px;overflow:auto}',
            '.lf-results li button{display:block;width:100%;text-align:left;padding:8px 10px;border:0;border-radius:8px;background:none;font:inherit;font-size:13.5px;cursor:pointer;color:inherit}',
            '.lf-results li button:hover,.lf-results li button:focus{background:var(--gm-n-50);outline:none}',
            '.lf-results li button:focus-visible{outline:2px solid var(--gm-primary);outline-offset:-2px}',
            '.lf-map{height:240px;margin-top:10px;border-radius:12px;border:1px solid var(--border,var(--gm-n-200));overflow:hidden;z-index:0}',
            '.lf-tip{margin-top:6px;font-size:12px;color:var(--text-muted,var(--gm-n-600));font-weight:500}',
            '.lf-msg{margin-top:10px;padding:10px 12px;border-radius:10px;font-size:13px;line-height:1.45}',
            '.lf-msg.ok{background:var(--gm-green-50);border:1px solid var(--gm-green-200);color:var(--gm-green-900)}',
            '.lf-msg.warn{background:var(--gm-amber-50);border:1px solid var(--gm-amber-200);color:var(--gm-amber-700)}',
            '.lf-msg.err{background:var(--gm-red-50);border:1px solid var(--gm-red-200);color:var(--gm-red-700)}',
            '.lf-msg.busy{background:var(--gm-n-50);border:1px solid var(--border,var(--gm-n-200));color:var(--gm-n-800)}',
            'select.lf-filled,input.lf-filled{border-color:var(--gm-green) !important;box-shadow:0 0 0 3px rgba(34,160,107,.12) !important;background-color:var(--gm-n-25)}',
            'select.lf-check,input.lf-check{border-color:var(--gm-amber-400) !important;box-shadow:0 0 0 3px rgba(224,161,6,.15) !important}',
            '.lf-credit{font-size:12px;color:var(--text-muted,var(--gm-n-600));margin-top:4px;font-weight:500}'
        ].join('');
        const style = document.createElement('style');
        style.id = 'location-finder-styles';
        style.textContent = css;
        document.head.appendChild(style);
    }

    // ---- Nominatim (at most one request per second) ------------------------
    let lastCall = 0;
    function nominatim(path, params) {
        const wait = Math.max(0, lastCall + 1200 - Date.now());
        lastCall = Date.now() + wait;
        const qs = Object.keys(params).map(function (k) { return k + '=' + encodeURIComponent(params[k]); }).join('&');
        return new Promise(function (r) { setTimeout(r, wait); }).then(function () {
            const controller = 'AbortController' in window ? new AbortController() : null;
            const timer = controller ? setTimeout(function () { controller.abort(); }, 12000) : null;
            return fetch(NOMINATIM + path + '?' + qs + '&accept-language=en', controller ? { signal: controller.signal, headers: { 'Accept': 'application/json' } } : {})
                .then(function (res) {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.json();
                })
                .finally(function () { if (timer) clearTimeout(timer); });
        });
    }

    // ---- Leaflet, loaded only when a map is needed ----------------------------
    let leafletPromise = null;
    function loadLeaflet() {
        if (window.L) return Promise.resolve(window.L);
        if (leafletPromise) return leafletPromise;
        leafletPromise = new Promise(function (resolve, reject) {
            const link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = LEAFLET_CSS;
            document.head.appendChild(link);
            const script = document.createElement('script');
            script.src = LEAFLET_JS;
            script.onload = function () {
                if (!window.L) return reject(new Error('no Leaflet'));
                // Pin pictures: give Leaflet their folder instead of letting it
                // guess from the stylesheet's address (it adds the file name).
                window.L.Icon.Default.imagePath = LEAFLET_IMAGES;
                resolve(window.L);
            };
            script.onerror = function () { reject(new Error('Leaflet failed to load')); };
            document.head.appendChild(script);
            setTimeout(function () { if (!window.L) reject(new Error('Leaflet timeout')); }, 12000);
        });
        leafletPromise.catch(function () { leafletPromise = null; });
        return leafletPromise;
    }

    // ---- OpenStreetMap address -> candidate names per level -----------------
    // OSM labels Philippine places inconsistently, so each level gets a few
    // candidates; the picker tries them in order against the PSGC lists.
    function uniq(list) {
        const seen = {};
        return list.filter(function (v) {
            if (!v) return false;
            const k = String(v).toLowerCase();
            if (seen[k]) return false;
            seen[k] = true;
            return true;
        });
    }
    function namesFrom(a) {
        return {
            region: uniq([a.region, a.state]),
            province: uniq([a.province, a.state, a.county]),
            city: uniq([a.city, a.town, a.municipality, a.county]),
            barangay: uniq([a.village, a.suburb, a.quarter, a.neighbourhood, a.hamlet, a.city_district, a.residential])
        };
    }
    function streetFrom(a) {
        return [a.house_number, a.road].filter(Boolean).join(' ');
    }

    function escapeHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // ---- One finder -------------------------------------------------------------
    function initFinder(box) {
        const picker = box.closest('[data-address-picker]');
        if (!picker) return;
        const mode = box.getAttribute('data-mode') === 'search' ? 'search' : 'full';

        box.classList.add('lf-wrap');
        box.innerHTML =
            '<div class="lf-bar">' +
            (mode === 'full' ? '<button type="button" class="lf-locate">\uD83D\uDCCD Use my current location</button>' : '') +
            '<div class="lf-search">' +
            '<input type="search" placeholder="' + (mode === 'full' ? 'Or search' : 'Search') + ' a place, street or landmark (e.g. Pinamalayan public market)" aria-label="Search a place">' +
            '<button type="button" class="lf-go">Search</button>' +
            '</div></div>' +
            '<ul class="lf-results" hidden></ul>' +
            '<div class="lf-map" hidden></div>' +
            '<div class="lf-tip" hidden>Drag the pin onto your house if it isn\'t exactly right.</div>' +
            '<div class="lf-msg" hidden></div>';

        const locateBtn = box.querySelector('.lf-locate');
        const input = box.querySelector('.lf-search input');
        const goBtn = box.querySelector('.lf-go');
        const results = box.querySelector('.lf-results');
        const mapEl = box.querySelector('.lf-map');
        const tip = box.querySelector('.lf-tip');
        const msg = box.querySelector('.lf-msg');
        const street = picker.querySelector('[name="address_street"]');
        const postal = picker.querySelector('.addr-postal');
        let map = null, marker = null, circle = null;
        // Typed by the patient during this visit = theirs, never replaced.
        // Anything else (empty, saved earlier, or filled by a previous pin)
        // follows the new location.
        let streetTyped = false, postalTyped = false, streetFromPin = false;

        function say(kind, html) {
            msg.className = 'lf-msg ' + kind;
            msg.innerHTML = html;
            msg.hidden = !html;
        }

        // The control the person sees for a level (dropdown, or the text box
        // when the list couldn't load).
        function controlFor(level) {
            const el = picker.querySelector('.addr-level[data-level="' + level + '"]');
            if (!el) return null;
            const select = el.querySelector('.addr-select');
            return select && !select.hidden ? select : el.querySelector('.addr-text');
        }
        function mark(el, cls) {
            if (!el) return;
            el.classList.remove('lf-filled', 'lf-check', 'is-invalid');
            const note = el.nextElementSibling;
            if (note && note.classList && note.classList.contains('field-error')) note.remove();
            if (cls) el.classList.add(cls);
        }
        // A person's own change clears our green/amber marks.
        picker.addEventListener('change', function (e) {
            if (e.target.classList) e.target.classList.remove('lf-filled', 'lf-check');
        });
        picker.addEventListener('input', function (e) {
            if (e.target === street) { streetTyped = true; streetFromPin = false; }
            if (e.target === postal) postalTyped = true;
            if (e.target.classList) e.target.classList.remove('lf-filled', 'lf-check');
        });

        function placePin(lat, lon, accuracy) {
            return loadLeaflet().then(function (L) {
                mapEl.hidden = false;
                tip.hidden = false;
                if (!map) {
                    map = L.map(mapEl, { scrollWheelZoom: false });
                    L.tileLayer(TILES, { maxZoom: 19, attribution: CREDIT }).addTo(map);
                    marker = L.marker([lat, lon], { draggable: true, keyboard: true, title: 'Your home' }).addTo(map);
                    marker.on('dragend', function () {
                        const p = marker.getLatLng();
                        if (circle) { map.removeLayer(circle); circle = null; }
                        lookup(p.lat, p.lng, null);
                    });
                } else {
                    marker.setLatLng([lat, lon]);
                }
                if (circle) { map.removeLayer(circle); circle = null; }
                if (accuracy && accuracy < 3000) {
                    circle = L.circle([lat, lon], { radius: accuracy, color: 'var(--gm-primary-600)', weight: 1, fillOpacity: 0.12 }).addTo(map);
                }
                map.setView([lat, lon], accuracy && accuracy > 500 ? 15 : 17);
                setTimeout(function () { map.invalidateSize(); }, 50);
            }).catch(function () {
                // No map (offline / blocked) - the address can still be filled.
                mapEl.hidden = true;
                tip.hidden = true;
            });
        }

        function lookup(lat, lon, accuracy) {
            say('busy', 'Finding the address for this spot&hellip;');
            return nominatim('/reverse', { lat: lat.toFixed(6), lon: lon.toFixed(6), format: 'jsonv2', addressdetails: 1, zoom: 18 })
                .then(function (data) {
                    if (!data || !data.address) throw new Error('no address');
                    return apply(data.address, accuracy);
                })
                .catch(function () {
                    say('err', 'The address for this spot couldn\'t be looked up. Please choose it from the lists below.');
                });
        }

        function apply(a, accuracy) {
            if (a.country_code && a.country_code !== 'ph') {
                say('err', 'That spot is outside the Philippines. Please search for your place or choose from the lists below.');
                return Promise.resolve();
            }
            const names = namesFrom(a);
            return window.GabayAddressPicker.applyNames(picker, names).then(function (got) {
                got = got || {};
                const unsure = [];
                ['region', 'province', 'city', 'barangay'].forEach(function (level) {
                    const el = controlFor(level);
                    if (got[level]) {
                        mark(el, 'lf-filled');
                    } else {
                        mark(el, 'lf-check');
                        unsure.push(level === 'city' ? 'city / municipality' : level);
                    }
                });
                const road = streetFrom(a);
                if (street && !streetTyped) {
                    if (road) {
                        street.value = road;
                        streetFromPin = true;
                        mark(street, 'lf-filled');
                    } else if (streetFromPin) {
                        // From the previous pin - wrong for this spot.
                        street.value = '';
                        streetFromPin = false;
                        mark(street, null);
                    } else if (street.value.trim() !== '') {
                        mark(street, 'lf-check'); // saved earlier: still right?
                    }
                }
                if (postal && !postalTyped) {
                    if (/^\d{4}$/.test(a.postcode || '')) {
                        postal.value = a.postcode;
                    } else if (!got.manual) {
                        // The picker fills Oriental Mindoro ZIPs itself when
                        // the town changes; elsewhere, an old ZIP is wrong.
                        const cityPicked = picker.querySelector('[name="address_city"]');
                        if (cityPicked && !/oriental mindoro/i.test((picker.querySelector('[name="address_province"]') || {}).value || '')) postal.value = '';
                    }
                    if (postal.value) mark(postal, 'lf-filled'); else mark(postal, 'lf-check');
                }

                const place = [names.barangay[0], names.city[0], names.province[0]].filter(Boolean).join(', ');
                const acc = accuracy ? ' (about ' + (accuracy < 1000 ? Math.round(accuracy) + ' m' : (accuracy / 1000).toFixed(1) + ' km') + ' accurate)' : '';
                let html = '\u2713 Found: <strong>' + escapeHtml(place || 'this spot') + '</strong>' + acc +
                    '. The address below was filled in &mdash; please check it and add your house no. / purok.';
                if (unsure.length) {
                    html += '<br>\u26A0 Please choose your <strong>' + unsure.join(', ') + '</strong> from the list &mdash; the map\'s name didn\'t match the official list for sure.';
                }
                if (accuracy && accuracy > 1000) {
                    html += '<br>Your device could only find your location roughly. Drag the pin onto your house, or search instead.';
                }
                if (mapEl.hidden) html += '<div class="lf-credit">Address data ' + CREDIT + '</div>';
                say(unsure.length || (accuracy && accuracy > 1000) ? 'warn' : 'ok', html);
                // Let the page know the address changed (My Profile only sends
                // the address when it was changed).
                picker.dispatchEvent(new CustomEvent('gabay:address-filled', { bubbles: true }));
            });
        }

        // ---- Use my current location ----
        if (locateBtn) {
            locateBtn.addEventListener('click', function () {
                results.hidden = true;
                if (!('geolocation' in navigator)) {
                    say('err', 'This browser can\'t share your location. Please search for your place instead.');
                    return;
                }
                if (window.isSecureContext === false) {
                    say('err', 'Your browser only shares your location on a secure (https://) site. Please search for your place instead.');
                    return;
                }
                locateBtn.disabled = true;
                say('busy', 'Finding your location&hellip; (allow location access if your browser asks)');
                navigator.geolocation.getCurrentPosition(function (pos) {
                    locateBtn.disabled = false;
                    const c = pos.coords;
                    placePin(c.latitude, c.longitude, c.accuracy).then(function () {
                        return lookup(c.latitude, c.longitude, c.accuracy);
                    });
                }, function (err) {
                    locateBtn.disabled = false;
                    if (err && err.code === 1) {
                        say('err', 'Location access is blocked for this site. Allow it in your browser\'s settings, or search for your place instead.');
                    } else {
                        say('err', 'Your location couldn\'t be found right now. Try again, or search for your place instead.');
                    }
                }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
            });
        }

        // ---- Search a place (on Enter / Search only - no search-as-you-type) ----
        function search() {
            const q = input.value.trim();
            results.hidden = true;
            if (q.length < 3) {
                say('err', 'Type at least 3 letters to search.');
                return;
            }
            goBtn.disabled = true;
            say('busy', 'Searching&hellip;');
            nominatim('/search', { q: q, format: 'jsonv2', addressdetails: 1, countrycodes: 'ph', limit: 6 })
                .then(function (list) {
                    goBtn.disabled = false;
                    if (!Array.isArray(list) || !list.length) {
                        say('warn', 'No places found for &ldquo;' + escapeHtml(q) + '&rdquo;. Try a nearby landmark, the barangay or the town name.');
                        return;
                    }
                    say('', '');
                    results.innerHTML = '';
                    list.forEach(function (r) {
                        const li = document.createElement('li');
                        const b = document.createElement('button');
                        b.type = 'button';
                        b.textContent = r.display_name;
                        b.addEventListener('click', function () {
                            results.hidden = true;
                            const lat = parseFloat(r.lat), lon = parseFloat(r.lon);
                            placePin(lat, lon, null).then(function () {
                                return r.address ? apply(r.address, null) : lookup(lat, lon, null);
                            });
                        });
                        li.appendChild(b);
                        results.appendChild(li);
                    });
                    results.hidden = false;
                })
                .catch(function () {
                    goBtn.disabled = false;
                    say('err', 'Search isn\'t available right now (no internet?). Please choose your address from the lists below.');
                });
        }
        goBtn.addEventListener('click', search);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault(); // don't submit the registration form
                search();
            }
        });
    }

    function init() {
        if (!window.GabayAddressPicker) return; // needs address-picker.js
        injectStyles();
        document.querySelectorAll('[data-location-finder]').forEach(initFinder);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();