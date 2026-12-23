/**
 * TTS Studio > Pronunciations (templates/pronunciations.twig), chevo's pronunciations.js in SYNTH form.
 *   GET    /tts/pronunciations        the rules, the World Knowledge tags in use, and whether the table exists;
 *   POST   /tts/pronunciations        a new rule;  PATCH /tts/pronunciations/{id}  a changed rule, or {enabled} alone;
 *   DELETE /tts/pronunciations/{id}   a custom rule.  Writes carry X-Synth-Request: edit-api, and the list is read again.
 * Play (▶) speaks one spelling with the chosen connector and sample voice through POST /voice/preview.php (Audition), only
 * when pressed; the connectors come from the edit API and the voices from POST /voice/samples.php. No rule is applied to
 * that audio, so the spelling is heard as written.
 */
SynthUi.page('pronunciations', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard, data} = ctx;
    const base = url.root('/tts/pronunciations');
    const statusLine = root.querySelector('[data-status]');
    const form = root.querySelector('[data-form]');
    const formTitle = root.querySelector('[data-form-title]');
    const saveButton = root.querySelector('[data-save]');
    const cancelButton = root.querySelector('[data-cancel]');
    const rowsBody = root.querySelector('[data-rows]');
    const count = root.querySelector('[data-count]');
    const filter = root.querySelector('[data-filter]');
    const tagSelect = root.querySelector('[data-tag]');
    const builtinFilter = root.querySelector('[data-builtin-filter]');
    const builtins = root.querySelector('[data-builtins]');
    const builtinCount = root.querySelector('[data-builtin-count]');
    const scope = form.querySelector('details');
    const connectorSelect = root.querySelector('[data-connector]');
    const voiceSelect = root.querySelector('[data-voice]');
    const player = root.querySelector('[data-player]');
    const audio = root.querySelector('[data-audio]');
    const nowPlaying = root.querySelector('[data-now-playing]');
    const FIELDS = ['source_text', 'spoken_text', 'npc_names', 'races', 'tags'];

    let rules = [];
    let available = false;
    let editing = null;
    let busy = false;
    let speaking = false;
    let objectUrl = '';
    const quiet = error => error?.name === 'AbortError';
    const failText = error => (error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message);
    const values = () => Object.fromEntries(FIELDS.map(name => [name, form.elements[name].value.trim()]));
    const formDirty = () => form.elements.enabled.checked !== (editing?.enabled ?? true)
        || FIELDS.some(name => form.elements[name].value.trim() !== String(editing?.[name] ?? ''));
    const unguard = guard(() => busy || formDirty());

    // ---- Play

    const play = async (text, button) => {
        text = String(text || '').trim();
        if (speaking || !text) return;
        if (!connectorSelect.value || !voiceSelect.value) { status(statusLine, 'Choose a TTS connector and a voice under Preview voice.', 'error'); return; }
        speaking = true;
        if (button) button.disabled = true;
        status(statusLine, 'Speaking "' + text + '"…');
        try {
            const response = await fetch(url.root('/voice/preview.php'), {
                method: 'POST', cache: 'no-store', credentials: 'same-origin', signal,
                headers: {'Content-Type': 'application/json', Accept: 'audio/wav, application/json'},
                body: JSON.stringify({connector_id: Number(connectorSelect.value), voice_id: voiceSelect.value, text, csrf_token: data.csrf}),
            });
            if (!response.ok) {
                const answer = await response.json().catch(() => ({}));
                throw new Error(typeof answer.error === 'string' ? answer.error : 'The server answered HTTP ' + response.status + '.');
            }
            const blob = await response.blob();
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = URL.createObjectURL(blob);
            audio.src = objectUrl;
            player.hidden = false;
            nowPlaying.textContent = '"' + text + '" with ' + voiceSelect.value;
            status(statusLine, '');
            audio.play().catch(() => status(statusLine, 'Press play to listen.'));
        } catch (error) {
            if (!quiet(error)) status(statusLine, error.message === 'Failed to fetch' ? 'The server could not be reached.' : error.message, 'error');
        } finally {
            speaking = false;
            if (button) button.disabled = false;
        }
    };
    const playButton = (text, label) => {
        const button = h('button', {type: 'button', class: 'pron-play', 'aria-label': 'Play ' + label, text: '▶'});
        button.addEventListener('click', () => play(text, button));
        return button;
    };
    root.querySelector('[data-play-field]').addEventListener('click', event => play(form.elements.spoken_text.value, event.currentTarget));

    // ---- List

    const scopeOf = rule => {
        const parts = [['NPC', rule.npc_names], ['Race', rule.races], ['Tag', rule.tags]]
            .filter(([, value]) => String(value || '').trim() !== '').map(([label, value]) => label + ': ' + value);
        return parts.length ? parts.join(' · ') : 'Everyone';
    };
    const tagsOf = rule => String(rule.tags || '').split(',').map(tag => tag.trim().toLowerCase()).filter(Boolean);

    // Keep each reset beside its own search, including on cached pages.
    const addClear = (search, tag) => {
        const button = h('button', {type: 'button', text: 'Clear filter', hidden: true});
        button.addEventListener('click', () => {
            search.value = '';
            if (tag) tag.value = '';
            render();
            search.focus();
        });
        search.closest('.pron-toolbar').append(button);
        return button;
    };
    const clearCustom = addClear(filter, tagSelect);
    const clearBuiltin = addClear(builtinFilter);
    const missingRule = h('p', {class: 'synth-callout is-warning', role: 'status', hidden: true,
        text: 'This rule is no longer listed. You cannot save it. Copy any changes before choosing Cancel edit.'});
    formTitle.after(missingRule);

    // Each grid has its own search. Only custom rules have speaker tags.
    const renderList = (builtin, search, container, counter) => {
        const needle = search.value.trim().toLowerCase();
        const tag = builtin ? '' : tagSelect.value;
        const entries = rules.filter(rule => Boolean(rule.is_builtin) === builtin);
        const shown = entries.filter(rule => (!tag || tagsOf(rule).includes(tag))
            && (!needle || [rule.source_text, rule.spoken_text, rule.npc_names, rule.races, rule.tags].some(value => String(value || '').toLowerCase().includes(needle))));
        counter.textContent = (shown.length === entries.length ? '' : shown.length + ' of ') + entries.length + (entries.length === 1 ? ' entry' : ' entries');
        container.replaceChildren(...(shown.length ? shown.map(rule => {
            const inEditor = editing && editing.id === rule.id;
            const toggle = h('button', {type: 'button', text: inEditor ? 'Editing' : (rule.enabled ? 'Turn off' : 'Turn on'),
                disabled: !available || !rule.id || Boolean(inEditor)});
            toggle.addEventListener('click', () => write(base + '/' + rule.id, {method: 'PATCH', body: {enabled: !rule.enabled}},
                (rule.enabled ? 'Turned off ' : 'Turned on ') + '"' + rule.source_text + '".'));
            const actions = [];
            if (!rule.is_builtin) {
                const edit = h('button', {type: 'button', text: 'Edit', disabled: !available});
                edit.addEventListener('click', () => startEdit(rule));
                const remove = h('button', {type: 'button', class: 'danger delete-button', text: 'Delete', disabled: !available || Boolean(inEditor)});
                remove.addEventListener('click', () => {
                    if (editing?.id === rule.id) return;
                    if (window.confirm('Delete the rule for "' + rule.source_text + '"?')) write(base + '/' + rule.id, {method: 'DELETE'}, 'Deleted "' + rule.source_text + '".');
                });
                actions.push(edit, remove);
                if (inEditor) actions.push(h('span', {class: 'pron-scope', text: 'Choose Cancel edit to delete this rule.'}));
            }
            const spelling = (label, text) => h('div', {},
                h('span', {class: 'pron-label', text: label}),
                h('div', {class: 'pron-static-row'}, h('span', {class: 'pron-static', text}), playButton(text, text)));
            return h('div', {class: 'pron-cols pron-row' + (rule.enabled ? '' : ' is-disabled')},
                spelling('Original', rule.source_text), spelling('Spoken version', rule.spoken_text),
                h('div', {}, h('span', {class: 'pron-label', text: 'Applies to'}), h('p', {class: 'pron-scope', text: scopeOf(rule)})),
                h('div', {}, h('span', {class: 'pron-label', text: 'Enabled'}), h('span', {text: rule.enabled ? 'Yes' : 'No'})),
                h('div', {class: 'pron-actions'}, toggle, ...actions));
        }) : [h('p', {class: 'pron-empty', text: entries.length ? 'No rule matches.' : 'No rules yet.'})]));
    };
    const render = () => {
        clearCustom.hidden = !filter.value && !tagSelect.value;
        clearBuiltin.hidden = !builtinFilter.value;
        missingRule.hidden = !available || !editing || rules.some(rule => !rule.is_builtin && rule.id === editing.id);
        saveButton.disabled = !available || !missingRule.hidden;
        renderList(false, filter, rowsBody, count);
        renderList(true, builtinFilter, builtins, builtinCount);
    };

    const load = async () => {
        try {
            const answer = await api.json(base, {signal});
            rules = answer.items || [];
            available = answer.available !== false;
            root.querySelector('[data-unavailable]').hidden = available;
            const chosen = tagSelect.value;
            tagSelect.replaceChildren(h('option', {value: '', text: 'All tags'}),
                ...(answer.tags || []).map(tag => h('option', {value: tag, text: tag, selected: tag === chosen})));
            render();
        } catch (error) {
            if (!quiet(error)) {
                available = false;
                render();
                status(statusLine, 'The rules could not be read: ' + error.message, 'error');
            }
        }
    };

    // One write, then a fresh list. Errors keep the route's fixed text.
    const write = async (target, options, done) => {
        if (busy || !available) return false;
        busy = true;
        let ok = false;
        try {
            await api.json(target, {...options, purpose: api.EDIT, signal});
            toast(done);
            status(statusLine, '');
            ok = true;
        } catch (error) {
            if (!quiet(error)) status(statusLine, failText(error), 'error');
        } finally {
            await load();
            busy = false;
        }
        return ok;
    };

    // ---- Form

    const updateScope = () => {
        const summary = scopeOf(values());
        form.querySelector('.pron-badge').textContent = summary === 'Everyone' ? 'Global' : 'Scoped';
        form.querySelector('.pron-scope-text').textContent = summary === 'Everyone' ? 'Every NPC uses this entry.' : summary;
    };
    form.addEventListener('input', updateScope);
    const startEdit = rule => {
        if (busy || (rule && formDirty() && !window.confirm('Replace the unsaved pronunciation draft?'))) return;
        editing = rule;
        FIELDS.forEach(name => { form.elements[name].value = rule?.[name] ?? ''; });
        form.elements.enabled.checked = rule ? rule.enabled : true;
        formTitle.textContent = rule ? 'Edit the rule for "' + rule.source_text + '"' : 'Add Custom Pronunciation';
        saveButton.textContent = rule ? 'Save rule' : 'Add Entry';
        cancelButton.hidden = !rule;
        scope.open = Boolean(rule && (rule.npc_names || rule.races || rule.tags));
        updateScope();
        render();
        formTitle.focus();
    };
    cancelButton.addEventListener('click', () => startEdit(null));
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || saveButton.disabled) return;
        const body = {...values(), enabled: form.elements.enabled.checked};
        if (!body.source_text || !body.spoken_text) { status(statusLine, 'Fill in the written word and how to say it.', 'error'); statusLine.focus(); return; }
        const saved = await write(editing ? base + '/' + editing.id : base, {method: editing ? 'PATCH' : 'POST', body},
            (editing ? 'Saved' : 'Added') + ' the rule for "' + body.source_text + '".');
        // Keep edits typed while the save and list refresh were in flight.
        const current = values();
        if (saved && missingRule.hidden && FIELDS.every(name => current[name] === body[name]) && form.elements.enabled.checked === body.enabled) startEdit(null);
        else if (saved && editing) {
            // A newer draft may equal the old rule. Compare it to the acknowledged edit from now on.
            editing = {...editing, ...body};
        } else if (!saved) statusLine.focus();
    });
    filter.addEventListener('input', render);
    builtinFilter.addEventListener('input', render);
    tagSelect.addEventListener('change', render);

    // ---- Play with: connectors and sample voices, read once.

    (async () => {
        try {
            const page = await api.json(url.edit('/tts-connector') + '?limit=500', {signal});
            const connectors = (page.items || []).filter(item => item.driver && item.driver !== 'none')
                .sort((a, b) => String(a.label ?? '').localeCompare(String(b.label ?? '')) || a.id - b.id);
            connectorSelect.replaceChildren(...(connectors.length
                ? connectors.map(item => h('option', {value: String(item.id), text: (item.label || 'TTS connector ' + item.id) + ' · ' + item.driver}))
                : [h('option', {value: '', text: 'No TTS connector yet'})]));
        } catch (error) {
            if (!quiet(error)) connectorSelect.replaceChildren(h('option', {value: '', text: 'Connectors could not be read'}));
        }
        try {
            const answer = await api.json(url.root('/voice/samples.php'), {method: 'POST', body: {csrf_token: data.csrf}, signal});
            const voices = (answer.voice_samples || []).map(sample => sample.voice_id).sort((a, b) => a.localeCompare(b));
            voiceSelect.replaceChildren(...(voices.length ? voices.map(voice => h('option', {value: voice, text: voice}))
                : [h('option', {value: '', text: 'No voice samples yet'})]));
        } catch (error) {
            if (!quiet(error)) voiceSelect.replaceChildren(h('option', {value: '', text: 'Voices could not be read'}));
        }
    })();
    load();

    return () => {
        unguard();
        if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
});
