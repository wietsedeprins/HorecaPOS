/* HorecaPOS - catalogusbeheer (Sprint 2). Vanilla JS, alle tekst via textContent. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var S = { me: null, msg: null, data: null, tab: 'products', showArchived: false, filterCategory: '' };

    // ---------------------------------------------------------------- hulpfuncties

    function euro(cents) {
        if (cents === null || cents === undefined) { return ''; }
        var neg = cents < 0;
        var abs = Math.abs(cents);
        return (neg ? '-' : '') + Math.floor(abs / 100) + ',' + String(abs % 100).padStart(2, '0');
    }

    /** "3,50" / "3.5" / "3" -> 350; null bij ongeldige invoer (zelfde regels als de server). */
    function parseEuro(text) {
        var m = String(text).replace(/[€\s ]/g, '').match(/^(\d{1,7})(?:[.,](\d{1,2}))?$/);
        if (!m) { return null; }
        return parseInt(m[1], 10) * 100 + parseInt(((m[2] || '') + '00').slice(0, 2), 10);
    }

    function fail(err) { api.message(S.msg, api.errorText(err)); }
    function ok(text) { api.message(S.msg, text, true); }
    function body() { return document.querySelector('[data-cat-body]'); }

    function field(label, input) {
        var l = el('label', label);
        l.appendChild(input);
        return l;
    }

    function input(name, value, attrs) {
        var i = document.createElement('input');
        i.name = name;
        i.value = value === null || value === undefined ? '' : String(value);
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }

    function select(name, options, value) {
        var s = document.createElement('select');
        s.name = name;
        options.forEach(function (o) {
            var opt = el('option', o[1]);
            opt.value = o[0];
            if (String(o[0]) === String(value === null || value === undefined ? '' : value)) { opt.selected = true; }
            s.appendChild(opt);
        });
        return s;
    }

    function button(text, onClick, cls) {
        var b = el('button', text, 'btn ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function table(headers) {
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table');
        var tr = document.createElement('tr');
        headers.forEach(function (h) { tr.appendChild(el('th', h)); });
        var thead = document.createElement('thead');
        thead.appendChild(tr);
        t.appendChild(thead);
        var tb = document.createElement('tbody');
        t.appendChild(tb);
        wrap.appendChild(t);
        return { wrap: wrap, body: tb };
    }

    function row(cells) {
        var tr = document.createElement('tr');
        cells.forEach(function (c) {
            var td = document.createElement('td');
            if (c instanceof Node) { td.appendChild(c); } else { td.textContent = c === null || c === undefined ? '' : String(c); }
            tr.appendChild(td);
        });
        return tr;
    }

    function swatch(color) {
        var s = el('span', null, 'swatch');
        s.setAttribute('data-color', color || '');
        s.title = color || '';
        return s;
    }

    function paintSwatches(root) {
        // Kleuren via de CSSOM (geen inline style-attributen: CSP style-src 'self').
        Array.prototype.forEach.call(root.querySelectorAll('.swatch[data-color]'), function (s) {
            var c = s.getAttribute('data-color');
            if (/^#[0-9A-Fa-f]{6}$/.test(c)) { s.style.backgroundColor = c; }
        });
    }

    function byId(list, id) { return list.filter(function (x) { return x.id === id; })[0]; }
    function categoryName(id) { var c = byId(S.data.categories, id); return c ? c.name : '#' + id; }
    function areaName(id) { var a = id ? byId(S.data.areas, id) : null; return a ? a.name : '—'; }
    function rateLabel(l) { return { A: 'A (21 %)', B: 'B (12 %)', C: 'C (6 %)', D: 'D (0 %)' }[l] || l; }
    function taxOptions() { return S.data.tax_labels.map(function (l) { return [l, rateLabel(l)]; }); }
    function locations() { return S.me.locations.filter(function (l) { return l.permissions.indexOf('catalog.manage') !== -1; }); }

    function categoryOptions(includeEmpty, topOnly) {
        var opts = includeEmpty ? [['', '— geen —']] : [];
        S.data.categories.forEach(function (c) {
            if ((topOnly && c.parent_id !== null) || c.archived_at) { return; }
            opts.push([c.id, (c.parent_id ? categoryName(c.parent_id) + ' › ' : '') + c.name + (c.is_active ? '' : ' (inactief)')]);
        });
        return opts;
    }

    // ---------------------------------------------------------------- laden

    function reload() {
        return api.get('/api/v1/catalog/admin').then(function (d) { S.data = d; render(); }, fail);
    }

    /** Sprint 13: verwijderen (echt wissen of verbergen) of terugzetten. */
    function removeButtons(kind, item, label, archived) {
        var span = el('span');
        if (archived) {
            span.appendChild(button('Terugzetten', function () { api.post('/api/v1/catalog/' + kind + '/' + item.id + '/restore').then(function () { ok(label + ' teruggezet.'); return reload(); }, fail); }, 'btn-small'));
            return span;
        }
        span.appendChild(button('Verwijderen', function () {
            if (!window.confirm(label + ' verwijderen?\n\nNooit gebruikt: echt gewist. Al besteld of in gebruik: verborgen (terug te zetten met "Toon verwijderd"); tickets en rapporten blijven kloppen.')) { return; }
            api.post('/api/v1/catalog/' + kind + '/' + item.id + '/delete').then(function (r) { ok(label + (r.result === 'deleted' ? ' gewist.' : ' verborgen (al gebruikt).')); return reload(); }, fail);
        }, 'btn-small btn-danger'));
        return span;
    }

    function archivedToggle(b) {
        var c = input('show_archived', '', { type: 'checkbox' });
        c.checked = S.showArchived;
        c.addEventListener('change', function () { S.showArchived = c.checked; render(); });
        var l = el('label', ' Toon verwijderd', 'inline small');
        l.insertBefore(c, l.firstChild);
        b.appendChild(l);
    }

    function render() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-cat-tab]'), function (t) {
            t.classList.toggle('active', t.getAttribute('data-cat-tab') === S.tab);
        });
        var b = body();
        b.textContent = '';
        if (S.tab === 'menus' || S.tab === 'translations') {
            // Sprint 26: menu's en suggesties, vertalingen (catalogus-menus.js).
            window.HorecaCatalogMenus[S.tab](b, S.data, S.msg);
            return;
        }
        ({ products: renderProducts, categories: renderCategories, areas: renderAreas, modifiers: renderModifiers, import: renderImport })[S.tab](b);
        paintSwatches(b);
    }

    // ---------------------------------------------------------------- producten

    function renderProducts(b) {
        if (S.data.categories.length === 0) {
            b.appendChild(el('p', 'Maak eerst een categorie aan (bv. "Dranken") onder Categorieën, of gebruik Importeren.', 'muted'));
            return;
        }
        var bar = el('div', null, 'toolbar');
        var filter = select('filter', [['', 'Alle categorieën']].concat(categoryOptions(false)), S.filterCategory);
        filter.addEventListener('change', function () { S.filterCategory = filter.value; render(); });
        var archived = input('archived', '', { type: 'checkbox' });
        archived.checked = S.showArchived;
        archived.addEventListener('change', function () { S.showArchived = archived.checked; render(); });
        var archivedLabel = el('label', ' Toon verwijderd', 'inline');
        archivedLabel.insertBefore(archived, archivedLabel.firstChild);
        bar.appendChild(filter);
        bar.appendChild(archivedLabel);
        bar.appendChild(button('+ Nieuw product', function () { editProduct(null); }));
        b.appendChild(bar);

        var exempt = !!S.data.vat_exempt; // niet btw-plichtig: geen btw tonen (live-sprint)
        var t = table(exempt ? ['Product', 'Categorie', 'Varianten en prijzen', 'Afdeling', ''] : ['Product', 'Categorie', 'Varianten en prijzen', 'Btw', 'Afdeling', '']);
        S.data.products.filter(function (p) {
            return (S.showArchived || p.status === 'active') && (!S.filterCategory || String(p.category_id) === S.filterCategory);
        }).forEach(function (p) {
            var variants = p.variants.filter(function (v) { return v.status === 'active'; }).map(function (v) {
                return (v.name ? v.name + ' ' : '') + '€ ' + euro(v.price_cents) + (v.take_away_price_cents !== null ? ' (meenemen € ' + euro(v.take_away_price_cents) + ')' : '');
            }).join(' · ');
            var actions = el('span');
            actions.appendChild(button('Bewerken', function () { editProduct(p); }, 'btn-small'));
            actions.appendChild(removeButtons('products', p, p.name, p.status !== 'active'));
            var name = el('span');
            name.appendChild(swatch(p.color || (byId(S.data.categories, p.category_id) || {}).color));
            name.appendChild(document.createTextNode(' ' + p.name + (p.status === 'active' ? '' : ' (verwijderd)')));
            t.body.appendChild(row(exempt ? [name, categoryName(p.category_id), variants, areaName(p.production_area_id), actions]
                : [name, categoryName(p.category_id), variants, p.tax_label_eat_in + ' / ' + p.tax_label_take_away, areaName(p.production_area_id), actions]));
        });
        b.appendChild(t.wrap);
    }

    function editProduct(p) {
        var b = body();
        b.textContent = '';
        var isNew = !p;
        p = p || { name: '', button_label: '', description: '', category_id: S.filterCategory ? parseInt(S.filterCategory, 10) : S.data.categories[0].id, production_area_id: null,
            tax_label_eat_in: 'B', tax_label_take_away: 'C', color: null, sort_order: 0, variants: [{ id: null, name: '', price_cents: null, take_away_price_cents: null, plu: '' }], modifier_group_ids: [], allergens: [] };

        var form = el('form', null, 'form');
        form.appendChild(el('h3', isNew ? 'Nieuw product' : 'Product bewerken'));
        var grid = el('div', null, 'grid-form');
        var f = {
            name: input('name', p.name, { maxlength: 100, required: 'required' }),
            button_label: input('button_label', p.button_label, { maxlength: 30, placeholder: 'leeg = productnaam' }),
            category_id: select('category_id', categoryOptions(false), p.category_id),
            production_area_id: select('production_area_id', [['', '— geen bereiding —']].concat(S.data.areas.filter(function (a) { return !a.archived_at || a.id === p.production_area_id; }).map(function (a) { return [a.id, a.name + (a.is_active ? '' : ' (inactief)')]; })), p.production_area_id),
            tax_label_eat_in: select('tax_label_eat_in', taxOptions(), p.tax_label_eat_in),
            tax_label_take_away: select('tax_label_take_away', taxOptions(), p.tax_label_take_away),
            color: input('color', p.color || '', { maxlength: 7, placeholder: '#RRGGBB (leeg = categorie)' }),
            description: input('description', p.description, { maxlength: 500 })
        };
        grid.appendChild(field('Naam', f.name));
        grid.appendChild(field('Korte naam (knop/bon)', f.button_label));
        grid.appendChild(field('Categorie', f.category_id));
        grid.appendChild(field('Afdeling', f.production_area_id));
        if (!S.data.vat_exempt) {
            grid.appendChild(field('Btw ter plaatse', f.tax_label_eat_in));
            grid.appendChild(field('Btw meenemen', f.tax_label_take_away));
        }
        grid.appendChild(field('Knopkleur', f.color));
        grid.appendChild(field('Omschrijving', f.description));
        form.appendChild(grid);
        // Sprint 9: drankkaart (voorverkoop) en alleen tijdens evenementen.
        var tokenCard = input('is_token_card', '', { type: 'checkbox' });
        tokenCard.checked = !!p.is_token_card;
        var onlyEvents = input('only_in_events', '', { type: 'checkbox' });
        onlyEvents.checked = !!p.only_in_events;
        var club = el('div', null, 'checks');
        var l1 = el('label', ' Dit is een drankkaart (voorverkoop, geen omzet)', 'inline');
        l1.insertBefore(tokenCard, l1.firstChild);
        var l2 = el('label', ' Alleen te koop tijdens een evenement', 'inline');
        l2.insertBefore(onlyEvents, l2.firstChild);
        // Sprint 12: lidgeld (verlengt het lidmaatschap van het gekozen lid tot het einde van het seizoen).
        var membership = input('is_membership', '', { type: 'checkbox' });
        membership.checked = !!p.is_membership;
        var l3 = el('label', ' Dit is lidgeld (verlengt het lidmaatschap van het gekozen lid)', 'inline');
        l3.insertBefore(membership, l3.firstChild);
        // Sprint 13: alleen de vinkjes van functies die aan staan.
        var F = S.data.features || { tokens: true, members: true, events: true };
        if (F.tokens) { club.appendChild(l1); }
        if (F.events) { club.appendChild(l2); }
        if (F.members) { club.appendChild(l3); }
        // Sprint 14: zichtbaar op het QR-menu voor gasten (standaard aan).
        var qrMenu = input('on_qr_menu', '', { type: 'checkbox' });
        qrMenu.checked = p.on_qr_menu === undefined ? true : !!p.on_qr_menu;
        var l4 = el('label', ' Op het QR-menu (gasten kunnen het zelf bestellen)', 'inline');
        l4.insertBefore(qrMenu, l4.firstChild);
        club.appendChild(l4);
        // Sprint 23: waarborgartikel (beker, fles, bak): geen omzet, btw D, gast krijgt het terug.
        var deposit = input('is_deposit', '', { type: 'checkbox' });
        deposit.checked = !!p.is_deposit;
        var l5 = el('label', ' Dit is een waarborg (bv. beker, fles, bak leeggoed; geen omzet)', 'inline');
        l5.insertBefore(deposit, l5.firstChild);
        club.appendChild(l5);
        // Sprint 25: kiosk (zelf bestellen) en alcohol (dan nooit op de kiosk: geen leeftijdscontrole).
        var kiosk = input('on_kiosk', '', { type: 'checkbox' });
        kiosk.checked = !!p.on_kiosk;
        var alcohol = input('contains_alcohol', '', { type: 'checkbox' });
        alcohol.checked = !!p.contains_alcohol;
        var l6 = el('label', ' Op de kiosk (klanten bestellen en betalen het zelf)', 'inline');
        l6.insertBefore(kiosk, l6.firstChild);
        var l7 = el('label', ' Bevat alcohol (komt nooit op de kiosk)', 'inline');
        l7.insertBefore(alcohol, l7.firstChild);
        function kioskRules() {
            var blocked = alcohol.checked || deposit.checked || tokenCard.checked || membership.checked;
            if (blocked) { kiosk.checked = false; }
            kiosk.disabled = blocked;
        }
        [alcohol, deposit, tokenCard, membership].forEach(function (c) { c.addEventListener('change', kioskRules); });
        kioskRules();
        club.appendChild(l7);
        club.appendChild(l6);
        form.appendChild(club);
        // Sprint 25: foto (voor de kiosk), max. 500 kB.
        if (!isNew) {
            var photo = el('div', null, 'product-photo');
            var version = (S.data.image_versions || {})[p.id];
            var img = el('img', null, 'product-photo-img');
            img.alt = '';
            img.hidden = !version;
            if (version) { img.src = api.base + '/api/v1/catalog/products/' + p.id + '/image?v=' + version; }
            var file = input('photo', '', { type: 'file', accept: 'image/jpeg,image/png,image/webp' });
            file.setAttribute('aria-label', 'Foto kiezen');
            var removeBtn = button('Foto wissen', function () {
                api.put('/api/v1/catalog/products/' + p.id + '/image', { image: null }).then(function () {
                    S.data.image_versions[p.id] = undefined; img.hidden = true; removeBtn.hidden = true; ok('Foto gewist.');
                }, fail);
            }, 'btn-small btn-secondary');
            removeBtn.hidden = !version;
            file.addEventListener('change', function () {
                var f0 = file.files && file.files[0];
                if (!f0) { return; }
                if (f0.size > 512000) { api.message(S.msg, 'De foto is groter dan 500 kB. Verklein ze eerst (bv. 800 × 800 pixels).'); file.value = ''; return; }
                var rd = new FileReader();
                rd.onload = function () {
                    api.put('/api/v1/catalog/products/' + p.id + '/image', { image: String(rd.result) }).then(function (d) {
                        S.data.image_versions = S.data.image_versions || {};
                        S.data.image_versions[p.id] = d.image_version;
                        img.src = api.base + '/api/v1/catalog/products/' + p.id + '/image?v=' + d.image_version;
                        img.hidden = false; removeBtn.hidden = false; file.value = ''; ok('Foto bewaard.');
                    }, fail);
                };
                rd.readAsDataURL(f0);
            });
            photo.appendChild(el('span', 'Foto (voor de kiosk; JPEG, PNG of WebP, max. 500 kB)', 'label-text'));
            photo.appendChild(img);
            photo.appendChild(file);
            photo.appendChild(removeBtn);
            form.appendChild(photo);
        }
        form.appendChild(el('p', 'Typisch: gerecht B / C, frisdrank A / C, alcohol A / A. Laat de tarieven bevestigen door je boekhouder.', 'muted'));

        // Varianten
        form.appendChild(el('h4', S.data.vat_exempt ? 'Varianten en prijzen' : 'Varianten en prijzen (incl. btw)'));
        var memberCol = !!S.data.member_prices;
        var tokenCol = !(S.data.features && S.data.features.tokens === false);
        // Sprint 23: waarborg die automatisch mee op de rekening komt (bv. beker bij een pint).
        var depositOptions = [['', '— geen —']];
        S.data.products.forEach(function (dp) {
            if (!dp.is_deposit || dp.status !== 'active' || dp.id === p.id) { return; }
            dp.variants.forEach(function (dv) {
                if (dv.status === 'active') { depositOptions.push([dv.id, dp.name + (dv.name ? ' ' + dv.name : '') + ' (€ ' + euro(dv.price_cents) + ')']); }
            });
        });
        var depositCol = depositOptions.length > 1 && !p.is_deposit;
        var vt = table(['Naam (bv. 25 cl)', 'Prijs ter plaatse', 'Prijs meenemen (optioneel)'].concat(memberCol ? ['Ledenprijs'] : []).concat(tokenCol ? ['Vakjes (drankkaart)'] : []).concat(depositCol ? ['Waarborg erbij', 'Aantal'] : []).concat(['PLU (optioneel)', '']));
        var variantRows = [];
        function addVariant(v) {
            var r = { id: v.id, name: input('v_name', v.name, { maxlength: 40 }), price: input('v_price', euro(v.price_cents), { inputmode: 'decimal', placeholder: '3,50' }),
                ta: input('v_ta', euro(v.take_away_price_cents), { inputmode: 'decimal' }), plu: input('v_plu', v.plu, { maxlength: 20 }),
                member: input('v_member', euro(v.member_price_cents), { inputmode: 'decimal' }),
                tokens: input('v_tokens', v.token_count ? String(v.token_count) : '', { inputmode: 'numeric', placeholder: 'bv. 2' }),
                deposit: select('v_deposit', depositOptions, v.deposit_variant_id || ''),
                depositQty: input('v_deposit_qty', v.deposit_variant_id ? String(v.deposit_qty || 1) : '1', { inputmode: 'numeric', size: 3 }) };
            r.deposit.setAttribute('aria-label', 'Waarborg erbij');
            r.depositQty.setAttribute('aria-label', 'Aantal waarborgen');
            var tr = row([r.name, r.price, r.ta].concat(memberCol ? [r.member] : []).concat(tokenCol ? [r.tokens] : []).concat(depositCol ? [r.deposit, r.depositQty] : []).concat([r.plu, button('✕', function () {
                if (variantRows.length > 1) { variantRows.splice(variantRows.indexOf(r), 1); tr.remove(); }
            }, 'btn-small btn-secondary')]));
            r.tr = tr;
            variantRows.push(r);
            vt.body.appendChild(tr);
        }
        p.variants.filter(function (v) { return v.status !== 'archived'; }).forEach(addVariant);
        form.appendChild(vt.wrap);
        form.appendChild(button('+ Variant', function () { addVariant({ id: null, name: '', price_cents: null, take_away_price_cents: null, plu: '', member_price_cents: null, token_count: null }); }, 'btn-small btn-secondary'));

        // Extra-groepen
        var groupBoxes = [];
        if (S.data.modifier_groups.length) {
            form.appendChild(el('h4', 'Extra\'s'));
            var gwrap = el('div', null, 'checks');
            S.data.modifier_groups.filter(function (g) { return !g.archived_at || p.modifier_group_ids.indexOf(g.id) !== -1; }).forEach(function (g) {
                var c = input('group', '', { type: 'checkbox' });
                c.checked = p.modifier_group_ids.indexOf(g.id) !== -1;
                c.value = g.id;
                groupBoxes.push(c);
                var l = el('label', ' ' + g.name + (g.is_active ? '' : ' (inactief)'), 'inline');
                l.insertBefore(c, l.firstChild);
                gwrap.appendChild(l);
            });
            form.appendChild(gwrap);
        }

        // Allergenen
        form.appendChild(el('h4', 'Allergenen'));
        var aw = el('div', null, 'allergen-grid');
        var allergenSelects = {};
        var current = {};
        p.allergens.forEach(function (a) { current[a.allergen] = a.level; });
        Object.keys(S.data.allergens).forEach(function (code) {
            var s = select('a_' + code, [['', '—'], ['contains', 'bevat'], ['may_contain', 'kan sporen bevatten']], current[code] || '');
            allergenSelects[code] = s;
            aw.appendChild(field(S.data.allergens[code].nl, s));
        });
        form.appendChild(aw);

        var actions = el('p', null, 'toolbar');
        var save = el('button', 'Opslaan', 'btn');
        save.type = 'submit';
        actions.appendChild(save);
        actions.appendChild(button('Annuleren', function () { render(); }, 'btn-secondary'));
        form.appendChild(actions);

        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var variants = [];
            for (var i = 0; i < variantRows.length; i++) {
                var r = variantRows[i];
                var price = parseEuro(r.price.value);
                var ta = r.ta.value.trim() === '' ? null : parseEuro(r.ta.value);
                if (price === null || (r.ta.value.trim() !== '' && ta === null)) {
                    api.message(S.msg, 'Ongeldige prijs bij variant ' + (i + 1) + ' (gebruik bv. 3,50).');
                    return;
                }
                var mp = r.member.value.trim() === '' ? null : parseEuro(r.member.value);
                var tk = r.tokens.value.trim() === '' ? null : parseInt(r.tokens.value, 10);
                if ((r.member.value.trim() !== '' && mp === null) || (tk !== null && (isNaN(tk) || tk < 1 || tk > 1000))) {
                    api.message(S.msg, 'Ongeldige ledenprijs of aantal vakjes bij variant ' + (i + 1) + '.');
                    return;
                }
                var dv = depositCol && r.deposit.value ? parseInt(r.deposit.value, 10) : null;
                var dq = dv ? parseInt(r.depositQty.value, 10) : null;
                if (dv && (isNaN(dq) || dq < 1 || dq > 99)) {
                    api.message(S.msg, 'Ongeldig aantal waarborgen bij variant ' + (i + 1) + ' (1 tot 99).');
                    return;
                }
                variants.push({ id: r.id || undefined, name: r.name.value.trim() || null, price_cents: price, take_away_price_cents: ta, plu: r.plu.value.trim() || null,
                    member_price_cents: mp, token_count: tk, deposit_variant_id: dv, deposit_qty: dq });
            }
            var payload = {
                name: f.name.value, button_label: f.button_label.value || null, description: f.description.value || null,
                category_id: parseInt(f.category_id.value, 10),
                production_area_id: f.production_area_id.value ? parseInt(f.production_area_id.value, 10) : null,
                tax_label_eat_in: f.tax_label_eat_in.value, tax_label_take_away: f.tax_label_take_away.value,
                is_token_card: tokenCard.checked, only_in_events: onlyEvents.checked, is_membership: membership.checked, on_qr_menu: qrMenu.checked, is_deposit: deposit.checked,
                on_kiosk: kiosk.checked, contains_alcohol: alcohol.checked,
                color: f.color.value.trim() || null, sort_order: p.sort_order || 0,
                variants: variants,
                modifier_group_ids: groupBoxes.filter(function (c) { return c.checked; }).map(function (c) { return parseInt(c.value, 10); }),
                allergens: Object.keys(allergenSelects).filter(function (k) { return allergenSelects[k].value; }).map(function (k) { return { allergen: k, level: allergenSelects[k].value }; })
            };
            var req = isNew ? api.post('/api/v1/catalog/products', payload) : api.put('/api/v1/catalog/products/' + p.id, payload);
            req.then(function () { ok('Product opgeslagen.'); return reload(); }, fail);
        });
        b.appendChild(form);

        // Per vestiging (alleen bestaande varianten)
        var existing = p.variants.filter(function (v) { return v.id && v.status === 'active'; });
        if (!isNew && existing.length && locations().length) {
            var box = el('div', null, 'form');
            box.appendChild(el('h4', 'Per vestiging: afwijkende prijs en uitverkocht'));
            var lt = table(['Vestiging', 'Variant', 'Afwijkende prijs (leeg = standaard)', 'Uitverkocht', '']);
            locations().forEach(function (loc) {
                existing.forEach(function (v) {
                    var s = v.location_settings.filter(function (x) { return x.location_id === loc.id; })[0] || { price_cents: null, is_available: true };
                    var priceIn = input('lp', euro(s.price_cents), { inputmode: 'decimal' });
                    var soldOut = input('so', '', { type: 'checkbox' });
                    soldOut.checked = !s.is_available;
                    lt.body.appendChild(row([loc.name, v.name || p.name, priceIn, soldOut, button('Bewaren', function () {
                        var price = priceIn.value.trim() === '' ? null : parseEuro(priceIn.value);
                        if (priceIn.value.trim() !== '' && price === null) { api.message(S.msg, 'Ongeldige prijs.'); return; }
                        api.put('/api/v1/catalog/variants/' + v.id + '/locations/' + loc.id, { price_cents: price, is_available: !soldOut.checked })
                            .then(function () { ok('Bewaard voor ' + loc.name + '.'); return api.get('/api/v1/catalog/admin').then(function (d) { S.data = d; }); }, fail);
                    }, 'btn-small')]));
                });
            });
            box.appendChild(lt.wrap);
            b.appendChild(box);
        }
        f.name.focus();
    }

    // ---------------------------------------------------------------- categorieën

    function renderCategories(b) {
        var t = table(['', 'Naam', 'Hoofdcategorie', 'Actief', '']);
        var editing = null;
        var form = el('form', null, 'form grid-form');
        var name = input('name', '', { maxlength: 60, required: 'required' });
        var parent = select('parent_id', categoryOptions(true, true), '');
        var color = input('color', '#14532D', { maxlength: 7 });
        var active = input('is_active', '', { type: 'checkbox' });
        active.checked = true;
        var title = el('h3', 'Nieuwe categorie');
        form.appendChild(field('Naam', name));
        form.appendChild(field('Hoofdcategorie (optioneel)', parent));
        form.appendChild(field('Kleur (#RRGGBB)', color));
        var activeLabel = el('label', ' Actief', 'inline');
        activeLabel.insertBefore(active, activeLabel.firstChild);
        form.appendChild(activeLabel);
        var save = el('button', 'Opslaan', 'btn');
        save.type = 'submit';
        form.appendChild(save);

        archivedToggle(b);
        S.data.categories.filter(function (c) { return S.showArchived || !c.archived_at; }).forEach(function (c) {
            var acts = el('span', null, 'actions');
            t.body.appendChild(row([swatch(c.color), c.name, c.parent_id ? categoryName(c.parent_id) : '—', c.archived_at ? 'verwijderd' : (c.is_active ? 'ja' : 'nee'), acts]));
            acts.appendChild(removeButtons('categories', c, 'Categorie "' + c.name + '"', !!c.archived_at));
            if (c.archived_at) { return; }
            acts.insertBefore(button('Bewerken', function () {
                editing = c;
                title.textContent = 'Categorie bewerken';
                name.value = c.name;
                parent.value = c.parent_id || '';
                color.value = c.color;
                active.checked = c.is_active;
                name.focus();
            }, 'btn-small'), acts.firstChild);
        });
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var payload = { name: name.value, parent_id: parent.value ? parseInt(parent.value, 10) : null, color: color.value, is_active: active.checked };
            (editing ? api.put('/api/v1/catalog/categories/' + editing.id, payload) : api.post('/api/v1/catalog/categories', payload))
                .then(function () { ok('Categorie opgeslagen.'); return reload(); }, fail);
        });
        b.appendChild(t.wrap);
        b.appendChild(title);
        b.appendChild(form);
    }

    // ---------------------------------------------------------------- afdelingen

    function renderAreas(b) {
        b.appendChild(el('p', 'Afdelingen bepalen later naar welk keukenscherm of welke printer een product gaat.', 'muted'));
        var t = table(['Naam', 'Actief', '']);
        archivedToggle(b);
        S.data.areas.filter(function (a) { return S.showArchived || !a.archived_at; }).forEach(function (a) {
            var acts = el('span', null, 'actions');
            if (!a.archived_at) {
                acts.appendChild(button(a.is_active ? 'Deactiveren' : 'Activeren', function () {
                    api.put('/api/v1/catalog/areas/' + a.id, { name: a.name, sort_order: a.sort_order, is_active: !a.is_active }).then(reload, fail);
                }, 'btn-small btn-secondary'));
            }
            acts.appendChild(removeButtons('areas', a, 'Afdeling "' + a.name + '"', !!a.archived_at));
            t.body.appendChild(row([a.name, a.archived_at ? 'verwijderd' : (a.is_active ? 'ja' : 'nee'), acts]));
        });
        b.appendChild(t.wrap);
        var form = el('form', null, 'form grid-form');
        var name = input('name', '', { maxlength: 50, required: 'required', placeholder: 'bv. Dessert' });
        form.appendChild(field('Nieuwe afdeling', name));
        var save = el('button', 'Toevoegen', 'btn');
        save.type = 'submit';
        form.appendChild(save);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            api.post('/api/v1/catalog/areas', { name: name.value, sort_order: S.data.areas.length + 1 }).then(function () { ok('Afdeling toegevoegd.'); return reload(); }, fail);
        });
        b.appendChild(form);
    }

    // ---------------------------------------------------------------- extra's

    function renderModifiers(b) {
        b.appendChild(el('p', 'Voorbeelden: "Cuisson" (verplicht 1 keuze), "Saus" (0–1), "Extra\'s" (0–5, met meerprijs). Koppel groepen aan producten bij het bewerken van een product.', 'muted'));
        var t = table(['Groep', 'Keuzes', 'Min–max', 'Actief', '']);
        archivedToggle(b);
        S.data.modifier_groups.filter(function (g) { return S.showArchived || !g.archived_at; }).forEach(function (g) {
            var names = g.modifiers.filter(function (m) { return m.status === 'active'; }).map(function (m) {
                return m.name + (m.price_delta_cents ? ' (+€ ' + euro(m.price_delta_cents) + ')' : '');
            }).join(', ');
            var acts = el('span', null, 'actions');
            if (!g.archived_at) { acts.appendChild(button('Bewerken', function () { editGroup(g); }, 'btn-small')); }
            acts.appendChild(removeButtons('modifier-groups', g, 'Groep "' + g.name + '"', !!g.archived_at));
            t.body.appendChild(row([g.name, names, g.min_select + '–' + g.max_select, g.archived_at ? 'verwijderd' : (g.is_active ? 'ja' : 'nee'), acts]));
        });
        b.appendChild(t.wrap);
        b.appendChild(button('+ Nieuwe groep', function () { editGroup(null); }));
    }

    function editGroup(g) {
        var b = body();
        b.textContent = '';
        var isNew = !g;
        g = g || { name: '', prompt: '', min_select: 0, max_select: 1, sort_order: 0, is_active: true, modifiers: [{ id: null, name: '', price_delta_cents: 0, allergens: [], status: 'active' }] };
        var form = el('form', null, 'form');
        form.appendChild(el('h3', isNew ? 'Nieuwe extra-groep' : 'Extra-groep bewerken'));
        var grid = el('div', null, 'grid-form');
        var name = input('name', g.name, { maxlength: 60, required: 'required' });
        var prompt = input('prompt', g.prompt, { maxlength: 60, placeholder: 'Vraag op de kassa' });
        var min = input('min', g.min_select, { type: 'number', min: 0, max: 20 });
        var max = input('max', g.max_select, { type: 'number', min: 1, max: 20 });
        var active = input('active', '', { type: 'checkbox' });
        active.checked = g.is_active;
        grid.appendChild(field('Naam', name));
        grid.appendChild(field('Vraag (optioneel)', prompt));
        grid.appendChild(field('Minimum keuzes', min));
        grid.appendChild(field('Maximum keuzes', max));
        var activeLabel = el('label', ' Actief', 'inline');
        activeLabel.insertBefore(active, activeLabel.firstChild);
        grid.appendChild(activeLabel);
        form.appendChild(grid);

        var mt = table(['Keuze', 'Meerprijs', 'Allergenen (Ctrl/⌘ voor meerdere)', '']);
        var rows = [];
        function addRow(m) {
            var allergens = document.createElement('select');
            allergens.multiple = true;
            allergens.size = 3;
            var has = (m.allergens || []).map(function (a) { return a.allergen; });
            Object.keys(S.data.allergens).forEach(function (code) {
                var o = el('option', S.data.allergens[code].nl);
                o.value = code;
                o.selected = has.indexOf(code) !== -1;
                allergens.appendChild(o);
            });
            var r = { id: m.id, name: input('m_name', m.name, { maxlength: 60 }), price: input('m_price', euro(m.price_delta_cents), { inputmode: 'decimal', placeholder: '0,00' }), allergens: allergens };
            var tr = row([r.name, r.price, allergens, button('✕', function () {
                if (rows.length > 1) { rows.splice(rows.indexOf(r), 1); tr.remove(); }
            }, 'btn-small btn-secondary')]);
            rows.push(r);
            mt.body.appendChild(tr);
        }
        g.modifiers.filter(function (m) { return m.status === 'active'; }).forEach(addRow);
        form.appendChild(el('h4', 'Keuzes'));
        form.appendChild(mt.wrap);
        form.appendChild(button('+ Keuze', function () { addRow({ id: null, name: '', price_delta_cents: 0, allergens: [] }); }, 'btn-small btn-secondary'));

        var actions = el('p', null, 'toolbar');
        var save = el('button', 'Opslaan', 'btn');
        save.type = 'submit';
        actions.appendChild(save);
        actions.appendChild(button('Annuleren', function () { render(); }, 'btn-secondary'));
        form.appendChild(actions);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var modifiers = [];
            for (var i = 0; i < rows.length; i++) {
                var price = rows[i].price.value.trim() === '' ? 0 : parseEuro(rows[i].price.value);
                if (price === null) { api.message(S.msg, 'Ongeldige meerprijs bij keuze ' + (i + 1) + '.'); return; }
                modifiers.push({ id: rows[i].id || undefined, name: rows[i].name.value, price_delta_cents: price,
                    allergens: Array.prototype.filter.call(rows[i].allergens.options, function (o) { return o.selected; }).map(function (o) { return { allergen: o.value, level: 'contains' }; }) });
            }
            var payload = { name: name.value, prompt: prompt.value || null, min_select: parseInt(min.value, 10) || 0, max_select: parseInt(max.value, 10) || 1,
                sort_order: g.sort_order, is_active: active.checked, modifiers: modifiers };
            (isNew ? api.post('/api/v1/catalog/modifier-groups', payload) : api.put('/api/v1/catalog/modifier-groups/' + g.id, payload))
                .then(function () { ok('Extra-groep opgeslagen.'); return reload(); }, fail);
        });
        b.appendChild(form);
        name.focus();
    }

    // ---------------------------------------------------------------- import

    var EXAMPLE = 'categorie;product;variant;prijs;prijs_meenemen;btw_ter_plaatse;btw_meenemen;afdeling;plu\n'
        + 'Dranken;Cola;;2,80;;A;C;Bar;\n'
        + 'Dranken;Pils;25 cl;3,00;;A;A;Bar;\n'
        + 'Dranken;Pils;33 cl;4,00;;A;A;Bar;\n'
        + 'Eten;Croque monsieur;;8,50;8,00;B;C;Keuken;\n';
    var EXAMPLE_EXEMPT = 'categorie;product;variant;prijs;prijs_meenemen;afdeling;plu\n'
        + 'Dranken;Cola;;2,00;;Bar;\n'
        + 'Dranken;Pils;25 cl;2,00;;Bar;\n'
        + 'Dranken;Pils;33 cl;3,00;;Bar;\n'
        + 'Eten;Croque monsieur;;6,00;;Keuken;\n';
    function example() { return S.data.vat_exempt ? EXAMPLE_EXEMPT : EXAMPLE; }

    function renderImport(b) {
        b.appendChild(el('p', 'Plak een CSV-lijst of kies een bestand (Excel/Numbers: "Exporteer als CSV"). Eerst wordt alles gecontroleerd; er wordt pas iets opgeslagen als élke regel klopt.', 'muted'));
        var file = input('file', '', { type: 'file', accept: '.csv,text/csv,text/plain' });
        var area = document.createElement('textarea');
        area.rows = 10;
        area.className = 'csv-input';
        area.placeholder = example();
        var result = el('div');
        var importBtn = button('Importeren', function () { send(false); });
        importBtn.disabled = true;
        file.addEventListener('change', function () {
            if (!file.files[0]) { return; }
            var reader = new FileReader();
            reader.onload = function () { area.value = String(reader.result); importBtn.disabled = true; };
            reader.readAsText(file.files[0]);
        });
        area.addEventListener('input', function () { importBtn.disabled = true; });

        function send(dryRun) {
            api.post('/api/v1/catalog/import', { csv: area.value, dry_run: dryRun }).then(function (r) {
                result.textContent = '';
                var s = r.summary || {};
                result.appendChild(el('p', (r.imported ? 'Geïmporteerd: ' : 'Controle: ') + (s.products || 0) + ' producten, ' + (s.variants || 0) + ' varianten, '
                    + (s.new_categories || 0) + ' nieuwe categorieën, ' + (s.new_areas || 0) + ' nieuwe afdelingen.', r.valid ? 'alert alert-ok' : 'alert'));
                if (r.errors.length) {
                    var ul = document.createElement('ul');
                    r.errors.forEach(function (e) { ul.appendChild(el('li', (e.line ? 'Regel ' + e.line + ': ' : '') + e.message)); });
                    result.appendChild(ul);
                }
                importBtn.disabled = !(r.valid && dryRun);
                if (r.imported) {
                    // Herladen tekent het tabblad opnieuw: meld het resultaat in de algemene berichtbalk.
                    reload().then(function () {
                        ok('Geïmporteerd: ' + (s.products || 0) + ' producten, ' + (s.variants || 0) + ' varianten, '
                            + (s.new_categories || 0) + ' nieuwe categorieën, ' + (s.new_areas || 0) + ' nieuwe afdelingen.');
                    });
                }
            }, fail);
        }

        b.appendChild(field('Bestand', file));
        b.appendChild(field('Of plak hier', area));
        var bar = el('p', null, 'toolbar');
        bar.appendChild(button('Voorbeeld invullen', function () { area.value = example(); importBtn.disabled = true; }, 'btn-secondary'));
        bar.appendChild(button('Controleren', function () { send(true); }));
        bar.appendChild(importBtn);
        b.appendChild(bar);
        b.appendChild(result);
        b.appendChild(el('p', S.data.vat_exempt
            ? 'Kolommen: categorie, product, variant, prijs, prijs_meenemen, afdeling, plu. Meerdere regels met dezelfde categorie en product worden varianten. Btw-kolommen mogen er staan, maar worden genegeerd (niet btw-plichtig).'
            : 'Kolommen: categorie, product, variant, prijs, prijs_meenemen, btw_ter_plaatse (A/B/C/D), btw_meenemen, afdeling, plu. Meerdere regels met dezelfde categorie en product worden varianten.', 'muted'));
    }

    // ---------------------------------------------------------------- start

    Array.prototype.forEach.call(document.querySelectorAll('[data-cat-tab]'), function (t) {
        t.addEventListener('click', function () { S.tab = t.getAttribute('data-cat-tab'); api.message(S.msg, ''); if (S.data) { render(); } });
    });

    window.HorecaCatalog = {
        open: function (me, msg) { S.me = me; S.msg = msg; return reload(); },
        parseEuro: parseEuro,
        euro: euro
    };
})();
