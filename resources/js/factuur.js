/* HorecaPOS - factuur of creditnota bekijken en afdrukken (Sprint 11). PDF: "Afdrukken" → "Bewaren als PDF". */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var q = new URLSearchParams(window.location.search);
    var id = parseInt(q.get('id') || '', 10);
    var path = (q.get('bron') === 'platform' ? '/api/v1/platform/invoices/' : '/api/v1/billing/invoices/') + id;

    function eur(c) { return (c < 0 ? '-' : '') + '€ ' + (Math.abs(c) / 100).toFixed(2).replace('.', ','); }
    function day(s) { if (!s) { return ''; } var p = String(s).slice(0, 10).split('-'); return p[2] + '/' + p[1] + '/' + p[0]; }
    /** Ondernemingsnummer als 0123.456.789 (opgeslagen als 10 cijfers). */
    function kbo(n) { var d = String(n || '').replace(/\D/g, ''); return d.length === 10 ? d.slice(0, 4) + '.' + d.slice(4, 7) + '.' + d.slice(7) : String(n || ''); }
    function lines(box, parts) { parts.forEach(function (t) { if (t) { box.appendChild(el('div', t)); } }); }
    function party(title, p) {
        var b = el('div', null, 'invoice-party');
        b.appendChild(el('div', title, 'invoice-label'));
        lines(b, [
            p.name + (p.legal_form ? ' ' + p.legal_form : ''),
            p.address, [p.postcode, p.city].filter(Boolean).join(' ') + (p.country && p.country !== 'BE' ? ' (' + p.country + ')' : ''),
            p.company_number ? 'Ondernemingsnummer ' + kbo(p.company_number) : '',
            p.vat_number ? 'Btw ' + p.vat_number : '',
            p.email || '',
        ]);
        return b;
    }

    function render(i) {
        var box = $('[data-bind="invoice"]');
        box.textContent = '';
        var credit = i.kind === 'credit_note';
        document.title = (credit ? 'Creditnota ' : 'Factuur ') + i.number;
        var head = el('div', null, 'invoice-head');
        head.appendChild(el('h1', credit ? 'Creditnota' : 'Factuur'));
        var meta = el('div', null, 'invoice-meta');
        lines(meta, ['Nummer ' + i.number, 'Datum ' + day(i.issued_at), credit && i.credits ? 'Krediteert factuur ' + i.credits : '']);
        head.appendChild(meta);
        box.appendChild(head);
        var parties = el('div', null, 'invoice-parties');
        parties.appendChild(party('Van', i.seller));
        parties.appendChild(party('Aan', i.customer));
        box.appendChild(parties);

        var t = el('table', null, 'table invoice-lines');
        var hr = el('tr');
        var withLines = i.lines && i.lines.length;
        (withLines ? ['Omschrijving', 'Aantal', 'Prijs', 'Bedrag'] : ['Omschrijving', 'Bedrag']).forEach(function (h) { hr.appendChild(el('th', h)); });
        t.appendChild(el('thead')).appendChild(hr);
        var tb = el('tbody');
        if (withLines) {
            // Sprint 16: regels (hardware), bedragen incl. btw.
            i.lines.forEach(function (l) {
                var lr = el('tr');
                lr.appendChild(el('td', l.description));
                lr.appendChild(el('td', String(l.quantity), 'num'));
                lr.appendChild(el('td', eur(l.unit_price_cents), 'num'));
                lr.appendChild(el('td', eur(l.total_cents), 'num'));
                tb.appendChild(lr);
            });
            if (i.vat_mode === 'liable') { tb.appendChild(el('tr')).appendChild(el('td', 'Bedragen incl. btw.', 'muted small')); }
        } else {
            var r = el('tr');
            r.appendChild(el('td', i.description));
            r.appendChild(el('td', eur(i.vat_mode === 'liable' ? i.net_cents : i.total_cents), 'num'));
            tb.appendChild(r);
        }
        t.appendChild(tb);
        box.appendChild(t);

        var sum = el('table', null, 'invoice-totals');
        var add = function (a, b, cls) { var tr = el('tr', null, cls || ''); tr.appendChild(el('td', a)); tr.appendChild(el('td', b, 'num')); sum.appendChild(tr); };
        if (i.vat_mode === 'liable') {
            add('Maatstaf van heffing', eur(i.net_cents));
            add('Btw ' + (i.vat_rate_bp / 100) + ' %', eur(i.vat_cents));
        }
        add('Totaal', eur(i.total_cents), 'invoice-total');
        box.appendChild(sum);

        if (i.vat_mode === 'exempt' && i.seller.exempt_note) { box.appendChild(el('p', i.seller.exempt_note, 'invoice-note')); }
        if (i.note) { box.appendChild(el('p', 'Reden: ' + i.note, 'invoice-note')); }
        if (!credit && i.paid) { box.appendChild(el('p', 'Betaald via Mollie. Je hoeft niets meer te betalen.', 'invoice-note')); }
        if (credit) { box.appendChild(el('p', 'Het bedrag wordt verrekend of terugbetaald.', 'invoice-note')); }
        if (i.credited_by) { box.appendChild(el('p', 'Deze factuur is gecrediteerd met creditnota ' + i.credited_by + '.', 'invoice-note')); }
        if (i.seller.iban) { box.appendChild(el('p', 'IBAN ' + i.seller.iban, 'muted small')); }
        box.hidden = false;
    }

    $('[data-action="print"]').addEventListener('click', function () { window.print(); });
    if (!id) { api.message($('[data-bind="message"]'), 'Geen factuur gekozen.'); return; }
    api.get(path).then(function (d) { render(d.invoice); }, function (err) {
        api.message($('[data-bind="message"]'), err.status === 401 ? 'Meld je eerst aan in Beheer (of Platformbeheer) en open de link opnieuw.' : api.errorText(err));
    });
})();
