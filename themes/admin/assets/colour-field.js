// A colour field (.colour-field) gets its value as text next to the swatch: to read, to copy,
// or to type or paste a known one. The text field has no name - only the colour itself is sent.
// Without this script the swatch alone works as it always did.
(function () {
    'use strict';

    if (window.modulentoColourField) {
        return;
    }
    window.modulentoColourField = true;

    // "#abc", "abc" and "#AABBCC" all mean a colour; anything else is null.
    function parse(text) {
        var match = text.trim().match(/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i);
        if (!match) {
            return null;
        }
        var code = match[1].toLowerCase();
        return '#' + (code.length === 3 ? code.replace(/./g, '$&$&') : code);
    }

    function wire(colour) {
        var code = document.createElement('input');
        code.type = 'text';
        code.className = 'colour-code';
        code.maxLength = 7;
        code.spellcheck = false;
        code.autocomplete = 'off';
        var label = colour.id && document.querySelector('label[for="' + colour.id + '"]');
        code.setAttribute('aria-label', (label ? label.textContent.trim() + ' ' : '') + '(#rrggbb)');
        colour.parentNode.appendChild(code);

        function show() {
            code.value = colour.value;
            code.classList.remove('is-invalid');
        }
        function enable() {
            var box = colour.dataset.enables && document.getElementById(colour.dataset.enables);
            if (box) {
                box.checked = true;
            }
        }
        show();
        colour.addEventListener('input', function () {
            enable();
            show();
        });
        code.addEventListener('input', function () {
            var value = parse(code.value);
            code.classList.toggle('is-invalid', value === null);
            if (value !== null && value !== colour.value) {
                colour.value = value;
                enable();
                // As if it had been picked: a live preview listens to the colour, not to this text.
                colour.dispatchEvent(new Event('change', {bubbles: true}));
            }
        });
        code.addEventListener('blur', show);
        if (colour.form) {
            // The values are back only after the event.
            colour.form.addEventListener('reset', function () {
                window.setTimeout(show, 0);
            });
        }
    }

    function wireAll(root) {
        Array.prototype.forEach.call(root.querySelectorAll('.colour-field > input[type="color"]'), wire);
    }

    wireAll(document);
    document.addEventListener('inline:block-inserted', function (event) {
        wireAll(event.target);
    });
}());
