/* HorecaPOS - back-office: hardware (Sprint 16). Advies op maat, catalogus, kopen, huren, mijn bestellingen. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, data: null };
    var CAT = {
        tablet: 'Tablets', phone: 'Gsm\'s (aan tafel)', stand: 'Standaards', printer: 'Bonprinters', kitchen_printer: 'Keukenprinters',
        mobile_printer: 'Mobiele printers', kitchen_screen: 'Keukenschermen', bridge: 'Print-bridge', drawer: 'Kassalades',
        terminal: 'Betaalterminals', scanner: 'QR-scanners', internet: 'Internet', accessory: 'Toebehoren'
    };
    var LABEL = { tested: 'Getest', compatible: 'Compatibel', unsupported: 'Niet ondersteund' };
    var ORDER = { ordered: 'Wacht op betaling', paid: 'Betaald, wordt klaargemaakt', shipped: 'Verzonden', delivered: 'Geleverd', cancelled: 'Geannuleerd' };
    var RENTAL = { reserved: 'Wacht op betaling', paid: 'Bevestigd', out: 'Bij jullie', returned: 'Terug, wordt nagekeken', closed: 'Afgesloten', cancelled: 'Geannuleerd' };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(text) { api.message(state.msg, text, true); }

    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function input(type, value, attrs) {
        var i = document.createElement('input');
        i.type = type;
        if (value !== undefined && value !== null) { i.value = value; }
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }

    function labeled(text, field) { var l = el('label', text); l.appendChild(field); return l; }

    function day(iso) {
        var p = String(iso).slice(0, 10).split('-');
        return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso;
    }

    function load() {
        return api.get('/api/v1/hardware').then(function (d) { state.data = d; render(); }, fail);
    }

    function render() {
        var d = state.data;
        var body = $('[data-hardware-body]');
        body.textContent = '';

        // ---- advies op maat
        body.appendChild(el('h3', 'Advies voor jullie', 'small-title'));
        if (!d.advice.length) {
            body.appendChild(el('p', 'Alles wat we kunnen nagaan, is in orde. 👍', 'muted'));
        }
        var adv = el('div', null, 'hw-advice');
        d.advice.forEach(function (a) {
            var card = el('div', null, 'hw-advice-card');
            card.setAttribute('data-advice', a.code);
            card.appendChild(el('strong', a.title));
            card.appendChild(el('p', a.text));
            if (a.categories.length) {
                card.appendChild(button('Bekijk toestellen', 'btn-secondary', function () {
                    var target = $('[data-hw-cat="' + a.categories[0] + '"]') || $('[data-hw-cat]');
                    if (target) { target.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
                }));
            }
            adv.appendChild(card);
        });
        body.appendChild(adv);

        // ---- mijn bestellingen en huur
        if (d.orders.length || d.rentals.length) { body.appendChild(mine(d)); }

        // ---- kopen en huren
        var sale = d.bundles.filter(function (b) { return b.kind === 'sale'; });
        var rental = d.bundles.filter(function (b) { return b.kind === 'rental'; });
        if (sale.length) { body.appendChild(buy(sale, d.can_order)); }
        if (rental.length) { body.appendChild(rent(rental, d.can_order)); }

        // ---- catalogus (A)
        body.appendChild(el('h3', 'Aangeraden toestellen', 'small-title'));
        var groups = {};
        d.products.forEach(function (p) { (groups[p.category] = groups[p.category] || []).push(p); });
        Object.keys(CAT).forEach(function (cat) {
            if (!groups[cat]) { return; }
            var h = el('h4', CAT[cat]);
            h.setAttribute('data-hw-cat', cat);
            body.appendChild(h);
            var grid = el('div', null, 'hw-grid');
            groups[cat].forEach(function (p) {
                var card = el('article', null, 'hw-card hw-' + p.label);
                if (p.image) { var img = document.createElement('img'); img.src = api.base + p.image; img.alt = ''; img.loading = 'lazy'; card.appendChild(img); }
                card.appendChild(el('strong', p.name));
                var badges = el('p', null, 'hw-badges');
                badges.appendChild(el('span', LABEL[p.label] + (p.label === 'tested' && p.tested_on ? ' · ' + day(p.tested_on) : ''), 'badge hw-badge-' + p.label));
                if (p.direct_print) { badges.appendChild(el('span', 'Zonder pc', 'badge hw-badge-direct')); }
                card.appendChild(badges);
                if (p.text) { card.appendChild(el('p', p.text, 'small')); }
                if (p.link_url && p.label !== 'unsupported') {
                    var a = el('a', p.link_shop ? 'Bekijk bij ' + p.link_shop : 'Bekijk');
                    a.href = p.link_url;
                    a.rel = 'sponsored noopener';
                    a.target = '_blank';
                    card.appendChild(a);
                }
                grid.appendChild(card);
            });
            body.appendChild(grid);
        });
        if (d.products.some(function (p) { return p.link_url; })) {
            body.appendChild(el('p', 'Sommige links zijn partnerlinks: koop je via zo\'n link, dan krijgen wij een kleine vergoeding. Jij betaalt niets extra, en het verandert niets aan ons advies.', 'muted small'));
        }
        if (!d.products.length) { body.appendChild(el('p', 'De catalogus wordt nog aangevuld.', 'muted')); }
    }

    function mine(d) {
        var box = el('div');
        box.appendChild(el('h3', 'Mijn bestellingen en huur', 'small-title'));
        var wrap = el('div', null, 'table-wrap');
        var table = el('table', null, 'table');
        var head = el('tr');
        ['Wat', 'Wanneer', 'Bedrag', 'Status', ''].forEach(function (h) { head.appendChild(el('th', h)); });
        table.appendChild(el('thead')).appendChild(head);
        var tb = el('tbody');
        d.orders.forEach(function (o) {
            var tr = el('tr');
            tr.appendChild(el('td', 'Bestelling ' + o.id + ': ' + o.lines.map(function (l) { return l.quantity + ' × ' + l.name; }).join(', ')));
            tr.appendChild(el('td', day(o.created_at)));
            tr.appendChild(el('td', api.euro(o.total_cents)));
            tr.appendChild(el('td', (ORDER[o.status] || o.status) + (o.tracking ? ' · volgnummer ' + o.tracking : '')));
            var act = el('td');
            if (d.can_order && (o.status === 'ordered' || o.status === 'paid')) {
                act.appendChild(button('Annuleren', 'btn-secondary', function () {
                    if (!window.confirm(o.status === 'paid' ? 'Bestelling annuleren? Je krijgt het volledige bedrag terug.' : 'Bestelling annuleren?')) { return; }
                    api.post('/api/v1/hardware/orders/' + o.id + '/cancel').then(function () { ok('Bestelling geannuleerd.'); return load(); }, fail);
                }));
            }
            tr.appendChild(act);
            tb.appendChild(tr);
        });
        d.rentals.forEach(function (r) {
            var tr = el('tr');
            tr.appendChild(el('td', 'Huur ' + r.bundle));
            tr.appendChild(el('td', 'do ' + day(r.starts_on) + ' – ma ' + day(r.ends_on)));
            tr.appendChild(el('td', api.euro(r.price_cents + r.shipping_cents) + ' + ' + api.euro(r.deposit_cents) + ' borg'
                + (r.deposit_refunded_cents !== null ? ' (terug: ' + api.euro(r.deposit_refunded_cents) + ')' : '')));
            tr.appendChild(el('td', (RENTAL[r.status] || r.status) + (r.damage_note ? ' · schade: ' + r.damage_note : '')));
            var act = el('td');
            if (d.can_order && (r.status === 'reserved' || r.status === 'paid')) {
                act.appendChild(button('Annuleren', 'btn-secondary', function () {
                    if (!window.confirm('Huur annuleren? Kosteloos tot een week voor de start.')) { return; }
                    api.post('/api/v1/hardware/rentals/' + r.id + '/cancel').then(function () { ok('Huur geannuleerd.'); return load(); }, fail);
                }));
            }
            tr.appendChild(act);
            tb.appendChild(tr);
        });
        table.appendChild(tb);
        wrap.appendChild(table);
        box.appendChild(wrap);
        return box;
    }

    /** Levering: afhalen of verzenden (adres), telefoon. */
    function delivery(f, canShip, canPickup) {
        var how = document.createElement('select');
        if (canPickup) { var o1 = el('option', 'Afhalen'); o1.value = 'pickup'; how.appendChild(o1); }
        if (canShip) { var o2 = el('option', 'Verzenden'); o2.value = 'ship'; how.appendChild(o2); }
        var address = document.createElement('textarea');
        address.rows = 2;
        address.maxLength = 400;
        address.placeholder = 'Straat en nummer, postcode en gemeente';
        var addressLabel = labeled('Leveradres', address);
        var phone = input('tel', '', { maxlength: '30', autocomplete: 'tel' });
        var sync = function () { addressLabel.hidden = how.value !== 'ship'; address.required = how.value === 'ship'; };
        how.addEventListener('change', sync);
        f.appendChild(labeled('Levering', how));
        f.appendChild(addressLabel);
        f.appendChild(labeled('Telefoon (voor de levering)', phone));
        sync();
        return { how: how, address: address, phone: phone };
    }

    function buy(bundles, canOrder) {
        var box = el('div');
        box.appendChild(el('h3', 'Kopen', 'small-title'));
        var f = el('form', null, 'form grid-form panel');
        var qty = {};
        bundles.forEach(function (b) {
            var q = input('number', '0', { min: '0', max: '20', step: '1' });
            q.setAttribute('data-bundle', String(b.id));
            qty[b.id] = q;
            var l = labeled(b.name + ' · ' + api.euro(b.price_cents) + ' (' + b.items.map(function (i) { return i.quantity + ' × ' + i.name; }).join(', ') + ')', q);
            f.appendChild(l);
        });
        var dl = delivery(f, bundles.some(function (b) { return b.can_ship; }), bundles.some(function (b) { return b.can_pickup; }));
        var bar = el('div', null, 'toolbar');
        var go = el('button', 'Bestellen en betalen', 'btn');
        go.type = 'submit';
        go.disabled = !canOrder;
        bar.appendChild(go);
        f.appendChild(bar);
        if (!canOrder) { f.appendChild(el('p', 'Alleen de eigenaar kan bestellen.', 'muted small')); }
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var lines = bundles.map(function (b) { return { bundle_id: b.id, quantity: parseInt(qty[b.id].value, 10) || 0 }; }).filter(function (l) { return l.quantity > 0; });
            if (!lines.length) { api.message(state.msg, 'Kies minstens één pakket.'); return; }
            api.post('/api/v1/hardware/orders', { lines: lines, delivery: dl.how.value, address: dl.address.value.trim() || null, phone: dl.phone.value.trim() || null })
                .then(function (r) { window.location.href = r.checkout_url; }, fail);
        });
        box.appendChild(f);
        return box;
    }

    function rent(bundles, canOrder) {
        var box = el('div');
        box.appendChild(el('h3', 'Huren voor een evenement', 'small-title'));
        box.appendChild(el('p', 'Altijd van donderdag tot maandag. De borg krijg je terug nadat alles terug is en nagekeken. Printers zetten we vooraf klaar in je kassa; tablets koppel je zelf.', 'muted small'));
        var f = el('form', null, 'form grid-form panel');
        var which = document.createElement('select');
        bundles.forEach(function (b) {
            var o = el('option', b.name + ' · ' + api.euro(b.price_cents) + ' + ' + api.euro(b.deposit_cents) + ' borg');
            o.value = String(b.id);
            which.appendChild(o);
        });
        var period = document.createElement('select');
        period.required = true;
        var contents = el('p', '', 'muted small');
        f.appendChild(labeled('Pakket', which));
        f.appendChild(contents);
        f.appendChild(labeled('Weekend', period));
        var current = function () { return bundles.filter(function (b) { return String(b.id) === which.value; })[0]; };
        var dl = null;
        var dlBox = el('div');
        f.appendChild(dlBox);
        var refresh = function () {
            var b = current();
            contents.textContent = 'Inhoud: ' + b.items.map(function (i) { return i.quantity + ' × ' + i.name; }).join(', ') + (b.can_ship && b.shipping_cents ? ' · verzending ' + api.euro(b.shipping_cents) : '');
            dlBox.textContent = '';
            dl = delivery(dlBox, b.can_ship, b.can_pickup);
            period.textContent = '';
            api.get('/api/v1/hardware/periods?bundle_id=' + b.id).then(function (r) {
                r.periods.forEach(function (p) {
                    var o = el('option', 'do ' + day(p.starts_on) + ' – ma ' + day(p.ends_on) + (p.available ? '' : ' (volzet)'));
                    o.value = p.starts_on;
                    o.disabled = !p.available;
                    period.appendChild(o);
                });
                var first = r.periods.filter(function (p) { return p.available; })[0];
                period.value = first ? first.starts_on : '';
            }, fail);
        };
        which.addEventListener('change', refresh);
        refresh();
        var bar = el('div', null, 'toolbar');
        var go = el('button', 'Reserveren en betalen', 'btn');
        go.type = 'submit';
        go.disabled = !canOrder;
        bar.appendChild(go);
        f.appendChild(bar);
        if (!canOrder) { f.appendChild(el('p', 'Alleen de eigenaar kan huren.', 'muted small')); }
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (!period.value) { api.message(state.msg, 'Kies een weekend.'); return; }
            api.post('/api/v1/hardware/rentals', { bundle_id: parseInt(which.value, 10), starts_on: period.value, delivery: dl.how.value,
                address: dl.address.value.trim() || null, phone: dl.phone.value.trim() || null })
                .then(function (r) { window.location.href = r.checkout_url; }, fail);
        });
        box.appendChild(f);
        return box;
    }

    window.HorecaHardware = {
        open: function (me, msg) {
            state.msg = msg;
            if (new URLSearchParams(window.location.search).get('hardware') === 'terug') {
                ok('Bedankt! Zodra Mollie de betaling bevestigt, zie je de status hieronder (en krijg je een e-mail).');
                if (window.history && window.history.replaceState) { window.history.replaceState(null, '', api.base + '/beheer'); }
            }
            load();
        }
    };
})();
