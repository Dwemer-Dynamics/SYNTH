// Settings navigation searches rendered pages. Only the editor supplies editable rows.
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

    const available = link =>
        link.matches('.synth-top-all a.synth-top-item[href]') && link.isConnected &&
        !link.closest('[hidden], [inert], [aria-disabled="true"], [aria-hidden="true"]');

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
    const render = () => {
        const terms = field.value.toLowerCase().split(/\s+/).filter(Boolean);
        list.replaceChildren();
        field.removeAttribute('aria-activedescendant');
        active = null;
        let count = 0;
        for (const [kind, items, limit] of [['Settings', catalog, 12], ['Pages', pages(), 8]]) {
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
                const address = new URL(item.link?.href ?? location.href);
                if (!item.link) {
                    address.searchParams.set('settings_tab', item.category);
                    address.hash = item.id;
                }
                const option = h('a', {role: 'option', id: 'st-option-' + count++, href: address.href, tabindex: -1},
                    h('span', {text: item.icon ? item.icon + ' ' + item.label : item.label}),
                    h('span', {class: 'synth-muted', text: item.where}));
                const activate = event => {
                    if (!dialog.open || !list.contains(option)) return event.preventDefault();
                    if (item.link && (!available(item.link) || item.link.href !== option.href)) {
                        event.preventDefault();
                        render();
                        return;
                    }
                    if (event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
                    event.preventDefault();
                    dialog.close();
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
        select(list.querySelector('[role=option]'));
        status.textContent = !terms.length ? '' : count ? count + ' shown.' : 'Nothing matches. Try another word.';
    };

    const open = () => {
        if (document.querySelector('dialog[open]')) return;
        field.value = '';
        dialog.showModal();
        render();
    };
    SynthUi.settingsSearch = {open, attach(items, showRow) {
        catalog = items;
        reveal = showRow;
        if (dialog.open) render();
    }};
    const followCatalog = event => {
        if (!catalogSource || !available(catalogSource.link) || catalogSource.link.href !== catalogSource.href) {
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
    field.addEventListener('input', render);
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
