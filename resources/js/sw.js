/* HorecaPOS - service worker (Sprint 21A): de kassa opent ook zonder internet.
   Alleen de kassapagina (/kassa) en de bestanden onder /assets/ worden bewaard, altijd eerst via
   het netwerk (dus na een update meteen de nieuwe versie) en alleen bij geen verbinding uit de
   bewaarde kopie. Aanvragen naar /api/ gaan nooit via deze cache: gegevens bewaart de kassa zelf
   (offline.js), zodat er nooit oude bedragen of rechten uit een cache komen. */
'use strict';

var CACHE = 'horecapos-kassa-v1';
var BASE = self.registration.scope.replace(/\/$/, '');
var TIMEOUT_MS = 4000;

self.addEventListener('install', function () { self.skipWaiting(); });

self.addEventListener('activate', function (event) {
    event.waitUntil(caches.keys().then(function (keys) {
        return Promise.all(keys.filter(function (k) { return k.indexOf('horecapos-kassa-') === 0 && k !== CACHE; }).map(function (k) { return caches.delete(k); }));
    }).then(function () { return self.clients.claim(); }));
});

function wanted(url) {
    if (url.origin !== self.location.origin) { return false; }
    var path = url.pathname.slice(new URL(BASE + '/').pathname.length - 1);
    return path === '/kassa' || path.indexOf('/assets/') === 0;
}

/** Netwerk eerst; hangt het netwerk (wifi zonder internet), dan na enkele seconden de kopie. */
function networkFirst(request) {
    return caches.open(CACHE).then(function (cache) {
        var fromNetwork = fetch(request).then(function (res) {
            if (res.ok && res.type === 'basic') {
                var copy = res.clone();
                // Oudere versies van hetzelfde bestand (?v=...) opruimen.
                cache.keys().then(function (keys) {
                    var path = new URL(request.url).pathname;
                    keys.forEach(function (k) { if (new URL(k.url).pathname === path && k.url !== request.url) { cache.delete(k); } });
                    cache.put(request, copy);
                });
            }
            return res;
        });
        var fallback = function () {
            return cache.match(request).then(function (hit) {
                return hit || cache.match(request, { ignoreSearch: true });
            });
        };
        return new Promise(function (resolve, reject) {
            var done = false;
            var timer = setTimeout(function () {
                fallback().then(function (hit) { if (hit && !done) { done = true; resolve(hit); } });
            }, TIMEOUT_MS);
            fromNetwork.then(function (res) {
                clearTimeout(timer);
                if (!done) { done = true; resolve(res); }
            }, function () {
                clearTimeout(timer);
                fallback().then(function (hit) {
                    if (done) { return; }
                    done = true;
                    if (hit) { resolve(hit); } else { reject(new TypeError('offline')); }
                });
            });
        });
    });
}

/** Eerste bezoek: de pagina laadde vóór deze worker actief was; offline.js stuurt de adressen door. */
self.addEventListener('message', function (event) {
    var d = event.data || {};
    if (d.type !== 'precache' || !Array.isArray(d.urls)) { return; }
    event.waitUntil(caches.open(CACHE).then(function (cache) {
        return Promise.all(d.urls.slice(0, 50).map(function (u) {
            var url;
            try { url = new URL(u, self.location.href); } catch (e) { return null; }
            if (!wanted(url)) { return null; }
            return cache.match(url.href).then(function (hit) {
                if (hit) { return null; }
                return fetch(url.href, { credentials: 'same-origin' }).then(function (res) {
                    if (res.ok && res.type === 'basic') { return cache.put(url.href, res); }
                    return null;
                }, function () { return null; });
            });
        }));
    }));
});

self.addEventListener('fetch', function (event) {
    var request = event.request;
    if (request.method !== 'GET') { return; }
    var url = new URL(request.url);
    if (!wanted(url)) { return; }
    event.respondWith(networkFirst(request));
});
