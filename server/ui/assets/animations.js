/**
 * Animations (templates/animations.twig): filters the gesture rows in place by category, source and search, and keeps the
 * count line ("13 variants · 13 categories · 13 playable") in step with what is shown.
 */
(() => {
    'use strict';
    const root = document.querySelector('.animations-page');
    const rows = root ? [...root.querySelectorAll('[data-anim-variant]')] : [];
    if (!rows.length) return;
    const form = root.querySelector('[data-anim-search]');
    const count = root.querySelector('[data-anim-count]');
    const none = root.querySelector('[data-anim-none]');
    const state = {category: '', source: '', q: ''};

    // Every variant follows the global Gesture Idles setting: show it in each row's read-only Enabled switch.
    const apiBase = document.querySelector('.synth-page-root')?.dataset.apiBase || '';
    fetch(apiBase + '/config/DIALOGUE_GESTURES', {credentials: 'same-origin', cache: 'no-store'})
        .then(reply => reply.ok ? reply.json() : null)
        .then(answer => {
            const value = answer?.item?.value;
            if (value === undefined) return;
            const on = value === true || value === 'true' || value === 1 || value === '1';
            root.querySelectorAll('[data-anim-toggle]').forEach(toggle => {
                toggle.dataset.on = String(on);
                toggle.querySelector('[data-anim-toggle-text]').textContent = on ? 'Enabled' : 'Disabled';
            });
        }, () => {});

    const press = (group, attribute, value) => group.querySelectorAll('button').forEach(button =>
        button.setAttribute('aria-pressed', button.getAttribute(attribute) === value ? 'true' : 'false'));
    const strong = value => {
        const node = document.createElement('strong');
        node.textContent = String(value);
        return node;
    };
    const render = () => {
        const shown = rows.filter(row => {
            const visible = (!state.category || row.dataset.category === state.category)
                && (!state.source || row.dataset.source === state.source)
                && (!state.q || row.dataset.search.includes(state.q));
            row.hidden = !visible;
            return visible;
        });
        const categories = new Set(shown.map(row => row.dataset.category)).size;
        count.replaceChildren(strong(shown.length), ' variants · ', strong(categories), ' categories · ', strong(shown.length), ' playable');
        none.hidden = shown.length > 0;
    };

    const categories = root.querySelector('[data-anim-categories]');
    categories.addEventListener('click', event => {
        const button = event.target.closest('[data-anim-category]');
        if (!button) return;
        state.category = button.dataset.animCategory;
        press(categories, 'data-anim-category', state.category);
        render();
    });
    const sources = root.querySelector('[data-anim-sources]');
    sources.addEventListener('click', event => {
        const button = event.target.closest('[data-anim-source]');
        if (!button) return;
        state.source = button.dataset.animSource;
        press(sources, 'data-anim-source', state.source);
        render();
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        state.q = form.elements.q.value.trim().toLowerCase();
        render();
    });
    root.querySelectorAll('[data-anim-reset]').forEach(button => button.addEventListener('click', () => {
        Object.assign(state, {category: '', source: '', q: ''});
        form.elements.q.value = '';
        press(categories, 'data-anim-category', '');
        press(sources, 'data-anim-source', '');
        render();
    }));
})();
