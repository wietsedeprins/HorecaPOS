/* HorecaPOS - kassa zonder internet (Sprint 21A).

   Zit tussen api.js en kassa.js: dezelfde HorecaApi-functies, maar
   - geslaagde antwoorden (toestel, catalogus, zaalplan, ★ Vaak, rekeningen) worden bewaard
     in IndexedDB van deze browser;
   - zonder verbinding komen die antwoorden uit de bewaarde kopie;
   - bestellen (POST .../sends) en afrekenen (POST /pos/tickets, alleen cash en kaart manueel)
     gaan dan in een wachtrij, met het echte tijdstip en een voorlopig ticketnummer (T<toestel>-0001);
   - zodra de server weer antwoordt, gaat de wachtrij in volgorde naar POST /api/v1/pos/offline.
   Elke handeling houdt de UUID van de kassa: twee keer doorsturen boekt niets dubbel.

   Sprint 21B:
   - wisselen met PIN zonder internet, voor wie de laatste 24 uur op dit toestel met PIN aanmeldde
     (niet eigenaars en managers). Het toestel bewaart daarvoor een afgeleide van de PIN
     (PBKDF2-SHA-256, eigen zout), nooit de PIN zelf; 5 foute pogingen = wachten op internet;
   - is het internet terug na een offline wissel, dan vergrendelt de kassa ook op de server en
     meldt de medewerker zich opnieuw aan (anders zou de server een andere naam gebruiken);
   - elke aanvraag vermeldt hoeveel er nog te versturen is (kop X-Offline-Pending), zodat de
     dagafsluiting kan waarschuwen;
   - bij een offline bestelling zegt de kassa wat de keuken en de bar mondeling moeten horen.

   Wat níet zonder internet kan (bewust): eigenaar/manager aanmelden, korting, terugbetalen,
   drankkaart/saldo, betaalterminal, lade, X/Z, tafels verplaatsen/samenvoegen. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    if (!api || !window.indexedDB) { return; }

    var raw = { get: api.get, post: api.post, getConditional: api.getConditional, put: api.put, patch: api.patch, del: api.del };
    var GET_TIMEOUT = 8000;
    var POST_TIMEOUT = 10000;
    var BATCH = 50;
    var MAX_ORDERS = 80;
    var PIN_ITERATIONS = 100000;
    var PIN_MAX_FAILS = 5;

    var mem = { device: null, catalog: null, catalogEtag: null, floor: null, favorites: null, orders: {}, local: {}, tickets: {}, queue: [], seq: 0, pins: {}, stale: false };
    var status = { offline: false, syncing: false, waitStaff: false, error: null, last: null, otherDevice: false };
    var listeners = [];

    // ---------------------------------------------------------------- opslag (IndexedDB)

    var dbp = new Promise(function (resolve) {
        var req;
        try { req = indexedDB.open('horecapos-offline', 1); } catch (e) { resolve(null); return; }
        req.onupgradeneeded = function () { req.result.createObjectStore('kv'); };
        req.onsuccess = function () { resolve(req.result); };
        req.onerror = function () { resolve(null); }; // privé-venster e.d.: alleen in het geheugen
    });

    var KEYS = ['device', 'catalog', 'catalogEtag', 'floor', 'favorites', 'orders', 'local', 'tickets', 'queue', 'seq', 'pins', 'stale'];

    var ready = dbp.then(function (db) {
        if (!db) { return; }
        return new Promise(function (resolve) {
            var tx = db.transaction('kv', 'readonly');
            var store = tx.objectStore('kv');
            KEYS.forEach(function (k) {
                var r = store.get(k);
                r.onsuccess = function () { if (r.result !== undefined) { mem[k] = r.result; } };
            });
            tx.oncomplete = resolve;
            tx.onerror = resolve;
            tx.onabort = resolve;
        });
    }).then(function () { updateHeader(); render(); });

    /** Bewaart de gegeven sleutels; de belofte is pas vervuld als het écht op schijf staat. */
    function save(keys) {
        return dbp.then(function (db) {
            if (!db) { return; }
            return new Promise(function (resolve, reject) {
                var tx = db.transaction('kv', 'readwrite');
                var store = tx.objectStore('kv');
                keys.forEach(function (k) { store.put(mem[k], k); });
                tx.oncomplete = resolve;
                tx.onerror = function () { reject(tx.error); };
                tx.onabort = function () { reject(tx.error); };
            });
        });
    }

    function clone(o) { return o === null || o === undefined ? o : JSON.parse(JSON.stringify(o)); }

    function apiError(status, code, message, fields) {
        return new api.ApiError(status, { error: { code: code, message: message, fields: fields || {} } });
    }

    function offlineError(message) {
        return apiError(0, 'offline_unavailable', message || 'Niet beschikbaar zonder verbinding.');
    }

    // ---------------------------------------------------------------- verbinding

    function withTimeout(p, ms) {
        return new Promise(function (resolve, reject) {
            var t = setTimeout(function () { reject(new api.ApiError(0, null)); }, ms);
            p.then(function (v) { clearTimeout(t); resolve(v); }, function (e) { clearTimeout(t); reject(e); });
        });
    }

    function isNetwork(err) { return err && err.status === 0; }

    function goOffline() {
        if (status.offline) { return; }
        status.offline = true;
        emit();
    }

    function goOnline() {
        var was = status.offline;
        status.offline = false;
        if (was) { emit(); }
        if (mem.stale) { reconcile(); return; }
        if (mem.queue.length) { sync(); }
    }

    // ---------------------------------------------------------------- PIN zonder internet (Sprint 21B)

    function b64(buf) { return btoa(String.fromCharCode.apply(null, new Uint8Array(buf))); }
    function unb64(text) { return Uint8Array.from(atob(text), function (c) { return c.charCodeAt(0); }); }

    function derivePin(pin, salt, iterations) {
        var enc = new TextEncoder();
        return crypto.subtle.importKey('raw', enc.encode(String(pin)), 'PBKDF2', false, ['deriveBits']).then(function (key) {
            return crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt: salt, iterations: iterations }, key, 256);
        });
    }

    function sameBytes(a, b) {
        var x = new Uint8Array(a);
        var y = new Uint8Array(b);
        if (x.length !== y.length) { return false; }
        var d = 0;
        for (var i = 0; i < x.length; i++) { d |= x[i] ^ y[i]; }
        return d === 0;
    }

    /** Na een geslaagde aanmelding met internet: bewaren wat nodig is om offline de PIN na te gaan. */
    function storePin(staff, pin) {
        if (!staff || !staff.id) { return; }
        if (!staff.offline_until || !pin || !window.crypto || !crypto.subtle || !window.TextEncoder) {
            if (mem.pins[staff.id]) { delete mem.pins[staff.id]; save(['pins']); }
            return;
        }
        var salt = crypto.getRandomValues(new Uint8Array(16));
        derivePin(pin, salt, PIN_ITERATIONS).then(function (bits) {
            mem.pins[staff.id] = {
                id: staff.id, display_name: staff.display_name, permissions: staff.permissions || [],
                until: staff.offline_until, tag: staff.offline_tag, salt: b64(salt), hash: b64(bits), iterations: PIN_ITERATIONS, fails: 0
            };
            save(['pins']);
        }, function () { /* geen WebCrypto: alleen met internet aanmelden */ });
    }

    function pinUsable(entry) {
        return !!entry && Date.parse(entry.until) > Date.now() && (entry.fails || 0) < PIN_MAX_FAILS;
    }

    /** Met de lijst van de server (met internet): wie gewijzigd of verdwenen is, mag niet meer offline. */
    function prunePins(tiles) {
        var changed = false;
        var byId = {};
        (tiles || []).forEach(function (t) { byId[t.id] = t; });
        Object.keys(mem.pins).forEach(function (id) {
            var e = mem.pins[id];
            var t = byId[id];
            if (!t || !t.offline_tag || t.offline_tag !== e.tag || !(Date.parse(e.until) > Date.now())) { delete mem.pins[id]; changed = true; }
        });
        if (changed) { save(['pins']); }
    }

    function offlineLogin(data) {
        return ready.then(function () {
            var entry = mem.pins[data.user_id];
            if (!entry || !(Date.parse(entry.until) > Date.now())) {
                throw apiError(403, 'offline_not_allowed', 'Zonder internet kan alleen wie de laatste 24 uur op dit toestel met PIN aanmeldde (geen eigenaar of manager). Wacht tot het internet terug is.');
            }
            if ((entry.fails || 0) >= PIN_MAX_FAILS) {
                throw apiError(429, 'too_many_attempts', 'Te veel foute PIN\'s zonder internet. Aanmelden kan weer zodra het internet terug is.');
            }
            return derivePin(data.pin, unb64(entry.salt), entry.iterations || PIN_ITERATIONS).then(function (bits) {
                if (!sameBytes(bits, unb64(entry.hash))) {
                    entry.fails = (entry.fails || 0) + 1;
                    return save(['pins']).then(function () {
                        throw apiError(401, 'invalid_credentials', entry.fails >= PIN_MAX_FAILS ? 'Onjuiste PIN. Te veel pogingen: aanmelden kan weer zodra het internet terug is.' : 'Onjuiste PIN.');
                    });
                }
                entry.fails = 0;
                var staff = { id: entry.id, display_name: entry.display_name, permissions: entry.permissions, offline_login: true };
                if (mem.device) { mem.device.staff = staff; }
                mem.stale = true; // de server kent deze aanmelding niet
                return save(['pins', 'device', 'stale']).then(function () { emit(); return { staff: staff, csrf_token: null }; });
            });
        });
    }

    function offlineLock() {
        if (mem.device) { mem.device.staff = null; }
        mem.stale = true; // op de server is de vorige medewerker nog aangemeld
        return save(['device', 'stale']).then(function () { emit(); return { locked: true }; });
    }

    var reconciling = null;

    /**
     * Internet terug na een offline wissel of vergrendeling: ook op de server vergrendelen, zodat
     * niets op naam van de vorige medewerker gebeurt. De kassa toont dan de naam-tegels.
     */
    function reconcile() {
        if (!mem.stale) { return Promise.resolve(); }
        if (reconciling) { return reconciling; }
        reconciling = raw.post('/api/v1/device/staff/lock').then(function () {
            mem.stale = false;
            var had = mem.device && mem.device.staff;
            if (mem.device) { mem.device.staff = null; }
            return save(['device', 'stale']).then(function () {
                reconciling = null;
                status.waitStaff = mem.queue.length > 0;
                emit({ relogin: !!had });
            });
        }, function (err) {
            reconciling = null;
            if (isNetwork(err)) { goOffline(); }
            throw err;
        });
        return reconciling;
    }

    function reloginError() {
        return apiError(401, 'relogin', 'Het internet is terug: meld je opnieuw aan met je PIN.');
    }

    /** Schrijven naar de server terwijl de server een andere medewerker kent: eerst opnieuw aanmelden. */
    function guarded(fn) {
        return function (path, data) {
            if (mem.stale) { return reconcile().then(function () { throw reloginError(); }); }
            return fn(path, data).then(function (d) { goOnline(); return d; }, function (err) { if (isNetwork(err)) { goOffline(); } throw err; });
        };
    }
    api.put = guarded(raw.put);
    api.patch = guarded(raw.patch);
    api.del = guarded(function (path) { return raw.del(path); });

    // ---------------------------------------------------------------- wachtrij melden (kop)

    function updateHeader() {
        var n = mem.queue.length;
        var oldest = n ? Math.floor(Date.parse(mem.queue[0].occurred_at) / 1000) : 0;
        api.headers['X-Offline-Pending'] = n ? n + (oldest > 0 ? ';' + oldest : '') : '0';
    }

    // ---------------------------------------------------------------- bewaren wat de server zegt

    var ORDER = /^\/api\/v1\/pos\/orders\/([0-9a-f-]{36})$/i;
    var SEND = /^\/api\/v1\/pos\/orders\/([0-9a-f-]{36})\/sends$/i;

    function remember(path, data, etag) {
        var m;
        if (path === '/api/v1/device') {
            if (mem.device && data && mem.device.device && data.device && mem.device.device.id !== data.device.id && mem.queue.length) {
                status.otherDevice = true; // wachtrij hoort bij een ander (vroeger gekoppeld) toestel
            }
            if (data) { prunePins(data.tiles); }
            if (mem.stale && mem.device && data) { data.staff = mem.device.staff || null; } // de kassa weet wie er echt aan de toog staat
            mem.device = data; save(['device']);
        } else if (path === '/api/v1/catalog') {
            mem.catalog = data; mem.catalogEtag = etag || null; save(['catalog', 'catalogEtag']);
        } else if (path === '/api/v1/pos/floor') {
            mem.floor = data; save(['floor']);
        } else if (path === '/api/v1/pos/favorites') {
            mem.favorites = data; save(['favorites']);
        } else if ((m = ORDER.exec(path))) {
            rememberOrder(data);
        }
    }

    function rememberOrder(view) {
        if (!view || !view.uuid) { return; }
        delete mem.orders[view.uuid];
        mem.orders[view.uuid] = view;
        var keys = Object.keys(mem.orders);
        keys.slice(0, Math.max(0, keys.length - MAX_ORDERS)).forEach(function (k) { delete mem.orders[k]; });
        save(['orders']);
    }

    /** Uit de bewaarde kopie, met de wijzigingen die nog in de wachtrij zitten. */
    function fromCopy(path) {
        var m;
        if (path === '/api/v1/device') {
            if (!mem.device) { return null; }
            return clone(mem.device);
        }
        if (path === '/api/v1/catalog') { return clone(mem.catalog); }
        if (path === '/api/v1/pos/floor') { return mem.floor ? overlayFloor(clone(mem.floor)) : null; }
        if (path === '/api/v1/pos/favorites') { return clone(mem.favorites) || { product_ids: [] }; }
        var m = ORDER.exec(path);
        if (m) { return clone(mem.local[m[1]] || mem.orders[m[1]] || null); }
        return null;
    }

    // ---------------------------------------------------------------- HorecaApi omwikkelen

    api.get = function (path) {
        return withTimeout(raw.get(path), GET_TIMEOUT).then(function (data) {
            goOnline();
            remember(path, data);
            var m = ORDER.exec(path);
            if (m && mem.local[m[1]]) { return clone(mem.local[m[1]]); } // nog niet doorgestuurd: de kassa weet het beter
            if (path === '/api/v1/pos/floor') { return overlayFloor(data); }
            return data;
        }, function (err) {
            if (!isNetwork(err)) { throw err; }
            goOffline();
            return ready.then(function () {
                var copy = fromCopy(path);
                if (copy === null || copy === undefined) {
                    throw offlineError(ORDER.test(path) ? 'Deze rekening is niet bewaard op dit toestel en kan zonder verbinding niet geopend worden.' : undefined);
                }
                return copy;
            });
        });
    };

    api.getConditional = function (path, etag) {
        return withTimeout(raw.getConditional(path, etag), GET_TIMEOUT).then(function (r) {
            goOnline();
            if (!r.notModified) { remember(path, r.data, r.etag); }
            if (!r.notModified && path === '/api/v1/pos/floor') { r.data = overlayFloor(r.data); }
            return r;
        }, function (err) {
            if (!isNetwork(err)) { throw err; }
            goOffline();
            return ready.then(function () {
                var copy = fromCopy(path);
                if (copy === null || copy === undefined) { throw err; }
                return { notModified: false, data: copy, etag: null };
            });
        });
    };

    api.post = function (path, data) {
        var m = SEND.exec(path);
        var isPay = path === '/api/v1/pos/tickets';
        // Sprint 23: leeggoed cash teruggeven kan ook zonder internet (naar de drankkaart van een lid niet).
        var isDeposit = path === '/api/v1/pos/deposits/returns' && data && !data.member_id;
        if (path === '/api/v1/device/staff/login') {
            if (status.offline) { return offlineLogin(data); }
            return raw.post(path, data).then(function (d) {
                mem.stale = false; // nieuwe sessie op de server
                if (d && d.staff && mem.device) { mem.device.staff = d.staff; }
                save(['device', 'stale']);
                if (d && d.staff) { storePin(d.staff, data.new_pin || data.pin); }
                goOnline();
                return d;
            }, function (err) {
                if (!isNetwork(err)) { throw err; }
                goOffline();
                return offlineLogin(data);
            });
        }
        if (path === '/api/v1/device/staff/lock') {
            if (status.offline) { return offlineLock(); }
            return raw.post(path, data).then(function (d) {
                mem.stale = false;
                if (mem.device) { mem.device.staff = null; }
                save(['device', 'stale']);
                goOnline();
                return d;
            }, function (err) {
                if (!isNetwork(err)) { throw err; }
                goOffline();
                return offlineLock();
            });
        }
        if (!m && !isPay && !isDeposit) {
            if (mem.stale && !status.offline) { return reconcile().then(function () { throw reloginError(); }); }
            return raw.post(path, data).then(function (d) {
                goOnline();
                return d;
            }, function (err) {
                if (isNetwork(err)) { goOffline(); }
                throw err;
            });
        }
        return ready.then(function () {
            var offlineNow = status.offline || mem.queue.length > 0 || mem.stale;
            var queue = function () { return m ? queueSend(m[1], data) : (isDeposit ? queueDeposit(data) : queuePay(data)); };
            if (offlineNow) { return queue(); }
            return withTimeout(raw.post(path, data), POST_TIMEOUT).then(function (d) {
                goOnline();
                if (m) { rememberOrder(d); }
                return d;
            }, function (err) {
                if (!isNetwork(err)) { throw err; }
                // Geen antwoord: misschien kwam het toch aan. De wachtrij stuurt dezelfde UUID: niets dubbel.
                goOffline();
                return queue();
            });
        });
    };

    // ---------------------------------------------------------------- bestellen zonder internet

    function nowDb() { return new Date().toISOString().slice(0, 19).replace('T', ' '); }

    function currentStaff() { return mem.device && mem.device.staff ? mem.device.staff : null; }

    function findVariant(id) {
        var products = (mem.catalog && mem.catalog.products) || [];
        for (var i = 0; i < products.length; i++) {
            for (var j = 0; j < products[i].variants.length; j++) {
                if (products[i].variants[j].id === id) { return { product: products[i], variant: products[i].variants[j] }; }
            }
        }
        return null;
    }

    function menuName(id) {
        var m = ((mem.catalog && mem.catalog.menus) || []).filter(function (x) { return x.id === id; })[0];
        return m ? m.name : 'Menu';
    }

    function findModifier(id) {
        var groups = (mem.catalog && mem.catalog.modifier_groups) || [];
        for (var i = 0; i < groups.length; i++) {
            for (var j = 0; j < groups[i].modifiers.length; j++) {
                if (groups[i].modifiers[j].id === id) { return groups[i].modifiers[j]; }
            }
        }
        return null;
    }

    function areaName(id) {
        var a = ((mem.catalog && mem.catalog.areas) || []).filter(function (x) { return x.id === id; })[0];
        return a ? a.name : null;
    }

    function tableOf(id) {
        return ((mem.floor && mem.floor.tables) || []).filter(function (t) { return t.id === id; })[0] || null;
    }

    function recompute(view) {
        var total = 0;
        var open = 0;
        view.sends.forEach(function (s) {
            s.lines.forEach(function (l) {
                if (l.voided_at) { return; }
                total += l.line_total_cents;
                open += (l.line_total_cents / l.quantity) * (l.quantity - (l.paid_quantity || 0));
            });
        });
        view.total_cents = total;
        view.outstanding_cents = Math.round(open);
        if (view.sends.length && open === 0) { view.status = 'closed'; }
    }

    function queueSend(uuid, payload) {
        var staff = currentStaff();
        if (!staff) { return Promise.reject(offlineError('Niemand aangemeld op dit toestel.')); }
        var dup = mem.queue.filter(function (op) { return op.id === payload.batch_uuid; })[0];
        if (dup) { var again = clone(mem.local[dup.order_uuid]); again.offline = true; return Promise.resolve(again); } // dubbele tik

        var view = clone(mem.local[uuid] || mem.orders[uuid] || null);
        var meta = payload.order || null;
        var created = false;
        if (!view) {
            if (!meta) { return Promise.reject(offlineError('Deze rekening is niet bewaard op dit toestel en kan zonder verbinding niet aangevuld worden.')); }
            var t = meta.table_id ? tableOf(meta.table_id) : null;
            view = {
                uuid: uuid, number: 'offline', business_date: null, order_type: meta.order_type,
                service_mode: meta.order_type === 'take_away' ? 'take_away' : 'eat_in',
                table: t ? { id: t.id, name: t.name, part: 'A', display: t.name, open_parts: ['A'] } : null,
                label: null, covers: null, status: 'open', is_member: !!meta.is_member, member: null, note: null,
                opened_at: nowDb(), total_cents: 0, outstanding_cents: 0, sends: [], offline: true
            };
            created = true;
        }
        if (view.status !== 'open') { return Promise.reject(apiError(409, 'order_closed', 'Deze bestelling is al afgesloten.')); }

        var lines = [];
        var groups = {};
        var order = [];
        for (var i = 0; i < (payload.lines || []).length; i++) {
            var pl = payload.lines[i];
            var found = findVariant(pl.variant_id);
            if (!found || !pl.uuid || typeof pl.charged_unit_cents !== 'number') {
                return Promise.reject(apiError(422, 'validation_failed', 'Dit product kan zonder verbinding niet besteld worden.'));
            }
            var mods = (pl.modifier_ids || []).map(findModifier).filter(Boolean).map(function (x) { return { id: x.id, name: x.name, price_delta_cents: x.price_delta_cents }; });
            var modSum = mods.reduce(function (s, x) { return s + x.price_delta_cents; }, 0);
            var takeAway = view.service_mode === 'take_away';
            var line = {
                id: 'u:' + pl.uuid, uuid: pl.uuid, variant_id: pl.variant_id,
                product_name: found.product.name, variant_name: found.variant.name || null,
                quantity: pl.quantity, unit_price_cents: pl.charged_unit_cents - modSum, modifiers_price_cents: modSum,
                line_total_cents: pl.charged_unit_cents * pl.quantity,
                tax_label: takeAway ? found.product.tax_label_take_away : found.product.tax_label_eat_in,
                note: pl.note || null, modifiers: mods, voided_at: null, paid_quantity: 0, offline: true,
                menu: pl.menu ? { id: pl.menu.menu_id, group: pl.menu.group, name: menuName(pl.menu.menu_id) } : null // Sprint 26
            };
            lines.push(line);
            var key = (found.product.production_area_id || 0) + '|' + (pl.course || 0);
            if (!groups[key]) { groups[key] = { area: areaName(found.product.production_area_id), course: pl.course || null, lines: [] }; order.push(key); }
            groups[key].lines.push(line);
        }
        if (!lines.length) { return Promise.reject(apiError(422, 'validation_failed', 'Geen regels.')); }
        var seq = view.sends.length;
        order.forEach(function (k) {
            seq++;
            view.sends.push({ id: 'offline-' + payload.batch_uuid + '-' + seq, sequence: seq, course: groups[k].course, status: 'new', sent_at: nowDb(), area: groups[k].area, lines: groups[k].lines, offline: true });
        });
        recompute(view);

        var opMeta = meta || { order_type: view.order_type, table_id: view.table ? view.table.id : null };
        if (view.table && view.table.part) { opMeta.table_part = view.table.part; }
        mem.queue.push({
            type: 'send', id: payload.batch_uuid, order_uuid: uuid, order: opMeta,
            lines: payload.lines.map(function (l) {
                var q = { uuid: l.uuid, variant_id: l.variant_id, quantity: l.quantity, modifier_ids: l.modifier_ids || [], note: l.note || null, course: l.course || null, charged_unit_cents: l.charged_unit_cents };
                if (l.menu) { q.menu = l.menu; } // Sprint 26: onderdeel van een menu (de server controleert bij het doorsturen)
                return q;
            }),
            occurred_at: new Date().toISOString(), user_id: staff.id, offline_ref: null, offline_login: !!staff.offline_login
        });
        mem.local[uuid] = view;
        return save(['queue', 'local']).then(function () {
            emit();
            var out = clone(view);
            out.created = created;
            out.offline = true; // in de wachtrij (ook bij een bestaande rekening)
            // Sprint 21B: wat de keuken en de bar nu mondeling moeten horen (geen bon zonder internet).
            out.call_out = order.filter(function (k) { return groups[k].area; }).map(function (k) {
                return {
                    area: groups[k].area, course: groups[k].course,
                    lines: groups[k].lines.map(function (l) {
                        return l.quantity + ' × ' + l.product_name + (l.variant_name ? ' ' + l.variant_name : '')
                            + (l.modifiers.length ? ' (' + l.modifiers.map(function (x) { return x.name; }).join(', ') + ')' : '') + (l.note ? ' — ' + l.note : '');
                    })
                };
            });
            return out;
        });
    }

    // ---------------------------------------------------------------- afrekenen zonder internet

    function roundCash(c) { return c < 0 ? -roundCash(-c) : Math.floor((c + 2) / 5) * 5; }

    function lineById(id) {
        var views = [mem.local, mem.orders];
        for (var v = 0; v < views.length; v++) {
            var keys = Object.keys(views[v]);
            for (var k = 0; k < keys.length; k++) {
                var view = views[v][keys[k]];
                for (var s = 0; s < view.sends.length; s++) {
                    for (var l = 0; l < view.sends[s].lines.length; l++) {
                        if (view.sends[s].lines[l].id === id) { return { order: keys[k], line: view.sends[s].lines[l] }; }
                    }
                }
            }
        }
        return null;
    }

    function queuePay(payload) {
        var staff = currentStaff();
        if (!staff) { return Promise.reject(offlineError('Niemand aangemeld op dit toestel.')); }
        if (mem.tickets[payload.ticket_uuid]) { return Promise.resolve(clone(mem.tickets[payload.ticket_uuid])); }
        var invalid = function (field, text) { return Promise.reject(apiError(422, 'validation_failed', text, (function () { var f = {}; f[field] = text; return f; })())); };

        if (payload.discount || (payload.lines || []).some(function (l) { return l.discount; })) {
            return invalid('discount', 'Geen korting zonder verbinding.');
        }
        var payments = payload.payments || [];
        if (!payments.length || payments.some(function (p) { return (p.method !== 'cash' && p.method !== 'card') || p.terminal_payment_uuid || p.from_balance; })) {
            return invalid('payments', 'Zonder verbinding alleen cash of kaart (manueel, op een losse terminal).');
        }

        var selected = [];
        var total = 0;
        for (var i = 0; i < payload.lines.length; i++) {
            var pl = payload.lines[i];
            var hit = lineById(pl.order_line_id);
            if (!hit) { return invalid('lines', 'Deze rekening is niet bewaard op dit toestel.'); }
            var left = hit.line.quantity - (hit.line.paid_quantity || 0);
            if (pl.quantity < 1 || pl.quantity > left) { return Promise.reject(apiError(409, 'already_paid', 'Een deel van deze regels is al betaald.')); }
            var unit = hit.line.line_total_cents / hit.line.quantity;
            total += unit * pl.quantity;
            selected.push({ hit: hit, quantity: pl.quantity, unit: unit });
        }
        total = Math.round(total);

        var card = 0;
        var tips = 0;
        var cash = null;
        payments.forEach(function (p) {
            if (p.method === 'card') { card += p.amount_cents || 0; tips += p.tip_cents || 0; } else { cash = p; }
        });
        var rest = total - card;
        var due = 0;
        var change = 0;
        if (cash) {
            if (rest <= 0) { return invalid('payments', 'Cash is niet meer nodig.'); }
            due = roundCash(rest);
            var tendered = typeof cash.tendered_cents === 'number' ? cash.tendered_cents : due;
            if (tendered < due) { return invalid('payments', 'Cash te betalen: ' + api.euro(due) + ' (afgerond op 5 cent).'); }
            change = tendered - due;
        } else if (rest !== 0) {
            return invalid('payments', 'De betalingen moeten samen ' + api.euro(total) + ' zijn.');
        }
        var rounding = cash ? due - rest : 0;

        mem.seq = (mem.seq || 0) + 1;
        var deviceId = mem.device && mem.device.device ? mem.device.device.id : 0;
        var ref = 'T' + deviceId + '-' + String(mem.seq).padStart(4, '0');

        // Regels als betaald markeren op de lokale rekening(en).
        var touched = {};
        selected.forEach(function (s) {
            if (!mem.local[s.hit.order]) { mem.local[s.hit.order] = clone(mem.orders[s.hit.order]); }
            touched[s.hit.order] = true;
        });
        selected.forEach(function (s) {
            var view = mem.local[s.hit.order];
            view.sends.forEach(function (snd) {
                snd.lines.forEach(function (l) { if (l.id === s.hit.line.id) { l.paid_quantity = (l.paid_quantity || 0) + s.quantity; } });
            });
        });
        Object.keys(touched).forEach(function (k) { recompute(mem.local[k]); });

        mem.queue.push({
            type: 'pay', id: payload.ticket_uuid,
            lines: selected.map(function (s) {
                return typeof s.hit.line.id === 'string' ? { line_uuid: s.hit.line.uuid, quantity: s.quantity } : { order_line_id: s.hit.line.id, quantity: s.quantity };
            }),
            payments: payments.map(function (p) {
                return p.method === 'cash' ? { method: 'cash', tendered_cents: typeof p.tendered_cents === 'number' ? p.tendered_cents : due }
                    : { method: 'card', amount_cents: p.amount_cents, tip_cents: p.tip_cents || 0, reference: p.reference || null };
            }),
            total_cents: total + rounding,
            occurred_at: new Date().toISOString(), user_id: staff.id, offline_ref: ref, offline_login: !!staff.offline_login
        });

        var ticket = {
            id: null, uuid: payload.ticket_uuid, type: 'sale', number: ref, offline: true,
            title: 'VOORLOPIG TICKET (zonder internet)',
            header: { name: mem.device && mem.device.location ? mem.device.location.name : '' },
            issued_at: nowDb(), issued_by: staff.display_name, refund_of: null, member_number: null,
            lines: selected.map(function (s) {
                var l = s.hit.line;
                return {
                    product_name: l.product_name, variant_name: l.variant_name, tax_label: l.tax_label, quantity: s.quantity,
                    unit_gross_cents: s.unit, gross_cents: Math.round(s.unit * s.quantity), discount_cents: 0, refunded_quantity: s.quantity,
                    modifiers_text: (l.modifiers || []).map(function (x) { return x.name; }).join(', ')
                };
            }),
            gross_cents: total, discount_cents: 0, total_cents: total, rounding_cents: rounding, paid_cents: total + rounding, tip_cents: tips,
            payments: payments.map(function (p) {
                return p.method === 'cash'
                    ? { method: 'cash', amount_cents: due, tendered_cents: due + change, change_cents: change, tip_cents: 0 }
                    : { method: 'card', amount_cents: p.amount_cents, tendered_cents: null, change_cents: null, tip_cents: p.tip_cents || 0 };
            }),
            vat: [], reason: null,
            disclaimer: 'Voorlopig nummer ' + ref + ', gemaakt zonder internet. Het definitieve ticket volgt na het doorsturen.',
            print: { printed: false, drawer: false }
        };
        mem.tickets[payload.ticket_uuid] = ticket;
        return save(['queue', 'local', 'tickets', 'seq']).then(function () { emit(); return clone(ticket); });
    }

    /** Leeggoed terug zonder internet: cash, met de prijzen uit de bewaarde catalogus. */
    function queueDeposit(payload) {
        var staff = currentStaff();
        if (!staff) { return Promise.reject(offlineError('Niemand aangemeld op dit toestel.')); }
        var total = 0;
        var lines = [];
        var bad = (payload.lines || []).some(function (l) {
            var hit = findVariant(l.variant_id);
            if (!hit || !hit.product.is_deposit) { return true; }
            total += hit.variant.price_cents * l.quantity;
            lines.push({ variant_id: l.variant_id, quantity: l.quantity });
            return false;
        });
        if (bad || !lines.length) { return Promise.reject(apiError(422, 'validation_failed', 'Deze waarborg staat niet op dit toestel.', { lines: 'Deze waarborg staat niet op dit toestel.' })); }
        if (mem.queue.some(function (op) { return op.id === payload.return_uuid; })) {
            return Promise.resolve({ offline: true, uuid: payload.return_uuid, cash_cents: total, tokens: null });
        }
        mem.seq = (mem.seq || 0) + 1;
        var deviceId = mem.device && mem.device.device ? mem.device.device.id : 0;
        mem.queue.push({
            type: 'deposit', id: payload.return_uuid, lines: lines, total_cents: total,
            occurred_at: new Date().toISOString(), user_id: staff.id, offline_ref: 'W' + deviceId + '-' + String(mem.seq).padStart(4, '0'), offline_login: !!staff.offline_login
        });
        return save(['queue', 'seq']).then(function () { emit(); return { offline: true, uuid: payload.return_uuid, cash_cents: total, tokens: null }; });
    }

    // ---------------------------------------------------------------- zaalplan met de lokale rekeningen

    function summary(view) {
        var last = null;
        view.sends.forEach(function (s) { if (!last || s.sent_at > last) { last = s.sent_at; } });
        return {
            uuid: view.uuid, number: view.number, order_type: view.order_type, covers: view.covers,
            part: view.table ? view.table.part : null, label: view.label || (view.offline ? 'offline' : null), opened_at: view.opened_at,
            total_cents: view.total_cents, outstanding_cents: view.outstanding_cents, ready: false, last_sent_at: last, offline: true
        };
    }

    function overlayFloor(floor) {
        if (!floor) { return floor; }
        Object.keys(mem.local).forEach(function (uuid) {
            var view = mem.local[uuid];
            var without = function (list) { return (list || []).filter(function (o) { return o.uuid !== uuid; }); };
            floor.counter_orders = without(floor.counter_orders);
            floor.tables.forEach(function (t) { t.orders = without(t.orders); t.order = t.orders[0] || null; });
            if (view.status !== 'open') { return; }
            var s = summary(view);
            var t = view.table ? floor.tables.filter(function (x) { return x.id === view.table.id; })[0] : null;
            if (t) { t.orders.push(s); t.order = t.orders[0]; } else { floor.counter_orders.push(s); }
        });
        return floor;
    }

    // ---------------------------------------------------------------- doorsturen

    function sync() {
        if (mem.stale) { reconcile().catch(function () {}); return; }
        if (status.syncing || !mem.queue.length || status.otherDevice) { render(); return; }
        status.syncing = true;
        status.error = null;
        render();
        var ops = mem.queue.slice(0, BATCH);
        raw.post('/api/v1/pos/offline', { ops: ops }).then(function (r) {
            status.offline = false;
            status.waitStaff = false;
            var done = {};
            var counts = { done: 0, flagged: 0, rejected: 0 };
            (r.results || []).forEach(function (x) {
                done[x.id] = true;
                counts[x.status] = (counts[x.status] || 0) + 1;
            });
            mem.queue = mem.queue.filter(function (op) { return !done[op.id]; });
            status.last = counts;
            if (!mem.queue.length) {
                // Alles staat op de server: vanaf nu weer de echte rekeningen en tickets.
                mem.local = {};
                mem.tickets = {};
                Object.keys(mem.orders).forEach(function (k) { if (mem.orders[k].offline) { delete mem.orders[k]; } });
            }
            return save(['queue', 'local', 'tickets', 'orders']).then(function () {
                status.syncing = false;
                emit({ synced: counts, remaining: mem.queue.length });
                if (mem.queue.length && (r.results || []).length) { setTimeout(sync, 0); }
            });
        }, function (err) {
            status.syncing = false;
            if (isNetwork(err)) { status.offline = true; }
            else if (err.status === 401 || err.code === 'staff_locked' || err.code === 'unauthenticated') { status.waitStaff = true; }
            else { status.error = api.errorText(err); }
            emit();
        });
    }

    /** Elke 15 s kijken of de server er weer is (zolang er iets wacht of we offline zijn). */
    function probe() {
        if (!status.offline && !mem.queue.length && !mem.stale) { return; }
        if (status.syncing) { return; }
        withTimeout(raw.get('/api/v1/device'), GET_TIMEOUT).then(function (d) {
            remember('/api/v1/device', d);
            status.offline = false;
            if (mem.stale) { emit(); reconcile().catch(function () {}); return; }
            if (d && !d.staff && mem.queue.length) { status.waitStaff = true; emit(); return; }
            status.waitStaff = false;
            emit();
            sync();
        }, function (err) {
            if (isNetwork(err)) { goOffline(); }
        });
    }

    setInterval(probe, 15000);
    window.addEventListener('online', probe);
    window.addEventListener('offline', goOffline);

    // ---------------------------------------------------------------- melding bovenaan

    var banner = null;

    function render() {
        if (!banner) {
            banner = document.createElement('div');
            banner.className = 'offline-banner';
            banner.setAttribute('role', 'status');
            banner.hidden = true;
            var head = document.querySelector('.pos-head');
            if (head && head.parentNode) { head.parentNode.insertBefore(banner, head.nextSibling); } else { document.body.insertBefore(banner, document.body.firstChild); }
        }
        var n = mem.queue.length;
        var text = '';
        var cls = 'offline-banner';
        if (status.otherDevice) {
            text = '⚠ Er wachten ' + n + ' offline verkopen van een vorige koppeling van deze browser. Vraag de beheerder om ze manueel te boeken.';
            cls += ' is-error';
        } else if (status.offline) {
            text = '📡 Geen internet — de kassa werkt verder (cash en kaart manueel).' + (n ? ' ' + n + ' te versturen.' : '');
            cls += ' is-offline';
        } else if (n && status.waitStaff) {
            text = '🔄 Verbinding terug. Meld je aan om ' + n + ' offline ' + (n === 1 ? 'verkoop' : 'verkopen') + ' door te sturen.';
        } else if (n && status.error) {
            text = '⚠ Doorsturen lukt niet: ' + status.error + ' (' + n + ' wachten; nieuwe poging volgt).';
            cls += ' is-error';
        } else if (n) {
            text = '🔄 Verbinding terug: ' + n + ' offline ' + (n === 1 ? 'verkoop wordt' : 'verkopen worden') + ' doorgestuurd…';
        }
        banner.className = cls;
        banner.textContent = text;
        banner.hidden = !text;
        document.body.classList.toggle('is-offline', status.offline);
    }

    function emit(detail) {
        updateHeader();
        render();
        listeners.forEach(function (f) { try { f(detail || null); } catch (e) { /* luisteraar mag niets breken */ } });
    }

    // Kassa offline openen (Sprint 21A): service worker bewaart de pagina en de bestanden.
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register(api.base + '/kassa-sw', { scope: api.base + '/' }).then(function () {
            return navigator.serviceWorker.ready;
        }).then(function (reg) {
            // Deze pagina en haar bestanden meteen bewaren (bij het eerste bezoek liepen ze nog niet via de worker).
            var urls = [location.href.split('#')[0]];
            (performance.getEntriesByType ? performance.getEntriesByType('resource') : []).forEach(function (e) {
                if (e.name.indexOf(location.origin + api.base + '/assets/') === 0) { urls.push(e.name); }
            });
            if (reg.active) { reg.active.postMessage({ type: 'precache', urls: urls }); }
        }).catch(function () { /* niet ondersteund: alleen online */ });
    }

    window.HorecaOffline = {
        active: function () { return status.offline || mem.queue.length > 0; },
        offline: function () { return status.offline; },
        pending: function () { return mem.queue.length; },
        /** Sprint 21B: kan deze medewerker hier zonder internet aanmelden? */
        canLogin: function (userId) { return pinUsable(mem.pins[userId]); },
        /** Kan er na vergrendelen zonder internet nog iemand aanmelden? */
        anyLogin: function () { return Object.keys(mem.pins).some(function (k) { return pinUsable(mem.pins[k]); }); },
        onChange: function (f) { listeners.push(f); },
        sync: probe,
        ready: ready
    };
})();
