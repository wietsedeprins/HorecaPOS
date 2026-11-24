/* HorecaPOS - back-office: startcontrole en instellingen van de vereniging (live-sprint L1, L2, L5). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, bound: false, canEdit: false, orgName: '' };
    var ICON = { ok: '✓', warn: '!', fail: '✕' };
    var LABEL = { ok: 'in orde', warn: 'nakijken', fail: 'nodig' };

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    function goTo(tab) {
        var t = document.querySelector('[data-tab="' + tab + '"]');
        if (t && !t.hidden) { t.click(); window.scrollTo(0, 0); }
    }

    function preview() {
        var name = $('[data-bind="sc-receipt-name"]').value.trim() || state.orgName;
        $('[data-bind="sc-preview"]').textContent = $('[data-bind="sc-regime"]').value === 'exempt'
            ? 'Onderaan elk ticket: "Betalingsbewijs — ' + name + ' is niet btw-plichtig". Geen btw op tickets, in de catalogus en in de rapporten.'
            : 'Tickets en rapporten tonen de btw per tarief. Elk product heeft een btw-label.';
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
        var s = d.settings;
        state.orgName = s.name;
        state.canEdit = d.can_edit_settings;
        $('[data-bind="sc-regime"]').value = s.vat_regime;
        $('[data-bind="sc-receipt-name"]').value = s.receipt_name || '';
        ['sc-regime', 'sc-receipt-name', 'sc-save'].forEach(function (b) { $('[data-bind="' + b + '"]').disabled = !state.canEdit; });
        $('[data-bind="sc-readonly"]').hidden = state.canEdit;
        preview();
    }

    function load() {
        return api.get('/api/v1/start?location_id=' + state.location).then(render, fail);
    }

    function save(ev) {
        ev.preventDefault();
        var regime = $('[data-bind="sc-regime"]').value;
        var current = $('[data-bind="sc-regime"]').getAttribute('data-current');
        if (regime === 'exempt' && current === 'liable'
            && !window.confirm('Niet btw-plichtig: alle producten gaan naar 0 % en de btw verdwijnt van nieuwe tickets en uit de rapporten. Doorgaan?')) {
            return;
        }
        api.put('/api/v1/organization/settings', { vat_regime: regime, receipt_name: $('[data-bind="sc-receipt-name"]').value }).then(function () {
            api.message(state.msg, 'Instellingen bewaard. Herlaad de kassa op elk toestel.', true);
            load().then(function () { $('[data-bind="sc-regime"]').setAttribute('data-current', regime); });
        }, fail);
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
                $('[data-form="sc-settings"]').addEventListener('submit', save);
                $('[data-bind="sc-regime"]').addEventListener('change', preview);
                $('[data-bind="sc-receipt-name"]').addEventListener('input', preview);
            }
            load().then(function () { $('[data-bind="sc-regime"]').setAttribute('data-current', $('[data-bind="sc-regime"]').value); });
        }
    };
})();
