/**
 * Animations (templates/animations.twig): filters the gesture rows in place by category, source and search, and keeps the
 * count line ("13 variants · 13 categories · 13 playable") in step with what is shown. Each row's Enabled switch saves at
 * once: PATCH /api/v1/edit/gesture-variants/enabled {key, enabled} -> {key, enabled, chosen}; chosen lists the row as
 * Manual. The switch moves only after the server answers, and an unknown outcome locks every switch until a reload.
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
        count.replaceChildren(strong(shown.length), ' variants · ', strong(categories), ' categories · ', strong(shown.filter(row => row.dataset.playable === '1').length), ' playable');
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

    const apiBase = document.querySelector('.synth-page-root')?.dataset.apiBase || '';
    const switches = [...root.querySelectorAll('[data-anim-toggle]')];
    const status = root.querySelector('[data-anim-toggle-status]');
    const busy = new Set();
    let uncertain = false;
    window.addEventListener('beforeunload', event => { if (busy.size) event.preventDefault(); });

    const say = (message, kind = 'info') => {
        status.dataset.kind = kind;
        status.textContent = message;
    };
    const lockAll = () => {
        uncertain = true;
        switches.forEach(button => button.setAttribute('aria-disabled', 'true'));
        say('The outcome of the last change is unknown. ', 'error');
        const link = document.createElement('a');
        link.href = window.location.href.split('#')[0];
        link.textContent = 'Reload the catalog';
        status.append(link, ' before changing another variant.');
    };
    const show = (button, {enabled, chosen}) => {
        const row = button.closest('[data-anim-variant]');
        button.setAttribute('aria-checked', String(enabled));
        button.querySelector('[data-anim-toggle-text]').textContent = enabled ? 'Enabled' : 'Disabled';
        row.dataset.playable = enabled ? '1' : '0';
        row.dataset.source = chosen ? 'manual' : 'stock';
        const pill = document.createElement('span');
        pill.className = 'synth-pill library-source-' + row.dataset.source;
        pill.title = chosen ? 'Your own Enabled choice' : 'Shipped with SYNTH';
        pill.textContent = chosen ? 'Manual' : 'Stock';
        const note = document.createElement('span');
        note.className = 'anim-sub';
        note.textContent = 'stock is ' + (enabled ? 'off' : 'on');
        row.querySelector('[data-anim-source-cell]').replaceChildren(pill, ...(chosen ? [note] : []));
        render();
    };
    switches.forEach(button => button.addEventListener('click', async () => {
        const key = button.dataset.key;
        if (busy.has(key)) return;
        if (uncertain) { lockAll(); return; }
        const enabled = button.getAttribute('aria-checked') !== 'true';
        busy.add(key);
        button.setAttribute('aria-busy', 'true');
        say((enabled ? 'Enabling ' : 'Disabling ') + key + '…');
        try {
            const reply = await fetch(apiBase + '/gesture-variants/enabled', {
                method: 'PATCH', cache: 'no-store', credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', 'X-Synth-Request': 'edit-api'},
                body: JSON.stringify({key, enabled}),
            });
            const answer = await reply.json().catch(() => null);
            if (reply.status >= 400 && reply.status < 500) {
                say(key + ' was not changed: ' + (answer?.error || 'HTTP ' + reply.status), 'error');
            } else if (!reply.ok || answer?.key !== key || typeof answer.enabled !== 'boolean' || typeof answer.chosen !== 'boolean') {
                lockAll();
            } else {
                show(button, answer);
                say(key + (answer.enabled ? ' enabled' : ' disabled')
                    + (answer.chosen ? ' (your choice; stock stays as shipped).' : ' (back to stock).'));
            }
        } catch {
            lockAll();
        } finally {
            busy.delete(key);
            button.removeAttribute('aria-busy');
        }
    }));
})();
