// Editing the texts of a page on the spot (administrators, while the page is in edit mode).
// A text marked with data-field becomes editable on click; leaving it saves it, Escape undoes.
// Rich texts (data-html) get a small toolbar. Links and buttons inside a block do not navigate
// in edit mode: a link in a rich text becomes editable, any other opens the block's form.
// Without this script the page still works: the tools and the forms under each block do the same.
(function () {
    'use strict';

    if ((!document.querySelector('.inline-block[data-block-id]') && !document.querySelector('.inline-bar')) || !window.fetch) {
        return;
    }
    var bar = document.querySelector('.inline-bar');
    var labels = {};
    try {
        labels = JSON.parse((bar && bar.dataset.editorLabels) || '{}');
    } catch (e) {
        labels = {};
    }
    var status = document.createElement('p');
    status.className = 'inline-status';
    status.setAttribute('role', 'status');
    document.body.appendChild(status);

    function say(text, ok) {
        status.textContent = text;
        status.classList.toggle('is-error', !ok);
    }

    function isHtml(el) {
        return el.hasAttribute('data-html');
    }

    function current(el) {
        // A browser types some spaces of an editable text as non-breaking ones; a plain text has none.
        return (isHtml(el) ? el.innerHTML : el.textContent.replace(/\u00a0/g, ' ')).trim();
    }

    function show(el, value) {
        if (isHtml(el)) {
            el.innerHTML = value;
        } else {
            el.textContent = value;
        }
    }

    // Mirrors Modulento\Core\Support\Design::FONTS's keys and
    // Modulento\Core\Support\HtmlSanitizer::SPAN_CLASSES, the same as editor.js (the plain
    // form's own editor) - a span with one of these classes, or just a colour, is the only
    // font/size/colour formatting the server keeps.
    var FONTS = ['system', 'serif', 'humanist', 'mono'];
    var SIZES = ['sm', 'md', 'lg', 'xl'];

    // Wraps the current selection (inside el) in a new span - font/size/colour formatting,
    // which execCommand cannot produce with an arbitrary class. Does nothing to a collapsed
    // selection (nothing picked to format) - see editor.js, which this mirrors exactly.
    function wrapSelection(el, attrs) {
        var selection = window.getSelection();
        if (!selection.rangeCount || selection.isCollapsed) {
            return;
        }
        var range = selection.getRangeAt(0);
        if (!el.contains(range.commonAncestorContainer)) {
            return;
        }
        var span = document.createElement('span');
        if (attrs.className) {
            span.className = attrs.className;
        }
        if (attrs.style) {
            span.setAttribute('style', attrs.style);
        }
        span.appendChild(range.extractContents());
        range.insertNode(span);
        selection.removeAllRanges();
        var after = document.createRange();
        after.selectNodeContents(span);
        selection.addRange(after);
    }

    // Removes every text-formatting span (font/size/colour) from the selection, keeping its
    // text - the same "unwrap" rule the server's sanitizer applies to a span that ends up with
    // neither a known class nor a colour.
    function unwrapFormatting(node) {
        Array.prototype.slice.call(node.childNodes).forEach(function (child) {
            if (child.nodeType !== Node.ELEMENT_NODE) {
                return;
            }
            unwrapFormatting(child);
            if (child.nodeName.toLowerCase() === 'span' && (child.className || child.getAttribute('style'))) {
                while (child.firstChild) {
                    node.insertBefore(child.firstChild, child);
                }
                node.removeChild(child);
            }
        });
    }

    function stripSelectionFormatting(el) {
        var selection = window.getSelection();
        if (!selection.rangeCount || selection.isCollapsed) {
            return;
        }
        var range = selection.getRangeAt(0);
        if (!el.contains(range.commonAncestorContainer)) {
            return;
        }
        var fragment = range.extractContents();
        unwrapFormatting(fragment);
        range.insertNode(fragment);
    }

    // The toolbar of a rich text: paragraph and headings, bold, italic, lists, quote, link,
    // font, size, colour.
    function toolbar(el) {
        var bar = document.createElement('div');
        bar.className = 'inline-wysiwyg';
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', labels.toolbar || 'Text');
        var buttons = [
            ['p', labels.p || 'Text', function () { document.execCommand('formatBlock', false, 'p'); }],
            ['h2', labels.h2 || 'H2', function () { document.execCommand('formatBlock', false, 'h2'); }],
            ['h3', labels.h3 || 'H3', function () { document.execCommand('formatBlock', false, 'h3'); }],
            ['bold', labels.bold || 'B', function () { document.execCommand('bold'); }],
            ['italic', labels.italic || 'I', function () { document.execCommand('italic'); }],
            ['ul', labels.ul || '•', function () { document.execCommand('insertUnorderedList'); }],
            ['ol', labels.ol || '1.', function () { document.execCommand('insertOrderedList'); }],
            ['quote', labels.quote || '“', function () { document.execCommand('formatBlock', false, 'blockquote'); }],
            ['link', labels.link || 'Link', function () {
                var url = window.prompt(labels.link_prompt || 'https://', 'https://');
                if (url && /^(https?:\/\/|\/)/.test(url.trim())) {
                    document.execCommand('createLink', false, url.trim());
                }
            }],
            ['unlink', labels.unlink || 'Link entfernen', function () { document.execCommand('unlink'); }]
        ];
        buttons.forEach(function (item) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'inline-wysiwyg-' + item[0];
            button.textContent = item[1];
            // Keeps the selection of the text while the button is pressed.
            button.addEventListener('mousedown', function (event) {
                event.preventDefault();
            });
            button.addEventListener('click', function () {
                el.focus();
                item[2]();
            });
            bar.appendChild(button);
        });

        // Font and size: one button per value, previewed on the button's own text - the same
        // class the server keeps (HtmlSanitizer::SPAN_CLASSES) and the design stylesheet
        // styles (Design::textFormatting()), so the preview matches the result.
        FONTS.forEach(function (font) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'inline-wysiwyg-font text-font-' + font;
            button.textContent = 'Aa';
            button.setAttribute('aria-label', labels['font_' + font] || font);
            button.title = labels['font_' + font] || font;
            button.addEventListener('mousedown', function (event) {
                event.preventDefault();
            });
            button.addEventListener('click', function () {
                el.focus();
                wrapSelection(el, {className: 'text-font-' + font});
            });
            bar.appendChild(button);
        });
        SIZES.forEach(function (size) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'inline-wysiwyg-size text-size-' + size;
            button.textContent = 'A';
            button.setAttribute('aria-label', labels['size_' + size] || size);
            button.title = labels['size_' + size] || size;
            button.addEventListener('mousedown', function (event) {
                event.preventDefault();
            });
            button.addEventListener('click', function () {
                el.focus();
                wrapSelection(el, {className: 'text-size-' + size});
            });
            bar.appendChild(button);
        });

        // Colour needs its own native picker, so it cannot keep the selection the mousedown
        // trick's way above - the selection is saved on its own and restored right before
        // wrapping it, exactly like editor.js (the plain form's own editor) already does.
        var savedRange = null;
        el.addEventListener('mouseup', saveRange);
        el.addEventListener('keyup', saveRange);
        function saveRange() {
            var selection = window.getSelection();
            if (selection.rangeCount && !selection.isCollapsed && el.contains(selection.getRangeAt(0).commonAncestorContainer)) {
                savedRange = selection.getRangeAt(0).cloneRange();
            }
        }
        var colour = document.createElement('input');
        colour.type = 'color';
        colour.className = 'inline-wysiwyg-color';
        colour.setAttribute('aria-label', labels.format_color || 'Colour');
        colour.title = labels.format_color || 'Colour';
        colour.addEventListener('mousedown', function (event) {
            event.preventDefault();
        });
        colour.addEventListener('input', function () {
            if (!savedRange) {
                return;
            }
            var selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(savedRange);
            wrapSelection(el, {style: 'color: ' + colour.value});
        });
        bar.appendChild(colour);

        var clearButton = document.createElement('button');
        clearButton.type = 'button';
        clearButton.className = 'inline-wysiwyg-clear';
        clearButton.textContent = '✕';
        clearButton.setAttribute('aria-label', labels.format_clear || 'Clear formatting');
        clearButton.title = labels.format_clear || 'Clear formatting';
        clearButton.addEventListener('mousedown', function (event) {
            event.preventDefault();
        });
        clearButton.addEventListener('click', function () {
            el.focus();
            stripSelectionFormatting(el);
        });
        bar.appendChild(clearButton);

        el.parentNode.insertBefore(bar, el);

        return bar;
    }

    function start(el) {
        if (el.classList.contains('is-editing')) {
            return;
        }
        el.dataset.original = current(el);
        el.classList.add('is-editing');
        el.contentEditable = 'true';
        if (isHtml(el)) {
            el.inlineToolbar = toolbar(el);
        }
        el.focus();
    }

    function finish(el) {
        el.contentEditable = 'false';
        el.classList.remove('is-editing');
        if (el.inlineToolbar) {
            el.inlineToolbar.parentNode.removeChild(el.inlineToolbar);
            el.inlineToolbar = null;
        }
        var value = current(el);
        if (value === el.dataset.original) {
            return;
        }
        var block = el.closest('.inline-block');
        say(bar && bar.dataset.saving ? bar.dataset.saving : '…', true);
        fetch(block.dataset.fieldUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': block.dataset.csrf},
            body: JSON.stringify({block: block.dataset.blockId, field: el.dataset.field, locale: document.documentElement.lang, value: value})
        }).then(function (response) {
            return response.json().then(function (data) {
                return {ok: response.ok && data.ok, data: data};
            });
        }).then(function (result) {
            if (result.ok) {
                show(el, result.data.value);
                refreshForm(block, el.dataset.field, result.data.value);
                say(bar && bar.dataset.saved ? bar.dataset.saved : 'Saved.', true);
            } else {
                show(el, el.dataset.original);
                say(bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.', false);
            }
        }).catch(function () {
            show(el, el.dataset.original);
            say(bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.', false);
        });
    }

    // The block's own form ("Text bearbeiten") was filled when the page was drawn: it gets a
    // text changed on the spot too, else saving that form would bring the old text back.
    function refreshForm(block, field, value) {
        var name = 'blocks[' + block.dataset.blockId + '][texts][' + document.documentElement.lang + '][' + field + ']';
        Array.prototype.forEach.call(document.getElementsByName(name), function (input) {
            input.value = value;
            input.dispatchEvent(new CustomEvent('editor:refresh'));
        });
    }

    // Every element a selector matches inside root, root itself included if it matches too -
    // so wiring a freshly inserted block (the root IS the ".inline-block") works the same as
    // the original one-time pass over the whole document at load.
    function selectAll(root, selector) {
        var list = Array.prototype.slice.call(root.querySelectorAll(selector));
        if (root.nodeType === 1 && root.matches(selector)) {
            list.unshift(root);
        }
        return list;
    }

    // Blocks are moved by dragging their handle (⠿). The order is saved when the drop ends;
    // on a phone the arrows of each block do the same. A failed save reloads the page. Shared
    // across every wire() call, not just the one a drag started in.
    function orderOf(container) {
        return Array.prototype.map.call(container.querySelectorAll(':scope > .inline-block[data-block-id]'), function (block) {
            return block.dataset.blockId;
        });
    }

    var dragged = null;
    var startOrder = '';

    // The one shared left-side panel for a block's settings (_settings_panel.twig). At most
    // one block's own "inline-settings" form lives inside it at a time; closing (or opening
    // another block's) moves the form back to its own <details> first.
    var settingsPanel = document.getElementById('inline-settings-panel');
    var settingsPanelBody = settingsPanel && settingsPanel.querySelector('.inline-settings-panel-body');
    var settingsPanelTitle = settingsPanel && settingsPanel.querySelector('.inline-settings-panel-title');
    var openSettings = null;
    var originalBlockClassName = null;
    // A dedicated, initially disabled stylesheet <link> for a live preview, never
    // the real "/design/..." one (swapping that one's href broke finding it again
    // on the very next preview, since it no longer matched "/design/" at all).
    // Loaded alongside the real stylesheet, not instead of it - only carries the
    // one block's own override rule, which wins by sitting later in the cascade.
    var previewLink = null;

    function previewLinkEl() {
        if (!previewLink) {
            previewLink = document.createElement('link');
            previewLink.rel = 'stylesheet';
            previewLink.disabled = true;
            document.head.appendChild(previewLink);
        }
        return previewLink;
    }

    function applyWidthClass(block, width) {
        block.className = block.className.replace(/\bblock-col-\S+/g, '').trim() + ' block-col-' + (width || 'full');
    }

    function closeSettingsPanel() {
        if (openSettings) {
            var block = openSettings.closest('.inline-block');
            // Undo an unsaved live preview - a real save already cleared this
            // (see saveSettings()), so this is a no-op right after saving.
            previewLinkEl().disabled = true;
            if (block && originalBlockClassName !== null) {
                block.className = originalBlockClassName;
            }
            openSettings.appendChild(openSettings.settingsForm);
            openSettings.open = false;
            if (block) {
                block.classList.remove('is-settings-active');
            }
            openSettings = null;
        }
        settingsPanel.hidden = true;
        document.body.classList.remove('inline-settings-open');
    }

    function openSettingsFor(details) {
        if (openSettings === details) {
            closeSettingsPanel();
            return;
        }
        closeSettingsPanel();
        var form = details.querySelector('form');
        if (!form) {
            return;
        }
        details.settingsForm = form;
        settingsPanelTitle.textContent = details.querySelector('summary').textContent;
        var block = details.closest('.inline-block');
        // Once in the panel, the form is no longer a descendant of its block (the panel lives
        // next to the editing bar, not inside any block) - saveSettings() needs this reference.
        form.ownerBlock = block;
        settingsPanelBody.appendChild(form);
        if (block) {
            block.classList.add('is-settings-active');
            originalBlockClassName = block.className;
        }
        settingsPanel.hidden = false;
        document.body.classList.add('inline-settings-open');
        openSettings = details;
    }

    // A setting not yet saved, shown right away: just this one block's own rule,
    // with the draft values, loaded as its own small stylesheet alongside the
    // real one and winning by cascade order - nothing is written to the database
    // until "Speichern".
    function previewSettings(form, block) {
        if (!block.dataset.previewUrl) {
            return;
        }
        var params = [];
        Array.prototype.forEach.call(form.elements, function (field) {
            var match = field.name && field.name.match(/\[settings\]\[(\w+)\]$/);
            if (!match) {
                return;
            }
            var value = field.type === 'checkbox' ? (field.checked ? '1' : '') : field.value;
            params.push('settings[' + match[1] + ']=' + encodeURIComponent(value));
        });
        var link = previewLinkEl();
        link.href = block.dataset.previewUrl + '?block=' + encodeURIComponent(block.dataset.blockId) + '&' + params.join('&');
        link.disabled = false;
    }

    // Wires one freshly rendered part of the page (the whole document at load, or just a block
    // just inserted by the "+" below): clickable text fields, the drag handle, the edit dialog.
    function wire(root) {
    selectAll(root, '[data-field]').forEach(function (el) {
        el.classList.add('inline-editable');
        el.setAttribute('tabindex', '0');
        el.addEventListener('click', function () {
            start(el);
        });
        el.addEventListener('keydown', function (event) {
            if (!el.classList.contains('is-editing')) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    start(el);
                }
                return;
            }
            if (event.key === 'Escape') {
                show(el, el.dataset.original);
                el.blur();
            } else if (event.key === 'Enter' && !isHtml(el) && !event.shiftKey) {
                event.preventDefault();
                el.blur();
            }
        });
        el.addEventListener('blur', function (event) {
            // A press on the toolbar keeps the text in edit mode.
            if (event.relatedTarget && el.inlineToolbar && el.inlineToolbar.contains(event.relatedTarget)) {
                return;
            }
            if (el.classList.contains('is-editing')) {
                finish(el);
            }
        });
    });

    selectAll(root, '.inline-block[data-block-id]').forEach(function (block) {
        var grip = block.querySelector('.inline-grip');
        if (!grip) {
            return;
        }
        grip.addEventListener('mousedown', function () {
            block.draggable = true;
        });
        grip.addEventListener('mouseup', function () {
            block.draggable = false;
        });
        block.addEventListener('dragstart', function (event) {
            dragged = block;
            startOrder = orderOf(block.parentNode).join(',');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', block.dataset.blockId);
            block.classList.add('is-dragging');
        });
        block.addEventListener('dragover', function (event) {
            if (!dragged || dragged === block || dragged.parentNode !== block.parentNode) {
                return;
            }
            event.preventDefault();
            var box = block.getBoundingClientRect();
            var before = event.clientY < box.top + box.height / 2;
            block.parentNode.insertBefore(dragged, before ? block : block.nextSibling);
        });
        block.addEventListener('dragend', function () {
            block.draggable = false;
            block.classList.remove('is-dragging');
            if (!dragged) {
                return;
            }
            var container = dragged.parentNode;
            dragged = null;
            var order = orderOf(container);
            if (order.join(',') === startOrder) {
                return;
            }
            say(bar && bar.dataset.saving ? bar.dataset.saving : '…', true);
            fetch(block.dataset.orderUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': block.dataset.csrf},
                body: JSON.stringify({order: order})
            }).then(function (response) {
                if (!response.ok) {
                    throw new Error('order');
                }
                say(bar && bar.dataset.saved ? bar.dataset.saved : 'Saved.', true);
            }).catch(function () {
                say(bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.', false);
                window.setTimeout(function () {
                    window.location.reload();
                }, 1200);
            });
        });
    });

    // "Einstellungen" moves its form into the one shared left-side panel instead of
    // unfolding inline - the panel's body is already in the page (_settings_panel.twig),
    // so this only ever relocates the block's own form node, never fetches anything.
    // Without the panel (or without fetch - the settings-save below needs it anyway),
    // the details element just unfolds in place as it always did.
    if (settingsPanel) {
        selectAll(root, 'details.inline-settings').forEach(function (details) {
            var summary = details.querySelector('summary');
            if (!summary) {
                return;
            }
            summary.addEventListener('click', function (event) {
                event.preventDefault();
                openSettingsFor(details);
            });
        });
        selectAll(root, 'form.inline-settings-form').forEach(function (form) {
            var block = form.closest('.inline-block[data-block-id]');
            if (!block) {
                return;
            }
            var timer = null;
            var onFieldChange = function (event) {
                var isWidth = event.target.name && /\[settings\]\[width\]$/.test(event.target.name);
                if (isWidth) {
                    // No round trip needed at all: a pure class swap.
                    applyWidthClass(block, event.target.value);
                    return;
                }
                window.clearTimeout(timer);
                timer = window.setTimeout(function () {
                    previewSettings(form, block);
                }, 200);
            };
            form.addEventListener('input', onFieldChange);
            form.addEventListener('change', onFieldChange);
        });
    }

    // "Text und Einstellungen bearbeiten" opens as a dialog (a floating box
    // over the page) instead of unfolding inline at the full width of the
    // page - the form can be long (every text field, the background
    // settings) and the page underneath should not jump around while it is
    // open. Without a browser that has <dialog>, the details element below
    // still works exactly as it always did, unfolding in place.
    if (typeof window.HTMLDialogElement === 'function') {
        selectAll(root, 'details.inline-edit').forEach(function (details) {
            var summary = details.querySelector('summary');
            var form = details.querySelector('form');
            if (!summary || !form) {
                return;
            }

            var dialog = document.createElement('dialog');
            dialog.className = 'inline-edit-dialog';
            var head = document.createElement('div');
            head.className = 'inline-edit-dialog-head';
            var heading = document.createElement('p');
            heading.textContent = summary.textContent;
            var closeButton = document.createElement('button');
            closeButton.type = 'button';
            closeButton.className = 'inline-edit-dialog-close';
            closeButton.setAttribute('aria-label', labels.close || 'Close');
            closeButton.innerHTML = '&times;';
            closeButton.addEventListener('click', function () {
                dialog.close();
            });
            head.appendChild(heading);
            head.appendChild(closeButton);
            dialog.appendChild(head);
            dialog.appendChild(form);
            document.body.appendChild(dialog);
            details.editDialog = dialog;

            summary.addEventListener('click', function (event) {
                event.preventDefault();
                dialog.showModal();
            });
            // A click on the backdrop (the dialog element itself, outside its content) closes it.
            dialog.addEventListener('click', function (event) {
                if (event.target === dialog) {
                    dialog.close();
                }
            });
            dialog.addEventListener('close', function () {
                details.open = false;
            });
        });
    }
    }

    wire(document);

    if (settingsPanel) {
        settingsPanel.querySelector('.inline-settings-panel-close').addEventListener('click', closeSettingsPanel);
    }

    // In edit mode a link or a button of a block is not followed.
    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('.inline-block a') : null;
        if (!link) {
            return;
        }
        event.preventDefault();
        var field = link.closest('[data-field]');
        if (field && isHtml(field)) {
            start(field);
            return;
        }
        var details = link.closest('.inline-block').querySelector('details.inline-edit');
        if (!details) {
            return;
        }
        var input;
        if (details.editDialog) {
            details.editDialog.showModal();
            input = details.editDialog.querySelector('input[name$="[button_url]"]') || details.editDialog.querySelector('input, textarea');
        } else {
            details.open = true;
            input = details.querySelector('input[name$="[button_url]"]') || details.querySelector('input, textarea');
        }
        if (input) {
            input.focus();
        }
    }, true);

    // Adding, inserting (both forms in _bar.twig/_plus.twig), deleting (the "Entfernen"
    // button of a block's own form in _block.twig) and saving a block's settings (the panel's
    // form): fetched instead of the classic submit, so none of them reloads the page -
    // up/down/toggle/duplicate/widgets and the text form stay a classic submit for now.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (form.classList.contains('inline-add') || form.classList.contains('inline-plus-form')) {
            addBlock(event, form);
        } else if (form.classList.contains('inline-steps') && event.submitter && /^delete:/.test(event.submitter.value)) {
            deleteBlock(event, form);
        } else if (form.classList.contains('inline-settings-form')) {
            saveSettings(event, form);
        }
    });

    function saveSettings(event, form) {
        event.preventDefault();
        // The form lives inside the shared panel while open, not inside its block anymore
        // (see openSettingsFor) - fall back to closest() for the (JS-less) classic-submit case.
        var block = form.ownerBlock || form.closest('.inline-block[data-block-id]');
        if (!block) {
            return;
        }
        var settings = {};
        Array.prototype.forEach.call(form.elements, function (field) {
            var match = field.name && field.name.match(/\[settings\]\[(\w+)\]$/);
            if (!match) {
                return;
            }
            if (field.type === 'checkbox') {
                settings[match[1]] = field.checked;
            } else {
                settings[match[1]] = field.value;
            }
        });
        say(bar && bar.dataset.saving ? bar.dataset.saving : '…', true);
        fetch(block.dataset.pagePath + '/settings', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': block.dataset.csrf},
            body: JSON.stringify({block: block.dataset.blockId, settings: settings})
        }).then(function (response) {
            return response.json().then(function (data) {
                return {ok: response.ok && data.ok, data: data};
            });
        }).then(function (result) {
            if (!result.ok) {
                say(bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.', false);
                return;
            }
            // Resync fields the server rejected or clamped (e.g. an invalid colour, an
            // out-of-range opacity) so the panel never shows a value that was not actually kept.
            var clean = result.data.settings || {};
            Array.prototype.forEach.call(form.elements, function (field) {
                var match = field.name && field.name.match(/\[settings\]\[(\w+)\]$/);
                if (!match || !(match[1] in clean)) {
                    return;
                }
                if (field.type === 'checkbox') {
                    field.checked = !!clean[match[1]];
                } else {
                    field.value = clean[match[1]];
                }
            });
            // The settings just saved change what the real design stylesheet contains (a
            // background, a shape, a block's column width) - swap to its new name so the
            // change is visible right away, no full reload needed. The live preview's own
            // separate stylesheet is no longer needed once the real one already has it.
            if (result.data.design_url) {
                var designLink = document.querySelector('link[href*="/design/"]');
                if (designLink) {
                    designLink.href = result.data.design_url;
                }
            }
            previewLinkEl().disabled = true;
            if ('width' in clean) {
                applyWidthClass(block, clean.width);
                originalBlockClassName = block.className;
            }
            say(bar && bar.dataset.saved ? bar.dataset.saved : 'Saved.', true);
            closeSettingsPanel();
        }).catch(function () {
            say(bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.', false);
        });
    }

    function addBlock(event, form) {
        var actionInput = form.querySelector('input[name="action"]');
        var action = actionInput ? actionInput.value : (event.submitter && event.submitter.name === 'action' ? event.submitter.value : 'add');
        var after = action === 'add' ? 'end' : action.replace(/^insert:/, '');
        var addType = (event.submitter && event.submitter.name === 'add_type')
            ? event.submitter.value
            : (form.elements.add_type ? form.elements.add_type.value : '');
        if (!addType) {
            return;
        }
        event.preventDefault();
        var holder = form.closest('[data-page-path]');
        if (!holder) {
            return;
        }
        say(bar && bar.dataset.saving ? bar.dataset.saving : '…', true);
        fetch(holder.dataset.pagePath + '/add?edit=1', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': holder.dataset.csrf},
            body: JSON.stringify({after: after, add_type: addType, 'return': form.elements['return'] ? form.elements['return'].value : ''})
        }).then(function (response) {
            return response.json().then(function (data) {
                return {ok: response.ok && data.ok, data: data};
            });
        }).then(function (result) {
            if (!result.ok) {
                say(result.data.error || (bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.'), false);
                return;
            }
            var firstBlock = document.querySelector('[id^="inline-"]');
            var anchor = after === 'start' && firstBlock ? firstBlock
                : (after === 'start' || after === 'end' ? (lastBlock() || bar) : document.getElementById('inline-' + after));
            var position = after === 'start' && firstBlock ? 'beforebegin' : 'afterend';
            if (!anchor) {
                return;
            }
            anchor.insertAdjacentHTML(position, result.data.html);
            var inserted = document.getElementById('inline-' + result.data.id);
            if (inserted) {
                // First the other scripts (the text editor): wire() moves the block's form into a dialog.
                inserted.dispatchEvent(new CustomEvent('inline:block-inserted', {bubbles: true}));
                wire(inserted);
            }
            var details = form.closest('details');
            if (details) {
                details.open = false;
            }
            say(bar && bar.dataset.saved ? bar.dataset.saved : 'Saved.', true);
        }).catch(function () {
            say(bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.', false);
        });
    }

    function lastBlock() {
        var blocks = document.querySelectorAll('[id^="inline-"]');
        return blocks.length ? blocks[blocks.length - 1] : null;
    }

    function deleteBlock(event, form) {
        event.preventDefault();
        var block = form.closest('.inline-block[data-block-id]');
        if (!block) {
            return;
        }
        say(bar && bar.dataset.saving ? bar.dataset.saving : '…', true);
        fetch(block.dataset.pagePath + '/delete?edit=1', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': block.dataset.csrf},
            body: JSON.stringify({block: block.dataset.blockId})
        }).then(function (response) {
            return response.json().then(function (data) {
                return {ok: response.ok && data.ok};
            });
        }).then(function (result) {
            if (!result.ok) {
                say(bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.', false);
                return;
            }
            var details = block.querySelector('details.inline-edit');
            if (details && details.editDialog) {
                details.editDialog.parentNode.removeChild(details.editDialog);
            }
            if (openSettings && block.contains(openSettings)) {
                closeSettingsPanel();
            }
            block.parentNode.removeChild(block);
            say(bar && bar.dataset.saved ? bar.dataset.saved : 'Saved.', true);
        }).catch(function () {
            say(bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.', false);
        });
    }
}());
