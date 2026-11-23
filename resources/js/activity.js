/* HorecaPOS - back-office: activiteit (E). Wie deed wat, wie bediende welke tafel, tijdlijn per tafel. Sprint 8. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, view: 'served', bound: false };
    var STATUS = { open: 'open', closed: 'afgerekend', cancelled: 'geannuleerd', merged: 'samengevoegd' };

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }

    /** UTC uit de database → lokale datum en tijd. */
    function local(at, withDate) {
        var t = Date.parse(String(at).replace(' ', 'T') + 'Z');
        if (isNaN(t)) { return ''; }
        var d = new Date(t);
        return (withDate ? d.toLocaleDateString('nl-BE', { day: '2-digit', month: '2-digit' }) + ' ' : '') + d.toLocaleTimeString('nl-BE', { hour: '2-digit', minute: '2-digit' });
    }

    function query(path) {
        var q = '?location_id=' + state.location + '&from=' + $('[data-bind="ac-from"]').value + '&to=' + $('[data-bind="ac-to"]').value;
        var u = $('[data-bind="ac-user"]').value;
        var t = $('[data-bind="ac-table"]').value.trim();
        var g = $('[data-bind="ac-group"]').value;
        if (u) { q += '&user_id=' + u; }
        if (t) { q += '&table=' + encodeURIComponent(t); }
        if (g && path === '/api/v1/activity') { q += '&group=' + g; }
        return path + q;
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
        if (!rows.length) { var e = el('tr'); var td = el('td', 'Niets gevonden.', 'muted'); td.colSpan = head.length; e.appendChild(td); tb.appendChild(e); }
        t.appendChild(tb);
        wrap.appendChild(t);
        return wrap;
    }

    function openButton(uuid, text) {
        var b = el('button', text, 'btn btn-small btn-secondary');
        b.type = 'button';
        b.addEventListener('click', function () { timeline(uuid); });
        return b;
    }

    function search() {
        var body = $('[data-bind="ac-body"]');
        body.textContent = '';
        body.appendChild(el('p', 'Bezig met zoeken…', 'muted'));
        if (state.view === 'served') {
            api.get(query('/api/v1/activity/served')).then(function (d) {
                body.textContent = '';
                body.appendChild(table(['Geopend', 'Tafel', 'Status', 'Geopend door', 'Bestelling ingegeven door', 'Afgerekend door', 'Totaal', ''], d.orders.map(function (o) {
                    return [local(o.opened_at, true), o.where, STATUS[o.status] || o.status, o.opened_by, o.served_by.join(', ') || '—',
                        (o.paid_by.join(', ') || '—') + (o.tickets.length ? ' (#' + o.tickets.join(', #') + ')' : ''), api.euro(o.total_cents), openButton(o.order_uuid, 'Details')];
                })));
                if (d.orders.length >= 500) { body.appendChild(el('p', 'Alleen de laatste 500 bestellingen; kies een kortere periode.', 'muted small')); }
            }, function (e) { body.textContent = ''; fail(e); });
            return;
        }
        api.get(query('/api/v1/activity')).then(function (d) {
            body.textContent = '';
            body.appendChild(table(['Wanneer', 'Wie', 'Toestel', 'Waar', 'Wat', ''], d.items.map(function (i) {
                return [local(i.at, true), i.who || '—', i.device || '', i.where, i.what, i.order_uuid ? openButton(i.order_uuid, 'Tafel') : ''];
            })));
            if (d.truncated) { body.appendChild(el('p', 'Alleen de laatste 1000 handelingen; verfijn de zoekopdracht.', 'muted small')); }
        }, function (e) { body.textContent = ''; fail(e); });
    }

    function timeline(uuid) {
        var body = $('[data-bind="ac-body"]');
        api.get('/api/v1/activity/orders/' + uuid + '?location_id=' + state.location).then(function (t) {
            body.textContent = '';
            var back = el('button', '← Terug naar de lijst', 'btn btn-small btn-secondary');
            back.type = 'button';
            back.addEventListener('click', search);
            body.appendChild(back);
            var o = t.order;
            body.appendChild(el('h3', o.where + ' · bestelling #' + o.number + ' · ' + (STATUS[o.status] || o.status), 'small-title'));
            body.appendChild(el('p', 'Geopend ' + local(o.opened_at, true) + ' door ' + o.opened_by + (o.closed_at ? ' · afgesloten ' + local(o.closed_at, true) : ''), 'muted small'));
            body.appendChild(el('h4', 'Regels'));
            body.appendChild(table(['Product', 'Aantal', 'Bedrag', 'Afdeling', 'Verstuurd', 'Door', 'Geannuleerd', 'Afgerekend'], t.lines.map(function (l) {
                return [l.product + (l.note ? ' — "' + l.note + '"' : ''), l.quantity, api.euro(l.total_cents), l.area || '', local(l.sent_at), l.sent_by,
                    l.voided_at ? local(l.voided_at) + ' door ' + l.voided_by + ' — "' + l.void_reason + '"' + (l.approved_by && l.approved_by !== l.voided_by ? ' (ok ' + l.approved_by + ')' : '') : '',
                    l.paid || ''];
            })));
            body.appendChild(el('h4', 'Tijdlijn'));
            body.appendChild(table(['Tijd', 'Wie', 'Toestel', 'Wat'], t.events.map(function (e) { return [local(e.at), e.who || '—', e.device || '', e.what]; })));
        }, fail);
    }

    function loadUsers() {
        var s = $('[data-bind="ac-user"]');
        api.get('/api/v1/users').then(function (d) {
            while (s.options.length > 1) { s.remove(1); }
            d.users.forEach(function (u) { var o = el('option', u.display_name); o.value = u.id; s.appendChild(o); });
        }, function () { /* zonder users.view: alleen "Iedereen" */ });
    }

    window.HorecaActivity = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('reports.view') !== -1; });
            var s = $('[data-bind="ac-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; s.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null) { state.location = locations[0].id; }
            s.value = String(state.location);
            if (!state.bound) {
                state.bound = true;
                var t = new Date();
                if (t.getHours() < 5) { t.setDate(t.getDate() - 1); }
                var week = new Date(t);
                week.setDate(t.getDate() - 6);
                $('[data-bind="ac-from"]').value = iso(week);
                $('[data-bind="ac-to"]').value = iso(t);
                s.addEventListener('change', function () { state.location = parseInt(s.value, 10); search(); });
                $('[data-action="ac-search"]').addEventListener('click', search);
                $('[data-bind="ac-table"]').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { search(); } });
                Array.prototype.forEach.call(document.querySelectorAll('[data-ac-view]'), function (b) {
                    b.addEventListener('click', function () {
                        state.view = b.getAttribute('data-ac-view');
                        Array.prototype.forEach.call(document.querySelectorAll('[data-ac-view]'), function (x) { x.classList.toggle('active', x === b); });
                        $('[data-bind="ac-group"]').disabled = state.view === 'served';
                        search();
                    });
                });
                $('[data-bind="ac-group"]').disabled = true;
                loadUsers();
            }
            search();
        }
    };
})();
