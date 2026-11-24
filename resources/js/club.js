/* HorecaPOS - back-office: vereniging (Sprint 9). Evenementen met prijslijst, kosten en resultaat;
   kasboek per maand; aanwezigheden; drankkaart, ledenprijzen en kascategorieën. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, view: 'events', bound: false, canManage: false, settings: null };
    var METHODS = { cash: 'Cash', card: 'Kaart', voucher: 'Bon', other: 'Overige', tokens: 'Drankkaart (vakjes)' };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(text) { api.message(state.msg, text, true); }
    function q(path) { return path + (path.indexOf('?') === -1 ? '?' : '&') + 'location_id=' + state.location; }
    function body() { return $('[data-bind="cl-body"]'); }

    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function link(text, href) {
        var a = el('a', text, 'btn btn-small btn-secondary');
        a.href = api.base + href;
        return a;
    }

    function table(head, rows, numeric) {
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table');
        var tr = el('tr');
        head.forEach(function (h, i) { tr.appendChild(el('th', h, (numeric || []).indexOf(i) !== -1 ? 'num' : '')); });
        t.appendChild(el('thead')).appendChild(tr);
        var tb = el('tbody');
        rows.forEach(function (r) {
            var row = el('tr');
            r.forEach(function (c, i) {
                var td = el('td', null, (numeric || []).indexOf(i) !== -1 ? 'num' : '');
                if (c instanceof Node) { td.appendChild(c); } else { td.textContent = c === null || c === undefined ? '' : String(c); }
                row.appendChild(td);
            });
            tb.appendChild(row);
        });
        if (!rows.length) { var e = el('tr'); var td = el('td', 'Niets gevonden.', 'muted'); td.colSpan = head.length; e.appendChild(td); tb.appendChild(e); }
        t.appendChild(tb);
        wrap.appendChild(t);
        return wrap;
    }

    function parseEuro(text) {
        var v = String(text || '').trim().replace(/\s|€/g, '').replace(',', '.');
        if (v === '' || !/^\d+(\.\d{1,2})?$/.test(v)) { return null; }
        return Math.round(parseFloat(v) * 100);
    }
    function euroText(cents) { return cents === null || cents === undefined ? '' : (cents / 100).toFixed(2).replace('.', ','); }

    function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }

    function local(at) {
        var t = Date.parse(String(at).replace(' ', 'T') + 'Z');
        return isNaN(t) ? '' : new Date(t).toLocaleString('nl-BE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    }

    function render() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-cl-view]'), function (b) { b.classList.toggle('active', b.getAttribute('data-cl-view') === state.view); });
        body().textContent = '';
        ({ events: renderEvents, cashbook: renderCashbook, presence: renderPresence, settings: renderSettings,
            members: function () { if (window.HorecaMembers) { window.HorecaMembers.render(body(), state.canManage, state.msg); } } })[state.view]();
    }

    // ---------------------------------------------------------------- evenementen (B2)

    function renderEvents() {
        var b = body();
        b.appendChild(el('p', 'Een evenement (fuif, festival, drink, teambuilding, kwis …) kan een eigen prijslijst hebben. Zet het "actief" en de kassa\'s gebruiken die prijzen; uitgaven uit de lade tellen dan als kost van het evenement.', 'muted small'));
        if (state.canManage) { b.appendChild(button('+ Nieuw evenement', '', function () { editEvent(null); })); }
        var box = el('div');
        b.appendChild(box);
        api.get(q('/api/v1/events')).then(function (d) {
            box.appendChild(table(['Evenement', 'Van', 'Tot', 'Status', 'Tickets', ''], d.events.map(function (e) {
                var act = el('span', null, 'actions');
                act.appendChild(button('Openen', 'btn-secondary', function () { showEvent(e.id); }));
                return [e.name, e.starts_on, e.ends_on, e.is_active ? '● actief op de kassa' : '', e.tickets, act];
            }), [4]));
        }, fail);
    }

    function editEvent(e) {
        var name = window.prompt('Naam van het evenement (bv. Fuif, Eetfestijn, Kwis):', e ? e.name : '');
        if (name === null || name.trim() === '') { return; }
        var today = iso(new Date());
        var start = window.prompt('Begindatum (JJJJ-MM-DD):', e ? e.starts_on : today);
        if (start === null) { return; }
        var end = window.prompt('Einddatum (JJJJ-MM-DD):', e ? e.ends_on : start);
        if (end === null) { return; }
        var payload = { name: name.trim(), starts_on: start.trim(), ends_on: end.trim() || start.trim() };
        (e ? api.put(q('/api/v1/events/' + e.id), payload) : api.post(q('/api/v1/events'), payload)).then(function (r) {
            ok('Evenement bewaard.');
            showEvent(e ? e.id : r.id);
        }, fail);
    }

    function showEvent(id) {
        var b = body();
        b.textContent = '';
        b.appendChild(button('← Alle evenementen', 'btn-secondary', render));
        Promise.all([api.get(q('/api/v1/events/' + id)), api.get(q('/api/v1/events/' + id + '/report')), api.get('/api/v1/catalog/admin')]).then(function (res) {
            var e = res[0];
            var r = res[1];
            var cat = res[2];
            b.appendChild(el('h3', e.name + (e.is_active ? ' · actief' : ''), 'small-title'));
            b.appendChild(el('p', e.starts_on + (e.ends_on !== e.starts_on ? ' t/m ' + e.ends_on : ''), 'muted small'));
            if (state.canManage) {
                var bar = el('div', null, 'toolbar');
                bar.appendChild(button(e.is_active ? 'Stoppen op de kassa' : 'Actief zetten op de kassa', e.is_active ? 'btn-danger' : '', function () {
                    api.post(q('/api/v1/events/' + id + '/activate'), { active: !e.is_active }).then(function () {
                        ok(e.is_active ? 'Evenement gestopt. De kassa\'s gebruiken weer de gewone prijzen.' : 'Evenement actief. De kassa\'s laden de prijzen opnieuw.');
                        showEvent(id);
                    }, fail);
                }));
                bar.appendChild(button('Naam en data', 'btn-secondary', function () { editEvent(e); }));
                if (!r.tickets && !e.is_active) {
                    bar.appendChild(button('Verwijderen', 'btn-secondary', function () {
                        if (!window.confirm('Evenement "' + e.name + '" verwijderen?')) { return; }
                        api.del(q('/api/v1/events/' + id)).then(function () { ok('Verwijderd.'); render(); }, fail);
                    }));
                }
                b.appendChild(bar);
            }

            // Resultaat
            var kpi = el('div', null, 'kpi-grid');
            [['Omzet', r.revenue_cents], ['Kosten', r.costs_cents], ['Resultaat', r.result_cents], ['Voorverkoop drankkaarten', r.prepaid_cents]].forEach(function (k, i) {
                var t = el('div', null, 'kpi');
                t.appendChild(el('div', k[0], 'kpi-label'));
                t.appendChild(el('div', api.euro(k[1]), 'kpi-value' + (i === 2 ? (k[1] < 0 ? ' result-neg' : ' result-pos') : '')));
                kpi.appendChild(t);
            });
            b.appendChild(kpi);
            b.appendChild(el('p', r.tickets + ' tickets. Resultaat = omzet − kosten. De verkoop van drankkaarten is geen omzet: die telt pas als er met vakjes betaald wordt.', 'muted small'));
            var dl = el('div', null, 'toolbar');
            dl.appendChild(link('Rapport (CSV/Excel)', q('/api/v1/events/' + id + '/report') + '&format=csv'));
            b.appendChild(dl);
            b.appendChild(el('h4', 'Verkoop'));
            b.appendChild(table(['Product', 'Aantal', 'Bedrag', 'Prijs'], r.products.map(function (p) {
                return [p.product + (p.prepaid ? ' (drankkaart)' : ''), p.quantity, api.euro(p.total_cents), { event: 'evenementprijs', member: 'ledenprijs' }[p.price_source] || 'gewoon'];
            }), [1, 2]));
            b.appendChild(el('h4', 'Betaalwijzen'));
            b.appendChild(table(['Betaalwijze', 'Bedrag', 'Vakjes'], r.payments.map(function (p) { return [METHODS[p.method] || p.method, api.euro(p.amount_cents), p.tokens !== undefined ? p.tokens : '']; }), [1, 2]));

            // Kosten
            b.appendChild(el('h4', 'Kosten'));
            b.appendChild(table(['Omschrijving', 'Bron', 'Bedrag', ''], r.costs.map(function (c) {
                var cost = e.costs.filter(function (x) { return c.source === 'factuur' && x.description === c.description && x.amount_cents === c.amount_cents; })[0];
                var del = cost && state.canManage ? button('Verwijderen', 'btn-secondary', function () {
                    if (!window.confirm('Kost "' + c.description + '" verwijderen?')) { return; }
                    api.del(q('/api/v1/events/' + id + '/costs/' + cost.id)).then(function () { showEvent(id); }, fail);
                }) : '';
                return [c.description, c.source === 'lade' ? 'uit de lade' : 'factuur', api.euro(c.amount_cents), del];
            }), [2]));
            if (state.canManage) {
                b.appendChild(button('+ Kost (factuur buiten de kassa)', 'btn-secondary', function () {
                    var desc = window.prompt('Omschrijving (bv. Factuur drank, DJ, huur tent):', '');
                    if (!desc) { return; }
                    var amount = parseEuro(window.prompt('Bedrag in euro (bv. 125,50):', ''));
                    if (!amount) { fail({ message: 'Ongeldig bedrag.' }); return; }
                    api.post(q('/api/v1/events/' + id + '/costs'), { description: desc.trim(), amount_cents: amount }).then(function () { showEvent(id); }, fail);
                }));
            }

            // Prijslijst
            b.appendChild(el('h4', 'Prijslijst van dit evenement'));
            b.appendChild(el('p', 'Vink de producten aan die een eigen prijs hebben of die alleen tijdens evenementen te koop zijn. Leeg = gewone prijs.', 'muted small'));
            var current = {};
            e.prices.forEach(function (p) { current[p.variant_id] = p.price_cents; });
            var inputs = [];
            var rows = [];
            cat.products.filter(function (p) { return p.status === 'active' && !p.is_token_card; }).forEach(function (p) {
                p.variants.filter(function (v) { return v.status === 'active'; }).forEach(function (v) {
                    var on = document.createElement('input');
                    on.type = 'checkbox';
                    on.checked = Object.prototype.hasOwnProperty.call(current, v.id);
                    on.disabled = !state.canManage;
                    on.setAttribute('aria-label', 'Op de prijslijst');
                    var price = document.createElement('input');
                    price.className = 'price-input';
                    price.inputMode = 'decimal';
                    price.placeholder = euroText(v.price_cents);
                    price.value = current[v.id] !== undefined && current[v.id] !== null ? euroText(current[v.id]) : '';
                    price.disabled = !state.canManage;
                    price.addEventListener('input', function () { if (price.value.trim() !== '') { on.checked = true; } });
                    inputs.push({ id: v.id, on: on, price: price });
                    rows.push([on, p.name + (v.name ? ' ' + v.name : '') + (p.only_in_events ? ' (alleen tijdens evenementen)' : ''), api.euro(v.price_cents), price]);
                });
            });
            b.appendChild(table(['', 'Product', 'Gewone prijs', 'Prijs tijdens het evenement'], rows, [2]));
            if (state.canManage) {
                b.appendChild(button('Prijslijst bewaren', '', function () {
                    var prices = [];
                    var bad = false;
                    inputs.forEach(function (i) {
                        if (!i.on.checked) { return; }
                        var cents = i.price.value.trim() === '' ? null : parseEuro(i.price.value);
                        if (i.price.value.trim() !== '' && cents === null) { bad = true; }
                        prices.push({ variant_id: i.id, price_cents: cents });
                    });
                    if (bad) { fail({ message: 'Een prijs is ongeldig (bv. 2,50).' }); return; }
                    api.put(q('/api/v1/events/' + id + '/prices'), { prices: prices }).then(function () { ok('Prijslijst bewaard.' + (e.is_active ? ' De kassa\'s laden de prijzen opnieuw.' : '')); showEvent(id); }, fail);
                }));
            }
        }, fail);
    }

    // ---------------------------------------------------------------- kasboek (B5)

    function renderCashbook() {
        var b = body();
        var month = document.createElement('select');
        var t = new Date();
        for (var i = 0; i < 24; i++) {
            var m = new Date(t.getFullYear(), t.getMonth() - i, 1);
            var o = el('option', m.toLocaleDateString('nl-BE', { month: 'long', year: 'numeric' }));
            o.value = m.getFullYear() + '-' + String(m.getMonth() + 1).padStart(2, '0');
            month.appendChild(o);
        }
        var bar = el('div', null, 'toolbar');
        var lab = el('label', 'Maand ', 'inline');
        lab.appendChild(month);
        bar.appendChild(lab);
        var csv = link('Kasboek (CSV/Excel)', '');
        bar.appendChild(csv);
        b.appendChild(bar);
        var box = el('div');
        b.appendChild(box);
        var load = function () {
            csv.href = api.base + q('/api/v1/club/cashbook?month=' + month.value) + '&format=csv';
            box.textContent = '';
            api.get(q('/api/v1/club/cashbook?month=' + month.value)).then(function (k) {
                box.appendChild(table(['Lade', 'Geopend', 'Begin', 'Cash verkoop', 'Terug', 'Geld in', 'Geld uit', 'Verwacht', 'Geteld', 'Verschil'], k.sessions.map(function (s) {
                    return [s.device, local(s.opened_at) + (s.opened_by ? ' · ' + s.opened_by : ''), api.euro(s.opening_float_cents), api.euro(s.sales_cents), api.euro(-s.refunds_cents),
                        api.euro(s.in_cents), api.euro(-s.out_cents), s.expected_cents !== null ? api.euro(s.expected_cents) : '', s.counted_cents !== null ? api.euro(s.counted_cents) : '',
                        s.difference_cents !== null ? api.euro(s.difference_cents) : 'nog open'];
                }), [2, 3, 4, 5, 6, 7, 8, 9]));
                var tt = k.totals;
                box.appendChild(el('p', 'Totaal: cash verkoop ' + api.euro(tt.sales_cents) + ', geld in ' + api.euro(tt.in_cents) + ', geld uit ' + api.euro(tt.out_cents) + ', kasverschillen ' + api.euro(tt.difference_cents) + '.', 'small'));
                box.appendChild(el('h4', 'Geld in en uit per categorie'));
                box.appendChild(table(['Richting', 'Categorie', 'Bedrag'], k.by_category.map(function (c) { return [c.direction, c.category, api.euro(c.amount_cents)]; }), [2]));
            }, fail);
        };
        month.addEventListener('change', load);
        load();
    }

    // ---------------------------------------------------------------- aanwezigheden (B4)

    function renderPresence() {
        var b = body();
        var to = new Date();
        if (to.getHours() < 5) { to.setDate(to.getDate() - 1); }
        var from = new Date(to);
        from.setDate(to.getDate() - 13);
        var f = document.createElement('input');
        f.type = 'date';
        f.value = iso(from);
        var t = document.createElement('input');
        t.type = 'date';
        t.value = iso(to);
        var bar = el('div', null, 'toolbar');
        var lf = el('label', 'Van ', 'inline');
        lf.appendChild(f);
        var lt = el('label', 'Tot ', 'inline');
        lt.appendChild(t);
        bar.appendChild(lf);
        bar.appendChild(lt);
        b.appendChild(bar);
        b.appendChild(el('p', 'Afgeleid uit wat er in de kassa gebeurde (aanmelden, bestellen, afrekenen); geen prikklok.', 'muted small'));
        var box = el('div');
        b.appendChild(box);
        var load = function () {
            box.textContent = '';
            api.get(q('/api/v1/activity/presence?from=' + f.value + '&to=' + t.value)).then(function (d) {
                box.appendChild(table(['Bedrijfsdag', 'Wie', 'Eerste', 'Laatste', 'Aanmeldingen', 'Handelingen', 'Tickets', 'Verkocht'], d.days.map(function (r) {
                    return [r.business_date, r.name, local(r.first_at), local(r.last_at), r.logins, r.actions, r.tickets, api.euro(r.sales_cents)];
                }), [4, 5, 6, 7]));
            }, fail);
        };
        f.addEventListener('change', load);
        t.addEventListener('change', load);
        load();
    }

    // ---------------------------------------------------------------- drankkaart, ledenprijzen, kascategorieën

    function renderSettings() {
        var b = body();
        api.get(q('/api/v1/club/settings')).then(function (s) {
            state.settings = s;
            var form = el('form', null, 'form sc-settings');
            var useTokens = document.createElement('input');
            useTokens.type = 'checkbox';
            useTokens.checked = s.token_value_cents !== null;
            var lt = el('label', null, 'inline');
            lt.appendChild(useTokens);
            lt.appendChild(document.createTextNode(' Drankkaart met vakjes gebruiken in deze vestiging'));
            var value = document.createElement('input');
            value.inputMode = 'decimal';
            value.value = euroText(s.token_value_cents !== null ? s.token_value_cents : 100);
            var lv = el('label', 'Waarde van één vakje (€)');
            lv.appendChild(value);
            // Sprint 13: drankkaart uit → velden niet tonen; de ingestelde waarde blijft bewaard.
            if (!s.features || s.features.tokens) { form.appendChild(lt); form.appendChild(lv); }
            var member = document.createElement('input');
            member.type = 'checkbox';
            member.checked = s.member_prices_enabled;
            var lm = el('label', null, 'inline');
            lm.appendChild(member);
            lm.appendChild(document.createTextNode(' Ledenprijzen gebruiken (knop "Lid" op de kassa)'));
            form.appendChild(lm);
            form.appendChild(el('p', 'Per product stel je in de Catalogus in hoeveel vakjes het kost, en eventueel een ledenprijs. Een product "Drankkaart" (aanvinken in de Catalogus) is voorverkoop: geen omzet.', 'muted small'));
            var save = el('button', 'Bewaren', 'btn');
            save.type = 'submit';
            save.disabled = !s.can_manage;
            form.appendChild(save);
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                var cents = useTokens.checked ? parseEuro(value.value) : null;
                if (useTokens.checked && !cents) { fail({ message: 'Ongeldige waarde van een vakje (bv. 1,00).' }); return; }
                api.put(q('/api/v1/club/settings'), { token_value_cents: cents, member_prices_enabled: member.checked }).then(function () { ok('Bewaard. Herlaad de kassa op elk toestel.'); render(); }, fail);
            });
            b.appendChild(form);

            b.appendChild(el('h4', 'Categorieën voor geld in en uit de lade (kasboek)'));
            var DIR = { 'in': 'geld in', out: 'geld uit', both: 'beide' };
            b.appendChild(table(['Categorie', 'Voor', 'Actief', ''], s.categories.map(function (c) {
                var edit = s.can_manage ? button('Wijzigen', 'btn-secondary', function () { editCategory(c); }) : '';
                return [c.name, DIR[c.direction], c.is_active ? 'ja' : 'nee', edit];
            })));
            if (s.can_manage) { b.appendChild(button('+ Categorie', 'btn-secondary', function () { editCategory(null); })); }
        }, fail);
    }

    function editCategory(c) {
        var name = window.prompt('Naam van de categorie:', c ? c.name : '');
        if (name === null || name.trim() === '') { return; }
        var dir = window.prompt('Voor "in" (geld in de lade), "uit" (geld eruit) of "beide":', c ? { 'in': 'in', out: 'uit', both: 'beide' }[c.direction] : 'uit');
        if (dir === null) { return; }
        var direction = { 'in': 'in', uit: 'out', beide: 'both', out: 'out', both: 'both' }[dir.trim().toLowerCase()];
        if (!direction) { fail({ message: 'Kies in, uit of beide.' }); return; }
        var active = c ? window.confirm('Categorie actief laten?\n\nOK = actief, Annuleren = niet meer gebruiken') : true;
        var payload = { name: name.trim(), direction: direction, is_active: active };
        (c ? api.put(q('/api/v1/club/cash-categories/' + c.id), payload) : api.post(q('/api/v1/club/cash-categories'), payload)).then(function () { ok('Categorie bewaard.'); render(); }, fail);
    }

    window.HorecaClub = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('club.manage') !== -1 || l.permissions.indexOf('reports.view') !== -1; });
            var s = $('[data-bind="cl-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; s.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null) { state.location = locations[0].id; }
            s.value = String(state.location);
            var setManage = function () {
                var cur = locations.filter(function (l) { return l.id === state.location; })[0];
                state.canManage = !!cur && cur.permissions.indexOf('club.manage') !== -1;
            };
            setManage();
            if (!state.bound) {
                state.bound = true;
                s.addEventListener('change', function () { state.location = parseInt(s.value, 10); setManage(); render(); });
                Array.prototype.forEach.call(document.querySelectorAll('[data-cl-view]'), function (b) {
                    b.addEventListener('click', function () { state.view = b.getAttribute('data-cl-view'); render(); });
                });
            }
            // Sprint 13: subtabbladen van uitgeschakelde functies verbergen.
            var f = me.features || {};
            var hide = { events: f.events === false, members: f.members === false };
            Array.prototype.forEach.call(document.querySelectorAll('[data-cl-view]'), function (b) {
                var v = b.getAttribute('data-cl-view');
                b.hidden = !!hide[v];
                if (v === 'settings') { b.textContent = f.tokens === false ? 'Ledenprijzen' : 'Drankkaart en ledenprijzen'; }
            });
            if (hide[state.view]) { state.view = 'cashbook'; }
            render();
        }
    };
})();
