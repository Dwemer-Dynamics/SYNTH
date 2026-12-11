/**
 * Prompts Manager (templates/prompts.twig): GET /api/v1/prompts lists every prompt with its default and custom wording.
 * The list is searched by key and description; the editor shows the default read-only and the custom wording as a draft.
 * Save sends PATCH /api/v1/prompts/{prompt_key} {custom_prompt} ({purpose: SynthUi.api.EDIT}); Clear sends null, so the
 * default is used again (an empty draft saves the same). Switching prompts or leaving with an unsaved draft asks first.
 * Export CSV writes the custom prompts as the classic page did (prompt_key,custom_prompt); Import CSV reads that file
 * and sends one PATCH per known prompt (an empty cell clears it), then reports what it skipped.
 */
SynthUi.page('prompts', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const listBox = $('[data-pm-list]');
    const editorBox = $('[data-pm-editor]');
    const search = $('[data-pm-search]');
    const customOnly = $('[data-pm-custom-only]');
    const count = $('[data-pm-count]');

    let prompts = [];
    let current = null; // {item, draft (textarea), dirty()}
    let busy = false;
    const release = guard(() => Boolean(current?.dirty()));
    const isCustom = item => typeof item.custom_prompt === 'string' && item.custom_prompt !== '';
    const leaveCurrent = () => !current?.dirty() || window.confirm(`Discard the unsaved wording of “${current.item.prompt_key}”?`);

    const drawList = () => {
        const words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        const shown = prompts.filter(item => (!customOnly.checked || isCustom(item))
            && words.every(word => (item.prompt_key + ' ' + (item.description || '')).toLowerCase().includes(word)));
        count.textContent = `${shown.length} of ${prompts.length} prompts · ${prompts.filter(isCustom).length} customised`;
        listBox.removeAttribute('aria-busy');
        listBox.replaceChildren(...shown.map(item => {
            const on = current?.item.prompt_key === item.prompt_key;
            const button = h('button', {type: 'button', class: 'pf-item' + (on ? ' is-current' : '') + (on && current.dirty() ? ' is-dirty' : ''), 'aria-current': on ? 'true' : null},
                h('span', {class: 'pf-item-name', text: item.prompt_key}),
                isCustom(item) ? h('span', {class: 'synth-pill is-ok', text: 'Custom'}) : '',
                h('span', {class: 'pf-item-meta', text: item.description || 'No description'}));
            button.addEventListener('click', () => { if (!on && leaveCurrent()) open(item.prompt_key); });
            return h('li', {}, button);
        }));
    };
    search.addEventListener('input', drawList);
    customOnly.addEventListener('change', drawList);

    const open = key => {
        const item = prompts.find(entry => entry.prompt_key === key);
        if (!item) { current = null; editorBox.replaceChildren(h('p', {class: 'synth-muted', text: 'Choose a prompt.'})); drawList(); return; }
        const saved = item.custom_prompt ?? '';
        const draft = h('textarea', {id: 'pm-draft', rows: 12, spellcheck: 'true', placeholder: 'Empty: the default prompt is used.'});
        draft.value = saved;
        const line = h('p', {class: 'synth-status', role: 'status'});
        const size = h('span', {class: 'synth-muted'});
        const save = h('button', {type: 'button', class: 'btn-save', text: 'Save Custom Prompt', disabled: true});
        const discard = h('button', {type: 'button', text: 'Discard', disabled: true});
        const clear = h('button', {type: 'button', class: 'danger', text: 'Clear', disabled: !isCustom(item)});
        const copy = h('button', {type: 'button', class: 'btn-sm', text: 'Copy the default into the custom prompt'});
        current = {item, dirty: () => draft.value !== saved};
        const changed = () => {
            const dirty = current.dirty();
            save.disabled = busy || !dirty;
            discard.disabled = busy || !dirty;
            clear.disabled = busy || !isCustom(item);
            size.textContent = `${draft.value.length.toLocaleString()} characters`;
            listBox.querySelector('.pf-item.is-current')?.classList.toggle('is-dirty', dirty);
        };
        draft.addEventListener('input', changed);
        copy.addEventListener('click', () => { draft.value = item.default_prompt ?? ''; changed(); draft.focus(); });
        discard.addEventListener('click', () => { draft.value = saved; status(line, ''); changed(); });

        const write = async (value, done) => {
            busy = true;
            changed();
            status(line, 'Saving…');
            try {
                const answer = await api.json(url.root('/prompts/' + encodeURIComponent(item.prompt_key)), {method: 'PATCH', body: {custom_prompt: value}, purpose: api.EDIT, signal});
                const fresh = {...item, custom_prompt: answer.item?.custom_prompt ?? null, default_prompt: answer.item?.default_prompt ?? item.default_prompt};
                prompts = prompts.map(entry => (entry.prompt_key === item.prompt_key ? fresh : entry));
                busy = false;
                current = null;
                open(item.prompt_key);
                toast(done);
            } catch (error) {
                if (error?.name === 'AbortError') return;
                busy = false;
                changed();
                status(line, error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, 'error');
            }
        };
        save.addEventListener('click', () => { if (!busy && current.dirty()) write(draft.value.trim() === '' ? null : draft.value, draft.value.trim() === '' ? 'Custom prompt cleared; the default is used.' : 'Custom prompt saved.'); });
        clear.addEventListener('click', () => {
            if (!busy && isCustom(item) && window.confirm(`Clear the custom wording of “${item.prompt_key}”? The default prompt is used again.`)) write(null, 'Custom prompt cleared; the default is used.');
        });
        draft.addEventListener('keydown', event => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); save.click(); }
        });

        editorBox.replaceChildren(
            h('div', {class: 'pf-editor-head'}, h('h2', {text: item.prompt_key}),
                h('span', {class: 'synth-pill' + (isCustom(item) ? ' is-ok' : ''), text: isCustom(item) ? 'Custom' : 'Default'})),
            item.description ? h('p', {class: 'synth-muted', text: item.description}) : '',
            line,
            h('section', {class: 'pf-section'}, h('h3', {id: 'pm-default-label', text: 'Default Prompt'}),
                h('pre', {class: 'pm-text', tabindex: '0', 'aria-labelledby': 'pm-default-label', text: item.default_prompt ?? ''}),
                h('div', {class: 'pm-actions'}, copy)),
            h('section', {class: 'pf-section'}, h('label', {for: 'pm-draft', text: 'Custom Prompt'}), draft,
                h('p', {class: 'st-help', text: 'Used instead of the default. Placeholders and tags are sent as written.'}),
                h('div', {class: 'pm-actions'}, size, clear, discard, save)));
        changed();
        drawList();
    };

    // ---- CSV export and import (the classic file)
    const cell = value => '"' + String(value ?? '').replaceAll('"', '""') + '"';
    $('[data-pm-export]').addEventListener('click', () => {
        const rows = prompts.filter(isCustom);
        if (!rows.length) { toast('No prompt has custom wording to export.'); return; }
        const text = 'prompt_key,custom_prompt\r\n' + rows.map(item => cell(item.prompt_key) + ',' + cell(item.custom_prompt)).join('\r\n') + '\r\n';
        const link = h('a', {href: URL.createObjectURL(new Blob([text], {type: 'text/csv'})), download: 'custom_prompts_' + new Date().toISOString().slice(0, 19).replace(/[T:]/g, '-') + '.csv'});
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    });
    // Quoted cells may hold commas, doubled quotes and line breaks.
    const parseCsv = text => {
        const rows = [];
        let row = [], value = '', quoted = false;
        text = text.replace(/^\uFEFF/, '');
        for (let i = 0; i <= text.length; i++) {
            const c = i === text.length ? '\n' : text[i];
            if (quoted) {
                if (i === text.length) throw new Error('a quoted value is not closed');
                if (c === '"' && text[i + 1] === '"') { value += '"'; i++; } else if (c === '"') quoted = false; else value += c;
            } else if (c === ',' || c === '\n' || c === '\r') {
                row.push(value); value = '';
                if (c !== ',') { if (row.some(part => part.trim() !== '')) rows.push(row); row = []; if (c === '\r' && text[i + 1] === '\n') i++; }
            } else if (c === '"' && value === '') quoted = true;
            else value += c;
        }
        return rows;
    };
    const importFile = $('[data-pm-import-file]');
    $('[data-pm-import]').addEventListener('click', () => { if (!busy && leaveCurrent()) importFile.click(); });
    importFile.addEventListener('change', async () => {
        const file = importFile.files[0];
        importFile.value = '';
        if (!file || busy) return;
        let rows;
        try {
            if (file.size > 2097152) throw new Error('the file is larger than 2 MB');
            rows = parseCsv(await file.text()).slice(1).filter(row => row.length >= 2 && row[0].trim() !== '');
        } catch (error) {
            toast('Not imported: ' + error.message + '.', {kind: 'error'});
            return;
        }
        const known = new Set(prompts.map(item => item.prompt_key));
        const unknown = rows.filter(row => !known.has(row[0].trim())).map(row => row[0].trim());
        const wanted = rows.filter(row => known.has(row[0].trim()));
        if (!wanted.length) { toast('No prompt in the file matches a prompt here.' + (unknown.length ? ' Unknown: ' + unknown.slice(0, 5).join(', ') : ''), {kind: 'error'}); return; }
        if (!window.confirm(`Replace the custom wording of ${wanted.length} prompt${wanted.length === 1 ? '' : 's'} from ${file.name}?`)) return;
        busy = true;
        let done = 0;
        const failed = [];
        for (const [key, text] of wanted) {
            try {
                const answer = await api.json(url.root('/prompts/' + encodeURIComponent(key.trim())), {method: 'PATCH', body: {custom_prompt: text.trim() === '' ? null : text}, purpose: api.EDIT, signal});
                prompts = prompts.map(entry => (entry.prompt_key === key.trim() ? {...entry, custom_prompt: answer.item?.custom_prompt ?? null} : entry));
                done += 1;
            } catch (error) {
                if (error?.name === 'AbortError') return;
                failed.push(key.trim());
            }
        }
        busy = false;
        const key = current?.item.prompt_key;
        current = null;
        if (key) open(key); else drawList();
        toast(`Imported ${done} prompt${done === 1 ? '' : 's'}.` + (failed.length ? ` Refused: ${failed.slice(0, 5).join(', ')}.` : '')
            + (unknown.length ? ` Unknown keys skipped: ${unknown.slice(0, 5).join(', ')}${unknown.length > 5 ? '…' : ''}.` : ''), {kind: failed.length ? 'error' : undefined});
    });

    (async () => {
        try {
            const answer = await api.json(url.root('/prompts'), {signal});
            prompts = Array.isArray(answer.items) ? answer.items : [];
        } catch (error) {
            if (error?.name === 'AbortError') return;
            listBox.removeAttribute('aria-busy');
            editorBox.replaceChildren(h('p', {class: 'error', role: 'alert', text: error.message || 'The prompts could not be read.'}));
            return;
        }
        const wanted = new URLSearchParams(window.location.search).get('prompt');
        if (prompts.some(item => item.prompt_key === wanted)) open(wanted);
        else { editorBox.replaceChildren(h('p', {class: 'synth-muted', text: prompts.length ? 'Choose a prompt to see its wording.' : 'No prompts are stored yet.'})); drawList(); }
    })();

    return release;
});
