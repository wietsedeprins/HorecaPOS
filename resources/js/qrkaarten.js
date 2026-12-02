/* HorecaPOS - QR-kaartjes per tafel afdrukken (Sprint 14). */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var box = document.querySelector('[data-bind="cards"]');
    var msg = document.querySelector('[data-bind="message"]');
    var location = parseInt(new URLSearchParams(window.location.search).get('location_id') || '0', 10);

    document.querySelector('[data-action="print"]').addEventListener('click', function () { window.print(); });
    if (!location) { api.message(msg, 'Open deze pagina vanuit Beheer → Verkoop → QR-bestellen.'); return; }
    api.post('/api/v1/qr/cards?location_id=' + location, {}).then(function (d) {
        if (!d.secure) { api.message(msg, 'Let op: APP_URL begint niet met https://. Gasten krijgen dan een waarschuwing van hun browser. Pas APP_URL aan voor je afdrukt.'); }
        d.cards.forEach(function (c) {
            var point = c.kind === 'point';
            var card = el('div', null, 'qr-card' + (point ? ' qr-card-point' : ''));
            card.appendChild(el('div', d.organization, 'qr-card-org'));
            card.appendChild(el('div', point ? c.table : 'Tafel ' + c.table, 'qr-card-table'));
            var img = document.createElement('img');
            img.src = c.qr;
            img.alt = 'QR-code ' + (point ? c.table : 'tafel ' + c.table);
            card.appendChild(img);
            card.appendChild(el('div', point ? 'Scan, bestel en haal af aan de toog' : 'Scan om te bestellen', 'qr-card-cta'));
            card.appendChild(el('div', point ? 'Je krijgt een bestelnummer · betalen bij het afhalen' : 'Betalen aan de toog of aan tafel', 'muted small'));
            box.appendChild(card);
        });
        if (!d.cards.length) { api.message(msg, 'Geen tafels met QR-bestellen. Zet QR aan bij de tafels.'); }
    }, function (err) {
        api.message(msg, err.status === 401 ? 'Meld je eerst aan in Beheer en open de pagina opnieuw.' : api.errorText(err));
    });
})();
