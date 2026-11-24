/* HorecaPOS - eerste platformbeheerder aanmaken (eenmalig, met PLATFORM_SETUP_TOKEN). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var $ = function (s) { return document.querySelector(s); };
    var msg = $('[data-bind="message"]');
    var form = $('[data-form="platform-setup"]');
    var local = /^(localhost|127\.0\.0\.1|\[::1\])$/.test(window.location.hostname);
    var secure = window.location.protocol === 'https:' || local;

    $('[data-bind="insecure"]').hidden = secure;
    form.querySelector('button').disabled = !secure;
    $('[data-link="platform"]').setAttribute('href', api.base + '/platform');

    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (!secure) { return; }
        var d = api.formData(form);
        if (d.password !== d.password_repeat) {
            api.message(msg, 'De wachtwoorden verschillen.');
            return;
        }
        delete d.password_repeat;
        api.post('/api/v1/platform/setup', d).then(function () {
            form.reset();
            form.hidden = true;
            api.message(msg, '');
            $('[data-bind="done"]').hidden = false;
        }, function (err) { api.message(msg, api.errorText(err)); });
    });
})();
