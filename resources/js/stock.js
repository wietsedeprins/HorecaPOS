/* HorecaPOS - back-office: voorraad (D). Stand, minimum, automatisch uitverkocht, levering, telling,
   correctie en verbruik per variant (bv. glas = 0,2 fles). Sprint 8. */
(function () {
    'use strict';

    var api = window.HorecaApi;
    var el = api.el;
    var $ = function (s) { return document.querySelector(s); };
    var state = { msg: null, location: null, data: null, bound: false, canManage: false };
    var TYPES = { sale: 'verkocht', void: 'geannuleerd (terug)', delivery: 'levering', count: 'telling', correction: 'correctie' };

    function fail(err) { api.message(state.msg, api.errorText(err)); }
    function ok(text) { api.message(state.msg, text, true); }

    /** Duizendsten → "1,5". */
    function qty(milli) {
        var s = (milli / 1000).toFixed(3).replace(/\.?0+$/, '').replace('.', ',');
        return s === '-0' ? '0' : s;
    }

    function local(at) {
        var t = Date.parse(String(at).replace(' ', 'T') + 'Z');
        return isNaN(t) ? '' : new Date(t).toLocaleString('nl-BE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    }

    function button(text, cls, onClick) {
        var b = el('button', text, 'btn btn-small ' + (cls || ''));
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function q(path) { return path + (path.indexOf('?') === -1 ? '?' : '&') + 'location_id=' + state.location; }

    function load() {
        return api.get(q('/api/v1/stock')).then(function (d) { state.data = d; render(); loadMoves(); }, fail);
    }

    function render() {
        var d = state.data;
        var alert = $('[data-bind="st-alert"]');
        alert.hidden = !d.low.length;
        alert.textContent = d.low.length ? '⚠ Onder het minimum: ' + d.low.map(function (l) { return l.name + ' (' + qty(l.on_hand_milli) + ' ' + l.unit + ', min. ' + qty(l.min_milli) + ')'; }).join(', ') : '';
        $('[data-bind="st-csv"]').href = api.base + q('/api/v1/stock/csv');
        var term = $('[data-bind="st-search"]').value.trim().toLowerCase();
        var onlyLow = $('[data-bind="st-low"]').checked;
        var body = $('[data-bind="st-body"]');
        body.textContent = '';
        var wrap = el('div', null, 'table-wrap');
        var t = el('table', null, 'table stock-table');
        var head = el('tr');
        ['Product', 'Voorraad', 'Minimum', 'Auto uitverkocht', 'Verbruik per variant', ''].forEach(function (h) { head.appendChild(el('th', h)); });
        t.appendChild(el('thead')).appendChild(head);
        var tb = el('tbody');
        d.products.filter(function (p) { return (!term || p.name.toLowerCase().indexOf(term) !== -1 || p.category.toLowerCase().indexOf(term) !== -1) && (!onlyLow || p.low); }).forEach(function (p) {
            var tr = el('tr', null, p.low ? 'stock-low' : (p.on_hand_milli < 0 ? 'stock-negative' : ''));
            var name = el('td');
            name.appendChild(el('strong', p.name));
            name.appendChild(el('div', p.category + (p.last_counted_at ? ' · geteld ' + local(p.last_counted_at) : ' · nog niet geteld'), 'muted small'));
            tr.appendChild(name);
            tr.appendChild(el('td', qty(p.on_hand_milli) + ' ' + p.unit, 'num'));
            tr.appendChild(el('td', p.min_milli !== null ? qty(p.min_milli) : '—', 'num'));
            tr.appendChild(el('td', p.auto_soldout ? 'ja' : 'nee'));
            var vars = el('td');
            vars.textContent = p.variants.length > 1 || (p.variants[0] && p.variants[0].factor_milli !== 1000)
                ? p.variants.map(function (v) { return (v.name || 'standaard') + ' = ' + qty(v.factor_milli); }).join(', ')
                : '1 per stuk';
            tr.appendChild(vars);
            var act = el('td', null, 'actions');
            if (state.canManage) {
                act.appendChild(button('+ Levering', '', function () { ask(p, 'delivery'); }));
                act.appendChild(button('Telling', 'btn-secondary', function () { ask(p, 'count'); }));
                act.appendChild(button('Correctie', 'btn-secondary', function () { ask(p, 'correction'); }));
                act.appendChild(button('Instellen', 'btn-secondary', function () { configure(p); }));
            }
            act.appendChild(button('Bewegingen', 'btn-secondary', function () { loadMoves(p.product_id, p.name); }));
            tr.appendChild(act);
            tb.appendChild(tr);
        });
        t.appendChild(tb);
        wrap.appendChild(t);
        body.appendChild(wrap);
    }

    function ask(p, type) {
        var text = { delivery: 'Hoeveel ' + p.unit + ' geleverd voor "' + p.name + '"? (bv. 24 of 1,5)', count: 'Hoeveel ' + p.unit + ' "' + p.name + '" heb je geteld?', correction: 'Correctie voor "' + p.name + '" (bv. -1 voor een gebroken fles):' }[type];
        var value = window.prompt(text, '');
        if (value === null || value.trim() === '') { return; }
        var reason = null;
        if (type !== 'count') {
            reason = window.prompt(type === 'correction' ? 'Reden (verplicht):' : 'Opmerking (optioneel, bv. leverancier):', '');
            if (reason === null) { return; }
        }
        var path = type === 'count' ? '/count' : '/delivery';
        var payload = type === 'count' ? { counted: value.trim(), reason: reason } : { quantity: value.trim(), type: type, reason: reason ? reason.trim() : null };
        api.post(q('/api/v1/stock/products/' + p.product_id + path), payload).then(function (r) {
            ok(p.name + ': nieuwe stand ' + qty(r.on_hand_milli) + ' ' + p.unit + '.');
            load();
        }, fail);
    }

    function configure(p) {
        var unit = window.prompt('Eenheid voor "' + p.name + '" (bv. stuk, fles, vat, kg):', p.unit);
        if (unit === null) { return; }
        var min = window.prompt('Minimum (melding als de voorraad daaronder zakt; leeg = geen melding):', p.min_milli !== null ? qty(p.min_milli) : '');
        if (min === null) { return; }
        var auto = window.confirm('Automatisch "uitverkocht" zetten als de voorraad op 0 komt?\n\nOK = ja, Annuleren = nee');
        var jobs = [api.put(q('/api/v1/stock/products/' + p.product_id), { unit: unit.trim() || 'stuk', minimum: min.trim() === '' ? null : min.trim(), auto_soldout: auto })];
        p.variants.forEach(function (v) {
            if (p.variants.length < 2) { return; }
            var f = window.prompt('Verbruik van variant "' + (v.name || 'standaard') + '" in ' + (unit.trim() || p.unit) + ' (bv. fles = 1, glas = 0,2):', qty(v.factor_milli));
            if (f !== null && f.trim() !== '' && f.trim() !== qty(v.factor_milli)) {
                jobs.push(api.put(q('/api/v1/stock/variants/' + v.id), { factor: f.trim() }));
            }
        });
        Promise.all(jobs).then(function () { ok(p.name + ': instellingen bewaard.'); load(); }, fail);
    }

    function loadMoves(productId, name) {
        var box = $('[data-bind="st-moves"]');
        api.get(q('/api/v1/stock/movements' + (productId ? '?product_id=' + productId : ''))).then(function (d) {
            box.textContent = '';
            if (name) { box.appendChild(el('p', 'Alleen: ' + name, 'muted small')); }
            var wrap = el('div', null, 'table-wrap');
            var t = el('table', null, 'table');
            var head = el('tr');
            ['Wanneer', 'Product', 'Soort', 'Aantal', 'Stand daarna', 'Wie', 'Opmerking'].forEach(function (h) { head.appendChild(el('th', h)); });
            t.appendChild(el('thead')).appendChild(head);
            var tb = el('tbody');
            d.movements.slice(0, 100).forEach(function (m) {
                var tr = el('tr');
                [local(m.at), m.product, TYPES[m.type] || m.type, (m.quantity_milli > 0 ? '+' : '') + qty(m.quantity_milli), qty(m.on_hand_after_milli),
                    (m.who || '') + (m.device ? ' (' + m.device + ')' : ''), m.reason || ''].forEach(function (v, i) { tr.appendChild(el('td', v, i === 3 || i === 4 ? 'num' : '')); });
                tb.appendChild(tr);
            });
            t.appendChild(tb);
            wrap.appendChild(t);
            box.appendChild(wrap);
        }, fail);
    }

    window.HorecaStock = {
        open: function (me, msg) {
            state.msg = msg;
            var locations = me.locations.filter(function (l) { return l.permissions.indexOf('stock.manage') !== -1 || l.permissions.indexOf('reports.view') !== -1; });
            var s = $('[data-bind="st-location"]');
            s.textContent = '';
            locations.forEach(function (l) { var o = el('option', l.name); o.value = l.id; s.appendChild(o); });
            if (!locations.length) { return; }
            if (state.location === null) { state.location = locations[0].id; }
            s.value = String(state.location);
            var current = locations.filter(function (l) { return l.id === state.location; })[0];
            state.canManage = !!current && current.permissions.indexOf('stock.manage') !== -1;
            if (!state.bound) {
                state.bound = true;
                s.addEventListener('change', function () {
                    state.location = parseInt(s.value, 10);
                    var c = locations.filter(function (l) { return l.id === state.location; })[0];
                    state.canManage = !!c && c.permissions.indexOf('stock.manage') !== -1;
                    load();
                });
                $('[data-bind="st-search"]').addEventListener('input', function () { if (state.data) { render(); } });
                $('[data-bind="st-low"]').addEventListener('change', function () { if (state.data) { render(); } });
            }
            load();
        }
    };
})();
