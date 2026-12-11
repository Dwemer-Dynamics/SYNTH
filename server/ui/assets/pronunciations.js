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
    const connectorSelect = root.querySelector('[data-connector]');
    const voiceSelect = root.querySelector('[data-voice]');
    const player = root.querySelector('[data-player]');
    const audio = root.querySelector('[data-audio]');
    const nowPlaying = root.querySelector('[data-now-playing]');
    const FIELDS = ['source_text', 'spoken_text', 'npc_names', 'races', 'tags'];

    let rules = [];
    let available = true;
    let editing = null;
    let busy = false;
    let speaking = false;
    let objectUrl = '';
    const quiet = error => error?.name === 'AbortError';
    const failText = error => (error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message);
    const values = () => Object.fromEntries(FIELDS.map(name => [name, form.elements[name].value.trim()]));
    const formDirty = () => FIELDS.some(name => form.elements[name].value.trim() !== String(editing?.[name] ?? ''));
    const unguard = guard(() => busy || formDirty());

    // ---- Play

    const play = async (text, button) => {
        text = String(text || '').trim();
        if (speaking || !text) return;
        if (!connectorSelect.value || !voiceSelect.value) { status(statusLine, 'Choose a TTS connector and a voice under Play with.', 'error'); return; }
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

    const render = () => {
        const needle = filter.value.trim().toLowerCase();
        const tag = tagSelect.value;
        const shown = rules.filter(rule => (!tag || rule.is_builtin || tagsOf(rule).includes(tag))
            && (!needle || [rule.source_text, rule.spoken_text, rule.npc_names, rule.races, rule.tags].some(value => String(value || '').toLowerCase().includes(needle))));
        const custom = rules.filter(rule => !rule.is_builtin).length;
        count.textContent = rules.length - custom + ' built-in, ' + custom + ' yours' + (shown.length !== rules.length ? ' · ' + shown.length + ' shown' : '');
        rowsBody.replaceChildren(...(shown.length ? shown.map(rule => {
            const toggle = h('button', {type: 'button', text: rule.enabled ? 'Turn off' : 'Turn on', disabled: !available || !rule.id});
            toggle.addEventListener('click', () => write(base + '/' + rule.id, {method: 'PATCH', body: {enabled: !rule.enabled}},
                (rule.enabled ? 'Turned off ' : 'Turned on ') + '"' + rule.source_text + '".'));
            const actions = [toggle];
            if (!rule.is_builtin) {
                const edit = h('button', {type: 'button', text: 'Edit', disabled: !available});
                edit.addEventListener('click', () => startEdit(rule));
                const remove = h('button', {type: 'button', class: 'danger', text: 'Delete', disabled: !available});
                remove.addEventListener('click', () => {
                    if (window.confirm('Delete the rule for "' + rule.source_text + '"?')) write(base + '/' + rule.id, {method: 'DELETE'}, 'Deleted "' + rule.source_text + '".');
                });
                actions.push(edit, remove);
            }
            return h('tr', {class: rule.enabled ? '' : 'pron-off'},
                h('td', {}, h('span', {class: 'pron-with-play'}, h('span', {text: rule.source_text}), playButton(rule.source_text, rule.source_text))),
                h('td', {}, h('span', {class: 'pron-with-play'}, h('span', {text: rule.spoken_text}), playButton(rule.spoken_text, rule.spoken_text))),
                h('td', {text: scopeOf(rule)}),
                h('td', {}, h('span', {class: 'synth-pill' + (rule.enabled ? ' is-ok' : ''), text: (rule.is_builtin ? 'Built-in' : 'Yours') + (rule.enabled ? '' : ', off')})),
                h('td', {}, h('span', {class: 'tts-actions pron-actions'}, actions)));
        }) : [h('tr', {}, h('td', {colspan: 5, class: 'synth-muted', text: rules.length ? 'No rule matches.' : 'No rules yet.'}))]));
    };

    const load = async () => {
        try {
            const answer = await api.json(base, {signal});
            rules = answer.items || [];
            available = answer.available !== false;
            root.querySelector('[data-unavailable]').hidden = available;
            saveButton.disabled = !available;
            const chosen = tagSelect.value;
            tagSelect.replaceChildren(h('option', {value: '', text: 'All rules'}),
                ...(answer.tags || []).map(tag => h('option', {value: tag, text: tag, selected: tag === chosen})));
            render();
        } catch (error) {
            if (!quiet(error)) { count.textContent = ''; status(statusLine, 'The rules could not be read: ' + error.message, 'error'); }
        }
    };

    // One write, then a fresh list. Errors keep the route's fixed text.
    const write = async (target, options, done) => {
        if (busy) return false;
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
            busy = false;
        }
        await load();
        return ok;
    };

    // ---- Form

    const startEdit = rule => {
        editing = rule;
        FIELDS.forEach(name => { form.elements[name].value = rule?.[name] ?? ''; });
        form.elements.enabled.checked = rule ? rule.enabled : true;
        formTitle.textContent = rule ? 'Edit the rule for "' + rule.source_text + '"' : 'Add a rule';
        saveButton.textContent = rule ? 'Save rule' : 'Add rule';
        cancelButton.hidden = !rule;
        if (rule) formTitle.focus();
    };
    cancelButton.addEventListener('click', () => startEdit(null));
    saveButton.addEventListener('click', async () => {
        const body = {...values(), enabled: form.elements.enabled.checked};
        if (!body.source_text || !body.spoken_text) { status(statusLine, 'Fill in the written word and how to say it.', 'error'); return; }
        const saved = await write(editing ? base + '/' + editing.id : base, {method: editing ? 'PATCH' : 'POST', body},
            (editing ? 'Saved' : 'Added') + ' the rule for "' + body.source_text + '".');
        if (saved) startEdit(null);
    });
    filter.addEventListener('input', render);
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
