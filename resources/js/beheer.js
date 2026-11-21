/* HorecaPOS - back-office (Sprint 1: personeel, toestellen, rollen, audit, eigen account). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var $ = function (s) { return document.querySelector(s); };
    var $$ = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };
    var msg = $('[data-bind="message"]');
    var state = { me: null, roles: [], locations: [] };

    function show(mode) {
        $$('[data-when]').forEach(function (n) { n.hidden = n.getAttribute('data-when') !== mode; });
    }

    function can(permission) {
        return state.me && state.me.locations.some(function (l) { return l.permissions.indexOf(permission) !== -1; });
    }

    function fail(err) { api.message(msg, api.errorText(err)); }
    function ok(text) { api.message(msg, text, true); }

    function fillSelect(select, items, label) {
        select.textContent = '';
        items.forEach(function (it) {
            var o = api.el('option', label(it));
            o.value = it.id;
            select.appendChild(o);
        });
    }

    function locationName(id) {
        var l = state.locations.filter(function (x) { return x.id === id; })[0];
        return l ? l.name : '#' + id;
    }

    function button(text, onClick, cls) {
        var b = api.el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function loadUsers() {
        return api.get('/api/v1/users').then(function (d) {
            var body = $('[data-bind="users"]');
            body.textContent = '';
            d.users.forEach(function (u) {
                var tr = document.createElement('tr');
                tr.appendChild(api.el('td', u.display_name));
                tr.appendChild(api.el('td', u.email || '—'));
                tr.appendChild(api.el('td', u.roles.map(function (r) { return r.role_name + ' (' + locationName(r.location_id) + ')'; }).join(', ') || '—'));
                tr.appendChild(api.el('td', u.has_pin ? 'ja' : 'nee'));
                tr.appendChild(api.el('td', u.status === 'active' ? 'actief' : 'uitgeschakeld'));
                var actions = document.createElement('td');
                if (can('users.manage') && u.id !== state.me.user.id) {
                    actions.appendChild(button('PIN', function () {
                        var pin = window.prompt('Nieuwe kassa-PIN voor ' + u.display_name + ' (4-6 cijfers):');
                        if (pin) { api.put('/api/v1/users/' + u.id + '/pin', { pin: pin }).then(function () { ok('PIN ingesteld.'); return loadUsers(); }, fail); }
                    }));
                    actions.appendChild(u.status === 'active'
                        ? button('Uitschakelen', function () { api.post('/api/v1/users/' + u.id + '/disable').then(loadUsers, fail); }, 'btn-danger')
                        : button('Activeren', function () { api.post('/api/v1/users/' + u.id + '/enable').then(loadUsers, fail); }));
                }
                tr.appendChild(actions);
                body.appendChild(tr);
            });
        }, fail);
    }

    function loadDevices() {
        if (!can('devices.manage')) { return Promise.resolve(); }
        return api.get('/api/v1/devices').then(function (d) {
            var body = $('[data-bind="devices"]');
            body.textContent = '';
            var labels = { pending: 'wacht op koppeling', active: 'actief', revoked: 'ingetrokken' };
            d.devices.forEach(function (dev) {
                var tr = document.createElement('tr');
                tr.appendChild(api.el('td', dev.name + ' · ' + locationName(dev.location_id)));
                tr.appendChild(api.el('td', dev.type));
                tr.appendChild(api.el('td', labels[dev.status] || dev.status));
                tr.appendChild(api.el('td', dev.last_seen_at || '—'));
                var actions = document.createElement('td');
                if (dev.status === 'active') {
                    actions.appendChild(button('Intrekken', function () {
                        if (window.confirm('Toestel "' + dev.name + '" intrekken?')) { api.post('/api/v1/devices/' + dev.id + '/revoke').then(loadDevices, fail); }
                    }, 'btn-danger'));
                } else {
                    actions.appendChild(button('Nieuwe code', function () { api.post('/api/v1/devices/' + dev.id + '/pairing-code').then(showCode, fail).then(loadDevices); }));
                }
                tr.appendChild(actions);
                body.appendChild(tr);
            });
        }, fail);
    }

    function showCode(d) {
        var box = $('[data-bind="pairing"]');
        box.textContent = '';
        box.appendChild(api.el('span', 'Koppelcode: '));
        box.appendChild(api.el('strong', d.pairing_code, 'code'));
        box.appendChild(api.el('span', ' — geldig ' + Math.round(d.expires_in / 60) + ' minuten. Open op het toestel ' + window.location.origin + api.base + '/koppelen'));
        box.hidden = false;
    }

    function loadRoles() {
        return api.get('/api/v1/roles').then(function (d) {
            state.roles = d.roles;
            var body = $('[data-bind="roles"]');
            body.textContent = '';
            d.roles.forEach(function (r) {
                var tr = document.createElement('tr');
                tr.appendChild(api.el('td', r.name));
                tr.appendChild(api.el('td', r.permissions.map(function (p) { return d.permissions[p] || p; }).join(' · ')));
                body.appendChild(tr);
            });
            $$('[data-bind="role-options"]').forEach(function (s) { fillSelect(s, state.roles, function (r) { return r.name; }); });
        }, fail);
    }

    function loadAudit() {
        if (!can('audit.view')) { return Promise.resolve(); }
        return api.get('/api/v1/audit?limit=100').then(function (d) {
            var body = $('[data-bind="audit"]');
            body.textContent = '';
            d.entries.forEach(function (a) {
                var tr = document.createElement('tr');
                tr.appendChild(api.el('td', a.occurred_at));
                tr.appendChild(api.el('td', a.action));
                tr.appendChild(api.el('td', a.actor_name || a.device_name || '—'));
                tr.appendChild(api.el('td', a.subject_type ? a.subject_type + ' #' + a.subject_id : '—'));
                body.appendChild(tr);
            });
        }, fail);
    }

    function selectTab(name) {
        $$('[data-tab]').forEach(function (t) { t.classList.toggle('active', t.getAttribute('data-tab') === name); });
        $$('[data-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== name; });
        api.message(msg, '');
        ({ users: loadUsers, devices: loadDevices, roles: loadRoles, audit: loadAudit, account: function () {},
            catalog: function () { if (window.HorecaCatalog) { window.HorecaCatalog.open(state.me, msg); } } })[name]();
    }

    function start(me) {
        state.me = me;
        state.locations = me.locations;
        $('[data-bind="user-name"]').textContent = me.user.display_name + ' · ' + me.organization.name;
        $$('[data-bind="location-options"]').forEach(function (s) { fillSelect(s, state.locations, function (l) { return l.name; }); });
        $('[data-tab="devices"]').hidden = !can('devices.manage');
        $('[data-tab="catalog"]').hidden = !can('catalog.manage');
        $('[data-tab="roles"]').hidden = !can('users.view');
        $('[data-tab="audit"]').hidden = !can('audit.view');
        $('[data-tab="users"]').hidden = !can('users.view');
        show('auth');
        loadRoles().then(function () { selectTab(can('users.view') ? 'users' : 'account'); });
    }

    $$('[data-tab]').forEach(function (t) { t.addEventListener('click', function () { selectTab(t.getAttribute('data-tab')); }); });

    $('[data-form="login"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.post('/api/v1/auth/login', api.formData(ev.target)).then(function (me) { ev.target.reset(); api.message(msg, ''); start(me); }, fail);
    });

    $('[data-action="logout"]').addEventListener('click', function () {
        api.post('/api/v1/auth/logout').then(function () { state.me = null; show('guest'); }, fail);
    });

    $('[data-form="user-create"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        var d = api.formData(ev.target);
        var payload = { display_name: d.display_name, full_name: d.full_name, email: d.email, password: d.password, pin: d.pin,
            roles: [{ location_id: parseInt(d.location_id, 10), role_id: parseInt(d.role_id, 10) }] };
        api.post('/api/v1/users', payload).then(function () { ev.target.reset(); ok('Medewerker toegevoegd.'); return loadUsers(); }, fail);
    });

    $('[data-form="device-create"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        var d = api.formData(ev.target);
        d.location_id = parseInt(d.location_id, 10);
        api.post('/api/v1/devices', d).then(function (r) { ev.target.reset(); showCode(r); return loadDevices(); }, fail);
    });

    $('[data-form="own-pin"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.put('/api/v1/auth/pin', api.formData(ev.target)).then(function () { ev.target.reset(); ok('PIN opgeslagen.'); }, fail);
    });

    $('[data-form="own-password"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.put('/api/v1/auth/password', api.formData(ev.target)).then(function () { ev.target.reset(); ok('Wachtwoord gewijzigd.'); }, fail);
    });

    api.get('/api/v1/auth/me').then(start, function (err) {
        if (err.status !== 401) { fail(err); }
        show('guest');
    });
})();
