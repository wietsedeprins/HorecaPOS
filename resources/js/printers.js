/* HorecaPOS - back-office: printers, printroutes (afdeling → printer, toestel → bonprinter), testbon. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, data: null, bound: false };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(text) { api.message(state.msg, text, true); }

    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function select(options, value) {
        var s = document.createElement('select');
        options.forEach(function (o) { var opt = el('option', o[1]); opt.value = String(o[0]); s.appendChild(opt); });
        s.value = value === null || value === undefined ? '' : String(value);
        return s;
    }

    function labeled(text, input) { var l = el('label', text); l.appendChild(input); return l; }

    function ago(iso) {
        if (!iso) { return 'nog nooit'; }
        var s = Math.round((Date.now() - Date.parse(String(iso).replace(' ', 'T') + 'Z')) / 1000);
        return s < 90 ? s + ' s geleden' : s < 5400 ? Math.round(s / 60) + ' min geleden' : Math.round(s / 3600) + ' u geleden';
    }

    function load() {
        return api.get('/api/v1/printers?location_id=' + state.location).then(function (d) { state.data = d; render(); }, fail);
    }

    function printerOptions(empty) {
        return [['', empty]].concat(state.data.printers.map(function (p) { return [p.id, p.name]; }));
    }

    function render() {
        var d = state.data;
        var body = $('[data-printers-body]');
        body.textContent = '';
        var bridges = d.devices.filter(function (x) { return x.type === 'print_bridge'; });

        // ---- printers
        body.appendChild(el('h3', 'Printers', 'small-title'));
        if (!bridges.length && d.printers.some(function (x) { return x.driver !== 'epson_sdp'; })) {
            body.appendChild(el('p', 'Er is nog geen print-bridge. Maak er een aan bij Toestellen (type Print-bridge), of kies bij een Epson met Server Direct Print "Zonder pc".', 'alert'));
        }
        body.appendChild(el('div')).setAttribute('data-sdp-box', '');
        var wrap = el('div', null, 'table-wrap');
        var table = el('table', null, 'table');
        var head = el('tr');
        ['Naam', 'Adres', 'Papier', 'Lade', 'Status', ''].forEach(function (h) { head.appendChild(el('th', h)); });
        table.appendChild(el('thead')).appendChild(head);
        var tb = el('tbody');
        d.printers.forEach(function (p) {
            var problem = d.queue.filter(function (q) { return q.printer_id === p.id; })[0];
            var tr = el('tr');
            tr.appendChild(el('td', p.name + (p.is_active ? '' : ' (uit)')));
            tr.appendChild(el('td', p.driver === 'epson_sdp' ? 'Zonder pc (haalt zelf op)' : p.address + (p.transport === 'epos' ? ' · ePOS' : '')));
            tr.appendChild(el('td', p.paper_width_mm + ' mm' + (p.has_cutter ? ' · snijder' : '')));
            tr.appendChild(el('td', p.has_drawer ? 'ja' : '—'));
            // Sprint 26: "ok" met een tekst is een waarschuwing van de papiersensor (bv. papier bijna op).
            var st = el('td', (p.last_status === 'error' ? '✗ ' + (p.last_error || 'fout') : p.last_seen_at ? '✓ ' + ago(p.last_seen_at) + (p.last_error ? ' · ⚠ ' + p.last_error : '') : 'nog niet gezien')
                + (problem ? ' · ' + problem.waiting + ' wachtend' + (problem.failed ? ', ' + problem.failed + ' mislukt' : '') : ''));
            st.className = p.last_status === 'error' || problem ? 'verify-fail' : (p.last_seen_at ? 'verify-ok' : 'muted');
            tr.appendChild(st);
            var actions = el('td');
            actions.appendChild(button('Testbon', '', function () {
                api.post('/api/v1/printers/' + p.id + '/test').then(function () {
                    ok('Testbon klaargezet voor ' + p.name + (p.driver === 'epson_sdp' ? '. De printer haalt hem op bij de volgende aanroep (enkele seconden).' : '. De bridge drukt hem binnen enkele seconden af.'));
                    setTimeout(load, 4000);
                }, fail);
            }));
            actions.appendChild(button('Wijzigen', 'btn-secondary', function () { form(p); }));
            if (p.driver === 'epson_sdp') {
                actions.appendChild(button('Nieuwe sleutel', 'btn-secondary', function () {
                    if (!window.confirm('Een nieuwe sleutel maken? Het oude adres werkt dan niet meer: je moet het nieuwe in de printer zetten.')) { return; }
                    api.post('/api/v1/printers/' + p.id + '/direct-token').then(function (r) { showSdp(p.name, r.sdp_url); }, fail);
                }));
            }
            if (problem && problem.failed) { actions.appendChild(button('Opnieuw', 'btn-secondary', function () { api.post('/api/v1/printers/' + p.id + '/retry').then(load, fail); })); }
            tr.appendChild(actions);
            tb.appendChild(tr);
        });
        table.appendChild(tb);
        wrap.appendChild(table);
        if (d.printers.length) { body.appendChild(wrap); } else { body.appendChild(el('p', 'Nog geen printers.', 'muted')); }
        body.appendChild(el('div', null, 'toolbar')).appendChild(button('+ Printer toevoegen', '', function () { form(null); }));
        body.appendChild(el('div')).setAttribute('data-printer-form', '');

        if (!d.printers.length) { return; }

        // ---- afdelingen
        body.appendChild(el('h3', 'Keuken- en barbonnen per afdeling', 'small-title'));
        d.areas.forEach(function (a) {
            var route = d.routes.filter(function (r) { return Number(r.production_area_id) === a.id; })[0];
            var mode = select([['screen', 'Alleen keukenscherm'], ['printer', 'Alleen printer'], ['both', 'Scherm én printer']], route ? route.mode : 'screen');
            var printer = select(printerOptions('— geen printer —'), route ? route.printer_id : '');
            var row = el('div', null, 'toolbar');
            row.appendChild(el('strong', a.name));
            row.appendChild(mode);
            row.appendChild(printer);
            row.appendChild(button('Bewaren', '', function () {
                api.put('/api/v1/print-routes', { production_area_id: a.id, mode: mode.value, printer_id: printer.value ? parseInt(printer.value, 10) : null })
                    .then(function () { ok(a.name + ': bewaard.'); return load(); }, fail);
            }));
            body.appendChild(row);
        });

        // ---- kassatoestellen
        body.appendChild(el('h3', 'Bonprinter per kassatoestel', 'small-title'));
        d.devices.filter(function (x) { return ['pos', 'tablet', 'handheld', 'kiosk'].indexOf(x.type) !== -1; }).forEach(function (dev) {
            var route = d.routes.filter(function (r) { return Number(r.device_id) === dev.id; })[0];
            var printer = select(printerOptions('— geen (afdrukken via de browser) —'), route ? route.printer_id : '');
            var mode = select([['manual', 'Ticket op verzoek (knop)'], ['auto', 'Ticket automatisch na afrekenen']], route ? route.mode : 'manual');
            var row = el('div', null, 'toolbar');
            row.appendChild(el('strong', dev.name));
            row.appendChild(printer);
            row.appendChild(mode);
            row.appendChild(button('Bewaren', '', function () {
                api.put('/api/v1/print-routes', { device_id: dev.id, mode: mode.value, printer_id: printer.value ? parseInt(printer.value, 10) : null })
                    .then(function () { ok(dev.name + ': bewaard.'); return load(); }, fail);
            }));
            body.appendChild(row);
        });
    }

    /** Sprint 16: het adres voor Server Direct Print, één keer getoond. */
    function showSdp(name, url) {
        var box = $('[data-sdp-box]');
        if (!box) { return; }
        box.textContent = '';
        var panel = el('div', null, 'panel');
        panel.setAttribute('role', 'status');
        panel.appendChild(el('h3', 'Adres voor ' + name + ' (zonder pc)', 'small-title'));
        panel.appendChild(el('p', 'Dit adres bevat een geheime sleutel en wordt maar één keer getoond. Bewaar het niet in een gedeeld document.'));
        var input = document.createElement('input');
        input.readOnly = true;
        input.value = url;
        input.className = 'sdp-url';
        input.addEventListener('focus', function () { input.select(); });
        panel.appendChild(input);
        var bar = el('div', null, 'toolbar');
        bar.appendChild(button('Kopiëren', '', function () {
            input.select();
            if (navigator.clipboard) { navigator.clipboard.writeText(url).then(function () { ok('Adres gekopieerd.'); }, function () {}); }
        }));
        bar.appendChild(button('Sluiten', 'btn-secondary', function () { box.textContent = ''; }));
        panel.appendChild(bar);
        var steps = el('ol');
        ['Zoek het IP-adres van de printer (houd de FEED-knop ingedrukt bij het aanzetten: de printer drukt zijn instellingen af).',
            'Open dat IP-adres in een browser op hetzelfde netwerk en meld aan (standaard staat het wachtwoord op de onderkant van de printer).',
            'Ga naar Server Direct Print: zet het aan, plak het adres hierboven bij "URL", interval 5 seconden, en bewaar.',
            'Druk hier op "Testbon". Binnen enkele seconden komt de bon eruit.'].forEach(function (t) { steps.appendChild(el('li', t)); });
        panel.appendChild(steps);
        box.appendChild(panel);
        input.focus();
    }

    function form(p) {
        var d = state.data;
        var box = $('[data-printer-form]');
        box.textContent = '';
        var f = el('form', null, 'form grid-form panel');
        var name = document.createElement('input'); name.maxLength = 60; name.required = true; name.value = p ? p.name : '';
        var driver = select([['bridge', 'Via een pc of Raspberry Pi (print-bridge)'], ['epson_sdp', 'Zonder pc: Epson met Server Direct Print (bv. TM-m30III)']], p ? p.driver : 'bridge');
        var address = document.createElement('input'); address.maxLength = 100; address.required = true; address.placeholder = '192.168.1.50'; address.value = p ? p.address : '';
        var transport = select([['raw', 'Rechtstreeks (poort 9100, aanbevolen)'], ['epos', 'ePOS-Print (Epson, via HTTP)']], p ? p.transport : 'raw');
        var paper = select([[58, '58 mm'], [80, '80 mm']], p ? p.paper_width_mm : 58);
        var bridge = select([['', '— kies —']].concat(d.devices.filter(function (x) { return x.type === 'print_bridge'; }).map(function (x) { return [x.id, x.name]; })),
            p ? p.bridge_device_id : (d.devices.filter(function (x) { return x.type === 'print_bridge'; })[0] || {}).id);
        var fallback = select([['', '— geen —']].concat(d.printers.filter(function (x) { return !p || x.id !== p.id; }).map(function (x) { return [x.id, x.name]; })), p ? p.fallback_printer_id : '');
        var check = function (text, on) { var i = document.createElement('input'); i.type = 'checkbox'; i.checked = !!on; var l = el('label', ' ' + text, 'inline'); l.insertBefore(i, l.firstChild); return [l, i]; };
        var cutter = check('Snijder', p && p.has_cutter);
        var drawer = check('Kassalade aangesloten', p && p.has_drawer);
        var active = check('Actief', !p || p.is_active);
        var bridgeOnly = [labeled('IP-adres in je netwerk', address), labeled('Verbinding', transport), labeled('Print-bridge', bridge)];
        [labeled('Naam', name), labeled('Hoe drukt deze printer af?', driver)].concat(bridgeOnly).concat([labeled('Papier', paper), labeled('Reserveprinter', fallback)])
            .forEach(function (x) { f.appendChild(x); });
        var syncDriver = function () {
            var direct = driver.value === 'epson_sdp';
            bridgeOnly.forEach(function (l) { l.hidden = direct; });
            address.required = !direct;
        };
        driver.addEventListener('change', syncDriver);
        syncDriver();
        var checks = el('div', null, 'checks');
        [cutter[0], drawer[0], active[0]].forEach(function (x) { checks.appendChild(x); });
        f.appendChild(checks);
        var bar = el('div', null, 'toolbar');
        var save = el('button', p ? 'Bewaren' : 'Toevoegen', 'btn');
        save.type = 'submit';
        bar.appendChild(save);
        bar.appendChild(button('Annuleren', 'btn-secondary', function () { box.textContent = ''; }));
        f.appendChild(bar);
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var payload = {
                location_id: state.location, name: name.value.trim(), driver: driver.value, address: address.value.trim(), transport: transport.value,
                paper_width_mm: parseInt(paper.value, 10), bridge_device_id: bridge.value ? parseInt(bridge.value, 10) : null,
                fallback_printer_id: fallback.value ? parseInt(fallback.value, 10) : null,
                has_cutter: cutter[1].checked, has_drawer: drawer[1].checked, is_active: active[1].checked
            };
            (p ? api.put('/api/v1/printers/' + p.id, payload) : api.post('/api/v1/printers', payload)).then(function (r) {
                ok('Printer bewaard. Druk een testbon af om te controleren.');
                box.textContent = '';
                return load().then(function () { if (r && r.sdp_url) { showSdp(payload.name, r.sdp_url); } });
            }, fail);
        });
        box.appendChild(f);
        name.focus();
    }

    window.HorecaPrinters = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('printers.manage') !== -1; });
            var s = $('[data-bind="printer-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; s.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null || !locations.some(function (l) { return l.id === state.location; })) { state.location = locations[0].id; }
            s.value = String(state.location);
            if (!state.bound) {
                state.bound = true;
                s.addEventListener('change', function () { state.location = parseInt(s.value, 10); load(); });
            }
            load();
        }
    };
})();
