/* HorecaPOS - kassa/tablet: PIN, tafeloverzicht, bestellen, versturen, afrekenen, lade en rapporten. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var state = {
        info: null, staff: null, selected: null, pin: '', lockTimer: null,
        catalog: null, catalogEtag: null, floor: null, floorEtag: null, zone: null, floorTimer: null, floorPauseUntil: 0,
        order: null, category: null, checkout: null, ticket: null, report: null,
        printers: null, printerTimer: null, ticketPrinted: false
    };

    // ---------------------------------------------------------------- algemeen

    function show(mode) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) {
            n.hidden = n.getAttribute('data-when') !== mode;
        });
        var staffMode = ['floor', 'order', 'availability', 'checkout', 'ticket', 'drawer', 'tickets', 'report'].indexOf(mode) !== -1;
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

    function closeModal() { $('[data-bind="modal"]').hidden = true; modal.onOk = null; modal.onCancel = null; }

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
        $('[data-action="drawer"]').hidden = !can('cash.drawer');
        $('[data-action="tickets"]').hidden = !can('payments.take');
        $('[data-action="report"]').hidden = !can('reports.view');
        api.message(msg, '');
        loadCatalog().then(showFloor);
        resetLockTimer();
        loadPrinters();
        clearInterval(state.printerTimer);
        state.printerTimer = setInterval(function () { if (state.staff) { loadPrinters(); } }, 20000);
    }

    function lock() {
        clearTimeout(state.lockTimer);
        clearInterval(state.printerTimer);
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
        $('[data-bind="pay-actions"]').hidden = !view || view.status !== 'open' || !can('payments.take') || o.draft.length > 0;
        $('[data-action="move"]').hidden = !view || view.order_type !== 'table';
        $('[data-action="merge"]').hidden = !view || view.status !== 'open' || !can('orders.create');

        var sent = $('[data-bind="sent-lines"]');
        sent.textContent = '';
        var total = view ? view.total_cents : 0;
        if (view) {
            view.sends.forEach(function (s) {
                var head = el('li', (s.area || 'Zonder bereiding') + (s.course ? ' · gang ' + s.course : '') + ' · ' + ({ new: 'nieuw', in_progress: 'in bereiding', ready: 'KLAAR', served: 'opgediend' })[s.status], 'send-head status-' + s.status);
                if (state.printers && state.printers.problems !== undefined && can('orders.create')) {
                    head.appendChild(button('🖨', 'btn btn-small btn-secondary', function () { reprintSend(s.id); }));
                }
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
                    li.appendChild(el('span', text + (l.paid_quantity ? ' · ' + l.paid_quantity + ' betaald' : '')));
                    li.appendChild(el('span', api.euro(l.line_total_cents), 'amount'));
                    if (!l.voided_at && view.status === 'open' && !l.paid_quantity) {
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
        $('[data-bind="order-total"]').textContent = api.euro(total) + (view && view.outstanding_cents !== view.total_cents ? ' · open ' + api.euro(view.outstanding_cents) : '');
        $('[data-action="send"]').disabled = o.draft.length === 0;
        var newCount = o.draft.reduce(function (s, d) { return s + d.quantity; }, 0);
        $('[data-bind="order-bar-total"]').textContent = api.euro(total) + (newCount ? ' · ' + newCount + ' nieuw' : '');
        $('[data-action="order-bar-send"]').disabled = o.draft.length === 0;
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
        $('[data-action="order-bar-send"]').disabled = true;
        api.post('/api/v1/pos/orders/' + o.uuid + '/sends', payload).then(function (view) {
            ok('Verstuurd: bestelling #' + view.number + '.');
            showFloor();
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
        var reason = window.prompt('Reden van annuleren (' + line.quantity + '× ' + line.product_name + '):', 'Verkeerd getikt');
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
        state.checkout = { orders: [view], lines: openLines(view), discount: null, reason: null, payments: [], uuid: null, split: null };
        if (!state.checkout.lines.length) { ok('Alles is al afgerekend.'); return; }
        renderCheckout();
        show('checkout');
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

    function sumRow(box, label, amount, cls) {
        var r = el('div', null, 'sum-row' + (cls ? ' ' + cls : ''));
        r.appendChild(el('span', label));
        r.appendChild(el('span', amount, 'amount'));
        box.appendChild(r);
    }

    function renderCheckout() {
        var c = state.checkout;
        var calc = computeCheckout();
        $('[data-bind="checkout-title"]').textContent = 'Afrekenen · ' + c.orders.map(function (o) { return o.table ? 'tafel ' + o.table.name : '#' + o.number; }).join(' + ');
        var box = $('[data-bind="checkout-lines"]');
        box.textContent = '';
        var locked = c.payments.length > 0; // na een eerste betaling ligt de selectie vast
        c.lines.forEach(function (x) {
            var row = el('div', null, 'pay-line' + (x.qty ? '' : ' unselected'));
            row.appendChild(el('span', lineLabel(x.line) + (x.order !== c.orders[0] ? ' · ' + (x.order.table ? 'tafel ' + x.order.table.name : '#' + x.order.number) : '') + (x.discount ? ' · korting ' + (x.discount.type === 'percent' ? x.discount.value + '%' : api.euro(x.discount.value)) : ''), 'grow'));
            var minus = button('−', 'btn btn-small btn-secondary', function () { if (x.qty > 0) { x.qty--; changed(); renderCheckout(); } });
            var plus = button('+', 'btn btn-small btn-secondary', function () { if (x.qty < x.max) { x.qty++; changed(); renderCheckout(); } });
            var pct = button('%', 'btn btn-small btn-secondary', function () { askDiscount('Korting op ' + lineLabel(x.line), x.discount, function (d) { x.discount = d; changed(); renderCheckout(); }); });
            [minus, plus, pct].forEach(function (b) { b.disabled = locked; });
            row.appendChild(minus);
            row.appendChild(el('span', x.qty + ' / ' + x.max, 'qty'));
            row.appendChild(plus);
            row.appendChild(pct);
            row.appendChild(el('span', api.euro(x.unit * x.qty), 'amount'));
            box.appendChild(row);
        });
        ['select-all', 'select-none', 'add-order', 'ticket-discount'].forEach(function (a) { $('[data-action="' + a + '"]').disabled = locked; });

        var sums = $('[data-bind="checkout-sums"]');
        sums.textContent = '';
        if (calc.discount) {
            sumRow(sums, 'Subtotaal', api.euro(calc.gross));
            sumRow(sums, 'Korting' + (c.discount ? ' (ticket ' + (c.discount.type === 'percent' ? c.discount.value + '%' : api.euro(c.discount.value)) + ')' : ''), '-' + api.euro(calc.discount));
        }
        sumRow(sums, 'Totaal', api.euro(calc.total), 'big');
        if (calc.paid) { sumRow(sums, 'Al betaald', api.euro(calc.paid)); }
        sumRow(sums, 'Nog te betalen', api.euro(Math.max(calc.remaining, 0)) + (calc.remaining > 0 ? ' (cash ' + api.euro(roundCash(calc.remaining)) + ')' : ''), 'big');

        var pays = $('[data-bind="checkout-payments"]');
        pays.textContent = '';
        $('[data-bind="payments-title"]').hidden = c.payments.length === 0;
        c.payments.forEach(function (p, i) {
            var row = el('div', null, 'pay-line');
            row.appendChild(el('span', receipt.methods[p.method] + (p.tip_cents ? ' + fooi ' + api.euro(p.tip_cents) : '') + (p.reference ? ' · ' + p.reference : ''), 'grow'));
            row.appendChild(el('span', api.euro(p.amount_cents), 'amount'));
            row.appendChild(button('✕', 'btn btn-small btn-secondary', function () { c.payments.splice(i, 1); changed(); renderCheckout(); }));
            pays.appendChild(row);
        });
        var nothing = calc.rows.length === 0;
        ['pay-cash', 'pay-card', 'pay-voucher', 'pay-other'].forEach(function (a) { $('[data-action="' + a + '"]').disabled = nothing || calc.remaining <= 0; });
        $('[data-action="confirm-pay"]').hidden = nothing || calc.remaining !== 0;
        $('[data-bind="split-hint"]').textContent = c.split ? c.split + ' personen · ' + api.euro(Math.ceil(calc.total / c.split)) + ' p.p.' : '';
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
        var others = (state.floor ? state.floor.tables.filter(function (t) { return t.order; }).map(function (t) { return { label: 'Tafel ' + t.name, uuid: t.order.uuid, total: t.order.total_cents }; })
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

    function addPayment(method) {
        var calc = computeCheckout();
        var c = state.checkout;
        if (method === 'cash') { payCash(calc.remaining); return; }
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
            }
            ref = document.createElement('input');
            ref.maxLength = 40;
            body.appendChild(labeled(method === 'voucher' ? 'Bonnummer (optioneel)' : 'Referentie (optioneel)', ref));
            setTimeout(function () { amount.focus(); amount.select(); }, 0);
        }, function () {
            var cents = parseEuro(amount.value);
            var tipCents = tip ? (parseEuro(tip.value) || 0) : 0;
            if (!cents || cents > calc.remaining) { modalError('Bedrag tussen € 0,01 en ' + api.euro(calc.remaining) + '. Fooi apart ingeven.'); return false; }
            c.payments.push({ method: method, amount_cents: cents, tip_cents: tipCents, reference: ref.value.trim() || null });
            changed();
            renderCheckout();
            if (cents === calc.remaining) { submitPayment(); }
            return true;
        }, 'Betaald');
    }

    function payCash(remaining) {
        var due = roundCash(remaining);
        var given;
        var info;
        openModal('Cash · te betalen ' + api.euro(due), function (body) {
            if (due !== remaining) { body.appendChild(el('p', 'Afgerond op 5 cent (' + api.euro(remaining) + ' → ' + api.euro(due) + ').', 'muted small')); }
            given = euroInput(due);
            info = el('p', '', 'sum-row big');
            var update = function () {
                var g = parseEuro(given.value);
                info.textContent = g === null ? 'Ongeldig bedrag' : (g >= due ? 'Terug: ' + api.euro(g - due) : 'Nog ' + api.euro(due - g));
            };
            given.addEventListener('input', update);
            body.appendChild(labeled('Gegeven', given));
            var quick = el('div', null, 'quick-cash');
            [due, 500, 1000, 2000, 5000, 10000].filter(function (v, i) { return i === 0 || v > due; }).forEach(function (v, i) {
                quick.appendChild(button(i === 0 ? 'Gepast' : api.euro(v), 'btn btn-small btn-secondary', function () { given.value = (v / 100).toFixed(2).replace('.', ','); update(); }));
            });
            body.appendChild(quick);
            body.appendChild(info);
            update();
            setTimeout(function () { given.focus(); given.select(); }, 0);
        }, function () {
            var g = parseEuro(given.value);
            if (g === null || g < due) { modalError('Gegeven bedrag is te laag.'); return false; }
            state.checkout.payments.push({ method: 'cash', amount_cents: due, tendered_cents: g, tip_cents: 0, cash: true });
            changed();
            submitPayment();
            return true;
        }, 'Afrekenen');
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
                return p.method === 'cash' ? { method: 'cash', tendered_cents: p.tendered_cents } : { method: p.method, amount_cents: p.amount_cents, tip_cents: p.tip_cents || 0, reference: p.reference };
            })
        };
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
        withApproval('Korting', '/api/v1/pos/tickets', payload, function (ticket) {
            $('[data-action="confirm-pay"]').disabled = false;
            state.checkout = null;
            showTicket(ticket, true);
        }, function (err) {
            $('[data-action="confirm-pay"]').disabled = false;
            c.payments = c.payments.filter(function (p) { return !p.cash; }); // cash opnieuw ingeven
            renderCheckout();
            if (api.isTransient(err)) {
                api.message(msg, (err.status === 0 ? 'Geen verbinding.' : 'De server is even druk bezet.') + ' Probeer opnieuw: er wordt niets dubbel afgerekend.');
                return;
            }
            if (err.code === 'approval_cancelled') { return; }
            if (err.code === 'already_paid' || err.code === 'order_closed') { c.uuid = null; }
            fail(err);
        });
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

    function showTicket(t, fresh) {
        state.ticket = t;
        $('[data-bind="ticket-heading"]').textContent = (t.type === 'proforma' ? 'Rekening (pro forma)' : t.type === 'refund' ? 'Creditticket' : 'Ticket') + ' #' + t.number;
        var wrap = $('[data-bind="ticket-receipt"]');
        wrap.textContent = '';
        wrap.appendChild(receipt.ticket(t));
        state.ticketPrinted = !!(t.print && t.print.printed);
        $('[data-action="ticket-print"]').textContent = state.ticketPrinted ? 'Kopie afdrukken' : 'Afdrukken';
        var refundable = t.type === 'sale' && t.lines.some(function (l) { return l.refunded_quantity < l.quantity; });
        $('[data-action="ticket-refund"]').hidden = !refundable;
        if (fresh) {
            var change = t.payments.filter(function (p) { return p.method === 'cash'; })[0];
            ok('Afgerekend: ticket #' + t.number + (change && change.change_cents ? ' · terug ' + api.euro(change.change_cents) : '') + '.'
                + (t.print && t.print.printed ? ' Ticket wordt afgedrukt.' : '') + (t.print && t.print.drawer ? ' Lade gaat open.' : ''));
        }
        show('ticket');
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
            ['cash', 'card', 'voucher', 'other'].forEach(function (m) { var o = el('option', receipt.methods[m]); o.value = m; method.appendChild(o); });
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
            var payload = { ticket_uuid: api.uuid(), lines: lines, method: method.value, reason: reason.value.trim() };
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
        openModal(title, function (body) {
            if (type !== 'no_sale') { amount = euroInput(0); body.appendChild(labeled('Bedrag', amount)); }
            reason = document.createElement('input');
            reason.maxLength = 120;
            body.appendChild(labeled('Reden', reason));
        }, function () {
            var cents = amount ? parseEuro(amount.value) : 0;
            if (amount && !cents) { modalError('Ongeldig bedrag.'); return false; }
            if (reason.value.trim().length < 3) { modalError('Geef een reden.'); return false; }
            api.post('/api/v1/pos/cash/movements', { type: type, amount_cents: cents, reason: reason.value.trim() }).then(function (r) {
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
    }

    function loadX() { api.get('/api/v1/pos/reports/x').then(showReport, fail); }

    function closeDay() {
        if (!window.confirm('Bedrijfsdag ' + state.report.business_date + ' afsluiten met een Z-rapport? Daarna kan er vandaag niet meer afgerekend worden.')) { return; }
        api.post('/api/v1/pos/reports/z').then(function (z) { ok('Dag afgesloten: Z-rapport #' + z.number + '.'); showReport(z); }, fail);
    }

    // ---------------------------------------------------------------- tafels samenvoegen (zonder afrekenen)

    function where(o) { return o.table ? 'tafel ' + o.table.name : (o.order_type === 'take_away' ? 'meenemen' : 'toog') + ' #' + o.number; }

    function mergeOrder() {
        var view = state.order.view;
        api.get('/api/v1/pos/floor').then(function (floor) {
            state.floor = floor;
            var others = floor.tables.filter(function (t) { return t.order && t.order.uuid !== view.uuid; })
                .map(function (t) { return { label: 'Tafel ' + t.name, uuid: t.order.uuid, total: t.order.total_cents, type: 'table' }; })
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
    $('[data-action="order-bar-send"]').addEventListener('click', send);
    $('[data-action="order-bar-view"]').addEventListener('click', function () { $('.order-ticket').scrollIntoView({ behavior: 'smooth', block: 'start' }); });
    $('[data-action="order-back"]').addEventListener('click', function () {
        if (state.order.draft.length && !window.confirm('Niet-verstuurde regels verwijderen?')) { return; }
        showFloor();
    });
    $('[data-action="move"]').addEventListener('click', moveOrder);
    $('[data-action="merge"]').addEventListener('click', mergeOrder);
    $('[data-action="cancel-order"]').addEventListener('click', cancelOrder);
    $('[data-action="availability"]').addEventListener('click', function () { renderAvailability(); });
    $('[data-action="availability-close"]').addEventListener('click', function () { loadCatalog().then(showFloor); });
    $('[data-action="modal-cancel"]').addEventListener('click', function () { var c = modal.onCancel; closeModal(); if (c) { c(); } });
    $('[data-action="checkout"]').addEventListener('click', startCheckout);
    $('[data-action="proforma"]').addEventListener('click', proforma);
    $('[data-action="select-all"]').addEventListener('click', function () { state.checkout.lines.forEach(function (x) { x.qty = x.max; }); changed(); renderCheckout(); });
    $('[data-action="select-none"]').addEventListener('click', function () { state.checkout.lines.forEach(function (x) { x.qty = 0; }); changed(); renderCheckout(); });
    $('[data-action="add-order"]').addEventListener('click', addOrderToCheckout);
    $('[data-action="ticket-discount"]').addEventListener('click', function () {
        askDiscount('Korting op het hele ticket', state.checkout.discount, function (d) { state.checkout.discount = d; changed(); renderCheckout(); });
    });
    ['cash', 'card', 'voucher', 'other'].forEach(function (m) { $('[data-action="pay-' + m + '"]').addEventListener('click', function () { addPayment(m); }); });
    $('[data-action="split-even"]').addEventListener('click', splitEven);
    $('[data-action="confirm-pay"]').addEventListener('click', submitPayment);
    $('[data-action="checkout-back"]').addEventListener('click', function () {
        if (state.checkout.payments.length && !window.confirm('Ingegeven betalingen vergeten? (Er is nog niets afgerekend.)')) { return; }
        state.checkout = null;
        openExisting(state.order.view.uuid);
    });
    $('[data-action="ticket-print"]').addEventListener('click', printTicket);
    $('[data-action="ticket-refund"]').addEventListener('click', refundTicket);
    $('[data-action="ticket-done"]').addEventListener('click', showFloor);
    $('[data-action="drawer"]').addEventListener('click', showDrawer);
    $('[data-action="drawer-back"]').addEventListener('click', showFloor);
    $('[data-action="tickets"]').addEventListener('click', showTickets);
    $('[data-action="tickets-back"]').addEventListener('click', showFloor);
    $('[data-form="ticket-search"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        var n = parseInt(ev.target.elements.number.value, 10);
        if (!n) { showTickets(); return; }
        api.get('/api/v1/pos/tickets?type=sale&number=' + n).then(function (d) {
            if (d.tickets.length) { showTicket(d.tickets[0], false); } else { api.message(msg, 'Ticket #' + n + ' niet gevonden.'); }
        }, fail);
    });
    $('[data-action="report"]').addEventListener('click', loadX);
    $('[data-action="report-print"]').addEventListener('click', printReport);
    $('[data-action="close-day"]').addEventListener('click', closeDay);
    $('[data-action="report-back"]').addEventListener('click', showFloor);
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
