/**
 * Animations (templates/animations.twig): filters the gesture rows in place by category, source and search, and keeps the
 * count line ("13 variants · 13 categories · 13 playable") in step with what is shown. Each row's Enabled switch saves at
 * once: PATCH /api/v1/edit/gesture-variants/enabled {key, enabled} -> {key, enabled, chosen}; chosen lists the row as
 * Manual, while an imported clip stays Custom. The switch moves only after the server answers, and an unknown outcome
 * locks every switch until a reload. Batch Upload and Database Management use POST .../gesture-variants/packs
 * {action, value}: an import sends the exact text that was reviewed, and import or removal reloads the page.
 */
(() => {
    'use strict';
    const root = document.querySelector('.animations-page');
    const rows = root ? [...root.querySelectorAll('[data-anim-variant]')] : [];
    if (!rows.length) return;
    const form = root.querySelector('[data-anim-search]');
    const count = root.querySelector('[data-anim-count]');
    const none = root.querySelector('[data-anim-none]');
    const noneText = root.querySelector('[data-anim-none-text]');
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
        noneText.textContent = state.source === 'custom' && !state.category && !state.q
            ? 'No variants from Custom. Add a pack with Batch Upload.' : 'No variant matches.';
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
        if (row.dataset.source === 'custom') { render(); return; }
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
                    + (key.startsWith('custom:') ? '.' : answer.chosen ? ' (your choice; stock stays as shipped).' : ' (back to stock).'));
            }
        } catch {
            lockAll();
        } finally {
            busy.delete(key);
            button.removeAttribute('aria-busy');
        }
    }));

    // Batch Upload and Database Management.
    const review = root.querySelector('[data-pack-review]');
    const packButtons = [...root.querySelectorAll('[data-pack]')];
    const pack = async (action, value) => {
        const reply = await fetch(apiBase + '/gesture-variants/packs', {
            method: 'POST', cache: 'no-store', credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'X-Synth-Request': 'edit-api'},
            body: JSON.stringify({action, value}),
        });
        const answer = await reply.json().catch(() => null);
        if (!reply.ok || !answer) throw new Error(answer?.error || 'HTTP ' + reply.status);
        return answer;
    };
    const download = (name, csv) => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([csv], {type: 'text/csv'}));
        link.download = name;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };
    let reviewed = null;
    const cancelReview = () => {
        reviewed = null;
        review.hidden = true;
    };
    const showReview = async (csv, tell) => {
        tell('Checking the animations with the game…');
        const {rows: clips, removed = []} = await pack('preview', csv);
        reviewed = csv;
        const items = clips.map(clip => {
            const item = document.createElement('li');
            item.textContent = [(clip.update ? 'Update ' : 'Add ') + clip.name, clip.id, clip.category, clip.gender,
                clip.enabled ? 'enabled' : 'disabled', clip.animation].join(' · ');
            return item;
        });
        for (const clip of removed) {
            const item = document.createElement('li');
            item.textContent = ['Remove ' + clip.name, clip.id, clip.category].join(' · ');
            items.push(item);
        }
        review.querySelector('ol').replaceChildren(...items);
        review.hidden = false;
        tell(clips[0].mod + ' · ' + clips.length + (clips.length === 1 ? ' animation' : ' animations') + ' to review'
            + (removed.length ? ', ' + removed.length + ' to remove.' : '.'));
    };
    const preset = root.querySelector('[data-preset]');
    const file = root.querySelector('[data-upload]');
    const mod = root.querySelector('[data-mod]');
    const actions = {
        upload: async tell => {
            cancelReview();
            const chosen = file.files[0];
            if (!chosen) throw new Error('Select a CSV file first.');
            // A valid 128-row pack can approach 96 KiB once serialized; keep client and server limits aligned.
            if (chosen.size > 98304) throw new Error('The file is larger than 96 KiB.');
            await showReview(await chosen.text(), tell);
        },
        preset: async tell => {
            cancelReview();
            await showReview((await pack('preset', preset.value)).csv, tell);
        },
        sample: async tell => {
            download(preset.options[0].value, (await pack('preset', preset.options[0].value)).csv);
            tell('Example downloaded.');
        },
        import: async tell => {
            tell('Importing…');
            await pack('import', reviewed);
            window.location.reload();
        },
        cancel: async tell => {
            cancelReview();
            tell('');
        },
        export: async tell => {
            download(mod.value.replace(/\.es[mpl]$/, '') + '.csv', (await pack('export', mod.value)).csv);
            tell('Exported ' + mod.value + '.');
        },
        remove: async () => {
            if (!window.confirm('Remove every imported animation from ' + mod.value + '? Stock animations stay.')) return;
            await pack('remove', mod.value);
            window.location.reload();
        },
    };
    packButtons.forEach(button => button.addEventListener('click', async () => {
        const line = button.closest('[data-anim-card]').querySelector('[data-pack-status]');
        const tell = (message, kind = 'info') => {
            line.dataset.kind = kind;
            line.textContent = message;
        };
        packButtons.forEach(other => { other.disabled = true; });
        try {
            await actions[button.dataset.pack](tell);
        } catch (error) {
            tell(error.message, 'error');
        } finally {
            packButtons.forEach(other => { other.disabled = false; });
        }
    }));
})();
