/* HorecaPOS - eenmalige installatie. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var form = $('[data-form="setup"]');
    var local = /^(localhost|127\.0\.0\.1|\[::1\])$/.test(window.location.hostname);
    var secure = window.location.protocol === 'https:' || local;

    $('[data-bind="insecure"]').hidden = secure;
    form.querySelector('button').disabled = !secure;
    $('[data-link="beheer"]').setAttribute('href', api.base + '/beheer');

    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (!secure) { return; }
        var d = api.formData(form);
        if (d.password !== d.password_repeat) {
            api.message(msg, 'De wachtwoorden verschillen.');
            return;
        }
        delete d.password_repeat;
        api.post('/api/v1/setup', d).then(function () {
            form.reset();
            form.hidden = true;
            api.message(msg, '');
            $('[data-bind="done"]').hidden = false;
        }, function (err) { api.message(msg, api.errorText(err)); });
    });

    var org = form.querySelector('[name=organization_name]');
    var loc = form.querySelector('[name=location_name]');
    org.addEventListener('input', function () { if (!loc.dataset.touched) { loc.value = org.value; } });
    loc.addEventListener('input', function () { loc.dataset.touched = '1'; });
})();
