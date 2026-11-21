/* HorecaPOS - zaalplanbeheer: zones, tafels, bedrijfsdag (Sprint 3). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var S = { me: null, msg: null, location: null, data: null };

    function body() { return document.querySelector('[data-floor-body]'); }
    function fail(err) { api.message(S.msg, api.errorText(err)); }
    function ok(text) { api.message(S.msg, text, true); }

    function button(text, cls, onClick) {
        var b = el('button', text, 'btn ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function input(name, value, attrs) {
        var i = document.createElement('input');
        i.name = name;
        i.value = value === undefined || value === null ? '' : String(value);
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }

    function field(label, control) { var l = el('label', label); l.appendChild(control); return l; }

    function locations() { return S.me.locations.filter(function (l) { return l.permissions.indexOf('floor.manage') !== -1; }); }

    function reload() {
        return api.get('/api/v1/floor?location_id=' + S.location).then(function (d) { S.data = d; render(); }, fail);
    }

    function render() {
        var b = body();
        b.textContent = '';
        var d = S.data;

        if (locations().length > 1) {
            var sel = document.createElement('select');
            locations().forEach(function (l) { var o = el('option', l.name); o.value = l.id; o.selected = l.id === S.location; sel.appendChild(o); });
            sel.addEventListener('change', function () { S.location = parseInt(sel.value, 10); reload(); });
            b.appendChild(field('Vestiging', sel));
        }

        // Bedrijfsdag (alleen eigenaar: organization.manage)
        var canOrg = S.me.locations.some(function (l) { return l.id === S.location && l.permissions.indexOf('organization.manage') !== -1; });
        if (canOrg) {
            var settings = el('form', null, 'form grid-form');
            var start = input('business_day_starts_at', d.location.business_day_starts_at, { type: 'time', required: 'required' });
            var lockSec = input('staff_auto_lock_seconds', d.location.staff_auto_lock_seconds, { type: 'number', min: 10, max: 3600 });
            settings.appendChild(field('Bedrijfsdag wisselt om', start));
            settings.appendChild(field('Kassa vergrendelt na (seconden)', lockSec));
            var save = el('button', 'Bewaren', 'btn btn-secondary');
            save.type = 'submit';
            settings.appendChild(save);
            settings.addEventListener('submit', function (ev) {
                ev.preventDefault();
                api.put('/api/v1/locations/' + S.location + '/settings', { business_day_starts_at: start.value.slice(0, 5), staff_auto_lock_seconds: parseInt(lockSec.value, 10) })
                    .then(function () { ok('Instellingen bewaard.'); }, fail);
            });
            b.appendChild(settings);
        }

        d.areas.forEach(function (area) {
            var section = el('div', null, 'floor-area');
            var head = el('div', null, 'toolbar');
            head.appendChild(el('h3', area.name + (area.is_active ? '' : ' (inactief)')));
            head.appendChild(button('Hernoemen', 'btn-small btn-secondary', function () {
                var name = window.prompt('Nieuwe naam voor de zone:', area.name);
                if (name) { api.put('/api/v1/floor/areas/' + area.id, { name: name, sort_order: area.sort_order, is_active: area.is_active }).then(reload, fail); }
            }));
            head.appendChild(button(area.is_active ? 'Deactiveren' : 'Activeren', 'btn-small btn-secondary', function () {
                api.put('/api/v1/floor/areas/' + area.id, { name: area.name, sort_order: area.sort_order, is_active: !area.is_active }).then(reload, fail);
            }));
            section.appendChild(head);

            var grid = el('div', null, 'table-grid');
            d.tables.filter(function (t) { return t.floor_area_id === area.id; }).forEach(function (t) {
                var tile = el('div', null, 'table-tile' + (t.is_active ? ' free' : ' inactive'));
                tile.appendChild(el('span', t.name, 'table-name'));
                tile.appendChild(el('span', t.seats + ' plaatsen' + (t.is_active ? '' : ' · inactief'), 'table-info'));
                var actions = el('span', null, 'toolbar');
                actions.appendChild(button('✎', 'btn-small btn-secondary', function () {
                    var name = window.prompt('Tafelnaam:', t.name);
                    if (name === null) { return; }
                    var seats = parseInt(window.prompt('Aantal plaatsen:', String(t.seats)) || String(t.seats), 10);
                    api.put('/api/v1/floor/tables/' + t.id, { floor_area_id: t.floor_area_id, name: name, seats: seats, sort_order: t.sort_order, is_active: t.is_active }).then(reload, fail);
                }));
                actions.appendChild(button(t.is_active ? '⏸' : '▶', 'btn-small btn-secondary', function () {
                    api.put('/api/v1/floor/tables/' + t.id, { floor_area_id: t.floor_area_id, name: t.name, seats: t.seats, sort_order: t.sort_order, is_active: !t.is_active }).then(reload, fail);
                }));
                tile.appendChild(actions);
                grid.appendChild(tile);
            });
            section.appendChild(grid);

            var bulk = el('form', null, 'form grid-form');
            var from = input('from', 1, { type: 'number', min: 0, max: 9999 });
            var to = input('to', 10, { type: 'number', min: 0, max: 9999 });
            var prefix = input('prefix', '', { maxlength: 10, placeholder: 'bv. T' });
            var seats = input('seats', 4, { type: 'number', min: 1, max: 99 });
            bulk.appendChild(field('Tafels van', from));
            bulk.appendChild(field('tot', to));
            bulk.appendChild(field('Voorvoegsel (optioneel)', prefix));
            bulk.appendChild(field('Plaatsen', seats));
            var add = el('button', 'Tafels toevoegen', 'btn');
            add.type = 'submit';
            bulk.appendChild(add);
            bulk.addEventListener('submit', function (ev) {
                ev.preventDefault();
                api.post('/api/v1/floor/tables/bulk', { floor_area_id: area.id, from: parseInt(from.value, 10), to: parseInt(to.value, 10), prefix: prefix.value || null, seats: parseInt(seats.value, 10) })
                    .then(function (r) { ok(r.created + ' tafels toegevoegd' + (r.skipped ? ', ' + r.skipped + ' bestonden al' : '') + '.'); return reload(); }, fail);
            });
            section.appendChild(bulk);
            b.appendChild(section);
        });

        var newZone = el('form', null, 'form grid-form');
        var zoneName = input('name', '', { maxlength: 40, required: 'required', placeholder: 'bv. Terras' });
        newZone.appendChild(field('Nieuwe zone', zoneName));
        var addZone = el('button', 'Zone toevoegen', 'btn btn-secondary');
        addZone.type = 'submit';
        newZone.appendChild(addZone);
        newZone.addEventListener('submit', function (ev) {
            ev.preventDefault();
            api.post('/api/v1/floor/areas', { location_id: S.location, name: zoneName.value, sort_order: d.areas.length + 1 }).then(function () { ok('Zone toegevoegd.'); return reload(); }, fail);
        });
        b.appendChild(newZone);
    }

    window.HorecaFloor = {
        open: function (me, msg) {
            S.me = me;
            S.msg = msg;
            if (!S.location && locations().length) { S.location = locations()[0].id; }
            return reload();
        }
    };
})();
