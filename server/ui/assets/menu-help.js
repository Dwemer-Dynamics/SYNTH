/* Local menu help. Only public navigation labels and reviewed page summaries enter the results. */
document.addEventListener('synth:menu-help', function mount() {
    'use strict';

    var nav = document.querySelector('.synth-top-nav');
    var template = document.getElementById('synth-menu-help-template');
    if (!nav || !template || !nav.querySelector('[data-synth-menu] a.synth-top-item[href]')) { return; }
    var fragment = template.content.cloneNode(true);
    var root = fragment.querySelector('[data-menu-help]');
    if (!root || !('showPopover' in HTMLElement.prototype)) { return; }
    var panel = root.querySelector('#synth-menu-help');
    var search = panel.querySelector('input');
    var results = panel.querySelector('.synth-help-results');
    var status = panel.querySelector('[role="status"]');
    var descriptions = new Map([
        ['Events', 'Review events in this playthrough.'],
        ['AI Responses', 'Review generated dialogue.'],
        ['Memories', 'Browse remembered events.'],
        ['SYNTH Diaries', 'Read diary entries.'],
        ['Diary Calendar', 'Find diary entries by date.'],
        ['Active Quests', 'Check current quests.'],
        ['Background Life Map', 'Locate background activity on the map.'],
        ['Narration', 'Find narrator settings.'],
        ['Profiles', 'Find character profiles.'],
        ['NPC Biographies', 'Browse character backgrounds.'],
        ['Locations', 'Browse known places.'],
        ['Action Catalog', 'Review available actions.'],
        ['LLM', 'Find language model settings.'],
        ['TTS', 'Find text-to-speech settings.'],
        ['TTS Studio', 'Find voice samples and pronunciations.'],
        ['STT', 'Find speech recognition settings.'],
        ['API Keys', 'Find provider credentials settings.'],
        ['System Health', 'Check server health.'],
        ['Cost Breakdown', 'Review usage costs.'],
        ['Playthrough Manager', 'Find saved playthroughs.']
    ]);

    // Closed details still contain available pages. Use the menu whose summary is on screen.
    function pages() {
        var links = new Map();
        document.querySelectorAll('.synth-top-nav [data-synth-menu]').forEach(function (menu) {
            if (!menu.querySelector('summary').getClientRects().length) { return; }
            menu.querySelectorAll('a.synth-top-item[href]').forEach(function (link) {
                if (link.closest('[hidden], [inert], [aria-hidden="true"], [aria-disabled="true"]')) { return; }
                // Check CSS on the item and its section without opening the details element.
                for (var part = link; part !== menu; part = part.parentElement) {
                    var style = getComputedStyle(part);
                    if (style.display === 'none' || style.visibility !== 'visible') { return; }
                }
                var label = link.querySelector('span:last-child');
                if (!label || label.hidden || getComputedStyle(label).display === 'none') { return; }
                var name = label.textContent.trim();
                if (name && !links.has(name)) { links.set(name, link); }
            });
        });
        return links;
    }

    function render() {
        var query = search.value.trim().toLowerCase();
        results.replaceChildren();
        pages().forEach(function (link, name) {
            var description = descriptions.get(name) || '';
            if (!(name + ' ' + description).toLowerCase().includes(query)) { return; }
            var button = document.createElement('button');
            button.type = 'button';
            button.textContent = name;
            if (description) {
                var detail = document.createElement('small');
                detail.textContent = description;
                button.appendChild(detail);
            }
            button.addEventListener('click', function () {
                // Keep page-specific click guards. Never navigate using a copied URL.
                if (pages().get(name) !== link) { render(); return; }
                panel.hidePopover();
                link.click();
            });
            results.appendChild(button);
        });
        status.textContent = results.childElementCount ? results.childElementCount + ' results' : 'No matching pages';
        results.scrollTop = 0;
    }

    panel.addEventListener('beforetoggle', function (event) {
        if (event.newState === 'open') {
            search.value = '';
            render();
        }
    });
    search.addEventListener('input', render);
    var lifetime = new AbortController();
    window.matchMedia('(max-width: 1000px)').addEventListener('change', function () {
        if (panel.matches(':popover-open')) { render(); }
    }, {signal: lifetime.signal});
    var toggle = root.querySelector('.synth-help-toggle');
    document.addEventListener('synth:menu-help-off', function () {
        lifetime.abort();
        toggle.remove();
        root.remove();
        stylesheet.remove();
        document.addEventListener('synth:menu-help', mount, {once: true});
    }, {once: true});
    // Keep every existing link in place. Do not expose an unstyled control if the stylesheet fails.
    var stylesheet = fragment.querySelector('link');
    stylesheet.addEventListener('load', function () {
        nav.appendChild(toggle);
        root.hidden = false;
    }, {once: true, signal: lifetime.signal});
    document.body.appendChild(fragment);
}, {once: true});
