/*
  The SYNTH top bar's menus (components/top-nav.twig): each menu is a <details>. This keeps
  one open at a time, and closes it on Escape (returning focus to its title), on a click outside it or when one of its
  pages is chosen. A double-click on a named menu's title opens its first page; the narrow "Pages" menu only opens.
  On narrow screens the row under the bar (components/synth-nav.twig) scrolls sideways, starts at the current page and
  shows a focused link whole.
  The menu interaction and row start follow the CHIM 4 top bar (RANGROO/CHIM_4 ui/assets/top-nav.js).
*/
(function () {
    'use strict';

    // Keep keyboard focus visible first, then the active page when the strip changes width.
    function revealTab() {
        var current = document.querySelector('.synth-subnav .tab-button:focus') ||
            document.querySelector('.synth-subnav .tab-button.active');
        if (!current) return;
        var strip = current.closest('.synth-settings-nav') && matchMedia('(max-width: 900px)').matches
            ? current.closest('.tab-groups') : current.closest('.tab-buttons');
        if (!strip || strip.scrollWidth <= strip.clientWidth) return;
        var left = current.getBoundingClientRect().left - strip.getBoundingClientRect().left;
        if (left < 0 || left + current.offsetWidth > strip.clientWidth) {
            strip.scrollLeft += left - (strip.clientWidth - current.offsetWidth) / 2;
        }
    }
    // Fragments within Player are only visible to the browser.
    var player = document.querySelector('.synth-subnav [data-tab="player"].active');
    var quests = document.querySelector('.synth-subnav [data-tab="quests"]');
    if (player && quests) {
        var sections = Array.from(document.querySelectorAll('.synth-subnav [data-category="player"] .tab-button')).concat(quests);
        function markPlayerSection() {
            var selected = sections.find(function (link) { return link.hash === location.hash; }) || player;
            sections.forEach(function (link) {
                link.closest('.tab-group').classList.toggle('active', link.closest('.tab-group').contains(selected));
            });
            document.querySelectorAll('.synth-top-item, .synth-subnav .tab-button').forEach(function (link) {
                if (!sections.some(function (item) { return item.href === link.href; })) return;
                var active = link.href === selected.href;
                link.classList.toggle('active', active);
                if (active) link.setAttribute('aria-current', 'page');
                else link.removeAttribute('aria-current');
            });
            revealTab();
        }
        markPlayerSection();
        window.addEventListener('hashchange', markPlayerSection);
    } else {
        revealTab();
    }
    window.addEventListener('resize', revealTab);

    // A focused link of a scrolling row is shown whole; browsers leave a partly visible one where it is.
    document.addEventListener('focusin', function (event) {
        var link = event.target instanceof Element ? event.target.closest('.synth-subnav .tab-button') : null;
        if (link && (link.closest('.synth-settings-nav') || link.parentElement.scrollWidth > link.parentElement.clientWidth)) {
            link.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
    });

    function menus() {
        return Array.prototype.slice.call(document.querySelectorAll('details[data-synth-menu]'));
    }

    menus().forEach(function (menu) {
        var summary = menu.querySelector('summary');

        // A chosen page closes its menu. When the page handles the choice in place, focus would stay on a hidden link,
        // so it goes back to the menu's title.
        menu.addEventListener('click', function (event) {
            if (!event.target.closest('a[href]') || !menu.open) {
                return;
            }
            menu.open = false;
            window.setTimeout(function () {
                if (summary && !menu.open && menu.contains(document.activeElement) && document.activeElement !== summary) {
                    summary.focus();
                }
            }, 0);
        });

        // The link is clicked, not followed, so a page's own handling of it (an unsaved-changes guard) still applies.
        var title = menu.querySelector(':scope > summary.synth-top-title');
        if (title) {
            title.addEventListener('dblclick', function (event) {
                event.preventDefault();
                menu.open = false;
                var first = menu.querySelector('.synth-top-item[href]:not([aria-disabled="true"])');
                if (first) {
                    first.click();
                }
            });
        }
    });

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

    // The bar's Assistant link targets a <details> panel (#distro-assistant on Server Logs): open it and bring it into view.
    function openTarget() {
        var target = location.hash.length > 1 ? document.getElementById(decodeURIComponent(location.hash.slice(1))) : null;
        if (target && target.tagName === 'DETAILS' && !target.closest('.synth-top-nav')) {
            target.open = true;
            target.scrollIntoView({block: 'start'});
        }
    }
    window.addEventListener('hashchange', openTarget);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', openTarget, {once: true});
    } else {
        openTarget();
    }
}());
