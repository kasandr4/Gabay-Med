/* assets/js/address-picker.js
   GabayMed — Philippine address picker (2026-09-29, panel revision).

   Region > Province > City/Municipality > Barangay dropdowns, each loaded
   from the PSGC API (https://psgc.gitlab.io/api — the Philippine Standard
   Geographic Code list published by the PSA) once the level above is
   picked. Used on Create Account (register.php); written to be reused.

   Markup: a container with [data-address-picker], and inside it one
   .addr-level[data-level="region|province|city|barangay"] per level, each
   holding a <select class="addr-select"> (what people see), a text
   <input class="addr-text" name="address_<level>"> (the value the server
   receives — the chosen NAME) and a hidden <input class="addr-code"
   name="address_<level>_code"> (the PSGC code, used to restore the choice
   if the form comes back with an error). The barangay's code is also the
   address_psgc_code field. Postal code: .addr-postal.

   - NCR has no provinces: the Province dropdown is skipped for it and
     cities load straight from the region.
   - Defaults: data-default-region / data-default-province (matched by
     name) preselect the hospital's own area when nothing was chosen yet.
   - Postal codes aren't in PSGC. For Oriental Mindoro municipalities the
     ZIP is filled in automatically (still editable); elsewhere it's typed.
   - If the API can't be reached (no internet), every level turns into a
     plain text box, so registration never gets stuck. Responses are cached
     for the browser session.
*/
(function () {
    'use strict';

    const API = 'https://psgc.gitlab.io/api';
    const TIMEOUT_MS = 8000;

    // PHLPost ZIP codes, Oriental Mindoro (keys: lowercase municipality/city).
    const ZIP_ORIENTAL_MINDORO = {
        'calapan': '5200', 'city of calapan': '5200', 'calapan city': '5200',
        'baco': '5201', 'san teodoro': '5202', 'puerto galera': '5203',
        'naujan': '5204', 'victoria': '5205', 'pola': '5206', 'socorro': '5207',
        'pinamalayan': '5208', 'gloria': '5209', 'bansud': '5210',
        'bongabong': '5211', 'roxas': '5212', 'mansalay': '5213', 'bulalacao': '5214'
    };

    function fetchJson(path) {
        const key = 'psgc:' + path;
        try {
            const cached = sessionStorage.getItem(key);
            if (cached) return Promise.resolve(JSON.parse(cached));
        } catch (e) { /* storage unavailable */ }

        const controller = 'AbortController' in window ? new AbortController() : null;
        const timer = controller ? setTimeout(function () { controller.abort(); }, TIMEOUT_MS) : null;
        return fetch(API + path, controller ? { signal: controller.signal } : {})
            .then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.json();
            })
            .then(function (data) {
                if (!Array.isArray(data)) throw new Error('Unexpected response');
                data.sort(function (a, b) { return String(a.name).localeCompare(String(b.name)); });
                try { sessionStorage.setItem(key, JSON.stringify(data)); } catch (e) { /* full */ }
                return data;
            })
            .finally(function () { if (timer) clearTimeout(timer); });
    }

    function norm(s) {
        return String(s || '').toLowerCase().replace(/\s+/g, ' ').trim();
    }

    // Looser form for matching names from a map against the official list
    // (2026-09-30, location finder): "Zone 1" = "Zone I (Pob.)", "Calapan"
    // = "City of Calapan", "Brgy. Wawa" = "Wawa", "Metro Manila" = NCR.
    const ROMAN = { i: '1', ii: '2', iii: '3', iv: '4', v: '5', vi: '6', vii: '7', viii: '8', ix: '9', x: '10', xi: '11', xii: '12' };
    function loose(s) {
        let t = norm(s)
            .replace(/\((pob\.?|poblacion|capital)\)/g, ' ')
            .replace(/\b(barangay|brgy\.?|bgy\.?|poblacion|pob\.?)\b/g, ' ')
            .replace(/^city of /, '').replace(/ city$/, '')
            .replace(/[.,'()\-]/g, ' ');
        t = t.split(/\s+/).map(function (w) { return ROMAN[w] || w; }).join(' ').trim();
        if (/metro manila|national capital/.test(t)) t = 'national capital region';
        return t;
    }

    function initPicker(root) {
        // data-address-optional (walk-in form, 2026-09-30): never mark parts
        // required in the browser - the server decides when it's needed.
        const optional = root.hasAttribute('data-address-optional');
        const levels = {};
        ['region', 'province', 'city', 'barangay'].forEach(function (name) {
            const el = root.querySelector('.addr-level[data-level="' + name + '"]');
            levels[name] = {
                el: el,
                select: el.querySelector('.addr-select'),
                text: el.querySelector('.addr-text'),
                code: el.querySelector('.addr-code')
            };
        });
        const psgcInput = root.querySelector('.addr-psgc');
        const postal = root.querySelector('.addr-postal');
        const status = root.querySelector('.addr-status');
        const order = ['region', 'province', 'city', 'barangay'];
        let manual = false;
        let postalAuto = postal && postal.value === '';

        function setStatus(msg, isError) {
            if (!status) return;
            status.textContent = msg || '';
            status.classList.toggle('is-error', !!isError);
        }

        // Manual mode: text boxes instead of dropdowns.
        function goManual() {
            if (manual) return;
            manual = true;
            order.forEach(function (name) {
                const l = levels[name];
                l.select.hidden = true;
                l.select.required = !optional && (false);
                l.text.type = 'text';
                l.text.hidden = false;
                l.text.required = !optional && (name !== 'province');
                if (l.code) l.code.value = '';
            });
            if (psgcInput) psgcInput.value = '';
            setStatus('The address list could not be loaded, so please type your address below.', true);
        }

        function fill(name, items, placeholder) {
            const l = levels[name];
            l.select.innerHTML = '';
            const first = document.createElement('option');
            first.value = '';
            first.textContent = placeholder;
            l.select.appendChild(first);
            items.forEach(function (it) {
                const o = document.createElement('option');
                o.value = it.code;
                o.textContent = it.name;
                l.select.appendChild(o);
            });
            l.select.disabled = items.length === 0;
            // A list to choose from = a required choice (City, Barangay ...);
            // an empty list (Metro Manila's provinces) is not. 2026-09-30.
            l.select.required = !optional && (items.length > 0);
        }

        function clearFrom(name) {
            const idx = order.indexOf(name);
            order.slice(idx).forEach(function (n) {
                const l = levels[n];
                fill(n, [], l.select.dataset.placeholder || 'Select');
                l.text.value = '';
                if (l.code) l.code.value = '';
            });
            if (idx <= 3 && psgcInput) psgcInput.value = '';
            // An automatically filled ZIP belongs to the old town - clear it
            // (one the person typed themselves is left alone).
            if (idx <= 2 && postal && postalAuto) postal.value = '';
        }

        function choose(name, code) {
            const l = levels[name];
            l.select.value = code || '';
            const opt = l.select.selectedOptions[0];
            l.text.value = code && opt ? opt.textContent : '';
            if (l.code) l.code.value = code || '';
            if (name === 'barangay' && psgcInput) psgcInput.value = code || '';
            if (name === 'city') suggestZip();
        }

        function suggestZip() {
            if (!postal || !postalAuto) return;
            const province = norm(levels.province.text.value);
            const city = norm(levels.city.text.value).replace(/^city of /, '');
            const zip = province === 'oriental mindoro'
                ? (ZIP_ORIENTAL_MINDORO[norm(levels.city.text.value)] || ZIP_ORIENTAL_MINDORO[city] || '')
                : '';
            postal.value = zip;
        }
        if (postal) {
            postal.addEventListener('input', function () { postalAuto = postal.value === ''; });
        }

        // wanted: a name, or a list of candidate names (tried in order).
        function findByName(items, wanted) {
            const list = (Array.isArray(wanted) ? wanted : [wanted]).filter(Boolean);
            for (let i = 0; i < list.length; i++) {
                const w = norm(list[i]);
                const hit = items.find(function (it) { return norm(it.name) === w || norm(it.regionName) === w; });
                if (hit) return hit;
            }
            for (let i = 0; i < list.length; i++) {
                const w = loose(list[i]);
                if (!w) continue;
                const hit = items.find(function (it) { return loose(it.name) === w || loose(it.regionName) === w; });
                if (hit) return hit;
            }
            for (let i = 0; i < list.length; i++) {
                const w = loose(list[i]);
                if (w.length < 4) continue;
                const hit = items.find(function (it) {
                    const n = loose(it.name), r = loose(it.regionName);
                    return (n && (n.indexOf(w) !== -1 || w.indexOf(n) !== -1)) || (r && r.indexOf(w) !== -1);
                });
                if (hit) return hit;
            }
            return null;
        }

        // Each loader fills its level, then (optionally) selects a code.
        function loadProvinces(regionCode, preselect) {
            clearFrom('province');
            if (!regionCode) return Promise.resolve();
            setStatus('Loading provinces…');
            return fetchJson('/regions/' + regionCode + '/provinces/').then(function (items) {
                if (items.length === 0) {
                    // NCR: no provinces, cities hang off the region.
                    fill('province', [], 'No province (Metro Manila)');
                    levels.province.select.required = !optional && (false);
                    levels.province.text.value = '';
                    setStatus('');
                    return loadCities('/regions/' + regionCode + '/cities-municipalities/', preselect && preselect.city, preselect && preselect.barangay,
                        preselect && preselect.cityName, preselect && preselect.barangayName);
                }
                levels.province.select.required = !optional && (true);
                fill('province', items, 'Select province');
                setStatus('');
                const pick = preselect && preselect.province
                    ? items.find(function (it) { return it.code === preselect.province; })
                    : (preselect && preselect.provinceName ? findByName(items, preselect.provinceName) : null);
                if (pick) {
                    choose('province', pick.code);
                    return loadCities('/provinces/' + pick.code + '/cities-municipalities/', preselect.city, preselect.barangay,
                        preselect.cityName, preselect.barangayName);
                }
            });
        }

        function loadCities(path, cityCode, barangayCode, cityName, barangayName) {
            clearFrom('city');
            setStatus('Loading cities and municipalities…');
            return fetchJson(path).then(function (items) {
                fill('city', items, 'Select city / municipality');
                setStatus('');
                let pick = cityCode ? items.find(function (it) { return it.code === cityCode; }) : null;
                if (!pick && cityName) pick = findByName(items, cityName);
                if (pick) {
                    choose('city', pick.code);
                    return loadBarangays(pick.code, barangayCode, barangayName);
                }
            });
        }

        function loadBarangays(cityCode, barangayCode, barangayName) {
            clearFrom('barangay');
            if (!cityCode) return Promise.resolve();
            setStatus('Loading barangays…');
            return fetchJson('/cities-municipalities/' + cityCode + '/barangays/').then(function (items) {
                fill('barangay', items, 'Select barangay');
                setStatus('');
                let pick = barangayCode ? items.find(function (it) { return it.code === barangayCode; }) : null;
                if (!pick && barangayName) pick = findByName(items, barangayName);
                if (pick) {
                    choose('barangay', pick.code);
                }
            });
        }

        // Wire the dropdowns.
        levels.region.select.addEventListener('change', function () {
            choose('region', this.value);
            loadProvinces(this.value, null).catch(goManual);
        });
        levels.province.select.addEventListener('change', function () {
            choose('province', this.value);
            if (this.value) {
                loadCities('/provinces/' + this.value + '/cities-municipalities/').catch(goManual);
            } else {
                clearFrom('city');
            }
        });
        levels.city.select.addEventListener('change', function () {
            choose('city', this.value);
            loadBarangays(this.value).catch(goManual);
        });
        levels.barangay.select.addEventListener('change', function () {
            choose('barangay', this.value);
        });

        // Start: previous choice by CODE (after a failed submit), else a
        // saved address by NAME (My Profile: the database keeps names, not
        // region/province/city codes - 2026-09-30), else the defaults.
        const saved = {
            region: levels.region.code.value,
            province: levels.province.code.value,
            city: levels.city.code.value,
            barangay: levels.barangay.code.value
        };
        const savedNames = {
            region: levels.region.text.value,
            provinceName: levels.province.text.value,
            cityName: levels.city.text.value,
            barangayName: levels.barangay.text.value
        };
        order.forEach(function (n) {
            levels[n].select.dataset.placeholder = levels[n].select.options[0] ? levels[n].select.options[0].textContent : 'Select';
        });

        // Used by the location finder - see window.GabayAddressPicker.
        root._applyNames = function (names) {
            const first = function (v) { return Array.isArray(v) ? (v.filter(Boolean)[0] || '') : (v || ''); };
            if (manual) {
                order.forEach(function (n) { levels[n].text.value = first(names[n]); });
                return Promise.resolve({ region: !!first(names.region), province: !!first(names.province), city: !!first(names.city), barangay: !!first(names.barangay), manual: true });
            }
            return fetchJson('/regions/').then(function (regions) {
                const region = findByName(regions, names.region);
                if (!region) return null;
                choose('region', region.code);
                return loadProvinces(region.code, { provinceName: names.province, cityName: names.city, barangayName: names.barangay });
            }).then(function () {
                const got = {};
                order.forEach(function (n) { got[n] = levels[n].select.value !== '' || (n === 'province' && levels.province.select.disabled && levels.region.select.value !== ''); });
                return got;
            }).catch(function () {
                goManual();
                order.forEach(function (n) { levels[n].text.value = first(names[n]); });
                return { region: !!first(names.region), province: !!first(names.province), city: !!first(names.city), barangay: !!first(names.barangay), manual: true };
            });
        };

        setStatus('Loading regions…');
        fetchJson('/regions/').then(function (regions) {
            fill('region', regions, 'Select region');
            setStatus('');
            let region = saved.region ? regions.find(function (r) { return r.code === saved.region; }) : null;
            let preselect = region ? saved : null;
            if (!region && savedNames.region) {
                region = findByName(regions, savedNames.region);
                preselect = region ? savedNames : null;
            }
            if (!region && !saved.region && !savedNames.region) {
                region = findByName(regions, root.dataset.defaultRegion);
                preselect = region ? { provinceName: root.dataset.defaultProvince } : null;
            }
            if (region) {
                choose('region', region.code);
                return loadProvinces(region.code, preselect);
            }
        }).catch(goManual);
    }

    // Fill the picker from names (assets/js/location-finder.js, 2026-09-30):
    // names = { region: [...], province: [...], city: [...], barangay: [...] }
    // (each a name or a list of candidate names). Resolves to which levels
    // ended up selected, e.g. { region: true, province: true, city: true,
    // barangay: false } - anything false is left for the person to pick.
    window.GabayAddressPicker = {
        applyNames: function (root, names) {
            return root && root._applyNames ? root._applyNames(names) : Promise.resolve({});
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-address-picker]').forEach(initPicker);
    });
})();