/* HorecaPOS - Beheer → Vereniging → Leden (Sprint 12): ledenlijst, import/export, lidkaarten, saldo, rapport. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var S = { box: null, canManage: false, msg: null, filter: 'all', q: '', settings: null, selected: {} };

    function fail(err) { api.message(S.msg, api.errorText(err)); }
    function ok(text) { api.message(S.msg, text, true); }
    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }
    function day(s) { if (!s) { return '—'; } var p = String(s).slice(0, 10).split('-'); return p[2] + '/' + p[1] + '/' + p[0]; }
    function input(name, value, attrs) {
        var i = document.createElement('input');
        i.name = name;
        i.value = value === null || value === undefined ? '' : String(value);
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }
    function labeled(text, control) { var l = el('label', text); l.appendChild(control); return l; }
    function table(head, rows) {
        var w = el('div', null, 'table-wrap');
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
        w.appendChild(t);
        return w;
    }
    function statusText(m) {
        if (m.status === 'left') { return 'uitgeschreven'; }
        if (m.valid) { return 'geldig'; }
        return m.valid_until ? 'verlopen' : 'geen lidgeld';
    }

    // ---------------------------------------------------------------- lijst

    function render() {
        var b = S.box;
        b.textContent = '';
        api.get('/api/v1/members/settings').then(function (s) {
            S.settings = s;
            b.appendChild(el('p', 'Leden met zo weinig mogelijk gegevens. Seizoen tot ' + s.season_end.split('-').reverse().join('/') + '. Na 2 jaar zonder lidmaatschap worden leden vanzelf geanonimiseerd.', 'muted small'));
            if (S.canManage) { renderSettings(b, s); }
            var bar = el('div', null, 'toolbar');
            var f = document.createElement('select');
            [['all', 'Alle leden'], ['valid', 'Geldig'], ['expiring', 'Verloopt binnen 30 dagen'], ['expired', 'Verlopen of uitgeschreven']].forEach(function (o) { var op = el('option', o[1]); op.value = o[0]; f.appendChild(op); });
            f.value = S.filter;
            f.addEventListener('change', function () { S.filter = f.value; loadList(); });
            var search = input('q', S.q, { type: 'search', placeholder: 'Naam of lidnummer', autocomplete: 'off' });
            var timer = null;
            search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { S.q = search.value; loadList(); }, 250); });
            bar.appendChild(f);
            bar.appendChild(search);
            if (S.canManage) {
                bar.appendChild(button('+ Nieuw lid', '', function () { edit(null); }));
                bar.appendChild(button('CSV importeren', 'btn-secondary', importDialog));
                var exp = el('a', 'CSV exporteren', 'btn btn-small btn-secondary');
                exp.href = api.base + '/api/v1/members/export';
                exp.setAttribute('download', '');
                bar.appendChild(exp);
                bar.appendChild(button('Lidkaarten afdrukken', 'btn-secondary', printCards));
            }
            b.appendChild(bar);
            b.appendChild(el('div', null)).setAttribute('data-bind', 'mb-list');
            b.appendChild(el('div', null)).setAttribute('data-bind', 'mb-report');
            loadList();
            loadReport();
        }, fail);
    }

    function renderSettings(b, s) {
        var form = el('form', null, 'form inline-form');
        var req = input('members_required', '', { type: 'checkbox' });
        req.checked = s.members_required;
        var dig = input('digital_tokens', '', { type: 'checkbox' });
        dig.checked = s.digital_tokens;
        var season = input('season_end', s.season_end.split('-').reverse().join('/'), { maxlength: 5, inputmode: 'numeric', size: 5, placeholder: '31/08' });
        var l1 = el('label', ' Ledenprijs alleen met een gekozen lid (geen anonieme knop "Lid")', 'inline');
        l1.insertBefore(req, l1.firstChild);
        var l2 = el('label', ' Digitale drankkaart: vakjes op het saldo van het lid', 'inline');
        l2.insertBefore(dig, l2.firstChild);
        form.appendChild(labeled('Einde seizoen (dag/maand) ', season));
        form.appendChild(l1);
        form.appendChild(l2);
        var save = el('button', 'Bewaren', 'btn btn-small btn-secondary');
        save.type = 'submit';
        form.appendChild(save);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var p = season.value.trim().split(/[\/.-]/);
            var mmdd = p.length === 2 ? String(p[1]).padStart(2, '0') + '-' + String(p[0]).padStart(2, '0') : '';
            api.put('/api/v1/members/settings', { members_required: req.checked, digital_tokens: dig.checked, season_end: mmdd }).then(function () { ok('Instellingen bewaard.'); render(); }, fail);
        });
        b.appendChild(form);
    }

    function loadList() {
        var box = S.box.querySelector('[data-bind="mb-list"]');
        api.get('/api/v1/members?filter=' + S.filter + '&q=' + encodeURIComponent(S.q)).then(function (d) {
            box.textContent = '';
            var digital = S.settings.digital_tokens;
            if (!d.members.length) { box.appendChild(el('p', 'Geen leden gevonden.', 'muted')); return; }
            box.appendChild(el('p', d.members.length + ' leden', 'small'));
            box.appendChild(table(['', 'Nr', 'Naam', 'Lid tot', 'Status'].concat(digital ? ['Saldo'] : []).concat(['Kaart', '']), d.members.map(function (m) {
                var pick = input('pick', '', { type: 'checkbox' });
                pick.checked = !!S.selected[m.id];
                pick.addEventListener('change', function () { if (pick.checked) { S.selected[m.id] = true; } else { delete S.selected[m.id]; } });
                var acts = el('span', null, 'actions');
                if (S.canManage) {
                    acts.appendChild(button('Wijzigen', 'btn-secondary', function () { edit(m); }));
                    if (digital) { acts.appendChild(button('Saldo', 'btn-secondary', function () { tokens(m); })); }
                    if (m.status === 'active') { acts.appendChild(button('Uitschrijven', 'btn-secondary', function () { if (window.confirm(m.first_name + ' ' + m.last_name + ' uitschrijven?')) { api.post('/api/v1/members/' + m.id + '/leave').then(function () { ok('Uitgeschreven.'); loadList(); }, fail); } })); }
                    acts.appendChild(button('Anonimiseren', 'btn-danger', function () {
                        if (window.confirm('Naam en contactgegevens van ' + m.first_name + ' ' + m.last_name + ' definitief wissen? Tickets en rapporten blijven kloppen.')) {
                            api.post('/api/v1/members/' + m.id + '/anonymize').then(function () { ok('Geanonimiseerd.'); loadList(); }, fail);
                        }
                    }));
                }
                return [pick, m.number, m.first_name + ' ' + m.last_name, day(m.valid_until), statusText(m)].concat(digital ? [m.token_balance + ' vakjes'] : []).concat([m.has_card ? 'ja' : '—', acts]);
            })));
        }, fail);
    }

    // ---------------------------------------------------------------- wijzigen, saldo, kaarten, import

    function edit(m) {
        var box = S.box.querySelector('[data-bind="mb-list"]');
        box.textContent = '';
        var f = el('form', null, 'form');
        f.appendChild(el('h4', m ? 'Lid ' + m.number + ' wijzigen' : 'Nieuw lid'));
        var fields = {
            first_name: input('first_name', m && m.first_name, { required: 'required', maxlength: 60 }),
            last_name: input('last_name', m && m.last_name, { required: 'required', maxlength: 80 }),
            number: input('number', m && m.number, { inputmode: 'numeric', placeholder: 'automatisch' }),
            valid_until: input('valid_until', m && m.valid_until, { type: 'date' }),
            email: input('email', m && m.email, { type: 'email', maxlength: 190 }),
            phone: input('phone', m && m.phone, { maxlength: 30 }),
            birth_year: input('birth_year', m && m.birth_year, { inputmode: 'numeric', maxlength: 4 }),
            note: input('note', m && m.note, { maxlength: 300 })
        };
        [['first_name', 'Voornaam'], ['last_name', 'Naam'], ['number', 'Lidnummer'], ['valid_until', 'Lid tot (leeg = nog geen lidgeld)'], ['email', 'E-mail (optioneel)'],
            ['phone', 'Telefoon (optioneel)'], ['birth_year', 'Geboortejaar (optioneel, voor jeugdleden)'], ['note', 'Notitie (optioneel)']].forEach(function (x) { f.appendChild(labeled(x[1], fields[x[0]])); });
        var bar = el('div', null, 'toolbar');
        var save = el('button', 'Bewaren', 'btn');
        save.type = 'submit';
        bar.appendChild(save);
        bar.appendChild(button('Annuleren', 'btn-secondary', loadList));
        if (m) { bar.appendChild(button('Nieuwe lidkaart (oude werkt niet meer)', 'btn-secondary', function () { api.post('/api/v1/members/' + m.id + '/card').then(function () { ok('Nieuwe code; druk de kaart opnieuw af.'); }, fail); })); }
        f.appendChild(bar);
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var p = {};
            Object.keys(fields).forEach(function (k) { p[k] = fields[k].value.trim() || null; });
            p.number = p.number ? parseInt(p.number, 10) : null;
            p.birth_year = p.birth_year ? parseInt(p.birth_year, 10) : null;
            (m ? api.put('/api/v1/members/' + m.id, p) : api.post('/api/v1/members', p)).then(function () { ok('Bewaard.'); loadList(); loadReport(); }, fail);
        });
        box.appendChild(f);
    }

    function tokens(m) {
        api.get('/api/v1/members/' + m.id).then(function (d) {
            var box = S.box.querySelector('[data-bind="mb-list"]');
            box.textContent = '';
            box.appendChild(el('h4', 'Saldo van ' + m.first_name + ' ' + m.last_name + ': ' + d.member.token_balance + ' vakjes'));
            var KIND = { topup: 'opgeladen', payment: 'betaald', refund: 'terugbetaling', correction: 'correctie' };
            box.appendChild(table(['Wanneer', 'Wat', 'Vakjes', 'Saldo', 'Ticket', 'Reden'], d.movements.map(function (x) {
                return [x.created_at.slice(0, 16), KIND[x.kind] || x.kind, (x.tokens > 0 ? '+' : '') + x.tokens, x.balance_after, x.ticket_number ? '#' + x.ticket_number : '', x.reason || ''];
            })));
            var bar = el('div', null, 'toolbar');
            bar.appendChild(button('Correctie…', '', function () {
                var n = parseInt(window.prompt('Aantal vakjes erbij (bv. 10) of eraf (bv. -5):', '') || '', 10);
                if (!n) { return; }
                var r = window.prompt('Reden (bv. "papieren kaart omgezet" of "saldo cash terugbetaald"):', '');
                if (!r) { return; }
                api.post('/api/v1/members/' + m.id + '/tokens', { tokens: n, reason: r }).then(function () { ok('Saldo aangepast.'); tokens(m); loadReport(); }, fail);
            }));
            bar.appendChild(button('Terug naar de lijst', 'btn-secondary', loadList));
            box.appendChild(bar);
        }, fail);
    }

    function printCards() {
        var ids = Object.keys(S.selected);
        if (!ids.length) { fail({ message: 'Vink eerst de leden aan waarvoor je een kaart wilt afdrukken.' }); return; }
        window.open(api.base + '/lidkaarten?ids=' + ids.join(','), '_blank', 'noopener');
    }

    function importDialog() {
        var box = S.box.querySelector('[data-bind="mb-list"]');
        box.textContent = '';
        box.appendChild(el('h4', 'Leden importeren (CSV)'));
        box.appendChild(el('p', 'Een bestand uit Excel ("Opslaan als CSV") met een kopregel. Nodig: voornaam en naam. Optioneel: lidnummer, e-mail, telefoon, geboortejaar, lid tot (31/08/2027), lid sinds. Een bestaand lidnummer wordt bijgewerkt.', 'muted small'));
        var file = input('csv', '', { type: 'file', accept: '.csv,text/csv' });
        box.appendChild(file);
        var out = el('div');
        box.appendChild(out);
        var csv = null;
        var send = function (apply) {
            api.post('/api/v1/members/import', { csv: csv, apply: apply }).then(function (r) {
                out.textContent = '';
                if (apply) { ok(r.created + ' nieuwe leden, ' + r.updated + ' bijgewerkt.'); loadList(); loadReport(); return; }
                out.appendChild(el('p', r.count + ' leden gelezen' + (r.errors.length ? ', ' + r.errors.length + ' fouten (er wordt niets ingelezen zolang er fouten zijn):' : '.')));
                if (r.errors.length) { var ul = el('ul'); r.errors.forEach(function (e) { ul.appendChild(el('li', e)); }); out.appendChild(ul); }
                out.appendChild(table(['Actie', 'Nr', 'Voornaam', 'Naam', 'Lid tot'], r.rows.map(function (x) { return [x.action, x.number || 'auto', x.first_name, x.last_name, x.valid_until || '']; })));
                if (!r.errors.length && r.count) { out.appendChild(button('Inlezen (' + r.count + ')', '', function () { send(true); })); }
            }, fail);
        };
        file.addEventListener('change', function () {
            var f = file.files && file.files[0];
            if (!f) { return; }
            if (f.size > 1000000) { fail({ message: 'Het bestand is te groot (max. 1 MB).' }); return; }
            var rd = new FileReader();
            rd.onload = function () { csv = String(rd.result); send(false); };
            rd.readAsText(f, 'utf-8');
        });
        box.appendChild(button('Terug naar de lijst', 'btn-secondary', loadList));
    }

    // ---------------------------------------------------------------- rapport (Q7)

    function loadReport() {
        var box = S.box.querySelector('[data-bind="mb-report"]');
        if (!box) { return; }
        api.get('/api/v1/members/report').then(function (r) {
            box.textContent = '';
            box.appendChild(el('h4', 'Overzicht'));
            var kpi = el('div', null, 'kpi-grid');
            [['Geldige leden', r.counts.valid], ['Verloopt binnen 30 dagen', r.counts.expiring], ['Verlopen', r.counts.expired], ['Uitgeschreven', r.counts.left]].concat(
                S.settings.digital_tokens ? [['Openstaand saldo', r.balance.tokens + ' vakjes' + (r.balance.value_cents !== null ? ' (' + api.euro(r.balance.value_cents) + ')' : '')]] : []).forEach(function (k) {
                var t = el('div', null, 'kpi');
                t.appendChild(el('div', k[0], 'kpi-label'));
                t.appendChild(el('div', String(k[1]), 'kpi-value'));
                kpi.appendChild(t);
            });
            box.appendChild(kpi);
            if (S.settings.digital_tokens) { box.appendChild(el('p', 'Het openstaande saldo is geld dat de vereniging de leden nog verschuldigd is (vooruitbetaalde vakjes).', 'muted small')); }
            box.appendChild(el('h4', 'Lidgeld per seizoen'));
            box.appendChild(table(['Seizoen tot', 'Betaald', 'Bedrag'], r.fees.map(function (f) { return [day(f.season_end), f.count, api.euro(f.amount_cents)]; })));
            box.appendChild(el('h4', 'Verkoop aan ledenprijs per maand'));
            box.appendChild(table(['Maand', 'Bedrag'], r.member_sales.map(function (x) { return [x.month, api.euro(x.amount_cents)]; })));
            box.appendChild(el('h4', 'Geldige leden op het einde van de maand'));
            box.appendChild(table(['Maand', 'Leden'], r.months.map(function (x) { return [x.month, x.members]; })));
        }, function () {});
    }

    window.HorecaMembers = {
        render: function (box, canManage, msg) { S.box = box; S.canManage = canManage; S.msg = msg; render(); }
    };
})();
