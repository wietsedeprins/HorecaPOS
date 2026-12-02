/* HorecaPOS - platformbeheer: hardware (Sprint 16). Aanvragen, bestellingen, verhuur, catalogus, pakketten, voorraad. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, d: null };
    var CATS = ['tablet', 'phone', 'stand', 'printer', 'kitchen_printer', 'mobile_printer', 'kitchen_screen', 'bridge', 'drawer', 'terminal', 'scanner', 'internet', 'accessory'];
    var KIND = { order: 'kopen', rental: 'huren', advice: 'advies' };
    var ORDER = { ordered: 'wacht op betaling', paid: 'BETAALD: klaarmaken', shipped: 'verzonden', delivered: 'geleverd', cancelled: 'geannuleerd' };
    var RENTAL = { reserved: 'wacht op betaling', paid: 'BETAALD: klaarmaken', out: 'bij de klant', returned: 'terug: nakijken', closed: 'afgesloten', cancelled: 'geannuleerd' };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(text) { api.message(state.msg, text, true); }
    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }
    function table(head, rows) {
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table');
        var tr = el('tr');
        head.forEach(function (h) { tr.appendChild(el('th', h)); });
        t.appendChild(el('thead')).appendChild(tr);
        var tb = el('tbody');
        rows.forEach(function (r) {
            var row = el('tr');
            r.forEach(function (c) { var td = el('td'); if (c instanceof Node) { td.appendChild(c); } else { td.textContent = c === null || c === undefined ? '' : String(c); } row.appendChild(td); });
            tb.appendChild(row);
        });
        t.appendChild(tb);
        wrap.appendChild(t);
        return wrap;
    }
    function actions() { return el('span', null, 'actions'); }
    function day(iso) { var p = String(iso || '').slice(0, 10).split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : '—'; }
    function cents(text) { var v = parseFloat(String(text).replace(',', '.')); return isNaN(v) ? 0 : Math.round(v * 100); }
    function eurInput(c) { return (c / 100).toFixed(2).replace('.', ','); }

    /** Klein formulier uit een lijst velden: [naam, label, soort, waarde, opties]. */
    function form(fields, onSubmit, submitText) {
        var f = el('form', null, 'form grid-form panel');
        var inputs = {};
        fields.forEach(function (fd) {
            var name = fd[0], label = fd[1], type = fd[2], value = fd[3], opts = fd[4];
            var input;
            if (type === 'select') {
                input = document.createElement('select');
                opts.forEach(function (o) { var op = el('option', o[1]); op.value = String(o[0]); input.appendChild(op); });
                input.value = value === null || value === undefined ? '' : String(value);
            } else if (type === 'textarea') {
                input = document.createElement('textarea');
                input.rows = 2;
                input.value = value || '';
            } else if (type === 'checkbox') {
                input = document.createElement('input');
                input.type = 'checkbox';
                input.checked = !!value;
            } else {
                input = document.createElement('input');
                input.type = type;
                input.value = value === null || value === undefined ? '' : value;
            }
            inputs[name] = input;
            var l = el('label', label + ' ', type === 'checkbox' ? 'inline' : null);
            if (type === 'checkbox') { l.insertBefore(input, l.firstChild); } else { l.appendChild(input); }
            f.appendChild(l);
        });
        var bar = el('div', null, 'toolbar');
        var save = el('button', submitText || 'Bewaren', 'btn');
        save.type = 'submit';
        bar.appendChild(save);
        bar.appendChild(button('Annuleren', 'btn-secondary', function () { f.remove(); }));
        f.appendChild(bar);
        f.addEventListener('submit', function (ev) { ev.preventDefault(); onSubmit(inputs, f); });
        return f;
    }

    function load() {
        return api.get('/api/v1/platform/hardware').then(function (d) { state.d = d; render(); }, fail);
    }

    function after(text) { return function (d) { ok(text); Object.keys(d).forEach(function (k) { state.d[k] = d[k]; }); render(); }; }

    function render() {
        var d = state.d;
        var box = $('[data-bind="hardware"]');
        box.textContent = '';
        box.appendChild(el('p', 'Kopen staat ' + (d.sales ? 'AAN' : 'uit') + ', huren staat ' + (d.rental ? 'AAN' : 'uit')
            + ' (HARDWARE_SALES_ENABLED / HARDWARE_RENTAL_ENABLED in .env). Aanraden en aanvragen via de website staan altijd aan.', 'muted small'));

        // ---- aanvragen
        box.appendChild(el('h4', 'Aanvragen via de website'));
        var open = d.requests.filter(function (r) { return !r.handled_at; });
        box.appendChild(open.length ? table(['Datum', 'Wat', 'Pakket', 'Naam', 'E-mail', 'Vereniging', 'Telefoon', 'Gewenst', 'Bericht', ''], open.map(function (r) {
            var mail = el('a', r.email);
            mail.href = 'mailto:' + r.email;
            var a = actions();
            a.appendChild(button('Behandeld', 'btn-secondary', function () { api.post('/api/v1/platform/hardware/requests/' + r.id + '/handled').then(after('Aanvraag behandeld.'), fail); }));
            return [day(r.created_at), KIND[r.kind] + ' (' + r.lang + ')', r.bundle || '—', r.name, mail, r.organization || '', r.phone || '', r.wanted_date ? day(r.wanted_date) : '', r.message || '', a];
        })) : el('p', 'Geen open aanvragen.', 'muted small'));

        // ---- bestellingen
        box.appendChild(el('h4', 'Bestellingen'));
        box.appendChild(d.orders.length ? table(['#', 'Vereniging', 'Inhoud', 'Totaal', 'Levering', 'Status', ''], d.orders.map(function (o) {
            var a = actions();
            if (o.status === 'paid') {
                a.appendChild(button(o.delivery === 'ship' ? 'Verzonden' : 'Klaar om af te halen', '', function () {
                    var t = o.delivery === 'ship' ? window.prompt('Volgnummer (mag leeg):', '') : '';
                    if (t === null) { return; }
                    api.post('/api/v1/platform/hardware/orders/' + o.id + '/ship', { tracking: t }).then(after('Klant verwittigd.'), fail);
                }));
            }
            if (o.status === 'shipped') { a.appendChild(button('Geleverd', 'btn-secondary', function () { api.post('/api/v1/platform/hardware/orders/' + o.id + '/deliver').then(after('Geleverd.'), fail); })); }
            if (o.status === 'ordered' || o.status === 'paid') {
                a.appendChild(button('Annuleren', 'btn-danger', function () {
                    if (window.confirm('Bestelling ' + o.id + ' annuleren?' + (o.status === 'paid' ? ' Het volledige bedrag wordt teruggestort en er komt een creditnota.' : ''))) {
                        api.post('/api/v1/platform/hardware/orders/' + o.id + '/cancel').then(after('Geannuleerd.'), fail);
                    }
                }));
            }
            return [o.id, o.organization, o.lines.map(function (l) { return l.quantity + ' × ' + l.name; }).join(', '), api.euro(o.total_cents),
                o.delivery === 'ship' ? 'verzenden: ' + (o.address || '') + (o.phone ? ' · ' + o.phone : '') : 'afhalen' + (o.phone ? ' · ' + o.phone : ''),
                (ORDER[o.status] || o.status) + (o.tracking ? ' · ' + o.tracking : ''), a];
        })) : el('p', 'Nog geen bestellingen.', 'muted small'));

        // ---- verhuur
        box.appendChild(el('h4', 'Verhuur (donderdag – maandag)'));
        var sdp = el('div');
        sdp.setAttribute('data-hw-sdp', '');
        box.appendChild(sdp);
        box.appendChild(d.rentals.length ? table(['#', 'Vereniging', 'Pakket', 'Periode', 'Stuks', 'Levering', 'Bedrag', 'Status', ''], d.rentals.map(function (r) {
            var a = actions();
            if (r.status === 'paid') {
                a.appendChild(button('Meegegeven', '', function () {
                    if (!window.confirm('Alles klaar en meegegeven/verzonden? De printers zonder pc worden nu klaargezet bij ' + r.organization + '.')) { return; }
                    api.post('/api/v1/platform/hardware/rentals/' + r.id + '/out').then(function (res) {
                        after('Meegegeven; de klant is verwittigd.')(res);
                        showUrls($('[data-hw-sdp]'), r, res.printers); // na het hertekenen opnieuw opzoeken
                    }, fail);
                }));
            }
            if (r.status === 'out') { a.appendChild(button('Terug ontvangen', '', function () { checklist(sdp, r); })); }
            if (r.status === 'returned') {
                a.appendChild(button('Afsluiten', '', function () {
                    var dmg = window.prompt('Schade in euro (0 = geen; hoogstens de borg van ' + api.euro(r.deposit_cents) + '):', '0');
                    if (dmg === null) { return; }
                    var c = cents(dmg);
                    var note = c > 0 ? window.prompt('Beschrijf de schade (komt op de factuur):', '') : null;
                    if (c > 0 && !note) { return; }
                    api.post('/api/v1/platform/hardware/rentals/' + r.id + '/close', { damage_cents: c, damage_note: note }).then(after('Afgesloten; borg wordt teruggestort.'), fail);
                }));
            }
            if (r.status === 'reserved' || r.status === 'paid') {
                a.appendChild(button('Annuleren', 'btn-danger', function () {
                    if (window.confirm('Huur ' + r.id + ' annuleren?' + (r.status === 'paid' ? ' Alles wordt teruggestort en er komt een creditnota.' : ''))) {
                        api.post('/api/v1/platform/hardware/rentals/' + r.id + '/cancel').then(after('Geannuleerd.'), fail);
                    }
                }));
            }
            return [r.id, r.organization, r.bundle, 'do ' + day(r.starts_on) + ' – ma ' + day(r.ends_on), r.units.map(function (u) { return u.product + ' ' + u.serial; }).join(', '),
                r.delivery === 'ship' ? 'verzenden: ' + (r.address || '') + (r.phone ? ' · ' + r.phone : '') : 'afhalen' + (r.phone ? ' · ' + r.phone : ''),
                api.euro(r.price_cents + r.shipping_cents) + ' + ' + api.euro(r.deposit_cents) + ' borg' + (r.damage_cents ? ' · schade ' + api.euro(r.damage_cents) : ''),
                RENTAL[r.status] || r.status, a];
        })) : el('p', 'Nog geen verhuur.', 'muted small'));

        // ---- catalogus
        box.appendChild(el('h4', 'Catalogus'));
        var pForm = el('div');
        box.appendChild(table(['Volgorde', 'Soort', 'Naam', 'Label', 'Zonder pc', 'Link', 'Foto', 'Actief', ''], d.products.map(function (p) {
            var a = actions();
            a.appendChild(button('Wijzigen', 'btn-secondary', function () { productForm(pForm, p); }));
            var file = document.createElement('input');
            file.type = 'file';
            file.accept = 'image/jpeg,image/png,image/webp';
            file.hidden = true;
            file.addEventListener('change', function () {
                var f = file.files[0];
                if (!f) { return; }
                if (f.size > 500 * 1024) { api.message(state.msg, 'Foto te groot (max. 500 kB).'); return; }
                var reader = new FileReader();
                reader.onload = function () { api.put('/api/v1/platform/hardware/products/' + p.id + '/image', { image: reader.result }).then(after('Foto bewaard.'), fail); };
                reader.readAsDataURL(f);
            });
            a.appendChild(file);
            a.appendChild(button('Foto', 'btn-secondary', function () { file.click(); }));
            if (p.has_image) { a.appendChild(button('Foto weg', 'btn-secondary', function () { api.put('/api/v1/platform/hardware/products/' + p.id + '/image', { image: null }).then(after('Foto verwijderd.'), fail); })); }
            return [p.sort_order, p.category, p.name, p.label + (p.tested_on ? ' (' + day(p.tested_on) + ')' : ''), p.direct_print ? 'ja' : '', p.link_shop || (p.link_url ? 'ja' : ''), p.has_image ? 'ja' : '', p.is_active ? 'ja' : 'nee', a];
        })));
        box.appendChild(el('div', null, 'toolbar')).appendChild(button('+ Toestel', '', function () { productForm(pForm, null); }));
        box.appendChild(pForm);

        // ---- pakketten
        box.appendChild(el('h4', 'Pakketten (kopen en huren)'));
        var bForm = el('div');
        box.appendChild(table(['Soort', 'Naam', 'Inhoud', 'Prijs', 'Borg', 'Verzending', 'Actief', ''], d.bundles.map(function (b) {
            var a = actions();
            a.appendChild(button('Wijzigen', 'btn-secondary', function () { bundleForm(bForm, b); }));
            return [b.kind === 'sale' ? 'kopen' : 'huren', b.name, b.items.map(function (i) { return i.quantity + ' × ' + i.name; }).join(', '), api.euro(b.price_cents),
                b.kind === 'rental' ? api.euro(b.deposit_cents) : '—', b.can_ship ? api.euro(b.shipping_cents) : 'alleen afhalen', b.is_active ? 'ja' : 'nee', a];
        })));
        box.appendChild(el('div', null, 'toolbar')).appendChild(button('+ Pakket', '', function () { bundleForm(bForm, null); }));
        box.appendChild(bForm);

        // ---- voorraad
        box.appendChild(el('h4', 'Voorraad voor verhuur (per stuk)'));
        var uForm = el('div');
        box.appendChild(table(['Toestel', 'Serienummer', 'Staat', 'Notitie', ''], d.units.map(function (u) {
            var a = actions();
            a.appendChild(button('Wijzigen', 'btn-secondary', function () { unitForm(uForm, u); }));
            return [u.product, u.serial, u.state, u.note || '', a];
        })));
        box.appendChild(el('div', null, 'toolbar')).appendChild(button('+ Stuk', '', function () { unitForm(uForm, null); }));
        box.appendChild(uForm);
    }

    function showUrls(box, r, printers) {
        box.textContent = '';
        if (!printers.length) { return; }
        var panel = el('div', null, 'panel');
        panel.appendChild(el('strong', 'Huur ' + r.id + ': adres om in de printer(s) te zetten (Server Direct Print, interval 5 s). Eén keer getoond.'));
        printers.forEach(function (p) {
            var i = document.createElement('input');
            i.readOnly = true;
            i.className = 'sdp-url';
            i.value = p.sdp_url;
            panel.appendChild(el('p', p.name + ' ' + p.serial));
            panel.appendChild(i);
        });
        panel.appendChild(button('Sluiten', 'btn-secondary', function () { box.textContent = ''; }));
        box.appendChild(panel);
    }

    function checklist(box, r) {
        box.textContent = '';
        var fields = r.units.map(function (u) { return ['u' + u.unit_id, u.product + ' ' + u.serial + ' in orde', 'checkbox', true]; })
            .concat([['note', 'Opmerking (schade, ontbrekende kabels …)', 'textarea', '']]);
        box.appendChild(form(fields, function (inputs) {
            var list = r.units.map(function (u) { return { unit_id: u.unit_id, ok: inputs['u' + u.unit_id].checked, note: inputs['u' + u.unit_id].checked ? '' : inputs.note.value.trim() }; });
            api.post('/api/v1/platform/hardware/rentals/' + r.id + '/returned', { checklist: list }).then(function (d) { box.textContent = ''; after('Terug ontvangen. Kijk alles na en sluit dan af.')(d); }, fail);
        }, 'Terug ontvangen'));
    }

    function productForm(box, p) {
        box.textContent = '';
        p = p || { category: 'tablet', label: 'compatible', is_active: true, sort_order: 0 };
        box.appendChild(form([
            ['category', 'Soort', 'select', p.category, CATS.map(function (c) { return [c, c]; })],
            ['name', 'Naam', 'text', p.name],
            ['text_nl', 'Tekst NL', 'textarea', p.text_nl], ['text_fr', 'Tekst FR', 'textarea', p.text_fr], ['text_en', 'Tekst EN', 'textarea', p.text_en],
            ['label', 'Label', 'select', p.label, [['tested', 'getest (zelf geprobeerd)'], ['compatible', 'compatibel'], ['unsupported', 'niet ondersteund']]],
            ['tested_on', 'Getest op', 'date', p.tested_on],
            ['link_url', 'Partnerlink (https://…)', 'url', p.link_url], ['link_shop', 'Naam webwinkel', 'text', p.link_shop],
            ['sort_order', 'Volgorde', 'number', p.sort_order],
            ['direct_print', 'Kan zonder pc printen (Server Direct Print)', 'checkbox', p.direct_print], ['is_active', 'Zichtbaar', 'checkbox', p.is_active]
        ], function (i) {
            var body = { category: i.category.value, name: i.name.value.trim(), text_nl: i.text_nl.value.trim() || null, text_fr: i.text_fr.value.trim() || null, text_en: i.text_en.value.trim() || null,
                label: i.label.value, tested_on: i.tested_on.value || null, link_url: i.link_url.value.trim() || null, link_shop: i.link_shop.value.trim() || null,
                sort_order: parseInt(i.sort_order.value, 10) || 0, direct_print: i.direct_print.checked, is_active: i.is_active.checked };
            (p.id ? api.put('/api/v1/platform/hardware/products/' + p.id, body) : api.post('/api/v1/platform/hardware/products', body)).then(function (d) { box.textContent = ''; after('Toestel bewaard.')(d); }, fail);
        }));
    }

    function bundleForm(box, b) {
        box.textContent = '';
        b = b || { kind: 'sale', price_cents: 0, deposit_cents: 0, shipping_cents: 0, can_ship: true, can_pickup: true, is_active: true, sort_order: 0, items: [] };
        var products = state.d.products.filter(function (p) { return p.label !== 'unsupported'; });
        var qtyFields = products.map(function (p) {
            var item = b.items.filter(function (i) { return i.product_id === p.id; })[0];
            return ['q' + p.id, 'Aantal ' + p.name, 'number', item ? item.quantity : 0];
        });
        box.appendChild(form([
            ['kind', 'Soort', 'select', b.kind, [['sale', 'kopen'], ['rental', 'huren (donderdag – maandag)']]],
            ['name', 'Naam', 'text', b.name],
            ['text_nl', 'Tekst NL', 'textarea', b.text_nl], ['text_fr', 'Tekst FR', 'textarea', b.text_fr], ['text_en', 'Tekst EN', 'textarea', b.text_en],
            ['price', 'Prijs incl. btw (huur: per weekend)', 'text', eurInput(b.price_cents)],
            ['deposit', 'Borg (alleen huur)', 'text', eurInput(b.deposit_cents)],
            ['shipping', 'Verzendkosten', 'text', eurInput(b.shipping_cents)],
            ['sort_order', 'Volgorde', 'number', b.sort_order],
            ['can_ship', 'Verzenden mogelijk', 'checkbox', b.can_ship], ['can_pickup', 'Afhalen mogelijk', 'checkbox', b.can_pickup], ['is_active', 'Zichtbaar', 'checkbox', b.is_active]
        ].concat(qtyFields), function (i) {
            var items = products.map(function (p) { return { product_id: p.id, quantity: parseInt(i['q' + p.id].value, 10) || 0 }; }).filter(function (x) { return x.quantity > 0; });
            var body = { kind: i.kind.value, name: i.name.value.trim(), text_nl: i.text_nl.value.trim() || null, text_fr: i.text_fr.value.trim() || null, text_en: i.text_en.value.trim() || null,
                price_cents: cents(i.price.value), deposit_cents: cents(i.deposit.value), shipping_cents: cents(i.shipping.value), sort_order: parseInt(i.sort_order.value, 10) || 0,
                can_ship: i.can_ship.checked, can_pickup: i.can_pickup.checked, is_active: i.is_active.checked, items: items };
            (b.id ? api.put('/api/v1/platform/hardware/bundles/' + b.id, body) : api.post('/api/v1/platform/hardware/bundles', body)).then(function (d) { box.textContent = ''; after('Pakket bewaard.')(d); }, fail);
        }));
    }

    function unitForm(box, u) {
        box.textContent = '';
        u = u || { state: 'available' };
        box.appendChild(form([
            ['product_id', 'Toestel', 'select', u.product_id, state.d.products.map(function (p) { return [p.id, p.name]; })],
            ['serial', 'Serienummer of eigen nummer', 'text', u.serial],
            ['state', 'Staat', 'select', u.state, [['available', 'beschikbaar'], ['maintenance', 'in herstelling'], ['sold', 'verkocht'], ['retired', 'afgeschreven']]],
            ['note', 'Notitie', 'text', u.note]
        ], function (i) {
            var body = { product_id: parseInt(i.product_id.value, 10), serial: i.serial.value.trim(), state: i.state.value, note: i.note.value.trim() || null };
            (u.id ? api.put('/api/v1/platform/hardware/units/' + u.id, body) : api.post('/api/v1/platform/hardware/units', body)).then(function (d) { box.textContent = ''; after('Stuk bewaard.')(d); }, fail);
        }));
    }

    window.HorecaPlatformHardware = { load: function (msg) { state.msg = msg; return load(); } };
})();
