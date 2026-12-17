/**
 * Chat Modes (templates/chat-modes.twig): the edit API entity chat-mode as one editable row per mode, plus the global
 * selection (GET/PATCH /edit/chat-mode/selection {"key": "" | "rotate" | a mode key}).
 *   GET   /edit/chat-mode?limit=8&order=position    the modes;
 *   GET   /edit/llm-connector?limit=500&order=label the models a mode can use;
 *   POST, PATCH, DELETE /edit/chat-mode[/<id>]     a mode (only changed columns are sent; keys are made by the server).
 * Standard cannot be deleted. Every write is followed by a fresh read.
 */
SynthUi.page('chat-modes', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const base = url.edit('/chat-mode');
    const statusLine = root.querySelector('[data-cm-status]');
    const rows = root.querySelector('[data-cm-rows]');
    const selectionForm = root.querySelector('[data-cm-selection]');
    const selected = root.querySelector('[data-cm-selected]');
    const addForm = root.querySelector('[data-cm-add]');
    const count = root.querySelector('[data-cm-count]');
    const ICONS = ['chat', 'bolt', 'shield', 'star', 'heart', 'brain', 'moon', 'sun'];
    const LIMIT = 8;
    const COLOR = /^#[0-9a-fA-F]{6}$/;
    let busy = false;
    const dirtyRows = new Set();
    guard(() => busy || dirtyRows.size > 0);

    const failText = error => (error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message);

    // One write, then a fresh read; a refusal is written after the read so the status line keeps it.
    const write = async (target, options, done) => {
        if (busy) return;
        busy = true;
        root.setAttribute('aria-busy', 'true');
        let failure = '';
        try {
            await api.json(target, {...options, purpose: api.EDIT, signal});
            toast(done);
        } catch (error) {
            if (error?.name === 'AbortError') return;
            failure = failText(error);
            toast(failure, {kind: 'error'});
        } finally {
            busy = false;
            root.removeAttribute('aria-busy');
        }
        await load();
        if (failure) status(statusLine, failure, 'error');
    };

    const modeRow = (mode, connectors) => {
        const name = h('input', {type: 'text', value: mode.name, maxlength: 40, required: true, 'aria-label': 'Name'});
        const connector = h('select', {'aria-label': 'Model for ' + mode.name},
            h('option', {value: '', text: mode.mode_key === 'standard' ? 'Profile primary model' : 'Same as Standard'}),
            connectors.map(item => h('option', {value: String(item.id),
                text: (item.label || 'Connector ' + item.id) + (item.model ? ' (' + item.model + ')' : '')})));
        connector.value = mode.connector_id === null || mode.connector_id === undefined ? '' : String(mode.connector_id);
        const icon = h('select', {'aria-label': 'Icon for ' + mode.name}, ICONS.map(value => h('option', {value, text: value})));
        icon.value = mode.icon;
        const color = h('input', {type: 'text', value: mode.color, maxlength: 7, size: 8, placeholder: '#rrggbb',
            'aria-label': 'Colour for ' + mode.name});
        const swatch = h('span', {class: 'cm-swatch', 'aria-hidden': 'true'});
        const paint = () => { swatch.style.background = COLOR.test(color.value) ? color.value : 'transparent'; };
        paint();
        const position = h('input', {type: 'number', min: 0, max: 999, step: 1, value: mode.position, 'aria-label': 'Order of ' + mode.name});
        const rotation = h('input', {type: 'checkbox', 'aria-label': mode.name + ' in rotation'});
        rotation.checked = !!mode.in_rotation;
        const save = h('button', {type: 'button', class: 'btn-sm btn-save', text: 'Save', disabled: true});
        const remove = mode.mode_key === 'standard' ? null : h('button', {type: 'button', class: 'btn-sm', text: 'Delete'});

        // Only the columns that differ from the saved row are sent.
        const changes = () => {
            const values = {
                name: name.value.trim(),
                connector_id: connector.value === '' ? null : Number(connector.value),
                icon: icon.value,
                color: color.value.trim(),
                position: Number(position.value),
                in_rotation: rotation.checked,
            };
            return Object.fromEntries(Object.entries(values).filter(([key, value]) => value !== (mode[key] ?? null)));
        };
        const track = () => {
            paint();
            const dirty = Object.keys(changes()).length > 0;
            save.disabled = !dirty;
            if (dirty) dirtyRows.add(mode.id); else dirtyRows.delete(mode.id);
        };
        [name, color, position].forEach(input => input.addEventListener('input', track));
        [connector, icon, rotation].forEach(input => input.addEventListener('change', track));

        save.addEventListener('click', () => {
            const values = changes();
            if ('name' in values && !values.name) { status(statusLine, 'A chat mode needs a name.', 'error'); return; }
            if (values.color && !COLOR.test(values.color)) { status(statusLine, 'Write the colour as #rrggbb, or leave it empty.', 'error'); return; }
            if ('position' in values && !(Number.isInteger(values.position) && values.position >= 0 && values.position <= 999)) {
                status(statusLine, 'Order is a whole number from 0 to 999.', 'error');
                return;
            }
            write(base + '/' + encodeURIComponent(mode.id), {method: 'PATCH', body: values}, (values.name || mode.name) + ' saved.');
        });
        remove?.addEventListener('click', () => {
            if (!window.confirm('Delete ' + mode.name + '? Replies that used it go back to Standard.')) return;
            write(base + '/' + encodeURIComponent(mode.id), {method: 'DELETE'}, mode.name + ' deleted.');
        });

        return h('tr', {},
            h('td', {}, name),
            h('td', {}, connector),
            h('td', {}, icon),
            h('td', {}, h('span', {class: 'cm-color'}, swatch, color)),
            h('td', {}, position),
            h('td', {}, rotation),
            h('td', {class: 'cm-actions'}, save, remove ? ' ' : null, remove));
    };

    const load = async () => {
        try {
            const [modes, connectors, selection] = await Promise.all([
                api.json(base + '?limit=' + LIMIT + '&order=position', {signal}),
                api.json(url.edit('/llm-connector') + '?limit=500&order=label', {signal}),
                api.json(base + '/selection', {signal}),
            ]);
            const items = Array.isArray(modes.items) ? modes.items : [];
            const models = Array.isArray(connectors.items) ? connectors.items : [];
            dirtyRows.clear();
            rows.replaceChildren(...items.map(mode => modeRow(mode, models)));
            selected.replaceChildren(
                h('option', {value: '', text: 'Model slots'}),
                h('option', {value: 'rotate', text: 'Rotate between modes'}),
                items.map(mode => h('option', {value: mode.mode_key, text: mode.name})));
            selected.value = typeof selection.selected === 'string' ? selection.selected : '';
            selected.disabled = false;
            selectionForm.querySelector('button').disabled = false;
            const full = items.length >= LIMIT;
            addForm.querySelector('button').disabled = full;
            count.textContent = items.length + ' of ' + LIMIT + (full ? '. Delete one to add another.' : '');
            status(statusLine, '');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(statusLine, error.message, 'error');
        }
    };

    selectionForm.addEventListener('submit', event => {
        event.preventDefault();
        const label = selected.selectedOptions[0]?.textContent || 'Model slots';
        write(base + '/selection', {method: 'PATCH', body: {key: selected.value}}, label + ' is now in use.');
    });
    addForm.addEventListener('submit', event => {
        event.preventDefault();
        const name = addForm.elements.name.value.trim();
        if (!name) { status(statusLine, 'A chat mode needs a name.', 'error'); return; }
        addForm.elements.name.value = '';
        write(base, {method: 'POST', body: {name}}, name + ' added.');
    });
    load();
});
