/* HorecaPOS - back-office: abonnement (Sprint 10). Proef, betalen via Mollie, opzeggen. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null };
    var LABEL = {
        free: 'Gratis', trial: 'Proefperiode', active: 'Actief', past_due: 'Betaling uitgebleven',
        read_only: 'Alleen lezen', cancelled: 'Opgezegd', blocked: 'Geblokkeerd'
    };

    function date(at) {
        if (!at) { return '—'; }
        var t = Date.parse(String(at).replace(' ', 'T') + 'Z');
        return isNaN(t) ? '—' : new Date(t).toLocaleDateString('nl-BE', { day: 'numeric', month: 'long', year: 'numeric' });
    }

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    function explain(v) {
        switch (v.status) {
        case 'free': return 'Je vereniging gebruikt HorecaPOS gratis.';
        case 'trial': return 'Je proefperiode loopt tot ' + date(v.trial_ends_at) + '. Start het abonnement om daarna gewoon verder te werken.';
        case 'active': return v.cancelled_at ? 'Opgezegd: je kunt HorecaPOS gebruiken tot ' + date(v.paid_until || v.trial_ends_at) + '.' : 'Betaald tot ' + date(v.paid_until) + '. Mollie int elke maand ' + api.euro(v.price_cents) + ' via domiciliëring.';
        case 'past_due': return 'De betaling is nog niet binnen. Je kunt HorecaPOS gewoon gebruiken tot ' + date(v.grace_until) + '. Betaal opnieuw om problemen te vermijden.';
        case 'read_only': return 'Het abonnement is niet in orde: je kunt alles bekijken en exporteren, maar niets wijzigen en de kassa niet gebruiken. Start het abonnement om verder te werken.';
        case 'cancelled': return 'Opgezegd. Je kunt je gegevens nog bekijken en exporteren tot ' + date(v.delete_after) + '; daarna worden ze verwijderd.';
        case 'blocked': return 'Je vereniging is geblokkeerd. Neem contact op.';
        default: return '';
        }
    }

    function render(v) {
        var b = $('[data-bind="bi-body"]');
        b.textContent = '';
        var kpi = el('div', null, 'kpi-grid');
        [['Status', LABEL[v.status] || v.status], ['Prijs', api.euro(v.monthly_cents || v.price_cents) + ' per maand'], ['Proef tot', date(v.trial_ends_at)], ['Betaald tot', date(v.paid_until)]].forEach(function (k) {
            var t = el('div', null, 'kpi');
            t.appendChild(el('div', k[0], 'kpi-label'));
            t.appendChild(el('div', k[1], 'kpi-value'));
            kpi.appendChild(t);
        });
        b.appendChild(kpi);
        b.appendChild(el('p', explain(v)));
        // Sprint 17: opbouw van de maandprijs (abonnement, extra vestigingen, QR-module per vestiging).
        if (v.status !== 'free' && v.parts && v.parts.length > 1) {
            var ul = el('ul', null, 'small');
            v.parts.forEach(function (p) { ul.appendChild(el('li', p.description + ': ' + api.euro(p.amount_cents))); });
            b.appendChild(el('p', 'Opbouw van de maandprijs:', 'small'));
            b.appendChild(ul);
        }
        if (v.locations) {
            b.appendChild(el('p', 'Vestigingen: ' + v.locations.active + ' actief. De eerste zit in het abonnement'
                + (v.locations.complimentary ? '; extra vestigingen zijn voor jullie gratis.' : '; elke extra vestiging kost ' + api.euro(v.locations.price_cents) + ' per maand.')
                + ' Beheer ze bij Instellingen → Vestigingen.', 'muted small'));
        }
        if (v.next_payment) { b.appendChild(el('p', 'Volgende betaling: ' + api.euro(v.next_payment.amount_cents) + ' op ' + date(v.next_payment.date) + '.', 'small')); }
        if (!v.configured && v.status !== 'free') { b.appendChild(el('p', 'Betalen via Mollie is op deze server nog niet ingesteld.', 'muted small')); }
        if (v.test_mode && v.status !== 'free') { b.appendChild(el('p', '⚠ Testmodus: er gaat geen echt geld over.', 'muted small')); }
        var bar = el('div', null, 'toolbar');
        if (v.configured && v.status !== 'free' && v.status !== 'blocked' && !v.subscribed) {
            var go = el('button', v.status === 'read_only' || v.status === 'cancelled' ? 'Abonnement opnieuw starten' : 'Abonnement starten (' + api.euro(v.price_cents) + '/maand)', 'btn');
            go.type = 'button';
            go.addEventListener('click', function () {
                api.post('/api/v1/billing/start').then(function (r) { window.location.href = r.checkout_url; }, fail);
            });
            bar.appendChild(go);
        }
        if (v.subscribed) {
            var stop = el('button', 'Opzeggen', 'btn btn-danger');
            stop.type = 'button';
            stop.addEventListener('click', function () {
                var c = window.prompt('Opzeggen? Je kunt verder werken tot het einde van de betaalde maand; daarna kun je je gegevens nog 90 dagen bekijken en exporteren.\n\nTyp OPZEGGEN om te bevestigen.', '');
                if (c === null) { return; }
                api.post('/api/v1/billing/cancel', { confirm: c.trim() }).then(function (n) { api.message(state.msg, 'Abonnement opgezegd.', true); render(n); }, fail);
            });
            bar.appendChild(stop);
        }
        b.appendChild(bar);
        renderModules(b, v);
        renderSupport(b);
        renderData(b);
        b.appendChild(el('p', 'Betalen gaat via Mollie: de eerste keer met Bancontact of kaart, daarna automatisch per domiciliëring. Je gegevens worden nooit gewist zonder dat je opzegt.', 'muted small'));
        if (v.payments.length) {
            b.appendChild(el('h4', 'Betalingen'));
            var t = el('table', null, 'table');
            var tb = el('tbody');
            v.payments.forEach(function (p) {
                var tr = el('tr');
                [date(p.paid_at || p.created_at), p.type === 'first' ? 'eerste betaling' : 'maandbetaling', api.euro(p.amount_cents), { paid: 'betaald', failed: 'mislukt', canceled: 'geannuleerd', expired: 'verlopen' }[p.status] || 'bezig'].forEach(function (c) { tr.appendChild(el('td', c)); });
                tb.appendChild(tr);
            });
            t.appendChild(tb);
            var w = el('div', null, 'table-wrap');
            w.appendChild(t);
            b.appendChild(w);
        }
        if (v.status !== 'free') { renderInvoices(b, v); }
    }

    /** Sprint 14: module QR-bestellen. */
    function renderModules(b, v) {
        var m = v.modules && v.modules.qr;
        if (!m) { return; }
        b.appendChild(el('h4', 'Module QR-bestellen'));
        b.appendChild(el('p', 'Gasten bestellen zelf via de QR-code op hun tafel; de bediening bevestigt aan de kassa. ' + api.euro(m.price_cents) + ' per maand bovenop het abonnement.', 'small'));
        var line;
        if (m.complimentary) {
            line = 'Gratis voor je vereniging.';
        } else if (m.subscribed) {
            line = 'Genomen. Mollie int elke maand ' + api.euro(v.monthly_cents) + ' (abonnement + module).';
        } else if (m.active && m.until) {
            line = 'Opgezegd: werkt nog tot ' + date(m.until) + '.';
        } else if (m.in_trial) {
            line = 'Inbegrepen in je proefperiode. Neem de module als je ze daarna wilt blijven gebruiken.';
        } else {
            line = 'Niet genomen.';
        }
        b.appendChild(el('p', line));
        if (!m.complimentary && v.status !== 'free' && v.status !== 'blocked') {
            var btn = el('button', m.subscribed ? 'Module opzeggen' : 'Module nemen (' + api.euro(m.price_cents) + '/maand)', m.subscribed ? 'btn btn-secondary' : 'btn');
            btn.type = 'button';
            btn.addEventListener('click', function () {
                var on = !m.subscribed;
                if (!window.confirm(on ? 'Module QR-bestellen nemen? Het maandbedrag stijgt met ' + api.euro(m.price_cents) + ' vanaf de volgende betaling.' : 'Module QR-bestellen opzeggen? Ze werkt nog tot het einde van de betaalde periode.')) { return; }
                api.post('/api/v1/billing/modules/qr', { on: on }).then(function (n) { api.message(state.msg, on ? 'Module genomen.' : 'Module opgezegd.', true); render(n); }, fail);
            });
            var bar = el('div', null, 'toolbar');
            bar.appendChild(btn);
            b.appendChild(bar);
        }
    }

    /** Sprint 11: facturatiegegevens en facturen. */
    function renderInvoices(b, v) {
        var box = el('div');
        b.appendChild(el('h4', 'Facturen'));
        b.appendChild(box);
        api.get('/api/v1/billing/invoices').then(function (d) {
            box.textContent = '';
            if (!d.enabled) {
                box.appendChild(el('p', 'Facturen worden nog niet uitgereikt; je betalingen staan hierboven als betalingsbewijs.', 'muted small'));
            } else if (!d.invoices.length) {
                box.appendChild(el('p', 'Nog geen facturen. Na elke betaling komt hier een factuur (ook per e-mail).', 'muted small'));
            } else {
                var t = el('table', null, 'table');
                var tb = el('tbody');
                d.invoices.forEach(function (i) {
                    var tr = el('tr');
                    [i.number, i.kind === 'invoice' ? 'factuur' : 'creditnota', date(i.issued_at), api.euro(i.total_cents)].forEach(function (c) { tr.appendChild(el('td', c)); });
                    var td = el('td');
                    var a = el('a', 'Bekijken / PDF');
                    a.href = api.base + '/factuur?id=' + i.id;
                    a.target = '_blank';
                    a.rel = 'noopener';
                    td.appendChild(a);
                    tr.appendChild(td);
                    tb.appendChild(tr);
                });
                t.appendChild(tb);
                var w = el('div', null, 'table-wrap');
                w.appendChild(t);
                box.appendChild(w);
            }
            // Facturatiegegevens (komen op volgende facturen; bestaande facturen veranderen niet).
            var c = d.customer;
            var f = el('form', null, 'form');
            f.appendChild(el('p', 'Facturatiegegevens van je vereniging (voor volgende facturen):', 'small'));
            [['billing_name', 'Officiële naam (bv. … vzw)', c.name, 150], ['billing_address', 'Straat en nummer', c.address, 200], ['billing_postcode', 'Postcode', c.postcode, 12],
                ['billing_city', 'Gemeente', c.city, 100], ['billing_company_number', 'Ondernemingsnummer (optioneel)', c.company_number, 20], ['billing_vat_number', 'Btw-nummer (alleen als btw-plichtig)', c.vat_number, 20]].forEach(function (x) {
                var l = el('label', x[1]);
                var i = document.createElement('input');
                i.name = x[0];
                i.maxLength = x[3];
                i.value = x[2] || '';
                l.appendChild(i);
                f.appendChild(l);
            });
            var s = el('button', 'Facturatiegegevens bewaren', 'btn btn-small btn-secondary');
            s.type = 'submit';
            f.appendChild(s);
            f.addEventListener('submit', function (ev) {
                ev.preventDefault();
                api.put('/api/v1/billing/details', api.formData(f)).then(function () { api.message(state.msg, 'Facturatiegegevens bewaard.', true); }, fail);
            });
            box.appendChild(f);
        }, function () { box.textContent = ''; });
    }

    /** Tijdelijke toegang (24 uur, alleen lezen) voor de beheerder van HorecaPOS, bij een vraag om hulp. */
    function renderSupport(b) {
        var box = el('div');
        b.appendChild(el('h4', 'Ondersteuning'));
        b.appendChild(box);
        api.get('/api/v1/support').then(function (s) {
            box.textContent = '';
            if (s.grant) {
                box.appendChild(el('p', 'De beheerder van HorecaPOS mag tot ' + date(s.grant.expires_at) + ' meekijken (alleen lezen: toestellen, printers, recente handelingen; geen tickets of bedragen).', 'small'));
                var stop = el('button', 'Toegang intrekken', 'btn btn-small btn-secondary');
                stop.type = 'button';
                stop.addEventListener('click', function () { api.del('/api/v1/support').then(function () { api.message(state.msg, 'Toegang ingetrokken.', true); load(); }, fail); });
                box.appendChild(stop);
            } else {
                box.appendChild(el('p', 'Heb je hulp nodig? Geef de beheerder van HorecaPOS ' + s.hours + ' uur leestoegang tot een beperkt overzicht (toestellen, printers, recente handelingen). Je kunt het altijd intrekken; alles staat in je audit-log.', 'muted small'));
                var give = el('button', 'Toegang geven (' + s.hours + ' uur)', 'btn btn-small');
                give.type = 'button';
                give.addEventListener('click', function () {
                    var why = window.prompt('Waarmee heb je hulp nodig? (optioneel)', '');
                    if (why === null) { return; }
                    api.post('/api/v1/support', { reason: why }).then(function () { api.message(state.msg, 'Toegang gegeven voor 24 uur.', true); load(); }, fail);
                });
                box.appendChild(give);
            }
        }, function () { box.textContent = ''; });
    }

    /** Volledige export (ZIP) en nulstelling van de kassagegevens. */
    function renderData(b) {
        b.appendChild(el('h4', 'Je gegevens'));
        b.appendChild(el('p', 'Download op elk moment alle gegevens van je vereniging (ZIP, zonder wachtwoorden of sleutels). Ook na een opzegging, tot de gegevens verwijderd worden.', 'muted small'));
        var a = el('a', 'Alles exporteren (ZIP)', 'btn btn-small btn-secondary');
        a.href = api.base + '/api/v1/organization/export';
        a.setAttribute('download', '');
        b.appendChild(a);
        var reset = el('button', 'Kassagegevens wissen…', 'btn btn-small btn-danger');
        reset.type = 'button';
        reset.addEventListener('click', function () {
            var name = window.prompt('Wist ALLE bestellingen, tickets, betalingen, Z-rapporten, kassalades en voorraadbewegingen. Catalogus, personeel en instellingen blijven.\n\nDownload eerst de export (verplicht, max. 24 uur oud).\n\nTyp de naam van je vereniging om te bevestigen:', '');
            if (!name) { return; }
            var pw = window.prompt('Je wachtwoord:', '');
            if (!pw) { return; }
            api.post('/api/v1/organization/reset', { confirm: name, password: pw }).then(function () { api.message(state.msg, 'Kassagegevens gewist. De kassa begint opnieuw bij ticket 1.', true); }, fail);
        });
        b.appendChild(document.createTextNode(' '));
        b.appendChild(reset);
    }

    function load() {
        api.get('/api/v1/billing').then(function (v) { render(v); banner(v); }, fail);
    }

    function banner(v) {
        var a = $('[data-bind="billing-alert"]');
        var show = ['trial', 'past_due', 'read_only', 'cancelled', 'blocked'].indexOf(v.status) !== -1;
        a.hidden = !show;
        a.textContent = show ? 'Abonnement: ' + (LABEL[v.status] || v.status) + '. ' + explain(v) : '';
    }

    window.HorecaBilling = {
        open: function (me, msg) {
            state.msg = msg;
            if (new URLSearchParams(window.location.search).get('abonnement') === 'terug') {
                window.history.replaceState(null, '', window.location.pathname);
                api.message(msg, 'Terug van Mollie. Is de betaling gelukt, dan staat het abonnement hieronder op "Actief".', true);
            }
            load();
        },
        banner: function (isOwner) {
            if (!isOwner) { return; }
            api.get('/api/v1/billing').then(banner, function () {});
        }
    };
})();
