/* HorecaPOS - zelf aanmelden van een vereniging (Sprint 10). Uit tot de marktintroductie. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var token = new URLSearchParams(window.location.search).get('bevestig');

    function show(mode) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) { n.hidden = n.getAttribute('data-when') !== mode; });
    }

    function fail(err) { api.message(msg, api.errorText(err)); }

    api.get('/api/v1/signup').then(function (info) {
        if (!info.enabled) { show('closed'); return; }
        if (token) { show('confirm'); return; }
        $('[data-bind="offer"]').textContent = info.trial_days + ' dagen gratis proberen, daarna ' + api.euro(info.price_cents) + ' per maand. Opzeggen kan altijd.';
        show('form');
    }, fail);

    $('[data-form="signup"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        var f = ev.target;
        api.post('/api/v1/signup', {
            organization_name: f.organization_name.value.trim(), display_name: f.display_name.value.trim(), email: f.email.value.trim(),
            password: f.password.value, website: f.website.value, sample_catalog: f.sample_catalog.checked, accept_terms: f.accept_terms.checked
        }).then(function (r) {
            $('[data-bind="sent-text"]').textContent = r.message;
            show('sent');
        }, fail);
    });

    $('[data-action="confirm"]').addEventListener('click', function () {
        api.post('/api/v1/signup/confirm', { token: token }).then(function (r) {
            $('[data-bind="done-text"]').textContent = r.message + ' (' + r.email + ')';
            show('done');
        }, fail);
    });
})();
