// Warns before leaving the administration with a form filled in and not
// saved: a click on a menu entry, the back button, closing the tab. Only a
// form that is sent with POST counts - a GET form (search, filter) is never
// something worth losing. The rich text editor (editor.js) has no field of
// its own to listen on, so its editable area counts the same way a field
// does.
(function () {
    'use strict';

    // The fields something happened to, looked at again when leaving.
    var changed = new Set();
    // The fields that had the focus: whatever is in them, someone was there.
    var visited = new Set();
    var editorChanged = false;

    function postForm(target) {
        var form = target.closest ? target.closest('form') : null;
        return form && form.method.toLowerCase() === 'post' ? form : null;
    }

    function note(event) {
        if (event.target.classList.contains('editor-area')) {
            editorChanged = true;
        } else if (postForm(event.target)) {
            changed.add(event.target);
        }
    }

    // A browser that fills in a saved sign-in by itself reports it as input,
    // although nobody typed anything.
    function filledByBrowser(field) {
        try {
            return !visited.has(field) && field.matches(':autofill');
        } catch (error) {
            return false;
        }
    }

    // Whether a field differs from what the page came with - one changed and
    // changed back has nothing to lose.
    function differs(field) {
        if (field.type === 'checkbox' || field.type === 'radio') {
            return field.checked !== field.defaultChecked;
        }
        if (field.tagName === 'SELECT') {
            var options = Array.prototype.slice.call(field.options);
            var preset = options.some(function (option) { return option.defaultSelected; });
            if (!preset && !field.multiple) {
                return field.selectedIndex > 0;
            }
            return options.some(function (option) { return option.selected !== option.defaultSelected; });
        }
        if (field.type === 'file') {
            return field.value !== '';
        }
        return field.defaultValue === undefined || field.value !== field.defaultValue;
    }

    function dirty() {
        return editorChanged || Array.from(changed).some(function (field) {
            return !filledByBrowser(field) && differs(field);
        });
    }

    document.addEventListener('focusin', function (event) {
        visited.add(event.target);
    }, true);
    document.addEventListener('input', note, true);
    document.addEventListener('change', note, true);

    // Submitting the form is leaving on purpose, with everything on it kept.
    document.addEventListener('submit', function () {
        changed.clear();
        editorChanged = false;
    }, true);

    window.addEventListener('beforeunload', function (event) {
        if (!dirty()) {
            return;
        }
        // The wording is the browser's own from here on: for years now,
        // every major one shows a fixed message of its own and ignores
        // whatever string a page sets, exactly so a page cannot fake its
        // own "are you sure" text.
        event.preventDefault();
        event.returnValue = '';
    });
}());
