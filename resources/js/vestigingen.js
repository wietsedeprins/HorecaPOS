/* HorecaPOS - back-office: vestigingen beheren (Sprint 17). Toevoegen met de nieuwe maandprijs, sluiten, heropenen. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, d: null, reload: null };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(text) { api.message(state.msg, text, true); }
    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }
    function input(name, value, attrs) {
        var i = document.createElement('input');
        i.name = name;
        i.value = value || '';
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }
    function labeled(text, field) { var l = el('label', text); l.appendChild(field); return l; }
    function day(at) { return at ? String(at).slice(8, 10) + '/' + String(at).slice(5, 7) + '/' + String(at).slice(0, 4) : ''; }

    function load() {
        return api.get('/api/v1/organization/locations').then(function (d) { state.d = d; render(); }, fail);
    }

    /** Na een wijziging: de rechten (en keuzelijsten) opnieuw ophalen. */
    function changed(text) {
        return function (d) {
            state.d = d;
            ok(text);
            if (state.reload) { state.reload(function () { render(); }); } else { render(); }
        };
    }

    /** Prijs bevestigen (alleen als de maandprijs verandert). Geeft het bedrag terug of null (geannuleerd). */
    function confirmPrice(q, what) {
        if (q.free || q.after_cents === q.before_cents) { return { ok: true, cents: undefined }; }
        var yes = window.confirm(what + '\n\nJe maandprijs wordt ' + api.euro(q.after_cents) + ' (nu ' + api.euro(q.before_cents) + ').\n'
            + 'Dat geldt vanaf de volgende maandelijkse betaling.\n\nAkkoord?');
        return { ok: yes, cents: q.after_cents };
    }

    function render() {
        var d = state.d;
        var body = $('[data-locations-body]');
        body.textContent = '';
        var b = d.billing;
        body.appendChild(el('p', b.complimentary
            ? 'Extra vestigingen zijn voor jullie gratis.'
            : 'De eerste vestiging zit in het abonnement. Elke extra actieve vestiging kost ' + api.euro(b.price_cents) + ' per maand, vanaf de volgende betaling. '
                + 'Met QR-bestellen telt de module per vestiging waar QR-bestellen aan staat. Nu: ' + api.euro(d.monthly_cents) + ' per maand.', 'muted small'));
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table');
        var head = el('tr');
        ['Vestiging', 'Adres', 'Toestellen', 'Personeel', 'Status', ''].forEach(function (h) { head.appendChild(el('th', h)); });
        t.appendChild(el('thead')).appendChild(head);
        var tb = el('tbody');
        d.locations.forEach(function (l) {
            var tr = el('tr');
            tr.setAttribute('data-location', String(l.id));
            tr.appendChild(el('td', l.name));
            tr.appendChild(el('td', [l.street, [l.postal_code, l.city].filter(Boolean).join(' ')].filter(Boolean).join(', ') || '—'));
            tr.appendChild(el('td', String(l.devices)));
            tr.appendChild(el('td', String(l.users)));
            tr.appendChild(el('td', l.active ? 'actief' + (l.qr ? ' · QR' : '') : 'gesloten sinds ' + day(l.closed_at)));
            var a = el('td');
            a.appendChild(button('Wijzigen', 'btn-secondary', function () { form(l); }));
            if (l.active) {
                a.appendChild(button('Sluiten', 'btn-secondary', function () {
                    var c = window.prompt('Vestiging "' + l.name + '" sluiten?\n\nDe kassa en de toestellen van deze vestiging werken dan niet meer. Tickets, Z-rapporten en het journaal blijven bewaard en te bekijken.\n\nTyp de naam om te bevestigen:', '');
                    if (c === null) { return; }
                    api.post('/api/v1/organization/locations/' + l.id + '/close', { confirm: c }).then(changed('"' + l.name + '" gesloten.'), fail);
                }));
            } else {
                a.appendChild(button('Heropenen', '', function () {
                    var p = confirmPrice({ free: d.quote_add.free, before_cents: d.quote_add.before_cents, after_cents: d.quote_add.after_cents }, '"' + l.name + '" heropenen.');
                    if (!p.ok) { return; }
                    api.post('/api/v1/organization/locations/' + l.id + '/reopen', { confirm_monthly_cents: p.cents }).then(changed('"' + l.name + '" is weer actief.'), fail);
                }));
            }
            if (l.deletable) {
                a.appendChild(button('Verwijderen', 'btn-danger', function () {
                    if (!window.confirm('"' + l.name + '" verwijderen? Dit kan alleen zolang er nooit verkocht werd.')) { return; }
                    api.post('/api/v1/organization/locations/' + l.id + '/delete').then(changed('"' + l.name + '" verwijderd.'), fail);
                }));
            }
            tr.appendChild(a);
            tb.appendChild(tr);
        });
        t.appendChild(tb);
        wrap.appendChild(t);
        body.appendChild(wrap);
        var bar = el('div', null, 'toolbar');
        var add = button('+ Vestiging', '', function () { form(null); });
        if (b.active >= b.max) { add.disabled = true; bar.appendChild(el('span', 'Maximum ' + b.max + ' vestigingen bereikt.', 'muted small')); }
        if (d.status === 'trial') { add.disabled = true; bar.appendChild(el('span', 'Tijdens de proef werk je met één vestiging. Start het abonnement om er vestigingen bij te nemen.', 'muted small')); }
        bar.insertBefore(add, bar.firstChild);
        body.appendChild(bar);
        body.appendChild(el('div')).setAttribute('data-location-form', '');
    }

    function form(l) {
        var box = $('[data-location-form]');
        box.textContent = '';
        var f = el('form', null, 'form grid-form panel');
        var name = input('name', l ? l.name : '', { maxlength: '150', required: 'required' });
        var street = input('street', l ? l.street : '', { maxlength: '150' });
        var pc = input('postal_code', l ? l.postal_code : '', { maxlength: '10' });
        var city = input('city', l ? l.city : '', { maxlength: '100' });
        var nr = input('establishment_number', l ? l.establishment_number : '', { maxlength: '20', placeholder: '2.123.456.789' });
        [labeled('Naam', name), labeled('Straat en nummer', street), labeled('Postcode', pc), labeled('Gemeente', city), labeled('Vestigingseenheidsnummer (KBO, optioneel)', nr)]
            .forEach(function (x) { f.appendChild(x); });
        if (!l) {
            var q = state.d.quote_add;
            f.appendChild(el('p', q.free || q.after_cents === q.before_cents ? 'Deze vestiging kost niets extra.'
                : 'Nieuwe maandprijs: ' + api.euro(q.after_cents) + ' (nu ' + api.euro(q.before_cents) + '), vanaf de volgende betaling.', 'small'));
        }
        var bar = el('div', null, 'toolbar');
        var save = el('button', l ? 'Bewaren' : 'Vestiging toevoegen', 'btn');
        save.type = 'submit';
        bar.appendChild(save);
        bar.appendChild(button('Annuleren', 'btn-secondary', function () { box.textContent = ''; }));
        f.appendChild(bar);
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var body = { name: name.value.trim(), street: street.value.trim() || null, postal_code: pc.value.trim() || null, city: city.value.trim() || null,
                establishment_number: nr.value.trim() || null };
            if (l) {
                api.put('/api/v1/organization/locations/' + l.id, body).then(changed('Bewaard.'), fail);
                return;
            }
            var p = confirmPrice(state.d.quote_add, 'Vestiging "' + body.name + '" toevoegen.');
            if (!p.ok) { return; }
            body.confirm_monthly_cents = p.cents;
            api.post('/api/v1/organization/locations', body).then(changed('Vestiging "' + body.name + '" toegevoegd. Voeg er toestellen en personeel aan toe.'), fail);
        });
        box.appendChild(f);
        name.focus();
    }

    window.HorecaLocations = {
        open: function (me, msg, reload) {
            state.msg = msg;
            state.reload = reload;
            load();
        }
    };
})();
