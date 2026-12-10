/* HorecaPOS - gedeelde API-helper (CSRF, JSON, foutafhandeling). Geen build-stap. */
(function () {
    'use strict';

    var base = document.body.getAttribute('data-base-path') || '';
    var csrf = null;

    function ApiError(status, body, retryAfter) {
        this.status = status;
        this.code = body && body.error ? body.error.code : 'network_error';
        this.message = body && body.error ? body.error.message : 'Geen verbinding met de server.';
        this.fields = body && body.error && body.error.fields ? body.error.fields : {};
        this.retryAfter = retryAfter || 0;
        // Weigering door de hosting zelf (geen JSON van HorecaPOS), bv. te veel verzoeken per IP.
        if (!(body && body.error) && (status === 429 || status === 503 || status === 508)) {
            this.code = 'server_busy';
            this.message = 'De server is even druk bezet. Even geduld; er gaat niets verloren.';
        }
    }

    function retryAfterOf(res) {
        var v = parseInt(res.headers.get('Retry-After') || '', 10);
        return isNaN(v) ? 0 : Math.min(v, 120);
    }

    /** Tijdelijke fout waarbij opnieuw proberen zinvol is (verbinding, hostinglimiet). */
    function isTransient(err) {
        return err && (err.status === 0 || err.code === 'server_busy');
    }

    // ---------------------------------------------------------------- verlopen sessie (Beheer, platform)
    var unauthorized = null;
    var lastRequestAt = Date.now();
    var sessionTimer = null;

    /** Na een 401 "niet aangemeld": één keer de gekozen afhandeling (bv. terug naar aanmelden). */
    function checkUnauthorized(status, body) {
        if (status === 401 && body && body.error && body.error.code === 'unauthenticated' && unauthorized) {
            var f = unauthorized;
            unauthorized = null;
            stopSessionWatch();
            f();
        }
    }

    /**
     * Houdt bij wanneer de sessie op de server afloopt: na idle_seconds zonder aanvraag, of na
     * expires_in seconden hoe dan ook. Dan meteen onExpire (geen oude gegevens op het scherm).
     * Een minuut marge: de server werkt het tijdstip van de laatste activiteit per minuut bij.
     */
    function watchSession(timeouts, onExpire) {
        stopSessionWatch();
        unauthorized = onExpire;
        var idle = Math.max(60, (timeouts && timeouts.idle_seconds) || 1800) * 1000;
        var end = timeouts && typeof timeouts.expires_in === 'number' ? Date.now() + timeouts.expires_in * 1000 : Infinity;
        lastRequestAt = Date.now();
        function check() {
            var now = Date.now();
            if (now - lastRequestAt >= idle - 60000 || now >= end) {
                var f = unauthorized;
                unauthorized = null;
                stopSessionWatch();
                if (f) { f(); }
            }
        }
        sessionTimer = setInterval(check, 15000);
        document.addEventListener('visibilitychange', check); // na slaapstand meteen nakijken
    }

    function stopSessionWatch() {
        if (sessionTimer) { clearInterval(sessionTimer); sessionTimer = null; }
    }

    /** Sprint 21B: koppen die bij elke aanvraag meegaan (bv. X-Offline-Pending van de kassa). */
    var extraHeaders = {};

    function withExtra(headers) {
        Object.keys(extraHeaders).forEach(function (k) { if (extraHeaders[k] !== null && extraHeaders[k] !== undefined) { headers[k] = String(extraHeaders[k]); } });
        return headers;
    }

    function request(method, path, data, retried) {
        lastRequestAt = Date.now();
        var headers = withExtra({ Accept: 'application/json' });
        var ready = Promise.resolve();
        if (method !== 'GET') {
            headers['Content-Type'] = 'application/json';
            ready = token().then(function (t) { headers['X-CSRF-Token'] = t; });
        }
        return ready.then(function () {
            return fetch(base + path, {
                method: method,
                headers: headers,
                credentials: 'same-origin',
                cache: 'no-store',
                body: data === undefined ? undefined : JSON.stringify(data)
            });
        }).then(function (res) {
            return res.text().then(function (text) {
                var body = null;
                try { body = text ? JSON.parse(text) : null; } catch (e) { body = null; }
                if (!res.ok) {
                    if ((res.status === 419 || (body && body.error && body.error.code === 'csrf_token_mismatch')) && !retried) {
                        // Verlopen CSRF-token (bv. na sessievernieuwing): één keer opnieuw proberen.
                        csrf = null;
                        return request(method, path, data, true);
                    }
                    checkUnauthorized(res.status, body);
                    throw new ApiError(res.status, body, retryAfterOf(res));
                }
                if (body && body.data && body.data.csrf_token) { csrf = body.data.csrf_token; }
                return body ? body.data : null;
            });
        }, function () { throw new ApiError(0, null); });
    }

    function token() {
        if (csrf) { return Promise.resolve(csrf); }
        return request('GET', '/api/v1/auth/csrf').then(function (d) { csrf = d.csrf_token; return csrf; });
    }

    /** GET met ETag: {notModified: true} bij 304, anders {data, etag}. Bespaart de server bij polling. */
    function getConditional(path, etag) {
        lastRequestAt = Date.now();
        var headers = withExtra({ Accept: 'application/json' });
        if (etag) { headers['If-None-Match'] = etag; }
        return fetch(base + path, { headers: headers, credentials: 'same-origin', cache: 'no-store' }).then(function (res) {
            if (res.status === 304) { return { notModified: true, etag: etag }; }
            return res.text().then(function (text) {
                var body = null;
                try { body = text ? JSON.parse(text) : null; } catch (e) { body = null; }
                if (!res.ok) { checkUnauthorized(res.status, body); throw new ApiError(res.status, body, retryAfterOf(res)); }
                return { notModified: false, data: body ? body.data : null, etag: res.headers.get('ETag') };
            });
        }, function () { throw new ApiError(0, null); });
    }

    /** UUID versie 7 (tijdgeordend), voor bestellingen en verzendingen. */
    function uuid() {
        var b = new Uint8Array(16);
        crypto.getRandomValues(b);
        var ms = Date.now();
        for (var i = 5; i >= 0; i--) { b[i] = ms % 256; ms = Math.floor(ms / 256); }
        b[6] = (b[6] & 0x0f) | 0x70;
        b[8] = (b[8] & 0x3f) | 0x80;
        var h = Array.prototype.map.call(b, function (x) { return (x + 0x100).toString(16).slice(1); }).join('');
        return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
    }

    function euro(cents) {
        var abs = Math.abs(cents);
        return (cents < 0 ? '-' : '') + '€ ' + Math.floor(abs / 100) + ',' + String(abs % 100).padStart(2, '0');
    }

    function formData(form) {
        var out = {};
        Array.prototype.forEach.call(form.elements, function (el) {
            if (el.name && el.value !== '') { out[el.name] = el.value; }
        });
        return out;
    }

    function message(el, text, ok) {
        if (!el) { return; }
        el.textContent = text || '';
        el.hidden = !text;
        el.classList.toggle('alert-ok', !!ok);
    }

    function errorText(err) {
        var fields = Object.keys(err.fields || {}).map(function (k) { return k + ': ' + err.fields[k]; });
        return err.message + (fields.length ? ' (' + fields.join('; ') + ')' : '');
    }

    function el(tag, text, cls) {
        var node = document.createElement(tag);
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        if (cls) { node.className = cls; }
        return node;
    }

    // ---- Instellingen per toestel (U11, U14): thema en lettergrootte, bewaard in deze browser.
    var PREF_KEYS = { theme: 'horecapos.theme', size: 'horecapos.size' };
    var PREF_VALUES = { theme: ['auto', 'light', 'dark'], size: ['normal', 'large'] };

    function pref(name) {
        var v = null;
        try { v = window.localStorage.getItem(PREF_KEYS[name]); } catch (e) { v = null; }
        return PREF_VALUES[name].indexOf(v) !== -1 ? v : PREF_VALUES[name][0];
    }

    function applyPrefs() {
        var root = document.documentElement;
        var theme = pref('theme');
        if (theme === 'auto') { root.removeAttribute('data-theme'); } else { root.setAttribute('data-theme', theme); }
        root.setAttribute('data-size', pref('size'));
    }

    function setPref(name, value) {
        if (PREF_VALUES[name].indexOf(value) === -1) { return; }
        try { window.localStorage.setItem(PREF_KEYS[name], value); } catch (e) { /* privé-venster: alleen voor nu */ }
        applyPrefs();
    }

    applyPrefs();

    // ---- Scherm blijft aan (U13). Werkt het niet op dit toestel, dan gebeurt er niets.
    var wake = { wanted: false, lock: null };

    function requestWake() {
        if (!wake.wanted || wake.lock || !('wakeLock' in navigator) || document.visibilityState !== 'visible') { return; }
        navigator.wakeLock.request('screen').then(function (l) {
            wake.lock = l;
            l.addEventListener('release', function () { wake.lock = null; });
            if (!wake.wanted) { l.release(); }
        }, function () { /* geweigerd (bv. energiebesparing): niets aan te doen */ });
    }

    function keepAwake(on) {
        wake.wanted = !!on;
        if (on) { requestWake(); } else if (wake.lock) { wake.lock.release(); wake.lock = null; }
    }

    document.addEventListener('visibilitychange', requestWake);

    /** Korte trilling bij een fout (Android; iOS ondersteunt dit niet vanuit een webpagina). */
    function buzz() { try { if (navigator.vibrate) { navigator.vibrate(120); } } catch (e) { /* niet ondersteund */ } }

    window.HorecaApi = {
        base: base,
        get: function (p) { return request('GET', p); },
        post: function (p, d) { return request('POST', p, d || {}); },
        put: function (p, d) { return request('PUT', p, d || {}); },
        patch: function (p, d) { return request('PATCH', p, d || {}); },
        del: function (p) { return request('DELETE', p); },
        resetCsrf: function () { csrf = null; },
        watchSession: watchSession,
        stopSessionWatch: function () { unauthorized = null; stopSessionWatch(); },
        getConditional: getConditional,
        uuid: uuid,
        euro: euro,
        ApiError: ApiError,
        isTransient: isTransient,
        formData: formData,
        message: message,
        errorText: errorText,
        el: el,
        pref: pref,
        setPref: setPref,
        keepAwake: keepAwake,
        buzz: buzz,
        headers: extraHeaders
    };
})();
