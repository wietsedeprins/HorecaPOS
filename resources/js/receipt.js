/* HorecaPOS - kasticket en rapporten in bonopmaak (58 mm, beslissing E13) + afdrukken via de browser. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var METHODS = { cash: 'Cash', card: 'Kaart', voucher: 'Bon', other: 'Overige', tokens: 'Drankkaart' };

    function row(box, left, right, cls) {
        var r = el('div', null, 'r-row' + (cls ? ' ' + cls : ''));
        r.appendChild(el('span', left));
        r.appendChild(el('span', right, 'r-amount'));
        box.appendChild(r);
        return r;
    }

    /** Bedrag zonder €-teken (smalle btw-tabel op 58 mm). */
    function plain(c) { return (c < 0 ? '-' : '') + Math.floor(Math.abs(c) / 100) + ',' + String(Math.abs(c) % 100).padStart(2, '0'); }

    function rate(bp) { return (bp / 100).toFixed(bp % 100 ? 2 : 0).replace('.', ',') + '%'; }

    function dateTime(iso) {
        var t = Date.parse(String(iso).replace(' ', 'T') + 'Z');
        if (isNaN(t)) { return String(iso); }
        var d = new Date(t);
        var p = function (n) { return String(n).padStart(2, '0'); };
        return p(d.getDate()) + '/' + p(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }

    /** @param {object} t ticket uit de API */
    function ticket(t) {
        var box = el('div', null, 'receipt');
        var h = t.header;
        box.appendChild(el('div', h.name, 'r-center r-big'));
        if (h.legal_name && h.legal_name !== h.name) { box.appendChild(el('div', h.legal_name, 'r-center')); }
        if (h.street) { box.appendChild(el('div', h.street, 'r-center')); }
        if (h.postal_code || h.city) { box.appendChild(el('div', ((h.postal_code || '') + ' ' + (h.city || '')).trim(), 'r-center')); }
        if (h.vat_number) { box.appendChild(el('div', 'Btw ' + h.vat_number, 'r-center')); }
        box.appendChild(el('div', t.title, 'r-center r-strong r-gap'));
        box.appendChild(el('div', '#' + t.number + ' · ' + dateTime(t.issued_at), 'r-center'));
        if (t.refund_of) { box.appendChild(el('div', 'Terugbetaling van ticket #' + t.refund_of.number, 'r-center')); }
        if (t.issued_by) { box.appendChild(el('div', 'Bediend door ' + t.issued_by, 'r-center')); }
        if (t.member_number) { box.appendChild(el('div', 'Lid nr ' + t.member_number, 'r-center')); }
        box.appendChild(el('hr'));
        t.lines.forEach(function (l) {
            row(box, l.quantity + '× ' + l.product_name + (l.variant_name ? ' ' + l.variant_name : '') + (l.tax_label ? ' ' + l.tax_label : ''), api.euro(l.gross_cents));
            if (l.modifiers_text) { box.appendChild(el('div', '  ' + l.modifiers_text, 'r-small')); }
            if (l.quantity > 1) { box.appendChild(el('div', '  à ' + api.euro(l.unit_gross_cents), 'r-small')); }
            if (l.discount_cents) { row(box, '  korting', '-' + api.euro(l.discount_cents), 'r-small'); }
        });
        box.appendChild(el('hr'));
        if (t.discount_cents) { row(box, 'Subtotaal', api.euro(t.gross_cents)); row(box, 'Korting', '-' + api.euro(t.discount_cents)); }
        row(box, 'TOTAAL', api.euro(t.total_cents), 'r-strong r-big');
        if (t.rounding_cents) { row(box, 'Afronding cash', api.euro(t.rounding_cents)); row(box, 'Te betalen', api.euro(t.paid_cents), 'r-strong'); }
        t.payments.forEach(function (p) {
            row(box, (p.from_balance ? 'Saldo lid' : (METHODS[p.method] || p.method)) + (p.tokens ? ' (' + p.tokens + ' vakjes)' : ''), api.euro(p.amount_cents));
            if (p.tendered_cents !== null && p.method === 'cash') { row(box, '  gegeven', api.euro(p.tendered_cents), 'r-small'); row(box, '  terug', api.euro(p.change_cents), 'r-small'); }
            if (p.tip_cents) { row(box, '  fooi', api.euro(p.tip_cents), 'r-small'); }
        });
        if (t.reason) { box.appendChild(el('div', 'Reden: ' + t.reason, 'r-small')); }
        if (t.vat.length) {
            box.appendChild(el('hr'));
            var head = el('div', null, 'r-vat r-small r-strong');
            ['Btw', 'Excl.', 'Btw', 'Incl.'].forEach(function (x) { head.appendChild(el('span', x)); });
            box.appendChild(head);
            t.vat.forEach(function (v) {
                var r = el('div', null, 'r-vat r-small');
                [v.tax_label + ' ' + rate(v.tax_rate_basis_points), plain(v.net_cents), plain(v.vat_cents), plain(v.total_cents)].forEach(function (x) { r.appendChild(el('span', x)); });
                box.appendChild(r);
            });
        }
        if (t.disclaimer) { box.appendChild(el('hr')); box.appendChild(el('div', t.disclaimer, 'r-center r-strong r-small')); }
        box.appendChild(el('div', 'Bedankt en tot ziens!', 'r-center r-gap'));
        return box;
    }

    /** @param {object} r X- of Z-rapport uit de API */
    function report(r) {
        var box = el('div', null, 'receipt');
        box.appendChild(el('div', r.kind === 'Z' ? 'Z-RAPPORT #' + r.number : 'X-RAPPORT (tussentijds)', 'r-center r-big r-strong'));
        box.appendChild(el('div', 'Bedrijfsdag ' + r.business_date, 'r-center'));
        box.appendChild(el('div', dateTime(r.generated_at) + (r.created_by ? ' · ' + r.created_by : ''), 'r-center'));
        box.appendChild(el('hr'));
        row(box, 'Verkoop bruto', api.euro(r.sales.gross_cents));
        row(box, 'Kortingen', '-' + api.euro(r.sales.discount_cents));
        row(box, 'Verkoop', api.euro(r.sales.total_cents));
        row(box, 'Terugbetalingen', '-' + api.euro(r.refunds.total_cents));
        row(box, 'NETTO OMZET', api.euro(r.net_total_cents), 'r-strong r-big');
        row(box, 'Afronding cash', api.euro(r.rounding_cents));
        row(box, 'Fooien (buiten omzet)', api.euro(r.tips_cents));
        box.appendChild(el('hr'));
        if (!r.vat_exempt) {
            box.appendChild(el('div', 'Btw', 'r-strong'));
            r.vat.forEach(function (v) { row(box, v.tax_label + ' ' + rate(v.tax_rate_basis_points) + ' excl. ' + api.euro(v.net_cents), 'btw ' + api.euro(v.vat_cents), 'r-small'); });
            if (!r.vat.length) { box.appendChild(el('div', '—', 'r-small')); }
            box.appendChild(el('hr'));
        }
        box.appendChild(el('div', 'Betaalwijzen', 'r-strong'));
        if (r.prepaid_cents) { row(box, 'Voorverkoop drankkaart', api.euro(r.prepaid_cents)); }
        if (r.deposits) {
            row(box, 'Waarborg ontvangen (geen omzet)', api.euro(r.deposits.received_cents));
            row(box, 'Waarborg terug (' + r.deposits.returned_count + ')', '-' + api.euro(r.deposits.returned_cents));
            if (r.deposits.returned_token_cents) { row(box, '  waarvan op saldo leden', r.deposits.returned_tokens + ' vakjes', 'r-small'); }
        }
        r.payments.forEach(function (p) { row(box, (METHODS[p.method] || p.method) + ' (' + (p.tokens !== undefined ? p.tokens + ' vakjes' : p.count) + ')', api.euro(p.amount_cents)); });
        box.appendChild(el('hr'));
        var t = r.tickets;
        row(box, 'Verkooptickets', t.sale.count + (t.sale.count ? ' (#' + t.sale.first + '–' + t.sale.last + ')' : ''));
        row(box, 'Terugbetalingen', t.refund.count + (t.refund.count ? ' (#' + t.refund.first + '–' + t.refund.last + ')' : ''));
        row(box, 'Pro forma', String(t.proforma.count));
        row(box, 'Annuleringen', r.voids.count + ' · ' + api.euro(r.voids.amount_cents));
        row(box, 'Storting / opname', api.euro(r.cash_movements.paid_in) + ' / ' + api.euro(r.cash_movements.paid_out));
        if (r.cash_movements.deposit_return) { row(box, 'Waarborg cash terug', api.euro(r.cash_movements.deposit_return)); }
        row(box, 'Lade zonder verkoop', String(r.cash_movements.no_sale));
        if (r.drawers.length) {
            box.appendChild(el('hr'));
            box.appendChild(el('div', 'Kassalades', 'r-strong'));
            r.drawers.forEach(function (d) {
                row(box, d.device + ' verwacht', api.euro(d.expected_cents), 'r-small');
                row(box, '  geteld / verschil', api.euro(d.counted_cents) + ' / ' + api.euro(d.difference_cents), 'r-small' + (d.difference_cents ? ' r-strong' : ''));
            });
        }
        if (r.kind === 'X') {
            box.appendChild(el('hr'));
            row(box, 'Open bestellingen', String(r.open_orders));
            row(box, 'Open lades', String(r.open_drawers));
        }
        box.appendChild(el('div', 'Journaal ' + r.from_seq + '–' + r.to_seq, 'r-center r-small r-gap'));
        return box;
    }

    /** Drukt één bon af via het printvenster van de browser (58 mm). */
    function print(node) {
        var area = document.querySelector('[data-bind="print-area"]');
        if (!area) {
            area = el('div', null, 'print-area');
            area.setAttribute('data-bind', 'print-area');
            document.body.appendChild(area);
        }
        area.textContent = '';
        area.appendChild(node.cloneNode(true));
        window.print();
    }

    window.HorecaReceipt = { ticket: ticket, report: report, print: print, methods: METHODS };
})();
