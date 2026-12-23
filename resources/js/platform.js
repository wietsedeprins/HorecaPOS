/* HorecaPOS - platformbeheer (Sprint 10): verenigingen, abonnement, ondersteuning met toestemming. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var state = { session: null };
    var LABEL = { free: 'gratis', trial: 'proef', active: 'actief', past_due: 'betaling uitgebleven', read_only: 'alleen lezen', cancelled: 'opgezegd', blocked: 'geblokkeerd' };

    function show(mode) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) { n.hidden = n.getAttribute('data-when') !== mode; });
        document.body.classList.toggle('is-auth', mode === 'auth'); // Sprint 19: zijbalk
    }
    function fail(err) { api.message(msg, api.errorText(err)); }
    function ok(text) { api.message(msg, text, true); }
    function date(at) {
        if (!at) { return '—'; }
        var t = Date.parse(String(at).replace(' ', 'T') + 'Z');
        return isNaN(t) ? '—' : new Date(t).toLocaleDateString('nl-BE', { day: '2-digit', month: '2-digit', year: 'numeric' });
    }
    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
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
        t.appendChild(tb);
        wrap.appendChild(t);
        return wrap;
    }

    function act(id, action, body, done) {
        api.post('/api/v1/platform/organizations/' + id + '/' + action, body || {}).then(function (d) { ok('Bewaard.'); renderOrgs(d.organizations); if (done) { done(); } }, fail);
    }

    function renderOrgs(orgs) {
        var box = $('[data-bind="orgs"]');
        box.textContent = '';
        box.appendChild(table(['#', 'Vereniging', 'Abonnement', 'Proef tot', 'Betaald tot', 'Vestigingen', 'Kiosken', 'Toestellen', 'Gebruikers', 'Laatste activiteit', 'Ondersteuning', ''], orgs.map(function (o) {
            var a = el('span', null, 'actions');
            a.appendChild(button(o.complimentary ? 'Gratis uit' : 'Gratis aan', 'btn-secondary', function () { act(o.id, 'complimentary', { on: !o.complimentary }); }));
            a.appendChild(button(o.module_qr_complimentary ? 'QR gratis uit' : 'QR gratis aan', 'btn-secondary', function () { act(o.id, 'module-qr-free', { on: !o.module_qr_complimentary }); }));
            // Sprint 17: vestigingen (toeslag per extra vestiging, gratis, maximum).
            a.appendChild(button('Vestigingen', 'btn-secondary', function () {
                var price = window.prompt('Toeslag per extra vestiging per maand in euro (nu ' + api.euro(o.location_price_cents || 0) + '):', String((o.location_price_cents || 0) / 100).replace('.', ','));
                if (price === null) { return; }
                var max = window.prompt('Maximum aantal vestigingen (leeg = standaard 10):', o.max_locations ? String(o.max_locations) : '');
                if (max === null) { return; }
                var free = window.confirm('Extra vestigingen GRATIS voor ' + o.name + '?\n\nOK = gratis, Annuleren = betalend.');
                var body = { price_cents: Math.round(parseFloat(price.replace(',', '.')) * 100), complimentary: free };
                if (max.trim()) { body.max = parseInt(max, 10); }
                act(o.id, 'locations', body);
            }));
            // Sprint 25: kiosken (prijs per kiosk per maand, gratis).
            a.appendChild(button('Kiosken', 'btn-secondary', function () {
                var price = window.prompt('Prijs per kiosk per maand in euro (nu ' + api.euro(o.kiosk_price_cents || 0) + '):', String((o.kiosk_price_cents || 0) / 100).replace('.', ','));
                if (price === null) { return; }
                var free = window.confirm('Kiosken GRATIS voor ' + o.name + '?\n\nOK = gratis, Annuleren = betalend.');
                act(o.id, 'kiosk', { price_cents: Math.round(parseFloat(price.replace(',', '.')) * 100), complimentary: free });
            }));
            a.appendChild(button('Proef +', 'btn-secondary', function () {
                var d = parseInt(window.prompt('Proef verlengen met hoeveel dagen (1–90)?', '15') || '', 10);
                if (d) { act(o.id, 'extend-trial', { days: d }); }
            }));
            a.appendChild(o.blocked
                ? button('Deblokkeren', 'btn-secondary', function () { act(o.id, 'unblock'); })
                : button('Blokkeren', 'btn-danger', function () {
                    var r = window.prompt('Reden van de blokkering (zichtbaar in de audit-log van de vereniging):', '');
                    if (r && r.trim().length >= 3) { act(o.id, 'block', { reason: r.trim() }); }
                }));
            if (o.deletable) {
                a.appendChild(button('Verwijderen', 'btn-danger', function () {
                    var c = window.prompt('DEFINITIEF verwijderen, met alle gegevens. Typ de naam "' + o.name + '" om te bevestigen:', '');
                    if (c) { act(o.id, 'delete', { confirm: c }); }
                }));
            }
            if (o.support_until) { a.appendChild(button('Bekijken', '', function () { support(o); })); }
            return [o.id, o.name + (o.demo ? ' (demo)' : ''), (LABEL[o.subscription] || o.subscription) + (o.module_qr_complimentary ? ' + QR (gratis)' : (o.module_qr ? ' + QR' : '')), o.complimentary ? '—' : date(o.trial_ends_at), date(o.paid_until), o.locations + (o.locations > 1 ? (o.locations_complimentary ? ' (extra gratis)' : ' (+' + api.euro((o.locations - 1) * o.location_price_cents) + ')') : ''), o.kiosks ? o.kiosks + (o.kiosk_complimentary ? ' (gratis)' : ' (+' + api.euro(o.kiosks * (o.kiosk_price_cents || 0)) + ')') : '—', o.devices, o.users, date(o.last_activity), o.support_until ? 'tot ' + date(o.support_until) : '—', a];
        })));
    }

    function support(o) {
        var box = $('[data-bind="support"]');
        box.textContent = '';
        api.get('/api/v1/platform/organizations/' + o.id + '/support').then(function (s) {
            box.appendChild(el('h3', 'Ondersteuning: ' + o.name + ' (alleen lezen, tot ' + date(s.grant.expires_at) + ')', 'small-title'));
            if (s.grant.reason) { box.appendChild(el('p', 'Vraag: ' + s.grant.reason, 'muted')); }
            box.appendChild(el('h4', 'Toestellen'));
            box.appendChild(table(['Naam', 'Soort', 'Status', 'Laatst gezien'], s.devices.map(function (d) { return [d.name, d.type, d.status, d.last_seen_at || '—']; })));
            box.appendChild(el('h4', 'Printers'));
            box.appendChild(table(['Naam', 'Actief', 'Laatst gezien', 'Status', 'Fout'], s.printers.map(function (p) { return [p.name, p.is_active ? 'ja' : 'nee', p.last_seen_at || '—', p.last_status || '', p.last_error || '']; })));
            box.appendChild(el('h4', 'Recente handelingen'));
            box.appendChild(table(['Wanneer', 'Actie'], s.audit.map(function (a) { return [a.occurred_at, a.action]; })));
        }, fail);
    }

    /** Sprint 11: facturen per kwartaal, CSV voor de boekhouding, creditnota. */
    var period = null;
    function loadInvoices() {
        var qs = period ? '?year=' + period.year + '&quarter=' + period.quarter : '';
        api.get('/api/v1/platform/invoices' + qs).then(function (d) {
            period = { year: d.year, quarter: d.quarter };
            var box = $('[data-bind="invoices"]');
            box.textContent = '';
            var bar = el('div', null, 'toolbar');
            bar.appendChild(button('‹', 'btn-secondary', function () { period.quarter -= 1; if (period.quarter < 1) { period.quarter = 4; period.year -= 1; } loadInvoices(); }));
            bar.appendChild(el('strong', d.year + ' · kwartaal ' + d.quarter));
            bar.appendChild(button('›', 'btn-secondary', function () { period.quarter += 1; if (period.quarter > 4) { period.quarter = 1; period.year += 1; } loadInvoices(); }));
            var csv = el('a', 'CSV voor de boekhouding', 'btn btn-small btn-secondary');
            csv.href = api.base + '/api/v1/platform/invoices?year=' + d.year + '&quarter=' + d.quarter + '&format=csv';
            bar.appendChild(csv);
            box.appendChild(bar);
            if (!d.enabled) { box.appendChild(el('p', 'Facturen staan uit: vul de gegevens van de verkoper in .env in (INVOICE_SELLER_…).', 'muted small')); }
            var total = 0;
            box.appendChild(table(['Nummer', 'Soort', 'Datum', 'Klant', 'Totaal', ''], d.invoices.map(function (i) {
                total += i.total_cents;
                var a = el('span', null, 'actions');
                var v = el('a', 'Bekijken', 'btn btn-small btn-secondary');
                v.href = api.base + '/factuur?id=' + i.id + '&bron=platform';
                v.target = '_blank';
                v.rel = 'noopener';
                a.appendChild(v);
                if (i.kind === 'invoice' && !i.credited_by) {
                    a.appendChild(button('Crediteren', 'btn-danger', function () {
                        var r = window.prompt('Creditnota voor factuur ' + i.number + ' (' + api.euro(i.total_cents) + '). Reden:', '');
                        if (r && r.trim().length >= 3) { api.post('/api/v1/platform/invoices/' + i.id + '/credit', { reason: r.trim() }).then(function () { ok('Creditnota gemaakt.'); loadInvoices(); }, fail); }
                    }));
                }
                return [i.number, i.kind === 'invoice' ? 'factuur' : 'creditnota' + (i.credits ? ' (' + i.credits + ')' : ''), date(i.issued_at), i.customer.name, api.euro(i.total_cents), a];
            })));
            box.appendChild(el('p', 'Totaal dit kwartaal: ' + api.euro(total), 'small'));
        }, function () {});
    }

    /** Sprint 11 (P5): controlelijst; zet zelf niets aan. */
    function renderLaunch(d) {
        var box = $('[data-bind="launch"]');
        box.textContent = '';
        var ul = el('ul', null, 'launch-list');
        d.checks.forEach(function (c) {
            var li = el('li', null, c.ok ? 'ok' : 'todo');
            li.appendChild(el('strong', (c.ok ? '✔ ' : '✘ ') + c.label));
            if (c.help) { li.appendChild(el('div', c.help, 'muted small')); }
            ul.appendChild(li);
        });
        box.appendChild(ul);
        if (d.mail) {
            box.appendChild(el('p', 'E-mail: MAIL_DRIVER=' + d.mail.driver + (d.mail.smtp_host ? ' (' + d.mail.smtp_host + ')' : '') + ', afzender ' + (d.mail.from || '(leeg)') + '.', 'muted small'));
        }
        var bar = el('div', null, 'toolbar');
        bar.appendChild(button('Testmail sturen', 'btn-secondary', function () {
            api.post('/api/v1/platform/launch/test-mail').then(function (r) {
                renderLaunch(r);
                var t = r.test_mail;
                if (t.sent) { ok('Testmail verstuurd naar ' + t.to + '. Kijk in je inbox (en de spam).'); }
                else { api.message(msg, 'Testmail NIET verstuurd: ' + t.error); }
            }, fail);
        }));
        bar.appendChild(button('Back-up gecontroleerd', 'btn-secondary', function () {
            if (window.confirm('Heb je zelf gecontroleerd dat er een recente back-up van de database is, en weet je hoe je ze terugzet?')) {
                api.post('/api/v1/platform/launch/backup').then(function (r) { renderLaunch(r); }, fail);
            }
        }));
        box.appendChild(bar);
        box.appendChild(el('p', 'Nu: zelf aanmelden ' + (d.signup_enabled ? 'AAN' : 'uit') + ', vindbaar voor zoekmachines ' + (d.site_public ? 'AAN' : 'uit') + '.', 'small'));
        box.appendChild(el('p', d.ready
            ? 'Alles in orde. Zet in .env SIGNUP_ENABLED=true (zelf aanmelden) en SITE_PUBLIC=true (vindbaar). Dat doe je zelf; HorecaPOS zet niets automatisch aan.'
            : 'Nog niet klaar: werk eerst de punten met ✘ af.', d.ready ? 'small' : 'muted small'));
    }

    // Sprint 20: back-ups (in stappen, zonder cron) en bewaking.
    function size(b) {
        if (!b) { return '—'; }
        return b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' kB';
    }
    function when(at) {
        if (!at) { return '—'; }
        var t = Date.parse(String(at).replace(' ', 'T') + 'Z');
        return isNaN(t) ? '—' : new Date(t).toLocaleString('nl-BE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }
    var backupBusy = false;
    function stepBackup(id, status) {
        api.post('/api/v1/platform/backups/' + id + '/step').then(function (p) {
            if (p.status === 'running') {
                status.textContent = 'Bezig: tabel ' + p.tables_done + ' van ' + p.table_count + ', ' + p.row_count.toLocaleString('nl-BE') + ' rijen…';
                window.setTimeout(function () { stepBackup(id, status); }, 250);
                return;
            }
            backupBusy = false;
            if (p.status === 'done') { ok('Back-up klaar: ' + p.row_count.toLocaleString('nl-BE') + ' rijen, ' + size(p.size_bytes) + '.'); }
            else { api.message(msg, 'Back-up mislukt (' + (p.error_code || 'onbekend') + ').'); }
            loadBackups();
            loadMonitor();
        }, function (e) { backupBusy = false; fail(e); loadBackups(); });
    }
    function renderBackups(d) {
        var box = $('[data-bind="backups"]');
        box.textContent = '';
        box.appendChild(el('p', 'HorecaPOS maakt zelf elke nacht (en na een Z-rapport) een back-up van de hele database, in kleine stappen zodat geen enkele aanvraag te lang duurt. '
            + 'Bewaard: de laatste ' + d.keep_latest + ' en één per week voor ' + d.keep_weeks + ' weken. Download er geregeld een en bewaar die buiten de server.', 'small'));
        var status = el('p', d.running ? 'Er loopt een back-up (tabel ' + d.running.tables_done + ' van ' + d.running.table_count + ').' : '', 'small');
        status.setAttribute('data-bind', 'backup-status');
        var bar = el('div', null, 'btn-row');
        bar.appendChild(button('Nu back-up maken', '', function () {
            if (backupBusy) { return; }
            backupBusy = true;
            status.textContent = 'Back-up starten…';
            api.post('/api/v1/platform/backups').then(function (p) { stepBackup(p.id, status); }, function (e) { backupBusy = false; fail(e); });
        }));
        box.appendChild(bar);
        box.appendChild(status);
        if (d.running && !backupBusy) { backupBusy = true; stepBackup(d.running.id, status); }
        var label = { done: 'Gelukt', running: 'Bezig', failed: 'Mislukt' };
        box.appendChild(table(['Gestart', 'Soort', 'Status', 'Rijen', 'Grootte', 'Door', 'Bestand'], d.backups.map(function (b) {
            var file;
            if (b.available) {
                file = el('a', 'Downloaden');
                file.href = api.base + '/api/v1/platform/backups/' + b.id + '/download';
                file.setAttribute('download', b.file_name);
            } else {
                file = el('span', b.removed_at ? 'opgeruimd' : '—', 'muted');
            }
            return [when(b.started_at), b.trigger_type === 'auto' ? 'automatisch' : 'met de hand', (label[b.status] || b.status) + (b.error_code ? ' (' + b.error_code + ')' : ''),
                b.row_count ? b.row_count.toLocaleString('nl-BE') : '—', size(b.size_bytes), b.started_by || 'systeem', file];
        })));
    }
    function loadBackups() {
        api.get('/api/v1/platform/backups').then(renderBackups, function () {});
    }
    function renderMonitor(d) {
        var box = $('[data-bind="monitor"]');
        box.textContent = '';
        box.appendChild(el('h3', 'Toestand'));
        var bk = d.backup || {};
        box.appendChild(el('p', bk.problem ? '✘ Back-up: ' + bk.problem : '✔ Laatste geslaagde back-up: ' + when(bk.last && bk.last.finished_at), 'small'));
        box.appendChild(el('p', d.recipients > 0 ? 'Meldingen gaan per e-mail naar ' + d.recipients + ' adres(sen) (platformbeheerders en MONITOR_EMAIL).' : '✘ Niemand krijgt meldingen: er is geen actieve platformbeheerder en geen MONITOR_EMAIL.', 'small'));
        box.appendChild(el('h3', 'Achtergrondtaken'));
        box.appendChild(table(['Taak', 'Laatst gelopen', 'Elke'], d.tasks.map(function (t) {
            return [t.task, t.last_run_at ? when(t.last_run_at) : 'nog niet', t.interval_seconds >= 3600 ? Math.round(t.interval_seconds / 3600) + ' u' : Math.round(t.interval_seconds / 60) + ' min'];
        })));
        box.appendChild(el('h3', 'Fouten (' + d.errors_24h + ' in de laatste 24 uur)'));
        box.appendChild(el('p', 'Alleen soort, plaats in de code en route worden bewaard; nooit de foutboodschap, gegevens of persoonsgegevens. Zoek de referentie op in storage/logs voor details.', 'muted small'));
        box.appendChild(d.errors.length === 0 ? el('p', 'Geen fouten geregistreerd.', 'small') : table(['Laatst', 'Aantal', 'Soort', 'Klasse', 'Plaats', 'Route', 'Referentie'], d.errors.map(function (e) {
            return [when(e.last_seen_at), String(e.occurrences), e.kind === 'task' ? 'taak' : 'aanvraag', e.exception_class, e.location || '—', ((e.method || '') + ' ' + (e.route || '')).trim() || '—', e.last_reference || '—'];
        })));
    }
    function loadMonitor() {
        api.get('/api/v1/platform/monitor').then(renderMonitor, function () {});
    }

    function loadAll() {
        api.get('/api/v1/platform/launch').then(renderLaunch, function () {});
        loadInvoices();
        loadBackups();
        loadMonitor();
        // Sprint 16: hardware (aanvragen, bestellingen, verhuur, catalogus).
        if (window.HorecaPlatformHardware) { window.HorecaPlatformHardware.load(msg); }
        api.get('/api/v1/platform/organizations').then(function (d) { renderOrgs(d.organizations); }, fail);
        api.get('/api/v1/platform/audit').then(function (d) {
            var box = $('[data-bind="audit"]');
            box.textContent = '';
            box.appendChild(table(['Wanneer', 'Wie', 'Vereniging', 'Actie'], d.entries.slice(0, 50).map(function (e) { return [e.occurred_at, e.display_name || '—', e.organization_id || '—', e.action]; })));
        }, function () {});
    }

    function signedIn(user) {
        // Verlopen sessie: meteen terug naar aanmelden (pagina opnieuw laden, niets blijft staan).
        api.watchSession(state.session || { idle_seconds: 1800 }, function () {
            var go = function () { window.location.replace(api.base + '/platform?sessie=verlopen'); };
            api.post('/api/v1/platform/logout').then(go, go); // ook op de server afmelden
        });
        $('[data-bind="user-name"]').textContent = user.display_name;
        $('[data-bind="user-sub"]').textContent = user.email || 'Platformbeheer';
        $('[data-bind="user-initials"]').textContent = String(user.display_name || '?').trim().split(/\s+/).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('');
        show('auth');
        loadAll();
    }

    $('[data-form="login"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.post('/api/v1/platform/login', api.formData(ev.target)).then(function (r) {
            ev.target.reset();
            if (r.next === 'mfa_enroll') {
                api.post('/api/v1/platform/mfa/enroll').then(function (e) {
                    $('[data-bind="qr"]').src = e.qr;
                    $('[data-bind="secret"]').textContent = e.secret;
                    show('enroll');
                }, fail);
            } else { show('mfa'); }
        }, fail);
    });
    ['verify', 'verify-enroll'].forEach(function (f) {
        $('[data-form="' + f + '"]').addEventListener('submit', function (ev) {
            ev.preventDefault();
            api.post('/api/v1/platform/mfa/verify', api.formData(ev.target)).then(function (r) { ev.target.reset(); api.message(msg, ''); signedIn(r.user); }, function (err) {
                ev.target.reset();
                if (err.code === 'mfa_session_expired') { show('guest'); }
                fail(err);
            });
        });
    });
    // Sprint 19: zijbalk op gsm.
    function setNav(open) {
        document.body.classList.toggle('nav-open', open);
        $('[data-action="nav-toggle"]').setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    $('[data-action="nav-toggle"]').addEventListener('click', function () { setNav(!document.body.classList.contains('nav-open')); });
    $('[data-action="nav-close"]').addEventListener('click', function () { setNav(false); });
    Array.prototype.forEach.call(document.querySelectorAll('.side-nav a'), function (a) { a.addEventListener('click', function () { setNav(false); }); });
    $('[data-action="logout"]').addEventListener('click', function () { api.stopSessionWatch(); api.post('/api/v1/platform/logout').then(function () { show('guest'); }, fail); });

    if (new URLSearchParams(window.location.search).get('sessie') === 'verlopen') {
        api.message(msg, 'Je sessie is verlopen. Meld je opnieuw aan.');
        window.history.replaceState(null, '', api.base + '/platform');
    }
    api.get('/api/v1/platform/me').then(function (d) { state.session = d.session; signedIn(d.user); }, function () { show('guest'); });
    // Sprint 15: demovereniging voor de startpagina.
    var demoBtn = document.querySelector('[data-action="demo"]');
    if (demoBtn) {
        demoBtn.addEventListener('click', function () {
            api.post('/api/v1/platform/demo', {}).then(function (d) {
                ok(d.created ? 'Demovereniging aangemaakt. De startpagina toont nu "Scan mij".' : 'De demovereniging bestaat al.');
                renderOrgs(d.organizations);
            }, fail);
        });
    }
})();
