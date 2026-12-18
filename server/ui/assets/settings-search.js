// Search rendered pages and settings. Only the editor supplies live controls.
(() => {
    'use strict';
    const dialog = document.querySelector('.synth-settings-nav [data-search]');
    if (!dialog) return;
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

    const available = link =>
        link.matches('.synth-top-all a.synth-top-item[href]') && link.isConnected &&
        !link.closest('[disabled], [hidden], [inert], [aria-disabled="true"], [aria-hidden="true"]');

    const current = source => available(source.link) && source.link.href === source.href;

    // The compact menu contains one copy of each destination even on desktop.
    const pages = () => {
        const items = [];
        catalogLink.hidden = true;
        catalogSource = null;
        for (const link of document.querySelectorAll('.synth-top-all a.synth-top-item[href]')) {
            if (!available(link)) continue;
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
            items.push({link: page.link, id, label, where});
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
        const prompts = promptSource && current(promptSource) ? promptSource : null;
        const terms = field.value.toLowerCase().split(/\s+/).filter(Boolean);
        list.replaceChildren();
        field.removeAttribute('aria-activedescendant');
        active = null;
        let count = 0;
        const menu = pages();
        for (const [kind, items, limit] of [['Settings', settings(menu), 12], ['Pages', menu, 8], ['Prompts', prompts?.items ?? [], 6]]) {
            if (!terms.length) break;
            const rank = item => {
                const name = item.label.toLowerCase();
                return (terms.every(term => name.includes(term)) ? 2 : 0) + Number(name.startsWith(terms[0]));
            };
            const matches = items.filter(item => {
                const text = item.text ?? (item.label + ' ' + item.where).toLowerCase();
                return terms.every(term => text.includes(term));
            }).sort((a, b) => rank(b) - rank(a)).slice(0, limit);
            if (!matches.length) continue;
            const group = h('div', {role: 'group', 'aria-label': kind},
                h('div', {class: 'st-nav-search-group', 'aria-hidden': 'true', text: kind}));
            for (const item of matches) {
                const source = item.link?.href;
                const address = new URL(source ?? location.href);
                if (kind === 'Prompts') address.searchParams.set('prompt', item.label);
                else if (kind === 'Settings') {
                    if (editor) address.searchParams.set('settings_tab', item.category);
                    address.hash = item.id;
                }
                const option = h('a', {role: 'option', id: 'st-option-' + count++, href: address.href, tabindex: -1,
                    title: kind === 'Prompts' || (kind === 'Settings' && !editor) ? item.label + ' · ' + item.where : null},
                    h('span', {text: item.icon ? item.icon + ' ' + item.label : item.label}),
                    h('span', {class: 'synth-muted', text: item.where}));
                const activate = event => {
                    if (!dialog.open || !list.contains(option)) return event.preventDefault();
                    const offPage = kind === 'Settings' && !editor;
                    const stale = offPage && !settings(pages()).some(row => row.link === item.link &&
                        row.id === item.id && row.label === item.label && row.where === item.where);
                    if (stale ||
                        option.href !== address.href || (item.link && (!available(item.link) || item.link.href !== source))) {
                        event.preventDefault();
                        render();
                        return;
                    }
                    if (event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
                    dialog.close();
                    if (offPage || kind === 'Prompts') return;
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
        const prior = previous && document.getElementById(previous.id);
        select(prior && prior.href === previous.href ? prior : list.querySelector('[role=option]'));
        const summary = !terms.length ? '' : count ? count + ' shown.'
            : prompts && !prompts.items ? '' : 'Nothing matches. Try another word.';
        status.textContent = [summary, prompts?.status].filter(Boolean).join(' ');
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
        if (!current(source)) resetPrompts();
        render(active);
    };

    const resetPrompts = () => {
        promptSource?.controller.abort();
        promptSource = null;
    };
    dialog.addEventListener('close', () => {
        if (!dialog.open) resetPrompts();
    });

    const open = () => {
        if (document.querySelector('dialog[open]')) return;
        field.value = '';
        dialog.showModal();
        resetPrompts();
        const link = [...document.querySelectorAll('.synth-top-all a.synth-top-item[href]')].find(item =>
            available(item) && item.origin === location.origin && new URL(item.href).searchParams.get('tab') === 'prompts');
        const root = document.querySelector('.synth-page-root[data-api-root]');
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
    trigger.disabled = false;
    trigger.addEventListener('click', open);
    document.addEventListener('keydown', event => {
        if (!(event.ctrlKey || event.metaKey) || event.key.toLowerCase() !== 'k' || event.altKey || event.shiftKey ||
            event.isComposing || document.querySelector('dialog[open]')) return;
        event.preventDefault();
        open();
    });
    field.addEventListener('input', () => render());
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
