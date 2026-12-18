// Search rendered pages and settings. Only the editor supplies live controls.
(() => {
    'use strict';
    const dialog = document.querySelector('dialog.st-nav-search[data-search]');
    if (!dialog || window !== window.top) return;
    const trigger = document.querySelector('.synth-settings-nav [data-search-open]');
    const field = dialog.querySelector('input');
    const list = dialog.querySelector('[role=listbox]');
    const status = dialog.querySelector('[role=status]');
    const catalogLink = dialog.querySelector('[data-catalog]');
    const editor = document.querySelector('[data-page="settings"]');
    const {h} = SynthUi.dom;
    let catalog = [];
    let reveal;
    let active;
    let catalogSource;
    let promptSource;
    let pluginSource;
    const connectors = new Map();
    const tabs = new Map([['llm', 'llm'], ['ttscfg', 'tts'], ['sttcfg', 'stt'], ['pipvision', 'itt']]);

    const available = link =>
        link.matches('.synth-top-all a.synth-top-item[href]') && link.isConnected &&
        !link.closest('[disabled], [hidden], [inert], [aria-disabled="true"], [aria-hidden="true"]');

    const current = source => available(source.link) && source.link.href === source.href;

    // The roleplay gallery also uses pipvision. Only configuration links lead to the workbench.
    const configurationTab = (link, root) => {
        if (!root?.dataset.uiBase || !available(link) || link.origin !== location.origin) return;
        const address = new URL(link.href);
        const config = new URL(SynthUi.url.for(root).ui('/configuration'), location.href);
        const params = address.searchParams;
        if (config.origin !== location.origin || address.pathname !== config.pathname ||
            address.username || address.password || address.hash || params.getAll('tab').length !== 1 ||
            [...params.keys()].some(key => /^(tab\[|(?:record|section|settings_tab|prompt)(?:$|\[))/.test(key))) return;
        const tab = params.get('tab');
        if (tab === 'serverplugins' && [...params.keys()].some(key => /^package($|\[)/.test(key))) return;
        return tab;
    };

    const currentPlugin = source => pluginSource === source && current(source) &&
        source.link.lastElementChild?.textContent === source.label &&
        configurationTab(source.link, document.querySelector('.synth-page-root[data-api-root]')) === 'serverplugins';

    const currentConnector = source => connectors.get(source.kind) === source && current(source) &&
        source.link.lastElementChild?.textContent === source.label &&
        tabs.get(configurationTab(source.link, document.querySelector('.synth-page-root[data-api-root]'))) === source.kind;

    const records = new Map();
    let nameTimer;
    const nameGroups = [
        {kind: 'profile', tab: 'profiles', label: 'Profiles', group: 'Profiles'},
        {kind: 'npc', tab: 'npc', label: 'SYNTH NPCs', group: 'NPCs'},
    ];

    // Only the unique bare menu destination may supply an editor URL.
    const nameLink = ({tab, label}) => {
        const root = document.querySelector('.synth-page-root[data-api-root]');
        if (!root?.dataset.uiBase || !root.dataset.apiRoot) return;
        const href = new URL(SynthUi.url.for(root).ui('/configuration?tab=' + tab), location.href).href;
        const links = [...document.querySelectorAll('.synth-top-all a.synth-top-item[href]')]
            .filter(link => available(link) && link.origin === location.origin && link.href === href);
        if (links.length === 1 && links[0].lastElementChild?.textContent === label) return links[0];
    };

    const currentNames = source => dialog.open && records.get(source.kind) === source &&
        field.value.trim() === source.query && current(source) && nameLink(source) === source.link;

    const clearNames = () => {
        clearTimeout(nameTimer);
        for (const source of records.values()) source.controller.abort();
        records.clear();
    };

    // Each request owns one group for one input generation, even if a previous query repeats.
    const readNames = async source => {
        if (!currentNames(source)) return;
        const {kind, link, query, controller} = source;
        try {
            const root = document.querySelector('.synth-page-root[data-api-root]');
            const path = '/names/catalog?' + new URLSearchParams({kind, q: query});
            const reply = await SynthUi.api.json(SynthUi.url.for(root).root(path), {signal: controller.signal});
            if (!currentNames(source)) return;
            if (!Array.isArray(reply.items) || reply.items.length > 6) throw new Error();
            const seen = new Set();
            source.items = reply.items.map(({id, label}) => {
                if (!Number.isInteger(id) || id < 1 || id > 2147483647 || seen.has(id) ||
                    typeof label !== 'string' || !label.trim()) throw new Error();
                seen.add(id);
                const address = new URL(source.href);
                address.searchParams.set(kind, id);
                if (kind === 'npc') address.searchParams.set('npcTab', 'general');
                const where = (kind === 'npc' ? 'NPC #' : 'Profile #') + id;
                return {link, label, where, names: source, destination: address.href};
            });
            source.status = '';
        } catch {
            if (!currentNames(source)) return;
            source.items = [];
            source.status = source.group + ' unavailable.';
        }
        render(active);
    };

    const searchNames = event => {
        clearNames();
        const query = field.value.trim();
        const length = [...query].length;
        if (dialog.open && !event.isComposing && event.type !== 'compositionstart' &&
            length >= 2 && length <= 64 && !/[\p{Cc}\p{Cs}]/u.test(field.value)) {
            for (const group of nameGroups) {
                const link = nameLink(group);
                if (link) records.set(group.kind, {...group, link, href: link.href, query,
                    controller: new AbortController(), status: 'Loading ' + group.group.toLowerCase() + '…'});
            }
            if (records.size) nameTimer = setTimeout(() => records.forEach(readNames), 250);
        }
        render();
    };

    // Studio tabs inherit access from the single compact Studio entry, including after a menu change.
    const studio = dialog.querySelector('template[data-studio]');
    const studioPages = items => {
        const root = document.querySelector('.synth-page-root[data-ui-base]');
        if (!studio || !root?.dataset.uiBase) return;
        const base = new URL(SynthUi.url.for(root).ui('/tts-studio'), location.href);
        const parents = items.filter(item => item.link.href === base.href);
        if (base.origin !== location.origin || parents.length !== 1 || parents[0].label !== studio.dataset.studio) return;
        const {link, label} = parents[0];
        const seen = new Set(items.map(item => item.link.href));
        for (const tab of studio.content.querySelectorAll('a[href]')) {
            const href = tab.getAttribute('href');
            let destination;
            try { destination = new URL(href, location.href).href; } catch { continue; }
            if (seen.has(destination) || !tab.textContent.trim() || !destination.startsWith(base.href)) continue;
            const suffix = destination.slice(base.href.length);
            if (!/^(?:\?tab=[a-z0-9_-]+|\/(?:fillers|pronunciations))$/.test(suffix)) continue;
            seen.add(destination);
            items.push({link, destination, label: tab.textContent, icon: tab.dataset.icon,
                where: link.closest('.synth-top-section').dataset.menuLabel + ' › ' + label});
        }
    };

    // The compact menu contains one copy of each destination even on desktop.
    const pages = () => {
        const items = [];
        catalogLink.hidden = true;
        catalogSource = null;
        for (const link of document.querySelectorAll('.synth-top-all a.synth-top-item[href]')) {
            if (!available(link) || !link.lastElementChild) continue;
            if (link.hasAttribute('data-settings-section')) {
                if (editor && !reveal) continue;
                if (!editor && catalogLink.hidden) {
                    const address = new URL(link.href);
                    address.hash = 'search-settings';
                    catalogSource = {link, href: link.href};
                    catalogLink.href = address.href;
                    catalogLink.hidden = false;
                }
            }
            const section = link.closest('.synth-top-section');
            const where = section.dataset.menuLabel + ' › ' + section.querySelector('.synth-top-section-head').textContent;
            items.push({label: link.lastElementChild.textContent, icon: link.firstElementChild.textContent, where, link});
        }
        studioPages(items);
        return items;
    };

    // Outside the editor, join the optional index to the current compact menu.
    const settings = menu => {
        if (editor) return catalog;
        const destinations = SynthUi.settingDestinations;
        if (!Array.isArray(destinations)) return [];
        const sections = new Map();
        for (const {link, label} of menu) {
            const category = link.dataset.settingsSection;
            if (!category || sections.has(category) || link.origin !== location.origin) continue;
            const params = new URL(link.href).searchParams;
            if (params.get('tab') === 'settings' && params.get('settings_tab') === category) {
                sections.set(category, {link, label});
            }
        }
        const items = [];
        const seen = new Set();
        for (const entry of destinations) {
            const {key, label, category, section, id} = entry ?? {};
            const page = sections.get(category);
            if (!page || ![key, label, section, id].every(value => typeof value === 'string' && value.trim()) ||
                !/^setting-global-[A-Za-z0-9_-]+$/.test(id) || seen.has(id)) continue;
            seen.add(id);
            const where = 'Settings › ' + page.label + ' › ' + section + ' · ' + key;
            const text = [label, where, entry.aliases].join(' ').toLowerCase();
            items.push({link: page.link, id, label, where, text});
        }
        return items;
    };

    // Keep the active descendant inside the scrollable result area.
    const select = option => {
        if (!option || active === option) return;
        active?.setAttribute('aria-selected', 'false');
        active = option;
        active.setAttribute('aria-selected', 'true');
        field.setAttribute('aria-activedescendant', active.id);
        active.scrollIntoView({block: 'nearest'});
    };

    // Prefer name matches, preserving menu order for ties and duplicate names.
    const render = (previous = null) => {
        const plugins = pluginSource && currentPlugin(pluginSource) ? pluginSource : null;
        const prompts = promptSource && current(promptSource) ? promptSource : null;
        const terms = field.value.toLowerCase().split(/\s+/).filter(Boolean);
        list.replaceChildren();
        field.removeAttribute('aria-activedescendant');
        active = null;
        let count = 0;
        const menu = pages();
        const sources = [...connectors.values()].filter(currentConnector);
        const names = [...records.values()].filter(currentNames);
        const rows = sources.flatMap(source => source.items ?? []);
        for (const [kind, items, limit] of [['Settings', settings(menu), 12], ['Pages', menu, 8],
            ['Connectors', rows, 6], ['Prompts', prompts?.items ?? [], 6], ['Plugins', plugins?.items ?? [], 6],
            ...names.map(source => [source.group, source.items ?? [], 6])]) {
            if (!terms.length) break;
            const rank = item => {
                const name = item.label.toLowerCase();
                return (terms.every(term => name.includes(term)) ? 2 : 0) + Number(name.startsWith(terms[0]));
            };
            const matches = items.filter(item => {
                // Name results already matched this query under the database locale.
                if (item.names) return true;
                const text = item.text ?? (item.label + ' ' + item.where).toLowerCase();
                return terms.every(term => text.includes(term));
            }).sort((a, b) => rank(b) - rank(a)).slice(0, limit);
            if (!matches.length) continue;
            const group = h('div', {role: 'group', 'aria-label': kind},
                h('div', {class: 'st-nav-search-group', 'aria-hidden': 'true', text: kind}));
            for (const item of matches) {
                const source = item.link?.href;
                const address = new URL(item.destination ?? source ?? location.href);
                if (item.plugin) address.searchParams.set('package', item.label);
                else if (item.connector) address.searchParams.set('record', item.record);
                else if (kind === 'Prompts') address.searchParams.set('prompt', item.label);
                else if (kind === 'Settings') {
                    if (editor) address.searchParams.set('settings_tab', item.category);
                    address.hash = item.id;
                }
                const option = h('a', {role: 'option', id: 'st-option-' + count++, href: address.href, tabindex: -1,
                    title: item.names || item.plugin || item.connector || kind === 'Prompts' || (kind === 'Settings' && !editor) ? item.label + ' · ' + item.where : null},
                    h('span', {text: item.icon ? item.icon + ' ' + item.label : item.label}),
                    h('span', {class: 'synth-muted', text: item.where}));
                const activate = event => {
                    if (!dialog.open || !list.contains(option)) return event.preventDefault();
                    const offPage = kind === 'Settings' && !editor;
                    const liveRows = offPage ? settings(pages()) : kind === 'Pages' ? pages() : null;
                    const stale = liveRows && !liveRows.some(row =>
                        row.link === item.link && row.destination === item.destination && row.id === item.id &&
                        row.label === item.label && row.where === item.where);
                    if (item.names && (!currentNames(item.names) || !item.names.items.includes(item) ||
                        option.firstElementChild?.textContent !== item.label || option.lastElementChild?.textContent !== item.where ||
                        document.querySelector('dialog[open]:not(.st-nav-search), .pf-section[inert], [data-pf-list][aria-busy="true"]'))) {
                        event.preventDefault();
                        render(active);
                        return;
                    }
                    if (stale || (item.plugin && (!currentPlugin(item.plugin) || !item.plugin.items.includes(item))) ||
                        (item.connector && (!currentConnector(item.connector) || !item.connector.items.includes(item))) ||
                        option.href !== address.href || (item.link && (!available(item.link) || item.link.href !== source))) {
                        event.preventDefault();
                        render();
                        return;
                    }
                    if (event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
                    dialog.close();
                    if (item.destination || item.plugin || item.connector || offPage || kind === 'Prompts') return;
                    event.preventDefault();
                    // Reuse the original category handler and the browser's leave-page guard.
                    if (item.link) item.link.click();
                    else reveal(item);
                };
                option.addEventListener('click', activate);
                option.addEventListener('auxclick', activate);
                group.append(option);
            }
            list.append(group);
        }
        list.scrollTop = 0;
        const prior = previous && [...list.querySelectorAll('[role=option]')].find(option => option.href === previous.href);
        select(prior || list.querySelector('[role=option]'));
        const loading = sources.some(source => !source.items);
        const unavailable = sources.filter(source => source.failed).map(source => source.kind.toUpperCase());
        const truncated = sources.filter(source => source.truncated).map(source => source.kind.toUpperCase());
        const summary = !terms.length ? '' : count ? count + ' shown.'
            : loading || names.some(source => !source.items) || (plugins && !plugins.items) || (prompts && !prompts.items) ? '' : 'Nothing matches. Try another word.';
        status.textContent = [summary, loading && 'Loading connectors…',
            unavailable.length && 'Connectors unavailable: ' + unavailable.join(', ') + '.',
            truncated.length && 'First 500 only: ' + truncated.join(', ') + '.', prompts?.status, plugins?.status,
            ...names.map(source => source.status)].filter(Boolean).join(' ');
    };

    // Only read searchable metadata. Reopening retries an unavailable or older server.
    const readPrompts = async (source, root) => {
        const {link, controller} = source;
        try {
            const reply = await SynthUi.api.json(SynthUi.url.for(root).root('/prompt-catalog'), {signal: controller.signal});
            if (promptSource !== source || !dialog.open) return;
            if (!Array.isArray(reply.items) || reply.total !== reply.items.length) throw new Error();
            source.items = reply.items.map(({prompt_key: label, description}) => {
                if (!label || typeof label !== 'string' || (description !== null && typeof description !== 'string')) throw new Error();
                return {link, label, where: description || 'Prompts Manager', text: (label + ' ' + (description || '')).toLowerCase()};
            });
            source.status = '';
        } catch {
            if (promptSource !== source || !dialog.open) return;
            source.items = [];
            source.status = 'Prompts unavailable.';
        }
        if (!current(source)) promptSource = null;
        render(active);
    };

    // Each available kind can succeed independently. Never fall back to the full editor list.
    const readConnectors = async (source, root) => {
        const {kind, link, controller} = source;
        try {
            const path = '/connectors/catalog?kind=' + kind + '-connector';
            const reply = await SynthUi.api.json(SynthUi.url.for(root).root(path), {signal: controller.signal});
            if (!dialog.open || !currentConnector(source)) return;
            if (!Array.isArray(reply.items) || reply.items.length > 500 || typeof reply.truncated !== 'boolean') throw new Error();
            const seen = new Set();
            source.items = [];
            for (const {id, label} of reply.items) {
                if (!Number.isSafeInteger(id) || id < 1 || typeof label !== 'string') throw new Error();
                if (seen.has(id)) continue;
                seen.add(id);
                const where = source.label + ' connector #' + id;
                source.items.push({link, connector: source, record: id, label: label.trim() ? label : kind.toUpperCase() + ' #' + id, where});
            }
            source.truncated = reply.truncated;
        } catch {
            if (!dialog.open || !currentConnector(source)) return;
            source.items = [];
            source.failed = true;
        }
        render(active);
    };

    // Use only the installed name catalog. Exclude every member of a case-insensitive collision.
    const readPlugins = async (source, root) => {
        const {link, controller} = source;
        try {
            const url = SynthUi.url.for(root).ui('/api/plugin_packages.php', {action: 'catalog'});
            const reply = await SynthUi.api.json(url, {signal: controller.signal});
            if (!dialog.open || !currentPlugin(source)) return;
            if (reply.ok !== true || !Array.isArray(reply.items) || reply.items.length > 500 ||
                typeof reply.truncated !== 'boolean') throw new Error();
            const names = new Map();
            for (const {name} of reply.items) {
                if (typeof name !== 'string' || !/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/.test(name) || /[ .]$/.test(name)) throw new Error();
                const key = name.toLowerCase();
                names.set(key, names.has(key) ? null : name);
            }
            source.items = [...names.values()].filter(Boolean).map(label => ({link, plugin: source, label, where: source.label}));
            source.status = reply.truncated ? 'Plugin results may be incomplete.' : '';
        } catch {
            if (!dialog.open || !currentPlugin(source)) return;
            source.items = [];
            source.status = 'Plugins unavailable.';
        }
        render(active);
    };

    const resetSearch = () => {
        clearNames();
        pluginSource?.controller.abort();
        pluginSource = null;
        for (const source of connectors.values()) source.controller.abort();
        connectors.clear();
        promptSource?.controller.abort();
        promptSource = null;
    };
    window.addEventListener('pagehide', () => {
        if (dialog.open) dialog.close();
        resetSearch();
    });
    dialog.addEventListener('close', () => {
        if (!dialog.open) resetSearch();
    });

    const open = () => {
        if (document.querySelector('dialog[open]')) return;
        field.value = '';
        dialog.showModal();
        resetSearch();
        const links = [...document.querySelectorAll('.synth-top-all a.synth-top-item[href]')];
        const link = links.find(item =>
            available(item) && item.origin === location.origin && new URL(item.href).searchParams.get('tab') === 'prompts');
        const root = document.querySelector('.synth-page-root[data-api-root]');
        if (root?.dataset.apiRoot) {
            for (const item of links) {
                const tab = configurationTab(item, root);
                const label = item.lastElementChild?.textContent;
                if (tab === 'serverplugins' && label?.trim() && !pluginSource) {
                    pluginSource = {label, link: item, href: item.href, controller: new AbortController(), status: 'Loading plugins…'};
                    readPlugins(pluginSource, root);
                }
                const kind = tabs.get(tab);
                if (!kind || !label?.trim() || connectors.has(kind)) continue;
                const source = {kind, label, link: item, href: item.href, controller: new AbortController()};
                connectors.set(kind, source);
                readConnectors(source, root);
            }
        }
        if (link && root?.dataset.apiRoot) {
            promptSource = {link, href: link.href, controller: new AbortController(), status: 'Loading prompts…'};
            readPrompts(promptSource, root);
        }
        render();
    };
    SynthUi.settingsSearch = {open, attach(items, showRow) {
        catalog = items;
        reveal = showRow;
        if (dialog.open) render();
    }};
    const followCatalog = event => {
        if (!catalogSource || !current(catalogSource)) {
            event.preventDefault();
            render();
        } else if (!event.button && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            dialog.close();
        }
    };
    catalogLink.addEventListener('click', followCatalog);
    catalogLink.addEventListener('auxclick', followCatalog);
    if (trigger) {
        trigger.disabled = false;
        trigger.addEventListener('click', open);
    }
    document.addEventListener('keydown', event => {
        if (!(event.ctrlKey || event.metaKey) || event.key.toLowerCase() !== 'k' || event.altKey || event.shiftKey ||
            event.isComposing || document.querySelector('dialog[open]')) return;
        event.preventDefault();
        open();
    });
    field.addEventListener('input', searchNames);
    field.addEventListener('compositionstart', searchNames);
    field.addEventListener('compositionend', searchNames);
    field.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            dialog.close();
        } else if (event.key === 'Enter') {
            event.preventDefault();
            active?.click();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const options = [...list.querySelectorAll('[role=option]')];
            const step = event.key === 'ArrowDown' ? 1 : -1;
            select(options[(options.indexOf(active) + step + options.length) % options.length]);
        }
    });
    list.addEventListener('mousemove', event => select(event.target.closest('[role=option]')));
    dialog.querySelector('button').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
})();
