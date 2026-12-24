// Editing the texts of a page on the spot (administrators, while the page is in edit mode).
// A text marked with data-field becomes editable on click; leaving it saves it, Escape undoes.
// Rich texts (data-html) get a small toolbar. Links and buttons inside a block do not navigate
// in edit mode: a link in a rich text becomes editable, any other opens the block's form.
// Without this script the page still works: the tools and the forms under each block do the same.
(function () {
    'use strict';

    // The editing bar loads this script too, for themes that only do so for other permissions.
    if (window.modulentoInlineEdit) {
        return;
    }
    if ((!document.querySelector('.inline-block[data-block-id]') && !document.querySelector('.inline-bar')) || !window.fetch) {
        return;
    }
    window.modulentoInlineEdit = true;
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

    function saySaving() {
        say(bar && bar.dataset.saving ? bar.dataset.saving : '…', true);
    }

    function saySaved() {
        say(bar && bar.dataset.saved ? bar.dataset.saved : 'Saved.', true);
    }

    function sayFailed(message) {
        say(message || (bar && bar.dataset.failed ? bar.dataset.failed : 'Not saved.'), false);
    }

    // Everything that writes goes through here, one after the other: the server reads the
    // whole page, changes one thing and stores it again, so two at once would lose one.
    // Always resolves, to {ok, data}.
    var queue = Promise.resolve();
    var waiting = 0;

    function post(url, csrf, body) {
        waiting += 1;
        saySaving();
        queue = queue.then(function () {
            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf},
                body: JSON.stringify(body)
            }).then(function (response) {
                return response.json().then(function (data) {
                    return {ok: response.ok && !!data.ok, data: data};
                });
            }).catch(function () {
                return {ok: false, data: {}};
            });
        }).then(function (result) {
            waiting -= 1;
            return result;
        });
        return queue;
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
        post(block.dataset.fieldUrl, block.dataset.csrf, {
            block: block.dataset.blockId, field: el.dataset.field, locale: document.documentElement.lang, value: value
        }).then(function (result) {
            if (result.ok) {
                show(el, result.data.value);
                refreshForm(block, el.dataset.field, result.data.value);
                saySaved();
            } else {
                show(el, el.dataset.original);
                sayFailed(result.data.error);
            }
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

    // ---- Rows: blocks that are not full width stand side by side ----

    // How much of a row, in sixths, each width takes - the same as BlockSettings::UNITS.
    var UNITS = {full: 6, two_thirds: 4, half: 3, third: 2};
    var stack = document.querySelector('.block-stack');
    // Below this width every block takes the whole row (Design::LAYOUT_CSS).
    var narrow = window.matchMedia('(max-width: 40rem)');
    var rtl = document.documentElement.dir === 'rtl';

    function widthOf(block) {
        var match = block.className.match(/\bblock-col-(full|two_thirds|half|third)\b/);
        return match ? match[1] : 'full';
    }

    // The width on the page and in the block's own settings form, wherever that form is now.
    function setWidth(block, width) {
        block.className = block.className.replace(/\bblock-col-\S+/g, '').replace(/\s+/g, ' ').trim() + ' block-col-' + (width || 'full');
        var select = document.getElementById('width-' + block.dataset.blockId);
        if (select) {
            select.value = width || 'full';
        }
    }

    // The element the blocks are in: the stack, or on an offer page whatever holds its first block.
    function container() {
        if (stack) {
            return stack;
        }
        var first = document.querySelector('.inline-block[data-order-url]');
        return first ? first.parentNode : null;
    }

    function blocksIn(parent) {
        return parent ? Array.prototype.slice.call(parent.querySelectorAll(':scope > .inline-block[data-order-url]')) : [];
    }

    function used(row) {
        return row.reduce(function (sum, block) {
            return sum + UNITS[widthOf(block)];
        }, 0);
    }

    // The blocks as the browser wraps them; in one column, every block is a row of its own.
    function rowsOf(blocks) {
        var rows = [];
        blocks.forEach(function (block) {
            var row = rows[rows.length - 1];
            if (!row || narrow.matches || !stack || used(row) + UNITS[widthOf(block)] > 6) {
                rows.push([block]);
            } else {
                row.push(block);
            }
        });
        return rows;
    }

    function rowWith(block) {
        return rowsOf(blocksIn(block.parentNode)).filter(function (row) {
            return row.indexOf(block) !== -1;
        })[0] || [block];
    }

    // What it takes for one more block to stand in a row: its own width, and the widths of
    // the others where they have to give way. Null when the row has no room at all.
    function fit(row, wanted) {
        var rest = 6 - used(row);
        var widths = {};
        if (wanted !== 'full' && UNITS[wanted] <= rest) {
            return {width: wanted, widths: widths};
        }
        if (rest >= 2) {
            return {width: rest === 2 ? 'third' : (rest === 3 ? 'half' : 'two_thirds'), widths: widths};
        }
        if (row.length > 2) {
            return null;
        }
        var share = row.length === 1 ? 'half' : 'third';
        row.forEach(function (block) {
            widths[block.dataset.blockId] = share;
        });
        return {width: share, widths: widths};
    }

    function applyWidths(widths) {
        Object.keys(widths).forEach(function (id) {
            var block = document.getElementById('inline-' + id);
            if (block) {
                setWidth(block, widths[id]);
                keepWidth(block);
            }
        });
    }

    // A "+" of its own for a place beside a block: a copy of the one below it, which knows
    // where it belongs ("before" or "after" the block) instead of an action.
    function plusBeside(block, side, className) {
        var original = block.querySelector(':scope > details.inline-plus');
        if (!original) {
            return null;
        }
        var plus = original.cloneNode(true);
        plus.open = false;
        plus.className = 'inline-plus ' + className;
        plus.dataset.beside = block.dataset.blockId;
        plus.dataset.side = side;
        var label = bar && (side === 'before' ? bar.dataset.addBefore : bar.dataset.addAfter);
        if (label) {
            plus.querySelector('summary').setAttribute('aria-label', label);
            plus.querySelector('summary').title = label;
        }
        return plus;
    }

    // Fills what is left of every row with an empty place to insert a block, and gives every
    // block a "+" at its left and right edge while its row has room for one more.
    function refreshSlots() {
        if (!stack) {
            return;
        }
        Array.prototype.forEach.call(stack.querySelectorAll('.inline-slot, .inline-side'), function (old) {
            old.parentNode.removeChild(old);
        });
        if (narrow.matches) {
            return;
        }
        rowsOf(blocksIn(stack)).forEach(function (row) {
            var last = row[row.length - 1];
            var rest = 6 - used(row);
            var width = widthOf(last);
            if (row.length < 3) {
                row.forEach(function (block) {
                    ['before', 'after'].forEach(function (side) {
                        // The empty place next to it already is the "+" on that side.
                        if (side === 'after' && block === last && rest >= 2) {
                            return;
                        }
                        var plus = plusBeside(block, side, 'inline-side inline-side-' + side);
                        if (plus) {
                            block.appendChild(plus);
                        }
                    });
                });
            }
            var place = last;
            while (rest >= 2) {
                var slotWidth = UNITS[width] <= rest ? width : (rest === 2 ? 'third' : 'half');
                var inner = plusBeside(last, 'after', '');
                if (!inner) {
                    return;
                }
                var slot = document.createElement('div');
                slot.className = 'inline-slot block-col block-col-' + slotWidth;
                slot.appendChild(inner);
                place.parentNode.insertBefore(slot, place.nextSibling);
                place = slot;
                rest -= UNITS[slotWidth];
            }
        });
    }

    // ---- Moving a block with its handle (mouse, pen or finger) ----

    var drag = null;
    var marker = document.createElement('div');
    marker.className = 'inline-marker';
    marker.hidden = true;
    document.body.appendChild(marker);

    function box(blocks) {
        var boxes = blocks.map(function (block) {
            return block.getBoundingClientRect();
        });
        return {
            top: Math.min.apply(null, boxes.map(function (b) { return b.top; })),
            bottom: Math.max.apply(null, boxes.map(function (b) { return b.bottom; })),
            left: Math.min.apply(null, boxes.map(function (b) { return b.left; })),
            right: Math.max.apply(null, boxes.map(function (b) { return b.right; }))
        };
    }

    // Where the block would go if it were dropped here: {before: element or null, width, widths},
    // and where to draw the marker.
    function targetAt(x, y) {
        var parent = drag.block.parentNode;
        var others = blocksIn(parent).filter(function (block) {
            return block !== drag.block;
        });
        // The rows as they are on the page now, with the block still in its place.
        var rows = rowsOf(blocksIn(parent)).map(function (row) {
            return row.filter(function (block) {
                return block !== drag.block;
            });
        }).filter(function (row) {
            return row.length > 0;
        });
        if (!rows.length) {
            return null;
        }
        var area = parent.getBoundingClientRect();
        var best = 0;
        var distance = Infinity;
        rows.forEach(function (row, index) {
            var b = box(row);
            var away = y < b.top ? b.top - y : (y > b.bottom ? y - b.bottom : 0);
            if (away < distance) {
                distance = away;
                best = index;
            }
        });
        var row = rows[best];
        var edges = box(row);
        var next = others[others.indexOf(row[row.length - 1]) + 1] || null;

        if (stack && !narrow.matches) {
            var zone = Math.min(60, (edges.bottom - edges.top) / 4);
            var inside = y > edges.top + zone && y < edges.bottom - zone;
            // A full block is mostly passed over on the way up or down: only its sides mean "beside".
            var alone = row.length === 1 && widthOf(row[0]) === 'full';
            var side = (area.right - area.left) / 4;
            if (inside && (!alone || x < area.left + side || x > area.right - side)) {
                var room = fit(row, drag.width);
                if (room) {
                    var at = row.length;
                    row.some(function (block, index) {
                        var b = block.getBoundingClientRect();
                        var middle = (b.left + b.right) / 2;
                        if (rtl ? x > middle : x < middle) {
                            at = index;
                            return true;
                        }
                        return false;
                    });
                    var near = (row[at] || row[row.length - 1]).getBoundingClientRect();
                    var start = at < row.length;
                    var line = (start !== rtl) ? near.left : near.right;
                    return {
                        before: row[at] || next, width: room.width, widths: room.widths,
                        mark: {left: line - 3, top: edges.top, width: 6, height: edges.bottom - edges.top}
                    };
                }
            }
        }

        var above = y < (edges.top + edges.bottom) / 2;
        return {
            before: above ? row[0] : next, width: null, widths: {},
            mark: {left: area.left, top: (above ? edges.top : edges.bottom) - 3, width: area.right - area.left, height: 6}
        };
    }

    function follow() {
        drag.target = targetAt(drag.x, drag.y);
        marker.hidden = !drag.target;
        if (drag.target) {
            ['left', 'top', 'width', 'height'].forEach(function (side) {
                marker.style[side] = drag.target.mark[side] + 'px';
            });
        }
    }

    // Near the top or bottom of the window the page scrolls along.
    function scrollAlong() {
        if (!drag || !drag.moving) {
            return;
        }
        var edge = 90;
        var step = drag.y < edge ? drag.y - edge : (drag.y > window.innerHeight - edge ? drag.y - window.innerHeight + edge : 0);
        if (step !== 0) {
            window.scrollBy({top: step / 5, behavior: 'instant'});
            follow();
        }
        window.requestAnimationFrame(scrollAlong);
    }

    function endDrag() {
        if (drag) {
            drag.block.classList.remove('is-dragging');
            document.body.classList.remove('inline-dragging');
            marker.hidden = true;
        }
        drag = null;
    }

    function drop(block, target) {
        var parent = block.parentNode;
        var before = blocksIn(parent);
        var orderBefore = idsOf(before).join(',');
        var widths = {};
        Object.keys(target.widths).forEach(function (id) {
            widths[id] = target.widths[id];
        });
        if (target.width && target.width !== widthOf(block)) {
            widths[block.dataset.blockId] = target.width;
        }
        Array.prototype.forEach.call(parent.querySelectorAll(':scope > .inline-slot'), function (slot) {
            parent.removeChild(slot);
        });
        var last = before[before.length - 1];
        parent.insertBefore(block, target.before || (last === block ? block.nextSibling : last.nextSibling));
        applyWidths(widths);
        // Dropped on a line of its own, a narrow block must not end up in the row above or below.
        if (!target.width && rowWith(block).length > 1) {
            widths[block.dataset.blockId] = 'full';
            applyWidths(widths);
        }
        refreshSlots();
        var order = idsOf(blocksIn(parent));
        if (order.join(',') === orderBefore && !Object.keys(widths).length) {
            return;
        }
        post(block.dataset.orderUrl, block.dataset.csrf, {order: order, widths: widths}).then(function (result) {
            if (result.ok) {
                saySaved();
                return;
            }
            sayFailed(result.data.error);
            window.setTimeout(function () {
                window.location.reload();
            }, 1200);
        });
    }

    function idsOf(blocks) {
        return blocks.map(function (block) {
            return block.dataset.blockId;
        });
    }

    function wireGrip(block) {
        var grip = block.querySelector('.inline-grip');
        if (!grip || !block.dataset.orderUrl) {
            return;
        }
        grip.addEventListener('pointerdown', function (event) {
            if (event.button !== 0 || drag) {
                return;
            }
            event.preventDefault();
            grip.setPointerCapture(event.pointerId);
            drag = {block: block, width: widthOf(block), fromX: event.clientX, fromY: event.clientY, x: event.clientX, y: event.clientY, moving: false, target: null};
        });
        grip.addEventListener('pointermove', function (event) {
            if (!drag || drag.block !== block) {
                return;
            }
            drag.x = event.clientX;
            drag.y = event.clientY;
            if (!drag.moving) {
                if (Math.abs(drag.x - drag.fromX) + Math.abs(drag.y - drag.fromY) < 6) {
                    return;
                }
                drag.moving = true;
                block.classList.add('is-dragging');
                document.body.classList.add('inline-dragging');
                window.requestAnimationFrame(scrollAlong);
            }
            follow();
        });
        grip.addEventListener('pointerup', function () {
            if (!drag || drag.block !== block) {
                return;
            }
            var target = drag.moving ? drag.target : null;
            endDrag();
            if (target) {
                flushSettings().then(function () {
                    drop(block, target);
                });
            }
        });
        grip.addEventListener('pointercancel', endDrag);
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && drag) {
            event.preventDefault();
            endDrag();
        }
    });

    // The one shared left-side panel for a block's settings (_settings_panel.twig). At most
    // one block's own "inline-settings" form lives inside it at a time; closing (or opening
    // another block's) moves the form back to its own <details> first.
    var settingsPanel = document.getElementById('inline-settings-panel');
    var settingsPanelBody = settingsPanel && settingsPanel.querySelector('.inline-settings-panel-body');
    var settingsPanelTitle = settingsPanel && settingsPanel.querySelector('.inline-settings-panel-title');
    var openSettings = null;
    var originalWidth = null;
    // Whether the open panel holds something not saved yet.
    var settingsChanged = false;
    // The section last worked in stays open from one block to the next.
    var lastSection = 'layout';
    var previewTimer = null;

    // The stylesheet with the blocks' backgrounds, shapes and text colours. While something
    // in the panel is not saved yet, a second one with the draft values takes its place - the
    // whole stylesheet, so a setting switched off is gone too. The real one is only set aside
    // (media), never removed, so going back needs no loading.
    var designLinks = document.querySelectorAll('link[rel="stylesheet"][href*="/design/"]');
    var designLink = designLinks.length ? designLinks[designLinks.length - 1] : null;
    var previewLink = null;
    var styleTurn = 0;

    function loadStyle(href, then) {
        if (!designLink) {
            return;
        }
        styleTurn += 1;
        var turn = styleTurn;
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.addEventListener('load', function () {
            // Something newer was asked for meanwhile.
            if (turn !== styleTurn) {
                link.parentNode.removeChild(link);
                return;
            }
            then(link);
        });
        link.addEventListener('error', function () {
            link.parentNode.removeChild(link);
        });
        link.href = href;
        designLink.parentNode.insertBefore(link, (previewLink || designLink).nextSibling);
    }

    function dropPreview() {
        window.clearTimeout(previewTimer);
        styleTurn += 1;
        if (designLink) {
            designLink.media = 'all';
        }
        if (previewLink) {
            previewLink.parentNode.removeChild(previewLink);
            previewLink = null;
        }
    }

    // The saved values, once the panel's changes are stored.
    function useDesign(url) {
        window.clearTimeout(previewTimer);
        if (!url) {
            return;
        }
        loadStyle(url, function (link) {
            designLink.parentNode.removeChild(designLink);
            designLink = link;
            if (previewLink) {
                previewLink.parentNode.removeChild(previewLink);
                previewLink = null;
            }
        });
    }

    function openBlock() {
        return openSettings ? openSettings.closest('.inline-block') : null;
    }

    // A width that is saved by something else than the panel (inserting, moving) is what
    // closing the panel goes back to from now on.
    function keepWidth(block) {
        if (block === openBlock()) {
            originalWidth = widthOf(block);
        }
    }

    function closeSettingsPanel() {
        if (openSettings) {
            var block = openBlock();
            // Undo what was only a preview - right after saving there is nothing left to undo.
            if (settingsChanged) {
                dropPreview();
                openSettings.settingsForm.reset();
                Array.prototype.forEach.call(openSettings.settingsForm.querySelectorAll('[data-background-toggle]'), function (select) {
                    select.dispatchEvent(new Event('change'));
                });
                if (block) {
                    setWidth(block, originalWidth);
                }
                settingsChanged = false;
                refreshSlots();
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
            originalWidth = widthOf(block);
        }
        settingsPanel.hidden = false;
        document.body.classList.add('inline-settings-open');
        openSettings = details;
        settingsChanged = false;
        Array.prototype.forEach.call(form.querySelectorAll('.settings-section'), function (section) {
            section.open = section.dataset.section === lastSection;
        });
    }

    // The values of a settings form, by name.
    function settingsOf(form) {
        var settings = {};
        Array.prototype.forEach.call(form.elements, function (field) {
            var match = field.name && field.name.match(/\[settings\]\[(\w+)\]$/);
            if (!match || (field.type === 'radio' && !field.checked)) {
                return;
            }
            settings[match[1]] = field.type === 'checkbox' ? field.checked : field.value;
        });
        return settings;
    }

    // A setting not yet saved, shown right away. Nothing is written until "Speichern".
    function previewSettings(form, block) {
        if (!block.dataset.previewUrl) {
            return;
        }
        var settings = settingsOf(form);
        var params = Object.keys(settings).map(function (name) {
            var value = settings[name] === true ? '1' : (settings[name] === false ? '' : settings[name]);
            return 'settings[' + name + ']=' + encodeURIComponent(value);
        });
        loadStyle(block.dataset.previewUrl + '?block=' + encodeURIComponent(block.dataset.blockId) + '&' + params.join('&'), function (link) {
            if (previewLink) {
                previewLink.parentNode.removeChild(previewLink);
            }
            previewLink = link;
            designLink.media = 'not all';
        });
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

    selectAll(root, '.inline-block[data-block-id]').forEach(wireGrip);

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
            var onFieldChange = function (event) {
                if (!event.target.name || !/\[settings\]/.test(event.target.name) || !openSettings || openSettings.settingsForm !== form) {
                    return;
                }
                settingsChanged = true;
                if (/\[width\]$/.test(event.target.name)) {
                    // No round trip needed at all: a pure class swap.
                    setWidth(block, event.target.value);
                    refreshSlots();
                    return;
                }
                window.clearTimeout(previewTimer);
                previewTimer = window.setTimeout(function () {
                    previewSettings(form, block);
                }, 150);
            };
            Array.prototype.forEach.call(form.querySelectorAll('.settings-section > summary'), function (summary) {
                summary.addEventListener('click', function () {
                    lastSection = summary.parentNode.dataset.section;
                });
            });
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
    refreshSlots();
    narrow.addEventListener('change', refreshSlots);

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
            event.preventDefault();
            saveSettings(form).then(function (ok) {
                if (ok) {
                    closeSettingsPanel();
                }
            });
        } else if ((form.classList.contains('inline-steps') || form.classList.contains('inline-edit-form') || form.classList.contains('inline-widget-form'))
            && (settingsChanged || waiting > 0) && form.requestSubmit) {
            // These reload the page: first store what is still only in the panel or on its way.
            event.preventDefault();
            var submitter = event.submitter;
            flushSettings().then(function (ok) {
                if (ok) {
                    form.requestSubmit(submitter);
                }
            });
        }
    });

    // Stores what is still only a preview in the open panel, and waits for everything already
    // on its way. Whatever changes the page next (inserting, moving, deleting) builds on what
    // the administrator sees, so that has to be on the server first.
    function flushSettings() {
        if (openSettings && settingsChanged) {
            return saveSettings(openSettings.settingsForm);
        }
        return queue.then(function () {
            return true;
        });
    }

    // Resolves to whether it was stored.
    function saveSettings(form) {
        // The form lives inside the shared panel while open, not inside its block anymore.
        var block = form.ownerBlock || form.closest('.inline-block[data-block-id]');
        if (!block) {
            return Promise.resolve(false);
        }
        var sent = settingsOf(form);
        window.clearTimeout(previewTimer);
        return post(block.dataset.pagePath + '/settings', block.dataset.csrf, {block: block.dataset.blockId, settings: sent}).then(function (result) {
            if (!result.ok) {
                sayFailed(result.data.error);
                return false;
            }
            var clean = result.data.settings || {};
            var unchanged = JSON.stringify(settingsOf(form)) === JSON.stringify(sent);
            Array.prototype.forEach.call(form.elements, function (field) {
                var match = field.name && field.name.match(/\[settings\]\[(\w+)\]$/);
                if (!match) {
                    return;
                }
                // Show what the server really kept (an opacity out of range, say).
                if (unchanged && match[1] in clean) {
                    if (field.type === 'checkbox') {
                        field.checked = !!clean[match[1]];
                    } else if (field.type === 'radio') {
                        field.checked = field.value === clean[match[1]];
                    } else {
                        field.value = clean[match[1]];
                    }
                }
                // What is stored now is what closing the panel goes back to (form.reset()).
                if (field.type === 'checkbox' || field.type === 'radio') {
                    field.defaultChecked = field.checked;
                } else if (field.options) {
                    Array.prototype.forEach.call(field.options, function (option) {
                        option.defaultSelected = option.selected;
                    });
                } else {
                    field.defaultValue = field.value;
                }
            });
            if (unchanged) {
                settingsChanged = false;
                setWidth(block, clean.width || 'full');
                refreshSlots();
                useDesign(result.data.design_url);
            }
            keepWidth(block);
            saySaved();
            return true;
        });
    }

    // Where a "+" inserts: after which block, how wide, and what the others have to give up.
    function placeOf(form, submitter) {
        var plus = form.closest('details.inline-plus');
        var beside = plus && plus.dataset.beside ? document.getElementById('inline-' + plus.dataset.beside) : null;
        if (beside) {
            var row = rowWith(beside);
            var width = widthOf(beside);
            var room = fit(row, width === 'full' ? 'half' : width);
            var blocks = blocksIn(beside.parentNode);
            var before = blocks[blocks.indexOf(beside) - 1];
            return {
                after: plus.dataset.side === 'before' ? (before ? before.dataset.blockId : 'start') : beside.dataset.blockId,
                width: room ? room.width : 'full',
                widths: room ? room.widths : {}
            };
        }
        var action = form.querySelector('input[name="action"]');
        action = action ? action.value : (submitter && submitter.name === 'action' ? submitter.value : 'add');
        if (action === 'add') {
            return {after: 'end', width: 'full', widths: {}};
        }
        var after = action.replace(/^insert:/, '');
        var owner = document.getElementById('inline-' + after);
        // The "+" under a block opens a new row, so it goes below everything beside that block.
        if (owner && stack && !narrow.matches) {
            var all = rowWith(owner);
            after = all[all.length - 1].dataset.blockId;
        }
        return {after: after, width: stack ? 'full' : null, widths: {}};
    }

    function addBlock(event, form) {
        var submitter = event.submitter;
        var addType = (submitter && submitter.name === 'add_type')
            ? submitter.value
            : (form.elements.add_type ? form.elements.add_type.value : '');
        var holder = form.closest('[data-page-path]');
        if (!addType || !holder) {
            return;
        }
        event.preventDefault();
        var details = form.closest('details');
        flushSettings().then(function (ok) {
            if (!ok) {
                return null;
            }
            var place = placeOf(form, submitter);
            return post(holder.dataset.pagePath + '/add?edit=1', holder.dataset.csrf, {
                after: place.after, add_type: addType, width: place.width, widths: place.widths,
                'return': form.elements['return'] ? form.elements['return'].value : ''
            }).then(function (result) {
                if (!result.ok) {
                    sayFailed(result.data.error);
                    return;
                }
                if (details) {
                    details.open = false;
                }
                insertBlock(result.data, place);
                saySaved();
                useDesign(result.data.design_url);
            });
        });
    }

    function insertBlock(data, place) {
        var parent = container();
        var blocks = blocksIn(parent);
        var after = document.getElementById('inline-' + place.after);
        if (place.after === 'start' && blocks.length) {
            blocks[0].insertAdjacentHTML('beforebegin', data.html);
        } else if (after || blocks.length) {
            (after || blocks[blocks.length - 1]).insertAdjacentHTML('afterend', data.html);
        } else if (stack) {
            stack.insertAdjacentHTML('beforeend', data.html);
        } else if (bar) {
            bar.insertAdjacentHTML('afterend', data.html);
        }
        applyWidths(place.widths);
        var inserted = document.getElementById('inline-' + data.id);
        if (inserted) {
            // First the other scripts (the text editor): wire() moves the block's form into a dialog.
            inserted.dispatchEvent(new CustomEvent('inline:block-inserted', {bubbles: true}));
            wire(inserted);
        }
        refreshSlots();
    }

    function deleteBlock(event, form) {
        event.preventDefault();
        var block = form.closest('.inline-block[data-block-id]');
        if (!block) {
            return;
        }
        // What was only tried out on the block itself goes with it.
        (openBlock() === block ? queue : flushSettings()).then(function () {
            return post(block.dataset.pagePath + '/delete?edit=1', block.dataset.csrf, {block: block.dataset.blockId});
        }).then(function (result) {
            if (!result.ok) {
                sayFailed(result.data.error);
                return;
            }
            var details = block.querySelector('details.inline-edit');
            if (details && details.editDialog) {
                details.editDialog.parentNode.removeChild(details.editDialog);
            }
            if (openBlock() === block) {
                closeSettingsPanel();
            }
            block.parentNode.removeChild(block);
            refreshSlots();
            saySaved();
        });
    }
}());
