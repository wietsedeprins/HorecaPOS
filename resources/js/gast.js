/* HorecaPOS - bestellen via de QR-code op de tafel (Sprint 14). Geen account, geen cookies. */
(function () {
    'use strict';

    var $ = function (s) { return document.querySelector(s); };
    var base = document.body.getAttribute('data-base-path') || '';
    var token = (window.location.pathname.match(/\/t\/([A-Za-z0-9_-]+)/) || [])[1] || '';
    var menu = null;
    var cart = {}; // variant_id → {qty, note}
    var variants = {}; // variant_id → {name, price}
    var mine = []; // eigen bestellingen in dit tabblad
    var poll = null;
    var STATUS = {
        pending: ['Wacht op bevestiging', 'De bediening bekijkt je bestelling.'],
        accepted: ['Bevestigd', 'Je bestelling is doorgegeven aan de keuken en de bar.'],
        ready: ['Klaar', 'Je bestelling is klaar en wordt gebracht.'],
        // Sprint 15: QR-punt zonder tafel (afhalen).
        pointAccepted: ['Bevestigd', 'Je bestelling wordt klaargemaakt. Hou je bestelnummer bij de hand.'],
        pointReady: ['Klaar om af te halen', 'Haal je bestelling af aan de toog.'],
        rejected: ['Niet aanvaard', ''],
        expired: ['Niet bevestigd', 'Niemand bevestigde je bestelling op tijd. Bestel opnieuw of vraag het aan de bediening.']
    };

    function el(tag, text, cls) {
        var n = document.createElement(tag);
        if (text !== null && text !== undefined) { n.textContent = text; }
        if (cls) { n.className = cls; }
        return n;
    }
    function euro(c) { return '€ ' + (c / 100).toFixed(2).replace('.', ','); }
    function message(text, ok) {
        var m = $('[data-bind="message"]');
        m.textContent = text || '';
        m.hidden = !text;
        m.className = ok ? 'alert alert-ok' : 'alert';
        if (text) { m.scrollIntoView({ block: 'nearest' }); }
    }
    function call(method, path, body) {
        return fetch(base + '/api/v1/guest/' + token + path, {
            method: method,
            headers: body ? { 'Content-Type': 'application/json', 'Accept': 'application/json' } : { 'Accept': 'application/json' },
            body: body ? JSON.stringify(body) : undefined,
            credentials: 'omit',
            cache: 'no-store'
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (j) {
                if (!res.ok) {
                    var err = new Error((j.error && j.error.message) || 'Er ging iets mis. Probeer opnieuw.');
                    err.status = res.status;
                    err.fields = j.error && j.error.fields;
                    throw err;
                }
                return j.data;
            });
        });
    }
    function errorText(err) {
        if (err.fields) {
            var f = Object.keys(err.fields).map(function (k) { return err.fields[k]; });
            if (f.length) { return f.join(' '); }
        }
        return err.message || 'Geen verbinding. Probeer opnieuw.';
    }

    // ---------------------------------------------------------------- eigen bestellingen (alleen dit tabblad)
    function loadMine() {
        try { mine = JSON.parse(window.sessionStorage.getItem('qr-' + token) || '[]'); } catch (e) { mine = []; }
    }
    function saveMine() {
        try { window.sessionStorage.setItem('qr-' + token, JSON.stringify(mine.slice(-10))); } catch (e) { /* privévenster: niet erg */ }
    }

    function renderOrders(list) {
        var box = $('[data-bind="orders"]');
        box.textContent = '';
        list.forEach(function (o) {
            var point = menu && menu.kind === 'point';
            var key = point && o.status === 'accepted' ? 'pointAccepted' : (point && o.status === 'ready' ? 'pointReady' : o.status);
            var s = STATUS[key] || [o.status, ''];
            var card = el('article', null, 'guest-order guest-order-' + o.status);
            if (o.number) { card.appendChild(el('div', '#' + o.number, 'guest-number')); }
            card.appendChild(el('h2', s[0] + (point && o.guest_name ? ' · ' + o.guest_name : '')));
            if (point && o.status === 'ready' && menu.pickup) { s = [s[0], 'Haal je bestelling af aan de toog (' + menu.pickup + '). Zeg je naam of je nummer.']; }
            card.appendChild(el('p', o.status === 'rejected' ? (o.reason || 'Vraag het aan de bediening.') : s[1]));
            var ul = el('ul');
            o.lines.forEach(function (l) { ul.appendChild(el('li', l.quantity + ' × ' + l.name + (l.note ? ' (' + l.note + ')' : ''))); });
            card.appendChild(ul);
            box.appendChild(card);
        });
        box.hidden = list.length === 0;
    }

    function refreshOrders() {
        if (!mine.length) { renderOrders([]); return Promise.resolve(); }
        return Promise.all(mine.map(function (id) { return call('GET', '/orders/' + id).catch(function () { return null; }); })).then(function (list) {
            list = list.filter(Boolean);
            renderOrders(list.slice().reverse());
            var busy = list.some(function (o) { return o.status === 'pending' || o.status === 'accepted'; });
            window.clearTimeout(poll);
            if (busy) { poll = window.setTimeout(function () { refreshOrders(); }, 6000); }
        });
    }

    // ---------------------------------------------------------------- menu
    function renderMenu(m) {
        menu = m;
        $('[data-bind="org"]').textContent = m.organization;
        var where = m.kind === 'point' ? m.table : 'Tafel ' + m.table;
        $('[data-bind="table"]').textContent = where;
        document.title = where + ' · ' + m.organization;
        $('[data-bind="name-box"]').hidden = !m.needs_name;
        $('[data-form="cart"]').guest_name.required = !!m.needs_name;
        $('[data-bind="loading"]').hidden = true;
        if (!m.available) {
            message(m.message);
            $('[data-bind="menu"]').hidden = !m.products.length;
            $('[data-bind="bar"]').hidden = true;
        } else {
            message('');
            $('[data-bind="menu"]').hidden = false;
        }
        $('[data-bind="confirm-note"]').textContent = (m.requires_confirmation ? 'De bediening bevestigt je bestelling.' : 'Je bestelling gaat meteen naar de keuken en de bar.')
            + (m.kind === 'point' ? ' Je krijgt een bestelnummer en haalt af aan de toog; daar betaal je ook.' : '');
        var cats = $('[data-bind="cats"]');
        var box = $('[data-bind="products"]');
        cats.textContent = '';
        box.textContent = '';
        variants = {};
        m.categories.forEach(function (c) {
            var products = m.products.filter(function (p) { return p.category_id === c.id; });
            if (!products.length) { return; }
            var chip = el('a', c.name, 'guest-cat');
            chip.href = '#cat-' + c.id;
            cats.appendChild(chip);
            var sec = el('section', null, 'guest-cat-section');
            sec.id = 'cat-' + c.id;
            sec.appendChild(el('h2', c.name));
            products.forEach(function (p) {
                p.variants.forEach(function (v) {
                    var name = p.name + (v.name ? ' ' + v.name : '');
                    variants[v.id] = { name: name, price: v.price_cents, deposit: v.deposit_cents || 0 };
                    var row = el('div', null, 'guest-item' + (v.available ? '' : ' guest-soldout'));
                    var txt = el('div', null, 'guest-item-text');
                    txt.appendChild(el('strong', name));
                    if (p.description) { txt.appendChild(el('div', p.description, 'muted small')); }
                    var allergens = (p.allergens || []).map(function (a) { var n = (m.allergens && m.allergens[a.allergen]) ? m.allergens[a.allergen].nl : a.allergen; return a.level === 'may_contain' ? n + ' (sporen)' : n; });
                    if (allergens.length) { txt.appendChild(el('div', 'Allergenen: ' + allergens.join(', '), 'muted small')); }
                    // Sprint 23: waarborg (bv. beker) komt er automatisch bij; die krijg je terug.
                    if (v.deposit_cents) { txt.appendChild(el('div', '+ ' + euro(v.deposit_cents) + ' waarborg (' + v.deposit_name + '), terug bij inleveren', 'muted small')); }
                    row.appendChild(txt);
                    row.appendChild(el('span', v.available ? euro(v.price_cents) : 'Uitverkocht', 'guest-price'));
                    if (v.available && m.available) {
                        var qty = el('div', null, 'guest-qty');
                        var minus = el('button', '−', 'btn btn-light btn-small');
                        minus.type = 'button';
                        minus.setAttribute('aria-label', name + ' minder');
                        var count = el('span', String(cart[v.id] ? cart[v.id].qty : 0), 'guest-count');
                        count.setAttribute('data-count', v.id);
                        var plus = el('button', '+', 'btn btn-small');
                        plus.type = 'button';
                        plus.setAttribute('aria-label', name + ' toevoegen');
                        minus.addEventListener('click', function () { change(v.id, -1); });
                        plus.addEventListener('click', function () { change(v.id, 1); });
                        qty.appendChild(minus);
                        qty.appendChild(count);
                        qty.appendChild(plus);
                        row.appendChild(qty);
                    }
                    sec.appendChild(row);
                });
            });
            box.appendChild(sec);
        });
        var bill = m.bill;
        $('[data-bind="bill-box"]').hidden = !bill || !bill.lines.length;
        if (bill && bill.lines.length) {
            $('[data-bind="bill-total"]').textContent = euro(bill.total_cents);
            var ul = $('[data-bind="bill"]');
            ul.textContent = '';
            bill.lines.forEach(function (l) { ul.appendChild(el('li', l.quantity + ' × ' + l.name + ' · ' + euro(l.total_cents))); });
        }
        // Wat niet meer op het menu staat, uit het mandje.
        Object.keys(cart).forEach(function (id) { if (!variants[id]) { delete cart[id]; } });
        updateBar();
    }

    function count() { return Object.keys(cart).reduce(function (s, id) { return s + cart[id].qty; }, 0); }
    function total() { return Object.keys(cart).reduce(function (s, id) { return s + cart[id].qty * (variants[id].price + variants[id].deposit); }, 0); }

    function change(id, d) {
        var q = (cart[id] ? cart[id].qty : 0) + d;
        if (d > 0 && count() >= (menu.max_items || 20)) { message('Maximaal ' + (menu.max_items || 20) + ' stuks per bestelling.'); return; }
        if (q <= 0) { delete cart[id]; } else { cart[id] = { qty: q, note: cart[id] ? cart[id].note : '' }; }
        var c = document.querySelector('[data-count="' + id + '"]');
        if (c) { c.textContent = String(q > 0 ? q : 0); }
        message('');
        updateBar();
    }

    function updateBar() {
        var n = count();
        $('[data-bind="bar"]').hidden = n === 0 || !menu || !menu.available;
        $('[data-bind="cart-count"]').textContent = n + (n === 1 ? ' stuk' : ' stuks');
        $('[data-bind="cart-total"]').textContent = euro(total());
    }

    function renderCart() {
        var ul = $('[data-bind="cart-lines"]');
        ul.textContent = '';
        Object.keys(cart).forEach(function (id) {
            var li = el('li', null, 'guest-cart-line');
            li.appendChild(el('span', cart[id].qty + ' × ' + variants[id].name, 'guest-cart-name'));
            li.appendChild(el('span', euro(cart[id].qty * (variants[id].price + variants[id].deposit)) + (variants[id].deposit ? ' (incl. ' + euro(cart[id].qty * variants[id].deposit) + ' waarborg)' : '')));
            var note = el('input');
            note.maxLength = 120;
            note.placeholder = 'opmerking (bv. zonder ijs)';
            note.value = cart[id].note || '';
            note.setAttribute('aria-label', 'Opmerking bij ' + variants[id].name);
            note.addEventListener('input', function () { cart[id].note = note.value; });
            li.appendChild(note);
            ul.appendChild(li);
        });
        $('[data-bind="cart-sum"]').textContent = euro(total());
    }

    function send() {
        var btn = $('[data-action="send"]');
        var form = $('[data-form="cart"]');
        var lines = Object.keys(cart).map(function (id) {
            var l = { variant_id: parseInt(id, 10), quantity: cart[id].qty };
            if (cart[id].note && cart[id].note.trim()) { l.note = cart[id].note.trim(); }
            return l;
        });
        if (!lines.length) { return; }
        if (menu.needs_name && !form.guest_name.value.trim()) { form.guest_name.focus(); return; }
        btn.disabled = true;
        var body = { lines: lines, note: form.note.value, website: form.website.value };
        if (menu.needs_name) { body.guest_name = form.guest_name.value.trim(); }
        call('POST', '/orders', body).then(function (o) {
            cart = {};
            form.note.value = '';
            $('[data-bind="cart"]').close();
            mine.push(o.id);
            saveMine();
            message(menu.requires_confirmation ? 'Je bestelling is doorgegeven. De bediening bevestigt ze zo meteen.' : 'Je bestelling is doorgegeven.', true);
            window.scrollTo(0, 0);
            return load();
        }, function (err) {
            $('[data-bind="cart"]').close();
            message(errorText(err));
        }).then(function () { btn.disabled = false; });
    }

    function load() {
        return call('GET', '/menu').then(function (m) {
            renderMenu(m);
            return refreshOrders();
        }, function (err) {
            $('[data-bind="loading"]').hidden = true;
            message(errorText(err));
        });
    }

    $('[data-action="open-cart"]').addEventListener('click', function () { renderCart(); $('[data-bind="cart"]').showModal(); });
    $('[data-action="close-cart"]').addEventListener('click', function () { $('[data-bind="cart"]').close(); });
    $('[data-action="send"]').addEventListener('click', send);
    loadMine();
    load();
})();
