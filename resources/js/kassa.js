/* HorecaPOS - kassa/tablet: PIN, tafeloverzicht, bestellen en versturen naar keuken/bar. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var state = {
        info: null, staff: null, selected: null, pin: '', lockTimer: null,
        catalog: null, catalogEtag: null, floor: null, floorEtag: null, zone: null, floorTimer: null, floorPauseUntil: 0,
        order: null, category: null
    };

    // ---------------------------------------------------------------- algemeen

    function show(mode) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) {
            n.hidden = n.getAttribute('data-when') !== mode;
        });
        var staffMode = ['floor', 'order', 'availability'].indexOf(mode) !== -1;
        $('[data-staff-bar]').hidden = !staffMode;
        if (mode !== 'floor') { stopFloorPolling(); }
    }

    function fail(err) {
        if (err && err.code === 'staff_locked') { toTiles(); return; }
        if (err && err.code === 'device_not_paired') { show('unpaired'); return; }
        api.message(msg, api.errorText(err));
    }

    function ok(text) { api.message(msg, text, true); }
    function can(p) { return state.staff && (state.staff.permissions || []).indexOf(p) !== -1; }

    function button(text, cls, onClick) {
        var b = el('button', text, cls);
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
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

    function closeModal() { $('[data-bind="modal"]').hidden = true; modal.onOk = null; }

    function modalError(text) { api.message($('[data-bind="modal-message"]'), text); }

    // ---------------------------------------------------------------- aanmelden

    function renderTiles() {
        var box = $('[data-bind="tiles"]');
        box.textContent = '';
        state.info.tiles.forEach(function (t) { box.appendChild(button(t.display_name, 'tile', function () { choose(t); })); });
        $('[data-bind="no-tiles"]').hidden = state.info.tiles.length > 0;
        show('tiles');
    }

    function toTiles() {
        state.staff = null;
        clearTimeout(state.lockTimer);
        closeModal();
        if (state.info) { renderTiles(); } else { load(); }
    }

    function choose(tile) {
        state.selected = tile;
        state.pin = '';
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
        if (state.pin.length < 4) { return; }
        var pin = state.pin;
        state.pin = '';
        renderDots();
        api.post('/api/v1/device/staff/login', { user_id: state.selected.id, pin: pin }).then(function (d) { loggedIn(d.staff); }, fail);
    }

    function loggedIn(staff) {
        state.staff = staff;
        $('[data-bind="staff-name"]').textContent = staff.display_name;
        $('[data-action="availability"]').hidden = !can('catalog.availability');
        api.message(msg, '');
        loadCatalog().then(showFloor);
        resetLockTimer();
    }

    function lock() {
        clearTimeout(state.lockTimer);
        state.order = null;
        api.post('/api/v1/device/staff/lock').then(toTiles, toTiles);
    }

    function resetLockTimer() {
        if (!state.info || !state.staff) { return; }
        clearTimeout(state.lockTimer);
        state.lockTimer = setTimeout(function () {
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
        }, fail);
    }

    function groupById(id) { return state.catalog.modifier_groups.filter(function (g) { return g.id === id; })[0]; }

    // ---------------------------------------------------------------- tafeloverzicht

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
        return api.getConditional('/api/v1/pos/floor', force ? null : state.floorEtag).then(function (r) {
            state.floorPauseUntil = 0;
            if (r.notModified) { return; }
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
        var b = button('', 'table-tile' + (summary ? ' busy' : ' free') + (summary && summary.ready ? ' ready' : ''), onClick);
        b.appendChild(el('span', label, 'table-name'));
        if (summary) {
            b.appendChild(el('span', '#' + summary.number + ' · ' + api.euro(summary.total_cents), 'table-info'));
            b.appendChild(el('span', (summary.ready ? 'KLAAR · ' : '') + minutesSince(summary.opened_at) + ' min', 'table-info'));
        } else {
            b.appendChild(el('span', 'vrij', 'table-info'));
        }
        return b;
    }

    function renderFloor() {
        var f = state.floor;
        var zones = $('[data-bind="zones"]');
        zones.textContent = '';
        if (state.zone === null && f.areas.length) { state.zone = f.areas[0].id; }
        f.areas.forEach(function (a) {
            var t = button(a.name, 'tab' + (a.id === state.zone ? ' active' : ''), function () { state.zone = a.id; renderFloor(); });
            zones.appendChild(t);
        });
        var grid = $('[data-bind="tables"]');
        grid.textContent = '';
        f.tables.filter(function (t) { return t.area_id === state.zone; }).forEach(function (t) {
            grid.appendChild(orderTile(t.name, t.order, function () { openTable(t); }));
        });
        if (!f.tables.length) { grid.appendChild(el('p', 'Nog geen tafels. Een beheerder voegt ze toe in Beheer → Zaalplan.', 'muted')); }
        var counter = $('[data-bind="counter-orders"]');
        counter.textContent = '';
        $('[data-bind="counter-title"]').hidden = f.counter_orders.length === 0;
        f.counter_orders.forEach(function (o) {
            counter.appendChild(orderTile(o.order_type === 'take_away' ? 'Meenemen' : 'Toog', o, function () { openExisting(o.uuid); }));
        });
    }

    // ---------------------------------------------------------------- bestellen

    function newOrderState(meta) {
        return { uuid: api.uuid(), meta: meta, view: null, draft: [], batch: null, warned: false };
    }

    function openTable(t) {
        if (t.order) { openExisting(t.order.uuid); return; }
        state.order = newOrderState({ order_type: 'table', table_id: t.id, tableName: t.name });
        showOrder();
    }

    function openNew(type) {
        state.order = newOrderState({ order_type: type });
        showOrder();
    }

    function openExisting(uuid) {
        api.get('/api/v1/pos/orders/' + uuid).then(function (view) {
            state.order = newOrderState({ order_type: view.order_type, table_id: view.table ? view.table.id : null });
            state.order.uuid = view.uuid;
            state.order.view = view;
            showOrder();
        }, fail);
    }

    function serviceMode() {
        if (state.order.view) { return state.order.view.service_mode; }
        return state.order.meta.order_type === 'take_away' ? 'take_away' : 'eat_in';
    }

    function showOrder() {
        api.message(msg, '');
        show('order');
        if (!state.category && state.catalog && state.catalog.categories.length) { state.category = state.catalog.categories[0].id; }
        renderMenu();
        renderTicket();
    }

    function renderMenu() {
        var cats = $('[data-bind="categories"]');
        cats.textContent = '';
        var products = $('[data-bind="products"]');
        products.textContent = '';
        if (!state.catalog || !state.catalog.products.length) {
            products.appendChild(el('p', 'De catalogus is leeg. Voeg producten toe in Beheer → Catalogus.', 'muted'));
            return;
        }
        state.catalog.categories.forEach(function (c) {
            cats.appendChild(button(c.name, 'tab' + (c.id === state.category ? ' active' : ''), function () { state.category = c.id; renderMenu(); }));
        });
        state.catalog.products.filter(function (p) { return p.category_id === state.category; }).forEach(function (p) {
            var available = p.variants.some(function (v) { return v.is_available; });
            var b = button(p.button_label, 'tile product-tile' + (available ? '' : ' tile-soldout'), function () { pickProduct(p); });
            b.disabled = !available;
            products.appendChild(b);
        });
    }

    function priceOf(variant) { return serviceMode() === 'take_away' ? variant.take_away_price_cents : variant.price_cents; }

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
        var groups = p.modifier_group_ids.map(groupById).filter(Boolean);
        if (!groups.length) { addDraft(p, v, []); return; }
        var inputs = [];
        openModal(p.name + (v.name ? ' · ' + v.name : ''), function (body) {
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
            addDraft(p, v, inputs.filter(function (x) { return x.input.checked; }).map(function (x) { return x.modifier; }));
            return true;
        }, 'Toevoegen');
    }

    function addDraft(p, v, modifiers) {
        var course = $('[data-bind="course"]').value;
        var keyStr = v.id + '|' + modifiers.map(function (m) { return m.id; }).sort().join(',') + '|' + course;
        var existing = state.order.draft.filter(function (d) { return d.key === keyStr && !d.note; })[0];
        if (existing) { existing.quantity++; }
        else {
            state.order.draft.push({
                key: keyStr, variant_id: v.id, quantity: 1, modifiers: modifiers, note: '', course: course ? parseInt(course, 10) : null,
                label: p.button_label + (v.name ? ' ' + v.name : ''),
                unit_cents: priceOf(v) + modifiers.reduce(function (s, m) { return s + m.price_delta_cents; }, 0)
            });
        }
        state.order.batch = null; // inhoud gewijzigd: nieuwe verzending
        renderTicket();
    }

    function renderTicket() {
        var o = state.order;
        var view = o.view;
        var where = o.meta.order_type === 'table' ? 'Tafel ' + (view && view.table ? view.table.name : o.meta.tableName) : (o.meta.order_type === 'take_away' ? 'Meenemen' : 'Toog');
        $('[data-bind="order-title"]').textContent = where + (view ? ' · #' + view.number : ' · nieuw');
        $('[data-bind="order-sub"]').textContent = serviceMode() === 'take_away' ? 'Meenemen (btw meenemen)' : 'Ter plaatse';
        $('[data-bind="order-actions"]').hidden = !view;
        $('[data-action="move"]').hidden = !view || view.order_type !== 'table';

        var sent = $('[data-bind="sent-lines"]');
        sent.textContent = '';
        var total = view ? view.total_cents : 0;
        if (view) {
            view.sends.forEach(function (s) {
                var head = el('li', (s.area || 'Zonder bereiding') + (s.course ? ' · gang ' + s.course : '') + ' · ' + ({ new: 'nieuw', in_progress: 'in bereiding', ready: 'KLAAR', served: 'opgediend' })[s.status], 'send-head status-' + s.status);
                if (s.status === 'ready') {
                    head.appendChild(button('Opgediend', 'btn btn-small', function () {
                        api.post('/api/v1/pos/sends/' + s.id + '/status', { status: 'served' }).then(function () { openExisting(view.uuid); }, fail);
                    }));
                }
                sent.appendChild(head);
                s.lines.forEach(function (l) {
                    var text = l.quantity + '× ' + l.product_name + (l.variant_name ? ' ' + l.variant_name : '')
                        + (l.modifiers.length ? ' (' + l.modifiers.map(function (m) { return m.name; }).join(', ') + ')' : '')
                        + (l.note ? ' — ' + l.note : '');
                    var li = el('li', null, 'ticket-line' + (l.voided_at ? ' voided' : ''));
                    li.appendChild(el('span', text));
                    li.appendChild(el('span', api.euro(l.line_total_cents), 'amount'));
                    if (!l.voided_at && view.status === 'open') {
                        li.appendChild(button('✕', 'btn btn-small btn-secondary', function () { voidLine(l); }));
                    }
                    sent.appendChild(li);
                });
            });
        }

        var draft = $('[data-bind="draft-lines"]');
        draft.textContent = '';
        $('[data-bind="draft-title"]').hidden = o.draft.length === 0;
        o.draft.forEach(function (d) {
            total += d.unit_cents * d.quantity;
            var li = el('li', null, 'ticket-line');
            li.appendChild(el('span', d.quantity + '× ' + d.label + (d.modifiers.length ? ' (' + d.modifiers.map(function (m) { return m.name; }).join(', ') + ')' : '')
                + (d.course ? ' · gang ' + d.course : '') + (d.note ? ' — ' + d.note : '')));
            li.appendChild(el('span', api.euro(d.unit_cents * d.quantity), 'amount'));
            li.appendChild(button('−', 'btn btn-small btn-secondary', function () {
                d.quantity--;
                if (d.quantity <= 0) { o.draft.splice(o.draft.indexOf(d), 1); }
                o.batch = null;
                renderTicket();
            }));
            li.appendChild(button('+', 'btn btn-small btn-secondary', function () { d.quantity++; o.batch = null; renderTicket(); }));
            li.appendChild(button('✎', 'btn btn-small btn-secondary', function () {
                var note = window.prompt('Opmerking voor de keuken (bv. "zonder ui"):', d.note || '');
                if (note !== null) { d.note = note.slice(0, 120); o.batch = null; renderTicket(); }
            }));
            draft.appendChild(li);
        });
        $('[data-bind="order-total"]').textContent = api.euro(total);
        $('[data-action="send"]').disabled = o.draft.length === 0;
    }

    function send() {
        var o = state.order;
        if (!o.draft.length) { return; }
        // Zelfde batch-UUID bij een nieuwe poging na een netwerkfout: de server maakt dan niets dubbel.
        o.batch = o.batch || api.uuid();
        var payload = {
            batch_uuid: o.batch,
            lines: o.draft.map(function (d) {
                return { variant_id: d.variant_id, quantity: d.quantity, modifier_ids: d.modifiers.map(function (m) { return m.id; }), note: d.note || null, course: d.course };
            })
        };
        if (!o.view) { payload.order = { order_type: o.meta.order_type, table_id: o.meta.table_id || null }; }
        $('[data-action="send"]').disabled = true;
        api.post('/api/v1/pos/orders/' + o.uuid + '/sends', payload).then(function (view) {
            ok('Verstuurd: bestelling #' + view.number + '.');
            showFloor();
        }, function (err) {
            $('[data-action="send"]').disabled = false;
            if (api.isTransient(err)) {
                api.message(msg, (err.status === 0 ? 'Geen verbinding.' : 'De server is even druk bezet.') + ' Tik zo opnieuw op Versturen (er wordt niets dubbel besteld).');
                return;
            }
            if (err.code === 'table_occupied') { o.batch = null; }
            fail(err);
        });
    }

    // ---------------------------------------------------------------- correcties

    /** Voert een annulering uit; vraagt zo nodig managergoedkeuring met PIN. */
    function withApproval(title, url, reason, done) {
        api.post(url, { reason: reason }).then(done, function (err) {
            if (err.code !== 'approval_required') { fail(err); return; }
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
                api.post(url, { reason: reason, approver_user_id: parseInt(who.value, 10), approver_pin: pin.value }).then(function (r) { closeModal(); done(r); }, function (e) {
                    pin.value = '';
                    modalError(api.errorText(e));
                });
                return false;
            }, 'Goedkeuren');
        });
    }

    function voidLine(line) {
        var reason = window.prompt('Reden van annuleren (' + line.quantity + '× ' + line.product_name + '):', 'Verkeerd getikt');
        if (!reason || reason.trim().length < 3) { return; }
        withApproval('Regel annuleren', '/api/v1/pos/lines/' + line.id + '/void', reason.trim(), function (view) {
            state.order.view = view;
            ok('Regel geannuleerd.');
            renderTicket();
        });
    }

    function cancelOrder() {
        var reason = window.prompt('Reden om de hele bestelling te annuleren:', '');
        if (!reason || reason.trim().length < 3) { return; }
        withApproval('Bestelling annuleren', '/api/v1/pos/orders/' + state.order.uuid + '/cancel', reason.trim(), function () {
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

    // ---------------------------------------------------------------- start

    function load() {
        return api.get('/api/v1/device').then(function (info) {
            state.info = info;
            $('[data-bind="device-name"]').textContent = info.device.name + ' · ' + info.location.name;
            if (info.device.type === 'kds') { window.location.href = api.base + '/kds'; return; }
            if (info.staff) { loggedIn(info.staff); } else { renderTiles(); }
        }, function (err) {
            if (err.code === 'device_not_paired') { show('unpaired'); return; }
            api.message(msg, api.errorText(err));
        });
    }

    $('[data-link="koppelen"]').setAttribute('href', api.base + '/koppelen');
    $('[data-action="lock"]').addEventListener('click', lock);
    $('[data-action="back"]').addEventListener('click', function () { api.message(msg, ''); renderTiles(); });
    $('[data-action="new-counter"]').addEventListener('click', function () { openNew('counter'); });
    $('[data-action="new-takeaway"]').addEventListener('click', function () { openNew('take_away'); });
    $('[data-action="send"]').addEventListener('click', send);
    $('[data-action="order-back"]').addEventListener('click', function () {
        if (state.order.draft.length && !window.confirm('Niet-verstuurde regels verwijderen?')) { return; }
        showFloor();
    });
    $('[data-action="move"]').addEventListener('click', moveOrder);
    $('[data-action="cancel-order"]').addEventListener('click', cancelOrder);
    $('[data-action="availability"]').addEventListener('click', function () { renderAvailability(); });
    $('[data-action="availability-close"]').addEventListener('click', function () { loadCatalog().then(showFloor); });
    $('[data-action="modal-cancel"]').addEventListener('click', closeModal);
    $('[data-action="modal-ok"]').addEventListener('click', function () {
        var keepOpen = modal.onOk ? modal.onOk() === false : false;
        if (!keepOpen) { closeModal(); }
    });
    ['pointerdown', 'keydown'].forEach(function (ev) { document.addEventListener(ev, resetLockTimer, { passive: true }); });
    document.addEventListener('keydown', function (ev) {
        if ($('[data-when="pin"]').hidden) { return; }
        if (/^[0-9]$/.test(ev.key)) { key(ev.key); }
        else if (ev.key === 'Backspace') { key('⌫'); }
        else if (ev.key === 'Enter') { key('OK'); }
    });

    buildPad();
    load();
})();
