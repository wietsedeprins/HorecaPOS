/* HorecaPOS - back-office: Verkoop → Waarborgen en leeggoed (Sprint 23).
   Waarborgen bij gasten (uitgegeven, terug, afgeboekt, nog uit) en het leeggoed bij de
   drankenhandel (geleverd en teruggegeven, met het saldo per leverancier). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, me: null, location: null, bound: false, deposits: null, empties: null };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(text) { api.message(state.msg, text, 'ok'); }

    function can(p) {
        var loc = state.me.locations.filter(function (l) { return l.id === state.location; })[0];
        return !!loc && loc.permissions.indexOf(p) !== -1;
    }

    function euroIn(value) {
        var t = String(value).trim().replace(',', '.');
        if (!/^\d+(\.\d{1,2})?$/.test(t)) { return null; }
        return Math.round(parseFloat(t) * 100);
    }

    function table(head) {
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table');
        var thead = el('thead');
        var tr = el('tr');
        head.forEach(function (h) { tr.appendChild(el('th', h)); });
        thead.appendChild(tr);
        t.appendChild(thead);
        var body = el('tbody');
        t.appendChild(body);
        wrap.appendChild(t);
        return { wrap: wrap, body: body };
    }

    function row(cells, cls) {
        var tr = el('tr', null, cls || '');
        cells.forEach(function (c) {
            var td = el('td');
            if (c instanceof Node) { td.appendChild(c); } else { td.textContent = c; }
            tr.appendChild(td);
        });
        return tr;
    }

    function btn(text, cls, onClick) {
        var b = el('button', text, 'btn ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function field(label, input) {
        var l = el('label', label);
        l.appendChild(input);
        return l;
    }

    function input(attrs) {
        var i = document.createElement('input');
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }

    function selectOf(options, value) {
        var s = document.createElement('select');
        options.forEach(function (o) { var x = el('option', o[1]); x.value = String(o[0]); s.appendChild(x); });
        if (value !== undefined && value !== null) { s.value = String(value); }
        return s;
    }

    // ---------------------------------------------------------------- waarborgen bij gasten

    function loadDeposits() {
        var box = $('[data-bind="dp-body"]');
        if (!can('reports.view')) { box.textContent = ''; $('[data-bind="dp-section"]').hidden = true; return; }
        $('[data-bind="dp-section"]').hidden = false;
        api.get('/api/v1/deposits?location_id=' + state.location).then(function (d) {
            state.deposits = d;
            renderDeposits();
        }, fail);
    }

    function renderDeposits() {
        var d = state.deposits;
        var box = $('[data-bind="dp-body"]');
        box.textContent = '';
        if (!d.items.length) {
            box.appendChild(el('p', 'Nog geen waarborgartikelen. Maak er een aan in de Catalogus (vink "Dit is een waarborg" aan), bv. "Beker" aan € 1,00.', 'muted'));
            return;
        }
        var t = table(['Artikel', 'Prijs', 'Uitgegeven', 'Terug', 'Afgeboekt', 'Nog uit']);
        d.items.forEach(function (i) {
            t.body.appendChild(row([i.name + (i.active ? '' : ' (niet actief)'), api.euro(i.price_cents), i.issued_qty + ' · ' + api.euro(i.issued_cents),
                i.returned_qty + ' · ' + api.euro(i.returned_cents), i.written_off_qty + ' · ' + api.euro(i.written_off_cents),
                i.outstanding_qty + ' · ' + api.euro(i.outstanding_cents)]));
        });
        t.body.appendChild(row(['Totaal', '', api.euro(d.totals.issued_cents), api.euro(d.totals.returned_cents), api.euro(d.totals.written_off_cents), api.euro(d.totals.outstanding_cents)], 'total-row'));
        box.appendChild(t.wrap);
        box.appendChild(el('p', '"Nog uit" is geld van gasten dat je (nog) moet teruggeven: een schuld, geen omzet. Wat niet meer terugkomt (bv. na het evenement), boek je af: dat wordt dan inkomsten.', 'muted small'));
        if (can('club.manage') && d.items.some(function (i) { return i.outstanding_qty > 0; })) {
            box.appendChild(btn('Niet teruggebracht afboeken…', 'btn-secondary btn-small', writeOffForm));
        }
        if (d.recent.length) {
            box.appendChild(el('h4', 'Laatste teruggaven en afboekingen'));
            var r = table(['Datum', 'Soort', 'Artikelen', 'Bedrag', 'Hoe', 'Door']);
            d.recent.forEach(function (x) {
                var how = x.kind === 'write_off' ? 'afgeboekt' + (x.reason ? ': ' + x.reason : '')
                    : (x.tokens ? x.tokens + ' vakjes voor ' + (x.member || 'lid') + (x.cash_cents ? ' + ' + api.euro(x.cash_cents) + ' cash' : '') : api.euro(x.cash_cents) + ' cash')
                        + (x.offline_ref ? ' · zonder internet (' + x.offline_ref + ')' : '');
                r.body.appendChild(row([x.business_date, x.kind === 'write_off' ? 'Afboeking' : 'Terug', x.items, api.euro(x.amount_cents), how + (x.event ? ' · ' + x.event : ''), x.by || x.device || '—']));
            });
            box.appendChild(r.wrap);
        }
    }

    function writeOffForm() {
        var box = $('[data-bind="dp-body"]');
        var form = el('form', null, 'form');
        form.appendChild(el('h4', 'Niet teruggebracht afboeken'));
        form.appendChild(el('p', 'Het bedrag wordt inkomsten (bv. bekers die na het evenement niet terugkwamen). Per stuk geldt het gemiddelde van wat nog uitstaat.', 'muted small'));
        var qty = {};
        state.deposits.items.filter(function (i) { return i.outstanding_qty > 0; }).forEach(function (i) {
            var q = input({ inputmode: 'numeric', size: 4, value: '0' });
            q.setAttribute('aria-label', 'Aantal ' + i.name);
            qty[i.variant_id] = q;
            form.appendChild(field(i.name + ' (nog ' + i.outstanding_qty + ' uit)', q));
        });
        var reason = input({ maxlength: 200, placeholder: 'bv. Zomerfeest: niet teruggebracht' });
        form.appendChild(field('Reden', reason));
        var bar = el('p', null, 'toolbar');
        var save = el('button', 'Afboeken', 'btn');
        save.type = 'submit';
        bar.appendChild(save);
        bar.appendChild(btn('Annuleren', 'btn-secondary', renderDeposits));
        form.appendChild(bar);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var lines = [];
            var bad = Object.keys(qty).some(function (id) {
                var n = parseInt(qty[id].value, 10);
                if (qty[id].value.trim() === '' || n === 0) { return false; }
                if (isNaN(n) || n < 0) { return true; }
                lines.push({ variant_id: parseInt(id, 10), quantity: n });
                return false;
            });
            if (bad || !lines.length) { api.message(state.msg, 'Geef bij minstens één artikel een aantal.'); return; }
            save.disabled = true;
            api.post('/api/v1/deposits/write-off', { location_id: state.location, lines: lines, reason: reason.value.trim() }).then(function (r) {
                ok('Afgeboekt: ' + api.euro(r.amount_cents) + ' wordt inkomsten.');
                loadDeposits();
            }, function (e) { save.disabled = false; fail(e); });
        });
        box.appendChild(form);
        reason.focus();
    }

    // ---------------------------------------------------------------- leeggoed bij leveranciers

    function loadEmpties() {
        if (!can('reports.view') && !can('stock.manage')) { $('[data-bind="em-section"]').hidden = true; return; }
        $('[data-bind="em-section"]').hidden = false;
        api.get('/api/v1/empties?location_id=' + state.location).then(function (d) {
            state.empties = d;
            renderEmpties();
        }, fail);
    }

    function renderEmpties() {
        var d = state.empties;
        var box = $('[data-bind="em-body"]');
        box.textContent = '';
        if (d.balances.length) {
            var t = table(['Leverancier', 'Artikel', 'Geleverd', 'Teruggegeven', 'Bij ons', 'Waarde']);
            d.balances.forEach(function (b) {
                t.body.appendChild(row([b.supplier, b.item, String(b.in_qty), String(b.out_qty), String(b.qty), api.euro(b.cents)]));
            });
            t.body.appendChild(row(['Totaal', '', '', '', '', api.euro(d.total_cents)], 'total-row'));
            box.appendChild(t.wrap);
            box.appendChild(el('p', 'De waarde is het waarborgbedrag dat je bij de leverancier tegoed hebt (een vordering), zolang het leeggoed bij jou staat.', 'muted small'));
        } else {
            box.appendChild(el('p', 'Nog geen leeggoed geboekt.', 'muted'));
        }
        if (can('stock.manage')) {
            box.appendChild(moveForm(d));
            box.appendChild(suppliersBox(d));
        }
        if (d.recent.length) {
            box.appendChild(el('h4', 'Laatste bewegingen'));
            var r = table(['Datum', 'Leverancier', 'Artikel', 'Richting', 'Aantal', 'Bedrag', 'Referentie', 'Door']);
            d.recent.forEach(function (x) {
                r.body.appendChild(row([x.moved_on, x.supplier, x.item, x.direction === 'in' ? 'geleverd' : 'teruggegeven', String(x.quantity), api.euro(x.amount_cents), x.reference || '—', x.by || '—']));
            });
            box.appendChild(r.wrap);
        }
    }

    function moveForm(d) {
        var form = el('form', null, 'form');
        form.appendChild(el('h4', 'Leeggoed boeken'));
        var active = d.suppliers.filter(function (s) { return s.is_active; });
        if (!active.length || !d.variants.length) {
            form.appendChild(el('p', !d.variants.length ? 'Maak eerst een waarborgartikel aan in de Catalogus (bv. "Bak 24 flesjes" aan € 3,90, vink "Dit is een waarborg" aan).'
                : 'Voeg hieronder eerst een leverancier toe (bv. je drankenhandel).', 'muted small'));
            return form;
        }
        var grid = el('div', null, 'grid-form');
        var supplier = selectOf(active.map(function (s) { return [s.id, s.name]; }));
        var item = selectOf(d.variants.map(function (v) { return [v.variant_id, v.name]; }));
        var direction = selectOf([['in', 'Geleverd (vol binnen)'], ['out', 'Teruggegeven (leeg mee)']]);
        var qty = input({ inputmode: 'numeric', size: 5 });
        var unit = input({ inputmode: 'decimal', size: 7 });
        var day = input({ type: 'date', value: new Date().toISOString().slice(0, 10) });
        var ref = input({ maxlength: 60, placeholder: 'bv. leverbon 1234' });
        var setPrice = function () {
            var v = d.variants.filter(function (x) { return String(x.variant_id) === item.value; })[0];
            unit.value = v ? (v.price_cents / 100).toFixed(2).replace('.', ',') : '';
        };
        item.addEventListener('change', setPrice);
        setPrice();
        grid.appendChild(field('Leverancier', supplier));
        grid.appendChild(field('Artikel', item));
        grid.appendChild(field('Richting', direction));
        grid.appendChild(field('Aantal', qty));
        grid.appendChild(field('Waarborg per stuk (€)', unit));
        grid.appendChild(field('Datum', day));
        grid.appendChild(field('Referentie', ref));
        form.appendChild(grid);
        var save = el('button', 'Boeken', 'btn');
        save.type = 'submit';
        form.appendChild(save);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var n = parseInt(qty.value, 10);
            var cents = euroIn(unit.value);
            if (isNaN(n) || n < 1) { api.message(state.msg, 'Geef een aantal.'); return; }
            if (cents === null) { api.message(state.msg, 'Ongeldig bedrag per stuk (bv. 3,90).'); return; }
            save.disabled = true;
            api.post('/api/v1/empties', {
                location_id: state.location, supplier_id: parseInt(supplier.value, 10), variant_id: parseInt(item.value, 10), direction: direction.value,
                quantity: n, unit_cents: cents, moved_on: day.value || null, reference: ref.value.trim() || null
            }).then(function (r) {
                ok('Geboekt.');
                state.empties = r;
                renderEmpties();
            }, function (e) { save.disabled = false; fail(e); });
        });
        return form;
    }

    function suppliersBox(d) {
        var box = el('div', null, 'form');
        box.appendChild(el('h4', 'Leveranciers'));
        if (d.suppliers.length) {
            var t = table(['Naam', 'Notitie', 'Actief', '']);
            d.suppliers.forEach(function (s) {
                t.body.appendChild(row([s.name, s.note || '—', s.is_active ? 'ja' : 'nee', btn(s.is_active ? 'Niet meer gebruiken' : 'Weer gebruiken', 'btn-small btn-secondary', function () {
                    api.put('/api/v1/suppliers/' + s.id, { name: s.name, note: s.note, is_active: !s.is_active }).then(function (r) {
                        state.empties.suppliers = r.suppliers;
                        renderEmpties();
                    }, fail);
                })]));
            });
            box.appendChild(t.wrap);
        }
        var bar = el('div', null, 'toolbar');
        var name = input({ maxlength: 100, placeholder: 'Naam leverancier' });
        name.setAttribute('aria-label', 'Naam leverancier');
        bar.appendChild(name);
        bar.appendChild(btn('+ Leverancier', 'btn-small', function () {
            if (name.value.trim().length < 2) { api.message(state.msg, 'Geef een naam.'); return; }
            api.post('/api/v1/suppliers', { name: name.value.trim() }).then(function (r) {
                ok('Leverancier toegevoegd.');
                state.empties.suppliers = r.suppliers;
                renderEmpties();
            }, fail);
        }));
        box.appendChild(bar);
        return box;
    }

    // ---------------------------------------------------------------- start

    function load() {
        loadDeposits();
        loadEmpties();
    }

    window.HorecaDeposits = {
        open: function (me, msg) {
            state.msg = msg;
            state.me = me;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('reports.view') !== -1 || l.permissions.indexOf('stock.manage') !== -1; });
            var s = $('[data-bind="dp-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; s.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null || !locations.some(function (l) { return l.id === state.location; })) { state.location = locations[0].id; }
            s.value = String(state.location);
            if (!state.bound) {
                state.bound = true;
                s.addEventListener('change', function () { state.location = parseInt(s.value, 10); load(); });
            }
            load();
        }
    };
})();
