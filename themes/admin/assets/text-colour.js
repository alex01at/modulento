// Shows text colours picked in an editor. A style attribute is kept as the text's
// format, but the Content-Security-Policy stops it from having an effect, so every
// colour in use gets a rule in a stylesheet made here. Visitors' pages get the same
// rules from the server (View::withTextColours()).
(function () {
    'use strict';

    if (!('adoptedStyleSheets' in document)) {
        return;
    }
    var sheet = new CSSStyleSheet();
    var known = {};
    document.adoptedStyleSheets = Array.prototype.slice.call(document.adoptedStyleSheets).concat(sheet);

    function add(element) {
        var match = /^color: (#[0-9a-f]{6})$/.exec(element.getAttribute('style') || '');
        if (match && !known[match[1]]) {
            known[match[1]] = true;
            sheet.insertRule('span[style="color: ' + match[1] + '"] { color: ' + match[1] + '; }', sheet.cssRules.length);
        }
    }

    function scan(node) {
        if (node.nodeType !== Node.ELEMENT_NODE) {
            return;
        }
        if (node.matches('span[style]')) {
            add(node);
        }
        Array.prototype.forEach.call(node.querySelectorAll('span[style]'), add);
    }

    scan(document.documentElement);
    new MutationObserver(function (changes) {
        changes.forEach(function (change) {
            Array.prototype.forEach.call(change.addedNodes, scan);
        });
    }).observe(document.documentElement, {childList: true, subtree: true});
}());
