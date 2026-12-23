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
        document.body.classList.toggle('is-auth', mode === 'auth'); // Sprint 19: zijbalk of aanmeldscherm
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
        return l ? l.name + (l.closed ? ' (gesloten)' : '') : '#' + id;
    }

    /** Sprint 17: rollen per vestiging (een rij per vestiging: rol of geen toegang). */
    function rolesForm(u, cell) {
        var box = api.el('div', null, 'form panel');
        var selects = [];
        state.locations.filter(function (l) { return !l.closed; }).forEach(function (l) {
            var s = document.createElement('select');
            var none = api.el('option', '— geen toegang —');
            none.value = '';
            s.appendChild(none);
            state.roles.forEach(function (r) { var o = api.el('option', r.name); o.value = r.id; s.appendChild(o); });
            var cur = u.roles.filter(function (r) { return r.location_id === l.id; })[0];
            s.value = cur ? String(cur.role_id) : '';
            s.setAttribute('data-location', String(l.id));
            s.disabled = l.permissions.indexOf('users.manage') === -1;
            selects.push(s);
            var lab = api.el('label', l.name + ' ');
            lab.appendChild(s);
            box.appendChild(lab);
        });
        var bar = api.el('div', null, 'toolbar');
        bar.appendChild(button('Rollen bewaren', function () {
            var shown = selects.map(function (s) { return parseInt(s.getAttribute('data-location'), 10); });
            // Rollen in vestigingen die hier niet staan (bv. gesloten) blijven behouden.
            var roles = u.roles.filter(function (r) { return shown.indexOf(r.location_id) === -1; }).map(function (r) { return { location_id: r.location_id, role_id: r.role_id }; });
            selects.forEach(function (s) { if (s.value) { roles.push({ location_id: parseInt(s.getAttribute('data-location'), 10), role_id: parseInt(s.value, 10) }); } });
            if (!roles.length) { api.message(msg, 'Kies minstens één vestiging, of verwijder de medewerker.'); return; }
            api.put('/api/v1/users/' + u.id + '/roles', { roles: roles }).then(function () { ok('Rollen van ' + u.display_name + ' bewaard.'); loadUsers(); }, fail);
        }));
        bar.appendChild(button('Annuleren', function () { box.remove(); }, 'btn-secondary'));
        box.appendChild(bar);
        cell.appendChild(box);
    }

    function button(text, onClick, cls) {
        var b = api.el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    /** Sprint 13: verwijderen = echt wissen zonder historiek, anders verbergen. */
    function removeItem(path, what, reload) {
        if (!window.confirm(what + ' verwijderen?\n\nWerd er nooit mee gewerkt, dan wordt het echt gewist. Anders verdwijnt het uit de lijsten en van de kassa, en blijven tickets en rapporten kloppen (terug te halen met "Toon verwijderd").')) { return; }
        api.post(path + '/delete').then(function (r) { ok(r.result === 'deleted' ? what + ' gewist.' : what + ' verborgen (er is historiek).'); reload(); }, fail);
    }
    function archivedFlag(bind) { var c = $('[data-bind="' + bind + '"]'); return c && c.checked ? '?archived=1' : ''; }

    function loadUsers() {
        return api.get('/api/v1/users' + archivedFlag('users-archived')).then(function (d) {
            var body = $('[data-bind="users"]');
            body.textContent = '';
            d.users.forEach(function (u) {
                var tr = document.createElement('tr');
                // Sprint 19: initialen in een gekleurd rondje (kleur volgt uit de naam).
                var who = api.el('td');
                var nameBox = api.el('span', null, 'person');
                var av = api.el('span', null, 'avatar avatar-sm avatar-c' + (Array.prototype.reduce.call(u.display_name || '', function (a, ch) { return a + ch.charCodeAt(0); }, 0) % 6));
                av.setAttribute('data-initials', initials(u.display_name));
                av.setAttribute('aria-hidden', 'true');
                nameBox.appendChild(av);
                nameBox.appendChild(api.el('span', u.display_name));
                who.appendChild(nameBox);
                tr.appendChild(who);
                tr.appendChild(api.el('td', u.email || '—'));
                tr.appendChild(api.el('td', u.roles.map(function (r) { return r.role_name + ' (' + locationName(r.location_id) + ')'; }).join(', ') || '—'));
                tr.appendChild(api.el('td', u.has_pin ? 'ja' : 'nee'));
                // Sprint 9 (B4): vrijwilliger met einddatum.
                var until = u.valid_until ? new Date(Date.parse(String(u.valid_until).replace(' ', 'T') + 'Z')).toLocaleString('nl-BE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '';
                var statusText = u.archived_at ? 'verwijderd' : (u.status === 'active' ? (until ? 'actief tot ' + until : 'actief') : (u.status === 'expired' ? 'verlopen (' + until + ')' : 'uitgeschakeld'));
                var statusCell = api.el('td');
                statusCell.appendChild(api.el('span', statusText, 'pill ' + (u.archived_at ? 'pill-muted' : (u.status === 'active' ? 'pill-ok' : (u.status === 'expired' ? 'pill-warn' : 'pill-muted')))));
                tr.appendChild(statusCell);
                var actions = document.createElement('td');
                if (u.archived_at) {
                    if (can('users.manage')) { actions.appendChild(button('Terughalen', function () { api.post('/api/v1/users/' + u.id + '/restore').then(function () { ok(u.display_name + ' staat terug in de lijst (nog uitgeschakeld).'); loadUsers(); }, fail); }, 'btn-secondary')); }
                } else if (can('users.manage') && u.id !== state.me.user.id) {
                    actions.appendChild(button('PIN', function () {
                        var elevated = u.roles.some(function (r) { return r.role_code === 'owner' || r.role_code === 'manager'; });
                        var pin = window.prompt('Nieuwe kassa-PIN voor ' + u.display_name + (elevated ? ' (6 cijfers: eigenaar of manager):' : ' (4-6 cijfers):'));
                        if (pin) { api.put('/api/v1/users/' + u.id + '/pin', { pin: pin }).then(function () { ok('PIN ingesteld.'); return loadUsers(); }, fail); }
                    }));
                    // Sprint 18: na herhaaldelijk een foute PIN.
                    if (u.pin_locked_recently) {
                        actions.appendChild(button('Blokkade opheffen', function () {
                            api.post('/api/v1/users/' + u.id + '/pin-unlock').then(function () { ok(u.display_name + ' kan weer aanmelden op de kassa.'); return loadUsers(); }, fail);
                        }, 'btn-secondary'));
                    }
                    if (state.locations.filter(function (l) { return !l.closed; }).length > 1) {
                        actions.appendChild(button('Rollen', function () { rolesForm(u, actions); }, 'btn-secondary'));
                    }
                    actions.appendChild(button('Geldig tot', function () {
                        var d = window.prompt('Geldig tot en met welke dag? (JJJJ-MM-DD, leeg = onbeperkt)\nTot het wisseluur van de dag erna, bv. 05:00.', '');
                        if (d === null) { return; }
                        api.put('/api/v1/users/' + u.id + '/valid-until', { valid_until: d.trim() || null }).then(function () { ok(d.trim() ? 'Einddatum ingesteld.' : 'Geen einddatum meer.'); return loadUsers(); }, fail);
                    }, 'btn-secondary'));
                    if (can('organization.manage') && u.has_password) {
                        actions.appendChild(button('MFA reset', function () {
                            if (window.confirm('Tweestapsverificatie van ' + u.display_name + ' resetten? Die persoon moet ze bij de volgende aanmelding opnieuw instellen.')) {
                                api.post('/api/v1/users/' + u.id + '/mfa/reset').then(function () { ok('MFA gereset voor ' + u.display_name + '.'); }, fail);
                            }
                        }, 'btn-secondary'));
                    }
                    actions.appendChild(u.status === 'active'
                        ? button('Uitschakelen', function () { api.post('/api/v1/users/' + u.id + '/disable').then(loadUsers, fail); }, 'btn-secondary')
                        : button('Activeren', function () { api.post('/api/v1/users/' + u.id + '/enable').then(loadUsers, fail); }));
                    actions.appendChild(button('Verwijderen', function () { removeItem('/api/v1/users/' + u.id, u.display_name, loadUsers); }, 'btn-danger'));
                }
                tr.appendChild(actions);
                body.appendChild(tr);
            });
        }, fail);
    }

    function loadDevices() {
        if (!can('devices.manage')) { return Promise.resolve(); }
        return api.get('/api/v1/devices' + archivedFlag('devices-archived')).then(function (d) {
            var body = $('[data-bind="devices"]');
            body.textContent = '';
            var labels = { pending: 'wacht op koppeling', active: 'actief', revoked: 'ingetrokken' };
            var TYPES = { pos: 'kassa', tablet: 'tablet', handheld: 'handheld', kds: 'keuken-/barscherm', print_bridge: 'print-bridge', kiosk: 'kiosk' };
            // Sprint 25: wat een kiosk extra kost (getoond bij het toevoegen).
            var kp = $('[data-bind="kiosk-price"]');
            if (kp && d.kiosk) {
                kp.textContent = d.kiosk.complimentary || d.kiosk.quote_add.free ? 'Kiosken zijn gratis voor deze vereniging.'
                    : 'Een kiosk kost ' + api.euro(d.kiosk.price_cents) + ' per maand. Met een kiosk erbij wordt je maandprijs ' + api.euro(d.kiosk.quote_add.after_cents) + ' (nu ' + api.euro(d.kiosk.quote_add.before_cents) + ').';
                kp.hidden = false;
            }
            d.devices.forEach(function (dev) {
                var tr = document.createElement('tr');
                tr.appendChild(api.el('td', dev.name + ' · ' + locationName(dev.location_id)));
                tr.appendChild(api.el('td', (TYPES[dev.type] || dev.type) + (dev.kiosk && dev.kiosk.closed ? ' (gesloten)' : '')));
                tr.appendChild(api.el('td', dev.archived_at ? 'verwijderd' : (labels[dev.status] || dev.status)));
                tr.appendChild(api.el('td', dev.last_seen_at || '—'));
                var actions = document.createElement('td');
                if (dev.archived_at) {
                    actions.appendChild(button('Terughalen', function () { api.post('/api/v1/devices/' + dev.id + '/restore').then(loadDevices, fail); }, 'btn-secondary'));
                    tr.appendChild(actions);
                    body.appendChild(tr);
                    return;
                }
                if (dev.type === 'kds') {
                    actions.appendChild(button('Afdelingen', function () { editDeviceAreas(dev, actions); }));
                }
                if (dev.kiosk) {
                    // Sprint 25: tijdelijk sluiten (bv. keuken dicht) en maximumbedrag per bestelling.
                    actions.appendChild(button(dev.kiosk.closed ? 'Kiosk openen' : 'Kiosk sluiten', function () {
                        api.put('/api/v1/devices/' + dev.id + '/kiosk', { closed: !dev.kiosk.closed }).then(function () { ok(dev.kiosk.closed ? 'De kiosk neemt weer bestellingen aan.' : 'De kiosk toont "Tijdelijk gesloten".'); return loadDevices(); }, fail);
                    }, 'btn-secondary'));
                    actions.appendChild(button('Maximum', function () {
                        var v = window.prompt('Maximumbedrag per kioskbestelling in euro (5 tot 1000):', String(dev.kiosk.max_cents / 100).replace('.', ','));
                        if (v === null) { return; }
                        var c = Math.round(parseFloat(v.replace(',', '.')) * 100);
                        if (!(c >= 500 && c <= 100000)) { api.message(msg, 'Kies een bedrag tussen 5 en 1000 euro.'); return; }
                        api.put('/api/v1/devices/' + dev.id + '/kiosk', { max_cents: c }).then(function () { ok('Maximum bewaard.'); return loadDevices(); }, fail);
                    }, 'btn-secondary'));
                    // Sprint 26: betaalwijzen en standaardtaal (de klant kan op het startscherm een andere taal kiezen).
                    var PAY = { both: 'kaart en QR-code', card: 'alleen kaart (terminal)', qr: 'alleen QR-code' };
                    var LANG = { nl: 'Nederlands', fr: 'Frans', en: 'Engels' };
                    var pay = api.el('select');
                    pay.setAttribute('aria-label', 'Betalen aan kiosk ' + dev.name);
                    Object.keys(PAY).forEach(function (k) { var o = api.el('option', 'Betalen: ' + PAY[k]); o.value = k; o.selected = (dev.kiosk.pay || 'both') === k; pay.appendChild(o); });
                    pay.addEventListener('change', function () {
                        api.put('/api/v1/devices/' + dev.id + '/kiosk', { pay: pay.value }).then(function () { ok('Betaalwijze bewaard: ' + PAY[pay.value] + '.'); return loadDevices(); }, fail);
                    });
                    var lang = api.el('select');
                    lang.setAttribute('aria-label', 'Taal van kiosk ' + dev.name);
                    Object.keys(LANG).forEach(function (k) { var o = api.el('option', 'Taal: ' + LANG[k]); o.value = k; o.selected = (dev.kiosk.language || 'nl') === k; lang.appendChild(o); });
                    lang.addEventListener('change', function () {
                        api.put('/api/v1/devices/' + dev.id + '/kiosk', { language: lang.value }).then(function () { ok('Standaardtaal bewaard: ' + LANG[lang.value] + '.'); return loadDevices(); }, fail);
                    });
                    actions.appendChild(pay);
                    actions.appendChild(lang);
                }
                if (dev.status === 'active') {
                    actions.appendChild(button('Intrekken', function () {
                        if (window.confirm('Toestel "' + dev.name + '" intrekken?')) { api.post('/api/v1/devices/' + dev.id + '/revoke').then(loadDevices, fail); }
                    }, 'btn-danger'));
                } else {
                    actions.appendChild(button('Nieuwe code', function () { api.post('/api/v1/devices/' + dev.id + '/pairing-code').then(showCode, fail).then(loadDevices); }));
                }
                actions.appendChild(button('Verwijderen', function () { removeItem('/api/v1/devices/' + dev.id, 'Toestel "' + dev.name + '"', loadDevices); }, 'btn-danger'));
                tr.appendChild(actions);
                body.appendChild(tr);
            });
        }, fail);
    }

    function editDeviceAreas(dev, container) {
        api.get('/api/v1/devices/' + dev.id + '/production-areas').then(function (d) {
            var box = api.el('div', null, 'checks');
            var boxes = d.areas.map(function (a) {
                var c = document.createElement('input');
                c.type = 'checkbox';
                c.value = a.id;
                c.checked = d.area_ids.indexOf(a.id) !== -1;
                var l = api.el('label', ' ' + a.name, 'inline');
                l.insertBefore(c, l.firstChild);
                box.appendChild(l);
                return c;
            });
            box.appendChild(button('Bewaren', function () {
                var ids = boxes.filter(function (c) { return c.checked; }).map(function (c) { return parseInt(c.value, 10); });
                api.put('/api/v1/devices/' + dev.id + '/production-areas', { area_ids: ids }).then(function () {
                    ok(ids.length ? 'Afdelingen bewaard.' : 'Geen keuze: dit scherm toont alle afdelingen.');
                    box.remove();
                }, fail);
            }));
            container.appendChild(box);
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

    // Sprint 11: "? Hulp" opent het artikel bij het actieve tabblad.
    var HELP = { start: 'eerste-stappen', users: 'personeel-vrijwilligers', roles: 'personeel-vrijwilligers', catalog: 'eerste-stappen', floor: 'eerste-stappen',
        devices: 'eerste-stappen', reports: 'rapporten-kasboek', analytics: 'rapporten-kasboek', activity: 'rapporten-kasboek', offline: 'storing', stock: 'rapporten-kasboek', deposits: 'waarborgen-leeggoed', annual: 'jaaroverzicht',
        club: 'drankkaart-evenementen-leden', billing: 'abonnement-gegevens', printers: 'printer', terminals: 'betaalterminal', audit: 'veiligheid', account: 'veiligheid',
        settings: 'abonnement-gegevens', qr: 'qr-bestellen', hardware: 'hardware', locations: 'vestigingen' };

    // Sprint 13 (R4): hoofdtabbladen met onderdelen. Een onderdeel = een paneel (data-tab/data-panel).
    /** Initialen voor het rondje: eerste letter van de eerste twee woorden. */
    function initials(name) {
        var parts = String(name || '').trim().split(/\s+/).filter(function (w) { return /[\p{L}\p{N}]/u.test(w.charAt(0)); });
        return parts.slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('') || '?';
    }

    function groupOf(name) {
        var b = $('[data-group] [data-tab="' + name + '"]');
        return b ? b.closest('[data-group]').getAttribute('data-group') : null;
    }

    function firstVisible(group) {
        var b = $$('[data-group="' + group + '"] [data-tab]').filter(function (t) { return !t.hidden; })[0];
        return b ? b.getAttribute('data-tab') : null;
    }

    /** Een groep in de zijbalk verbergen als geen enkel onderdeel ervan zichtbaar is. */
    function refreshNav() {
        $$('[data-main]').forEach(function (m) { m.hidden = firstVisible(m.getAttribute('data-main')) === null; });
        $$('[data-group]').forEach(function (g) { g.hidden = firstVisible(g.getAttribute('data-group')) === null || g.getAttribute('data-group') === 'account'; });
    }

    /** Sprint 19: zijbalk op gsm en kleine tablet (uitschuiven). */
    function setNav(open) {
        document.body.classList.toggle('nav-open', open);
        var t = $('[data-action="nav-toggle"]');
        if (t) { t.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    }

    function selectTab(name) {
        var help = $('[data-bind="help-link"]');
        if (help) { help.href = api.base + '/help' + (HELP[name] ? '/' + HELP[name] : ''); }
        var group = groupOf(name);
        $$('[data-tab]').forEach(function (t) {
            var on = t.getAttribute('data-tab') === name;
            t.classList.toggle('active', on);
            if (on) { t.setAttribute('aria-current', 'page'); } else { t.removeAttribute('aria-current'); }
        });
        $$('[data-main]').forEach(function (m) { m.classList.toggle('active', m.getAttribute('data-main') === group); });
        $$('[data-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== name; });
        // Sprint 19: titel boven het paneel (de eerste kop van het paneel) en de groep erboven.
        var panel = $('[data-panel="' + name + '"]');
        var head = panel ? panel.querySelector('h2') : null;
        var label = $('[data-main="' + group + '"]');
        $('[data-bind="page-title"]').textContent = head ? head.textContent : '';
        $('[data-bind="page-crumb"]').textContent = label && !label.hasAttribute('data-tab') ? label.textContent : (name === 'account' ? 'Account' : 'Overzicht');
        setNav(false);
        api.message(msg, '');
        ({ users: loadUsers, devices: loadDevices, roles: loadRoles, audit: loadAudit, account: function () {},
            catalog: function () { if (window.HorecaCatalog) { window.HorecaCatalog.open(state.me, msg); } },
            floor: function () { if (window.HorecaFloor) { window.HorecaFloor.open(state.me, msg); } },
            reports: function () { if (window.HorecaReports) { window.HorecaReports.open(state.me, msg); } },
            printers: function () { if (window.HorecaPrinters) { window.HorecaPrinters.open(state.me, msg); } },
            terminals: function () { if (window.HorecaTerminals) { window.HorecaTerminals.open(state.me, msg); } },
            analytics: function () { if (window.HorecaAnalytics) { window.HorecaAnalytics.open(state.me, msg); } },
            activity: function () { if (window.HorecaActivity) { window.HorecaActivity.open(state.me, msg); } },
            offline: function () { if (window.HorecaOfflineIssues) { window.HorecaOfflineIssues.open(state.me, msg); } },
            stock: function () { if (window.HorecaStock) { window.HorecaStock.open(state.me, msg); } },
            deposits: function () { if (window.HorecaDeposits) { window.HorecaDeposits.open(state.me, msg); } },
            annual: function () { if (window.HorecaAnnual) { window.HorecaAnnual.open(state.me, msg); } },
            start: function () { if (window.HorecaStart) { window.HorecaStart.open(state.me, msg); } },
            club: function () { if (window.HorecaClub) { window.HorecaClub.open(state.me, msg); } },
            qr: function () { if (window.HorecaQrAdmin) { window.HorecaQrAdmin.open(state.me, msg); } },
            hardware: function () { if (window.HorecaHardware) { window.HorecaHardware.open(state.me, msg); } },
            locations: function () {
                if (window.HorecaLocations) {
                    window.HorecaLocations.open(state.me, msg, function (done) { api.get('/api/v1/auth/me').then(function (me) { start(me, 'locations', done); }, fail); });
                }
            },
            settings: function () { if (window.HorecaSettings) { window.HorecaSettings.open(state.me, msg, reloadMe); } },
            billing: function () { if (window.HorecaBilling) { window.HorecaBilling.open(state.me, msg); } } })[name]();
    }

    /** Na het wijzigen van de functies: rechten en functies opnieuw ophalen, op hetzelfde tabblad blijven. */
    function reloadMe(done) {
        api.get('/api/v1/auth/me').then(function (me) { start(me, 'settings', done); }, fail);
    }

    var afterCodes = null;

    function showCodes(codes, then) {
        var list = $('[data-bind="mfa-codes"]');
        list.textContent = '';
        codes.forEach(function (c) { list.appendChild(api.el('li', c)); });
        afterCodes = then;
        show('mfa-codes');
    }

    function beginEnroll() {
        api.post('/api/v1/auth/mfa/enroll').then(function (d) {
            var img = $('[data-bind="mfa-qr"]');
            img.src = d.qr;
            img.hidden = false;
            $('[data-bind="mfa-secret"]').textContent = d.secret;
            show('mfa-enroll');
            $('[data-form="mfa-enroll"] [name=code]').focus();
        }, fail);
    }

    function nextStep(next) {
        api.message(msg, '');
        if (next === 'mfa_enrollment_required') { beginEnroll(); return; }
        show('mfa-verify');
        $('[data-form="mfa-verify"] [name=code]').focus();
    }

    /** Sessie verlopen: alles van het scherm weg (pagina opnieuw laden) en terug naar aanmelden. */
    function sessionExpired() {
        state.me = null;
        var go = function () { window.location.replace(api.base + '/beheer?sessie=verlopen'); };
        // Ook op de server afmelden: de browser meldt af met een kleine marge vóór de server.
        api.post('/api/v1/auth/logout').then(go, go);
    }

    function start(me, tab, done) {
        state.me = me;
        api.watchSession(me.session, sessionExpired);
        $('[data-bind="mfa-left"]').textContent = me.mfa ? me.mfa.recovery_codes_left : '?';
        state.locations = me.locations;
        // Sprint 19: naam, initialen en organisatie onderaan de zijbalk; naam van de zaak bovenaan.
        $('[data-bind="user-name"]').textContent = me.user.display_name;
        $('[data-bind="user-sub"]').textContent = me.user.email || me.organization.name;
        $('[data-bind="user-initials"]').textContent = initials(me.user.display_name);
        $$('[data-bind="org-name"]').forEach(function (n) { n.textContent = me.organization.name; });
        $$('[data-bind="org-initial"]').forEach(function (n) { n.textContent = initials(me.organization.name).charAt(0) || 'H'; });
        $$('[data-bind="location-options"]').forEach(function (s) { fillSelect(s, state.locations.filter(function (l) { return !l.closed; }), function (l) { return l.name; }); });
        $('[data-tab="devices"]').hidden = !can('devices.manage');
        $('[data-tab="catalog"]').hidden = !can('catalog.manage');
        $('[data-tab="floor"]').hidden = !can('floor.manage');
        $('[data-tab="qr"]').hidden = !can('floor.manage');
        $('[data-tab="reports"]').hidden = !can('reports.view');
        $('[data-tab="printers"]').hidden = !can('printers.manage');
        $('[data-tab="terminals"]').hidden = !can('terminals.manage');
        $('[data-tab="hardware"]').hidden = !can('devices.manage') && !can('organization.manage');
        $('[data-tab="analytics"]').hidden = !can('reports.view');
        $('[data-tab="activity"]').hidden = !can('reports.view');
        $('[data-tab="offline"]').hidden = !can('reports.view'); // Sprint 21A
        $('[data-tab="annual"]').hidden = !can('reports.view'); // Sprint 24
        var features = me.features || {};
        $('[data-tab="stock"]').hidden = (!can('stock.manage') && !can('reports.view')) || features.stock === false;
        $('[data-tab="deposits"]').hidden = !can('stock.manage') && !can('reports.view'); // Sprint 23
        $('[data-tab="roles"]').hidden = !can('users.view');
        $('[data-tab="audit"]').hidden = !can('audit.view');
        $('[data-tab="users"]').hidden = !can('users.view');
        var canStart = can('organization.manage') || can('reports.view');
        $('[data-tab="club"]').hidden = !can('club.manage') && !can('reports.view');
        $('[data-tab="billing"]').hidden = !can('organization.manage');
        $('[data-tab="locations"]').hidden = !can('organization.manage');
        if (window.HorecaBilling) { window.HorecaBilling.banner(can('organization.manage')); }
        $('[data-tab="start"]').hidden = !canStart;
        $('[data-tab="settings"]').hidden = !can('organization.manage') && !can('reports.view');
        refreshNav();
        // Btw-plichtig: de GKS-opmerking bij Kassa (X/Z) tonen; niet btw-plichtig: verbergen.
        api.get('/api/v1/organization/settings').then(function (o) { $('[data-bind="report-vat-note"]').hidden = o.vat_regime !== 'liable'; }, function () {});
        show('auth');
        // Terug van de betaalpagina van Mollie: meteen het tabblad Abonnement.
        var backFromMollie = can('organization.manage') && new URLSearchParams(window.location.search).get('abonnement') === 'terug';
        // Sprint 16: terug van het betalen van hardware.
        var backFromHardware = can('organization.manage') && new URLSearchParams(window.location.search).get('hardware') === 'terug';
        var first = tab || (backFromMollie ? 'billing' : backFromHardware ? 'hardware' : (canStart ? 'start' : (can('users.view') ? 'users' : 'account')));
        loadRoles().then(function () { selectTab(first); if (done) { done(); } });
    }

    $$('[data-tab]').forEach(function (t) { t.addEventListener('click', function () { selectTab(t.getAttribute('data-tab')); }); });
    $$('[data-main]').forEach(function (m) {
        if (m.hasAttribute('data-tab')) { return; } // Start: het onderdeel zelf
        m.addEventListener('click', function () { var t = firstVisible(m.getAttribute('data-main')); if (t) { selectTab(t); } });
    });
    $('[data-action="nav-toggle"]').addEventListener('click', function () { setNav(!document.body.classList.contains('nav-open')); });
    $('[data-action="nav-close"]').addEventListener('click', function () { setNav(false); });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && document.body.classList.contains('nav-open')) { setNav(false); } });
    $('[data-action="my-account"]').addEventListener('click', function () { selectTab('account'); });

    $('[data-form="login"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.post('/api/v1/auth/login', api.formData(ev.target)).then(function (r) { ev.target.reset(); nextStep(r.next); }, fail);
    });

    $('[data-form="mfa-verify"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.post('/api/v1/auth/mfa/verify', api.formData(ev.target)).then(function (me) { ev.target.reset(); api.message(msg, ''); start(me); }, function (err) {
            ev.target.reset();
            if (err.code === 'mfa_session_expired') { show('guest'); }
            fail(err);
        });
    });

    $('[data-form="mfa-enroll"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.post('/api/v1/auth/mfa/enroll/confirm', api.formData(ev.target)).then(function (r) {
            ev.target.reset();
            api.message(msg, '');
            showCodes(r.recovery_codes, function () { start(r); });
        }, function (err) { ev.target.reset(); fail(err); });
    });

    $('[data-action="codes-saved"]').addEventListener('click', function () {
        if (afterCodes) { var f = afterCodes; afterCodes = null; f(); }
    });

    $('[data-action="restart-login"]').addEventListener('click', function () { api.message(msg, ''); show('guest'); });

    $('[data-form="mfa-regenerate"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.post('/api/v1/auth/mfa/recovery-codes', api.formData(ev.target)).then(function (r) {
            ev.target.reset();
            showCodes(r.recovery_codes, function () {
                api.get('/api/v1/auth/me').then(function (me) { start(me, 'account', function () { ok('Nieuwe herstelcodes actief; de oude werken niet meer.'); }); });
            });
        }, function (err) { ev.target.reset(); fail(err); });
    });

    $('[data-action="logout"]').addEventListener('click', function () {
        api.stopSessionWatch();
        api.post('/api/v1/auth/logout').then(function () { state.me = null; show('guest'); }, fail);
    });

    $('[data-bind="users-archived"]').addEventListener('change', loadUsers);
    $('[data-bind="devices-archived"]').addEventListener('change', loadDevices);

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
        if (d.type === 'kiosk' && !window.confirm('Een kiosk is een betalende module (per kiosk per maand). Toevoegen?')) { return; }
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

    // ---- wachtwoord vergeten (Sprint 10)
    $('[data-action="forgot"]').addEventListener('click', function () { $('[data-form="forgot"]').hidden = false; $('[data-form="forgot"] input').focus(); });
    $('[data-form="forgot"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.post('/api/v1/auth/password/forgot', api.formData(ev.target)).then(function (r) { ev.target.reset(); ev.target.hidden = true; ok(r.message); }, fail);
    });
    var resetToken = new URLSearchParams(window.location.search).get('herstel');
    $('[data-form="reset"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        var d = api.formData(ev.target);
        if (d.password !== d.password2) { fail({ message: 'De twee wachtwoorden zijn niet gelijk.' }); return; }
        api.post('/api/v1/auth/password/reset', { token: resetToken, password: d.password }).then(function (r) {
            ev.target.reset();
            window.history.replaceState(null, '', window.location.pathname);
            resetToken = null;
            show('guest');
            ok(r.message);
        }, fail);
    });

    if (resetToken) {
        api.get('/api/v1/auth/password/reset?token=' + encodeURIComponent(resetToken)).then(function (r) {
            if (r.valid) { show('reset'); return; }
            show('guest');
            fail({ message: 'Deze link is verlopen of al gebruikt. Vraag een nieuwe aan met "Wachtwoord vergeten?".' });
        }, function (err) { show('guest'); fail(err); });
    } else {
        // Na een verlopen sessie: melding op het aanmeldscherm, en het adres weer gewoon /beheer.
        if (new URLSearchParams(window.location.search).get('sessie') === 'verlopen') {
            api.message(msg, 'Je sessie is verlopen. Meld je opnieuw aan.');
            window.history.replaceState(null, '', api.base + '/beheer');
        }
        api.get('/api/v1/auth/me').then(start, function (err) {
            if (err.code === 'mfa_required' || err.code === 'mfa_enrollment_required') { nextStep(err.code); return; }
            if (err.status !== 401) { fail(err); }
            show('guest');
        });
    }
})();
