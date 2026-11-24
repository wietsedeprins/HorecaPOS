/* HorecaPOS - lidkaarten afdrukken (Sprint 12). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var box = document.querySelector('[data-bind="cards"]');
    var ids = (new URLSearchParams(window.location.search).get('ids') || '').split(',').map(function (x) { return parseInt(x, 10); }).filter(function (x) { return x > 0; });
    function day(s) { if (!s) { return '—'; } var p = String(s).slice(0, 10).split('-'); return p[2] + '/' + p[1] + '/' + p[0]; }

    document.querySelector('[data-action="print"]').addEventListener('click', function () { window.print(); });
    if (!ids.length) { api.message(document.querySelector('[data-bind="message"]'), 'Geen leden gekozen.'); return; }
    api.post('/api/v1/members/cards', { ids: ids }).then(function (d) {
        d.cards.forEach(function (c) {
            var card = el('div', null, 'member-card');
            var txt = el('div', null, 'member-card-text');
            txt.appendChild(el('div', d.organization, 'member-card-org'));
            txt.appendChild(el('strong', c.first_name + ' ' + c.last_name));
            txt.appendChild(el('div', 'Lidnummer ' + c.number));
            txt.appendChild(el('div', 'Lid tot ' + day(c.valid_until)));
            card.appendChild(txt);
            var img = document.createElement('img');
            img.src = c.qr;
            img.alt = 'QR-code lid ' + c.number;
            card.appendChild(img);
            box.appendChild(card);
        });
        if (!d.cards.length) { api.message(document.querySelector('[data-bind="message"]'), 'Geen kaarten: kies actieve leden.'); }
    }, function (err) {
        api.message(document.querySelector('[data-bind="message"]'), err.status === 401 ? 'Meld je eerst aan in Beheer en open de pagina opnieuw.' : api.errorText(err));
    });
})();
