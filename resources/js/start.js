/* HorecaPOS - back-office: startcontrole (live-sprint L5; de instellingen staan sinds Sprint 13 in instellingen.js). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, bound: false, reports: [] };
    var ICON = { ok: '✓', warn: '!', fail: '✕' };
    var LABEL = { ok: 'in orde', warn: 'nakijken', fail: 'nodig' };

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    function goTo(tab) {
        var t = document.querySelector('[data-tab="' + tab + '"]');
        if (t && !t.hidden) { t.click(); window.scrollTo(0, 0); }
    }

    function render(d) {
        var list = $('[data-bind="sc-items"]');
        list.textContent = '';
        d.items.forEach(function (i) {
            var li = el('li', null, 'check-item check-' + i.status);
            var badge = el('span', ICON[i.status] || '?', 'check-badge');
            badge.setAttribute('aria-label', LABEL[i.status] || i.status);
            li.appendChild(badge);
            var text = el('div', null, 'check-text');
            text.appendChild(el('strong', i.title));
            text.appendChild(el('div', i.detail, 'muted small'));
            li.appendChild(text);
            if (i.tab && i.tab !== 'start') {
                var b = el('button', 'Openen', 'btn btn-small btn-secondary');
                b.type = 'button';
                b.addEventListener('click', function () { goTo(i.tab); });
                li.appendChild(b);
            }
            list.appendChild(li);
        });
    }

    // Sprint 19: kerncijfers en de omzet van de laatste 7 dagen (alleen met reports.view).
    var WEEKDAY = ['zo', 'ma', 'di', 'wo', 'do', 'vr', 'za'];

    function set(bind, text, cls) {
        var n = $('[data-bind="' + bind + '"]');
        n.textContent = text;
        if (cls !== undefined) { n.className = cls; }
    }

    function compare(now, before, label) {
        if (!before) { return ['', '']; }
        var pct = Math.round((now - before) * 100 / Math.abs(before));
        return [(pct > 0 ? '+' : '') + pct + '% t.o.v. ' + label, pct > 0 ? 'up' : (pct < 0 ? 'down' : '')];
    }

    function renderDash(d) {
        var day = new Date(d.business_date + 'T12:00:00');
        var label = 'vorige ' + ['zondag', 'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag'][day.getDay()];
        set('dash-day', 'Bedrijfsdag ' + day.toLocaleDateString('nl-BE', { weekday: 'long', day: 'numeric', month: 'long' }) + (d.day_closed ? ' · afgesloten (Z)' : ''));
        set('dash-net', api.euro(d.today.net_cents));
        var c = compare(d.today.net_cents, d.week_ago.net_cents, label);
        set('dash-compare', c[0] || (d.week_ago.net_cents ? '' : 'geen verkoop ' + label), c[1]);
        set('dash-count', String(d.today.sale_count));
        var c2 = compare(d.today.sale_count, d.week_ago.sale_count, label);
        set('dash-count-compare', c2[0], c2[1]);
        set('dash-average', d.today.sale_count ? api.euro(d.today.average_cents) : '—');
        set('dash-tips', d.today.tips_cents ? 'fooien ' + api.euro(d.today.tips_cents) : '');
        set('dash-open', String(d.open_orders));
        set('dash-open-tables', d.open_tables ? d.open_tables + (d.open_tables === 1 ? ' tafel' : ' tafels') : '');
        var bars = $('[data-bind="dash-bars"]');
        bars.textContent = '';
        var max = Math.max.apply(null, d.days.map(function (x) { return x.net_cents; }).concat([1]));
        var summary = [];
        d.days.forEach(function (x, i) {
            var dd = new Date(x.date + 'T12:00:00');
            var bar = el('div', null, 'bar' + (i === d.days.length - 1 ? ' today' : ''));
            var area = el('div', null, 'bars-area');
            area.appendChild(el('div', x.net_cents ? api.euro(x.net_cents).replace(/,\d\d$/, '') : '', 'bar-value'));
            // Geen inline stijl (CSP): de hoogte als klasse in stappen van 5%, hoogstens 85%
            // zodat het bedrag erboven nog past.
            area.appendChild(el('div', null, 'bar-fill h' + Math.round(Math.max(0, x.net_cents) * 17 / max) * 5));
            bar.appendChild(area);
            bar.appendChild(el('div', WEEKDAY[dd.getDay()], 'bar-label'));
            bars.appendChild(bar);
            summary.push(WEEKDAY[dd.getDay()] + ' ' + api.euro(x.net_cents));
        });
        bars.setAttribute('aria-label', 'Omzet per dag: ' + summary.join(', '));
    }

    function load() {
        var dash = $('[data-bind="dash"]');
        var chart = $('[data-bind="dash-chart-card"]');
        var canReports = state.reports.indexOf(state.location) !== -1;
        dash.hidden = !canReports;
        chart.hidden = !canReports;
        $('[data-bind="dash-grid"]').classList.toggle('single', !canReports);
        set('dash-day', '');
        if (canReports) {
            api.get('/api/v1/analytics/dashboard?location_id=' + state.location).then(renderDash, function () { dash.hidden = true; chart.hidden = true; });
        }
        return api.get('/api/v1/start?location_id=' + state.location).then(render, fail);
    }

    window.HorecaStart = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('organization.manage') !== -1 || l.permissions.indexOf('reports.view') !== -1; });
            state.reports = me.locations.filter(function (l) { return l.permissions.indexOf('reports.view') !== -1; }).map(function (l) { return l.id; });
            var s = $('[data-bind="sc-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; s.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null) { state.location = locations[0].id; }
            s.value = String(state.location);
            if (!state.bound) {
                state.bound = true;
                s.addEventListener('change', function () { state.location = parseInt(s.value, 10); load(); });
                $('[data-action="sc-refresh"]').addEventListener('click', load);
            }
            load();
        }
    };
})();
