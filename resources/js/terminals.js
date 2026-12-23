/* HorecaPOS - back-office: betaalterminal (Mollie, SumUp of oefenterminal; Sprint 10: Mollie), terminals koppelen en toewijzen,
   betalingen die lukten maar aan geen ticket hangen (Sprint 7). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, data: null, bound: false, available: [] };
    var STATUS = { pending: 'bezig', succeeded: 'betaald', failed: 'mislukt', cancelled: 'geannuleerd', expired: 'verlopen' };
    var PAIRING = { unknown: 'onbekend', processing: 'wacht op de terminal', paired: 'gekoppeld', expired: 'koppeling verlopen' };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(text) { api.message(state.msg, text, true); }

    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function input(type, value, attrs) {
        var i = document.createElement('input');
        i.type = type;
        i.value = value || '';
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }

    function labeled(text, node, hint) {
        var l = el('label', text);
        l.appendChild(node);
        if (hint) { l.appendChild(el('span', hint, 'muted small')); }
        return l;
    }

    function time(iso) { return iso ? new Date(Date.parse(String(iso).replace(' ', 'T') + 'Z')).toLocaleString('nl-BE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : ''; }

    function load() {
        return api.get('/api/v1/terminals?location_id=' + state.location).then(function (d) { state.data = d; render(); }, fail);
    }

    function render() {
        var d = state.data;
        var body = $('[data-terminals-body]');
        body.textContent = '';
        renderProvider(body, d.provider);
        renderQr(body, d);
        if (!d.provider) { return; }
        renderTerminals(body, d);
        renderUnattached(body, d.unattached);
        renderRecent(body, d.recent);
    }

    // ---- aanbieder
    function renderProvider(body, p) {
        body.appendChild(el('h3', '1. Aanbieder', 'small-title'));
        var f = el('form', null, 'form grid-form');
        var type = document.createElement('select');
        [['mollie', 'Mollie (betaalterminal)'], ['sumup', 'SumUp (Solo)'], ['simulator', 'Oefenterminal (geen echt geld)']].forEach(function (o) { var opt = el('option', o[1]); opt.value = o[0]; type.appendChild(opt); });
        type.value = p ? p.type : 'mollie';
        var mollieKey = input('password', '', { maxlength: 200, autocomplete: 'new-password', placeholder: p && p.type === 'mollie' && p.api_key_set ? '•••••••• (ingesteld, leeg = ongewijzigd)' : 'test_… of live_…' });
        var merchant = input('text', p && p.merchant_code ? p.merchant_code : '', { maxlength: 32, autocomplete: 'off', placeholder: 'bv. MC1A2B3C' });
        var key = input('password', '', { maxlength: 200, autocomplete: 'new-password', placeholder: p && p.api_key_set ? '•••••••• (ingesteld, leeg = ongewijzigd)' : 'sup_sk_…' });
        var appId = input('text', p && p.affiliate_app_id ? p.affiliate_app_id : '', { maxlength: 100, autocomplete: 'off' });
        var affKey = input('password', '', { maxlength: 200, autocomplete: 'new-password', placeholder: p && p.affiliate_key_set ? '•••••••• (ingesteld)' : '' });
        f.appendChild(labeled('Soort', type));
        var sumupFields = [
            labeled('Merchant code', merchant, 'In je SumUp-profiel (Instellingen → Profiel).'),
            labeled('API-sleutel', key, 'SumUp Developer → API keys. Wordt versleuteld bewaard en nooit meer getoond.'),
            labeled('Affiliate App ID', appId, 'SumUp vraagt een affiliate key voor de Cloud API (Developer → Affiliate keys).'),
            labeled('Affiliate key', affKey)
        ];
        sumupFields.forEach(function (x) { f.appendChild(x); });
        var mollieFields = [labeled('API-sleutel van Mollie', mollieKey, 'Mollie → Ontwikkelaars → API-sleutels. Begin met de testsleutel (test_…). Wordt versleuteld bewaard en nooit meer getoond.')];
        mollieFields.forEach(function (x) { f.appendChild(x); });
        var toggle = function () {
            sumupFields.forEach(function (x) { x.hidden = type.value !== 'sumup'; });
            mollieFields.forEach(function (x) { x.hidden = type.value !== 'mollie'; });
        };
        type.addEventListener('change', toggle);
        toggle();
        var save = el('button', 'Opslaan', 'btn');
        save.type = 'submit';
        f.appendChild(save);
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var payload = { type: type.value };
            if (type.value === 'mollie' && mollieKey.value) { payload.api_key = mollieKey.value.trim(); }
            if (type.value === 'sumup') {
                payload.merchant_code = merchant.value.trim();
                if (key.value) { payload.api_key = key.value; }
                payload.affiliate_app_id = appId.value.trim();
                if (affKey.value) { payload.affiliate_key = affKey.value; }
            }
            api.put('/api/v1/terminals/provider', payload).then(function () { ok('Aanbieder bewaard.'); return load(); }, fail);
        });
        body.appendChild(f);
        if (p) {
            var bar = el('div', null, 'toolbar');
            if (p.type === 'sumup' || p.type === 'mollie') {
                var who = p.type === 'mollie' ? 'Mollie' : 'SumUp';
                bar.appendChild(button('Verbinding testen', 'btn-secondary', function () {
                    api.post('/api/v1/terminals/test').then(function (r) { state.available = r.available || []; ok('Verbinding met ' + who + ' in orde: ' + r.readers + ' terminal(s) bij ' + who + '.'); return load(); }, fail);
                }));
                bar.appendChild(el('span', p.webhook ? '✓ ' + who + ' meldt resultaten ook rechtstreeks (webhook).' : 'Resultaten worden opgevraagd (geen webhook: APP_URL is geen https).', 'muted small'));
            } else {
                bar.appendChild(el('span', '⚠ Oefenterminal: elke betaling lukt na 4 s (bedrag op ,13 wordt geweigerd). Er gaat geen echt geld over; gebruik dit niet tijdens de dienst.', 'muted small'));
            }
            body.appendChild(bar);
        }
    }

    // ---- Sprint 26: QR-code op de kiosk (Bancontact via Mollie), ook naast een SumUp-terminal.
    function renderQr(body, d) {
        var q = d.qr || {};
        body.appendChild(el('h3', 'QR-code op de kiosk (Bancontact)', 'small-title'));
        var info = q.simulator ? 'Oefenterminal actief: de kiosk toont een oefen-QR die na 4 s "betaald" is.'
            : q.available ? '✓ De kiosk kan een QR-code tonen (Mollie).'
                : q.mollie_key_set ? '⚠ Er is een Mollie-sleutel, maar APP_URL is geen https-adres: Mollie kan de klant dan niet terugsturen.'
                    : 'Nog geen QR-betaling. Vul de API-sleutel van Mollie in (ook als je terminal van SumUp is).';
        body.appendChild(el('p', info, 'muted small'));
        if (d.provider && d.provider.type === 'mollie') {
            body.appendChild(el('p', 'Je terminal is van Mollie: de QR-code gebruikt dezelfde sleutel.', 'muted small'));
            return;
        }
        var f = el('form', null, 'form grid-form');
        var key = input('password', '', { maxlength: 200, autocomplete: 'new-password', placeholder: q.mollie_key_set ? '•••••••• (ingesteld)' : 'test_… of live_…' });
        f.appendChild(labeled('API-sleutel van Mollie', key, 'Mollie → Ontwikkelaars → API-sleutels. Begin met de testsleutel (test_…). Wordt versleuteld bewaard en nooit meer getoond.'));
        var save = el('button', 'Sleutel opslaan', 'btn');
        save.type = 'submit';
        f.appendChild(save);
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (!key.value.trim()) { api.message(state.msg, 'Vul de sleutel in.'); return; }
            api.put('/api/v1/terminals/qr-key', { api_key: key.value.trim() }).then(function () { ok('Sleutel voor QR-betalingen bewaard.'); return load(); }, fail);
        });
        body.appendChild(f);
    }

    // ---- terminals en toewijzing
    function renderTerminals(body, d) {
        body.appendChild(el('h3', '2. Terminals', 'small-title'));
        var wrap = el('div', null, 'table-wrap');
        var table = el('table', null, 'table');
        var head = el('tr');
        ['Naam', 'Koppeling', 'Status', ''].forEach(function (h) { head.appendChild(el('th', h)); });
        table.appendChild(el('thead')).appendChild(head);
        var tb = el('tbody');
        d.terminals.forEach(function (t) {
            var tr = el('tr');
            tr.appendChild(el('td', t.name + (t.provider === 'simulator' ? ' (oefening)' : '')));
            tr.appendChild(el('td', PAIRING[t.status] || t.status));
            var st = el('td', '—');
            tr.appendChild(st);
            var act = el('td');
            act.appendChild(button('Status', 'btn-secondary', function () {
                st.textContent = '…';
                api.get('/api/v1/terminals/' + t.id + '/status').then(function (s) {
                    st.textContent = (s.online ? '🟢 online' : '🔴 offline') + (s.battery !== null ? ' · batterij ' + s.battery + ' %' : '') + (s.state ? ' · ' + s.state : '');
                }, function (e) { st.textContent = api.errorText(e); });
            }));
            act.appendChild(button('Ontkoppelen', 'btn-danger', function () {
                if (!window.confirm('Terminal "' + t.name + '" ontkoppelen? Toestellen die hem gebruiken, betalen daarna weer manueel met kaart.')) { return; }
                fetchDelete('/api/v1/terminals/' + t.id).then(function () { ok('Terminal ontkoppeld.'); return load(); }, fail);
            }));
            tr.appendChild(act);
            tb.appendChild(tr);
        });
        if (!d.terminals.length) {
            var tr0 = el('tr');
            var td0 = el('td', 'Nog geen terminal gekoppeld.', 'muted');
            td0.colSpan = 4;
            tr0.appendChild(td0);
            tb.appendChild(tr0);
        }
        table.appendChild(tb);
        wrap.appendChild(table);
        body.appendChild(wrap);

        // koppelen
        var sim = d.provider.type === 'simulator';
        var mollie = d.provider.type === 'mollie';
        var f = el('form', null, 'form grid-form');
        var name = input('text', sim ? 'Oefenterminal' : (mollie ? 'Terminal toog' : 'Solo toog'), { maxlength: 60 });
        var code = input('text', '', { maxlength: 12, autocomplete: 'off', placeholder: 'bv. AB12CD34', inputmode: 'text' });
        f.appendChild(labeled('Naam', name));
        if (mollie) {
            // Mollie: de terminal is al aan je Mollie-account gekoppeld; kies hem uit de lijst.
            code = document.createElement('select');
            var avail = (state.available || []).filter(function (a) { return a.status === 'paired' && !d.terminals.some(function (t) { return t.external_id === a.external_id; }); });
            if (!avail.length) { var none = el('option', 'Tik eerst op "Verbinding testen" om je Mollie-terminals op te halen'); none.value = ''; code.appendChild(none); }
            avail.forEach(function (a) { var o = el('option', a.name + ' (' + a.external_id + ')'); o.value = a.external_id; code.appendChild(o); });
            f.appendChild(labeled('Mollie-terminal', code, 'Een nieuwe terminal koppel je eerst in het Mollie-dashboard. Alleen actieve terminals staan in de lijst.'));
        } else if (!sim) { f.appendChild(labeled('Koppelcode van de Solo', code, 'De Solo toont een code van 8 of 9 tekens als je hem koppelt voor de API. Meld de Solo daarvoor eerst af.')); }
        var add = el('button', sim ? '+ Oefenterminal' : '+ Terminal koppelen', 'btn');
        add.type = 'submit';
        f.appendChild(add);
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            api.post('/api/v1/terminals', { location_id: state.location, name: name.value.trim(), pairing_code: code.value.trim() }).then(function () {
                ok(sim ? 'Oefenterminal toegevoegd.' : (mollie ? 'Mollie-terminal gekoppeld.' : 'Terminal gekoppeld. Bevestig zo nodig op de Solo; daarna staat hij op "gekoppeld" (Verbinding testen).'));
                return load();
            }, fail);
        });
        body.appendChild(f);

        // toewijzen
        body.appendChild(el('h3', '3. Welke terminal bij welk kassatoestel', 'small-title'));
        if (!d.devices.length) { body.appendChild(el('p', 'Nog geen kassatoestellen in deze vestiging.', 'muted')); }
        d.devices.forEach(function (dev) {
            var s = document.createElement('select');
            [['', 'Geen (kaart manueel)']].concat(d.terminals.map(function (t) { return [String(t.id), t.name]; })).forEach(function (o) { var opt = el('option', o[1]); opt.value = o[0]; s.appendChild(opt); });
            s.value = dev.payment_terminal_id ? String(dev.payment_terminal_id) : '';
            s.addEventListener('change', function () {
                api.put('/api/v1/terminals/assign', { device_id: dev.id, terminal_id: s.value ? parseInt(s.value, 10) : null }).then(function () { ok(dev.name + ': bewaard. Herlaad de kassa op dat toestel.'); }, fail);
            });
            body.appendChild(labeled(dev.name, s));
        });
    }

    // ---- betaald zonder ticket (H7)
    function renderUnattached(body, list) {
        body.appendChild(el('h3', '4. Betaald op de terminal, maar zonder ticket', 'small-title'));
        if (!list.length) { body.appendChild(el('p', 'Niets openstaand. 👍', 'muted')); return; }
        body.appendChild(el('p', 'Deze betalingen lukten op de terminal, maar hangen aan geen ticket (bv. kassa uitgevallen). Gebruik ze bij het afrekenen op de kassa ("Betaalde kaartbetaling gebruiken"), of betaal terug in de app of het dashboard van je betaalaanbieder en markeer ze hier als afgehandeld.', 'alert printer-alert'));
        list.forEach(function (p) {
            var row = el('div', null, 'toolbar');
            row.appendChild(el('span', (p.kind === 'refund' ? 'Terugbetaling ' : '') + api.euro(p.amount_cents) + (p.tip_cents ? ' + fooi ' + api.euro(p.tip_cents) : '') + ' · ' + time(p.created_at) + (p.reference ? ' · ' + p.reference : '')));
            row.appendChild(button('Afgehandeld…', 'btn-secondary', function () {
                var note = window.prompt('Wat is ermee gebeurd? (bv. "terugbetaald in het Mollie-dashboard")', '');
                if (!note || note.trim().length < 3) { return; }
                api.post('/api/v1/terminal-payments/' + p.id + '/resolve', { note: note.trim() }).then(function () { ok('Afgehandeld.'); return load(); }, fail);
            }));
            body.appendChild(row);
        });
    }

    // ---- recent
    function renderRecent(body, list) {
        body.appendChild(el('h3', 'Laatste terminalbetalingen', 'small-title'));
        var wrap = el('div', null, 'table-wrap');
        var table = el('table', null, 'table');
        var head = el('tr');
        ['Tijd', 'Terminal', 'Wie', 'Bedrag', 'Status', 'Ticket'].forEach(function (h) { head.appendChild(el('th', h)); });
        table.appendChild(el('thead')).appendChild(head);
        var tb = el('tbody');
        list.forEach(function (p) {
            var tr = el('tr');
            [time(p.created_at), p.terminal_name, p.user_name,
                (p.kind === 'refund' ? '−' : '') + api.euro(p.amount_cents + p.tip_cents) + (p.tip_cents ? ' (fooi ' + api.euro(p.tip_cents) + ')' : ''),
                (STATUS[p.status] || p.status) + (p.reason ? ': ' + p.reason : '') + (p.resolved ? ' · afgehandeld' : ''),
                p.ticket_number ? '#' + p.ticket_number : (p.status === 'succeeded' && !p.resolved ? '⚠ geen' : '')
            ].forEach(function (v) { tr.appendChild(el('td', v)); });
            tb.appendChild(tr);
        });
        if (!list.length) {
            var tr0 = el('tr');
            var td0 = el('td', 'Nog geen betalingen.', 'muted');
            td0.colSpan = 6;
            tr0.appendChild(td0);
            tb.appendChild(tr0);
        }
        table.appendChild(tb);
        wrap.appendChild(table);
        body.appendChild(wrap);
    }

    function fetchDelete(path) {
        return api.del(path);
    }

    window.HorecaTerminals = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('terminals.manage') !== -1; });
            var s = $('[data-bind="terminal-location"]');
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
