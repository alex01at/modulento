// Lets a block appear as it is scrolled into view, when its settings ask for it
// (<span class="block-mark" data-effect="fade|rise"> before the block). Only blocks further
// down than the screen are ever hidden, and only by this script: without it, with reduced
// motion or while the page is edited, everything simply is there.
(function () {
    'use strict';

    if (window.modulentoBlockEffects) {
        return;
    }
    window.modulentoBlockEffects = true;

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
