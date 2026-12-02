/* HorecaPOS - startpagina: mini-demo van de kassa (Sprint 15, idee 1). Geen gegevens, geen server. */
(function () {
    'use strict';

    var box = document.querySelector('[data-bind="demo"]');
    if (!box) { return; }
    var list = box.querySelector('[data-bind="demo-lines"]');
    var totalEl = box.querySelector('[data-bind="demo-total"]');
    var pay = box.querySelector('[data-action="demo-pay"]');
    var lines = {};
    var order = [];

    function euro(c) { return '€ ' + (c / 100).toFixed(2).replace('.', ','); }

    function render() {
        list.textContent = '';
        var total = 0;
        order.forEach(function (name) {
            var l = lines[name];
            total += l.qty * l.price;
            var li = document.createElement('li');
            var a = document.createElement('span');
            a.textContent = l.qty + ' × ' + name;
            var b = document.createElement('span');
            b.textContent = euro(l.qty * l.price);
            li.appendChild(a);
            li.appendChild(b);
            list.appendChild(li);
        });
        if (!order.length) {
            var e = document.createElement('li');
            e.className = 's-muted';
            e.textContent = box.getAttribute('data-empty');
            list.appendChild(e);
        }
        totalEl.textContent = euro(total);
    }

    function add(name, price) {
        if (!lines[name]) { lines[name] = { qty: 0, price: price }; order.push(name); }
        lines[name].qty++;
        pay.textContent = box.getAttribute('data-pay');
        render();
    }

    Array.prototype.forEach.call(box.querySelectorAll('.s-tile'), function (t) {
        t.addEventListener('click', function () { add(t.getAttribute('data-name'), parseInt(t.getAttribute('data-price'), 10)); });
    });
    pay.addEventListener('click', function () {
        if (!order.length) { return; }
        lines = {};
        order = [];
        render();
        pay.textContent = box.getAttribute('data-paid') + ' ✓';
        window.setTimeout(function () { pay.textContent = box.getAttribute('data-pay'); }, 1600);
    });

    // Begint met een realistisch ticket, zodat de demo meteen iets toont.
    var tiles = box.querySelectorAll('.s-tile');
    if (tiles.length > 2) {
        add(tiles[0].getAttribute('data-name'), parseInt(tiles[0].getAttribute('data-price'), 10));
        add(tiles[0].getAttribute('data-name'), parseInt(tiles[0].getAttribute('data-price'), 10));
        add(tiles[2].getAttribute('data-name'), parseInt(tiles[2].getAttribute('data-price'), 10));
    }
})();
