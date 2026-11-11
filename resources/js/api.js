/* HorecaPOS - gedeelde API-helper (CSRF, JSON, foutafhandeling). Geen build-stap. */
(function () {
    'use strict';

    var base = document.body.getAttribute('data-base-path') || '';
    var csrf = null;

    function ApiError(status, body) {
        this.status = status;
        this.code = body && body.error ? body.error.code : 'network_error';
        this.message = body && body.error ? body.error.message : 'Geen verbinding met de server.';
        this.fields = body && body.error && body.error.fields ? body.error.fields : {};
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
                    throw new ApiError(res.status, body);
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
        formData: formData,
        message: message,
        errorText: errorText,
        el: el
    };
})();
