/**
 * Narration (templates/narrator.twig). GET /api/v1/narrator/settings gives every field; changes are drafts until Save All,
 * which sends one PATCH /api/v1/narrator/settings with the changed fields ({purpose: SynthUi.api.EDIT}); the server checks
 * them all before writing any. Profiles come from the edit API for the profile choice. Narrator actions are the catalog's
 * actions offered to the narrator, switched with PATCH /api/v1/edit/action-catalog/{code}?scope=narrator. Leaving with
 * unsaved changes asks first. Private narrators (R13c) come from GET /api/v1/narrator/private; Create or Save Revision and
 * Retire post to it with the session token (data-csrf).
 */
SynthUi.page('narrator', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const line = $('[data-status]');
    const panels = $('[data-panels]');
    const saveAll = $('[data-save-all]');
    const discard = $('[data-discard]');

    // [card title, note, [[field, label, extra]]]; extra: {min, max} for numbers, {long: true} for text areas.
    const LAYOUT = [
        ['Narrator', 'Whether the narrator speaks, under which name and voice, and with which profile’s connectors.', [
            ['enabled', 'Narrator talks'], ['roleplay_name', 'Roleplay name'], ['voiceid', 'Voice ID'], ['profile_id', 'Profile'],
            ['hide_from_context', 'Hide narrator lines from NPC context']]],
        ['When it speaks', 'Welcome lines, random comments, boredom, quest and note comments. Private narrators speak them for the narrator selected in the save. Cooldowns are in minutes.', [
            ['welcome_enabled', 'Welcome'], ['welcome_cooldown', 'Welcome cooldown', {min: 1, max: 1440}],
            ['random_enabled', 'Random narration'], ['random_chance', 'Random chance (%)', {min: 1, max: 100}], ['random_cooldown', 'Random cooldown', {min: 0, max: 10}],
            ['bored_enabled', 'Bored comments'], ['bored_chance', 'Bored chance (%)', {min: 1, max: 100}],
            ['quest_comment_enabled', 'Quest comments'], ['quest_comment_chance', 'Quest comment chance (%)', {min: 1, max: 100}],
            ['quest_comment_cooldown', 'Quest comment cooldown', {min: 1, max: 60}],
            ['readable_enabled', 'Note comments'], ['readable_cooldown', 'Note comment cooldown', {min: 1, max: 60}]]],
        ['Narration text', 'Inline narration and how *asterisk* text is handled.', [
            ['inline_narration_mode', 'Inline narration'], ['preserve_asterisks_in_context', 'Keep asterisk text in context'],
            ['remove_asterisks_from_player_input', 'Remove asterisk text from player input'],
            ['remove_asterisks_from_npc_output', 'Remove asterisk text from NPC output'],
            ['remove_player_autochat_asterisks', 'Remove asterisk text from player autochat']]],
        ['Diary', 'The narrator’s own diary.', [['diary_enabled', 'Diary'], ['auto_diary_enabled', 'Auto diary'], ['only_diary_access', 'Only diary access']]],
        ['Character', 'Who the narrator is. Dynamic profile lets play update the ticked fields.', [
            ['core', 'Core', {long: true}], ['background', 'Background', {long: true}], ['personality', 'Personality', {long: true}],
            ['speechstyle', 'Speech style', {long: true}], ['goals', 'Goals', {long: true}], ['worldknowledge', 'World knowledge tags'],
            ['prompt_head', 'Prompt head', {long: true}], ['dynamic_profile', 'Dynamic profile'], ['dynamic_profile_fields', 'Dynamic profile fields']]],
    ];
    const PROMPTS = [
        ['narrator_welcome_prompt', 'Welcome'], ['random_narration_prompt', 'Random narration'], ['narrator_bored_prompt', 'Bored'],
        ['quest_comment_prompt', 'Quest comment'], ['player_speech_style_prompt', 'Player speech style'],
        ['inline_narration_prompt_narrator', 'Inline narration (narrator)'], ['dialogue_line_inline_response_narrator', 'Inline response (narrator)'],
        ['inline_narration_prompt_npc', 'Inline narration (NPC)'], ['dialogue_line_inline_response_npc', 'Inline response (NPC)'],
    ];
    const INLINE_LABELS = {disabled: 'Off', narrator: 'Narrator voices it', npc: 'The NPC voices it', text_only: 'Text only'};
    const rows = [];
    let saved = {};
    let busy = false;

    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
    const changes = () => Object.fromEntries(rows.filter(row => !same(row.read(), saved[row.field])).map(row => [row.field, row.read()]));
    const refresh = () => {
        const count = Object.keys(changes()).length;
        saveAll.disabled = busy || count === 0;
        discard.disabled = busy || count === 0;
        saveAll.textContent = count ? `Save All (${count})` : 'Save All';
    };
    const release = guard(() => Object.keys(changes()).length > 0);

    const control = (field, value, extra, meta) => {
        const id = 'nr-' + field;
        if (typeof value === 'boolean') {
            const box = h('input', {type: 'checkbox', id});
            return {node: h('label', {class: 'st-switch'}, box, h('span', {text: 'On'})), read: () => box.checked, write: v => { box.checked = v === true; }};
        }
        if (field === 'inline_narration_mode' || field === 'profile_id') {
            const choices = field === 'profile_id' ? meta.profiles.map(item => [String(item.id), item.label || 'Profile #' + item.id])
                : meta.inline_modes.map(mode => [mode, INLINE_LABELS[mode] ?? mode]);
            const select = h('select', {id}, ...choices.map(([v, text]) => h('option', {value: v, text})));
            return {node: select, read: () => (field === 'profile_id' ? Number(select.value) : select.value), write: v => {
                if (![...select.options].some(option => option.value === String(v))) select.append(h('option', {value: String(v), text: '#' + v + ' (missing)'}));
                select.value = String(v);
            }};
        }
        if (field === 'dynamic_profile_fields') {
            const boxes = meta.dynamic_fields.map(name => h('input', {type: 'checkbox', value: name}));
            return {node: h('div', {class: 'st-context', id}, ...boxes.map(box => h('label', {class: 'st-context-option'}, box, ' ', box.value))),
                read: () => boxes.filter(box => box.checked).map(box => box.value), write: v => { boxes.forEach(box => { box.checked = v.includes(box.value); }); }, wide: true};
        }
        if (typeof value === 'number') {
            const input = h('input', {type: 'number', id, step: '1', min: extra.min, max: extra.max});
            return {node: input, read: () => (input.value.trim() === '' ? null : Number(input.value)), write: v => { input.value = String(v); }};
        }
        const input = extra.long ? h('textarea', {id, rows: 4}) : h('input', {type: 'text', id, maxlength: field === 'roleplay_name' ? 64 : 20000});
        return {node: input, read: () => input.value, write: v => { input.value = v ?? ''; }, wide: extra.long};
    };

    const render = (settings, meta) => {
        saved = settings;
        for (const [title, note, fields] of LAYOUT) {
            const list = h('div', {class: 'st-rows'});
            for (const [field, label, extra = {}] of fields) {
                if (!(field in settings)) continue;
                const made = control(field, settings[field], extra, meta);
                made.write(settings[field]);
                const node = h('div', {class: 'st-row' + (made.wide ? ' is-wide' : '')}, h('div', {class: 'st-row-head'}, h('label', {for: 'nr-' + field, class: 'st-label', text: label})), made.node);
                rows.push({field, read: made.read, write: made.write, node});
                list.append(node);
            }
            panels.append(h('section', {class: 'synth-card st-card'}, h('h2', {text: title}), h('p', {class: 'synth-muted st-note', text: note}), list));
        }
        panels.addEventListener('input', refresh);
        panels.addEventListener('change', refresh);
        refresh();
    };

    saveAll.addEventListener('click', async () => {
        const body = changes();
        if (busy || !Object.keys(body).length) return;
        if (Object.values(body).some(value => value === null)) { status(line, 'Fill in every number before saving.', 'error'); return; }
        busy = true;
        refresh();
        status(line, 'Saving…');
        try {
            const answer = await api.json(url.root('/narrator/settings'), {method: 'PATCH', body, purpose: api.EDIT, signal});
            saved = answer.settings;
            rows.forEach(row => row.write(saved[row.field]));
            status(line, '');
            toast('Narration saved. The narrator uses it from its next line.');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(line, error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, 'error');
        } finally {
            busy = false;
            refresh();
        }
    });
    discard.addEventListener('click', () => { rows.forEach(row => row.write(saved[row.field])); status(line, ''); refresh(); });

    // Narration prompts: links into the Prompts Manager.
    $('[data-prompt-links]').replaceChildren(...PROMPTS.map(([key, label]) => h('li', {},
        h('a', {href: url.ui('/configuration', {tab: 'prompts', prompt: key}), text: label}), ' ', h('code', {class: 'synth-muted', text: key}))));
    $('[data-prompts]').hidden = false;

    // Narrator actions: the catalog's actions offered to the narrator, with a switch each.
    const actionRows = $('[data-action-rows]');
    const actionStatus = $('[data-actions-status]');
    const loadActions = async () => {
        try {
            const catalog = await api.json(url.edit('/action-catalog'), {signal});
            const actions = [...(catalog.actions ?? []), ...(catalog.custom ?? [])].filter(action => action.offers?.narrator);
            status(actionStatus, actions.length ? '' : 'No action is offered to the narrator.');
            actionRows.replaceChildren(...actions.map(action => {
                const button = h('button', {type: 'button', class: 'btn-sm', text: action.activated ? 'Switch off' : 'Switch on'});
                button.addEventListener('click', async () => {
                    button.disabled = true;
                    try {
                        await api.json(url.edit('/action-catalog/' + encodeURIComponent(action.code)) + '?scope=narrator',
                            {method: 'PATCH', body: {activated: !action.activated}, purpose: api.EDIT, signal});
                        toast(action.code + (action.activated ? ' switched off.' : ' switched on.'));
                        await loadActions();
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        button.disabled = false;
                        status(actionStatus, error.message || 'The action could not be switched.', 'error');
                    }
                });
                return h('tr', {}, h('td', {text: action.prompt_name || action.code}), h('td', {class: 'synth-mono', text: action.code}),
                    h('td', {}, h('span', {class: 'synth-pill' + (action.activated ? ' is-ok' : ''), text: action.activated ? 'On' : 'Off'})), h('td', {}, button));
            }));
            $('[data-actions]').hidden = false;
        } catch (error) {
            if (error?.name === 'AbortError') return;
            $('[data-actions]').hidden = false;
            status(actionStatus, error.message || 'The narrator actions could not be read.', 'error');
        }
    };

    // Private narrators: the library of named narrators only the player hears. Each save is a new immutable revision.
    const privateCard = $('[data-private]');
    const privateStatus = $('[data-private-status]');
    const privateRows = $('[data-private-rows]');
    const privateForm = $('[data-private-form]');
    const privateSave = $('[data-private-save]');
    const privateCancel = $('[data-private-cancel]');
    const PRIVATE_FIELDS = ['name', 'voice', 'personality', 'background', 'style'];
    let editingId = '';
    const privatePost = (path, body) => api.json(url.root('/narrator/private' + path),
        {method: 'POST', purpose: api.EDIT, body: {...body, csrf_token: root.dataset.csrf || ''}, signal});
    const editPrivate = narrator => {
        editingId = narrator ? narrator.definition_id : '';
        PRIVATE_FIELDS.forEach(field => { privateForm.elements[field].value = narrator ? narrator[field] : ''; });
        privateForm.elements.profile_id.value = narrator && narrator.profile_id !== null ? String(narrator.profile_id) : '';
        $('[data-private-form-title]').textContent = narrator ? 'Edit ' + narrator.name + ' (new revision)' : 'New private narrator';
        privateSave.textContent = narrator ? 'Save Revision' : 'Create Narrator';
        privateCancel.hidden = !narrator;
        if (narrator) privateForm.elements.name.focus();
    };
    const loadPrivate = async () => {
        let library;
        try {
            library = await api.json(url.root('/narrator/private'), {signal});
        } catch (error) {
            if (error?.name === 'AbortError') return;
            privateCard.hidden = false;
            status(privateStatus, error.message || 'The private narrators could not be read.', 'error');
            return;
        }
        privateCard.hidden = false;
        if (!library.ready) {
            $('[data-private-list]').hidden = privateForm.hidden = true;
            status(privateStatus, 'Private narrator tables are not installed yet. Run the database update, then reload this page.');
            return;
        }
        const labels = new Map(library.profiles.map(item => [item.id, item.label || 'Profile ' + item.id]));
        const select = privateForm.elements.profile_id;
        const chosen = select.value;
        select.replaceChildren(h('option', {value: '', text: 'Default narrator profile'}),
            ...library.profiles.map(item => h('option', {value: String(item.id), text: labels.get(item.id)})));
        select.value = chosen;
        status(privateStatus, library.narrators.length ? '' : 'No private narrators yet. Create one below.');
        $('[data-private-list]').hidden = library.narrators.length === 0;
        privateRows.replaceChildren(...library.narrators.map(narrator => {
            const edit = h('button', {type: 'button', class: 'btn-sm', text: 'Edit', 'aria-label': 'Edit ' + narrator.name});
            edit.addEventListener('click', () => editPrivate(narrator));
            const retire = h('button', {type: 'button', class: 'btn-sm', text: 'Retire', 'aria-label': 'Retire ' + narrator.name});
            retire.addEventListener('click', async () => {
                if (!window.confirm('Retire ' + narrator.name + '? Saves that already use it keep their revision.')) return;
                retire.disabled = true;
                try {
                    await privatePost('/' + encodeURIComponent(narrator.definition_id) + '/retire', {});
                    if (editingId === narrator.definition_id) editPrivate(null);
                    toast('Narrator retired. Saves that already use it keep their revision.');
                    await loadPrivate();
                } catch (error) {
                    if (error?.name === 'AbortError') return;
                    retire.disabled = false;
                    status(privateStatus, error.message || 'The narrator could not be retired.', 'error');
                }
            });
            const history = h('details', {}, h('summary', {}, String(narrator.revision_id), ' ', h('span', {class: 'synth-muted', text: '(' + narrator.revisions + ' total)'})),
                h('ul', {class: 'nr-private-history synth-muted'}, ...narrator.history.map(item => h('li', {text: item.revision_id + ' · ' + item.name + ' · ' + item.created_at}))));
            return h('tr', {}, h('td', {text: narrator.name}), h('td', {}, history),
                h('td', {text: narrator.profile_id === null ? 'Default narrator profile' : (labels.get(narrator.profile_id) ?? 'Profile ' + narrator.profile_id)}),
                h('td', {}, narrator.voice === '' ? h('span', {class: 'synth-muted', text: 'Profile default'}) : narrator.voice),
                h('td', {}, h('div', {class: 'nr-private-actions'}, edit, retire)));
        }));
        // A save's roster changes only in game. "Send to game" offers a newer library revision; the player accepts it there.
        const rosters = library.rosters ?? [];
        const latest = new Map(library.narrators.map(narrator => [narrator.definition_id, narrator.revision_id]));
        const offers = library.offers ?? {};
        $('[data-roster-empty]').hidden = rosters.length !== 0;
        $('[data-roster-list]').hidden = rosters.length === 0;
        $('[data-roster-rows]').replaceChildren(...rosters.map(roster => {
            const waiting = offers[roster.playthrough_id];
            const items = roster.applied.map(item => {
                const label = item.name + ' (rev ' + item.revision_id + ')' + (item.definition_id === roster.selected ? ', selected' : '');
                const newest = latest.get(item.definition_id);
                if (newest === undefined || newest <= item.revision_id) return h('li', {text: label});
                if (waiting && waiting.definition_id === item.definition_id) return h('li', {}, label, ' ', h('span', {class: 'synth-muted', text: 'rev ' + waiting.revision_id + ' waiting in game'}));
                const send = h('button', {type: 'button', class: 'btn-sm', text: 'Send rev ' + newest + ' to game', 'aria-label': 'Send revision ' + newest + ' of ' + item.name + ' to ' + roster.playthrough_id});
                send.addEventListener('click', async () => {
                    send.disabled = true;
                    try {
                        await privatePost('/' + encodeURIComponent(item.definition_id) + '/offer', {playthrough_id: roster.playthrough_id});
                        toast('Sent. The game asks the player to /narrator accept or /narrator decline.');
                        await loadPrivate();
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        send.disabled = false;
                        status(privateStatus, error.message || 'The update could not be sent.', 'error');
                    }
                });
                return h('li', {}, label, ' ', send);
            });
            return h('tr', {}, h('td', {}, h('code', {text: roster.playthrough_id})), h('td', {text: roster.updated_at}),
                h('td', {}, items.length === 0 ? h('span', {class: 'synth-muted', text: 'None'}) : h('ul', {class: 'nr-roster'}, ...items)));
        }));
    };
    privateCancel.addEventListener('click', () => editPrivate(null));
    privateForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!privateForm.elements.name.value.trim()) { status(privateStatus, 'A narrator needs a name.', 'error'); return; }
        const body = Object.fromEntries(PRIVATE_FIELDS.map(field => [field, privateForm.elements[field].value]));
        body.profile_id = privateForm.elements.profile_id.value === '' ? null : Number(privateForm.elements.profile_id.value);
        if (editingId) body.definition_id = editingId;
        privateSave.disabled = true;
        try {
            const answer = await privatePost('', body);
            toast('Saved ' + body.name.trim() + ' as revision ' + answer.revision_id + '. Select it in game to apply it.');
            editPrivate(null);
            await loadPrivate();
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(privateStatus, error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, 'error');
        } finally {
            privateSave.disabled = false;
        }
    });

    (async () => {
        let answer, profiles;
        try {
            [answer, profiles] = await Promise.all([
                api.json(url.root('/narrator/settings'), {signal}),
                api.json(url.edit('/profile') + '?limit=500&order=id', {signal}),
            ]);
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The narrator could not be read.', 'error');
            return;
        }
        status(line, '');
        render(answer.settings, {profiles: profiles.items ?? [], inline_modes: answer.inline_modes ?? [], dynamic_fields: answer.dynamic_fields ?? []});
        loadActions();
        loadPrivate();
    })();

    return release;
});
