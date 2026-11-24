/* HorecaPOS - back-office: Instellingen → Organisatie en functies (Sprint 13, R1 en R4). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var $ = function (s) { return document.querySelector(s); };
    var $$ = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };
    var KEYS = ['tokens', 'members', 'member_prices', 'events', 'stock'];
    var state = { msg: null, bound: false, canEdit: false, orgName: '', onFeatures: null };

    function fail(err) { api.message(state.msg, api.errorText(err)); }

    function preview() {
        var name = $('[data-bind="sc-receipt-name"]').value.trim() || state.orgName;
        $('[data-bind="sc-preview"]').textContent = $('[data-bind="sc-regime"]').value === 'exempt'
            ? 'Onderaan elk ticket: "Betalingsbewijs — ' + name + ' is niet btw-plichtig". Geen btw op tickets, in de catalogus en in de rapporten.'
            : 'Tickets en rapporten tonen de btw per tarief. Elk product heeft een btw-label.';
    }

    function loadOrganization() {
        return api.get('/api/v1/organization/settings').then(function (s) {
            state.orgName = s.name;
            var regime = $('[data-bind="sc-regime"]');
            regime.value = s.vat_regime;
            regime.setAttribute('data-current', s.vat_regime);
            $('[data-bind="sc-receipt-name"]').value = s.receipt_name || '';
            ['sc-regime', 'sc-receipt-name', 'sc-save'].forEach(function (b) { $('[data-bind="' + b + '"]').disabled = !state.canEdit; });
            $('[data-bind="sc-readonly"]').hidden = state.canEdit;
            preview();
        }, fail);
    }

    function loadFeatures() {
        return api.get('/api/v1/organization/features').then(function (d) {
            KEYS.forEach(function (k) {
                var box = $('[data-bind="ft-' + k + '"]');
                box.checked = d.features[k] === true;
                box.disabled = !d.can_manage;
            });
            $('[data-bind="ft-save"]').disabled = !d.can_manage;
            $('[data-bind="ft-readonly"]').hidden = d.can_manage;
        }, fail);
    }

    function saveOrganization(ev) {
        ev.preventDefault();
        var regime = $('[data-bind="sc-regime"]').value;
        var current = $('[data-bind="sc-regime"]').getAttribute('data-current');
        if (regime === 'exempt' && current === 'liable'
            && !window.confirm('Niet btw-plichtig: alle producten gaan naar 0 % en de btw verdwijnt van nieuwe tickets en uit de rapporten. Doorgaan?')) {
            return;
        }
        api.put('/api/v1/organization/settings', { vat_regime: regime, receipt_name: $('[data-bind="sc-receipt-name"]').value }).then(function () {
            loadOrganization().then(function () { api.message(state.msg, 'Instellingen bewaard. Herlaad de kassa op elk toestel.', true); });
        }, fail);
    }

    function saveFeatures(ev) {
        ev.preventDefault();
        var body = {};
        KEYS.forEach(function (k) { body[k] = $('[data-bind="ft-' + k + '"]').checked; });
        api.put('/api/v1/organization/features', body).then(function () {
            var done = function () { api.message(state.msg, 'Functies bewaard. Herlaad de kassa op elk toestel.', true); };
            if (state.onFeatures) { state.onFeatures(done); } else { done(); }
        }, fail);
    }

    window.HorecaSettings = {
        /** onFeatures(done): Beheer herlaadt de tabbladen na het bewaren van de functies. */
        open: function (me, msg, onFeatures) {
            state.msg = msg;
            state.onFeatures = onFeatures || null;
            state.canEdit = me.locations.some(function (l) { return l.permissions.indexOf('organization.manage') !== -1; });
            if (!state.bound) {
                state.bound = true;
                $('[data-form="sc-settings"]').addEventListener('submit', saveOrganization);
                $('[data-bind="sc-regime"]').addEventListener('change', preview);
                $('[data-bind="sc-receipt-name"]').addEventListener('input', preview);
                $('[data-form="features"]').addEventListener('submit', saveFeatures);
            }
            $$('[data-form="features"] input').forEach(function (i) { i.disabled = true; });
            loadOrganization();
            loadFeatures();
        }
    };
})();
