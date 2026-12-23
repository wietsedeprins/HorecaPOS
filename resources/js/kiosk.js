/* HorecaPOS - kiosk (Sprint 25): klant kiest ter plaatse/meenemen, bestelt, betaalt op de terminal en krijgt een nummer.
 * De prijs rekent de server; het mandje hier is alleen een voorstelling. Na 90 s zonder aanraking terug naar het begin. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var IDLE_MS = 90000;
    var DONE_MS = 15000;
    var state = { info: null, menu: null, mode: null, cat: null, cart: [], order: null, detail: null, idle: null, poll: null, pollFails: 0 };

    function show(mode) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) { n.hidden = n.getAttribute('data-when') !== mode; });
        state.screen = mode;
    }

    function euro(c) { return api.euro(c); }

    function on(action, fn) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-action="' + action + '"]'), function (b) { b.addEventListener('click', fn); });
    }

    // ---- Na een tijd zonder aanraking: terug naar het begin (niet tijdens het betalen).
    function touch() {
        if (state.idle) { clearTimeout(state.idle); }
        if (['menu', 'cart', 'failed'].indexOf(state.screen) !== -1 || !$('[data-bind="detail"]').hidden) {
            state.idle = setTimeout(restart, IDLE_MS);
        }
    }
    ['pointerdown', 'keydown'].forEach(function (t) { document.addEventListener(t, touch, { passive: true }); });

    function restart() {
        state.cart = [];
        state.order = null;
        state.mode = null;
        closeDetail();
        load();
    }

    // ---- Toestand en kaart
    function load() {
        return api.get('/api/v1/kiosk').then(function (info) {
            state.info = info;
            state.pollFails = 0;
            Array.prototype.forEach.call(document.querySelectorAll('[data-bind="org"]'), function (n) { n.textContent = info.organization; });
            if (info.catalog) { state.menu = info.catalog; }
            if (!info.open) {
                $('[data-bind="closed-text"]').textContent = {
                    closed: 'Bestel aan de toog. Bedankt!',
                    no_terminal: 'De betaalterminal is niet ingesteld. Bestel aan de toog.',
                    subscription: 'De kiosk is niet actief. Bestel aan de toog.',
                    day_closed: 'De dag is afgesloten. Tot de volgende keer!'
                }[info.closed_reason] || 'Bestel aan de toog.';
                show('closed');
                return;
            }
            if (['loading', 'closed', 'offline', 'unpaired', 'done', 'problem', undefined].indexOf(state.screen) !== -1) { show('welcome'); }
        }, function (err) {
            if (err.code === 'device_not_paired') { show('unpaired'); return; }
            if (err.status === 403) { window.location.href = api.base + '/kassa'; return; }
            show('offline');
        });
    }

    // Elke minuut de toestand opnieuw (gesloten, uitverkocht, nieuwe kaart), behalve midden in een bestelling.
    setInterval(function () {
        if (['welcome', 'closed', 'offline', 'loading'].indexOf(state.screen) !== -1) { load(); }
    }, 60000);

    function startOrder(mode) {
        if (!state.menu || !state.menu.products.length) { show('closed'); return; }
        state.mode = mode;
        state.cart = [];
        state.cat = state.menu.categories.length ? state.menu.categories[0].id : null;
        $('[data-bind="mode-label"]').textContent = mode === 'take_away' ? 'Meenemen' : 'Hier opeten';
        renderMenu();
        renderCartButton();
        show('menu');
        touch();
    }

    function priceOf(v) { return state.mode === 'take_away' ? v.take_away_price_cents : v.price_cents; }

    function image(p) {
        return p.image_version ? api.base + '/api/v1/kiosk/img/' + p.id + '?v=' + p.image_version : null;
    }

    function renderMenu() {
        var cats = $('[data-bind="cats"]');
        cats.textContent = '';
        state.menu.categories.forEach(function (c) {
            if (!state.menu.products.some(function (p) { return p.category_id === c.id; })) { return; }
            var b = el('button', c.name, 'kiosk-cat' + (c.id === state.cat ? ' active' : ''));
            b.type = 'button';
            b.addEventListener('click', function () { state.cat = c.id; renderMenu(); });
            cats.appendChild(b);
        });
        var box = $('[data-bind="products"]');
        box.textContent = '';
        state.menu.products.filter(function (p) { return p.category_id === state.cat; }).forEach(function (p) {
            var available = p.variants.some(function (v) { return v.is_available; });
            var card = el('button', null, 'kiosk-product' + (available ? '' : ' soldout'));
            card.type = 'button';
            card.disabled = !available;
            var src = image(p);
            if (src) {
                var img = el('img', null, 'kiosk-product-img');
                img.src = src;
                img.alt = '';
                img.loading = 'lazy';
                card.appendChild(img);
            } else {
                var ph = el('span', p.name.charAt(0).toUpperCase(), 'kiosk-product-img kiosk-product-ph');
                if (p.color) { ph.style.background = p.color; }
                card.appendChild(ph);
            }
            card.appendChild(el('span', p.name, 'kiosk-product-name'));
            var min = Math.min.apply(null, p.variants.map(priceOf));
            card.appendChild(el('span', available ? (p.variants.length > 1 ? 'vanaf ' : '') + euro(min) : 'Uitverkocht', 'kiosk-product-price'));
            card.addEventListener('click', function () { openDetail(p); });
            box.appendChild(card);
        });
    }

    // ---- Product kiezen: variant, extra's, aantal
    function groupsOf(p) {
        return p.modifier_group_ids.map(function (id) { return state.menu.modifier_groups.filter(function (g) { return g.id === id; })[0]; }).filter(Boolean);
    }

    function openDetail(p) {
        var d = { product: p, variant: p.variants.filter(function (v) { return v.is_available; })[0], mods: {}, qty: 1 };
        state.detail = d;
        var img = $('[data-bind="detail-img"]');
        var src = image(p);
        img.hidden = !src;
        if (src) { img.src = src; }
        $('[data-bind="detail-name"]').textContent = p.name;
        $('[data-bind="detail-desc"]').textContent = p.description || '';
        var al = (p.allergens || []).filter(function (a) { return a.level === 'contains'; }).map(function (a) {
            var info = (state.menu.allergens || {})[a.allergen];
            return info ? info.nl : a.allergen;
        });
        $('[data-bind="detail-allergens"]').textContent = al.length ? 'Bevat: ' + al.join(', ') : '';
        var vbox = $('[data-bind="detail-variants"]');
        vbox.textContent = '';
        if (p.variants.length > 1) {
            var row = el('div', null, 'kiosk-choices');
            p.variants.forEach(function (v) {
                var b = el('button', (v.name || p.name) + ' · ' + euro(priceOf(v)), 'kiosk-choice' + (v === d.variant ? ' active' : ''));
                b.type = 'button';
                b.disabled = !v.is_available;
                b.addEventListener('click', function () { d.variant = v; openDetailRefresh(); });
                row.appendChild(b);
            });
            vbox.appendChild(row);
        }
        var gbox = $('[data-bind="detail-groups"]');
        gbox.textContent = '';
        groupsOf(p).forEach(function (g) {
            gbox.appendChild(el('h3', g.name + (g.min_select > 0 ? ' (kies ' + (g.min_select === g.max_select ? g.min_select : g.min_select + '–' + g.max_select) + ')' : ''), 'kiosk-group-title'));
            var row = el('div', null, 'kiosk-choices');
            g.modifiers.forEach(function (m) {
                var b = el('button', m.name + (m.price_delta_cents ? ' +' + euro(m.price_delta_cents) : ''), 'kiosk-choice');
                b.type = 'button';
                b.setAttribute('data-mod', m.id);
                b.addEventListener('click', function () {
                    var chosen = g.modifiers.filter(function (x) { return d.mods[x.id]; }).length;
                    if (d.mods[m.id]) { delete d.mods[m.id]; } else {
                        if (g.max_select === 1) { g.modifiers.forEach(function (x) { delete d.mods[x.id]; }); } else if (chosen >= g.max_select) { return; }
                        d.mods[m.id] = m;
                    }
                    openDetailRefresh();
                });
                row.appendChild(b);
            });
            gbox.appendChild(row);
        });
        $('[data-bind="detail-message"]').hidden = true;
        openDetailRefresh();
        $('[data-bind="detail"]').hidden = false;
        touch();
    }

    function linePrice(d) {
        return (priceOf(d.variant) + Object.keys(d.mods).reduce(function (s, k) { return s + d.mods[k].price_delta_cents; }, 0)) * d.qty;
    }

    function openDetailRefresh() {
        var d = state.detail;
        $('[data-bind="detail-message"]').hidden = true;
        Array.prototype.forEach.call(document.querySelectorAll('[data-bind="detail-variants"] .kiosk-choice'), function (b, i) { b.classList.toggle('active', d.product.variants[i] === d.variant); });
        Array.prototype.forEach.call(document.querySelectorAll('[data-bind="detail-groups"] [data-mod]'), function (b) { b.classList.toggle('active', !!d.mods[b.getAttribute('data-mod')]); });
        $('[data-bind="detail-qty"]').textContent = d.qty;
        $('[data-bind="detail-price"]').textContent = euro(linePrice(d));
    }

    function closeDetail() { $('[data-bind="detail"]').hidden = true; state.detail = null; }

    function addDetail() {
        var d = state.detail;
        var missing = groupsOf(d.product).filter(function (g) {
            var n = g.modifiers.filter(function (m) { return d.mods[m.id]; }).length;
            return n < g.min_select;
        });
        if (missing.length) { api.message($('[data-bind="detail-message"]'), 'Maak nog een keuze bij "' + missing[0].name + '".'); return; }
        var ids = Object.keys(d.mods).map(function (k) { return parseInt(k, 10); }).sort();
        var key = d.variant.id + '|' + ids.join(',');
        var same = state.cart.filter(function (l) { return l.key === key; })[0];
        if (same) { same.qty = Math.min(20, same.qty + d.qty); } else {
            state.cart.push({ key: key, product: d.product, variant: d.variant, mods: ids.map(function (i) { return d.mods[i]; }), qty: d.qty });
        }
        closeDetail();
        renderCartButton();
    }

    // ---- Mandje (met waarborg zoals de server ze toevoegt)
    function depositLines() {
        var need = {};
        state.cart.forEach(function (l) {
            if (l.variant.deposit && state.menu.deposits[l.variant.deposit.variant_id]) {
                need[l.variant.deposit.variant_id] = (need[l.variant.deposit.variant_id] || 0) + l.qty * (l.variant.deposit.quantity || 1);
            }
        });
        return Object.keys(need).map(function (id) { var dep = state.menu.deposits[id]; return { name: dep.name, qty: need[id], total: need[id] * dep.price_cents }; });
    }

    function cartTotal() {
        return state.cart.reduce(function (s, l) { return s + (priceOf(l.variant) + l.mods.reduce(function (a, m) { return a + m.price_delta_cents; }, 0)) * l.qty; }, 0)
            + depositLines().reduce(function (s, d) { return s + d.total; }, 0);
    }

    function renderCartButton() {
        var n = state.cart.reduce(function (s, l) { return s + l.qty; }, 0);
        $('[data-bind="cart-count"]').textContent = n;
        $('[data-bind="cart-total"]').textContent = euro(cartTotal());
        $('[data-action="cart"]').disabled = n === 0;
    }

    function renderCart() {
        var box = $('[data-bind="lines"]');
        box.textContent = '';
        state.cart.forEach(function (l, i) {
            var row = el('div', null, 'kiosk-line');
            var txt = el('div', null, 'kiosk-line-text');
            txt.appendChild(el('strong', l.product.name + (l.variant.name ? ' ' + l.variant.name : '')));
            if (l.mods.length) { txt.appendChild(el('span', l.mods.map(function (m) { return m.name; }).join(', '), 'kiosk-muted')); }
            row.appendChild(txt);
            var minus = el('button', '−', 'kiosk-qty-btn');
            minus.type = 'button';
            minus.setAttribute('aria-label', 'Eén minder');
            minus.addEventListener('click', function () { l.qty -= 1; if (l.qty < 1) { state.cart.splice(i, 1); } afterCartChange(); });
            var plus = el('button', '+', 'kiosk-qty-btn');
            plus.type = 'button';
            plus.setAttribute('aria-label', 'Eén meer');
            plus.addEventListener('click', function () { l.qty = Math.min(20, l.qty + 1); afterCartChange(); });
            row.appendChild(minus);
            row.appendChild(el('span', l.qty, 'kiosk-line-qty'));
            row.appendChild(plus);
            row.appendChild(el('span', euro((priceOf(l.variant) + l.mods.reduce(function (a, m) { return a + m.price_delta_cents; }, 0)) * l.qty), 'kiosk-line-price'));
            box.appendChild(row);
        });
        depositLines().forEach(function (d) {
            var row = el('div', null, 'kiosk-line kiosk-line-deposit');
            row.appendChild(el('div', d.qty + '× waarborg ' + d.name + ' (krijg je terug aan de toog)', 'kiosk-line-text'));
            row.appendChild(el('span', euro(d.total), 'kiosk-line-price'));
            box.appendChild(row);
        });
        var total = cartTotal();
        $('[data-bind="total"]').textContent = euro(total);
        var over = state.info && total > state.info.max_cents;
        var m = $('[data-bind="cart-message"]');
        m.hidden = !over;
        if (over) { m.textContent = 'Maximaal ' + euro(state.info.max_cents) + ' per bestelling aan de kiosk. Bestel de rest aan de toog.'; }
        $('[data-action="pay"]').disabled = over || total < 1;
    }

    function afterCartChange() {
        renderCartButton();
        if (!state.cart.length) { show('menu'); return; }
        renderCart();
    }

    // ---- Betalen
    function pay() {
        $('[data-action="pay"]').disabled = true;
        var payload = {
            uuid: api.uuid(), service_mode: state.mode, language: 'nl',
            lines: state.cart.map(function (l) { return { variant_id: l.variant.id, quantity: l.qty, modifier_ids: l.mods.map(function (m) { return m.id; }) }; })
        };
        api.post('/api/v1/kiosk/orders', payload).then(function (o) {
            state.order = o;
            $('[data-bind="pay-amount"]').textContent = euro(o.total_cents);
            $('[data-bind="pay-status"]').textContent = 'Wachten op de betaling…';
            show('paying');
            follow();
        }, function (err) {
            $('[data-action="pay"]').disabled = false;
            if (err.code === 'validation_failed' || err.status === 422) {
                // Bv. net uitverkocht of prijs gewijzigd: kaart opnieuw laden.
                api.message($('[data-bind="cart-message"]'), Object.keys(err.fields).map(function (k) { return err.fields[k]; })[0] || api.errorText(err));
                load();
                return;
            }
            api.message($('[data-bind="cart-message"]'), api.errorText(err));
        });
    }

    function follow() {
        if (state.poll) { clearTimeout(state.poll); }
        state.poll = setTimeout(function () {
            if (!state.order) { return; }
            api.get('/api/v1/kiosk/orders/' + state.order.uuid).then(function (o) {
                state.pollFails = 0;
                state.order = o;
                handle(o);
            }, function () {
                // Geen verbinding: blijven proberen; de server werkt een geslaagde betaling ook zelf af.
                state.pollFails += 1;
                $('[data-bind="pay-status"]').textContent = 'Verbinding even weg… niet weggaan als je al betaald hebt.';
                follow();
            });
        }, 1000);
    }

    function handle(o) {
        if (o.status === 'completed') {
            $('[data-bind="number"]').textContent = o.order_number;
            $('[data-bind="done-mode"]').textContent = o.service_mode === 'take_away' ? 'Meenemen' : 'Hier opeten';
            show('done');
            state.cart = [];
            setTimeout(function () { if (state.screen === 'done') { restart(); } }, DONE_MS);
            return;
        }
        if (o.problem) {
            $('[data-bind="problem-ref"]').textContent = 'Referentie: ' + o.uuid.slice(0, 8) + ' · ' + euro(o.total_cents);
            show('problem');
            return;
        }
        if (o.status === 'cancelled' || o.status === 'failed') {
            $('[data-bind="fail-text"]').textContent = 'De betaling is niet gelukt' + (o.payment && o.payment.reason ? ' (' + o.payment.reason + ')' : '') + '. Je bestelling is niet doorgegeven.';
            show('failed');
            touch();
            return;
        }
        if (o.status === 'paid') { $('[data-bind="pay-status"]').textContent = 'Betaald! Je bestelling wordt doorgegeven…'; }
        follow();
    }

    function cancelPay() {
        if (!state.order) { return; }
        $('[data-bind="pay-status"]').textContent = 'Annuleren…';
        api.post('/api/v1/kiosk/orders/' + state.order.uuid + '/cancel').then(function (o) { state.order = o; handle(o); }, function () { follow(); });
    }

    // ---- Knoppen
    Array.prototype.forEach.call(document.querySelectorAll('[data-mode]'), function (b) {
        b.addEventListener('click', function () { startOrder(b.getAttribute('data-mode')); });
    });
    on('restart', restart);
    on('cart', function () { renderCart(); show('cart'); });
    on('back', function () { renderMenu(); show('menu'); });
    on('pay', pay);
    on('retry', function () { renderCart(); show('cart'); });
    on('cancel-pay', cancelPay);
    on('detail-close', closeDetail);
    on('detail-add', addDetail);
    on('qty-minus', function () { if (state.detail.qty > 1) { state.detail.qty -= 1; openDetailRefresh(); } });
    on('qty-plus', function () { if (state.detail.qty < 20) { state.detail.qty += 1; openDetailRefresh(); } });
    var link = $('[data-link="koppelen"]');
    if (link) { link.setAttribute('href', api.base + '/koppelen'); }
    // Geen rechtermuisknop, geen tekst selecteren of slepen op een aanraakscherm.
    document.addEventListener('contextmenu', function (e) { e.preventDefault(); });

    api.keepAwake(true);
    load();
})();
