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

    function request(method, path, data, retried) {
        var headers = { Accept: 'application/json' };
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
                    if (res.status === 419 && !retried) {
                        // Verlopen CSRF-token (bv. na sessievernieuwing): één keer opnieuw proberen.
                        csrf = null;
                        return request(method, path, data, true);
                    }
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
        var headers = { Accept: 'application/json' };
        if (etag) { headers['If-None-Match'] = etag; }
        return fetch(base + path, { headers: headers, credentials: 'same-origin', cache: 'no-store' }).then(function (res) {
            if (res.status === 304) { return { notModified: true, etag: etag }; }
            return res.text().then(function (text) {
                var body = null;
                try { body = text ? JSON.parse(text) : null; } catch (e) { body = null; }
                if (!res.ok) { throw new ApiError(res.status, body, retryAfterOf(res)); }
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

    window.HorecaApi = {
        base: base,
        get: function (p) { return request('GET', p); },
        post: function (p, d) { return request('POST', p, d || {}); },
        put: function (p, d) { return request('PUT', p, d || {}); },
        patch: function (p, d) { return request('PATCH', p, d || {}); },
        resetCsrf: function () { csrf = null; },
        getConditional: getConditional,
        uuid: uuid,
        euro: euro,
        ApiError: ApiError,
        isTransient: isTransient,
        formData: formData,
        message: message,
        errorText: errorText,
        el: el
    };
})();
