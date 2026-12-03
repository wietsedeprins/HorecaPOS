/* HorecaPOS - basisscript. Geen frameworks, geen build-stap. */
(function () {
    'use strict';

    var el = document.querySelector('[data-health-url]');
    if (!el || !window.fetch) {
        return;
    }
    var text = el.querySelector('.status-text');

    function setState(ok, label) {
        el.classList.toggle('is-ok', ok);
        el.classList.toggle('is-fail', !ok);
        if (text) {
            text.textContent = label;
        }
    }

    function check() {
        fetch(el.getAttribute('data-health-url'), { headers: { Accept: 'application/json' }, cache: 'no-store' })
            .then(function (res) { return res.json().then(function (body) { return { ok: res.ok, body: body }; }); })
            .then(function (r) {
                setState(r.ok && r.body.status === 'ok', r.ok ? 'Systeem online' : 'Beperkte werking');
            })
            .catch(function () { setState(false, 'Geen verbinding met server'); });
    }

    check();
    // Lichte polling; bewust geen WebSocket (zie ARCHITECTURE.md).
    setInterval(function () { if (!document.hidden) { check(); } }, 60000); // Sprint 18: niet als het tabblad verborgen is
})();
