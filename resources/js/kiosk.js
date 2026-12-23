/* HorecaPOS - kiosk (Sprint 25, 26): klant kiest taal en ter plaatse/meenemen, bestelt (ook menu's), betaalt op de
 * terminal of met een QR-code en krijgt een nummer. De prijs rekent de server; het mandje hier is alleen een
 * voorstelling. Na 90 s zonder aanraking terug naar het begin, in de standaardtaal van de kiosk. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var IDLE_MS = 90000;
    var DONE_MS = 15000;
    var QR_MS = 180000; // 3 minuten om de QR-code te scannen en te betalen
    var state = { info: null, menu: null, mode: null, cat: null, cart: [], order: null, detail: null, idle: null, poll: null, pollFails: 0, lang: 'nl', qrTimer: null };

    // ---- Talen (Sprint 26). Teksten van de kaart komen uit Beheer → Catalogus → Vertalingen; zonder vertaling: Nederlands.
    var T = {
        nl: {
            loading: 'Even geduld…', closed_title: 'Tijdelijk gesloten', welcome_title: 'Bestel en betaal hier', welcome_tap: 'Tik om te beginnen',
            eat_in: 'Hier opeten', take_away: 'Meenemen', no_alcohol: 'Geen alcohol aan de kiosk: die bestel je aan de toog.',
            stop_x: '✕ Stoppen', stop: 'Stoppen', cart: 'Mandje', back_order: '← Verder bestellen', your_order: 'Je bestelling', total: 'Totaal',
            pay_card: 'Betalen met kaart of gsm', pay_qr: 'Betalen met QR-code', pay_on_terminal: 'Betaal op de terminal naast het scherm.',
            scan_qr: 'Scan de code met je Bancontact- of bankapp.', cancel: 'Annuleren', not_paid: 'Niet betaald', retry: 'Opnieuw proberen',
            thanks_number: 'Bedankt! Je bestelnummer', paid: 'Betaald', problem_text: 'Je betaling is gelukt, maar de bestelling kon niet automatisch door.',
            problem_go: 'Ga met dit scherm naar de toog.', ready: 'Klaar', offline_title: 'Even geen verbinding', offline_text: 'De kiosk probeert opnieuw. Bestel intussen aan de toog.',
            back: 'Terug', add: 'Toevoegen', no_thanks: 'Nee, bedankt',
            closed: 'Bestel aan de toog. Bedankt!', no_terminal: 'Betalen kan hier nu niet. Bestel aan de toog.', subscription: 'De kiosk is niet actief. Bestel aan de toog.',
            day_closed: 'De dag is afgesloten. Tot de volgende keer!', from: 'vanaf ', sold_out: 'Uitverkocht', contains: 'Bevat: ', choose: 'kies ',
            make_choice: 'Maak nog een keuze bij "{x}".', deposit: '{n}× waarborg {x} (krijg je terug aan de toog)',
            max: 'Maximaal {x} per bestelling aan de kiosk. Bestel de rest aan de toog.', waiting: 'Wachten op de betaling…',
            conn_lost: 'Verbinding even weg… niet weggaan als je al betaald hebt.', fail: 'De betaling is niet gelukt{x}. Je bestelling is niet doorgegeven.',
            paid_wait: 'Betaald! Je bestelling wordt doorgegeven…', cancelling: 'Annuleren…', ref: 'Referentie: ', take_receipt: 'Neem je bon. We roepen je nummer af.',
            no_receipt: 'Er is geen bon (printer zonder papier). Onthoud je nummer: we roepen het af.', remember: 'Onthoud je nummer: we roepen het af.',
            menu: 'Menu', make_menu: 'Maak er een menu van?', make_menu_text: '{x} voor {p} in totaal.', make_menu_btn: 'Ja, menu {x}',
            also: 'Iets erbij?', also_text: 'Lekker samen met je keuze:', choose_part: 'Kies je {x}', menu_incomplete: 'Kies nog je {x}.',
            qr_expired: 'De tijd om te betalen is om.'
        },
        fr: {
            loading: 'Un instant…', closed_title: 'Fermé pour le moment', welcome_title: 'Commandez et payez ici', welcome_tap: 'Touchez pour commencer',
            eat_in: 'Sur place', take_away: 'À emporter', no_alcohol: 'Pas d\'alcool à la borne : commandez-le au bar.',
            stop_x: '✕ Arrêter', stop: 'Arrêter', cart: 'Panier', back_order: '← Continuer', your_order: 'Votre commande', total: 'Total',
            pay_card: 'Payer par carte ou smartphone', pay_qr: 'Payer avec un code QR', pay_on_terminal: 'Payez sur le terminal à côté de l\'écran.',
            scan_qr: 'Scannez le code avec votre app Bancontact ou bancaire.', cancel: 'Annuler', not_paid: 'Pas payé', retry: 'Réessayer',
            thanks_number: 'Merci ! Votre numéro', paid: 'Payé', problem_text: 'Votre paiement a réussi, mais la commande n\'a pas pu être transmise automatiquement.',
            problem_go: 'Montrez cet écran au bar.', ready: 'Terminé', offline_title: 'Pas de connexion', offline_text: 'La borne réessaie. Commandez au bar en attendant.',
            back: 'Retour', add: 'Ajouter', no_thanks: 'Non, merci',
            closed: 'Commandez au bar. Merci !', no_terminal: 'Le paiement n\'est pas possible ici. Commandez au bar.', subscription: 'La borne n\'est pas active. Commandez au bar.',
            day_closed: 'La journée est clôturée. À la prochaine !', from: 'à partir de ', sold_out: 'Épuisé', contains: 'Contient : ', choose: 'choisissez ',
            make_choice: 'Faites encore un choix pour « {x} ».', deposit: '{n}× consigne {x} (remboursée au bar)',
            max: 'Maximum {x} par commande à la borne. Commandez le reste au bar.', waiting: 'En attente du paiement…',
            conn_lost: 'Connexion perdue… ne partez pas si vous avez déjà payé.', fail: 'Le paiement a échoué{x}. Votre commande n\'a pas été transmise.',
            paid_wait: 'Payé ! Votre commande est transmise…', cancelling: 'Annulation…', ref: 'Référence : ', take_receipt: 'Prenez votre ticket. Nous appellerons votre numéro.',
            no_receipt: 'Pas de ticket (imprimante sans papier). Retenez votre numéro : nous l\'appellerons.', remember: 'Retenez votre numéro : nous l\'appellerons.',
            menu: 'Menu', make_menu: 'En faire un menu ?', make_menu_text: '{x} pour {p} au total.', make_menu_btn: 'Oui, menu {x}',
            also: 'Autre chose ?', also_text: 'Délicieux avec votre choix :', choose_part: 'Choisissez : {x}', menu_incomplete: 'Choisissez encore : {x}.',
            qr_expired: 'Le délai de paiement est écoulé.'
        },
        en: {
            loading: 'One moment…', closed_title: 'Temporarily closed', welcome_title: 'Order and pay here', welcome_tap: 'Tap to start',
            eat_in: 'Eat in', take_away: 'Take away', no_alcohol: 'No alcohol at the kiosk: please order it at the bar.',
            stop_x: '✕ Stop', stop: 'Stop', cart: 'Basket', back_order: '← Keep ordering', your_order: 'Your order', total: 'Total',
            pay_card: 'Pay by card or phone', pay_qr: 'Pay with a QR code', pay_on_terminal: 'Pay on the terminal next to the screen.',
            scan_qr: 'Scan the code with your Bancontact or banking app.', cancel: 'Cancel', not_paid: 'Not paid', retry: 'Try again',
            thanks_number: 'Thank you! Your order number', paid: 'Paid', problem_text: 'Your payment succeeded, but the order could not be passed on automatically.',
            problem_go: 'Please show this screen at the bar.', ready: 'Done', offline_title: 'No connection', offline_text: 'The kiosk is retrying. Please order at the bar meanwhile.',
            back: 'Back', add: 'Add', no_thanks: 'No, thanks',
            closed: 'Please order at the bar. Thank you!', no_terminal: 'Payment is not possible here right now. Please order at the bar.', subscription: 'The kiosk is not active. Please order at the bar.',
            day_closed: 'The day is closed. See you next time!', from: 'from ', sold_out: 'Sold out', contains: 'Contains: ', choose: 'choose ',
            make_choice: 'Please make a choice for "{x}".', deposit: '{n}× deposit {x} (refunded at the bar)',
            max: 'Maximum {x} per order at the kiosk. Please order the rest at the bar.', waiting: 'Waiting for payment…',
            conn_lost: 'Connection lost… don\'t leave if you have already paid.', fail: 'The payment failed{x}. Your order was not passed on.',
            paid_wait: 'Paid! Your order is being passed on…', cancelling: 'Cancelling…', ref: 'Reference: ', take_receipt: 'Take your receipt. We will call your number.',
            no_receipt: 'No receipt (printer out of paper). Remember your number: we will call it.', remember: 'Remember your number: we will call it.',
            menu: 'Meal', make_menu: 'Make it a meal?', make_menu_text: '{x} for {p} in total.', make_menu_btn: 'Yes, {x}',
            also: 'Anything else?', also_text: 'Goes well with your choice:', choose_part: 'Choose your {x}', menu_incomplete: 'Please choose your {x}.',
            qr_expired: 'The time to pay has run out.'
        }
    };

    function t(key, vars) {
        var s = (T[state.lang] && T[state.lang][key]) || T.nl[key] || key;
        Object.keys(vars || {}).forEach(function (k) { s = s.split('{' + k + '}').join(vars[k]); });
        return s;
    }

    /** Vertaalde tekst uit de kaart (entity: product, variant, category, modifier_group, modifier, menu, menu_slot). */
    function tr(entity, obj, field) {
        field = field || 'name';
        var all = state.menu && state.menu.translations;
        var x = all && all[entity] && all[entity][obj.id] && all[entity][obj.id][state.lang];
        return (x && x[field]) || obj[field] || '';
    }

    function setLang(lang) {
        state.lang = T[lang] ? lang : 'nl';
        document.documentElement.lang = state.lang;
        Array.prototype.forEach.call(document.querySelectorAll('[data-t]'), function (n) { n.textContent = t(n.getAttribute('data-t')); });
        Array.prototype.forEach.call(document.querySelectorAll('[data-lang]'), function (b) { b.classList.toggle('active', b.getAttribute('data-lang') === state.lang); });
    }

    function show(mode) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-when]'), function (n) { n.hidden = n.getAttribute('data-when') !== mode; });
        state.screen = mode;
    }

    function euro(c) { return api.euro(c); }

    function on(action, fn) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-action="' + action + '"]'), function (b) { b.addEventListener('click', fn); });
    }

    function button(text, cls, fn) {
        var b = el('button', text, cls);
        b.type = 'button';
        if (fn) { b.addEventListener('click', fn); }
        return b;
    }

    // ---- Na een tijd zonder aanraking: terug naar het begin (niet tijdens het betalen).
    function touch() {
        if (state.idle) { clearTimeout(state.idle); }
        if (['menu', 'cart', 'failed'].indexOf(state.screen) !== -1 || !$('[data-bind="detail"]').hidden || !$('[data-bind="suggest"]').hidden) {
            state.idle = setTimeout(restart, IDLE_MS);
        }
    }
    ['pointerdown', 'keydown'].forEach(function (ev) { document.addEventListener(ev, touch, { passive: true }); });

    function restart() {
        state.cart = [];
        state.order = null;
        state.mode = null;
        stopQrTimer();
        closeDetail();
        closeSuggest();
        if (state.info) { setLang(state.info.language || 'nl'); }
        load();
    }

    // ---- Toestand en kaart
    function load() {
        return api.get('/api/v1/kiosk').then(function (info) {
            var first = !state.info;
            state.info = info;
            state.pollFails = 0;
            if (first) { setLang(info.language || 'nl'); }
            Array.prototype.forEach.call(document.querySelectorAll('[data-bind="org"]'), function (n) { n.textContent = info.organization; });
            if (info.catalog) { state.menu = info.catalog; }
            if (!info.open) {
                $('[data-bind="closed-text"]').textContent = t(info.closed_reason || 'closed');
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
        if (!state.menu || (!state.menu.products.length && !(state.menu.menus || []).length)) { show('closed'); return; }
        state.mode = mode;
        state.cart = [];
        var cats = visibleCategories();
        state.cat = cats.length ? cats[0].id : null;
        $('[data-bind="mode-label"]').textContent = t(mode);
        renderMenu();
        renderCartButton();
        show('menu');
        touch();
    }

    function priceOf(v) { return state.mode === 'take_away' ? v.take_away_price_cents : v.price_cents; }
    function menuPrice(m) { return state.mode === 'take_away' ? m.take_away_price_cents : m.price_cents; }

    function image(p) {
        return p && p.image_version ? api.base + '/api/v1/kiosk/img/' + p.id + '?v=' + p.image_version : null;
    }

    function product(id) { return state.menu.products.filter(function (p) { return p.id === id; })[0]; }
    function variantOf(p, id) { return p ? p.variants.filter(function (v) { return v.id === id; })[0] : null; }
    function listed(p) { return !p.menu_only; }
    function kioskMenus() { return state.menu.menus || []; }

    function visibleCategories() {
        return state.menu.categories.filter(function (c) {
            return state.menu.products.some(function (p) { return listed(p) && p.category_id === c.id; }) || kioskMenus().some(function (m) { return m.category_id === c.id; });
        });
    }

    function tile(name, priceText, src, ph, color, available, fn, extraCls) {
        var card = button(null, 'kiosk-product' + (available ? '' : ' soldout') + (extraCls ? ' ' + extraCls : ''), fn);
        card.disabled = !available;
        if (src) {
            var img = el('img', null, 'kiosk-product-img');
            img.src = src;
            img.alt = '';
            img.loading = 'lazy';
            card.appendChild(img);
        } else {
            var p = el('span', ph, 'kiosk-product-img kiosk-product-ph');
            if (color) { p.style.background = color; }
            card.appendChild(p);
        }
        card.appendChild(el('span', name, 'kiosk-product-name'));
        card.appendChild(el('span', available ? priceText : t('sold_out'), 'kiosk-product-price'));
        return card;
    }

    function renderMenu() {
        var cats = $('[data-bind="cats"]');
        cats.textContent = '';
        visibleCategories().forEach(function (c) {
            cats.appendChild(button(tr('category', c), 'kiosk-cat' + (c.id === state.cat ? ' active' : ''), function () { state.cat = c.id; renderMenu(); }));
        });
        var box = $('[data-bind="products"]');
        box.textContent = '';
        kioskMenus().filter(function (m) { return m.category_id === state.cat; }).forEach(function (m) {
            var first = m.slots[0] && m.slots[0].options[0] ? product(m.slots[0].options[0].product_id) : null;
            box.appendChild(tile(tr('menu', m), euro(menuPrice(m)), image(first), '★', null, m.is_available, function () { openMenu(m, null); }, 'kiosk-menu-tile'));
        });
        state.menu.products.filter(function (p) { return listed(p) && p.category_id === state.cat; }).forEach(function (p) {
            var available = p.variants.some(function (v) { return v.is_available; });
            var min = Math.min.apply(null, p.variants.map(priceOf));
            var name = tr('product', p);
            box.appendChild(tile(name, (p.variants.length > 1 ? t('from') : '') + euro(min), image(p), name.charAt(0).toUpperCase(), p.color, available, function () { openDetail(p); }));
        });
    }

    // ---- Extra's (gedeeld door product en menuonderdeel)
    function groupsOf(p) {
        return p.modifier_group_ids.map(function (id) { return state.menu.modifier_groups.filter(function (g) { return g.id === id; })[0]; }).filter(Boolean);
    }

    function renderGroups(box, p, mods, onChange) {
        groupsOf(p).forEach(function (g) {
            box.appendChild(el('h3', tr('modifier_group', g) + (g.min_select > 0 ? ' (' + t('choose') + (g.min_select === g.max_select ? g.min_select : g.min_select + '–' + g.max_select) + ')' : ''), 'kiosk-group-title'));
            var row = el('div', null, 'kiosk-choices');
            g.modifiers.forEach(function (m) {
                var b = button(tr('modifier', m) + (m.price_delta_cents ? ' +' + euro(m.price_delta_cents) : ''), 'kiosk-choice' + (mods[m.id] ? ' active' : ''), function () {
                    var chosen = g.modifiers.filter(function (x) { return mods[x.id]; }).length;
                    if (mods[m.id]) { delete mods[m.id]; } else {
                        if (g.max_select === 1) { g.modifiers.forEach(function (x) { delete mods[x.id]; }); } else if (chosen >= g.max_select) { return; }
                        mods[m.id] = m;
                    }
                    onChange();
                });
                b.setAttribute('data-mod', m.id);
                row.appendChild(b);
            });
            box.appendChild(row);
        });
    }

    function missingGroup(p, mods) {
        return groupsOf(p).filter(function (g) { return g.modifiers.filter(function (m) { return mods[m.id]; }).length < g.min_select; })[0] || null;
    }

    function modsTotal(mods) { return Object.keys(mods).reduce(function (s, k) { return s + mods[k].price_delta_cents; }, 0); }

    function allergenText(p) {
        var al = (p.allergens || []).filter(function (a) { return a.level === 'contains'; }).map(function (a) {
            var info = (state.menu.allergens || {})[a.allergen];
            return info ? (info[state.lang] || info.nl) : a.allergen;
        });
        return al.length ? t('contains') + al.join(', ') : '';
    }

    // ---- Product kiezen: variant, extra's, aantal
    function openDetail(p) {
        closeSuggest();
        var d = { kind: 'product', product: p, variant: p.variants.filter(function (v) { return v.is_available; })[0], mods: {}, qty: 1 };
        state.detail = d;
        var img = $('[data-bind="detail-img"]');
        var src = image(p);
        img.hidden = !src;
        if (src) { img.src = src; }
        $('[data-bind="detail-name"]').textContent = tr('product', p);
        $('[data-bind="detail-desc"]').textContent = tr('product', p, 'description');
        $('[data-bind="detail-allergens"]').textContent = allergenText(p);
        var vbox = $('[data-bind="detail-variants"]');
        vbox.textContent = '';
        if (p.variants.length > 1) {
            var row = el('div', null, 'kiosk-choices');
            p.variants.forEach(function (v) {
                var b = button((v.name ? tr('variant', v) : tr('product', p)) + ' · ' + euro(priceOf(v)), 'kiosk-choice', function () { d.variant = v; refreshDetail(); });
                b.disabled = !v.is_available;
                row.appendChild(b);
            });
            vbox.appendChild(row);
        }
        refreshDetail();
        $('[data-bind="detail"]').hidden = false;
        touch();
    }

    // ---- Menu kiezen: per onderdeel één product (met meerprijs), eventueel extra's per onderdeel.
    function openMenu(m, preset) {
        closeSuggest();
        var d = { kind: 'menu', menu: m, picks: {}, qty: 1 };
        m.slots.forEach(function (s) {
            var opts = s.options.filter(function (o) { return o.is_available; });
            var pre = preset && opts.filter(function (o) { return o.variant_id === preset; })[0];
            if (pre) { d.picks[s.id] = { option: pre, mods: {} }; } else if (opts.length === 1) { d.picks[s.id] = { option: opts[0], mods: {} }; }
        });
        state.detail = d;
        var img = $('[data-bind="detail-img"]');
        img.hidden = true;
        $('[data-bind="detail-name"]').textContent = tr('menu', m);
        $('[data-bind="detail-desc"]').textContent = tr('menu', m, 'description');
        $('[data-bind="detail-allergens"]').textContent = '';
        refreshDetail();
        $('[data-bind="detail"]').hidden = false;
        touch();
    }

    function optionName(o) {
        var p = product(o.product_id);
        var v = variantOf(p, o.variant_id);
        if (!p) { return o.name; }
        return tr('product', p) + (v && v.name ? ' ' + tr('variant', v) : '');
    }

    function renderMenuSlots() {
        var d = state.detail;
        var box = $('[data-bind="detail-variants"]');
        box.textContent = '';
        d.menu.slots.forEach(function (s) {
            box.appendChild(el('h3', t('choose_part', { x: tr('menu_slot', s).toLowerCase() }), 'kiosk-group-title'));
            var row = el('div', null, 'kiosk-choices');
            s.options.forEach(function (o) {
                var pick = d.picks[s.id];
                var b = button(optionName(o) + (o.extra_cents ? ' +' + euro(o.extra_cents) : ''), 'kiosk-choice' + (pick && pick.option === o ? ' active' : ''), function () {
                    d.picks[s.id] = { option: o, mods: {} };
                    refreshDetail();
                });
                b.disabled = !o.is_available;
                row.appendChild(b);
            });
            box.appendChild(row);
            var pick = d.picks[s.id];
            var p = pick && product(pick.option.product_id);
            if (p && groupsOf(p).length) {
                var g = el('div', null, 'kiosk-menu-mods');
                renderGroups(g, p, pick.mods, refreshDetail);
                box.appendChild(g);
            }
        });
        $('[data-bind="detail-groups"]').textContent = '';
    }

    function detailUnit(d) {
        if (d.kind === 'menu') {
            return menuPrice(d.menu) + d.menu.slots.reduce(function (s, slot) {
                var pick = d.picks[slot.id];
                return s + (pick ? pick.option.extra_cents + modsTotal(pick.mods) : 0);
            }, 0);
        }
        return priceOf(d.variant) + modsTotal(d.mods);
    }

    function refreshDetail() {
        var d = state.detail;
        $('[data-bind="detail-message"]').hidden = true;
        if (d.kind === 'menu') {
            renderMenuSlots();
        } else {
            Array.prototype.forEach.call(document.querySelectorAll('[data-bind="detail-variants"] .kiosk-choice'), function (b, i) { b.classList.toggle('active', d.product.variants[i] === d.variant); });
            var gbox = $('[data-bind="detail-groups"]');
            gbox.textContent = '';
            renderGroups(gbox, d.product, d.mods, refreshDetail);
        }
        $('[data-bind="detail-qty"]').textContent = d.qty;
        $('[data-bind="detail-price"]').textContent = euro(detailUnit(d) * d.qty);
    }

    function closeDetail() { $('[data-bind="detail"]').hidden = true; state.detail = null; }

    function modIds(mods) { return Object.keys(mods).map(function (k) { return parseInt(k, 10); }).sort(function (a, b) { return a - b; }); }

    function addDetail() {
        var d = state.detail;
        var msg = $('[data-bind="detail-message"]');
        if (d.kind === 'menu') {
            for (var i = 0; i < d.menu.slots.length; i++) {
                var s = d.menu.slots[i];
                var pick = d.picks[s.id];
                if (!pick) { api.message(msg, t('menu_incomplete', { x: tr('menu_slot', s).toLowerCase() })); return; }
                var p = product(pick.option.product_id);
                var miss = p && missingGroup(p, pick.mods);
                if (miss) { api.message(msg, t('make_choice', { x: tr('modifier_group', miss) })); return; }
            }
            var parts = d.menu.slots.map(function (slot) {
                var pk = d.picks[slot.id];
                var pr = product(pk.option.product_id);
                return { slot: slot, option: pk.option, product: pr, variant: variantOf(pr, pk.option.variant_id), mods: modIds(pk.mods).map(function (id) { return pk.mods[id]; }) };
            });
            state.cart.push({ kind: 'menu', menu: d.menu, parts: parts, qty: d.qty, unit: detailUnit(d) });
            closeDetail();
            renderCartButton();
            return;
        }
        var missing = missingGroup(d.product, d.mods);
        if (missing) { api.message(msg, t('make_choice', { x: tr('modifier_group', missing) })); return; }
        var ids = modIds(d.mods);
        var key = d.variant.id + '|' + ids.join(',');
        var same = state.cart.filter(function (l) { return l.kind === 'product' && l.key === key; })[0];
        var line;
        if (same) { same.qty = Math.min(20, same.qty + d.qty); line = same; } else {
            line = { kind: 'product', key: key, product: d.product, variant: d.variant, mods: ids.map(function (i) { return d.mods[i]; }), qty: d.qty };
            state.cart.push(line);
        }
        var added = d.qty;
        closeDetail();
        renderCartButton();
        suggest(line, added);
    }

    // ---- Suggesties: eerst "Maak er een menu van?", anders producten die Beheer bij dit product voorstelt.
    function suggest(line, added) {
        var menu = kioskMenus().filter(function (m) {
            return m.is_available && m.slots.some(function (s) { return s.options.some(function (o) { return o.variant_id === line.variant.id && o.is_available; }); });
        })[0];
        var items = $('[data-bind="suggest-items"]');
        items.textContent = '';
        if (menu) {
            $('[data-bind="suggest-title"]').textContent = t('make_menu');
            $('[data-bind="suggest-text"]').textContent = t('make_menu_text', { x: tr('menu', menu), p: euro(menuPrice(menu)) });
            items.appendChild(button(t('make_menu_btn', { x: tr('menu', menu) }) + ' · ' + euro(menuPrice(menu)), 'kiosk-choice', function () {
                // Het losse product wordt het eerste onderdeel van het menu.
                line.qty -= added;
                if (line.qty < 1) { state.cart.splice(state.cart.indexOf(line), 1); }
                renderCartButton();
                openMenu(menu, line.variant.id);
            }));
            openSuggest();
            return;
        }
        var ids = (state.menu.suggestions || {})[line.product.id] || [];
        var inCart = state.cart.map(function (l) { return l.kind === 'product' ? l.product.id : 0; });
        var prods = ids.map(product).filter(function (p) { return p && listed(p) && inCart.indexOf(p.id) === -1 && p.variants.some(function (v) { return v.is_available; }); });
        if (!prods.length) { return; }
        $('[data-bind="suggest-title"]').textContent = t('also');
        $('[data-bind="suggest-text"]').textContent = t('also_text');
        prods.forEach(function (p) {
            var min = Math.min.apply(null, p.variants.map(priceOf));
            items.appendChild(button(tr('product', p) + ' · ' + euro(min), 'kiosk-choice', function () { openDetail(p); }));
        });
        openSuggest();
    }

    function openSuggest() { $('[data-bind="suggest"]').hidden = false; touch(); }
    function closeSuggest() { $('[data-bind="suggest"]').hidden = true; }

    // ---- Mandje (met waarborg zoals de server ze toevoegt)
    function eachVariant(fn) {
        state.cart.forEach(function (l) {
            if (l.kind === 'menu') { l.parts.forEach(function (p) { fn(p.variant, l.qty); }); } else { fn(l.variant, l.qty); }
        });
    }

    function depositLines() {
        var need = {};
        eachVariant(function (v, qty) {
            if (v && v.deposit && state.menu.deposits[v.deposit.variant_id]) {
                need[v.deposit.variant_id] = (need[v.deposit.variant_id] || 0) + qty * (v.deposit.quantity || 1);
            }
        });
        return Object.keys(need).map(function (id) { var dep = state.menu.deposits[id]; return { name: dep.name, qty: need[id], total: need[id] * dep.price_cents }; });
    }

    function lineUnit(l) {
        return l.kind === 'menu' ? l.unit : priceOf(l.variant) + l.mods.reduce(function (a, m) { return a + m.price_delta_cents; }, 0);
    }

    function cartTotal() {
        return state.cart.reduce(function (s, l) { return s + lineUnit(l) * l.qty; }, 0) + depositLines().reduce(function (s, d) { return s + d.total; }, 0);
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
            if (l.kind === 'menu') {
                txt.appendChild(el('strong', tr('menu', l.menu)));
                txt.appendChild(el('span', l.parts.map(function (p) {
                    return optionName(p.option) + (p.mods.length ? ' (' + p.mods.map(function (m) { return tr('modifier', m); }).join(', ') + ')' : '');
                }).join(' · '), 'kiosk-muted'));
            } else {
                txt.appendChild(el('strong', tr('product', l.product) + (l.variant.name ? ' ' + tr('variant', l.variant) : '')));
                if (l.mods.length) { txt.appendChild(el('span', l.mods.map(function (m) { return tr('modifier', m); }).join(', '), 'kiosk-muted')); }
            }
            row.appendChild(txt);
            var minus = button('−', 'kiosk-qty-btn', function () { l.qty -= 1; if (l.qty < 1) { state.cart.splice(i, 1); } afterCartChange(); });
            minus.setAttribute('aria-label', '−');
            var plus = button('+', 'kiosk-qty-btn', function () { l.qty = Math.min(20, l.qty + 1); afterCartChange(); });
            plus.setAttribute('aria-label', '+');
            row.appendChild(minus);
            row.appendChild(el('span', l.qty, 'kiosk-line-qty'));
            row.appendChild(plus);
            row.appendChild(el('span', euro(lineUnit(l) * l.qty), 'kiosk-line-price'));
            box.appendChild(row);
        });
        depositLines().forEach(function (d) {
            var row = el('div', null, 'kiosk-line kiosk-line-deposit');
            row.appendChild(el('div', t('deposit', { n: d.qty, x: d.name }), 'kiosk-line-text'));
            row.appendChild(el('span', euro(d.total), 'kiosk-line-price'));
            box.appendChild(row);
        });
        var total = cartTotal();
        $('[data-bind="total"]').textContent = euro(total);
        var over = state.info && total > state.info.max_cents;
        var m = $('[data-bind="cart-message"]');
        m.hidden = !over;
        if (over) { m.textContent = t('max', { x: euro(state.info.max_cents) }); }
        var methods = (state.info && state.info.payment_methods) || ['card'];
        Array.prototype.forEach.call(document.querySelectorAll('[data-action="pay"]'), function (b) {
            b.hidden = methods.indexOf(b.getAttribute('data-method')) === -1;
            b.disabled = over || total < 1;
        });
    }

    function afterCartChange() {
        renderCartButton();
        if (!state.cart.length) { show('menu'); return; }
        renderCart();
    }

    // ---- Betalen
    function payload(method) {
        var lines = [];
        state.cart.forEach(function (l) {
            if (l.kind === 'menu') {
                if (!l.group) { l.group = api.uuid(); }
                l.parts.forEach(function (p) {
                    lines.push({ variant_id: p.option.variant_id, quantity: l.qty, modifier_ids: p.mods.map(function (m) { return m.id; }), menu: { group: l.group, menu_id: l.menu.id, slot_id: p.slot.id } });
                });
            } else {
                lines.push({ variant_id: l.variant.id, quantity: l.qty, modifier_ids: l.mods.map(function (m) { return m.id; }) });
            }
        });
        return { uuid: api.uuid(), service_mode: state.mode, method: method, language: state.lang, lines: lines };
    }

    function pay(method) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-action="pay"]'), function (b) { b.disabled = true; });
        api.post('/api/v1/kiosk/orders', payload(method)).then(function (o) {
            state.order = o;
            $('[data-bind="pay-amount"]').textContent = euro(o.total_cents);
            $('[data-bind="pay-status"]').textContent = t('waiting');
            var qr = o.method === 'qr';
            $('[data-bind="pay-card"]').hidden = qr;
            $('[data-bind="pay-qr"]').hidden = !qr;
            if (qr) {
                $('[data-bind="qr-img"]').src = o.qr || '';
                startQrTimer();
            }
            show('paying');
            follow();
        }, function (err) {
            renderCart();
            if (err.code === 'validation_failed' || err.status === 422) {
                // Bv. net uitverkocht of prijs gewijzigd: kaart opnieuw laden.
                api.message($('[data-bind="cart-message"]'), Object.keys(err.fields || {}).map(function (k) { return err.fields[k]; })[0] || api.errorText(err));
                load();
                return;
            }
            api.message($('[data-bind="cart-message"]'), api.errorText(err));
        });
    }

    // Een QR-betaling die niet binnen 3 minuten lukt: annuleren (de klant is weg of twijfelt).
    function startQrTimer() {
        stopQrTimer();
        state.qrTimer = setTimeout(function () {
            if (state.screen === 'paying' && state.order) { state.qrExpired = true; cancelPay(); }
        }, QR_MS);
    }

    function stopQrTimer() {
        if (state.qrTimer) { clearTimeout(state.qrTimer); state.qrTimer = null; }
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
                $('[data-bind="pay-status"]').textContent = t('conn_lost');
                follow();
            });
        }, 1000);
    }

    function handle(o) {
        if (o.status === 'completed') {
            stopQrTimer();
            $('[data-bind="number"]').textContent = o.order_number;
            $('[data-bind="done-mode"]').textContent = t(o.service_mode === 'take_away' ? 'take_away' : 'eat_in');
            var receipt = state.info ? state.info.receipt : 'ok';
            $('[data-bind="done-receipt"]').textContent = t(receipt === 'error' ? 'no_receipt' : (receipt === 'none' ? 'remember' : 'take_receipt'));
            show('done');
            state.cart = [];
            setTimeout(function () { if (state.screen === 'done') { restart(); } }, DONE_MS);
            return;
        }
        if (o.problem) {
            stopQrTimer();
            $('[data-bind="problem-ref"]').textContent = t('ref') + o.uuid.slice(0, 8) + ' · ' + euro(o.total_cents);
            show('problem');
            return;
        }
        if (o.status === 'cancelled' || o.status === 'failed') {
            stopQrTimer();
            var reason = state.qrExpired ? t('qr_expired') : (o.payment && o.payment.reason && state.lang === 'nl' ? o.payment.reason : '');
            state.qrExpired = false;
            $('[data-bind="fail-text"]').textContent = t('fail', { x: reason ? ' (' + reason + ')' : '' });
            show('failed');
            touch();
            return;
        }
        if (o.status === 'paid') { $('[data-bind="pay-status"]').textContent = t('paid_wait'); }
        follow();
    }

    function cancelPay() {
        if (!state.order) { return; }
        $('[data-bind="pay-status"]').textContent = t('cancelling');
        api.post('/api/v1/kiosk/orders/' + state.order.uuid + '/cancel').then(function (o) { state.order = o; handle(o); }, function () { follow(); });
    }

    // ---- Knoppen
    Array.prototype.forEach.call(document.querySelectorAll('[data-mode]'), function (b) {
        b.addEventListener('click', function () { startOrder(b.getAttribute('data-mode')); });
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-lang]'), function (b) {
        b.addEventListener('click', function () { setLang(b.getAttribute('data-lang')); });
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-action="pay"]'), function (b) {
        b.addEventListener('click', function () { pay(b.getAttribute('data-method')); });
    });
    on('restart', restart);
    on('cart', function () { renderCart(); show('cart'); });
    on('back', function () { renderMenu(); show('menu'); });
    on('retry', function () { renderCart(); show('cart'); });
    on('cancel-pay', cancelPay);
    on('detail-close', closeDetail);
    on('detail-add', addDetail);
    on('suggest-close', closeSuggest);
    on('qty-minus', function () { if (state.detail.qty > 1) { state.detail.qty -= 1; refreshDetail(); } });
    on('qty-plus', function () { if (state.detail.qty < 20) { state.detail.qty += 1; refreshDetail(); } });
    var link = $('[data-link="koppelen"]');
    if (link) { link.setAttribute('href', api.base + '/koppelen'); }
    // Geen rechtermuisknop, geen tekst selecteren of slepen op een aanraakscherm.
    document.addEventListener('contextmenu', function (e) { e.preventDefault(); });

    api.keepAwake(true);
    load();
})();
