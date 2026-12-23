/* HorecaPOS - back-office: Cijfers → Jaaroverzicht (Sprint 24).
   Alles wat door de kassa en het kasboek ging in één boekjaar, volgens het minimumschema voor
   kleine vzw's, met afdrukken (PDF via de browser), Excel en CSV. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var MONTHS = ['januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december'];
    var state = { msg: null, me: null, year: null, location: '', settings: null, report: null, bound: false };

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    var NUM = /^-?€|^-?\d+$|^—$/;

    /** Rijen: lijst van cellen; een rij met .sub = true is een detailregel (ingesprongen). */
    function table(head, rows, foot) {
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table');
        var tr = el('tr');
        var numeric = head.map(function (h, i) { return i > 0 && rows.length > 0 && rows.every(function (r) { return NUM.test(String(r[i])); }); });
        head.forEach(function (h, i) { tr.appendChild(el('th', h, numeric[i] ? 'num' : '')); });
        var thead = el('thead');
        thead.appendChild(tr);
        t.appendChild(thead);
        var body = el('tbody');
        rows.concat(foot ? [foot] : []).forEach(function (r, ri) {
            var row = el('tr', null, foot && ri === rows.length ? 'total-row' : (r.sub ? 'sub-row' : (r.head ? 'head-row' : '')));
            r.forEach(function (c, i) { row.appendChild(el('td', c, numeric[i] ? 'num' : '')); });
            body.appendChild(row);
        });
        t.appendChild(body);
        wrap.appendChild(t);
        return wrap;
    }

    function section(box, title, note) {
        var s = el('section', null, 'annual-section');
        s.appendChild(el('h3', title));
        if (note) { s.appendChild(el('p', note, 'muted small')); }
        box.appendChild(s);
        return s;
    }

    function startMonth() { return state.settings ? state.settings.fiscal_year_start_month : 1; }

    function currentYear() {
        var d = new Date();
        var y = d.getFullYear();
        return d.getMonth() + 1 >= startMonth() ? y : y - 1;
    }

    function yearLabel(y) { return startMonth() === 1 ? String(y) : y + '-' + (y + 1); }

    function query(format) {
        return '/api/v1/annual-report?year=' + state.year + (state.location ? '&location_id=' + state.location : '') + (format ? '&format=' + format : '');
    }

    // ---------------------------------------------------------------- weergave

    function render() {
        var r = state.report;
        var box = $('[data-bind="ar-body"]');
        box.textContent = '';
        var head = el('div', null, 'annual-head');
        head.appendChild(el('h3', state.me.organization.name + ' · jaaroverzicht ' + r.label));
        head.appendChild(el('p', 'Boekjaar ' + r.from + ' tot ' + r.to + ' · ' + r.locations.map(function (l) { return l.name; }).join(', '), 'muted'));
        box.appendChild(head);

        var cards = el('div', null, 'annual-cards');
        [['Ontvangsten', r.summary.income_cents, r.previous.income_cents], ['Uitgaven', r.summary.expenses_cents, r.previous.expenses_cents],
            ['Resultaat', r.summary.result_cents, r.previous.result_cents]].forEach(function (c) {
            var card = el('div', null, 'annual-card');
            card.appendChild(el('span', c[0], 'muted small'));
            card.appendChild(el('strong', api.euro(c[1])));
            card.appendChild(el('span', 'vorig boekjaar ' + r.previous.label + ': ' + api.euro(c[2]), 'muted small'));
            cards.appendChild(card);
        });
        box.appendChild(cards);

        var st = section(box, 'Staat van ontvangsten en uitgaven (minimumschema kleine vzw)',
            'Alleen wat door de kassa en het kasboek ging. Bankverrichtingen (facturen, subsidies op de rekening, bankkosten) staan er niet in. Te laten nakijken door de boekhouder.');
        ['income', 'expenses'].forEach(function (side) {
            var rows = [];
            r.statement[side].forEach(function (h) {
                var hr = [h.name, api.euro(h.total_cents)];
                hr.head = true;
                rows.push(hr);
                h.lines.forEach(function (l) { var lr = [l.label, api.euro(l.amount_cents)]; lr.sub = true; rows.push(lr); });
            });
            st.appendChild(table([side === 'income' ? 'Ontvangsten' : 'Uitgaven', 'Bedrag'], rows,
                ['Totaal ' + (side === 'income' ? 'ontvangsten' : 'uitgaven'), api.euro(side === 'income' ? r.summary.income_cents : r.summary.expenses_cents)]));
        });
        st.appendChild(el('p', 'Resultaat van het boekjaar: ' + api.euro(r.summary.result_cents), 'annual-result'));

        var sales = section(box, 'Verkoop per categorie', 'Omzet van de kassa. Voorverkoop van drankkaarten en waarborgen zijn geen omzet.');
        sales.appendChild(table(['Categorie', 'Rubriek', 'Bedrag'], r.sales.map(function (s) { return [s.category, state.settings.headings.income[s.heading] || s.heading, api.euro(s.total_cents)]; }),
            ['Totaal', '', api.euro(r.summary.sales_cents)]));

        if (r.cash_in.length || r.cash_out.length) {
            var cb = section(box, 'Kasboek', 'In en uit de kassalade met een reden (geen verkoop).');
            var names = Object.assign({}, state.settings.headings.income, state.settings.headings.expenses);
            cb.appendChild(table(['Categorie', 'Richting', 'Rubriek', 'Aantal', 'Bedrag'], r.cash_in.concat(r.cash_out).map(function (c) {
                return [c.category, c.direction === 'in' ? 'in' : 'uit', names[c.heading] || c.heading, String(c.count), api.euro(c.amount_cents)];
            })));
        }

        if (r.events.length) {
            var ev = section(box, 'Evenementen', 'Zoals het evenementrapport: opbrengst, kosten (lade en facturen) en resultaat.');
            ev.appendChild(table(['Evenement', 'Datum', 'Tickets', 'Opbrengst', 'Kosten', 'Resultaat'], r.events.map(function (e) {
                return [e.name, e.starts_on + (e.ends_on !== e.starts_on ? ' – ' + e.ends_on : ''), String(e.tickets), api.euro(e.revenue_cents), api.euro(e.costs_cents), api.euro(e.result_cents)];
            })));
        }

        var mo = section(box, 'Verkoop per maand');
        var max = Math.max.apply(null, r.months.map(function (m) { return m.sales_cents; }).concat([1]));
        var chart = el('div', null, 'annual-chart');
        chart.setAttribute('role', 'img');
        chart.setAttribute('aria-label', 'Staafgrafiek van de verkoop per maand');
        r.months.forEach(function (m) {
            var col = el('div', null, 'annual-bar');
            var bar = el('span', null, 'annual-bar-fill');
            bar.style.height = Math.max(0, Math.round(m.sales_cents / max * 100)) + '%';
            bar.title = monthName(m.month) + ': ' + api.euro(m.sales_cents);
            col.appendChild(bar);
            col.appendChild(el('small', monthName(m.month).slice(0, 3)));
            chart.appendChild(col);
        });
        mo.appendChild(chart);
        mo.appendChild(table(['Maand', 'Verkoop', 'Drankkaarten (voorverkoop)', 'Waarborgen'], r.months.map(function (m) {
            return [monthName(m.month), api.euro(m.sales_cents), api.euro(m.prepaid_cents), api.euro(m.deposit_cents)];
        })));

        if (r.payments.length) {
            var pay = section(box, 'Betaalwijzen');
            pay.appendChild(table(['Betaalwijze', 'Tickets', 'Bedrag'], r.payments.map(function (p) { return [p.label, String(p.count), api.euro(p.amount_cents)]; })));
        }

        var o = r.open_at_end;
        var open = section(box, 'Op ' + r.to + ' nog open', 'Geld van gasten en leden dat je nog verschuldigd bent, en wat je nog tegoed hebt.');
        open.appendChild(table(['Omschrijving', 'Bedrag'], [
            ['Drankkaarten en ledensaldo nog niet verbruikt (schuld)', api.euro(o.tokens_outstanding_cents)],
            (function () { var x = ['waarvan digitale vakjes van leden: ' + o.member_tokens + (o.member_tokens_cents !== null ? '' : ' (zonder waarde: drankkaart niet ingesteld)'), o.member_tokens_cents !== null ? api.euro(o.member_tokens_cents) : '—']; x.sub = true; return x; })(),
            ['Waarborgen nog bij gasten (schuld)', api.euro(o.deposits_outstanding_cents)],
            ['Leeggoed bij leveranciers (tegoed)', api.euro(o.supplier_empties_cents)],
            ['Kassaverschillen van het boekjaar (geteld min verwacht)', api.euro(o.cash_differences_cents)],
            ['Fooien van het boekjaar (niet in de ontvangsten)', api.euro(r.other.tips_cents)]
        ]));
        box.appendChild(el('p', 'Gemaakt met HorecaPOS op ' + new Date().toLocaleDateString('nl-BE') + '. HorecaPOS is geen boekhoudpakket.', 'muted small annual-foot'));
    }

    function monthName(ym) {
        var p = ym.split('-');
        return MONTHS[parseInt(p[1], 10) - 1] + ' ' + p[0];
    }

    // ---------------------------------------------------------------- rubrieken en boekjaar

    function renderSettings() {
        var s = state.settings;
        var box = $('[data-bind="ar-settings"]');
        box.textContent = '';
        var form = el('form', null, 'form');
        var month = document.createElement('select');
        MONTHS.forEach(function (m, i) { var x = el('option', m); x.value = String(i + 1); month.appendChild(x); });
        month.value = String(s.fiscal_year_start_month);
        month.disabled = !s.can_edit_year;
        var ml = el('label', 'Het boekjaar begint in ');
        ml.appendChild(month);
        form.appendChild(ml);
        if (!s.can_edit_year) { form.appendChild(el('p', 'Alleen de eigenaar kan het boekjaar wijzigen.', 'muted small')); }
        var selects = [];
        var pick = function (list, options, title) {
            if (!list.length) { return; }
            form.appendChild(el('h4', title));
            var grid = el('div', null, 'grid-form');
            list.forEach(function (c) {
                var sel = document.createElement('select');
                var def = el('option', 'standaard (' + (options[c.default] || c.default) + ')');
                def.value = '';
                sel.appendChild(def);
                Object.keys(options).forEach(function (k) { var x = el('option', options[k]); x.value = k; sel.appendChild(x); });
                sel.value = c.heading || '';
                sel.disabled = !s.can_edit_headings;
                selects.push({ kind: title, id: c.id, select: sel });
                var l = el('label', c.name);
                l.appendChild(sel);
                grid.appendChild(l);
            });
            form.appendChild(grid);
        };
        pick(s.categories.filter(function (c) { return !c.archived; }), s.headings.income, 'Verkoopcategorieën');
        pick(s.cash_categories, Object.assign({}, s.headings.income, s.headings.expenses), 'Kasboekcategorieën');
        form.appendChild(el('p', 'Lidgeldproducten tellen altijd als Lidgelden. Vraag je boekhouder bij twijfel welke rubriek past.', 'muted small'));
        var save = el('button', 'Opslaan', 'btn');
        save.type = 'submit';
        save.disabled = !s.can_edit_year && !s.can_edit_headings;
        form.appendChild(save);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var body = {};
            if (s.can_edit_year) { body.fiscal_year_start_month = parseInt(month.value, 10); }
            if (s.can_edit_headings) {
                body.categories = selects.filter(function (x) { return x.kind === 'Verkoopcategorieën'; }).map(function (x) { return { id: x.id, heading: x.select.value || null }; });
                body.cash_categories = selects.filter(function (x) { return x.kind === 'Kasboekcategorieën'; }).map(function (x) { return { id: x.id, heading: x.select.value || null }; });
            }
            save.disabled = true;
            api.put('/api/v1/annual-report/settings', body).then(function (d) {
                state.settings = d;
                api.message(state.msg, 'Opgeslagen.', 'ok');
                fillYears();
                renderSettings();
                load();
            }, function (e) { save.disabled = false; fail(e); });
        });
        box.appendChild(form);
    }

    function fillYears() {
        var sel = $('[data-bind="ar-year"]');
        var cur = currentYear();
        if (state.year === null) { state.year = cur; }
        sel.textContent = '';
        for (var y = cur; y >= cur - 6; y--) { var o = el('option', yearLabel(y)); o.value = String(y); sel.appendChild(o); }
        sel.value = String(state.year);
    }

    function load() {
        var box = $('[data-bind="ar-body"]');
        box.textContent = 'Bezig met berekenen…';
        api.get(query()).then(function (r) { state.report = r; render(); }, function (e) { box.textContent = ''; fail(e); });
    }

    function download(format) {
        // Gewone link: de browser bewaart het bestand (sessiecookie gaat mee).
        var a = document.createElement('a');
        a.href = api.base + query(format);
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        a.remove();
    }

    window.HorecaAnnual = {
        open: function (me, msg) {
            state.msg = msg;
            state.me = me;
            var locs = me.locations.filter(function (l) { return l.permissions.indexOf('reports.view') !== -1; });
            var ls = $('[data-bind="ar-location"]');
            ls.textContent = '';
            var all = el('option', locs.length > 1 ? 'Alle vestigingen' : locs.length ? locs[0].name : '—');
            all.value = '';
            ls.appendChild(all);
            if (locs.length > 1) { locs.forEach(function (l) { var o = el('option', l.name); o.value = l.id; ls.appendChild(o); }); }
            ls.value = state.location;
            if (!state.bound) {
                state.bound = true;
                $('[data-bind="ar-year"]').addEventListener('change', function (ev) { state.year = parseInt(ev.target.value, 10); load(); });
                ls.addEventListener('change', function () { state.location = ls.value; load(); });
                $('[data-action="ar-print"]').addEventListener('click', function () { window.print(); });
                // Ook bij Ctrl+P: alleen het jaaroverzicht afdrukken zolang die pagina open staat.
                window.addEventListener('beforeprint', function () {
                    var p = $('[data-panel="annual"]');
                    document.body.classList.toggle('print-annual', !!p && !p.hidden);
                });
                window.addEventListener('afterprint', function () { document.body.classList.remove('print-annual'); });
                $('[data-action="ar-xlsx"]').addEventListener('click', function () { download('xlsx'); });
                $('[data-action="ar-csv"]').addEventListener('click', function () { download('csv'); });
            }
            api.get('/api/v1/annual-report/settings').then(function (s) {
                state.settings = s;
                fillYears();
                renderSettings();
                load();
            }, fail);
        }
    };
})();
