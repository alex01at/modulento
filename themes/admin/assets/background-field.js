// A block's background type select (data-background-toggle) shows only the
// fields that type needs (data-background-field, a space-separated list of
// the types it applies to). Without this script every field just stays
// visible - the server only ever saves the ones that match the chosen type
// anyway, so nothing breaks, it is only less tidy.
(function () {
    'use strict';

    if (window.modulentoBackgroundField) {
        return;
    }
    window.modulentoBackgroundField = true;

    function apply(select) {
        var scope = select.closest('fieldset') || select.parentNode;
        if (!scope) {
            return;
        }
        Array.prototype.forEach.call(scope.querySelectorAll('[data-background-field]'), function (field) {
            var types = field.getAttribute('data-background-field').split(/\s+/);
            field.hidden = types.indexOf(select.value) === -1;
        });
    }

    function wire(select) {
        apply(select);
        select.addEventListener('change', function () {
            apply(select);
        });
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-background-toggle]'), wire);

    // A block added by the in-place editor (inline-edit.js) without a page reload has its
    // own background-toggle select too, which still needs this same wiring.
    document.addEventListener('inline:block-inserted', function (event) {
        Array.prototype.forEach.call(event.target.querySelectorAll('[data-background-toggle]'), wire);
    });
}());
