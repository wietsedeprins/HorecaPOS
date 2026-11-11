/* HorecaPOS - toestel koppelen met een koppelcode. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var msg = document.querySelector('[data-bind="message"]');
    var input = document.querySelector('.code-input');

    input.addEventListener('input', function () {
        var v = input.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 8);
        input.value = v.length > 4 ? v.slice(0, 4) + '-' + v.slice(4) : v;
    });

    document.querySelector('[data-form="pair"]').addEventListener('submit', function (ev) {
        ev.preventDefault();
        api.post('/api/v1/device/pair', { code: input.value }).then(function () {
            window.location.href = api.base + '/kassa';
        }, function (err) { api.message(msg, api.errorText(err)); });
    });
})();
