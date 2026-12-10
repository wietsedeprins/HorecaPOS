/* HorecaPOS - keuken-/barscherm: bestellingen per afdeling, elke 3 s bijgewerkt (304 als niets nieuw). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var state = { info: null, staff: null, etag: null, board: [], selected: null, pin: '', pollDelay: 3000, serverOffset: 0 };

    function show(mode) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) { n.hidden = n.getAttribute('data-when') !== mode; });
    }

    function button(text, cls, onClick) {
        var b = el('button', text, cls);
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function age(iso) {
        var t = Date.parse(String(iso).replace(' ', 'T') + 'Z');
        return isNaN(t) ? 0 : Math.max(0, Math.floor((Date.now() + state.serverOffset - t) / 60000));
    }

    var NEXT = { new: ['in_progress', 'Start'], in_progress: ['ready', 'Klaar'], ready: ['served', 'Opgediend'] };

    // ---- Wachttijd in kleur (U15): grenzen per keukenscherm, bewaard op dit toestel.
    var LIMIT_KEY = 'horecapos.kds.limits';

    function thresholds() {
        var v = null;
        try { v = JSON.parse(window.localStorage.getItem(LIMIT_KEY) || 'null'); } catch (e) { v = null; }
        return v && v.orange > 0 && v.red > v.orange ? v : { orange: 10, red: 20 };
    }

    function renderLegend() {
        var t = thresholds();
        $('[data-bind="limit-green"]').textContent = 'tot ' + t.orange + ' min';
        $('[data-bind="limit-orange"]').textContent = t.orange + '–' + t.red + ' min';
        $('[data-bind="limit-red"]').textContent = 'langer dan ' + t.red + ' min';
    }

    function editThresholds() {
        var t = thresholds();
        var orange = parseInt(window.prompt('Na hoeveel minuten wordt een bon oranje?', String(t.orange)), 10);
        if (!orange || orange < 1) { return; }
        var red = parseInt(window.prompt('Na hoeveel minuten wordt een bon rood?', String(Math.max(t.red, orange + 1))), 10);
        if (!red || red <= orange) { api.message(msg, 'Rood moet later komen dan oranje.'); return; }
        try { window.localStorage.setItem(LIMIT_KEY, JSON.stringify({ orange: orange, red: red })); } catch (e) { /* privé-venster */ }
        renderLegend();
        render();
    }

    function render() {
        var board = $('[data-bind="board"]');
        board.textContent = '';
        $('[data-bind="empty"]').hidden = state.board.length > 0;
        state.board.forEach(function (s) {
            var minutes = age(s.sent_at);
            var limits = thresholds();
            var ageClass = minutes >= limits.red ? 'age-r' : (minutes >= limits.orange ? 'age-o' : 'age-g');
            var card = el('article', null, 'kds-card status-' + s.status + ' ' + ageClass);
            var head = el('header', null, 'kds-head');
            head.appendChild(el('strong', (s.table ? 'Tafel ' + s.table : (s.order_type === 'take_away' ? 'Meenemen' : 'Toog')) + (s.label ? ' · ' + s.label : '') + ' · #' + s.order_number));
            head.appendChild(el('span', (s.course ? 'gang ' + s.course + ' · ' : '') + minutes + ' min'));
            card.appendChild(head);
            card.appendChild(el('p', s.area + (s.service_mode === 'take_away' ? ' · MEENEMEN' : ''), 'muted small'));
            var ul = el('ul', null, 'kds-lines');
            s.lines.forEach(function (l) {
                var li = el('li', l.quantity + '× ' + l.product_name + (l.variant_name ? ' ' + l.variant_name : ''), l.voided ? 'voided' : '');
                if (l.modifiers.length) { li.appendChild(el('div', l.modifiers.join(', '), 'kds-mods')); }
                if (l.note) { li.appendChild(el('div', '⚠ ' + l.note, 'kds-note')); }
                ul.appendChild(li);
            });
            card.appendChild(ul);
            var next = NEXT[s.status];
            if (next) {
                card.appendChild(button(next[1], 'btn btn-big', function () { setStatus(s, next[0]); }));
            }
            board.appendChild(card);
        });
    }

    function setStatus(s, status) {
        if (!state.staff) { openLogin(function () { setStatus(s, status); }); return; }
        api.post('/api/v1/kds/sends/' + s.id + '/status', { status: status }).then(function () { poll(true); }, function (err) {
            if (err.code === 'staff_locked') { state.staff = null; renderStaff(); openLogin(function () { setStatus(s, status); }); return; }
            api.message(msg, api.errorText(err));
        });
    }

    function poll(force) {
        return api.getConditional('/api/v1/kds', force ? null : state.etag).then(function (r) {
            state.pollDelay = 3000;
            api.message(msg, '');
            if (r.notModified) { render(); return; } // alleen leeftijden bijwerken
            state.etag = r.etag;
            state.board = r.data.sends;
            var server = Date.parse(r.data.server_time);
            if (!isNaN(server)) { state.serverOffset = server - Date.now(); }
            render();
        }, function (err) {
            if (err.code === 'device_not_paired') { show('unpaired'); return; }
            // Verbinding of hostinglimiet: rustiger opnieuw proberen (minstens Retry-After).
            state.pollDelay = Math.min(30000, Math.max(state.pollDelay * 2, (err.retryAfter || 0) * 1000));
            api.message(msg, (err.code === 'server_busy' ? 'Server even druk bezet' : 'Geen verbinding met de server') + '; opnieuw proberen…');
            render();
        });
    }

    // Sprint 18: niet opvragen zolang het scherm niet zichtbaar is; meteen bijwerken als het terugkomt.
    function loop() {
        if (document.hidden) { setTimeout(loop, state.pollDelay); return; }
        poll(false).then(function () { setTimeout(loop, state.pollDelay); });
    }
    document.addEventListener('visibilitychange', function () { if (!document.hidden && state.info) { poll(false); } });

    // ---- aanmelden (nodig om statussen te wijzigen)
    var afterLogin = null;

    function renderStaff() {
        $('[data-bind="staff-name"]').textContent = state.staff ? state.staff.display_name : '';
        $('[data-action="staff"]').textContent = state.staff ? 'Afmelden' : 'Aanmelden';
    }

    function openLogin(then) {
        afterLogin = then || null;
        var tiles = $('[data-bind="tiles"]');
        tiles.textContent = '';
        state.info.tiles.forEach(function (t) {
            tiles.appendChild(button(t.display_name, 'tile tile-small', function () {
                state.selected = t;
                state.pin = '';
                $('[data-bind="login-title"]').textContent = t.display_name;
                $('[data-bind="pin-dots"]').textContent = ' ';
                tiles.hidden = true;
                $('[data-bind="pin-box"]').hidden = false;
            }));
        });
        tiles.hidden = false;
        $('[data-bind="pin-box"]').hidden = true;
        $('[data-bind="login-title"]').textContent = 'Wie ben je?';
        api.message($('[data-bind="login-message"]'), '');
        $('[data-bind="login"]').hidden = false;
    }

    function key(k) {
        if (k === '⌫') { state.pin = state.pin.slice(0, -1); }
        else if (k === 'OK') {
            if (state.pin.length < 4) { return; }
            var pin = state.pin;
            state.pin = '';
            api.post('/api/v1/device/staff/login', { user_id: state.selected.id, pin: pin }).then(function (d) {
                state.staff = d.staff;
                renderStaff();
                $('[data-bind="login"]').hidden = true;
                if (afterLogin) { var f = afterLogin; afterLogin = null; f(); }
            }, function (err) {
                // Sprint 18: een nieuwe PIN van 6 cijfers kiezen gebeurt op de kassa.
                api.message($('[data-bind="login-message"]'), err && err.code === 'pin_change_required'
                    ? 'Je PIN moet 6 cijfers worden. Meld één keer aan op een kassa of tablet om een nieuwe te kiezen.' : api.errorText(err));
            });
        } else if (state.pin.length < 6) { state.pin += k; }
        $('[data-bind="pin-dots"]').textContent = state.pin.replace(/./g, '●') || ' ';
    }

    ['1', '2', '3', '4', '5', '6', '7', '8', '9', '⌫', '0', 'OK'].forEach(function (k) {
        $('[data-bind="pinpad"]').appendChild(button(k, 'pin-key', function () { key(k); }));
    });
    $('[data-action="login-close"]').addEventListener('click', function () { $('[data-bind="login"]').hidden = true; afterLogin = null; });
    $('[data-action="staff"]').addEventListener('click', function () {
        if (state.staff) { api.post('/api/v1/device/staff/lock').then(function () { state.staff = null; renderStaff(); }); }
        else { openLogin(null); }
    });
    $('[data-link="koppelen"]').setAttribute('href', api.base + '/koppelen');
    $('[data-action="limits"]').addEventListener('click', editThresholds);
    renderLegend();
    /** Printer van de keuken reageert niet: melden (het scherm zelf blijft gewoon werken). */
    function checkPrinters() {
        api.get('/api/v1/pos/printers/status').then(function (d) {
            var box = $('[data-bind="printer-alert"]');
            box.hidden = d.problems.length === 0;
            box.textContent = d.problems.map(function (p) { return '🖨 ' + p.name + ' reageert niet' + (p.waiting ? ' (' + p.waiting + ' bon(nen) wachten)' : '') + '.'; }).join(' ');
        }, function () {});
    }

    setInterval(function () { $('[data-bind="clock"]').textContent = new Date().toLocaleTimeString('nl-BE', { hour: '2-digit', minute: '2-digit' }); }, 1000);

    api.get('/api/v1/device').then(function (info) {
        state.info = info;
        state.staff = info.staff;
        renderStaff();
        $('[data-bind="device-name"]').textContent = info.device.name + ' · ' + info.location.name;
        if (info.device.type !== 'kds') { window.location.href = api.base + '/kassa'; return; }
        show('board');
        api.keepAwake(true); // U13: keukenscherm gaat niet op zwart
        loop();
        checkPrinters();
        setInterval(function () { if (!document.hidden) { checkPrinters(); } }, 20000);
    }, function (err) {
        if (err.code === 'device_not_paired') { show('unpaired'); return; }
        api.message(msg, api.errorText(err));
    });
})();
