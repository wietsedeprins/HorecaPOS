/* HorecaPOS - kassa/tablet: PIN, tafeloverzicht, bestellen, versturen, afrekenen, lade en rapporten.
   Sprint UI: gekleurde productknoppen, uitschuifpaneel op de gsm, twee kolommen op de tablet, ★ Vaak,
   zoeken, vegen om te verwijderen, afrekenen in twee stappen, bevestigingsscherm, menu ☰. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    // Sprint 21A: kassa zonder internet (offline.js); ontbreekt het, dan gewoon altijd online.
    var offline = window.HorecaOffline || { active: function () { return false; }, offline: function () { return false; }, pending: function () { return 0; }, onChange: function () {}, canLogin: function () { return false; }, anyLogin: function () { return false; } };
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var PHONE = window.matchMedia('(max-width: 760px)');
    var LONG_MINUTES = 45; // tafel zonder nieuwe bestelling: ⏱ op de tegel (U7)
    var state = {
        info: null, staff: null, selected: null, pin: '', lockTimer: null, mode: null,
        catalog: null, catalogEtag: null, floor: null, floorEtag: null, zone: null, floorTimer: null, floorPauseUntil: 0, floorRenderedAt: 0,
        order: null, category: null, checkout: null, ticket: null, report: null,
        printers: null, printerTimer: null, ticketPrinted: false,
        favorites: [], favoritesAt: 0, searching: false, search: '', bump: null, paidTimer: null,
        terminal: null, termTimer: null
    };

    // ---------------------------------------------------------------- algemeen

    var BACKABLE = ['pin', 'order', 'checkout', 'ticket', 'drawer', 'tickets', 'report', 'availability'];

    function show(mode) {
        if (mode !== state.mode && Date.now() - toastShownAt > 600) { $('[data-bind="toast"]').hidden = true; }
        state.mode = mode;
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) {
            n.hidden = n.getAttribute('data-when') !== mode;
        });
        var staffMode = ['floor', 'order', 'availability', 'checkout', 'ticket', 'drawer', 'tickets', 'report'].indexOf(mode) !== -1;
        $('[data-staff-bar]').hidden = !staffMode;
        $('[data-bind="main"]').classList.toggle('fill', mode === 'order' || mode === 'checkout');
        $('[data-action="head-back"]').hidden = BACKABLE.indexOf(mode) === -1;
        $('[data-action="search"]').hidden = mode !== 'order';
        closeMenu();
        if (mode !== 'order') { closeSheet(); }
        if (['floor', 'tiles', 'pin', 'unpaired'].indexOf(mode) !== -1) { setTitle(deviceTitle()); }
        if (mode !== 'floor') { stopFloorPolling(); }
        var stockBox = $('[data-bind="stock-alert"]');
        if (stockBox) { stockBox.hidden = mode !== 'floor' || !(state.stockLow && state.stockLow.length); }
    }

    function setTitle(text) { $('[data-bind="device-name"]').textContent = text; }

    function deviceTitle() { return state.info ? state.info.location.name + ' · ' + state.info.device.name : 'HorecaPOS'; }

    function fail(err) {
        if (err && err.code === 'staff_locked') { toTiles(); return; }
        if (err && err.code === 'device_not_paired') { show('unpaired'); return; }
        api.message(msg, api.errorText(err));
        api.buzz();
    }

    var toastTimer = null;
    var toastShownAt = 0;

    /** Korte bevestiging die vanzelf verdwijnt; een eerdere foutmelding is dan achterhaald. */
    function ok(text) {
        api.message(msg, '');
        var t = $('[data-bind="toast"]');
        t.textContent = text;
        t.hidden = false;
        toastShownAt = Date.now();
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { t.hidden = true; }, 2800);
    }

    function can(p) { return state.staff && (state.staff.permissions || []).indexOf(p) !== -1; }

    function button(text, cls, onClick) {
        var b = el('button', text, cls);
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function isPhone() { return PHONE.matches; }

    // ---------------------------------------------------------------- menu ☰ (U8, U11, U14)

    function openMenu() {
        $('[data-bind="menu"]').hidden = false;
        $('.menu-backdrop').hidden = false;
        $('[data-action="menu"]').setAttribute('aria-expanded', 'true');
        $('[data-action="deposit-return"]').hidden = !can('payments.take') || !depositItems().length;
        renderPrefs();
    }

    function closeMenu() {
        $('[data-bind="menu"]').hidden = true;
        $('.menu-backdrop').hidden = true;
        $('[data-action="menu"]').setAttribute('aria-expanded', 'false');
    }

    function renderPrefs() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-pref]'), function (seg) {
            var current = api.pref(seg.getAttribute('data-pref'));
            Array.prototype.forEach.call(seg.querySelectorAll('button'), function (b) {
                var on = b.getAttribute('data-value') === current;
                b.classList.toggle('active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
        });
    }

    function headBack() {
        switch (state.mode) {
            case 'pin': api.message(msg, ''); renderTiles(); break;
            case 'order': orderBack(); break;
            case 'checkout': checkoutBack(); break;
            case 'availability': loadCatalog().then(showFloor); break;
            default: showFloor();
        }
    }

    // ---------------------------------------------------------------- keuzevenster

    var modal = { onOk: null };

    function openModal(title, build, onOk, okText) {
        $('[data-bind="modal-title"]').textContent = title;
        var body = $('[data-bind="modal-body"]');
        body.textContent = '';
        build(body);
        api.message($('[data-bind="modal-message"]'), '');
        $('[data-action="modal-ok"]').textContent = okText || 'OK';
        modal.onOk = onOk;
        $('[data-bind="modal"]').hidden = false;
    }

    function closeModal() { $('[data-bind="modal"]').hidden = true; modal.onOk = null; modal.onCancel = null; }

    function modalError(text) { api.message($('[data-bind="modal-message"]'), text); }

    // ---------------------------------------------------------------- aanmelden

    function renderTiles() {
        var box = $('[data-bind="tiles"]');
        box.textContent = '';
        var off = offline.offline();
        state.info.tiles.forEach(function (t) {
            // Sprint 21B: zonder internet alleen wie hier de laatste 24 uur aanmeldde (niet eigenaar/manager).
            var can = !off || offline.canLogin(t.id);
            var b = button(t.display_name, 'tile' + (can ? '' : ' tile-offline-no'), function () {
                if (offline.offline() && !offline.canLogin(t.id)) {
                    api.message(msg, t.display_name + ' kan zich pas aanmelden als het internet terug is (alleen wie de laatste 24 uur op dit toestel aanmeldde, en geen eigenaar of manager).');
                    api.buzz();
                    return;
                }
                choose(t);
            });
            if (!can) { b.setAttribute('aria-disabled', 'true'); b.title = 'Pas met internet'; }
            box.appendChild(b);
        });
        $('[data-bind="no-tiles"]').hidden = state.info.tiles.length > 0;
        show('tiles');
    }

    function toTiles() {
        state.staff = null;
        clearTimeout(state.lockTimer);
        api.keepAwake(false);
        closeModal();
        hidePaid();
        if (state.info) { renderTiles(); } else { load(); }
    }

    function choose(tile) {
        state.selected = tile;
        state.pin = '';
        state.pinChange = null;
        $('[data-bind="pin-name"]').textContent = tile.display_name;
        renderDots();
        api.message(msg, '');
        show('pin');
    }

    function renderDots() { $('[data-bind="pin-dots"]').textContent = state.pin.replace(/./g, '●') || ' '; }

    function buildPad() {
        var pad = $('[data-bind="pinpad"]');
        ['1', '2', '3', '4', '5', '6', '7', '8', '9', '⌫', '0', 'OK'].forEach(function (k) {
            pad.appendChild(button(k, 'pin-key', function () { key(k); }));
        });
    }

    function key(k) {
        if (k === '⌫') { state.pin = state.pin.slice(0, -1); }
        else if (k === 'OK') { submitPin(); return; }
        else if (state.pin.length < 6) { state.pin += k; }
        renderDots();
    }

    function submitPin() {
        if (state.pinChange) { return submitNewPin(); }
        if (state.pin.length < 4) { return; }
        var pin = state.pin;
        state.pin = '';
        renderDots();
        api.post('/api/v1/device/staff/login', { user_id: state.selected.id, pin: pin }).then(function (d) { loggedIn(d.staff); }, function (err) {
            // Sprint 18: eigenaar of manager met een PIN korter dan 6 cijfers: eerst een nieuwe kiezen.
            if (err && err.code === 'pin_change_required') {
                state.pinChange = { old: pin, first: null };
                $('[data-bind="pin-name"]').textContent = state.selected.display_name + ': kies een nieuwe PIN van 6 cijfers';
                api.message(msg, 'Eigenaars en managers gebruiken voortaan een PIN van 6 cijfers. Tik je nieuwe PIN en druk op OK.');
                return;
            }
            fail(err);
        });
    }

    function submitNewPin() {
        var c = state.pinChange;
        var pin = state.pin;
        state.pin = '';
        renderDots();
        if (pin.length !== 6) { api.message(msg, 'De nieuwe PIN moet 6 cijfers hebben.'); api.buzz(); return; }
        if (c.first === null) {
            c.first = pin;
            $('[data-bind="pin-name"]').textContent = state.selected.display_name + ': herhaal de nieuwe PIN';
            api.message(msg, 'Tik de nieuwe PIN nog een keer.');
            return;
        }
        if (c.first !== pin) {
            c.first = null;
            $('[data-bind="pin-name"]').textContent = state.selected.display_name + ': kies een nieuwe PIN van 6 cijfers';
            api.message(msg, 'De twee PIN\'s verschillen. Begin opnieuw.');
            api.buzz();
            return;
        }
        api.post('/api/v1/device/staff/login', { user_id: state.selected.id, pin: c.old, new_pin: pin }).then(function (d) {
            state.pinChange = null;
            ok('Nieuwe PIN opgeslagen.');
            loggedIn(d.staff);
        }, function (err) {
            c.first = null;
            $('[data-bind="pin-name"]').textContent = state.selected.display_name + ': kies een nieuwe PIN van 6 cijfers';
            fail(err);
        });
    }

    function loggedIn(staff) {
        state.staff = staff;
        $('[data-bind="staff-name"]').textContent = staff.display_name;
        $('[data-action="availability"]').hidden = !can('catalog.availability');
        $('[data-action="drawer"]').hidden = !can('cash.drawer');
        $('[data-action="tickets"]').hidden = !can('payments.take');
        $('[data-action="report"]').hidden = !can('reports.view');
        $('[data-action="volunteer"]').hidden = !can('users.manage');
        api.message(msg, '');
        state.favoritesAt = 0;
        loadCatalog().then(loadFavorites).then(showFloor);
        resetLockTimer();
        state.statusEtag = null;
        loadStatus();
        api.keepAwake(true); // U13: scherm blijft aan zolang iemand aangemeld is
        clearInterval(state.printerTimer);
        // Sprint 18: één aanvraag (met ETag) in plaats van drie; niet als de kassa niet zichtbaar is.
        state.printerTimer = setInterval(function () { if (state.staff && !document.hidden) { loadStatus(); } }, 20000);
        state.qr = null;
        loadQr();
    }

    function lock() {
        if (offline.offline() && !offline.anyLogin()) {
            api.message(msg, 'Vergrendelen kan nu niet zonder internet: daarna kan niemand zich aanmelden tot de verbinding terug is.');
            api.buzz();
            resetLockTimer();
            return;
        }
        clearTimeout(state.lockTimer);
        clearTimeout(state.termTimer);
        clearInterval(state.printerTimer);
        clearTimeout(state.qrTimer);
        state.order = null;
        api.post('/api/v1/device/staff/lock').then(toTiles, toTiles);
    }

    function resetLockTimer() {
        if (!state.info || !state.staff) { return; }
        clearTimeout(state.lockTimer);
        state.lockTimer = setTimeout(function () {
            // Sprint 21A/21B: zonder internet alleen automatisch vergrendelen als deze medewerker offline terug kan.
            if (offline.offline() && !(state.staff && offline.canLogin(state.staff.id))) { resetLockTimer(); return; }
            if (state.order && state.order.draft.length) {
                // Niet stil weggooien: waarschuwen en nog één termijn wachten.
                api.message(msg, 'Er staan nog niet-verstuurde regels open. Versturen of verwijderen; het toestel vergrendelt anders.');
                state.order.warned ? lock() : (state.order.warned = true, resetLockTimer());
                return;
            }
            lock();
        }, state.info.location.auto_lock_seconds * 1000);
    }

    // ---------------------------------------------------------------- catalogus

    function loadCatalog() {
        return api.getConditional('/api/v1/catalog', state.catalogEtag).then(function (r) {
            if (!r.notModified) { state.catalog = r.data; state.catalogEtag = r.etag; }
            // Sprint 9: actief evenement zichtbaar in de kop.
            var ev = state.catalog && state.catalog.event;
            $('[data-bind="event-badge"]').hidden = !ev;
            $('[data-bind="event-badge"]').textContent = ev ? '🎉 ' + ev.name : '';
        }, fail);
    }

    function groupById(id) { return state.catalog.modifier_groups.filter(function (g) { return g.id === id; })[0]; }

    /** Meest verkochte producten (laatste 30 dagen) voor de tab ★ Vaak; hoogstens elke 10 min opnieuw. */
    function loadFavorites() {
        if (Date.now() - state.favoritesAt < 600000) { return Promise.resolve(); }
        return api.get('/api/v1/pos/favorites').then(function (d) {
            state.favorites = d.product_ids || [];
            state.favoritesAt = Date.now();
        }, function () { /* geen ★ Vaak: geen probleem */ });
    }

    // ---------------------------------------------------------------- tafeloverzicht (U7)

    function showFloor() {
        state.order = null;
        show('floor');
        refreshFloor(true);
        stopFloorPolling();
        state.floorTimer = setInterval(function () { refreshFloor(false); }, 5000);
    }

    function stopFloorPolling() { if (state.floorTimer) { clearInterval(state.floorTimer); state.floorTimer = null; } }

    function refreshFloor(force) {
        if (!force && Date.now() < state.floorPauseUntil) { return Promise.resolve(); } // hosting vroeg om te wachten
        if (!force && document.hidden) { return Promise.resolve(); } // Sprint 18: scherm niet zichtbaar
        return api.getConditional('/api/v1/pos/floor', force ? null : state.floorEtag).then(function (r) {
            state.floorPauseUntil = 0;
            if (r.notModified) {
                // Niets nieuw, maar de minuten op de tegels lopen door.
                if (Date.now() - state.floorRenderedAt > 30000 && state.floor) { renderFloor(); }
                return;
            }
            state.floor = r.data;
            state.floorEtag = r.etag;
            renderFloor();
        }, function (err) {
            if (api.isTransient(err)) {
                // Stil opnieuw proberen; bij een hostinglimiet minstens de gevraagde tijd wachten.
                state.floorPauseUntil = Date.now() + Math.max(err.retryAfter * 1000, 10000);
                return;
            }
            fail(err);
        });
    }

    function minutesSince(iso) {
        var t = Date.parse(String(iso).replace(' ', 'T') + 'Z');
        return isNaN(t) ? 0 : Math.max(0, Math.round((Date.now() - t) / 60000));
    }

    function orderTile(label, summary, onClick) {
        var minutes = summary ? minutesSince(summary.last_sent_at || summary.opened_at) : 0;
        var long = summary && !summary.ready && minutes >= LONG_MINUTES;
        var b = button('', 'table-tile' + (summary ? ' busy' : ' free') + (summary && summary.ready ? ' ready' : '') + (long ? ' long' : ''), onClick);
        var name = el('span', label, 'table-name');
        if (summary && summary.ready) { name.appendChild(el('span', '🔔')); }
        b.appendChild(name);
        if (summary) {
            var open = summary.outstanding_cents !== undefined ? summary.outstanding_cents : summary.total_cents;
            var partial = open !== summary.total_cents;
            b.appendChild(el('span', api.euro(open), 'table-amount'));
            b.appendChild(el('span', summary.ready ? '🔔 Klaar in keuken' : (long ? '⏱ ' + minutes + ' min niets besteld' : (partial ? 'rest · ' + minutes + ' min' : minutes + ' min geleden')), 'table-info'));
            b.setAttribute('aria-label', label + ', bezet, ' + api.euro(open) + (summary.ready ? ', klaar in keuken' : ''));
        } else {
            b.appendChild(el('span', 'vrij', 'table-info'));
        }
        return b;
    }

    function renderFloor() {
        var f = state.floor;
        state.floorRenderedAt = Date.now();
        var zones = $('[data-bind="zones"]');
        zones.textContent = '';
        if ((state.zone === null || !f.areas.some(function (a) { return a.id === state.zone; })) && f.areas.length) { state.zone = f.areas[0].id; }
        if (f.areas.length > 1) {
            f.areas.forEach(function (a) {
                zones.appendChild(button(a.name, 'tab' + (a.id === state.zone ? ' active' : ''), function () { state.zone = a.id; renderFloor(); }));
            });
        } else if (f.areas.length === 1) {
            zones.appendChild(el('span', f.areas[0].name, 'zone-name'));
        }
        var grid = $('[data-bind="tables"]');
        grid.textContent = '';
        f.tables.filter(function (t) { return t.area_id === state.zone; }).forEach(function (t) {
            grid.appendChild(tableTile(t));
        });
        if (!f.tables.length) { grid.appendChild(el('p', 'Nog geen tafels. Een beheerder voegt ze toe in Beheer → Verkoop → Zaalplan.', 'muted')); }
        var counter = $('[data-bind="counter-orders"]');
        counter.textContent = '';
        $('[data-bind="counter-box"]').hidden = f.counter_orders.length === 0;
        f.counter_orders.forEach(function (o) {
            counter.appendChild(orderTile((o.order_type === 'take_away' ? 'Meenemen' : 'Toog') + ' #' + o.number + (o.label ? ' · ' + o.label : ''), o, function () { openExisting(o.uuid); }));
        });
    }

    /** Sprint 14: een tafel met meerdere rekeningen (5A, 5B) toont één tegel met het totaal. */
    function tableTile(t) {
        var parts = t.orders || (t.order ? [t.order] : []);
        var tile;
        if (parts.length > 1) {
            var sum = { total_cents: 0, outstanding_cents: 0, ready: false, opened_at: parts[0].opened_at, last_sent_at: null };
            parts.forEach(function (o) {
                sum.total_cents += o.total_cents;
                sum.outstanding_cents += o.outstanding_cents !== undefined ? o.outstanding_cents : o.total_cents;
                sum.ready = sum.ready || o.ready;
                if (o.last_sent_at && (!sum.last_sent_at || o.last_sent_at > sum.last_sent_at)) { sum.last_sent_at = o.last_sent_at; }
            });
            tile = orderTile(t.name, sum, function () { choosePart(t); });
            tile.appendChild(el('span', parts.length + ' rekeningen: ' + parts.map(function (o) { return o.part + (o.label ? ' ' + o.label : ''); }).join(' · '), 'table-parts'));
        } else {
            tile = orderTile(t.name, parts[0] || null, function () { openTable(t); });
            if (parts[0] && parts[0].label) { tile.appendChild(el('span', parts[0].label, 'table-parts')); }
        }
        if (state.qr && state.qr.byTable[t.id]) {
            var q = el('span', 'QR ' + state.qr.byTable[t.id], 'table-qr');
            q.setAttribute('aria-label', state.qr.byTable[t.id] + ' QR-bestelling(en) wachten');
            tile.appendChild(q);
        }
        return tile;
    }

    function choosePart(t) {
        openModal('Tafel ' + t.name + ': welke rekening?', function (body) {
            var grid = el('div', null, 'choice-grid');
            t.orders.forEach(function (o) {
                grid.appendChild(button(t.name + o.part + (o.label ? ' · ' + o.label : '') + ' · ' + api.euro(o.outstanding_cents !== undefined ? o.outstanding_cents : o.total_cents), 'tile tile-small', function () {
                    closeModal();
                    openExisting(o.uuid);
                }));
            });
            body.appendChild(grid);
        }, function () { return true; }, 'Sluiten');
    }

    // ---------------------------------------------------------------- bestellen

    function newOrderState(meta) {
        return { uuid: api.uuid(), meta: meta, view: null, draft: [], batch: null, warned: false, member: false };
    }

    function openTable(t) {
        if (t.orders && t.orders.length > 1) { choosePart(t); return; }
        if (t.order) { openExisting(t.order.uuid, t); return; }
        state.order = newOrderState({ order_type: 'table', table_id: t.id, tableName: t.name });
        showOrder();
    }

    function openNew(type) {
        state.order = newOrderState({ order_type: type });
        showOrder();
    }

    function openExisting(uuid, table) {
        api.get('/api/v1/pos/orders/' + uuid).then(function (view) {
            state.order = newOrderState({ order_type: view.order_type, table_id: view.table ? view.table.id : null });
            state.order.uuid = view.uuid;
            state.order.view = view;
            showOrder();
        }, function (err) {
            // Sprint 21A: zonder internet een rekening van een ander toestel: apart verder bestellen.
            if (err && err.code === 'offline_unavailable' && table) {
                openModal('Tafel ' + table.name, function (body) {
                    body.appendChild(el('p', 'Deze rekening is niet op dit toestel bewaard en kan zonder internet niet geopend worden.'));
                    body.appendChild(el('p', 'Je kunt wel een aparte rekening voor deze tafel beginnen. Bij het doorsturen komt ze als extra rekening op de tafel (bv. ' + table.name + 'B).', 'muted small'));
                }, function () {
                    state.order = newOrderState({ order_type: 'table', table_id: table.id, tableName: table.name });
                    showOrder();
                    return true;
                }, 'Aparte rekening');
                return;
            }
            fail(err);
        });
    }

    function serviceMode() {
        if (state.order.view) { return state.order.view.service_mode; }
        return state.order.meta.order_type === 'take_away' ? 'take_away' : 'eat_in';
    }

    function whereLabel() {
        var o = state.order;
        var view = o.view;
        if (o.meta.order_type === 'table') { return 'Tafel ' + (view && view.table ? (view.table.display || view.table.name) : o.meta.tableName) + (view && view.label ? ' · ' + view.label : ''); }
        return (o.meta.order_type === 'take_away' ? 'Meenemen' : 'Toog') + (view ? ' #' + view.number : '');
    }

    function showOrder() {
        api.message(msg, '');
        show('order');
        state.searching = false;
        state.search = '';
        $('[data-bind="search-row"]').hidden = true;
        $('[data-bind="search"]').value = '';
        var tabs = menuTabs();
        state.category = tabs.length ? tabs[0].id : null; // altijd beginnen bij ★ Vaak (of de eerste categorie)
        $('[data-bind="order-scroll"]').scrollTop = 0;
        renderMenu();
        renderTicket();
    }

    function categoryById(id) { return state.catalog.categories.filter(function (c) { return c.id === id; })[0]; }

    function favoriteProducts() {
        var byId = {};
        state.catalog.products.forEach(function (p) { byId[p.id] = p; });
        return state.favorites.map(function (id) { return byId[id]; }).filter(Boolean);
    }

    function menuTabs() {
        if (!state.catalog) { return []; }
        var tabs = favoriteProducts().length ? [{ id: 'fav', name: '★ Vaak', color: null }] : [];
        return tabs.concat(state.catalog.categories);
    }

    function productColor(p) {
        if (p.color) { return p.color; }
        var c = categoryById(p.category_id);
        return c ? c.color : null;
    }

    /** Zoeken zonder hoofdletters of accenten: "creme" vindt "Crème brûlée". */
    function fold(text) { return String(text).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }

    function visibleProducts() {
        var all = state.catalog.products;
        if (state.searching && state.search.trim()) {
            var q = fold(state.search.trim());
            return all.filter(function (p) { return fold(p.name).indexOf(q) !== -1 || fold(p.button_label).indexOf(q) !== -1; });
        }
        if (state.category === 'fav') { return favoriteProducts(); }
        return all.filter(function (p) { return p.category_id === state.category; });
    }

    // ---------------------------------------------------------------- menu's (Sprint 26)

    function visibleMenus() {
        var all = (state.catalog && state.catalog.menus) || [];
        if (state.searching && state.search.trim()) {
            var q = fold(state.search.trim());
            return all.filter(function (m) { return fold(m.name).indexOf(q) !== -1; });
        }
        return all.filter(function (m) { return m.category_id === state.category; });
    }

    function menuPrice(m) { return serviceMode() === 'take_away' ? m.take_away_price_cents : m.price_cents; }

    /**
     * Menuprijs verdelen over de onderdelen in verhouding tot hun gewone prijs (grootste rest eerst,
     * bij gelijkheid het eerste onderdeel; alles gratis: alles op het eerste). Zelfde berekening als
     * app/Modules/Catalog/MenuMath.php: wijzig ze samen. Online rekent de server opnieuw.
     */
    function menuAllocate(price, bases) {
        if (!bases.length) { return []; }
        var total = bases.reduce(function (s, b) { return s + b; }, 0);
        if (total <= 0) { return bases.map(function (b, i) { return i === 0 ? price : 0; }); }
        var parts = bases.map(function (b) { return Math.floor(price * b / total); });
        var rest = bases.map(function (b, i) { return { i: i, r: (price * b) % total }; }).sort(function (a, b) { return b.r - a.r || a.i - b.i; });
        var left = price - parts.reduce(function (s, p) { return s + p; }, 0);
        for (var k = 0; k < left; k++) { parts[rest[k % rest.length].i]++; }
        return parts;
    }

    /** Kies per onderdeel één product (en daarna eventueel de extra's van dat product). */
    function pickMenu(m) {
        var radios = [];
        openModal((/menu/i.test(m.name) ? '' : 'Menu ') + m.name + ' · ' + api.euro(menuPrice(m)), function (body) {
            m.slots.forEach(function (s) {
                var box = el('fieldset', null, 'modifier-group');
                box.appendChild(el('legend', s.name));
                var opts = s.options.filter(function (o) { return o.is_available; });
                opts.forEach(function (o) {
                    var hit = findVariantInCatalog(o.variant_id);
                    if (!hit) { return; }
                    var i = document.createElement('input');
                    i.type = 'radio';
                    i.name = 'slot' + s.id;
                    i.value = o.variant_id;
                    i.checked = opts.length === 1;
                    radios.push({ input: i, slot: s, option: o, product: hit.product, variant: hit.variant });
                    var l = el('label', ' ' + hit.product.button_label + (hit.variant.name ? ' ' + hit.variant.name : '') + (o.extra_cents ? ' (+' + api.euro(o.extra_cents) + ')' : ''), 'inline choice');
                    l.insertBefore(i, l.firstChild);
                    box.appendChild(l);
                });
                body.appendChild(box);
            });
        }, function () {
            var picks = [];
            for (var si = 0; si < m.slots.length; si++) {
                var chosen = radios.filter(function (r) { return r.slot === m.slots[si] && r.input.checked; })[0];
                if (!chosen) { modalError('Kies een product bij "' + m.slots[si].name + '".'); return false; }
                picks.push(chosen);
            }
            // Daarna de extra's per onderdeel (bv. bakwijze), één voor één.
            var parts = [];
            var next = function (k) {
                if (k >= picks.length) { addMenuDraft(m, parts); return; }
                var pk = picks[k];
                askModifiers(pk.product, pk.variant, 'Menu ' + m.name + ' · ' + pk.product.button_label, function (mods) {
                    parts.push({ slot_id: pk.slot.id, product_id: pk.product.id, variant_id: pk.variant.id, modifiers: mods, extra_cents: pk.option.extra_cents,
                        base_cents: priceOf(pk.variant), label: pk.product.button_label + (pk.variant.name ? ' ' + pk.variant.name : ''), deposit: pk.variant.deposit || null });
                    next(k + 1);
                });
            };
            closeModal();
            next(0);
            return false;
        }, 'Verder');
    }

    function addMenuDraft(m, parts) {
        var course = $('[data-bind="course"]').value;
        var mods = parts.reduce(function (s, p) { return s + p.extra_cents + p.modifiers.reduce(function (a, x) { return a + x.price_delta_cents; }, 0); }, 0);
        state.order.draft.push({
            key: 'menu|' + api.uuid(), menu: m, group: api.uuid(), parts: parts, product_id: null, variant_id: null, quantity: 1, modifiers: [], note: '',
            course: course ? parseInt(course, 10) : null, label: (/menu/i.test(m.name) ? '' : 'Menu ') + m.name, area: '', unit_cents: menuPrice(m) + mods, deposit: null
        });
        state.order.batch = null;
        draftChanged();
    }

    /** Regels die naar de server gaan voor één menu in het mandje. */
    function menuLines(d) {
        var alloc = menuAllocate(menuPrice(d.menu), d.parts.map(function (p) { return p.base_cents; }));
        return d.parts.map(function (p, i) {
            return {
                uuid: p.uuid, variant_id: p.variant_id, quantity: d.quantity, modifier_ids: p.modifiers.map(function (m) { return m.id; }),
                note: i === 0 ? (d.note || null) : null, course: d.course,
                charged_unit_cents: alloc[i] + p.extra_cents + p.modifiers.reduce(function (s, m) { return s + m.price_delta_cents; }, 0),
                menu: { group: d.group, menu_id: d.menu.id, slot_id: p.slot_id }
            };
        });
    }

    function draftCount(productId) {
        return state.order.draft.filter(function (d) { return d.product_id === productId; }).reduce(function (s, d) { return s + d.quantity; }, 0);
    }

    function renderMenu() {
        var cats = $('[data-bind="categories"]');
        cats.textContent = '';
        var products = $('[data-bind="products"]');
        products.textContent = '';
        if (!state.catalog || !state.catalog.products.length) {
            products.appendChild(el('p', 'De catalogus is leeg. Voeg producten toe in Beheer → Verkoop → Catalogus.', 'muted'));
            return;
        }
        var searchingText = state.searching && state.search.trim() !== '';
        menuTabs().forEach(function (c) {
            var t = button(c.name, 'cat-tab' + (!searchingText && c.id === state.category ? ' active' : ''), function () {
                state.category = c.id;
                if (state.searching) { closeSearch(); }
                $('[data-bind="order-scroll"]').scrollTop = 0;
                renderMenu();
            });
            if (c.color) { t.style.setProperty('--c', c.color); }
            cats.appendChild(t);
        });
        var list = visibleProducts();
        // Sprint 26: menu's met een eigen prijs, als tegel vóór de producten van hun categorie.
        visibleMenus().forEach(function (m) {
            var mb = button('', 'ptile ptile-menu' + (m.is_available ? '' : ' soldout'), function () { pickMenu(m); });
            var mc = categoryById(m.category_id);
            if (mc && mc.color) { mb.style.setProperty('--c', mc.color); }
            mb.appendChild(el('span', '★ ' + m.name, 'ptile-name'));
            mb.appendChild(el('span', m.is_available ? api.euro(menuPrice(m)) : 'uitverkocht', 'ptile-price'));
            mb.disabled = !m.is_available;
            products.appendChild(mb);
        });
        if (!list.length && !visibleMenus().length) {
            products.appendChild(el('p', searchingText ? 'Geen product gevonden voor "' + state.search.trim() + '".' : 'Geen producten in deze categorie.', 'muted'));
        }
        list.forEach(function (p) {
            var available = p.variants.filter(function (v) { return v.is_available; });
            var b = button('', 'ptile' + (available.length ? '' : ' soldout') + (state.bump === p.id ? ' bump' : ''), function () { pickProduct(p); });
            var color = productColor(p);
            if (color) { b.style.setProperty('--c', color); }
            b.appendChild(el('span', p.button_label, 'ptile-name'));
            var price = '';
            if (!available.length) { price = 'uitverkocht'; }
            else if (available.length === 1) { price = api.euro(priceOf(available[0])); }
            else { price = 'vanaf ' + api.euro(Math.min.apply(null, available.map(priceOf))); }
            b.appendChild(el('span', price, 'ptile-price'));
            var n = draftCount(p.id);
            if (n) { b.appendChild(el('span', String(n), 'ptile-badge')); }
            b.disabled = !available.length;
            products.appendChild(b);
        });
        state.bump = null;
    }

    function openSearch() {
        state.searching = true;
        $('[data-bind="search-row"]').hidden = false;
        var input = $('[data-bind="search"]');
        input.value = state.search;
        $('[data-bind="order-scroll"]').scrollTop = 0;
        input.focus();
        renderMenu();
    }

    function closeSearch() {
        state.searching = false;
        state.search = '';
        $('[data-bind="search"]').value = '';
        $('[data-bind="search-row"]').hidden = true;
    }

    /** Sprint 9 (B3): ledenprijs voor deze bestelling? (evenementprijs gaat voor) */
    function isMember() {
        var o = state.order;
        return !!(o && state.catalog && state.catalog.member_prices && (o.view ? o.view.is_member : o.member));
    }

    /** Sprint 12: lid van de bestelling (gekozen lid, met naam). */
    function orderMember() {
        var o = state.order;
        if (!o) { return null; }
        return o.view ? (o.view.member || null) : (o.memberObj || null);
    }

    /** Sprint 12: knop "Lid" tonen? (ledenprijzen, digitale drankkaart of lidgeld in de catalogus) */
    function membersOn() {
        var c = state.catalog;
        if (!c) { return false; }
        var members = !!(c.members && c.members.enabled);
        return !!(c.member_prices || (members && (c.members.digital || (c.products || []).some(function (p) { return p.is_membership; }))));
    }

    function priceOf(variant) {
        if (isMember() && variant.member_price_cents !== null && variant.member_price_cents !== undefined) { return variant.member_price_cents; }
        return serviceMode() === 'take_away' ? variant.take_away_price_cents : variant.price_cents;
    }

    function pickProduct(p) {
        var variants = p.variants.filter(function (v) { return v.is_available; });
        if (variants.length === 1) { pickModifiers(p, variants[0]); return; }
        var chosen = null;
        openModal(p.name, function (body) {
            var grid = el('div', null, 'choice-grid');
            variants.forEach(function (v) {
                grid.appendChild(button(v.name + ' · ' + api.euro(priceOf(v)), 'tile tile-small', function () { chosen = v; closeModal(); pickModifiers(p, v); }));
            });
            body.appendChild(grid);
        }, function () { return true; }, 'Sluiten');
    }

    function pickModifiers(p, v) {
        askModifiers(p, v, p.name + (v.name ? ' · ' + v.name : ''), function (mods) { addDraft(p, v, mods); });
    }

    function askModifiers(p, v, title, done) {
        var groups = p.modifier_group_ids.map(groupById).filter(Boolean);
        if (!groups.length) { done([]); return; }
        var inputs = [];
        openModal(title, function (body) {
            groups.forEach(function (g) {
                var box = el('fieldset', null, 'modifier-group');
                box.appendChild(el('legend', (g.prompt || g.name) + (g.min_select > 0 ? ' (verplicht)' : '') + (g.max_select > 1 ? ' — max. ' + g.max_select : '')));
                g.modifiers.forEach(function (m) {
                    var i = document.createElement('input');
                    i.type = g.max_select === 1 ? 'radio' : 'checkbox';
                    i.name = 'g' + g.id;
                    i.value = m.id;
                    inputs.push({ input: i, group: g, modifier: m });
                    var l = el('label', ' ' + m.name + (m.price_delta_cents ? ' (+' + api.euro(m.price_delta_cents) + ')' : ''), 'inline choice');
                    l.insertBefore(i, l.firstChild);
                    box.appendChild(l);
                });
                body.appendChild(box);
            });
        }, function () {
            for (var gi = 0; gi < groups.length; gi++) {
                var g = groups[gi];
                var count = inputs.filter(function (x) { return x.group === g && x.input.checked; }).length;
                if (count < g.min_select || count > g.max_select) {
                    modalError('Kies ' + (g.min_select === g.max_select ? g.min_select : g.min_select + ' tot ' + g.max_select) + ' bij "' + (g.prompt || g.name) + '".');
                    return false;
                }
            }
            var mods = inputs.filter(function (x) { return x.input.checked; }).map(function (x) { return x.modifier; });
            closeModal();
            done(mods);
            return false;
        }, 'Toevoegen');
    }

    function addDraft(p, v, modifiers) {
        var course = $('[data-bind="course"]').value;
        var keyStr = v.id + '|' + modifiers.map(function (m) { return m.id; }).sort().join(',') + '|' + course;
        var existing = state.order.draft.filter(function (d) { return d.key === keyStr && !d.note; })[0];
        if (existing) { existing.quantity++; }
        else {
            state.order.draft.push({
                key: keyStr, product_id: p.id, variant_id: v.id, quantity: 1, modifiers: modifiers, note: '', course: course ? parseInt(course, 10) : null,
                label: p.button_label + (v.name ? ' ' + v.name : ''), area: areaName(p.production_area_id),
                unit_cents: priceOf(v) + modifiers.reduce(function (s, m) { return s + m.price_delta_cents; }, 0),
                deposit: v.deposit || null // Sprint 23: gekoppelde waarborg (bv. beker)
            });
        }
        state.order.batch = null; // inhoud gewijzigd: nieuwe verzending
        state.bump = p.id;
        draftChanged();
    }

    function areaName(id) {
        var a = (state.catalog.areas || []).filter(function (x) { return x.id === id; })[0];
        return a ? a.name : '';
    }

    function draftChanged() { syncDeposits(); renderMenu(); renderTicket(); }

    // ---------------------------------------------------------------- waarborgen (Sprint 23)

    function findVariantInCatalog(id) {
        var products = (state.catalog && state.catalog.products) || [];
        for (var i = 0; i < products.length; i++) {
            for (var j = 0; j < products[i].variants.length; j++) {
                if (products[i].variants[j].id === id) { return { product: products[i], variant: products[i].variants[j] }; }
            }
        }
        return null;
    }

    /**
     * Automatische waarborgregels: één regel per waarborgartikel, met als aantal de som van de
     * gekoppelde producten in de nieuwe bestelling. Ze volgen mee als het aantal verandert.
     */
    function syncDeposits() {
        var o = state.order;
        if (!o) { return; }
        var need = {};
        var order = [];
        var add = function (dep, qty) {
            var id = dep.variant_id;
            if (!(id in need)) { need[id] = 0; order.push(id); }
            need[id] += qty * (dep.quantity || 1);
        };
        o.draft.forEach(function (d) {
            if (d.auto) { return; }
            if (d.parts) { d.parts.forEach(function (p) { if (p.deposit) { add(p.deposit, d.quantity); } }); return; }
            if (d.deposit) { add(d.deposit, d.quantity); }
        });
        var old = {};
        o.draft = o.draft.filter(function (d) {
            if (d.auto) { old[d.variant_id] = d; return false; }
            return true;
        });
        order.forEach(function (id) {
            var hit = findVariantInCatalog(id);
            if (!hit) { return; }
            var d = old[id] || {
                key: 'dep|' + id, auto: true, product_id: hit.product.id, variant_id: id, quantity: 0, modifiers: [], note: '', course: null,
                label: hit.product.button_label + (hit.variant.name ? ' ' + hit.variant.name : ''), area: '',
                unit_cents: hit.variant.price_cents, deposit: null
            };
            d.quantity = need[id];
            o.draft.push(d);
        });
    }

    function depositItems() {
        var list = [];
        ((state.catalog && state.catalog.products) || []).forEach(function (p) {
            if (!p.is_deposit) { return; }
            p.variants.forEach(function (v) {
                if (v.is_available) { list.push({ id: v.id, name: p.name + (v.name ? ' ' + v.name : ''), price: v.price_cents }); }
            });
        });
        return list;
    }

    /** Leeggoed terug: cash uit de lade, of (online) als vakjes op de digitale drankkaart van een lid. */
    function giveBackDeposits() {
        closeMenu();
        var items = depositItems();
        if (!items.length) { fail({ message: 'Er zijn geen waarborgartikelen op deze kassa.' }); return; }
        var qty = {};
        var member = null;
        var uuid = null;
        var totalEl;
        var memberEl;
        var tokenValue = state.catalog.token_value_cents;
        var digital = !!(state.catalog.members && state.catalog.members.enabled && state.catalog.members.digital && tokenValue);
        var total = function () { return items.reduce(function (s, it) { return s + (qty[it.id] || 0) * it.price; }, 0); };
        var update = function () {
            uuid = null; // andere inhoud: nieuwe teruggave
            var t = total();
            var text = 'Terug te geven: ' + api.euro(t);
            if (member && t > 0) {
                var n = Math.floor(t / tokenValue);
                text += n > 0 ? ' · ' + n + (n === 1 ? ' vakje' : ' vakjes') + ' voor ' + member.name + (t - n * tokenValue > 0 ? ' + ' + api.euro(t - n * tokenValue) + ' cash' : '')
                    : ' · minder dan één vakje: cash teruggeven';
            }
            totalEl.textContent = text;
            memberEl.textContent = member ? '👤 ' + member.name + ' (tik om te wijzigen)' : 'Naar de drankkaart van een lid…';
        };
        openModal('Leeggoed terug', function (body) {
            items.forEach(function (it) {
                var row = el('div', null, 'deposit-row');
                row.appendChild(el('span', it.name + ' · ' + api.euro(it.price), 'deposit-name'));
                var count = el('span', '0', 'qty');
                var minus = button('−', 'step-btn', function () { qty[it.id] = Math.max(0, (qty[it.id] || 0) - 1); count.textContent = String(qty[it.id]); update(); });
                minus.setAttribute('aria-label', 'Eén ' + it.name + ' minder');
                var plus = button('+', 'step-btn', function () { qty[it.id] = Math.min(999, (qty[it.id] || 0) + 1); count.textContent = String(qty[it.id]); update(); });
                plus.setAttribute('aria-label', 'Eén ' + it.name + ' meer');
                row.appendChild(minus);
                row.appendChild(count);
                row.appendChild(plus);
                body.appendChild(row);
            });
            totalEl = el('p', '', 'deposit-total');
            body.appendChild(totalEl);
            memberEl = button('', 'btn btn-secondary btn-small', function () {
                var q = window.prompt('Naam of lidnummer van het lid (leeg = cash):', '');
                if (q === null) { return; }
                if (!q.trim()) { member = null; update(); return; }
                api.get('/api/v1/pos/members?q=' + encodeURIComponent(q.trim())).then(function (d) {
                    if (d.members.length !== 1) { modalError(d.members.length ? 'Meer dan één lid gevonden: typ de naam of het lidnummer volledig.' : 'Niemand gevonden.'); return; }
                    modalError('');
                    member = d.members[0];
                    update();
                }, function (e) { modalError(api.errorText(e)); });
            });
            memberEl.hidden = !digital || offline.offline();
            body.appendChild(memberEl);
            body.appendChild(el('p', 'Waarborgen zijn geen omzet: ze staan apart op het X/Z-rapport.', 'muted small'));
            update();
        }, function () {
            var lines = items.filter(function (it) { return qty[it.id] > 0; }).map(function (it) { return { variant_id: it.id, quantity: qty[it.id] }; });
            if (!lines.length) { modalError('Kies minstens één waarborg.'); return false; }
            uuid = uuid || api.uuid(); // zelfde nummer bij een nieuwe poging: niets dubbel
            var payload = { return_uuid: uuid, lines: lines, total_cents: total() };
            if (member) { payload.member_id = member.id; }
            api.post('/api/v1/pos/deposits/returns', payload).then(function (r) {
                closeModal();
                if (r.offline) { ok('Bewaard zonder internet: geef ' + api.euro(r.cash_cents) + ' cash terug.'); return; }
                ok(r.tokens ? r.tokens + (r.tokens === 1 ? ' vakje' : ' vakjes') + ' op de drankkaart gezet' + (r.cash_cents ? ' + geef ' + api.euro(r.cash_cents) + ' cash terug.' : '.')
                    : 'Geef ' + api.euro(r.cash_cents) + ' cash terug.');
            }, function (e) {
                if (api.isTransient(e)) { modalError('Geen verbinding. Tik opnieuw op Teruggeven (er wordt niets dubbel teruggegeven).'); return; }
                modalError(api.errorText(e));
            });
            return false;
        }, 'Teruggeven');
    }

    function removeDraft(d) {
        var o = state.order;
        var i = o.draft.indexOf(d);
        if (i !== -1) { o.draft.splice(i, 1); }
        o.batch = null;
        draftChanged();
    }

    function draftLine(d) {
        var o = state.order;
        if (d.auto) {
            // Automatische waarborgregel: volgt het aantal van de gekoppelde producten.
            var auto = el('li', null, 'dline dline-auto');
            var row = el('div', null, 'dline-inner');
            var label = el('span', d.label, 'dline-name');
            label.appendChild(el('small', 'waarborg · automatisch'));
            row.appendChild(label);
            row.appendChild(el('span', String(d.quantity), 'qty'));
            row.appendChild(el('span', api.euro(d.unit_cents * d.quantity), 'dline-amount'));
            auto.appendChild(row);
            return auto;
        }
        var li = el('li', null, 'dline');
        li.appendChild(button('Verwijder', 'dline-del', function () { removeDraft(d); }));
        var inner = el('div', null, 'dline-inner');
        var name = el('span', d.label, 'dline-name');
        var extra = [];
        if (d.parts) {
            extra.push(d.parts.map(function (p) { return p.label + (p.modifiers.length ? ' (' + p.modifiers.map(function (m) { return m.name; }).join(', ') + ')' : ''); }).join(' + '));
        }
        if (d.modifiers.length) { extra.push(d.modifiers.map(function (m) { return m.name; }).join(', ')); }
        if (d.course) { extra.push('gang ' + d.course); }
        if (d.note) { extra.push('“' + d.note + '”'); }
        if (!extra.length && d.area) { extra.push(d.area); }
        name.appendChild(el('small', extra.join(' · ')));
        inner.appendChild(name);
        var minus = button('−', 'step-btn', function () {
            d.quantity--;
            if (d.quantity <= 0) { removeDraft(d); return; }
            o.batch = null;
            draftChanged();
        });
        minus.setAttribute('aria-label', 'Eén ' + d.label + ' minder');
        inner.appendChild(minus);
        inner.appendChild(el('span', String(d.quantity), 'qty'));
        var plus = button('+', 'step-btn', function () { d.quantity++; o.batch = null; draftChanged(); });
        plus.setAttribute('aria-label', 'Eén ' + d.label + ' meer');
        inner.appendChild(plus);
        inner.appendChild(el('span', api.euro(d.unit_cents * d.quantity), 'dline-amount'));
        var note = button('✎', 'step-btn small', function () {
            var text = window.prompt('Opmerking voor de keuken (bv. "zonder ui"):', d.note || '');
            if (text !== null) { d.note = text.slice(0, 120); o.batch = null; renderTicket(); }
        });
        note.setAttribute('aria-label', 'Opmerking bij ' + d.label);
        inner.appendChild(note);
        li.appendChild(inner);
        return li;
    }

    function renderTicket() {
        var o = state.order;
        var view = o.view;
        var where = whereLabel();
        if (state.mode === 'order') { setTitle(where); }
        $('[data-bind="order-title"]').textContent = where + (view ? (o.meta.order_type === 'table' ? ' · #' + view.number : '') : ' · nieuw');
        $('[data-bind="order-sub"]').textContent = serviceMode() === 'take_away' ? 'Meenemen (btw meenemen)' : 'Ter plaatse';
        $('[data-bind="order-actions"]').hidden = !view;
        var canPay = !!view && view.status === 'open' && can('payments.take');
        $('[data-action="checkout"]').hidden = !canPay || o.draft.length > 0;
        $('[data-action="proforma"]').hidden = !canPay;
        $('[data-action="move"]').hidden = !view || view.order_type !== 'table';
        $('[data-action="merge"]').hidden = !view || view.status !== 'open' || !can('orders.create');
        $('[data-action="label"]').hidden = !view || view.status !== 'open' || !can('orders.create');
        $('[data-action="split"]').hidden = !view || view.status !== 'open' || view.order_type !== 'table' || !can('orders.create');
        var mb = $('[data-action="member-toggle"]');
        var who = orderMember();
        mb.hidden = !membersOn() || (view && view.status !== 'open');
        mb.classList.toggle('active', isMember() || !!who);
        mb.setAttribute('aria-pressed', isMember() || who ? 'true' : 'false');
        mb.textContent = who ? '👤 ' + who.name + (who.valid ? '' : ' (verlopen)') : (isMember() ? '✓ Lid' : 'Lid');

        var sent = $('[data-bind="sent-lines"]');
        sent.textContent = '';
        var total = view ? view.total_cents : 0;
        $('[data-bind="sent-title"]').hidden = !view || !view.sends.length;
        if (view) {
            view.sends.forEach(function (s) {
                var head = el('li', (s.area || 'Zonder bereiding') + (s.course ? ' · gang ' + s.course : '') + ' · ' + ({ new: 'nieuw', in_progress: 'in bereiding', ready: 'KLAAR', served: 'opgediend' })[s.status], 'send-head status-' + s.status);
                if (state.printers && state.printers.problems !== undefined && can('orders.create')) {
                    var rp = button('🖨', 'btn btn-small btn-outline', function () { reprintSend(s.id); });
                    rp.setAttribute('aria-label', 'Bon opnieuw afdrukken');
                    head.appendChild(rp);
                }
                if (s.status === 'ready') {
                    head.appendChild(button('Opgediend', 'btn btn-small', function () {
                        api.post('/api/v1/pos/sends/' + s.id + '/status', { status: 'served' }).then(function () { openExisting(view.uuid); }, fail);
                    }));
                }
                sent.appendChild(head);
                s.lines.forEach(function (l) {
                    var text = (l.menu ? '[' + l.menu.name + '] ' : '') + l.quantity + ' × ' + l.product_name + (l.variant_name ? ' ' + l.variant_name : '')
                        + (l.modifiers.length ? ' (' + l.modifiers.map(function (m) { return m.name; }).join(', ') + ')' : '')
                        + (l.note ? ' — ' + l.note : '');
                    var li = el('li', null, 'ticket-line' + (l.voided_at ? ' voided' : ''));
                    li.appendChild(el('span', text + (l.paid_quantity ? ' · ' + l.paid_quantity + ' betaald' : '')));
                    li.appendChild(el('span', api.euro(l.line_total_cents), 'amount'));
                    if (!l.voided_at && view.status === 'open' && !l.paid_quantity) {
                        var x = button('✕', 'step-btn small', function () { voidLine(l); });
                        x.setAttribute('aria-label', 'Regel annuleren: ' + l.product_name);
                        li.appendChild(x);
                    }
                    sent.appendChild(li);
                });
            });
        }

        var draft = $('[data-bind="draft-lines"]');
        draft.textContent = '';
        $('[data-bind="draft-title"]').hidden = o.draft.length === 0;
        $('[data-bind="swipe-tip"]').hidden = o.draft.length === 0 || !isPhone();
        o.draft.forEach(function (d) {
            total += d.unit_cents * d.quantity;
            draft.appendChild(draftLine(d));
        });
        $('[data-bind="order-empty"]').hidden = o.draft.length > 0 || (!!view && view.sends.length > 0);
        $('[data-bind="order-total"]').textContent = api.euro(total) + (view && view.outstanding_cents !== view.total_cents ? ' · open ' + api.euro(view.outstanding_cents) : '');
        var newCount = o.draft.reduce(function (s, d) { return s + d.quantity; }, 0);
        var send = $('[data-action="send"]');
        send.disabled = o.draft.length === 0;
        send.textContent = newCount ? 'Versturen (' + newCount + ')' : 'Versturen';
        $('[data-bind="order-bar-total"]').textContent = where + ' · ' + api.euro(total);
        $('[data-bind="order-bar-hint"]').textContent = (newCount ? newCount + ' nieuw' : 'niets nieuw') + ' · bekijken ▴';
        $('[data-action="order-bar-send"]').disabled = o.draft.length === 0;
    }

    // ---------------------------------------------------------------- uitschuifpaneel (gsm) en vegen

    function openSheet() {
        $('[data-bind="order-panel"]').classList.add('open');
        $('.sheet-backdrop').hidden = false;
    }

    function closeSheet() {
        var panel = $('[data-bind="order-panel"]');
        panel.classList.remove('open');
        panel.style.transform = '';
        $('.sheet-backdrop').hidden = true;
    }

    function orderBack() {
        if (state.order && state.order.draft.length && !window.confirm('Niet-verstuurde regels verwijderen?')) { return; }
        showFloor();
    }

    var swipe = null;
    var drag = null;
    var swipeEndedAt = 0;

    function setupGestures() {
        var lines = $('[data-bind="draft-lines"]');
        lines.addEventListener('pointerdown', function (ev) {
            if (ev.target.closest('.dline-del')) { return; }
            var inner = ev.target.closest('.dline-inner');
            if (!inner || inner.parentNode.classList.contains('dline-auto')) { return; }
            swipe = { inner: inner, li: inner.parentNode, x: ev.clientX, y: ev.clientY, dx: 0, moved: false, open: inner.parentNode.classList.contains('open'), target: ev.target.closest('button') };
            inner.style.transition = 'none';
        });
        // Na een veegbeweging die op een knop begon: die tik niet uitvoeren.
        lines.addEventListener('click', function (ev) {
            if (ev.target.closest('.dline-del')) { return; }
            if (swipeEndedAt && Date.now() - swipeEndedAt < 350) { ev.stopPropagation(); ev.preventDefault(); }
        }, true);
        var grab = $('[data-bind="sheet-grab"]');
        grab.addEventListener('pointerdown', function (ev) {
            drag = { y: ev.clientY, dy: 0, panel: $('[data-bind="order-panel"]') };
            drag.panel.style.transition = 'none';
            if (grab.setPointerCapture) { grab.setPointerCapture(ev.pointerId); }
        });
        window.addEventListener('pointermove', function (ev) {
            if (swipe) {
                var raw = ev.clientX - swipe.x;
                if (!swipe.moved && Math.abs(ev.clientY - swipe.y) > Math.abs(raw) && Math.abs(ev.clientY - swipe.y) > 8) { endSwipe(true); return; } // verticaal scrollen
                if (Math.abs(raw) > 6) { swipe.moved = true; }
                var w = swipe.li.querySelector('.dline-del').offsetWidth || 96;
                swipe.dx = Math.max(-w * 1.2, Math.min(0, raw + (swipe.open ? -w : 0)));
                swipe.inner.style.transform = 'translateX(' + swipe.dx + 'px)';
            } else if (drag) {
                drag.dy = Math.max(0, ev.clientY - drag.y);
                drag.panel.style.transform = 'translateY(' + drag.dy + 'px)';
            }
        });
        var end = function () {
            if (swipe) { endSwipe(false); }
            if (drag) {
                var panel = drag.panel;
                panel.style.transition = '';
                if (drag.dy > 80) { closeSheet(); } else { panel.style.transform = ''; }
                drag = null;
            }
        };
        window.addEventListener('pointerup', end);
        window.addEventListener('pointercancel', end);
    }

    function endSwipe(cancel) {
        var s = swipe;
        swipe = null;
        s.inner.style.transition = '';
        s.inner.style.transform = '';
        if (cancel) { return; }
        var w = s.li.querySelector('.dline-del').offsetWidth || 96;
        Array.prototype.forEach.call(document.querySelectorAll('.dline.open'), function (li) { if (li !== s.li) { li.classList.remove('open'); } });
        if (!s.moved) {
            if (s.open && !s.target) { s.li.classList.remove('open'); }
            return;
        }
        swipeEndedAt = Date.now();
        s.li.classList.toggle('open', s.dx < -w / 2);
    }

    function send() {
        var o = state.order;
        if (!o.draft.length) { return; }
        // Zelfde batch-UUID bij een nieuwe poging na een netwerkfout: de server maakt dan niets dubbel.
        // Sprint 21A: ook elke regel een vaste UUID (bij een nieuwe batch nieuwe), zodat een offline
        // afrekening de regel terugvindt; charged_unit_cents = de prijs die de kassa toonde.
        if (!o.batch) {
            o.batch = api.uuid();
            o.draft.forEach(function (d) {
                d.uuid = api.uuid();
                (d.parts || []).forEach(function (p) { p.uuid = api.uuid(); });
            });
        }
        var lines = [];
        o.draft.forEach(function (d) {
            if (d.parts) { lines = lines.concat(menuLines(d)); return; } // Sprint 26: menu = één regel per onderdeel
            lines.push({ uuid: d.uuid, variant_id: d.variant_id, quantity: d.quantity, modifier_ids: d.modifiers.map(function (m) { return m.id; }), note: d.note || null, course: d.course, charged_unit_cents: d.unit_cents });
        });
        var payload = { batch_uuid: o.batch, lines: lines };
        if (!o.view) {
            payload.order = { order_type: o.meta.order_type, table_id: o.meta.table_id || null, is_member: !!o.member };
            if (o.memberObj) { payload.order.member_id = o.memberObj.id; }
        }
        $('[data-action="send"]').disabled = true;
        $('[data-action="order-bar-send"]').disabled = true;
        api.post('/api/v1/pos/orders/' + o.uuid + '/sends', payload).then(function (view) {
            ok(view.offline ? 'Bewaard zonder internet; wordt doorgestuurd zodra de verbinding terug is.' : 'Verstuurd: bestelling #' + view.number + '.');
            showFloor();
            if (view.offline && view.call_out && view.call_out.length) { callOut(view); }
        }, function (err) {
            $('[data-action="send"]').disabled = false;
            $('[data-action="order-bar-send"]').disabled = false;
            if (api.isTransient(err)) {
                api.message(msg, (err.status === 0 ? 'Geen verbinding.' : 'De server is even druk bezet.') + ' Tik zo opnieuw op Versturen (er wordt niets dubbel besteld).');
                return;
            }
            if (err.code === 'table_occupied') { o.batch = null; }
            fail(err);
        });
    }

    // ---------------------------------------------------------------- correcties

    /** Voert een actie uit; vraagt zo nodig goedkeuring van een manager met PIN (annuleren, korting, terugbetalen). */
    function withApproval(title, url, payload, done, onError) {
        var failed = onError || fail;
        api.post(url, payload).then(done, function (err) {
            if (err.code !== 'approval_required') { failed(err); return; }
            var who;
            var pin;
            openModal(title + ': goedkeuring manager', function (body) {
                who = document.createElement('select');
                state.info.tiles.forEach(function (t) { var opt = el('option', t.display_name); opt.value = t.id; who.appendChild(opt); });
                pin = document.createElement('input');
                pin.type = 'password';
                pin.inputMode = 'numeric';
                pin.maxLength = 6;
                pin.autocomplete = 'off';
                var l1 = el('label', 'Manager');
                l1.appendChild(who);
                var l2 = el('label', 'PIN van de manager');
                l2.appendChild(pin);
                body.appendChild(l1);
                body.appendChild(l2);
                setTimeout(function () { pin.focus(); }, 0);
            }, function () {
                var withPin = Object.assign({}, payload, { approver_user_id: parseInt(who.value, 10), approver_pin: pin.value });
                api.post(url, withPin).then(function (r) { closeModal(); done(r); }, function (e) {
                    pin.value = '';
                    if (e.code === 'approval_failed' || e.code === 'too_many_attempts') { modalError(api.errorText(e)); return; }
                    closeModal();
                    failed(e);
                });
                return false;
            }, 'Goedkeuren');
            var cancel = modal.onCancel;
            modal.onCancel = function () { if (onError) { onError({ code: 'approval_cancelled', status: 403 }); } if (cancel) { cancel(); } };
        });
    }

    function voidLine(line) {
        // Sprint 26: een menu wordt in zijn geheel geannuleerd (alle onderdelen).
        var what = line.menu ? 'het hele menu ' + line.menu.name : line.quantity + '× ' + line.product_name;
        var reason = window.prompt('Reden van annuleren (' + what + '):', 'Verkeerd getikt');
        if (!reason || reason.trim().length < 3) { return; }
        withApproval('Regel annuleren', '/api/v1/pos/lines/' + line.id + '/void', { reason: reason.trim() }, function (view) {
            state.order.view = view;
            ok('Regel geannuleerd.');
            renderTicket();
        });
    }

    function cancelOrder() {
        var reason = window.prompt('Reden om de hele bestelling te annuleren:', '');
        if (!reason || reason.trim().length < 3) { return; }
        withApproval('Bestelling annuleren', '/api/v1/pos/orders/' + state.order.uuid + '/cancel', { reason: reason.trim() }, function () {
            ok('Bestelling geannuleerd.');
            showFloor();
        });
    }

    function moveOrder() {
        var free = state.floor ? state.floor.tables.filter(function (t) { return !t.order; }) : [];
        openModal('Naar welke tafel?', function (body) {
            var grid = el('div', null, 'choice-grid');
            free.forEach(function (t) {
                grid.appendChild(button(t.name, 'tile tile-small', function () {
                    api.post('/api/v1/pos/orders/' + state.order.uuid + '/move', { table_id: t.id }).then(function (view) {
                        closeModal();
                        state.order.view = view;
                        ok('Verplaatst naar tafel ' + t.name + '.');
                        renderTicket();
                    }, function (e) { modalError(api.errorText(e)); });
                }));
            });
            if (!free.length) { body.appendChild(el('p', 'Er is geen vrije tafel.', 'muted')); }
            body.appendChild(grid);
        }, function () { return true; }, 'Sluiten');
    }

    // ---------------------------------------------------------------- Sprint 14: naam en splitsen

    function labelOrder() {
        var view = state.order.view;
        var name = el('input');
        name.maxLength = 30;
        name.value = view.label || '';
        name.placeholder = 'bv. Jan, verjaardag Lisa';
        var covers = el('input');
        covers.inputMode = 'numeric';
        covers.maxLength = 2;
        covers.value = view.covers || '';
        openModal('Naam van de rekening', function (body) {
            body.appendChild(labeled('Naam (op de tegel, de keukenbon en het keukenscherm)', name));
            body.appendChild(labeled('Aantal gasten (niet verplicht)', covers));
            body.appendChild(el('p', 'De naam staat niet op het ticket en wordt 30 dagen na het afrekenen gewist.', 'muted small'));
            setTimeout(function () { name.focus(); }, 0);
        }, function () {
            var n = parseInt(covers.value, 10);
            api.post('/api/v1/pos/orders/' + view.uuid + '/label', { label: name.value, covers: n > 0 ? n : null }).then(function (v) {
                closeModal();
                state.order.view = v;
                renderTicket();
            }, function (e) { modalError(api.errorText(e)); });
            return false;
        }, 'Bewaren');
    }

    /** Splitsen: gekozen (nog niet betaalde) regels naar een nieuwe rekening op dezelfde tafel, of naar een ander deel. */
    function splitOrder() {
        var view = state.order.view;
        var lines = [];
        view.sends.forEach(function (s) { s.lines.forEach(function (l) { if (!l.voided_at && !l.paid_quantity) { lines.push(l); } }); });
        var chosen = {};
        var floorTable = state.floor ? state.floor.tables.filter(function (t) { return view.table && t.id === view.table.id; })[0] : null;
        var others = floorTable && floorTable.orders ? floorTable.orders.filter(function (o) { return o.uuid !== view.uuid; }) : [];
        var name = el('input');
        name.maxLength = 30;
        name.placeholder = 'naam van de nieuwe rekening (niet verplicht)';
        function ids() { return Object.keys(chosen).filter(function (k) { return chosen[k]; }).map(function (k) { return parseInt(k, 10); }); }
        function done(v, text) { closeModal(); ok(text); openExisting(v.uuid); }
        openModal('Tafel ' + (view.table.display || view.table.name) + ' splitsen', function (body) {
            body.appendChild(el('p', 'Kies wat naar een aparte rekening gaat (bv. wie apart betaalt). Wat al (deels) betaald is, blijft staan.', 'muted small'));
            var list = el('div', null, 'checks checks-column');
            lines.forEach(function (l) {
                var c = el('input');
                c.type = 'checkbox';
                c.addEventListener('change', function () { chosen[l.id] = c.checked; });
                var lab = el('label', ' ' + lineLabel(l) + ' · ' + api.euro(l.line_total_cents), 'inline');
                lab.insertBefore(c, lab.firstChild);
                list.appendChild(lab);
            });
            if (!lines.length) { list.appendChild(el('p', 'Geen regels om te verplaatsen: de nieuwe rekening begint leeg.', 'muted small')); }
            body.appendChild(list);
            body.appendChild(name);
            if (others.length) {
                body.appendChild(el('p', 'Of verplaats de gekozen regels naar een rekening die er al is:', 'small'));
                var grid = el('div', null, 'choice-grid');
                others.forEach(function (o) {
                    grid.appendChild(button('Naar ' + view.table.name + o.part + (o.label ? ' · ' + o.label : ''), 'tile tile-small', function () {
                        if (!ids().length) { modalError('Kies eerst de regels.'); return; }
                        api.post('/api/v1/pos/orders/' + view.uuid + '/move-lines', { target_uuid: o.uuid, line_ids: ids() })
                            .then(function () { done({ uuid: o.uuid }, 'Verplaatst naar ' + view.table.name + o.part + '.'); }, function (e) { modalError(api.errorText(e)); });
                    }));
                });
                body.appendChild(grid);
            }
        }, function () {
            api.post('/api/v1/pos/orders/' + view.uuid + '/split', { new_uuid: api.uuid(), line_ids: ids(), label: name.value })
                .then(function (v) { done(v, 'Nieuwe rekening ' + (v.table.display || v.table.name) + '.'); }, function (e) { modalError(api.errorText(e)); });
            return false;
        }, 'Nieuwe rekening');
    }

    // ---------------------------------------------------------------- Sprint 14: QR-bestellingen van gasten

    function loadQr() {
        if (!state.staff) { return Promise.resolve(); }
        if (document.hidden) { // Sprint 18: niet zichtbaar; opnieuw kijken zodra de kassa terug zichtbaar is
            clearTimeout(state.qrTimer);
            state.qrTimer = setTimeout(loadQr, 8000);
            return Promise.resolve();
        }
        return api.get('/api/v1/pos/guest-orders').then(function (d) {
            var before = state.qr ? state.qr.pending : 0;
            var byTable = {};
            d.orders.forEach(function (o) { if (o.status === 'pending' && o.table) { byTable[o.table.id] = (byTable[o.table.id] || 0) + 1; } });
            state.qr = { enabled: d.enabled, pending: d.pending, orders: d.orders, byTable: byTable };
            var b = $('[data-action="qr"]');
            b.hidden = !d.enabled && !d.pending;
            b.textContent = 'QR' + (d.pending ? ' (' + d.pending + ')' : '');
            b.classList.toggle('attention', d.pending > 0);
            if (d.pending > before) {
                ok('Nieuwe QR-bestelling (' + d.pending + ' wachtend).');
                if (navigator.vibrate) { navigator.vibrate(200); }
            }
            if (d.auto_accepted && d.auto_accepted.length) { ok(d.auto_accepted.length + ' QR-bestelling(en) doorgestuurd naar keuken en bar.'); }
            if (state.mode === 'floor' && state.floor) { renderFloor(); }
            if (!$('[data-bind="modal"]').hidden && state.qrOpen) { renderQr(); }
            clearTimeout(state.qrTimer);
            state.qrTimer = setTimeout(loadQr, d.enabled ? 8000 : 60000);
        }, function () {
            clearTimeout(state.qrTimer);
            state.qrTimer = setTimeout(loadQr, 30000);
        });
    }

    function showQr() {
        state.qrOpen = true;
        openModal('QR-bestellingen', function (body) { var box = el('div'); box.setAttribute('data-bind', 'qr-body'); body.appendChild(box); renderQr(); }, function () { state.qrOpen = false; return true; }, 'Sluiten');
        modal.onCancel = function () { state.qrOpen = false; };
    }

    function renderQr() {
        var body = document.querySelector('[data-bind="qr-body"]');
        if (!body || !state.qr) { return; }
        body.textContent = '';
        var label = { pending: 'wacht', accepted: 'aanvaard', rejected: 'geweigerd', expired: 'vervallen' };
        if (!state.qr.orders.length) { body.appendChild(el('p', 'Geen QR-bestellingen in het laatste kwartier.', 'muted')); }
        state.qr.orders.forEach(function (o) {
            var card = el('div', null, 'qr-order qr-' + o.status);
            var whereQr = o.table ? 'Tafel ' + o.table.name : (o.point ? o.point.name : 'QR') + (o.guest_name ? ' · ' + o.guest_name : '');
            card.appendChild(el('strong', whereQr + ' · ' + api.euro(o.total_cents) + ' · ' + label[o.status] + (o.handled_by ? ' (' + o.handled_by + ')' : '')));
            var ul = el('ul');
            o.lines.forEach(function (l) { ul.appendChild(el('li', l.quantity + ' × ' + l.name + (l.note ? ' — ' + l.note : ''))); });
            card.appendChild(ul);
            if (o.note) { card.appendChild(el('p', 'Opmerking: ' + o.note, 'small')); }
            if (o.status === 'rejected' && o.reason) { card.appendChild(el('p', 'Reden: ' + o.reason, 'muted small')); }
            if (o.status === 'pending' && can('orders.create')) {
                var bar = el('div', null, 'toolbar');
                var parts = o.table ? (o.table.open_parts || []) : [];
                var targets = parts.length > 1 ? parts : [null];
                targets.forEach(function (part) {
                    bar.appendChild(button(part ? 'Aanvaarden op ' + o.table.name + part : 'Aanvaarden', 'btn btn-small', function () {
                        api.post('/api/v1/pos/guest-orders/' + o.id + '/accept', part ? { table_part: part } : {}).then(function (v) {
                            ok(o.table ? 'Doorgestuurd naar keuken en bar (tafel ' + o.table.name + (part || '') + ').' : 'Doorgestuurd: toog #' + v.number + (o.guest_name ? ' voor ' + o.guest_name : '') + '.');
                            refreshFloor(true);
                            loadQr();
                        }, function (e) { modalError(api.errorText(e)); });
                    }));
                });
                bar.appendChild(button('Weigeren', 'btn btn-small btn-danger-outline', function () {
                    var reason = window.prompt('Waarom? De gast ziet deze reden (bv. "Keuken is gesloten").', '');
                    if (!reason || reason.trim().length < 2) { return; }
                    api.post('/api/v1/pos/guest-orders/' + o.id + '/reject', { reason: reason.trim() }).then(loadQr, function (e) { modalError(api.errorText(e)); });
                }));
                card.appendChild(bar);
            }
            body.appendChild(card);
        });
    }

    // ---------------------------------------------------------------- afrekenen

    var receipt = window.HorecaReceipt;

    /** "12,50" / "12.5" / "12" → centen; null bij ongeldige invoer. */
    function parseEuro(text) {
        var m = String(text || '').replace(/[€\s]/g, '').match(/^(\d{1,7})(?:[.,](\d{1,2}))?$/);
        return m ? parseInt(m[1], 10) * 100 + parseInt((m[2] || '').padEnd(2, '0') || '0', 10) : null;
    }

    function euroInput(value) {
        var i = document.createElement('input');
        i.inputMode = 'decimal';
        i.autocomplete = 'off';
        i.value = value ? (value / 100).toFixed(2).replace('.', ',') : '';
        return i;
    }

    function labeled(text, input) { var l = el('label', text); l.appendChild(input); return l; }

    function roundCash(c) { return c < 0 ? -roundCash(-c) : Math.floor((c + 2) / 5) * 5; }

    function discountOn(gross, d) {
        if (!d || gross <= 0) { return 0; }
        return d.type === 'percent' ? Math.floor((2 * gross * d.value + 100) / 200) : Math.min(d.value, gross);
    }

    /** Zelfde verdeling als de server (grootste rest), voor een correcte voorvertoning. */
    function distribute(amount, weights) {
        var total = weights.reduce(function (s, w) { return s + w; }, 0);
        if (!total || amount <= 0) { return weights.map(function () { return 0; }); }
        var parts = weights.map(function (w) { return Math.floor(amount * w / total); });
        var order = weights.map(function (w, i) { return { i: i, r: (amount * w) % total }; }).sort(function (a, b) { return b.r - a.r || a.i - b.i; });
        var left = amount - parts.reduce(function (s, p) { return s + p; }, 0);
        for (var k = 0; k < order.length && left > 0; k++, left--) { parts[order[k].i]++; }
        return parts;
    }

    function lineLabel(l) {
        return l.product_name + (l.variant_name ? ' ' + l.variant_name : '') + (l.modifiers && l.modifiers.length ? ' (' + l.modifiers.map(function (m) { return m.name; }).join(', ') + ')' : '');
    }

    /** Open regels (niet geannuleerd, nog niet betaald) van een bestelling. */
    function openLines(view) {
        var out = [];
        view.sends.forEach(function (s) {
            s.lines.forEach(function (l) {
                var left = l.quantity - (l.paid_quantity || 0);
                if (!l.voided_at && left > 0) {
                    out.push({ line: l, order: view, max: left, qty: left, unit: l.line_total_cents / l.quantity, discount: null });
                }
            });
        });
        return out;
    }

    function startCheckout() {
        var view = state.order.view;
        state.checkout = { orders: [view], lines: openLines(view), discount: null, reason: null, payments: [], uuid: null, split: null, step: 1, cashOpen: false, cashExact: true, termOpen: false, term: null, termError: null, tipMode: 'none', tipCustom: 0 };
        if (!state.checkout.lines.length) { ok('Alles is al afgerekend.'); state.checkout = null; return; }
        show('checkout');
        setTitle('Afrekenen · ' + whereLabel());
        renderCheckout();
    }

    function orderLabel(o) { return o.table ? 'tafel ' + (o.table.display || o.table.name) : '#' + o.number; }

    /** Zelfde product (zelfde prijs, zelfde bestelling) samen op één regel, ook na tafels samenvoegen (U9). */
    function checkoutGroups() {
        var c = state.checkout;
        var groups = [];
        var byKey = {};
        c.lines.forEach(function (x) {
            var key = lineLabel(x.line) + '|' + x.unit + '|' + x.order.uuid;
            if (!byKey[key]) {
                byKey[key] = { label: lineLabel(x.line), unit: x.unit, order: x.order, items: [] };
                groups.push(byKey[key]);
            }
            byKey[key].items.push(x);
        });
        groups.forEach(function (g) {
            g.qty = g.items.reduce(function (s, x) { return s + x.qty; }, 0);
            g.max = g.items.reduce(function (s, x) { return s + x.max; }, 0);
            g.discount = g.items.filter(function (x) { return x.discount; }).map(function (x) { return x.discount; })[0] || null;
        });
        return groups;
    }

    function groupSet(g, all) { g.items.forEach(function (x) { x.qty = all ? x.max : 0; }); changed(); renderCheckout(); }

    function groupStep(g, delta) {
        var items = delta > 0 ? g.items : g.items.slice().reverse();
        var x = items.filter(function (i) { return delta > 0 ? i.qty < i.max : i.qty > 0; })[0];
        if (!x) { return; }
        x.qty += delta;
        changed();
        renderCheckout();
    }

    function groupDiscount(g) {
        askDiscount('Korting op ' + g.label, g.discount, function (d) {
            // Percentage op alle stuks; een vast bedrag één keer (op de eerste regel van de groep).
            g.items.forEach(function (x, i) { x.discount = d && (d.type === 'percent' || i === 0) ? d : null; });
            changed();
            renderCheckout();
        });
    }

    function payRow(g, locked) {
        var c = state.checkout;
        var row = el('div', null, 'pay-row' + (g.qty ? '' : ' off'));
        var chk = button(g.qty ? '✓' : '', 'chk' + (g.qty ? ' on' : ''), function () { groupSet(g, !g.qty); });
        chk.setAttribute('aria-label', g.label + (g.qty ? ': niet meenemen' : ': meenemen'));
        chk.disabled = locked;
        row.appendChild(chk);
        var name = button(g.label, 'pay-name', function () { groupSet(g, !g.qty); });
        name.disabled = locked;
        var small = g.max > 1 ? g.qty + ' van ' + g.max : (g.qty ? 'mee' : 'niet mee');
        if (g.order !== c.orders[0]) { small += ' · ' + orderLabel(g.order); }
        if (g.discount) { small += ' · korting ' + (g.discount.type === 'percent' ? g.discount.value + '%' : api.euro(g.discount.value)); }
        name.appendChild(el('small', small));
        row.appendChild(name);
        var ctl = el('span', null, 'pay-ctl');
        if (g.max > 1) {
            var step = el('span', null, 'step');
            var minus = button('−', 'step-btn', function () { groupStep(g, -1); });
            minus.setAttribute('aria-label', 'Eén ' + g.label + ' minder');
            var plus = button('+', 'step-btn', function () { groupStep(g, 1); });
            plus.setAttribute('aria-label', 'Eén ' + g.label + ' meer');
            minus.disabled = locked || g.qty === 0;
            plus.disabled = locked || g.qty === g.max;
            step.appendChild(minus);
            step.appendChild(el('span', String(g.qty), 'qty'));
            step.appendChild(plus);
            ctl.appendChild(step);
        }
        var pct = button('%', 'step-btn small', function () { groupDiscount(g); });
        pct.setAttribute('aria-label', 'Korting op ' + g.label);
        pct.disabled = locked;
        ctl.appendChild(pct);
        row.appendChild(ctl);
        row.appendChild(el('span', api.euro(g.unit * (g.qty || g.max)), 'amount'));
        return row;
    }

    function renderCheckout() {
        var c = state.checkout;
        var calc = computeCheckout();
        var screen = $('[data-when="checkout"]');
        screen.setAttribute('data-step', String(c.step));
        var box = $('[data-bind="checkout-lines"]');
        box.textContent = '';
        var locked = c.payments.length > 0; // na een eerste betaling ligt de selectie vast
        checkoutGroups().forEach(function (g) { box.appendChild(payRow(g, locked)); });
        ['select-all', 'select-none', 'add-order', 'ticket-discount'].forEach(function (a) { $('[data-action="' + a + '"]').disabled = locked; });
        $('[data-bind="step1-total"]').textContent = api.euro(calc.total);
        $('[data-action="checkout-next"]').disabled = calc.rows.length === 0;

        var remaining = Math.max(calc.remaining, 0);
        var cashDue = roundCash(remaining);
        $('[data-bind="due-label"]').textContent = calc.paid ? 'Nog te betalen' : 'Te betalen';
        $('[data-bind="due-amount"]').textContent = api.euro(c.cashOpen ? cashDue : remaining);
        $('[data-bind="due-sub"]').textContent = remaining > 0 && cashDue !== remaining
            ? (c.cashOpen ? 'afgerond voor cash (was ' + api.euro(remaining) + ')' : 'cash: ' + api.euro(cashDue))
            : '';

        var sums = $('[data-bind="checkout-sums"]');
        sums.textContent = '';
        if (calc.discount) {
            sumRow(sums, 'Subtotaal', api.euro(calc.gross));
            sumRow(sums, 'Korting' + (c.discount ? ' (ticket ' + (c.discount.type === 'percent' ? c.discount.value + '%' : api.euro(c.discount.value)) + ')' : ''), '-' + api.euro(calc.discount));
        }
        if (calc.discount || calc.paid) { sumRow(sums, 'Totaal', api.euro(calc.total), 'big'); }
        if (calc.paid) { sumRow(sums, 'Al betaald', api.euro(calc.paid)); }

        var pays = $('[data-bind="checkout-payments"]');
        pays.textContent = '';
        $('[data-bind="payments-title"]').hidden = c.payments.length === 0;
        c.payments.forEach(function (p, i) {
            var row = el('div', null, 'pay-line');
            row.appendChild(el('span', receipt.methods[p.method] + (p.tokens ? ' (' + p.tokens + ' vakjes)' : '') + (p.terminal_payment_uuid ? ' (terminal)' : '') + (p.tip_cents ? ' + fooi ' + api.euro(p.tip_cents) : '') + (p.reference ? ' · ' + p.reference : ''), 'grow'));
            row.appendChild(el('span', api.euro(p.amount_cents), 'amount'));
            var x = button('✕', 'step-btn small', function () {
                if (p.terminal_payment_uuid && !window.confirm('Deze kaartbetaling is al betaald op de terminal. Weghalen? Ze blijft bewaard als "betaald zonder ticket" en kan later nog gebruikt of terugbetaald worden.')) { return; }
                c.payments.splice(i, 1);
                changed();
                renderCheckout();
            });
            x.setAttribute('aria-label', 'Betaling verwijderen');
            row.appendChild(x);
            pays.appendChild(row);
        });
        var nothing = calc.rows.length === 0;
        ['pay-cash', 'pay-card', 'pay-voucher', 'pay-other'].forEach(function (a) { $('[data-action="' + a + '"]').disabled = nothing || calc.remaining <= 0; });
        // Sprint 9 (B1): drankkaart dekt precies de regels met vakjes.
        var tk = tokenInfo(calc);
        var tb = $('[data-action="pay-tokens"]');
        tb.hidden = !(state.catalog && state.catalog.token_value_cents) || tk.amount === 0;
        tb.disabled = nothing || tk.amount > calc.remaining || c.payments.some(function (p) { return p.method === 'tokens'; });
        $('[data-bind="tokens-label"]').textContent = 'Drankkaart · ' + tk.tokens + (tk.tokens === 1 ? ' vakje' : ' vakjes');
        // Sprint 12 (Q6): saldo van het lid (digitale drankkaart).
        var who = orderMember();
        var bb = $('[data-action="pay-balance"]');
        var digital = !!(state.catalog && state.catalog.members && state.catalog.members.digital);
        bb.hidden = !digital || !who || who.token_balance === undefined || tk.amount === 0;
        bb.disabled = nothing || tk.amount > calc.remaining || c.payments.some(function (p) { return p.method === 'tokens'; }) || (who && who.token_balance < tk.tokens);
        $('[data-bind="balance-label"]').textContent = who ? 'Saldo ' + who.name + ' · ' + tk.tokens + ' van ' + who.token_balance : 'Saldo lid';
        $('[data-action="pay-cash"]').classList.toggle('active', c.cashOpen);
        if (calc.remaining <= 0) { c.cashOpen = false; }
        $('[data-bind="cash-panel"]').hidden = !c.cashOpen;
        if (c.cashOpen) { renderCash(cashDue); }
        $('[data-action="pay-card"]').classList.toggle('active', !!c.termOpen);
        if (calc.remaining <= 0 && !c.term) { c.termOpen = false; }
        $('[data-bind="term-panel"]').hidden = !c.termOpen;
        if (c.termOpen) { renderTerminal(remaining); }
        renderUnattachedUse(calc.remaining);
        var confirm = $('[data-action="confirm-pay"]');
        confirm.hidden = nothing || calc.remaining !== 0;
        $('.co-foot').hidden = confirm.hidden;
        $('[data-bind="split-hint"]').textContent = c.split ? c.split + ' personen · ' + api.euro(Math.ceil(calc.total / c.split)) + ' p.p.' : '';
    }

    function checkoutBack() {
        var c = state.checkout;
        if (c && c.term) {
            if (!window.confirm('De terminal wacht nog op de betaling. Annuleren op de terminal?')) { return; }
            cancelTerminal();
            return;
        }
        if (c && c.step === 2 && isPhone()) { c.step = 1; c.cashOpen = false; renderCheckout(); return; }
        if (c && c.payments.length && !window.confirm('Ingegeven betalingen vergeten? (Er is nog niets afgerekend.)')) { return; }
        state.checkout = null;
        openExisting(state.order.view.uuid);
    }

    // ---------------------------------------------------------------- cash: snelle bedragen en wisselgeld (U9)

    function toggleCash() {
        var c = state.checkout;
        if (c.term) { return; } // eerst de terminal afronden
        c.termOpen = false;
        c.cashOpen = !c.cashOpen;
        c.cashExact = true;
        renderCheckout();
        if (c.cashOpen && !isPhone()) { $('[data-bind="cash-given"]').focus(); }
    }

    function renderCash(due) {
        var c = state.checkout;
        var input = $('[data-bind="cash-given"]');
        if (c.cashExact) { input.value = (due / 100).toFixed(2).replace('.', ','); }
        var quick = $('[data-bind="cash-quick"]');
        quick.textContent = '';
        var given = parseEuro(input.value);
        var amounts = [500, 1000, 2000, 5000, 10000].filter(function (v) { return v > due; }).slice(0, 4);
        var exact = button('Gepast', 'btn btn-secondary' + (c.cashExact ? ' active' : ''), function () { c.cashExact = true; renderCash(due); });
        quick.appendChild(exact);
        amounts.forEach(function (v) {
            quick.appendChild(button(api.euro(v).replace(',00', ''), 'btn btn-secondary' + (!c.cashExact && given === v ? ' active' : ''), function () {
                c.cashExact = false;
                input.value = (v / 100).toFixed(2).replace('.', ',');
                renderCash(due);
            }));
        });
        updateChange(due);
    }

    function updateChange(due) {
        var g = parseEuro($('[data-bind="cash-given"]').value);
        var box = $('.change-box');
        if (g === null) {
            $('[data-bind="change-label"]').textContent = 'Ongeldig bedrag';
            $('[data-bind="change-amount"]').textContent = '—';
        } else if (g >= due) {
            $('[data-bind="change-label"]').textContent = 'Wisselgeld';
            $('[data-bind="change-amount"]').textContent = api.euro(g - due);
        } else {
            $('[data-bind="change-label"]').textContent = 'Nog te ontvangen';
            $('[data-bind="change-amount"]').textContent = api.euro(due - g);
        }
        box.classList.toggle('short', g === null || g < due);
        $('[data-action="cash-confirm"]').disabled = g === null || g < due;
        $('[data-action="cash-confirm"]').textContent = 'Bevestig cash · ' + api.euro(due);
    }

    function confirmCash() {
        var c = state.checkout;
        var due = roundCash(computeCheckout().remaining);
        var g = parseEuro($('[data-bind="cash-given"]').value);
        if (g === null || g < due) { api.message(msg, 'Gegeven bedrag is te laag.'); api.buzz(); return; }
        c.payments.push({ method: 'cash', amount_cents: due, tendered_cents: g, tip_cents: 0, cash: true });
        c.cashOpen = false;
        changed();
        submitPayment();
    }

    function changed() { state.checkout.uuid = null; } // inhoud gewijzigd: nieuwe ticketsleutel

    function computeCheckout() {
        var c = state.checkout;
        var chosen = c.lines.filter(function (x) { return x.qty > 0; });
        var rows = chosen.map(function (x) {
            var gross = x.unit * x.qty;
            var d = discountOn(gross, x.discount);
            return { x: x, gross: gross, discount: d, total: gross - d };
        });
        if (c.discount) {
            var shares = distribute(discountOn(rows.reduce(function (s, r) { return s + r.total; }, 0), c.discount), rows.map(function (r) { return r.total; }));
            rows.forEach(function (r, i) { r.discount += shares[i]; r.total -= shares[i]; });
        }
        var gross = rows.reduce(function (s, r) { return s + r.gross; }, 0);
        var total = rows.reduce(function (s, r) { return s + r.total; }, 0);
        var paid = c.payments.reduce(function (s, p) { return s + p.amount_cents; }, 0);
        return { rows: rows, gross: gross, discount: gross - total, total: total, paid: paid, remaining: total - paid };
    }

    /** Sprint 9 (B1): bedrag en vakjes van de gekozen regels die met een drankkaart kunnen. */
    function tokenInfo(calc) {
        var out = { amount: 0, tokens: 0 };
        calc.rows.forEach(function (r) {
            var l = r.x.line;
            if (l.token_count && !l.is_prepaid) { out.amount += r.total; out.tokens += l.token_count * r.x.qty; }
        });
        return out;
    }

    function payTokens() {
        var c = state.checkout;
        var calc = computeCheckout();
        var tk = tokenInfo(calc);
        if (!tk.amount || tk.amount > calc.remaining) { return; }
        c.cashOpen = false;
        c.payments.push({ method: 'tokens', amount_cents: tk.amount, tokens: tk.tokens, tip_cents: 0, reference: null });
        changed();
        renderCheckout();
        api.message(msg, 'Streep ' + tk.tokens + (tk.tokens === 1 ? ' vakje' : ' vakjes') + ' af op de drankkaart.', true);
        if (tk.amount === calc.remaining) { submitPayment(); }
    }

    /** Sprint 12 (Q6): digitale drankkaart: dezelfde vakjes, van het saldo van het lid. */
    function payBalance() {
        var c = state.checkout;
        var calc = computeCheckout();
        var tk = tokenInfo(calc);
        var who = orderMember();
        if (!who || !tk.amount || tk.amount > calc.remaining) { return; }
        c.cashOpen = false;
        c.payments.push({ method: 'tokens', from_balance: true, amount_cents: tk.amount, tokens: tk.tokens, tip_cents: 0, reference: null });
        changed();
        renderCheckout();
        api.message(msg, tk.tokens + (tk.tokens === 1 ? ' vakje' : ' vakjes') + ' van het saldo van ' + who.name + '.', true);
        if (tk.amount === calc.remaining) { submitPayment(); }
    }

    /** Sprint 12 (Q3/Q4): lid kiezen: zoeken op naam of nummer, lidkaart scannen, nieuw lid, anoniem. */
    function chooseMember() {
        var o = state.order;
        if (!o) { return; }
        var cat = state.catalog || {};
        var required = !!(cat.members && cat.members.required);
        var apply = function (member, anonymous) {
            closeModal();
            stopScan();
            if (!o.view) {
                o.memberObj = member;
                o.member = member ? !!(member.valid && cat.member_prices) : !!anonymous;
                ok(member ? (member.valid ? 'Lid ' + member.name + '.' : member.name + ': lidgeld vervallen, gewone prijs.') : (anonymous ? 'Ledenprijs voor nieuwe regels.' : 'Geen lid.'));
                renderTicket();
                return;
            }
            api.post('/api/v1/pos/orders/' + o.view.uuid + '/member', member ? { member_id: member.id } : { is_member: !!anonymous }).then(function (view) {
                o.view = view;
                ok(member ? (member.valid ? 'Lid ' + member.name + ': ledenprijs voor nieuwe regels.' : member.name + ': lidgeld vervallen, gewone prijs.') : (anonymous ? 'Ledenprijs voor nieuwe regels.' : 'Geen lid meer voor nieuwe regels.'));
                renderTicket();
            }, fail);
        };
        openModal('Lid', function (body) {
            var q = el('input', null, 'search-input');
            q.type = 'search';
            q.placeholder = 'Naam of lidnummer (of scan de lidkaart)';
            q.setAttribute('autocomplete', 'off');
            var list = el('div', null, 'member-results');
            body.appendChild(q);
            body.appendChild(list);
            var timer = null;
            var search = function () {
                var text = q.value.trim();
                if (!text) { list.textContent = ''; return; }
                api.get('/api/v1/pos/members?q=' + encodeURIComponent(text)).then(function (d) {
                    list.textContent = '';
                    if (!d.members.length) { list.appendChild(el('p', 'Niemand gevonden.', 'muted')); return; }
                    d.members.forEach(function (m) {
                        var label = m.name + ' · nr ' + m.number + (m.valid ? '' : ' · verlopen') + (m.token_balance !== undefined ? ' · ' + m.token_balance + ' vakjes' : '');
                        list.appendChild(button(label, 'btn btn-secondary member-pick', function () { apply(m, false); }));
                    });
                    // Gescand (code van de lidkaart) en precies één lid: meteen kiezen.
                    if (text.indexOf('HPM1.') === 0 && d.members.length === 1) { apply(d.members[0], false); }
                }, fail);
            };
            q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(search, 250); });
            q.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); clearTimeout(timer); search(); } });
            var bar = el('div', null, 'member-actions');
            if ('BarcodeDetector' in window && navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
                bar.appendChild(button('📷 Lidkaart scannen', 'btn btn-secondary', function () { startScan(body, function (code) { q.value = code; search(); }); }));
            }
            if (cat.member_prices && !required) { bar.appendChild(button('Lid zonder naam (ledenprijs)', 'btn btn-secondary', function () { apply(null, true); })); }
            if (orderMember() || isMember()) { bar.appendChild(button('Geen lid', 'btn btn-secondary', function () { apply(null, false); })); }
            if (can('members.register')) {
                bar.appendChild(button('+ Nieuw lid', 'btn btn-secondary', function () {
                    var first = window.prompt('Voornaam:', '');
                    if (!first) { return; }
                    var last = window.prompt('Naam:', '');
                    if (!last) { return; }
                    api.post('/api/v1/pos/members', { first_name: first.trim(), last_name: last.trim() }).then(function (r) { apply(r.member, false); }, function (err) { modalError(api.errorText(err)); });
                }));
            }
            body.appendChild(bar);
            setTimeout(function () { q.focus(); }, 50);
        }, function () { closeModal(); stopScan(); }, 'Sluiten');
        modal.onCancel = stopScan;
    }

    var scan = { stream: null, timer: null };
    function startScan(body, onCode) {
        stopScan();
        var video = document.createElement('video');
        video.setAttribute('playsinline', '');
        video.muted = true;
        video.className = 'member-scan';
        body.appendChild(video);
        var detector = new window.BarcodeDetector({ formats: ['qr_code'] });
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (stream) {
            scan.stream = stream;
            video.srcObject = stream;
            video.play();
            scan.timer = setInterval(function () {
                detector.detect(video).then(function (codes) {
                    var c = codes.filter(function (x) { return String(x.rawValue).indexOf('HPM1.') === 0; })[0];
                    if (c) { stopScan(); video.remove(); onCode(String(c.rawValue)); }
                }, function () {});
            }, 300);
        }, function () { modalError('De camera kan niet geopend worden. Zoek op naam of nummer.'); video.remove(); });
    }
    function stopScan() {
        if (scan.timer) { clearInterval(scan.timer); scan.timer = null; }
        if (scan.stream) { scan.stream.getTracks().forEach(function (t) { t.stop(); }); scan.stream = null; }
    }

    function sumRow(box, label, amount, cls) {
        var r = el('div', null, 'sum-row' + (cls ? ' ' + cls : ''));
        r.appendChild(el('span', label));
        r.appendChild(el('span', amount, 'amount'));
        box.appendChild(r);
    }

    function askDiscount(title, current, done) {
        var type;
        var value;
        openModal(title, function (body) {
            type = document.createElement('select');
            [['percent', 'Percentage (%)'], ['amount', 'Bedrag (€)'], ['none', 'Geen korting']].forEach(function (o) { var opt = el('option', o[1]); opt.value = o[0]; type.appendChild(opt); });
            if (current) { type.value = current.type; }
            value = document.createElement('input');
            value.inputMode = 'decimal';
            value.value = current ? (current.type === 'percent' ? String(current.value) : (current.value / 100).toFixed(2).replace('.', ',')) : '10';
            body.appendChild(labeled('Soort', type));
            body.appendChild(labeled('Waarde', value));
            if (!can('orders.discount')) { body.appendChild(el('p', 'Een manager keurt de korting goed met PIN bij het afrekenen.', 'muted small')); }
        }, function () {
            if (type.value === 'none') { done(null); return true; }
            var v = type.value === 'percent' ? parseInt(value.value, 10) : parseEuro(value.value);
            if (!v || v < 1 || (type.value === 'percent' && v > 100)) { modalError('Ongeldige waarde.'); return false; }
            done({ type: type.value, value: v });
            return true;
        }, 'Toepassen');
    }

    function addOrderToCheckout() {
        var c = state.checkout;
        var taken = c.orders.map(function (o) { return o.uuid; });
        var others = (state.floor ? allTableOrders(state.floor).map(function (x) { return { label: x.label, uuid: x.order.uuid, total: x.order.total_cents }; })
            .concat(state.floor.counter_orders.map(function (o) { return { label: (o.order_type === 'take_away' ? 'Meenemen' : 'Toog') + ' #' + o.number, uuid: o.uuid, total: o.total_cents }; })) : [])
            .filter(function (o) { return taken.indexOf(o.uuid) === -1; });
        openModal('Welke tafel samenvoegen?', function (body) {
            var grid = el('div', null, 'choice-grid');
            others.forEach(function (o) {
                grid.appendChild(button(o.label + ' · ' + api.euro(o.total), 'tile tile-small', function () {
                    api.get('/api/v1/pos/orders/' + o.uuid).then(function (view) {
                        closeModal();
                        c.orders.push(view);
                        c.lines = c.lines.concat(openLines(view));
                        changed();
                        renderCheckout();
                    }, function (e) { modalError(api.errorText(e)); });
                }));
            });
            if (!others.length) { body.appendChild(el('p', 'Er is geen andere open bestelling.', 'muted')); }
            body.appendChild(grid);
        }, function () { return true; }, 'Sluiten');
    }

    function addPayment(method, manual) {
        var calc = computeCheckout();
        var c = state.checkout;
        if (method === 'cash') { toggleCash(); return; }
        if (method === 'card' && hasTerminal() && !manual && !offline.active()) { toggleTerminal(); return; }
        c.cashOpen = false;
        c.termOpen = false;
        var why;
        var suggestion = c.split ? Math.min(calc.remaining, Math.ceil(calc.total / c.split)) : calc.remaining;
        var amount;
        var tip;
        var ref;
        openModal(receipt.methods[method], function (body) {
            amount = euroInput(suggestion);
            body.appendChild(labeled('Bedrag', amount));
            if (method === 'card') {
                tip = euroInput(0);
                body.appendChild(labeled('Fooi (optioneel)', tip));
                body.appendChild(el('p', 'Reken af op de betaalterminal en bevestig hier pas als de betaling gelukt is.', 'muted small'));
                if (hasTerminal() && !offline.active()) {
                    // H9: manueel naast een gekoppelde terminal alleen met reden.
                    why = document.createElement('input');
                    why.maxLength = 30;
                    body.appendChild(labeled('Waarom manueel? (verplicht)', why));
                }
            }
            ref = document.createElement('input');
            ref.maxLength = 40;
            body.appendChild(labeled(method === 'voucher' ? 'Bonnummer (optioneel)' : 'Referentie (optioneel)', ref));
            setTimeout(function () { amount.focus(); amount.select(); }, 0);
        }, function () {
            var cents = parseEuro(amount.value);
            var tipCents = tip ? (parseEuro(tip.value) || 0) : 0;
            if (!cents || cents > calc.remaining) { modalError('Bedrag tussen € 0,01 en ' + api.euro(calc.remaining) + '. Fooi apart ingeven.'); return false; }
            if (why && why.value.trim().length < 3) { modalError('Geef kort aan waarom de terminal niet gebruikt wordt.'); return false; }
            var reference = why ? ('manueel: ' + why.value.trim()).slice(0, 40) : (ref.value.trim() || null);
            c.payments.push({ method: method, amount_cents: cents, tip_cents: tipCents, reference: reference });
            changed();
            renderCheckout();
            if (cents === calc.remaining) { submitPayment(); }
            return true;
        }, 'Betaald');
    }

    function paymentPayload() {
        var c = state.checkout;
        c.uuid = c.uuid || api.uuid();
        return {
            ticket_uuid: c.uuid,
            lines: c.lines.filter(function (x) { return x.qty > 0; }).map(function (x) { return { order_line_id: x.line.id, quantity: x.qty, discount: x.discount }; }),
            discount: c.discount,
            reason: c.reason,
            payments: c.payments.map(function (p) {
                if (p.method === 'cash') { return { method: 'cash', tendered_cents: p.tendered_cents }; }
                var out = { method: p.method, amount_cents: p.amount_cents, tip_cents: p.tip_cents || 0, reference: p.reference };
                if (p.terminal_payment_uuid) { out.terminal_payment_uuid = p.terminal_payment_uuid; }
                if (p.from_balance) { out.from_balance = true; } // Sprint 12: saldo van het lid, niet de papieren kaart
                return out;
            })
        };
    }


    // ---------------------------------------------------------------- kaart via de terminal (Sprint 7)

    /** UTC-tijd uit de database → lokale klok (uu:mm). */
    function clock(iso) {
        var t = Date.parse(String(iso).replace(' ', 'T') + 'Z');
        return isNaN(t) ? '' : new Date(t).toLocaleTimeString('nl-BE', { hour: '2-digit', minute: '2-digit' });
    }

    /** Weinig voorraad (Sprint 8): alleen op het tafeloverzicht, om bestellen niet te storen. */
    function renderStockLow(low) {
        var box = $('[data-bind="stock-alert"]');
        state.stockLow = low;
        box.textContent = low.length ? '📦 Weinig voorraad: ' + low.map(function (l) {
            return l.name + ' (' + (l.on_hand_milli / 1000).toString().replace('.', ',') + ' ' + l.unit + ')';
        }).join(', ') : '';
        box.hidden = !low.length || state.mode !== 'floor';
    }

    /** Sprint 18: printers, terminal en lage voorraad samen; 304 = niets veranderd. */
    function loadStatus() {
        return api.getConditional('/api/v1/pos/status', state.statusEtag).then(function (r) {
            if (r.notModified) { return; }
            state.statusEtag = r.etag;
            state.printers = r.data.printers;
            renderPrinterAlert();
            state.terminal = r.data.terminal;
            renderTerminalAlert();
            renderStockLow(r.data.stock_low);
        }, function () {});
    }

    // Sprint 18: terug zichtbaar (tablet uit slaapstand, ander tabblad): meteen bijwerken.
    document.addEventListener('visibilitychange', function () {
        if (document.hidden || !state.staff) { return; }
        loadStatus();
        loadQr();
        if (state.mode === 'floor' && state.floorTimer) { refreshFloor(false); }
    });

    function hasTerminal() { return !!(state.terminal && state.terminal.terminal); }

    function loadTerminal() {
        return api.get('/api/v1/pos/terminal').then(function (d) { state.terminal = d; renderTerminalAlert(); }, function () {});
    }

    /** Betaald op de terminal maar aan geen ticket gekoppeld (H7): melding op de kassa. */
    function renderTerminalAlert() {
        var box = $('[data-bind="terminal-alert"]');
        var list = state.terminal ? state.terminal.unattached : [];
        box.hidden = list.length === 0;
        box.textContent = list.length ? '💳 ' + list.length + ' kaartbetaling(en) betaald op de terminal maar nog niet afgerekend: '
            + list.map(function (p) { return api.euro(p.amount_cents + p.tip_cents) + ' (' + clock(p.created_at) + ')'; }).join(', ')
            + '. Gebruik ze bij Afrekenen, of laat een manager ze afhandelen in Beheer → Toestellen → Betaalterminal.' : '';
    }

    function toggleTerminal() {
        var c = state.checkout;
        if (c.term) { return; }
        c.cashOpen = false;
        c.termOpen = !c.termOpen;
        c.termError = null;
        c.tipMode = c.tipMode || 'none';
        renderCheckout();
    }

    function tipFor(mode, amount) {
        if (mode === 'round') { return Math.ceil(amount / 100) * 100 - amount; }
        if (mode === '5') { return Math.round(amount * 0.05); }
        if (mode === '10') { return Math.round(amount * 0.10); }
        if (mode === 'custom') { return state.checkout.tipCustom || 0; }
        return 0;
    }

    function renderTerminal(remaining) {
        var c = state.checkout;
        var waiting = !!c.term;
        $('[data-bind="term-setup"]').hidden = waiting || !!c.termError;
        $('[data-bind="term-wait"]').hidden = !waiting;
        $('[data-bind="term-result"]').hidden = waiting || !c.termError;
        $('[data-bind="term-error"]').textContent = c.termError || '';
        if (waiting) { return; }
        var quick = $('[data-bind="tip-quick"]');
        quick.textContent = '';
        [['none', 'Geen'], ['round', 'Afronden'], ['5', '5 %'], ['10', '10 %'], ['custom', 'Bedrag…']].forEach(function (o) {
            var t = tipFor(o[0], remaining);
            var b = button(o[1], 'btn btn-secondary tip-btn' + (c.tipMode === o[0] ? ' active' : ''), function () {
                if (o[0] === 'custom') {
                    var v = parseEuro(window.prompt('Fooi (bv. 2,50):', c.tipCustom ? (c.tipCustom / 100).toFixed(2).replace('.', ',') : ''));
                    if (v === null) { return; }
                    c.tipCustom = v;
                }
                c.tipMode = o[0];
                renderCheckout();
            });
            if (o[0] !== 'none') { b.appendChild(el('small', o[0] === 'custom' ? (c.tipMode === 'custom' ? api.euro(t) : '') : api.euro(t))); }
            b.disabled = o[0] === 'round' && t === 0;
            quick.appendChild(b);
        });
        var tip = tipFor(c.tipMode, remaining);
        $('[data-bind="term-label"]').textContent = 'Op de terminal' + (tip ? ' (incl. fooi ' + api.euro(tip) + ')' : '');
        $('[data-bind="term-total"]').textContent = api.euro(remaining + tip);
        $('[data-action="term-send"]').textContent = 'Naar ' + state.terminal.terminal.name + (state.terminal.terminal.simulator ? ' (oefening)' : '');
    }

    function sendToTerminal() {
        var c = state.checkout;
        var calc = computeCheckout();
        var amount = calc.remaining;
        if (amount <= 0 || c.term) { return; }
        var tip = tipFor(c.tipMode, amount);
        var where = whereLabel();
        c.term = { uuid: api.uuid(), amount: amount, tip: tip, started: Date.now() };
        c.termError = null;
        setWaitText();
        renderCheckout();
        api.post('/api/v1/pos/terminal-payments', { uuid: c.term.uuid, amount_cents: amount, tip_cents: tip, description: where }).then(handleTerminal, function (err) {
            if (api.isTransient(err)) { pollTerminal(); return; } // zelfde uuid: veilig opnieuw opvragen
            terminalFailed(api.errorText(err));
        });
    }

    function setWaitText() {
        var c = state.checkout;
        var secs = Math.round((Date.now() - c.term.started) / 1000);
        $('[data-bind="term-wait-text"]').textContent = 'Klant betaalt ' + api.euro(c.term.amount + c.term.tip) + ' op de terminal…';
        $('[data-bind="term-wait-sub"]').textContent = secs > 180
            ? 'Nog geen antwoord na 3 minuten. Kijk op de terminal; annuleer als de klant niet betaalt.'
            : (state.terminal.terminal.simulator ? 'Oefenterminal: lukt na 4 s (bedrag op ,13 wordt geweigerd).' : 'Wacht tot de terminal "betaald" meldt.');
    }

    function handleTerminal(p) {
        var c = state.checkout;
        if (!c || !c.term || p.uuid !== c.term.uuid) { return; }
        if (p.status === 'pending') {
            setWaitText();
            clearTimeout(state.termTimer);
            state.termTimer = setTimeout(pollTerminal, 2000);
            return;
        }
        var term = c.term;
        c.term = null;
        clearTimeout(state.termTimer);
        if (p.status === 'succeeded') {
            c.termOpen = false;
            c.payments.push({ method: 'card', amount_cents: p.amount_cents, tip_cents: p.tip_cents, reference: p.reference, terminal_payment_uuid: p.uuid });
            changed();
            ok('Betaald op de terminal: ' + api.euro(term.amount + term.tip) + '.');
            if (computeCheckout().remaining === 0) { submitPayment(); } else { renderCheckout(); }
            return;
        }
        if (p.cancel_requested && (p.status === 'failed' || p.status === 'cancelled')) { terminalFailed('Geannuleerd op de terminal. Er is niets betaald.'); return; }
        terminalFailed(({ failed: 'Betaling mislukt', cancelled: 'Geannuleerd', expired: 'Geen antwoord van de terminal' })[p.status] + (p.reason ? ': ' + p.reason : '.'));
    }

    function terminalFailed(text) {
        var c = state.checkout;
        if (!c) { return; }
        c.term = null;
        clearTimeout(state.termTimer);
        c.termError = text;
        api.buzz();
        renderCheckout();
    }

    function pollTerminal() {
        var c = state.checkout;
        if (!c || !c.term) { return; }
        api.get('/api/v1/pos/terminal-payments/' + c.term.uuid).then(handleTerminal, function (err) {
            if (err.code === 'staff_locked') { fail(err); return; }
            // Verbinding of drukte: rustig opnieuw; de betaling op de terminal loopt gewoon door.
            clearTimeout(state.termTimer);
            state.termTimer = setTimeout(pollTerminal, err.retryAfter ? err.retryAfter * 1000 : 4000);
        });
    }

    function cancelTerminal() {
        var c = state.checkout;
        if (!c || !c.term) { return; }
        $('[data-bind="term-wait-sub"]').textContent = 'Annuleren gevraagd… (lukt alleen zolang de klant nog niet betaald heeft)';
        api.post('/api/v1/pos/terminal-payments/' + c.term.uuid + '/cancel').then(handleTerminal, function () { pollTerminal(); });
    }

    /** Eerder betaalde, nog vrije kaartbetalingen (bv. na een storing) bij dit ticket gebruiken. */
    function renderUnattachedUse(remaining) {
        var box = $('[data-bind="unattached-use"]');
        box.textContent = '';
        var c = state.checkout;
        var used = c.payments.map(function (p) { return p.terminal_payment_uuid; });
        (state.terminal ? state.terminal.unattached : []).filter(function (p) {
            return p.kind === 'sale' && used.indexOf(p.uuid) === -1 && p.amount_cents <= remaining;
        }).forEach(function (p) {
            box.appendChild(button('💳 Betaalde kaartbetaling gebruiken: ' + api.euro(p.amount_cents) + (p.tip_cents ? ' + fooi ' + api.euro(p.tip_cents) : '') + ' (' + clock(p.created_at) + ')', 'btn btn-outline', function () {
                c.payments.push({ method: 'card', amount_cents: p.amount_cents, tip_cents: p.tip_cents, reference: p.reference, terminal_payment_uuid: p.uuid });
                changed();
                if (computeCheckout().remaining === 0) { submitPayment(); } else { renderCheckout(); }
            }));
        });
    }

    function submitPayment() {
        var c = state.checkout;
        var calc = computeCheckout();
        if (calc.discount && !c.reason) {
            var reason = window.prompt('Reden voor de korting:', '');
            if (!reason || reason.trim().length < 3) { c.payments = c.payments.filter(function (p) { return !p.cash; }); renderCheckout(); return; }
            c.reason = reason.trim();
        }
        var payload = paymentPayload();
        $('[data-action="confirm-pay"]').disabled = true;
        $('[data-action="cash-confirm"]').disabled = true;
        withApproval('Korting', '/api/v1/pos/tickets', payload, function (ticket) {
            $('[data-action="confirm-pay"]').disabled = false;
            state.checkout = null;
            clearTimeout(state.termTimer);
            showPaid(ticket);
            loadTerminal();
        }, function (err) {
            $('[data-action="confirm-pay"]').disabled = false;
            c.payments = c.payments.filter(function (p) { return !p.cash; }); // cash opnieuw ingeven
            renderCheckout();
            if (api.isTransient(err)) {
                api.message(msg, (err.status === 0 ? 'Geen verbinding.' : 'De server is even druk bezet.') + ' Probeer opnieuw: er wordt niets dubbel afgerekend.');
                api.buzz();
                return;
            }
            if (err.code === 'approval_cancelled') { return; }
            if (err.code === 'already_paid' || err.code === 'order_closed') { c.uuid = null; }
            fail(err);
        });
    }

    // ---------------------------------------------------------------- bevestiging na betalen (U10)

    function showPaid(t) {
        fillTicket(t);
        showFloor();
        var methods = [];
        t.payments.forEach(function (p) { var m = p.from_balance ? 'Saldo lid' : receipt.methods[p.method]; if (methods.indexOf(m) === -1) { methods.push(m); } });
        $('[data-bind="paid-amount"]').textContent = api.euro(t.paid_cents) + (t.tip_cents ? ' + fooi ' + api.euro(t.tip_cents) : '') + ' · ' + methods.join(' + ') + ' · ticket #' + t.number + (t.offline ? ' (voorlopig, zonder internet)' : '') + (t.member_number ? ' · lid nr ' + t.member_number : '');
        var change = t.payments.filter(function (p) { return p.method === 'cash' && p.change_cents; })[0];
        $('[data-bind="paid-change-box"]').hidden = !change;
        $('[data-bind="paid-change"]').textContent = change ? api.euro(change.change_cents) : '';
        var printed = !!(t.print && t.print.printed);
        $('[data-bind="paid-print"]').textContent = (printed ? 'Ticket wordt afgedrukt.' : '') + (t.print && t.print.drawer ? ' Lade gaat open.' : '');
        $('[data-action="paid-print"]').hidden = printed || !hasPrinter() || !!t.offline;
        $('[data-bind="paid-hint"]').textContent = 'Sluit vanzelf…';
        $('[data-bind="paid"]').hidden = false;
        clearTimeout(state.paidTimer);
        state.paidTimer = setTimeout(hidePaid, change ? 6000 : 3500);
    }

    function hidePaid() {
        clearTimeout(state.paidTimer);
        $('[data-bind="paid"]').hidden = true;
    }

    /** Tik op het scherm: niet meer vanzelf sluiten (bv. om het wisselgeld rustig te lezen). */
    function holdPaid() {
        clearTimeout(state.paidTimer);
        $('[data-bind="paid-hint"]').textContent = '';
    }

    function splitEven() {
        var n = parseInt(window.prompt('Over hoeveel personen verdelen?', String(state.checkout.split || 2)), 10);
        state.checkout.split = n >= 2 && n <= 50 ? n : null;
        renderCheckout();
    }

    function proforma() {
        var uuids = [state.order.view.uuid];
        api.post('/api/v1/pos/tickets/proforma', { ticket_uuid: api.uuid(), order_uuids: uuids }).then(function (t) { showTicket(t, false); }, fail);
    }

    // ---------------------------------------------------------------- ticket

    function fillTicket(t) {
        state.ticket = t;
        $('[data-bind="ticket-heading"]').textContent = (t.type === 'proforma' ? 'Rekening (pro forma)' : t.type === 'refund' ? 'Creditticket' : 'Ticket') + ' #' + t.number;
        var wrap = $('[data-bind="ticket-receipt"]');
        wrap.textContent = '';
        wrap.appendChild(receipt.ticket(t));
        state.ticketPrinted = !!(t.print && t.print.printed);
        $('[data-action="ticket-print"]').textContent = state.ticketPrinted ? 'Kopie afdrukken' : 'Afdrukken';
        $('[data-action="ticket-print"]').hidden = !!t.offline; // Sprint 21A: voorlopig ticket, printen via de server
        var refundable = t.type === 'sale' && t.lines.some(function (l) { return l.refunded_quantity < l.quantity; });
        $('[data-action="ticket-refund"]').hidden = !refundable;
    }

    function showTicket(t) {
        fillTicket(t);
        show('ticket');
        setTitle($('[data-bind="ticket-heading"]').textContent);
    }

    function refundTicket() {
        var t = state.ticket;
        var inputs = [];
        var method;
        var reason;
        openModal('Terugbetalen · ticket #' + t.number, function (body) {
            t.lines.forEach(function (l) {
                var left = l.quantity - l.refunded_quantity;
                if (left <= 0) { return; }
                var i = document.createElement('input');
                i.type = 'number';
                i.min = '0';
                i.max = String(left);
                i.value = String(left);
                inputs.push({ input: i, line: l, left: left });
                body.appendChild(labeled(l.product_name + (l.variant_name ? ' ' + l.variant_name : '') + ' (max. ' + left + ')', i));
            });
            method = document.createElement('select');
            var viaTerminal = hasTerminal() && t.payments.some(function (p) { return p.method === 'card'; });
            (viaTerminal ? ['card_terminal'] : []).concat(['cash', 'card', 'voucher', 'other']).forEach(function (m) {
                var o = el('option', m === 'card_terminal' ? 'Kaart, via de terminal' : (m === 'card' ? 'Kaart (manueel)' : receipt.methods[m]));
                o.value = m;
                method.appendChild(o);
            });
            body.appendChild(labeled('Terugbetalen via', method));
            reason = document.createElement('input');
            reason.maxLength = 120;
            body.appendChild(labeled('Reden', reason));
        }, function () {
            var lines = [];
            for (var k = 0; k < inputs.length; k++) {
                var q = parseInt(inputs[k].input.value, 10) || 0;
                if (q < 0 || q > inputs[k].left) { modalError('Ongeldige hoeveelheid.'); return false; }
                if (q > 0) { lines.push({ ticket_line_id: inputs[k].line.id, quantity: q }); }
            }
            if (!lines.length) { modalError('Kies minstens één stuk.'); return false; }
            if (reason.value.trim().length < 3) { modalError('Geef een reden.'); return false; }
            var payload = { ticket_uuid: api.uuid(), lines: lines, method: method.value === 'card_terminal' ? 'card' : method.value, reason: reason.value.trim() };
            if (method.value === 'card_terminal') { payload.via_terminal = true; }
            closeModal();
            withApproval('Terugbetalen', '/api/v1/pos/tickets/' + t.id + '/refund', payload, function (credit) {
                ok('Terugbetaald: creditticket #' + credit.number + ' (' + api.euro(credit.paid_cents) + ').');
                showTicket(credit, false);
            });
            return true;
        }, 'Terugbetalen');
    }

    function showTickets() {
        api.get('/api/v1/pos/tickets').then(function (d) { renderTicketList(d.tickets); show('tickets'); }, fail);
    }

    function renderTicketList(list) {
        var box = $('[data-bind="ticket-list"]');
        box.textContent = '';
        if (!list.length) { box.appendChild(el('p', 'Nog geen tickets.', 'muted')); }
        list.forEach(function (t) {
            var label = ({ sale: 'Ticket', refund: 'Credit', proforma: 'Pro forma' })[t.type] + ' #' + t.number + ' · ' + String(t.issued_at).slice(11, 16) + ' · ' + t.issued_by;
            var b = button('', 'btn btn-secondary', function () { api.get('/api/v1/pos/tickets/' + t.id).then(function (v) { showTicket(v, false); }, fail); });
            b.appendChild(el('span', label));
            b.appendChild(el('span', api.euro(t.paid_cents) + ' ' + t.methods.map(function (m) { return receipt.methods[m]; }).join('+')));
            box.appendChild(b);
        });
    }

    // ---------------------------------------------------------------- kassalade

    var DENOMS = [50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

    function showDrawer() {
        api.get('/api/v1/pos/cash').then(function (d) { renderDrawer(d.session); show('drawer'); }, fail);
    }

    function renderDrawer(s) {
        var box = $('[data-bind="drawer-body"]');
        box.textContent = '';
        if (!s) {
            box.appendChild(el('p', 'De lade van dit toestel is gesloten.', 'muted'));
            var float = euroInput(0);
            box.appendChild(labeled('Wisselgeld bij het openen', float));
            box.appendChild(button('Lade openen', 'btn btn-big', function () {
                var cents = parseEuro(float.value);
                if (cents === null) { api.message(msg, 'Ongeldig bedrag.'); return; }
                api.post('/api/v1/pos/cash/open', { opening_float_cents: cents }).then(function (r) { ok('Lade geopend.'); renderDrawer(r.session); }, fail);
            }));
            return;
        }
        var sums = el('div');
        sumRow(sums, 'Geopend', String(s.opened_at).slice(0, 16));
        sumRow(sums, 'Wisselgeld', api.euro(s.totals.opening_float));
        sumRow(sums, 'Cash verkoop', api.euro(s.totals.sale));
        sumRow(sums, 'Cash terugbetaald', api.euro(s.totals.refund));
        sumRow(sums, 'Stortingen / opnames', api.euro(s.totals.paid_in) + ' / ' + api.euro(s.totals.paid_out));
        sumRow(sums, 'Verwacht in de lade', api.euro(s.expected_cents), 'big');
        box.appendChild(sums);
        var bar = el('div', null, 'toolbar');
        [['paid_in', 'Storten'], ['paid_out', 'Opnemen'], ['no_sale', 'Lade openen zonder verkoop']].forEach(function (m) {
            bar.appendChild(button(m[1], 'btn btn-secondary', function () { drawerMovement(m[0], m[1]); }));
        });
        bar.appendChild(button('Lade sluiten…', 'btn btn-danger', function () { closeDrawer(s); }));
        box.appendChild(bar);
    }

    function drawerMovement(type, title) {
        var amount;
        var reason;
        var category;
        openModal(title, function (body) {
            if (type !== 'no_sale') { amount = euroInput(0); body.appendChild(labeled('Bedrag', amount)); }
            if (type !== 'no_sale') {
                // Sprint 9 (B5): categorie voor het kasboek.
                category = document.createElement('select');
                var none = el('option', '— kies —');
                none.value = '';
                category.appendChild(none);
                body.appendChild(labeled('Categorie', category));
                api.get('/api/v1/pos/cash/categories').then(function (d) {
                    d.categories.filter(function (x) { return x.direction === 'both' || x.direction === (type === 'paid_in' ? 'in' : 'out'); }).forEach(function (x) {
                        var o = el('option', x.name);
                        o.value = x.id;
                        category.appendChild(o);
                    });
                }, function () {});
                if (state.catalog && state.catalog.event && type === 'paid_out') { body.appendChild(el('p', 'Telt als kost van ' + state.catalog.event.name + '.', 'muted small')); }
            }
            reason = document.createElement('input');
            reason.maxLength = 120;
            body.appendChild(labeled('Reden', reason));
        }, function () {
            var cents = amount ? parseEuro(amount.value) : 0;
            if (amount && !cents) { modalError('Ongeldig bedrag.'); return false; }
            if (reason.value.trim().length < 3) { modalError('Geef een reden.'); return false; }
            api.post('/api/v1/pos/cash/movements', { type: type, amount_cents: cents, reason: reason.value.trim(), category_id: category && category.value ? parseInt(category.value, 10) : null }).then(function (r) {
                closeModal();
                ok(title + ': geregistreerd.' + (r.drawer ? ' Lade gaat open.' : ''));
                renderDrawer(r.session);
            }, function (e) { modalError(api.errorText(e)); });
            return false;
        }, 'Bevestigen');
    }

    function closeDrawer(s) {
        var counts = {};
        var total;
        var note;
        openModal('Lade sluiten · tel de kas', function (body) {
            var grid = el('div', null, 'denoms');
            total = el('p', '', 'sum-row big');
            var update = function () {
                var sum = DENOMS.reduce(function (acc, d) { return acc + d * (parseInt(counts[d].value, 10) || 0); }, 0);
                total.textContent = 'Geteld: ' + api.euro(sum) + ' · verwacht ' + api.euro(s.expected_cents) + ' · verschil ' + api.euro(sum - s.expected_cents);
                total.dataset.sum = String(sum);
            };
            DENOMS.forEach(function (d) {
                var i = document.createElement('input');
                i.type = 'number';
                i.min = '0';
                i.inputMode = 'numeric';
                i.addEventListener('input', update);
                counts[d] = i;
                grid.appendChild(labeled(api.euro(d), i));
            });
            body.appendChild(grid);
            note = document.createElement('input');
            note.maxLength = 200;
            body.appendChild(labeled('Opmerking (optioneel)', note));
            body.appendChild(total);
            update();
        }, function () {
            var c = {};
            DENOMS.forEach(function (d) { var n = parseInt(counts[d].value, 10) || 0; if (n) { c[String(d)] = n; } });
            api.post('/api/v1/pos/cash/close', { counted_cents: parseInt(total.dataset.sum, 10), counts: c, note: note.value.trim() || null }).then(function (r) {
                closeModal();
                ok('Lade gesloten. Verschil: ' + api.euro(r.session.difference_cents) + '.');
                renderDrawer(null);
            }, function (e) { modalError(api.errorText(e)); });
            return false;
        }, 'Sluiten');
    }

    // ---------------------------------------------------------------- rapporten

    function showReport(report) {
        state.report = report;
        $('[data-bind="report-heading"]').textContent = report.kind === 'Z' ? 'Z-rapport #' + report.number : 'X-rapport (tussentijds)';
        var wrap = $('[data-bind="report-receipt"]');
        wrap.textContent = '';
        wrap.appendChild(receipt.report(report));
        $('[data-action="close-day"]').hidden = report.kind !== 'X' || !can('reports.close_day');
        show('report');
        api.message(msg, offlineWarning(report)); // ook leegmaken als er niets (meer) is
    }

    /** Sprint 21B: toestellen die nog verkopen zonder internet kunnen hebben (X-rapport). */
    function offlineWarning(report) {
        var list = (report && report.offline_devices) || [];
        if (!list.length) { return ''; }
        var time = function (at) {
            var t = Date.parse(String(at).replace(' ', 'T') + 'Z');
            return isNaN(t) ? '' : new Date(t).toLocaleTimeString('nl-BE', { hour: '2-digit', minute: '2-digit' });
        };
        return '⚠ ' + list.map(function (d) {
            return d.reason === 'pending'
                ? d.name + ': ' + d.pending + ' ' + (d.pending === 1 ? 'verkoop' : 'verkopen') + ' zonder internet nog niet doorgestuurd' + (d.pending_since ? ' (sinds ' + time(d.pending_since) + ')' : '')
                : d.name + ': sinds ' + time(d.last_seen_at) + ' niet meer verbonden';
        }).join('; ') + '. Verbind die toestellen eerst met internet en meld je daar aan; anders komen hun verkopen op de volgende dag.';
    }

    function loadX() { api.get('/api/v1/pos/reports/x').then(showReport, fail); }

    function closeDay() {
        var warn = offlineWarning(state.report);
        if (!window.confirm('Bedrijfsdag ' + state.report.business_date + ' afsluiten met een Z-rapport? Daarna kan er vandaag niet meer afgerekend worden.'
            + (warn ? '\n\n' + warn + '\n\nToch afsluiten?' : ''))) { return; }
        api.post('/api/v1/pos/reports/z', warn ? { confirm_offline: true } : {}).then(function (z) { ok('Dag afgesloten: Z-rapport #' + z.number + '.'); showReport(z); }, function (err) {
            // Intussen viel een toestel weg: het X-rapport opnieuw tonen met de waarschuwing.
            if (err && err.code === 'offline_pending') { api.message(msg, api.errorText(err)); loadX(); return; }
            fail(err);
        });
    }

    // ---------------------------------------------------------------- tafels samenvoegen (zonder afrekenen)

    function where(o) { return o.table ? 'tafel ' + (o.table.display || o.table.name) : (o.order_type === 'take_away' ? 'meenemen' : 'toog') + ' #' + o.number; }

    /** Alle open rekeningen aan tafels (ook 5A, 5B), met een label. */
    function allTableOrders(floor) {
        var out = [];
        floor.tables.forEach(function (t) {
            var parts = t.orders || (t.order ? [t.order] : []);
            parts.forEach(function (o) { out.push({ label: 'Tafel ' + t.name + (parts.length > 1 ? o.part : '') + (o.label ? ' · ' + o.label : ''), order: o }); });
        });
        return out;
    }

    function mergeOrder() {
        var view = state.order.view;
        api.get('/api/v1/pos/floor').then(function (floor) {
            state.floor = floor;
            var others = allTableOrders(floor).filter(function (x) { return x.order.uuid !== view.uuid; })
                .map(function (x) { return { label: x.label, uuid: x.order.uuid, total: x.order.total_cents, type: 'table' }; })
                .concat(floor.counter_orders.filter(function (o) { return o.uuid !== view.uuid; })
                    .map(function (o) { return { label: (o.order_type === 'take_away' ? 'Meenemen' : 'Toog') + ' #' + o.number, uuid: o.uuid, total: o.total_cents, type: o.order_type }; }));
            openModal('Welke tafel bij ' + where(view) + ' voegen?', function (body) {
                body.appendChild(el('p', 'Alles van die tafel komt bij ' + where(view) + '. Die tafel komt vrij. Er wordt nog niets afgerekend.', 'muted small'));
                var grid = el('div', null, 'choice-grid');
                others.forEach(function (o) {
                    grid.appendChild(button(o.label + ' · ' + api.euro(o.total), 'tile tile-small', function () {
                        if (!window.confirm(o.label + ' samenvoegen bij ' + where(view) + '?')) { return; }
                        api.post('/api/v1/pos/orders/' + view.uuid + '/merge', { source_uuid: o.uuid }).then(function (merged) {
                            closeModal();
                            state.order.view = merged;
                            ok(o.label + ' is samengevoegd bij ' + where(merged) + '.');
                            renderTicket();
                        }, function (e) { modalError(api.errorText(e)); });
                    }));
                });
                if (!others.length) { body.appendChild(el('p', 'Er is geen andere open tafel.', 'muted')); }
                body.appendChild(grid);
            }, function () { return true; }, 'Sluiten');
        }, fail);
    }

    // ---------------------------------------------------------------- printers (Sprint 5)

    function hasPrinter() { return !!(state.printers && state.printers.receipt_printer); }

    function loadPrinters() {
        return api.get('/api/v1/pos/printers/status').then(function (d) { state.printers = d; renderPrinterAlert(); }, function () {});
    }

    /** Melding als een printer niet reageert of jobs mislukten (F8), met "Opnieuw". */
    function renderPrinterAlert() {
        var box = $('[data-bind="printer-alert"]');
        box.textContent = '';
        var problems = state.printers ? state.printers.problems : [];
        box.hidden = problems.length === 0;
        problems.forEach(function (p) {
            var line = el('div', null, 'toolbar');
            line.appendChild(el('span', '🖨 ' + p.name + ' reageert niet' + (p.waiting ? ' · ' + p.waiting + ' bon(nen) wachten' : '') + (p.failed ? ' · ' + p.failed + ' mislukt' : '')
                + (p.error ? ' (' + p.error + ')' : '') + '. Staat de printer aan, met papier, en draait de print-bridge?'));
            if (p.failed) {
                line.appendChild(button('Opnieuw', 'btn btn-small', function () {
                    api.post('/api/v1/pos/printers/' + p.printer_id + '/retry').then(function () { ok('Opnieuw in de wachtrij gezet.'); loadPrinters(); }, fail);
                }));
            }
            box.appendChild(line);
        });
    }

    /** Ticket op de bonprinter (kopie na de eerste keer); zonder bonprinter via de browser. */
    function printTicket() {
        var t = state.ticket;
        if (!hasPrinter()) { receipt.print($('[data-bind="ticket-receipt"]').firstChild); return; }
        api.post('/api/v1/pos/tickets/' + t.id + '/print', { copy: state.ticketPrinted }).then(function () {
            ok((state.ticketPrinted ? 'Kopie' : 'Ticket') + ' wordt afgedrukt op ' + state.printers.receipt_printer.name + '.');
            state.ticketPrinted = true;
            $('[data-action="ticket-print"]').textContent = 'Kopie afdrukken';
        }, function (err) {
            if (err.code === 'no_printer') { receipt.print($('[data-bind="ticket-receipt"]').firstChild); return; }
            fail(err);
        });
    }

    function printReport() {
        var r = state.report;
        if (!hasPrinter()) { receipt.print($('[data-bind="report-receipt"]').firstChild); return; }
        api.post('/api/v1/pos/reports/print', r.kind === 'Z' ? { kind: 'z', id: r.id } : { kind: 'x' }).then(function () {
            ok('Rapport wordt afgedrukt op ' + state.printers.receipt_printer.name + '.');
        }, function (err) {
            if (err.code === 'no_printer') { receipt.print($('[data-bind="report-receipt"]').firstChild); return; }
            fail(err);
        });
    }

    function reprintSend(sendId) {
        api.post('/api/v1/pos/sends/' + sendId + '/print').then(function () { ok('Bon wordt opnieuw afgedrukt (KOPIE).'); }, fail);
    }

    // ---------------------------------------------------------------- uitverkocht

    function renderAvailability() {
        return api.get('/api/v1/catalog').then(function (c) {
            var box = $('[data-bind="availability-list"]');
            box.textContent = '';
            if (!c.products.length) { box.appendChild(el('p', 'Nog geen producten in de catalogus.', 'muted')); }
            c.products.forEach(function (p) {
                p.variants.forEach(function (v) {
                    var label = p.button_label + (v.name ? ' · ' + v.name : '');
                    var b = button((v.is_available ? '' : '✕ ') + label, 'tile tile-small' + (v.is_available ? '' : ' tile-soldout'), function () {
                        api.post('/api/v1/device/catalog/variants/' + v.id + '/availability', { is_available: !v.is_available }).then(renderAvailability, fail);
                    });
                    b.setAttribute('aria-pressed', v.is_available ? 'false' : 'true');
                    box.appendChild(b);
                });
            });
            state.catalogEtag = null;
            show('availability');
        }, fail);
    }

    // ---------------------------------------------------------------- vrijwilliger (Sprint 9, B4)

    function addVolunteer() {
        var name;
        var pin;
        var until;
        openModal('Vrijwilliger toevoegen', function (body) {
            name = document.createElement('input');
            name.maxLength = 60;
            body.appendChild(labeled('Naam', name));
            pin = document.createElement('input');
            pin.inputMode = 'numeric';
            pin.maxLength = 6;
            pin.autocomplete = 'off';
            body.appendChild(labeled('PIN (4 tot 6 cijfers)', pin));
            until = document.createElement('input');
            until.type = 'date';
            body.appendChild(labeled('Geldig tot en met (leeg = vandaag)', until));
            body.appendChild(el('p', 'De vrijwilliger kan bedienen en afrekenen, en kan zich na die dag niet meer aanmelden.', 'muted small'));
            setTimeout(function () { name.focus(); }, 0);
        }, function () {
            if (name.value.trim().length < 2) { modalError('Geef een naam.'); return false; }
            api.post('/api/v1/pos/volunteers', { display_name: name.value.trim(), pin: pin.value.trim(), until: until.value || null }).then(function (v) {
                closeModal();
                ok(v.display_name + ' is toegevoegd en kan zich nu aanmelden.');
                api.get('/api/v1/device').then(function (info) { state.info = info; }, function () {});
            }, function (e) { modalError(api.errorText(e)); });
            return false;
        }, 'Toevoegen');
    }

    // ---------------------------------------------------------------- start

    function load() {
        return api.get('/api/v1/device').then(function (info) {
            state.info = info;
            setTitle(deviceTitle());
            if (info.device.type === 'kds') { window.location.href = api.base + '/kds'; return; }
            if (info.device.type === 'kiosk') { window.location.href = api.base + '/kiosk'; return; } // Sprint 25
            if (info.staff) { loggedIn(info.staff); } else { renderTiles(); }
        }, function (err) {
            if (err.code === 'device_not_paired') { show('unpaired'); return; }
            api.message(msg, api.errorText(err));
        });
    }

    function on(action, handler) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-action="' + action + '"]'), function (b) { b.addEventListener('click', handler); });
    }

    $('[data-link="koppelen"]').setAttribute('href', api.base + '/koppelen');
    on('head-back', headBack);
    on('lock', function () { closeMenu(); lock(); });
    on('menu', function () { if ($('[data-bind="menu"]').hidden) { openMenu(); } else { closeMenu(); } });
    on('menu-close', closeMenu);
    Array.prototype.forEach.call(document.querySelectorAll('[data-pref] button'), function (b) {
        b.addEventListener('click', function () { api.setPref(b.parentNode.getAttribute('data-pref'), b.getAttribute('data-value')); renderPrefs(); });
    });
    on('back', function () { api.message(msg, ''); renderTiles(); });
    on('new-counter', function () { openNew('counter'); });
    on('new-takeaway', function () { openNew('take_away'); });
    on('send', send);
    on('order-bar-send', send);
    on('sheet-open', openSheet);
    on('sheet-close', closeSheet);
    on('search', function () { if (state.searching) { closeSearch(); renderMenu(); } else { openSearch(); } });
    on('search-close', function () { closeSearch(); renderMenu(); });
    $('[data-bind="search"]').addEventListener('input', function (ev) { state.search = ev.target.value; renderMenu(); });
    on('move', moveOrder);
    on('merge', mergeOrder);
    on('label', labelOrder);
    on('split', splitOrder);
    on('qr', showQr);
    on('cancel-order', cancelOrder);
    on('availability', function () { closeMenu(); renderAvailability(); });
    on('availability-close', function () { loadCatalog().then(showFloor); });
    on('modal-cancel', function () { var c = modal.onCancel; closeModal(); if (c) { c(); } });
    on('checkout', startCheckout);
    on('proforma', proforma);
    on('select-all', function () { state.checkout.lines.forEach(function (x) { x.qty = x.max; }); changed(); renderCheckout(); });
    on('select-none', function () { state.checkout.lines.forEach(function (x) { x.qty = 0; }); changed(); renderCheckout(); });
    on('add-order', addOrderToCheckout);
    on('ticket-discount', function () {
        askDiscount('Korting op het hele ticket', state.checkout.discount, function (d) { state.checkout.discount = d; changed(); renderCheckout(); });
    });
    on('checkout-next', function () { state.checkout.step = 2; renderCheckout(); });
    on('pay-cash', toggleCash);
    ['card', 'voucher', 'other'].forEach(function (m) { on('pay-' + m, function () { addPayment(m); }); });
    on('term-send', sendToTerminal);
    on('term-cancel', cancelTerminal);
    on('term-retry', function () { state.checkout.termError = null; renderCheckout(); });
    on('card-manual', function () { state.checkout.termError = null; addPayment('card', true); });
    $('[data-bind="cash-given"]').addEventListener('input', function () {
        state.checkout.cashExact = false;
        var due = roundCash(computeCheckout().remaining);
        Array.prototype.forEach.call(document.querySelectorAll('[data-bind="cash-quick"] .btn'), function (b) { b.classList.remove('active'); });
        updateChange(due);
    });
    on('cash-confirm', confirmCash);
    on('split-even', splitEven);
    on('confirm-pay', submitPayment);
    on('ticket-print', printTicket);
    on('ticket-refund', refundTicket);
    on('ticket-done', showFloor);
    on('drawer', function () { closeMenu(); showDrawer(); });
    on('pay-tokens', payTokens);
    on('member-toggle', chooseMember);
    on('pay-balance', payBalance);
    on('volunteer', function () { closeMenu(); addVolunteer(); });
    on('deposit-return', giveBackDeposits);
    on('drawer-back', showFloor);
    on('tickets', function () { closeMenu(); showTickets(); });
    on('tickets-back', showFloor);
    $('[data-form="ticket-search"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        var n = parseInt(ev.target.elements.number.value, 10);
        if (!n) { showTickets(); return; }
        api.get('/api/v1/pos/tickets?type=sale&number=' + n).then(function (d) {
            if (d.tickets.length) { showTicket(d.tickets[0]); } else { api.message(msg, 'Ticket #' + n + ' niet gevonden.'); }
        }, fail);
    });
    on('report', function () { closeMenu(); loadX(); });
    on('report-print', printReport);
    on('close-day', closeDay);
    on('report-back', showFloor);
    on('paid-done', hidePaid);
    on('paid-ticket', function () { hidePaid(); show('ticket'); setTitle($('[data-bind="ticket-heading"]').textContent); });
    on('paid-print', function () { holdPaid(); printTicket(); $('[data-action="paid-print"]').hidden = true; });
    $('[data-bind="paid"]').addEventListener('pointerdown', holdPaid);
    on('modal-ok', function () {
        var keepOpen = modal.onOk ? modal.onOk() === false : false;
        if (!keepOpen) { closeModal(); }
    });
    ['pointerdown', 'keydown'].forEach(function (ev) { document.addEventListener(ev, resetLockTimer, { passive: true }); });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') { closeMenu(); closeSheet(); }
        if ($('[data-when="pin"]').hidden) { return; }
        if (/^[0-9]$/.test(ev.key)) { key(ev.key); }
        else if (ev.key === 'Backspace') { key('⌫'); }
        else if (ev.key === 'Enter') { key('OK'); }
    });
    // Gsm ↔ tablet (draaien, venster groter): paneel en stappen kloppen weer.
    var onResize = function () {
        if (!isPhone()) { closeSheet(); }
        if (state.mode === 'order' && state.order) { renderTicket(); }
        if (state.mode === 'checkout' && state.checkout) { renderCheckout(); }
    };
    if (PHONE.addEventListener) { PHONE.addEventListener('change', onResize); } else if (PHONE.addListener) { PHONE.addListener(onResize); }

    /** Sprint 21B: zonder internet komt er geen bon in keuken of bar: zeg wat er moet gebeuren. */
    function callOut(view) {
        var where = view.table ? 'Tafel ' + (view.table.display || view.table.name) : 'Toog';
        openModal('Roep af: ' + where, function (body) {
            body.appendChild(el('p', 'Geen internet: keuken en bar krijgen geen bon. Zeg het hen nu.', 'muted'));
            view.call_out.forEach(function (g) {
                body.appendChild(el('h3', g.area + (g.course ? ' · gang ' + g.course : '')));
                var ul = el('ul', null, 'call-out');
                g.lines.forEach(function (t) { ul.appendChild(el('li', t)); });
                body.appendChild(ul);
            });
        }, function () { /* sluit */ }, 'Afgeroepen');
    }

    offline.onChange(function (d) {
        if (d && d.relogin && state.staff) {
            // Sprint 21B: na een wissel zonder internet ook op de server opnieuw aanmelden.
            clearTimeout(state.termTimer);
            clearInterval(state.printerTimer);
            clearTimeout(state.qrTimer);
            state.order = null;
            toTiles();
            api.message(msg, 'Het internet is terug. Meld je opnieuw aan met je PIN' + (offline.pending() ? ' om de offline verkopen door te sturen.' : '.'));
        }
        if (d && d.synced) {
            var c = d.synced;
            var text = 'Offline verkopen doorgestuurd: ' + ((c.done || 0) + (c.flagged || 0)) + ' geboekt' + (c.flagged ? ' (' + c.flagged + ' met opmerking)' : '') + (c.rejected ? ', ' + c.rejected + ' niet geboekt — zie Beheer → Offline verkopen' : '') + '.';
            if (c.rejected) { api.message(msg, text); } else { ok(text); }
            if (state.mode === 'floor') { refreshFloor(true); }
        }
    });

    setupGestures();
    buildPad();
    load();
})();
