/* HorecaPOS - Beheer → Verkoop → QR-bestellen (Sprint 14). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, bound: false, data: null };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(t) { api.message(state.msg, t, true); }

    function button(text, cls, fn) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', fn);
        return b;
    }

    function render(d) {
        state.data = d;
        var m = d.module;
        var note = $('[data-bind="qr-module"]');
        var text = m.complimentary ? 'De module QR-bestellen is gratis voor je vereniging.'
            : (m.active ? (m.in_trial && !m.subscribed ? 'De module QR-bestellen is inbegrepen in je proefperiode. Daarna kost ze € ' + (m.price_cents / 100).toFixed(2).replace('.', ',') + ' per maand (Instellingen → Abonnement).' : (m.subscribed ? 'De module QR-bestellen zit in je abonnement.' : 'De module QR-bestellen is opgezegd en werkt nog tot het einde van de betaalde periode.'))
                : 'De module QR-bestellen zit niet in je abonnement. Neem ze in Instellingen → Abonnement (€ ' + (m.price_cents / 100).toFixed(2).replace('.', ',') + ' per maand).');
        note.textContent = text;
        note.className = m.active ? 'alert alert-ok' : 'alert';
        note.hidden = false;
        var f = $('[data-form="qr-settings"]');
        f.enabled.checked = d.settings.enabled;
        f.requires_confirmation.checked = d.settings.requires_confirmation;
        f.only_when_open.checked = d.settings.only_when_open;
        f.max_amount.value = (d.settings.max_amount_cents / 100).toFixed(2).replace('.', ',');
        f.enabled.disabled = !m.active && !d.settings.enabled;
        $('[data-bind="qr-print"]').href = api.base + '/qr-kaarten?location_id=' + state.location;
        var body = $('[data-bind="qr-tables"]');
        body.textContent = '';
        d.tables.forEach(function (t) {
            var tr = document.createElement('tr');
            tr.appendChild(el('td', t.name + (t.active ? '' : ' (inactief)')));
            tr.appendChild(el('td', t.area));
            tr.appendChild(el('td', t.qr_enabled ? (t.has_code ? 'aan' : 'aan (nog geen kaartje)') : 'uit'));
            var a = el('td');
            a.appendChild(button(t.qr_enabled ? 'QR uit' : 'QR aan', 'btn-secondary', function () {
                api.put('/api/v1/qr/tables/' + t.id, { qr_enabled: !t.qr_enabled }).then(load, fail);
            }));
            if (t.has_code) {
                a.appendChild(button('Nieuwe code', 'btn-secondary', function () {
                    if (!window.confirm('Nieuwe QR-code voor tafel ' + t.name + '? Het oude kaartje werkt dan niet meer: druk een nieuw af.')) { return; }
                    api.post('/api/v1/qr/tables/' + t.id + '/new-code', {}).then(function () { ok('Nieuwe code voor tafel ' + t.name + '. Druk het kaartje opnieuw af.'); return load(); }, fail);
                }));
            }
            tr.appendChild(a);
            body.appendChild(tr);
        });
        if (!d.tables.length) { body.appendChild(el('tr')).appendChild(el('td', 'Nog geen tafels: maak ze aan in Verkoop → Zaalplan.', 'muted')); }
        renderPoints(d);
    }

    /** Sprint 15: QR-punten zonder tafel. */
    function renderPoints(d) {
        var sel = $('[data-bind="qr-point-events"]');
        sel.textContent = '';
        var any = el('option', 'altijd');
        any.value = '';
        sel.appendChild(any);
        d.events.forEach(function (e) { var o = el('option', e.name); o.value = e.id; sel.appendChild(o); });
        var body = $('[data-bind="qr-points"]');
        body.textContent = '';
        d.points.forEach(function (p) {
            var tr = document.createElement('tr');
            tr.appendChild(el('td', p.name));
            tr.appendChild(el('td', p.event_name ? 'tijdens ' + p.event_name : 'altijd'));
            tr.appendChild(el('td', p.active ? 'aan' : 'uit'));
            var a = el('td');
            a.appendChild(button(p.active ? 'QR uit' : 'QR aan', 'btn-secondary', function () {
                api.put('/api/v1/qr/points/' + p.id, { name: p.name, event_id: p.event_id, active: !p.active }).then(load, fail);
            }));
            a.appendChild(button('Nieuwe code', 'btn-secondary', function () {
                if (!window.confirm('Nieuwe QR-code voor ' + p.name + '? De oude affiche werkt dan niet meer: druk een nieuwe af.')) { return; }
                api.post('/api/v1/qr/points/' + p.id + '/new-code', {}).then(function () { ok('Nieuwe code voor ' + p.name + '. Druk de affiche opnieuw af.'); return load(); }, fail);
            }));
            tr.appendChild(a);
            body.appendChild(tr);
        });
        if (!d.points.length) { body.appendChild(el('tr')).appendChild(el('td', 'Nog geen QR-punten.', 'muted')); }
    }

    function addPoint(ev) {
        ev.preventDefault();
        var f = ev.target;
        var e = parseInt(f.event_id.value, 10);
        api.post('/api/v1/qr/points?location_id=' + state.location, { name: f.name.value, event_id: e > 0 ? e : null }).then(function () {
            ok('QR-punt "' + f.name.value + '" aangemaakt. Druk de affiche af via QR-kaartjes afdrukken.');
            f.reset();
            return load();
        }, fail);
    }

    function load() {
        return api.get('/api/v1/qr?location_id=' + state.location).then(render, fail);
    }

    function save(ev) {
        ev.preventDefault();
        var f = ev.target;
        var max = Math.round(parseFloat(String(f.max_amount.value).replace(',', '.')) * 100);
        if (!(max >= 100)) { api.message(state.msg, 'Geef een maximumbedrag van minstens € 1.'); return; }
        api.put('/api/v1/qr/settings?location_id=' + state.location, {
            enabled: f.enabled.checked, requires_confirmation: f.requires_confirmation.checked, only_when_open: f.only_when_open.checked, max_amount_cents: max
        }).then(function () { ok('Bewaard.' + (f.enabled.checked ? ' Herlaad de kassa op elk toestel.' : '')); return load(); }, fail);
    }

    window.HorecaQrAdmin = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('floor.manage') !== -1; });
            var s = $('[data-bind="qr-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; s.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null) { state.location = locations[0].id; }
            s.value = String(state.location);
            if (!state.bound) {
                state.bound = true;
                s.addEventListener('change', function () { state.location = parseInt(s.value, 10); load(); });
                $('[data-form="qr-settings"]').addEventListener('submit', save);
                $('[data-form="qr-point"]').addEventListener('submit', addPoint);
                $('[data-action="qr-new-codes"]').addEventListener('click', function () {
                    if (!window.confirm('Nieuwe QR-codes voor ALLE tafels? Alle oude kaartjes werken dan niet meer: druk ze opnieuw af.')) { return; }
                    api.post('/api/v1/qr/new-codes?location_id=' + state.location, {}).then(function (r) { ok(r.replaced + ' nieuwe codes. Druk de kaartjes opnieuw af.'); return load(); }, fail);
                });
            }
            load();
        }
    };
})();
