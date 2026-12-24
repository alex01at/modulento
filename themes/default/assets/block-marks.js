// What the marker before a block (<span class="block-mark">, home/_framed.twig) stands for.
// With an id it is where links lead to: the block then stops below the header, however high
// that is here. With data-effect="fade|rise" the block appears as it is scrolled into view.
// Only blocks further
// down than the screen are ever hidden, and only by this script: without it, with reduced
// motion or while the page is edited, everything simply is there.
(function () {
    'use strict';

    if (window.modulentoBlockMarks) {
        return;
    }
    window.modulentoBlockMarks = true;

    var anchors = document.querySelectorAll('.block-mark[id]');

    // The header of a theme may stay at the top, and be two or three lines high on a phone.
    function clearHeader() {
        var header = document.querySelector('header');
        var stays = header && /sticky|fixed/.test(window.getComputedStyle(header).position);
        Array.prototype.forEach.call(anchors, function (mark) {
            mark.style.scrollMarginTop = (stays ? header.offsetHeight + 16 : 16) + 'px';
        });
    }

    if (anchors.length) {
        clearHeader();
        window.addEventListener('resize', clearHeader);
        window.addEventListener('load', function () {
            clearHeader();
            // The browser jumped before the height was known - unless the visitor moved on since.
            var target = window.location.hash.length > 1 && document.getElementById(window.location.hash.slice(1));
            if (target && target.matches('.block-mark') && Math.abs(target.getBoundingClientRect().top) < window.innerHeight / 2) {
                target.scrollIntoView({behavior: 'instant'});
            }
        });
    }

    if (!('IntersectionObserver' in window) || !Element.prototype.animate
        || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    var waiting = [];

    function show(block, effect) {
        var at = waiting.indexOf(block);
        if (at === -1) {
            return;
        }
        waiting.splice(at, 1);
        observer.unobserve(block);
        block.style.opacity = '';
        if (effect) {
            // Moving the block would tear a picture that stands still off the screen.
            var rise = effect === 'rise' && window.getComputedStyle(block).backgroundAttachment.indexOf('fixed') === -1;
            block.animate(rise
                ? [{opacity: 0, transform: 'translateY(1.75rem)'}, {opacity: 1, transform: 'none'}]
                : [{opacity: 0}, {opacity: 1}], {duration: 700, easing: 'cubic-bezier(.2, .7, .3, 1)'});
        }
    }

    var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (entry.isIntersecting) {
                show(entry.target, entry.target.previousElementSibling.dataset.effect);
            }
        });
    });

    Array.prototype.forEach.call(document.querySelectorAll('.block-mark[data-effect]'), function (mark) {
        var block = mark.nextElementSibling;
        if (!block || !block.matches('[data-home-block]') || mark.closest('.inline-block')
            || block.getBoundingClientRect().top < window.innerHeight) {
            return;
        }
        block.style.opacity = '0';
        waiting.push(block);
        observer.observe(block);
    });

    // On paper there is no scrolling.
    window.addEventListener('beforeprint', function () {
        waiting.slice().forEach(function (block) {
            show(block, '');
        });
    });
}());
