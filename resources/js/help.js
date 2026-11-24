/* HorecaPOS - hulpartikels doorzoeken in de browser (Sprint 11). Alle woorden moeten voorkomen. */
(function () {
    'use strict';

    var input = document.querySelector('[data-bind="help-search"]');
    var none = document.querySelector('[data-bind="help-none"]');
    var cards = Array.prototype.slice.call(document.querySelectorAll('.help-card'));
    if (!input) { return; }
    input.addEventListener('input', function () {
        var words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
        var shown = 0;
        cards.forEach(function (c) {
            var text = (c.getAttribute('data-text') || '') + ' ' + c.textContent.toLowerCase();
            var ok = words.every(function (w) { return text.indexOf(w) !== -1; });
            c.hidden = !ok;
            if (ok) { shown++; }
        });
        none.hidden = shown > 0;
    });
})();
