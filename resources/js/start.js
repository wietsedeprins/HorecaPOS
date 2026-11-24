/* HorecaPOS - back-office: startcontrole (live-sprint L5; de instellingen staan sinds Sprint 13 in instellingen.js). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, bound: false };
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

    function load() {
        return api.get('/api/v1/start?location_id=' + state.location).then(render, fail);
    }

    window.HorecaStart = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('organization.manage') !== -1 || l.permissions.indexOf('reports.view') !== -1; });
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
