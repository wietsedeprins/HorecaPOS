/* HorecaPOS - back-office: Cijfers → Offline verkopen (Sprint 21A).
   Wat een kassa zonder internet deed en bij het doorsturen een opmerking kreeg, of niet geboekt kon
   worden. Een manager kijkt het na (en betaalt zo nodig terug of boekt manueel) en vinkt het af. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, status: 'open', bound: false };

    var FLAGS = {
        rejected: ['Niet geboekt', 'Boek dit manueel (de gegevens staan hieronder).'],
        double_paid: ['Mogelijk dubbel betaald', 'Deze regels waren intussen al afgerekend op een ander toestel. Betaal zo nodig terug.'],
        price_changed: ['Prijs gewijzigd', 'Aangerekend tegen de prijs die de kassa toen kende.'],
        unavailable: ['Product niet (meer) beschikbaar', 'Uitverkocht of uit de kaart gehaald, toch verkocht en geboekt.'],
        table_conflict: ['Tafel was bezet', 'Op een aparte rekening gezet (bv. 3B of aan de toog).'],
        order_closed: ['Rekening was al afgesloten', 'Op een nieuwe rekening gezet.'],
        late: ['Dag al afgesloten', 'Geboekt op de volgende bedrijfsdag, met het echte tijdstip.'],
        no_drawer: ['Geen lade open', 'Het cashgeld zit niet in een geteld kassalade-overzicht. Tel het bij de volgende lade.'],
        clock: ['Klok van het toestel klopte niet', 'Het tijdstip van de server is gebruikt.'],
        staff_inactive: ['Medewerker niet actief', 'De medewerker was intussen gedeactiveerd.'],
        permission: ['Zonder dat recht', 'De medewerker had dat recht niet (meer).'],
        amount_mismatch: ['Bedrag verschilt', 'Het bedrag op de kassa verschilt van het geboekte ticket.']
    };

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    function local(at) {
        var t = Date.parse(String(at).replace(' ', 'T') + 'Z');
        if (isNaN(t)) { return ''; }
        var d = new Date(t);
        return d.toLocaleDateString('nl-BE', { day: '2-digit', month: '2-digit' }) + ' ' + d.toLocaleTimeString('nl-BE', { hour: '2-digit', minute: '2-digit' });
    }

    function card(i, canResolve) {
        var box = el('article', null, 'card offline-issue' + (i.status === 'rejected' ? ' is-rejected' : '') + (i.resolved_at ? ' is-resolved' : ''));
        var title = ({ pay: 'Afrekening', send: 'Bestelling', deposit: 'Leeggoed terug' }[i.type] || 'Bestelling') + (i.offline_ref ? ' ' + i.offline_ref : '')
            + (i.ticket ? ' → ticket #' + i.ticket.number : '') + (i.order_number ? ' → rekening #' + i.order_number : '')
            + (i.amount_cents !== null ? ' · ' + api.euro(i.amount_cents) : '');
        box.appendChild(el('h3', title));
        box.appendChild(el('p', local(i.occurred_at) + ' · ' + (i.user || 'onbekende medewerker') + ' · ' + (i.device || 'toestel') + ' · doorgestuurd ' + local(i.synced_at), 'muted small'));
        var ul = el('ul', null, 'offline-flags');
        i.flags.forEach(function (f) {
            var meaning = FLAGS[f] || [f, ''];
            var li = el('li');
            li.appendChild(el('strong', meaning[0]));
            var extra = i.details.filter(function (d) { return d.kind === f; }).map(function (d) {
                var x = d.details || {};
                if (f === 'late') { return 'verkocht op ' + x.sold_business_date + ', geboekt op ' + x.booked_business_date; }
                if (f === 'price_changed') { return (x.product || '') + ': kassa ' + api.euro(x.charged_cents || 0) + ', catalogus ' + api.euro(x.current_cents || 0); }
                if (f === 'rejected') { return x.message || ''; }
                if (f === 'unavailable') { return x.product || ''; }
                if (f === 'amount_mismatch') { return 'kassa ' + api.euro(x.charged_cents || 0) + ', ticket ' + api.euro(x.ticket_cents || 0); }
                if (f === 'no_drawer') { return 'cash ' + api.euro(x.cash_cents || 0); }
                if (f === 'permission' && x.permission === 'offline_login') { return 'zonder internet aangemeld als eigenaar of manager (hoort niet te kunnen)'; }
                if (f === 'table_conflict') { return x.table_part ? 'als extra rekening, deel ' + x.table_part : 'aan de toog gezet'; }
                return '';
            }).filter(Boolean).join('; ');
            li.appendChild(document.createTextNode(' — ' + (extra || meaning[1])));
            ul.appendChild(li);
        });
        box.appendChild(ul);
        if (i.summary && i.summary.length) {
            var pre = el('ul', null, 'offline-summary small');
            i.summary.forEach(function (s) { pre.appendChild(el('li', s)); });
            box.appendChild(pre);
        }
        if (i.resolved_at) {
            box.appendChild(el('p', '✓ Nagekeken door ' + (i.resolved_by || '—') + ' op ' + local(i.resolved_at) + (i.note ? ': ' + i.note : ''), 'small'));
        } else if (canResolve) {
            var row = el('div', null, 'toolbar');
            var note = document.createElement('input');
            note.maxLength = 255;
            note.placeholder = 'Notitie (optioneel), bv. "terugbetaald"';
            note.setAttribute('aria-label', 'Notitie');
            var b = el('button', 'Nagekeken', 'btn btn-small');
            b.type = 'button';
            b.addEventListener('click', function () {
                b.disabled = true;
                api.post('/api/v1/offline-issues/' + i.id + '/resolve', { note: note.value }).then(load, function (err) { b.disabled = false; fail(err); });
            });
            row.appendChild(note);
            row.appendChild(b);
            box.appendChild(row);
        }
        return box;
    }

    function load() {
        var body = $('[data-bind="oi-body"]');
        api.get('/api/v1/offline-issues?location_id=' + state.location + '&status=' + state.status).then(function (d) {
            body.textContent = '';
            $('[data-bind="oi-count"]').textContent = d.open ? d.open + ' na te kijken' : 'Niets na te kijken';
            if (!d.issues.length) {
                body.appendChild(el('p', state.status === 'open' ? 'Geen offline verkopen na te kijken.' : 'Nog geen offline verkopen met een opmerking.', 'muted'));
                return;
            }
            d.issues.forEach(function (i) { body.appendChild(card(i, d.can_resolve)); });
        }, fail);
    }

    window.HorecaOfflineIssues = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('reports.view') !== -1; });
            var s = $('[data-bind="oi-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; s.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null) { state.location = locations[0].id; }
            s.value = String(state.location);
            if (!state.bound) {
                state.bound = true;
                s.addEventListener('change', function () { state.location = parseInt(s.value, 10); load(); });
                $('[data-bind="oi-status"]').addEventListener('change', function (ev) { state.status = ev.target.value; load(); });
            }
            load();
        }
    };
})();
