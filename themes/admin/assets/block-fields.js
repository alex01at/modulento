// The fields of a block's settings that are easier to use with a script: sliders show their
// value, the point of a background picture that stays in view is picked on the picture, and
// an anchor shows the link it makes. Without it they are a slider and two text fields.
(function () {
    'use strict';

    if (window.modulentoBlockFields) {
        return;
    }
    window.modulentoBlockFields = true;

    function each(root, selector, wire) {
        Array.prototype.forEach.call(root.querySelectorAll('.block-settings ' + selector), wire);
    }

    // Tells whoever listens to the form (the live preview) that a script changed the field.
    function changed(field) {
        field.dispatchEvent(new Event('input', {bubbles: true}));
    }

    // The value is shown again whenever the form is set back.
    function onReset(field, show) {
        if (field.form) {
            field.form.addEventListener('reset', function () {
                window.setTimeout(show, 0);
            });
        }
    }

    function wireSlider(slider) {
        var label = slider.parentNode.querySelector('label[for="' + slider.id + '"]');
        var output = document.createElement('output');
        output.htmlFor = slider.id;
        function show() {
            output.textContent = slider.value + ' ' + slider.dataset.unit;
        }
        show();
        slider.addEventListener('input', show);
        onReset(slider, show);
        if (label) {
            label.appendChild(output);
        }
    }

    function wireFocus(field) {
        var fieldset = field.closest('fieldset');
        var media = fieldset && fieldset.querySelector('select[name$="[background_media]"]');
        if (!media) {
            return;
        }
        var pad = document.createElement('div');
        var picture = document.createElement('img');
        var point = document.createElement('span');
        pad.className = 'focus-pad';
        pad.tabIndex = 0;
        pad.setAttribute('role', 'application');
        pad.setAttribute('aria-label', field.dataset.label);
        picture.alt = '';
        picture.draggable = false;
        point.className = 'focus-point';
        pad.appendChild(picture);
        pad.appendChild(point);
        field.parentNode.insertBefore(pad, field);

        function read() {
            var match = field.value.match(/^\s*(\d{1,3})\s*%?[\s,;]+(\d{1,3})\s*%?\s*$/);
            return match ? [Math.min(100, +match[1]), Math.min(100, +match[2])] : [50, 50];
        }
        function show() {
            var at = read();
            point.style.left = at[0] + '%';
            point.style.top = at[1] + '%';
            pad.hidden = media.value === '';
            if (media.value !== '' && picture.getAttribute('src') !== media.value) {
                picture.src = media.value;
            }
        }
        function set(x, y) {
            var value = [x, y].map(function (part) {
                return Math.max(0, Math.min(100, Math.round(part)));
            }).join(' ');
            if (value !== field.value) {
                field.value = value;
                changed(field);
            }
        }
        function pick(event) {
            var box = picture.getBoundingClientRect();
            if (box.width && box.height) {
                set((event.clientX - box.left) / box.width * 100, (event.clientY - box.top) / box.height * 100);
            }
        }
        pad.addEventListener('pointerdown', function (event) {
            pad.setPointerCapture(event.pointerId);
            pick(event);
        });
        pad.addEventListener('pointermove', function (event) {
            if (pad.hasPointerCapture(event.pointerId)) {
                pick(event);
            }
        });
        pad.addEventListener('keydown', function (event) {
            var step = {ArrowLeft: [-5, 0], ArrowRight: [5, 0], ArrowUp: [0, -5], ArrowDown: [0, 5]}[event.key];
            if (step) {
                event.preventDefault();
                var at = read();
                set(at[0] + step[0], at[1] + step[1]);
            }
        });
        field.addEventListener('input', show);
        media.addEventListener('change', show);
        onReset(field, show);
        show();
    }

    function wireAnchor(field) {
        var note = document.createElement('small');
        note.className = 'anchor-link';
        field.parentNode.insertBefore(note, field.nextSibling);
        // What to enter in the menu: not the address of this window, which may be in another
        // language. The form in the administration is the one of the home page.
        var bar = document.querySelector('.inline-bar[data-address]');
        var page = bar ? bar.dataset.address : '/';
        function show() {
            note.hidden = field.value.trim() === '';
            note.textContent = field.dataset.label + ' ' + page + '#' + field.value.trim();
        }
        show();
        field.addEventListener('input', show);
        // Set when the server made a valid one of what was typed (inline-edit.js).
        field.addEventListener('settings:cleaned', show);
        onReset(field, show);
    }

    function wireAll(root) {
        each(root, 'input[type="range"]', wireSlider);
        each(root, '[data-focus-point]', wireFocus);
        each(root, '[data-anchor]', wireAnchor);
    }

    wireAll(document);
    document.addEventListener('inline:block-inserted', function (event) {
        wireAll(event.target);
    });
}());
