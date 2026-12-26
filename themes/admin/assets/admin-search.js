// Administration theme, search box of the top bar: Ctrl+K (or Cmd+K on a Mac)
// jumps into it. The box itself is a plain form and works without this.
(function () {
    'use strict';

    var field = document.querySelector('[data-admin-search]');
    if (!field) {
        return;
    }
    var mac = /Mac|iPhone|iPad/.test(navigator.platform || '');
    field.placeholder += mac ? ' (\u2318K)' : ' (' + field.getAttribute('data-key') + '+K)';
    field.setAttribute('aria-keyshortcuts', mac ? 'Meta+K' : 'Control+K');

    document.addEventListener('keydown', function (event) {
        if (event.defaultPrevented || event.altKey || event.shiftKey || !(mac ? event.metaKey : event.ctrlKey) ||
            (event.key || '').toLowerCase() !== 'k') {
            return;
        }
        // In a text editor the same keys belong to the text; an open dialog keeps the focus.
        if ((event.target.isContentEditable) || document.querySelector('dialog[open]')) {
            return;
        }
        event.preventDefault();
        field.focus();
        field.select();
    });
}());
