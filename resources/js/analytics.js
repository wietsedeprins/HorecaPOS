/* HorecaPOS - back-office: rapporten per periode (A), boekhoudexport (B) en archief (C). Sprint 8. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, kind: 'overview', bound: false, productSort: 'total', exempt: false };
    var METHODS = { cash: 'Cash', card_terminal: 'Kaart (terminal)', card_manual: 'Kaart (manueel)', voucher: 'Bon', other: 'Overige', card: 'Kaart', tokens: 'Drankkaart (vakjes)' };
    var DAYS = ['', 'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag', 'zondag'];

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }

    /** Bedrijfsdag van vandaag: vóór 05:00 hoort het nog bij gisteren (zoals de kassa). */
    function today() { var d = new Date(); if (d.getHours() < 5) { d.setDate(d.getDate() - 1); } return d; }

    function preset(name) {
        var t = today();
        var a = new Date(t);
        var b = new Date(t);
        var dow = (t.getDay() + 6) % 7; // maandag = 0
        if (name === 'yesterday') { a.setDate(t.getDate() - 1); b = new Date(a); }
        else if (name === 'this-week') { a.setDate(t.getDate() - dow); }
        else if (name === 'last-week') { a.setDate(t.getDate() - dow - 7); b = new Date(a); b.setDate(a.getDate() + 6); }
        else if (name === 'this-month') { a = new Date(t.getFullYear(), t.getMonth(), 1); }
        else if (name === 'last-month') { a = new Date(t.getFullYear(), t.getMonth() - 1, 1); b = new Date(t.getFullYear(), t.getMonth(), 0); }
        return [iso(a), iso(b)];
    }

    function range() { return { from: $('[data-bind="an-from"]').value, to: $('[data-bind="an-to"]').value }; }

    function url(path, extra) {
        var r = range();
        return path + '?location_id=' + state.location + '&from=' + r.from + '&to=' + r.to + (extra || '');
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
        head.forEach(function (h, i) { var th = el('th', h); if (numeric && numeric.indexOf(i) !== -1) { th.className = 'num'; } tr.appendChild(th); });
        t.appendChild(el('thead')).appendChild(tr);
        var tb = el('tbody');
        rows.forEach(function (r) {
            var row = el('tr');
            r.forEach(function (c, i) {
                var td = el('td');
                if (c instanceof Node) { td.appendChild(c); } else { td.textContent = c === null || c === undefined ? '' : String(c); }
                if (numeric && numeric.indexOf(i) !== -1) { td.className = 'num'; }
                row.appendChild(td);
            });
            tb.appendChild(row);
        });
        if (!rows.length) { var e = el('tr'); var td = el('td', 'Geen gegevens in deze periode.', 'muted'); td.colSpan = head.length; e.appendChild(td); tb.appendChild(e); }
        t.appendChild(tb);
        wrap.appendChild(t);
        return wrap;
    }

    function delta(cur, prev) {
        if (!prev) { return cur ? 'nieuw t.o.v. vorige periode' : ''; }
        var p = Math.round((cur - prev) * 100 / Math.abs(prev));
        return (p > 0 ? '▲ +' : p < 0 ? '▼ ' : '= ') + p + ' % t.o.v. vorige periode';
    }

    /** Staafgrafiek in SVG (I4), zonder externe bibliotheek. */
    function bars(items, label, value, fmt) {
        var ns = 'http://www.w3.org/2000/svg';
        var max = Math.max.apply(null, items.map(value).concat([1]));
        var w = 36;
        var h = 150;
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('viewBox', '0 0 ' + (items.length * w + 10) + ' ' + (h + 40));
        svg.setAttribute('class', 'bar-chart');
        svg.setAttribute('role', 'img');
        items.forEach(function (it, i) {
            var v = value(it);
            var bh = Math.round((v > 0 ? v : 0) * h / max);
            var r = document.createElementNS(ns, 'rect');
            r.setAttribute('x', String(i * w + 8));
            r.setAttribute('y', String(h - bh + 10));
            r.setAttribute('width', String(w - 10));
            r.setAttribute('height', String(Math.max(bh, v > 0 ? 1 : 0)));
            r.setAttribute('rx', '3');
            r.setAttribute('class', 'bar');
            var tip = document.createElementNS(ns, 'title');
            tip.textContent = label(it) + ': ' + fmt(v);
            r.appendChild(tip);
            svg.appendChild(r);
            var t = document.createElementNS(ns, 'text');
            t.setAttribute('x', String(i * w + 8 + (w - 10) / 2));
            t.setAttribute('y', String(h + 28));
            t.setAttribute('text-anchor', 'middle');
            t.setAttribute('class', 'bar-label');
            t.textContent = label(it);
            svg.appendChild(t);
        });
        return svg;
    }

    /** Sprint 17: alle vestigingen samen (omzet per vestiging en totaal). */
    function loadAll(body, seq) {
        var r = range();
        var path = '/api/v1/analytics/locations?from=' + r.from + '&to=' + r.to;
        body.textContent = '';
        api.get(path).then(function (d) {
            if (seq !== loadSeq) { return; }
            var bar = el('div', null, 'toolbar');
            bar.appendChild(link('CSV (Excel)', path + '&format=csv'));
            body.appendChild(bar);
            var kpi = el('div', null, 'kpi-grid');
            [['Netto omzet, alle vestigingen', api.euro(d.total.net_cents)], ['Tickets', String(d.total.sale_count)], ['Gemiddeld ticket', api.euro(d.total.average_cents)]].forEach(function (k) {
                var t = el('div', null, 'kpi');
                t.appendChild(el('div', k[0], 'kpi-label'));
                t.appendChild(el('div', k[1], 'kpi-value'));
                kpi.appendChild(t);
            });
            body.appendChild(kpi);
            body.appendChild(table(['Vestiging', 'Tickets', 'Verkoop', 'Terugbetaald', 'Netto', 'Vorige periode'],
                d.locations.map(function (l) {
                    return [l.name + (l.closed ? ' (gesloten)' : ''), l.sale_count, api.euro(l.sales_cents), api.euro(l.refunds_cents), api.euro(l.net_cents), api.euro(l.previous_net_cents)];
                }).concat([['Totaal', d.total.sale_count, api.euro(d.total.sales_cents), api.euro(d.total.refunds_cents), api.euro(d.total.net_cents), '']]), [1, 2, 3, 4, 5]));
            body.appendChild(el('p', 'Kassa (X/Z), het journaal en het archief blijven per vestiging: kies daarvoor een vestiging.', 'muted small'));
        }, function (e) { if (seq === loadSeq) { body.textContent = ''; fail(e); } });
    }

    // Sprint 19: alleen het antwoord op de laatste aanvraag tonen (anders kunnen twee
    // snelle aanvragen na elkaar de tabel twee keer toevoegen).
    var loadSeq = 0;
    function load() {
        var body = $('[data-bind="an-body"]');
        var seq = ++loadSeq;
        if (state.location === 'all') { loadAll(body, seq); return; }
        if (state.kind === 'export') { renderExport(body); return; }
        body.textContent = '';
        body.appendChild(el('p', 'Bezig met laden…', 'muted'));
        api.get(url('/api/v1/analytics/' + state.kind)).then(function (d) {
            if (seq !== loadSeq) { return; }
            body.textContent = '';
            var bar = el('div', null, 'toolbar');
            bar.appendChild(link('CSV (Excel)', url('/api/v1/analytics/' + state.kind, '&format=csv')));
            body.appendChild(bar);
            ({ overview: overview, products: products, time: time, staff: staff, payments: payments, vat: vat })[state.kind](body, d);
        }, function (e) { if (seq === loadSeq) { body.textContent = ''; fail(e); } });
    }

    function overview(body, d) {
        var p = d.previous;
        var grid = el('div', null, 'kpi-grid');
        [['Netto omzet', 'net_cents', true], ['Tickets', 'sale_count', false], ['Gemiddeld ticket', 'average_cents', true], ['Kortingen', 'discount_cents', true],
            ['Terugbetaald', 'refunds_cents', true], ['Fooien (buiten omzet)', 'tips_cents', true], ['Annuleringen', 'void_count', false], ['Afronding cash', 'rounding_cents', true]].forEach(function (k) {
            var tile = el('div', null, 'kpi');
            tile.appendChild(el('span', k[0], 'kpi-label'));
            tile.appendChild(el('strong', k[2] ? api.euro(d[k[1]]) : String(d[k[1]]), 'kpi-value'));
            tile.appendChild(el('span', delta(d[k[1]], p[k[1]]), 'kpi-delta'));
            grid.appendChild(tile);
        });
        body.appendChild(grid);
        body.appendChild(el('p', 'Vorige periode: ' + p.from + ' t/m ' + p.to + ' (netto ' + api.euro(p.net_cents) + '). Annuleringen: ' + d.void_count + ' regel(s), samen ' + api.euro(d.voids_cents) + '.', 'muted small'));
    }

    function products(body, d) {
        var sort = el('div', null, 'toolbar');
        [['total', 'Sorteer op omzet'], ['quantity', 'op aantal']].forEach(function (o) {
            var b = el('button', o[1], 'btn btn-small ' + (state.productSort === o[0] ? '' : 'btn-secondary'));
            b.type = 'button';
            b.addEventListener('click', function () { state.productSort = o[0]; load(); });
            sort.appendChild(b);
        });
        body.appendChild(sort);
        var list = d.products.slice().sort(function (a, b) { return state.productSort === 'quantity' ? b.quantity - a.quantity : b.total_cents - a.total_cents; });
        body.appendChild(table(['Product', 'Categorie', 'Aantal', 'Omzet', 'Aandeel'], list.map(function (p) {
            var share = el('span', null, 'share');
            var fill = el('i');
            fill.style.setProperty('width', Math.max(0, Math.min(100, p.share)) + '%');
            share.appendChild(fill);
            share.appendChild(el('b', String(p.share).replace('.', ',') + ' %'));
            var name = p.product + (p.variants.length > 1 ? ' (' + p.variants.map(function (v) { return (v.variant || 'standaard') + ' ' + v.quantity; }).join(', ') + ')' : '');
            return [name, p.category, p.quantity, api.euro(p.total_cents), share];
        }), [2, 3]));
        body.appendChild(el('h3', 'Per categorie', 'small-title'));
        body.appendChild(table(['Categorie', 'Aantal', 'Omzet', 'Aandeel'], d.categories.map(function (c) {
            return [c.category, c.quantity, api.euro(c.total_cents), String(c.share).replace('.', ',') + ' %'];
        }), [1, 2, 3]));
    }

    function time(body, d) {
        var hours = d.hours.filter(function (h) { return h.tickets || h.total_cents; });
        var first = hours.length ? hours[0].hour : 10;
        var last = hours.length ? hours[hours.length - 1].hour : 22;
        var shown = d.hours.slice(first, last + 1);
        body.appendChild(el('h3', 'Omzet per uur', 'small-title'));
        body.appendChild(bars(shown, function (h) { return String(h.hour).padStart(2, '0'); }, function (h) { return h.total_cents; }, api.euro));
        body.appendChild(el('h3', 'Omzet per weekdag', 'small-title'));
        body.appendChild(bars(d.weekdays, function (w) { return DAYS[w.weekday].slice(0, 2); }, function (w) { return w.total_cents; }, api.euro));
        body.appendChild(table(['Weekdag', 'Dagen', 'Tickets', 'Omzet', 'Gemiddeld per dag'], d.weekdays.map(function (w) {
            return [DAYS[w.weekday], w.days, w.tickets, api.euro(w.total_cents), w.days ? api.euro(Math.round(w.total_cents / w.days)) : '—'];
        }), [1, 2, 3, 4]));
    }

    function staff(body, d) {
        body.appendChild(table(['Medewerker', 'Tafels geopend', 'Tickets', 'Omzet', 'Fooien', 'Kortingen', 'Annuleringen', 'Terugbetalingen'], d.staff.map(function (s) {
            return [s.name, s.orders_opened, s.tickets, api.euro(s.sales_cents), api.euro(s.tips_cents), api.euro(s.discount_cents),
                s.void_count + (s.void_count ? ' (' + api.euro(s.voids_cents) + ')' : ''), s.refund_count + (s.refund_count ? ' (' + api.euro(s.refunds_cents) + ')' : '')];
        }), [1, 2, 3, 4, 5]));
        body.appendChild(el('p', 'Wie welke tafel bediende en wat er precies gebeurde, zie je in het tabblad Activiteit.', 'muted small'));
    }

    function payments(body, d) {
        body.appendChild(table(['Betaalwijze', 'Aantal', 'Ontvangen', 'Fooien', 'Terugbetaald'], d.methods.map(function (m) {
            return [METHODS[m.method] || m.method, m.count, api.euro(m.amount_cents), api.euro(m.tips_cents), api.euro(-m.refunds_cents)];
        }), [1, 2, 3, 4]));
        if (d.terminal_unattached.count) {
            body.appendChild(el('p', '⚠ ' + d.terminal_unattached.count + ' terminalbetaling(en) zonder ticket (' + api.euro(d.terminal_unattached.amount_cents) + '): zie Beheer → Toestellen → Betaalterminal.', 'alert printer-alert'));
        }
    }

    function vat(body, d) {
        var tot = d.rates.reduce(function (s, v) { return { net: s.net + v.net_cents, vat: s.vat + v.vat_cents, total: s.total + v.total_cents }; }, { net: 0, vat: 0, total: 0 });
        body.appendChild(table(['Btw-label', 'Tarief', 'Maatstaf (excl.)', 'Btw', 'Totaal (incl.)'], d.rates.map(function (v) {
            return [v.tax_label, (v.tax_rate_basis_points / 100).toString().replace('.', ',') + ' %', api.euro(v.net_cents), api.euro(v.vat_cents), api.euro(v.total_cents)];
        }).concat(d.rates.length ? [['Totaal', '', api.euro(tot.net), api.euro(tot.vat), api.euro(tot.total)]] : []), [2, 3, 4]));
        body.appendChild(el('p', 'Verkoop min terugbetalingen.', 'muted small'));
    }

    // ---- boekhouding en archief
    function renderExport(body) {
        body.textContent = '';
        body.appendChild(el('h3', 'Dagboek voor de boekhouding', 'small-title'));
        body.appendChild(el('p', state.exempt
            ? 'Eén regel per bedrijfsdag: omzet per categorie, ontvangsten per betaalwijze, terugbetalingen, afronding, fooien en het Z-nummer. Voor de penningmeester en de kascontrole.'
            : 'Eén regel per bedrijfsdag: omzet per btw-label (maatstaf en btw), ontvangsten per betaalwijze, terugbetalingen, afronding, fooien en het Z-nummer. Stuur dit naar je boekhouder.', 'muted small'));
        var bar = el('div', null, 'toolbar');
        bar.appendChild(link('Dagboek (CSV/Excel)', url('/api/v1/accounting/daybook', '&format=csv')));
        bar.appendChild(link('Alle tickets in detail (CSV)', url('/api/v1/accounting/detail')));
        body.appendChild(bar);
        var preview = el('div');
        body.appendChild(preview);
        api.get(url('/api/v1/accounting/daybook')).then(function (b) {
            var cats = b.categories || [];
            var head = ['Bedrijfsdag', 'Z', 'Tickets'].concat(cats).concat(['Netto omzet']).concat(b.methods.map(function (m) { return METHODS[m]; })).concat(['Fooien']);
            var nums = [];
            for (var n = 2; n < head.length; n++) { nums.push(n); }
            preview.appendChild(table(head, b.days.map(function (d) {
                return [d.business_date, d.z_number || '—', d.tickets].concat(cats.map(function (c) { return api.euro((d.categories || {})[c] || 0); }))
                    .concat([api.euro(d.net_cents)]).concat(b.methods.map(function (m) { return api.euro(d.payments[m] || 0); })).concat([api.euro(d.tips_cents)]);
            }), nums));
        }, fail);

        body.appendChild(el('h3', 'Archief (bewaarplicht 7 jaar)', 'small-title'));
        body.appendChild(el('p', 'ZIP met alle tickets, Z-rapporten, het journaal met hashketen, kasbewegingen, terminalbetalingen en voorraadbewegingen (CSV + JSON) en een controlebestand. Bewaar elke maand op minstens twee plaatsen buiten de hosting (bv. cloudopslag en een usb-stick).', 'muted small'));
        var abar = el('div', null, 'toolbar');
        var month = document.createElement('select');
        var t = today();
        for (var i = 0; i < 24; i++) {
            var m = new Date(t.getFullYear(), t.getMonth() - i, 1);
            var v = m.getFullYear() + '-' + String(m.getMonth() + 1).padStart(2, '0');
            var o = el('option', m.toLocaleDateString('nl-BE', { month: 'long', year: 'numeric' }));
            o.value = v;
            month.appendChild(o);
        }
        month.selectedIndex = 1;
        var mlink = link('Maand downloaden (ZIP)', '');
        var upd = function () { mlink.href = api.base + '/api/v1/archive/download?location_id=' + state.location + '&period=' + month.value; };
        month.addEventListener('change', upd);
        upd();
        var year = document.createElement('select');
        for (var y = t.getFullYear(); y >= t.getFullYear() - 7; y--) { var yo = el('option', String(y)); yo.value = String(y); year.appendChild(yo); }
        var ylink = link('Jaar downloaden (ZIP)', '');
        var updy = function () { ylink.href = api.base + '/api/v1/archive/download?location_id=' + state.location + '&period=' + year.value; };
        year.addEventListener('change', updy);
        updy();
        [month, mlink, year, ylink].forEach(function (x) { abar.appendChild(x); });
        body.appendChild(abar);
        var status = el('p', '', 'muted small');
        body.appendChild(status);
        api.get('/api/v1/archive/status?location_id=' + state.location).then(function (s) {
            status.textContent = s.last_download ? 'Laatst gedownload: ' + s.last_download.period + ' op ' + String(s.last_download.at).slice(0, 16) + ' UTC door ' + (s.last_download.by || '?') + '.' : 'Nog nooit een archief gedownload.';
        }, function () {});
    }

    function reminder() {
        var box = $('[data-bind="archive-reminder"]');
        if (state.location === 'all') { box.hidden = true; return; }
        api.get('/api/v1/archive/status?location_id=' + state.location).then(function (s) {
            box.hidden = !(s.has_data && !s.downloaded);
            box.textContent = '🗄 Het archief van ' + s.previous_month + ' is nog niet gedownload. Ga naar "Boekhouding & archief" en bewaar het buiten de hosting.';
        }, function () { box.hidden = true; });
    }

    window.HorecaAnalytics = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('reports.view') !== -1; });
            var s = $('[data-bind="an-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name + (l.closed ? ' (gesloten)' : '')); o.value = l.id; s.appendChild(o); });
            // Sprint 17: meerdere vestigingen: ook alles samen.
            if (locations.length > 1) { var all = el('option', 'Alle vestigingen (samen)'); all.value = 'all'; s.appendChild(all); }
            if (!locations.length) { return; }
            if (state.location === null || (state.location === 'all' && locations.length < 2)) { state.location = locations[0].id; }
            s.value = String(state.location);
            if (!state.bound) {
                state.bound = true;
                var p = preset('this-month');
                $('[data-bind="an-from"]').value = p[0];
                $('[data-bind="an-to"]').value = p[1];
                s.addEventListener('change', function () { state.location = s.value === 'all' ? 'all' : parseInt(s.value, 10); reminder(); load(); });
                $('[data-bind="an-preset"]').addEventListener('change', function (ev) {
                    if (ev.target.value === 'custom') { $('[data-bind="an-from"]').focus(); return; }
                    var r = preset(ev.target.value);
                    $('[data-bind="an-from"]').value = r[0];
                    $('[data-bind="an-to"]').value = r[1];
                    load();
                });
                ['an-from', 'an-to'].forEach(function (b) {
                    $('[data-bind="' + b + '"]').addEventListener('change', function () { $('[data-bind="an-preset"]').value = 'custom'; load(); });
                });
                Array.prototype.forEach.call(document.querySelectorAll('[data-bind="an-kinds"] [data-kind]'), function (b) {
                    b.addEventListener('click', function () {
                        state.kind = b.getAttribute('data-kind');
                        Array.prototype.forEach.call(document.querySelectorAll('[data-bind="an-kinds"] [data-kind]'), function (x) { x.classList.toggle('active', x === b); });
                        load();
                    });
                });
            }
            // Niet btw-plichtig: geen tabblad Btw (L1).
            api.get('/api/v1/organization/settings').then(function (o) {
                state.exempt = o.vat_regime === 'exempt';
                var vatTab = document.querySelector('[data-bind="an-kinds"] [data-kind="vat"]');
                if (vatTab) { vatTab.hidden = state.exempt; }
                if (state.exempt && state.kind === 'vat') {
                    vatTab.classList.remove('active');
                    state.kind = 'overview';
                    document.querySelector('[data-bind="an-kinds"] [data-kind="overview"]').classList.add('active');
                }
                reminder();
                load();
            }, function () { reminder(); load(); });
        }
    };
})();
