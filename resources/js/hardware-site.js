/* HorecaPOS - publieke hardwarepagina (Sprint 16): keuzehulp en aanvraagformulier (zonder account). */
(function () {
    'use strict';

    var base = document.body.getAttribute('data-base-path') || '';

    // ---------------------------------------------------------------- keuzehulp
    var quiz = document.querySelector('[data-bind="quiz"]');
    var result = document.querySelector('[data-bind="quiz-result"]');
    if (quiz && result) {
        quiz.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var v = function (name) { var el = quiz.querySelector('input[name="' + name + '"]:checked'); return el ? el.value : ''; };
            var codes = ['tablet'];
            var cats = ['tablet', 'stand'];
            if (v('tables') === 'yes') { codes.push('phone'); cats.push('phone'); }
            codes.push('printer');
            cats.push('printer');
            if (v('pc') === 'no') { codes.push('direct'); } else { codes.push('bridge'); cats.push('bridge'); }
            if (v('kitchen') === 'printer') { codes.push('kitchen_printer'); cats.push('kitchen_printer'); }
            if (v('kitchen') === 'screen') { codes.push('kitchen_screen'); cats.push('kitchen_screen'); }
            if (v('cards') === 'yes') { codes.push('terminal'); cats.push('terminal'); }
            if (v('points') !== '1' || v('tables') === 'yes') { codes.push('internet'); cats.push('internet'); }

            var list = result.querySelector('[data-bind="quiz-list"]');
            list.textContent = '';
            codes.forEach(function (c) {
                var tpl = result.querySelector('template[data-advice="' + c + '"]');
                if (!tpl) { return; }
                var li = document.createElement('li');
                li.textContent = tpl.content.textContent;
                list.appendChild(li);
            });
            result.hidden = false;
            // Passende toestellen in de catalogus markeren (zonder pc: alleen printers die direct kunnen).
            Array.prototype.forEach.call(document.querySelectorAll('.hw-card[data-category]'), function (card) {
                var cat = card.getAttribute('data-category');
                var hit = cats.indexOf(cat) !== -1 && !card.classList.contains('hw-unsupported');
                if (hit && cat === 'printer' && v('pc') === 'no') { hit = card.getAttribute('data-direct') === '1'; }
                card.classList.toggle('hw-hi', hit);
            });
            result.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
    }

    // ---------------------------------------------------------------- aanvraag
    var form = document.querySelector('[data-bind="request"]');
    if (!form) { return; }
    var status = form.querySelector('[data-bind="request-status"]');
    var kind = form.elements.kind;
    var bundle = form.elements.bundle_id;
    var dateField = form.querySelector('[data-bind="date-field"]');

    function sync() {
        dateField.hidden = kind.value !== 'rental';
        if (!bundle) { return; }
        Array.prototype.forEach.call(bundle.options, function (o) {
            var k = o.getAttribute('data-kind');
            o.hidden = !!k && k !== kind.value;
            if (o.hidden && o.selected) { bundle.value = ''; }
        });
    }
    kind.addEventListener('change', sync);
    sync();

    Array.prototype.forEach.call(document.querySelectorAll('[data-action="ask"]'), function (a) {
        a.addEventListener('click', function () {
            kind.value = a.getAttribute('data-kind');
            sync();
            if (bundle) { bundle.value = a.getAttribute('data-bundle'); }
        });
    });

    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (!form.reportValidity()) { return; }
        var body = { kind: kind.value, lang: form.getAttribute('data-lang') };
        ['name', 'email', 'organization', 'phone', 'message', 'website'].forEach(function (n) { body[n] = form.elements[n].value; });
        if (kind.value === 'rental' && form.elements.wanted_date.value) { body.wanted_date = form.elements.wanted_date.value; }
        if (bundle && bundle.value) { body.bundle_id = parseInt(bundle.value, 10); }
        var button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        status.textContent = '';
        fetch(base + '/api/v1/hardware/requests', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            credentials: 'omit',
            body: JSON.stringify(body)
        }).then(function (r) {
            if (!r.ok) { throw new Error(String(r.status)); }
            form.reset();
            sync();
            status.textContent = form.getAttribute('data-sent');
        }).catch(function () {
            status.textContent = form.getAttribute('data-error');
        }).then(function () { button.disabled = false; });
    });
}());
