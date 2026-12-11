/*
  The SYNTH top bar's menus (components/top-nav.twig): each menu is a <details>. This keeps
  one open at a time, and closes it on Escape (returning focus to its title) or on a click outside it.
*/
(function () {
    'use strict';

    function menus() {
        return Array.prototype.slice.call(document.querySelectorAll('details[data-synth-menu]'));
    }

    document.addEventListener('toggle', function (event) {
        var opened = event.target;
        if (!(opened instanceof HTMLDetailsElement) || !opened.hasAttribute('data-synth-menu') || !opened.open) {
            return;
        }
        menus().forEach(function (menu) {
            if (menu !== opened) {
                menu.open = false;
            }
        });
    }, true);

    document.addEventListener('click', function (event) {
        menus().forEach(function (menu) {
            if (menu.open && !menu.contains(event.target)) {
                menu.open = false;
            }
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        menus().forEach(function (menu) {
            if (menu.open) {
                menu.open = false;
                var summary = menu.querySelector('summary');
                if (summary && menu.contains(document.activeElement)) {
                    summary.focus();
                }
            }
        });
    });
}());
