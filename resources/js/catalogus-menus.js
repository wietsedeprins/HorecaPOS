/* HorecaPOS - Beheer → Catalogus (Sprint 26): menu's met een eigen prijs, suggesties op de kiosk en vertalingen (FR/EN).
   Gebruikt dezelfde hulpfuncties als catalogus.js via window.HorecaCatalog. Alle tekst via textContent. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var S = { msg: null, catalog: null, menus: null, suggestions: {}, items: null, kioskOnly: true };

    function cat() { return window.HorecaCatalog; }
    function fail(err) { api.message(S.msg, api.errorText(err)); }
    function ok(text) { api.message(S.msg, text, true); }

    function button(text, onClick, cls) {
        var b = el('button', text, 'btn ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function input(value, attrs) {
        var i = document.createElement('input');
        i.value = value === null || value === undefined ? '' : String(value);
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }

    function field(label, node, hint) {
        var l = el('label', label);
        l.appendChild(node);
        if (hint) { l.appendChild(el('span', hint, 'muted small')); }
        return l;
    }

    function check(label, checked) {
        var c = input('', { type: 'checkbox' });
        c.checked = !!checked;
        var l = el('label', ' ' + label, 'inline');
        l.insertBefore(c, l.firstChild);
        return { box: c, label: l };
    }

    function select(options, value) {
        var s = document.createElement('select');
        options.forEach(function (o) {
            var opt = el('option', o[1]);
            opt.value = o[0];
            if (String(o[0]) === String(value)) { opt.selected = true; }
            s.appendChild(opt);
        });
        return s;
    }

    function euroText(c) { return c === null || c === undefined ? '' : cat().euro(c); }

    /** Alle actieve varianten om in een menu te kiezen: "Product (variant) € 3,50". */
    function variantOptions() {
        var out = [['', '— kies —']];
        S.catalog.products.filter(function (p) { return p.status === 'active' && !p.is_deposit && !p.is_token_card && !p.is_membership; }).forEach(function (p) {
            p.variants.filter(function (v) { return v.status === 'active'; }).forEach(function (v) {
                out.push([v.id, p.name + (v.name ? ' ' + v.name : '') + ' · € ' + cat().euro(v.price_cents) + (p.contains_alcohol ? ' (alcohol)' : '')]);
            });
        });
        return out;
    }

    function categoryOptions() {
        return S.catalog.categories.filter(function (c) { return !c.archived_at; }).map(function (c) { return [c.id, c.name]; });
    }

    // ================================================================ menu's

    function loadMenus() {
        return api.get('/api/v1/catalog/menus').then(function (d) { S.menus = d.menus; S.suggestions = d.suggestions || {}; });
    }

    function renderMenus(b, catalog, msg) {
        S.catalog = catalog;
        S.msg = msg;
        b.appendChild(el('p', 'Laden…', 'muted'));
        loadMenus().then(function () { drawMenus(b); }, fail);
    }

    function drawMenus(b) {
        b.textContent = '';
        b.appendChild(el('p', 'Een menu is een vaste combinatie met een eigen prijs, bv. burger + frieten + drank voor € 12,00. Per onderdeel kies je welke producten mogen, eventueel met een meerprijs. '
            + 'Aan de kassa en op de kiosk verschijnt het menu als tegel; in de keuken, de voorraad en de rapporten blijven het gewone producten. De korting wordt verdeeld over de onderdelen.', 'muted'));
        var bar = el('div', null, 'toolbar');
        bar.appendChild(button('+ Nieuw menu', function () { editMenu(b, null); }));
        b.appendChild(bar);
        if (!S.menus.length) {
            b.appendChild(el('p', 'Nog geen menu\'s.', 'muted'));
        } else {
            var wrap = el('div', null, 'table-wrap');
            var t = el('table', null, 'table');
            var head = el('tr');
            ['Menu', 'Prijs', 'Onderdelen', 'Kiosk', ''].forEach(function (h) { head.appendChild(el('th', h)); });
            var thead = el('thead');
            thead.appendChild(head);
            t.appendChild(thead);
            var tb = el('tbody');
            S.menus.forEach(function (m) {
                var tr = el('tr');
                tr.appendChild(el('td', m.name + (m.status === 'active' ? '' : ' (gearchiveerd)')));
                tr.appendChild(el('td', '€ ' + euroText(m.price_cents) + (m.take_away_price_cents !== null ? ' (meenemen € ' + euroText(m.take_away_price_cents) + ')' : '')));
                tr.appendChild(el('td', m.slots.map(function (s) { return s.name + ' (' + s.options.length + ')'; }).join(' · ')));
                tr.appendChild(el('td', m.on_kiosk ? 'ja' : '—'));
                var td = el('td');
                td.appendChild(button('Bewerken', function () { editMenu(b, m); }, 'btn-small'));
                if (m.status === 'active') {
                    td.appendChild(button('Archiveren', function () {
                        api.post('/api/v1/catalog/menus/' + m.id + '/archive').then(function () { ok('Menu gearchiveerd: het staat niet meer op de kassa en de kiosk.'); return loadMenus().then(function () { drawMenus(b); }); }, fail);
                    }, 'btn-small btn-secondary'));
                } else {
                    td.appendChild(button('Terugzetten', function () {
                        api.post('/api/v1/catalog/menus/' + m.id + '/restore').then(function () { ok('Menu teruggezet.'); return loadMenus().then(function () { drawMenus(b); }); }, fail);
                    }, 'btn-small'));
                }
                td.appendChild(button('Verwijderen', function () {
                    if (!window.confirm('Menu "' + m.name + '" verwijderen? Dat kan alleen als het nooit verkocht werd; anders archiveer je het.')) { return; }
                    api.post('/api/v1/catalog/menus/' + m.id + '/delete').then(function () { ok('Menu verwijderd.'); return loadMenus().then(function () { drawMenus(b); }); }, fail);
                }, 'btn-small btn-danger'));
                tr.appendChild(td);
                tb.appendChild(tr);
            });
            t.appendChild(tb);
            wrap.appendChild(t);
            b.appendChild(wrap);
        }
        drawSuggestions(b);
    }

    function editMenu(b, m) {
        b.textContent = '';
        var isNew = !m;
        m = m || { name: '', description: '', category_id: (categoryOptions()[0] || [''])[0], price_cents: null, take_away_price_cents: null, on_kiosk: false, sort_order: 0,
            slots: [{ name: 'Hoofdgerecht', options: [] }, { name: 'Drank', options: [] }] };
        var slots = m.slots.map(function (s) { return { name: s.name, options: s.options.map(function (o) { return { variant_id: o.variant_id, extra_cents: o.extra_cents }; }) }; });
        var form = el('form', null, 'form');
        form.appendChild(el('h3', isNew ? 'Nieuw menu' : 'Menu bewerken'));
        var grid = el('div', null, 'grid-form');
        var f = {
            name: input(m.name, { maxlength: 60, required: 'required', placeholder: 'bv. Burgermenu' }),
            category: select(categoryOptions(), m.category_id),
            price: input(m.price_cents !== null ? cat().euro(m.price_cents) : '', { inputmode: 'decimal', required: 'required', placeholder: '12,00' }),
            takeAway: input(m.take_away_price_cents !== null ? cat().euro(m.take_away_price_cents) : '', { inputmode: 'decimal', placeholder: 'leeg = zelfde prijs' }),
            description: input(m.description || '', { maxlength: 255 }),
            sort: input(m.sort_order, { type: 'number', min: 0, max: 65535 })
        };
        grid.appendChild(field('Naam', f.name));
        grid.appendChild(field('Categorie (tegel op kassa en kiosk)', f.category));
        grid.appendChild(field('Menuprijs', f.price));
        grid.appendChild(field('Menuprijs meenemen', f.takeAway));
        grid.appendChild(field('Omschrijving (kiosk)', f.description));
        grid.appendChild(field('Volgorde', f.sort));
        form.appendChild(grid);
        var kiosk = check('Op de kiosk (geen alcohol, waarborg, drankkaart of lidgeld in het menu)', m.on_kiosk);
        form.appendChild(kiosk.label);

        var slotBox = el('div', null, 'menu-slots');
        var opts = variantOptions();
        function drawSlots() {
            slotBox.textContent = '';
            slots.forEach(function (s, i) {
                var fs = el('fieldset', null, 'menu-slot');
                fs.appendChild(el('legend', 'Onderdeel ' + (i + 1)));
                var name = input(s.name, { maxlength: 40, placeholder: 'bv. Bijgerecht' });
                name.addEventListener('input', function () { s.name = name.value; });
                fs.appendChild(field('Naam van het onderdeel', name));
                s.options.forEach(function (o, j) {
                    var row = el('div', null, 'toolbar');
                    var sel = select(opts, o.variant_id || '');
                    sel.setAttribute('aria-label', 'Product ' + (j + 1));
                    sel.addEventListener('change', function () { o.variant_id = sel.value ? parseInt(sel.value, 10) : null; });
                    var extra = input(o.extra_cents ? cat().euro(o.extra_cents) : '', { inputmode: 'decimal', placeholder: 'meerprijs 0,00', size: 8 });
                    extra.setAttribute('aria-label', 'Meerprijs ' + (j + 1));
                    extra.addEventListener('input', function () { o.extra_text = extra.value; });
                    row.appendChild(sel);
                    row.appendChild(extra);
                    row.appendChild(button('✕', function () { s.options.splice(j, 1); drawSlots(); }, 'btn-small btn-secondary'));
                    fs.appendChild(row);
                });
                var bar = el('div', null, 'toolbar');
                bar.appendChild(button('+ Product', function () { s.options.push({ variant_id: null, extra_cents: 0 }); drawSlots(); }, 'btn-small'));
                if (slots.length > 2) { bar.appendChild(button('Onderdeel weg', function () { slots.splice(i, 1); drawSlots(); }, 'btn-small btn-danger')); }
                fs.appendChild(bar);
                slotBox.appendChild(fs);
            });
            if (slots.length < 6) {
                slotBox.appendChild(button('+ Onderdeel', function () { slots.push({ name: '', options: [] }); drawSlots(); }, 'btn-secondary'));
            }
        }
        drawSlots();
        form.appendChild(slotBox);

        var bar = el('p', null, 'toolbar');
        var save = el('button', 'Opslaan', 'btn');
        save.type = 'submit';
        bar.appendChild(save);
        bar.appendChild(button('Annuleren', function () { drawMenus(b); }, 'btn-secondary'));
        form.appendChild(bar);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var price = cat().parseEuro(f.price.value);
            var ta = f.takeAway.value.trim() === '' ? null : cat().parseEuro(f.takeAway.value);
            if (price === null || (f.takeAway.value.trim() !== '' && ta === null)) { api.message(S.msg, 'Vul een geldige prijs in, bv. 12,00.'); return; }
            var payload = {
                name: f.name.value.trim(), category_id: parseInt(f.category.value, 10), price_cents: price, take_away_price_cents: ta,
                description: f.description.value.trim() || null, on_kiosk: kiosk.box.checked, sort_order: parseInt(f.sort.value || '0', 10) || 0,
                slots: slots.map(function (s) {
                    return { name: s.name.trim(), options: s.options.filter(function (o) { return o.variant_id; }).map(function (o) {
                        var extra = o.extra_text !== undefined ? (o.extra_text.trim() === '' ? 0 : cat().parseEuro(o.extra_text)) : o.extra_cents;
                        return { variant_id: o.variant_id, extra_cents: extra === null ? -1 : extra };
                    }) };
                })
            };
            var req = isNew ? api.post('/api/v1/catalog/menus', payload) : api.put('/api/v1/catalog/menus/' + m.id, payload);
            req.then(function () { ok('Menu bewaard.'); return loadMenus().then(function () { drawMenus(b); }); }, function (err) {
                var fields = err.fields || {};
                var first = Object.keys(fields)[0];
                api.message(S.msg, first ? fields[first] : api.errorText(err));
            });
        });
        b.appendChild(form);
    }

    // ---- Suggesties op de kiosk ("Iets erbij?")
    function drawSuggestions(b) {
        b.appendChild(el('h3', 'Suggesties op de kiosk', 'small-title'));
        b.appendChild(el('p', 'Na het kiezen van een product stelt de kiosk eerst een menu voor (als het product in een kioskmenu zit), anders deze producten. Hoogstens 4 per product; alleen producten op de kiosk.', 'muted small'));
        var kioskProducts = S.catalog.products.filter(function (p) { return p.status === 'active' && p.on_kiosk && !p.contains_alcohol; });
        if (!kioskProducts.length) { b.appendChild(el('p', 'Nog geen producten op de kiosk.', 'muted')); return; }
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table');
        var tb = el('tbody');
        kioskProducts.forEach(function (p) {
            var tr = el('tr');
            tr.appendChild(el('td', p.name));
            var chosen = (S.suggestions[p.id] || []).slice();
            var names = kioskProducts.filter(function (x) { return chosen.indexOf(x.id) !== -1; }).map(function (x) { return x.name; });
            tr.appendChild(el('td', names.length ? names.join(', ') : '—'));
            var td = el('td');
            td.appendChild(button('Kiezen', function () {
                var box = el('div', null, 'checks');
                var boxes = [];
                kioskProducts.filter(function (x) { return x.id !== p.id; }).forEach(function (x) {
                    var c = check(x.name, chosen.indexOf(x.id) !== -1);
                    c.box.value = x.id;
                    boxes.push(c.box);
                    box.appendChild(c.label);
                });
                var save = button('Bewaren', function () {
                    var ids = boxes.filter(function (c) { return c.checked; }).map(function (c) { return parseInt(c.value, 10); });
                    if (ids.length > 4) { api.message(S.msg, 'Hoogstens 4 suggesties per product.'); return; }
                    api.put('/api/v1/catalog/products/' + p.id + '/suggestions', { product_ids: ids }).then(function () { ok('Suggesties bewaard.'); return loadMenus().then(function () { drawMenus(b); }); }, fail);
                }, 'btn-small');
                td.textContent = '';
                td.appendChild(box);
                td.appendChild(save);
            }, 'btn-small btn-secondary'));
            tr.appendChild(td);
            tb.appendChild(tr);
        });
        t.appendChild(tb);
        wrap.appendChild(t);
        b.appendChild(wrap);
    }

    // ================================================================ vertalingen

    var KIND = { category: 'Categorie', product: 'Product', variant: 'Variant', modifier_group: 'Extra (groep)', modifier: 'Extra', menu: 'Menu', menu_slot: 'Menuonderdeel' };

    function renderTranslations(b, catalog, msg) {
        S.catalog = catalog;
        S.msg = msg;
        b.appendChild(el('p', 'Laden…', 'muted'));
        api.get('/api/v1/catalog/translations').then(function (d) { S.items = d.items; drawTranslations(b); }, fail);
    }

    function drawTranslations(b) {
        b.textContent = '';
        b.appendChild(el('p', 'Wat de klant op de kiosk leest, in het Frans en het Engels. Leeg = de kiosk toont het Nederlands. Bonnen en keukenbonnen blijven in het Nederlands.', 'muted'));
        var bar = el('div', null, 'toolbar');
        var only = check('Alleen wat op de kiosk staat', S.kioskOnly);
        only.box.addEventListener('change', function () { S.kioskOnly = only.box.checked; drawTranslations(b); });
        bar.appendChild(only.label);
        b.appendChild(bar);
        var rows = S.items.filter(function (r) { return !S.kioskOnly || r.on_kiosk; });
        if (!rows.length) { b.appendChild(el('p', 'Niets te vertalen.', 'muted')); return; }
        var form = el('form', null, 'form');
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table');
        var head = el('tr');
        ['Soort', 'Nederlands', 'Frans', 'Engels'].forEach(function (h) { head.appendChild(el('th', h)); });
        var thead = el('thead');
        thead.appendChild(head);
        t.appendChild(thead);
        var tb = el('tbody');
        var fields = [];
        rows.forEach(function (r) {
            var tr = el('tr');
            tr.appendChild(el('td', KIND[r.entity] + (r.field === 'description' ? ' (omschrijving)' : '')));
            tr.appendChild(el('td', r.nl + (r.context ? ' — ' + r.context : '')));
            ['fr', 'en'].forEach(function (lang) {
                var i = input(r[lang] || '', { maxlength: r.field === 'name' ? 100 : 255, lang: lang });
                i.setAttribute('aria-label', (lang === 'fr' ? 'Frans: ' : 'Engels: ') + r.nl);
                fields.push({ row: r, lang: lang, input: i });
                var td = el('td');
                td.appendChild(i);
                tr.appendChild(td);
            });
            tb.appendChild(tr);
        });
        t.appendChild(tb);
        wrap.appendChild(t);
        form.appendChild(wrap);
        var save = el('button', 'Vertalingen opslaan', 'btn');
        save.type = 'submit';
        var p = el('p', null, 'toolbar');
        p.appendChild(save);
        form.appendChild(p);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var changed = fields.filter(function (x) { return x.input.value.trim() !== (x.row[x.lang] || ''); }).map(function (x) {
                return { entity: x.row.entity, id: x.row.id, field: x.row.field, language: x.lang, text: x.input.value.trim() };
            });
            if (!changed.length) { ok('Niets gewijzigd.'); return; }
            api.put('/api/v1/catalog/translations', { items: changed }).then(function (r) {
                changed.forEach(function (c) {
                    S.items.forEach(function (row) { if (row.entity === c.entity && row.id === c.id && row.field === c.field) { row[c.language] = c.text || null; } });
                });
                ok(r.saved + ' vertaling(en) bewaard.');
            }, fail);
        });
        b.appendChild(form);
    }

    window.HorecaCatalogMenus = { menus: renderMenus, translations: renderTranslations };
})();
