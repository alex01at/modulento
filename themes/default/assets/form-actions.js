// Two small form helpers for templates, because the Content-Security-Policy
// blocks inline handlers such as onsubmit="…" and onchange="…":
//   data-confirm="Question?"  on a form or its submit button asks first,
//   data-autosubmit           on a field sends its form when it changes.
// Both listen on the document, so they also cover content added later.
(function () {
    'use strict';

    // Capture phase: the question comes before any other submit handler.
    document.addEventListener('submit', function (event) {
        var button = event.submitter;
        var source = button && button.hasAttribute('data-confirm') ? button : event.target;
        var question = source.getAttribute('data-confirm');
        if (question && !window.confirm(question)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    document.addEventListener('change', function (event) {
        var field = event.target;
        if (field.form && field.hasAttribute('data-autosubmit')) {
            field.form.submit();
        }
    });
}());
