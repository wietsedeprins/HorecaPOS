/* HorecaPOS - back-office: X/Z-rapporten, tickets, CSV-export en journaalcontrole. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var receipt = window.HorecaReceipt;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, bound: false };

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    function show(node, csvId) {
        var wrap = $('[data-bind="bo-receipt"]');
        wrap.textContent = '';
        wrap.appendChild(node);
        $('[data-bind="bo-receipt-actions"]').hidden = false;
        var csv = $('[data-bind="z-csv"]');
        csv.hidden = !csvId;
        if (csvId) { csv.setAttribute('href', api.base + '/api/v1/reports/z/' + csvId + '/csv'); }
    }

    function listButton(left, right, onClick) {
        var b = el('button', null, 'btn btn-secondary btn-small');
        b.type = 'button';
        b.appendChild(el('span', left));
        b.appendChild(el('span', right));
        b.addEventListener('click', onClick);
        return b;
    }

    function loadZ() {
        return api.get('/api/v1/reports/z?location_id=' + state.location).then(function (d) {
            var box = $('[data-bind="z-list"]');
            box.textContent = '';
            if (!d.reports.length) { box.appendChild(el('p', 'Nog geen dag afgesloten.', 'muted small')); }
            d.reports.forEach(function (z) {
                box.appendChild(listButton('Z #' + z.number + ' · ' + z.business_date, api.euro(z.net_total_cents) + ' · ' + z.sale_count + ' tickets', function () {
                    api.get('/api/v1/reports/z/' + z.id).then(function (r) { show(receipt.report(r), r.id); }, fail);
                }));
            });
        }, fail);
    }

    function loadTickets() {
        var date = $('[data-bind="ticket-date"]').value;
        return api.get('/api/v1/tickets?location_id=' + state.location + (date ? '&date=' + date : '')).then(function (d) {
            var box = $('[data-bind="bo-ticket-list"]');
            box.textContent = '';
            if (!d.tickets.length) { box.appendChild(el('p', 'Geen tickets.', 'muted small')); }
            d.tickets.forEach(function (t) {
                var label = ({ sale: 'Ticket', refund: 'Credit', proforma: 'Pro forma' })[t.type] + ' #' + t.number + ' · ' + t.business_date + ' ' + String(t.issued_at).slice(11, 16);
                box.appendChild(listButton(label, api.euro(t.paid_cents) + ' · ' + t.issued_by, function () {
                    api.get('/api/v1/tickets/' + t.id).then(function (v) { show(receipt.ticket(v), null); }, fail);
                }));
            });
        }, fail);
    }

    /** Controleert de hashketen in delen (blijft onder de 30 s van de hosting). */
    function verify(from, checked) {
        var out = $('[data-bind="journal-result"]');
        out.className = 'muted';
        out.textContent = 'Bezig… (' + checked + ' gecontroleerd)';
        api.post('/api/v1/journal/verify', { location_id: state.location, from_seq: from }).then(function (r) {
            var total = checked + r.checked;
            if (r.status === 'partial') { verify(r.next_from, total); return; }
            if (r.status === 'intact') {
                out.className = 'verify-ok';
                out.textContent = '✓ Journaal intact (' + total + ' registraties).';
            } else {
                out.className = 'verify-fail';
                out.textContent = '✗ Breuk bij registratie ' + r.broken_at + ': ' + r.problem;
            }
        }, function (e) { out.textContent = ''; fail(e); });
    }

    function bind() {
        if (state.bound) { return; }
        state.bound = true;
        $('[data-bind="report-location"]').addEventListener('change', function (ev) { state.location = parseInt(ev.target.value, 10); refresh(); });
        $('[data-action="report-x"]').addEventListener('click', function () {
            api.get('/api/v1/reports/x?location_id=' + state.location).then(function (r) { show(receipt.report(r), null); }, fail);
        });
        $('[data-action="journal-verify"]').addEventListener('click', function () { verify(1, 0); });
        $('[data-action="ticket-load"]').addEventListener('click', loadTickets);
        $('[data-action="bo-print"]').addEventListener('click', function () { receipt.print($('[data-bind="bo-receipt"]').firstChild); });
    }

    function refresh() {
        $('[data-bind="journal-result"]').textContent = '';
        loadZ();
        loadTickets();
    }

    window.HorecaReports = {
        open: function (me, msg) {
            state.msg = msg;
            bind();
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('reports.view') !== -1; });
            var select = $('[data-bind="report-location"]');
            select.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; select.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null || !locations.some(function (l) { return l.id === state.location; })) { state.location = locations[0].id; }
            select.value = String(state.location);
            refresh();
        }
    };
})();
