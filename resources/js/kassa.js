/* HorecaPOS - kassatoestel: naam-tegel + PIN, automatische vergrendeling. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var state = { info: null, selected: null, pin: '', lockTimer: null };

    function show(mode) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) {
            n.hidden = n.getAttribute('data-when') !== mode;
        });
        $('[data-staff-bar]').hidden = mode !== 'staff' && mode !== 'availability';
    }

    function renderTiles() {
        var box = $('[data-bind="tiles"]');
        box.textContent = '';
        state.info.tiles.forEach(function (t) {
            var b = api.el('button', t.display_name, 'tile');
            b.type = 'button';
            b.addEventListener('click', function () { choose(t); });
            box.appendChild(b);
        });
        $('[data-bind="no-tiles"]').hidden = state.info.tiles.length > 0;
        show('tiles');
    }

    function choose(tile) {
        state.selected = tile;
        state.pin = '';
        $('[data-bind="pin-name"]').textContent = tile.display_name;
        renderDots();
        api.message(msg, '');
        show('pin');
    }

    function renderDots() {
        $('[data-bind="pin-dots"]').textContent = state.pin.replace(/./g, '●') || ' ';
    }

    function buildPad() {
        var pad = $('[data-bind="pinpad"]');
        ['1', '2', '3', '4', '5', '6', '7', '8', '9', '⌫', '0', 'OK'].forEach(function (k) {
            var b = api.el('button', k, 'pin-key');
            b.type = 'button';
            b.addEventListener('click', function () { key(k); });
            pad.appendChild(b);
        });
    }

    function key(k) {
        if (k === '⌫') { state.pin = state.pin.slice(0, -1); }
        else if (k === 'OK') { submitPin(); return; }
        else if (state.pin.length < 6) { state.pin += k; }
        renderDots();
    }

    function submitPin() {
        if (state.pin.length < 4) { return; }
        var pin = state.pin;
        state.pin = '';
        renderDots();
        api.post('/api/v1/device/staff/login', { user_id: state.selected.id, pin: pin }).then(function (d) {
            loggedIn(d.staff);
        }, function (err) { api.message(msg, api.errorText(err)); });
    }

    function renderAvailability() {
        return api.get('/api/v1/catalog').then(function (c) {
            var box = $('[data-bind="availability-list"]');
            box.textContent = '';
            if (!c.products.length) { box.appendChild(api.el('p', 'Nog geen producten in de catalogus.', 'muted')); }
            c.products.forEach(function (p) {
                p.variants.forEach(function (v) {
                    var label = p.button_label + (v.name ? ' · ' + v.name : '');
                    var b = api.el('button', (v.is_available ? '' : '✕ ') + label, 'tile tile-small' + (v.is_available ? '' : ' tile-soldout'));
                    b.type = 'button';
                    b.setAttribute('aria-pressed', v.is_available ? 'false' : 'true');
                    b.addEventListener('click', function () {
                        api.post('/api/v1/device/catalog/variants/' + v.id + '/availability', { is_available: !v.is_available })
                            .then(renderAvailability, function (err) { api.message(msg, api.errorText(err)); });
                    });
                    box.appendChild(b);
                });
            });
            show('availability');
        }, function (err) { api.message(msg, api.errorText(err)); });
    }

    function loggedIn(staff) {
        state.staff = staff;
        $('[data-bind="availability-open"]').hidden = (staff.permissions || []).indexOf('catalog.availability') === -1;
        $('[data-bind="staff-name"]').textContent = staff.display_name;
        $('[data-bind="staff-name-2"]').textContent = staff.display_name;
        $('[data-bind="auto-lock"]').textContent = state.info.location.auto_lock_seconds;
        api.message(msg, '');
        show('staff');
        resetLockTimer();
    }

    function lock() {
        clearTimeout(state.lockTimer);
        state.lockTimer = null;
        api.post('/api/v1/device/staff/lock').then(load, load);
    }

    function resetLockTimer() {
        if (!state.info || ($('[data-when="staff"]').hidden && $('[data-when="availability"]').hidden)) { return; }
        clearTimeout(state.lockTimer);
        state.lockTimer = setTimeout(lock, state.info.location.auto_lock_seconds * 1000);
    }

    function load() {
        return api.get('/api/v1/device').then(function (info) {
            state.info = info;
            $('[data-bind="device-name"]').textContent = info.device.name + ' · ' + info.location.name;
            if (info.staff) { loggedIn(info.staff); } else { renderTiles(); }
        }, function (err) {
            if (err.code === 'device_not_paired') { show('unpaired'); return; }
            api.message(msg, api.errorText(err));
        });
    }

    $('[data-link="koppelen"]').setAttribute('href', api.base + '/koppelen');
    $('[data-action="lock"]').addEventListener('click', lock);
    $('[data-action="availability"]').addEventListener('click', function () { renderAvailability().then(resetLockTimer); });
    $('[data-action="availability-close"]').addEventListener('click', function () { show('staff'); resetLockTimer(); });
    $('[data-action="back"]').addEventListener('click', function () { api.message(msg, ''); renderTiles(); });
    ['pointerdown', 'keydown'].forEach(function (ev) { document.addEventListener(ev, resetLockTimer, { passive: true }); });
    document.addEventListener('keydown', function (ev) {
        if ($('[data-when="pin"]').hidden) { return; }
        if (/^[0-9]$/.test(ev.key)) { key(ev.key); }
        else if (ev.key === 'Backspace') { key('⌫'); }
        else if (ev.key === 'Enter') { key('OK'); }
    });

    buildPad();
    load();
})();
