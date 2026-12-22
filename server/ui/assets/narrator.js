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
        ['When it speaks', 'Welcome lines, random comments, boredom, quest and note comments, and Smart Wait (/narrator wait in game). Private narrators speak them for the narrator selected in the save. Cooldowns are in minutes.', [
            ['welcome_enabled', 'Welcome'], ['welcome_cooldown', 'Welcome cooldown', {min: 1, max: 1440}],
            ['random_enabled', 'Random narration'], ['random_chance', 'Random chance (%)', {min: 1, max: 100}], ['random_cooldown', 'Random cooldown', {min: 0, max: 10}],
            ['bored_enabled', 'Bored comments'], ['bored_chance', 'Bored chance (%)', {min: 1, max: 100}],
            ['quest_comment_enabled', 'Quest comments'], ['quest_comment_chance', 'Quest comment chance (%)', {min: 1, max: 100}],
            ['quest_comment_cooldown', 'Quest comment cooldown', {min: 1, max: 60}],
            ['readable_enabled', 'Note comments'], ['readable_cooldown', 'Note comment cooldown', {min: 1, max: 60}],
            ['smart_wait_enabled', 'Smart Wait (tells a described wait; one model call per wait)']]],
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
    const guestDrafts = new Map();
    const release = guard(() => Object.keys(changes()).length > 0 || guestDrafts.size > 0 || privateBusy || privateDirty());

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
        const submitted = rows.map(row => row.read());
        busy = true;
        refresh();
        status(line, 'Saving…');
        try {
            const answer = await api.json(url.root('/narrator/settings'), {method: 'PATCH', body, purpose: api.EDIT, signal});
            saved = answer.settings;
            // Keep edits made while the request was in flight, including fields absent from this PATCH.
            rows.forEach((row, i) => { if (same(row.read(), submitted[i])) row.write(saved[row.field]); });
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
    // Each row owns its pending intent. A reread for one switch cannot replace another pending row.
    // The private turn accepts only these catalog entries, even when other narrator modes have more.
    const privateCodes = new Set(['SpawnCaps', 'SpawnItem', 'TeleportActor', 'BringNpc']);
    const refreshActionNote = () => {
        $('[data-private-actions-off]').hidden = !!actionRows.querySelector('[data-private-enabled]');
    };
    const actionRow = action => {
        const code = action.code;
        const label = h('td');
        const badge = h('span');
        const button = h('button', {type: 'button', class: 'btn-sm'});
        const note = h('div', {role: 'status'});
        const row = h('tr', {}, label, h('td', {class: 'synth-mono', text: code}), h('td', {}, badge), h('td', {}, button, note));
        let wanted = !action.activated;
        let checkOnly = false;
        const valid = item => item?.code === code && typeof item.activated === 'boolean' && typeof item.prompt_name === 'string'
            && typeof item.offers?.narrator === 'boolean'
            && (!Object.hasOwn(item, 'revision') || (typeof item.revision === 'string' && /^[a-f0-9]{64}$/.test(item.revision)));
        const show = () => {
            row.toggleAttribute('data-private-enabled', privateCodes.has(code) && action.activated);
            refreshActionNote();
            label.textContent = action.prompt_name || code;
            badge.className = 'synth-pill' + (action.activated ? ' is-ok' : '');
            badge.textContent = action.activated ? 'On' : 'Off';
            button.textContent = wanted ? 'Switch On' : 'Switch Off';
        };
        show();
        button.addEventListener('click', async () => {
            if (button.disabled || signal.aborted) return;
            button.disabled = true;
            let reason = '';
            try {
                let current;
                if (!checkOnly && valid(action)) {
                    status(note, 'Saving…');
                    const body = {activated: wanted, expected_revision: action.revision};
                    try {
                        const reply = await api.json(url.edit('/action-catalog/' + encodeURIComponent(code)) + '?scope=narrator',
                            {method: 'PATCH', body, purpose: api.EDIT, signal});
                        if (signal.aborted) return;
                        if (reply.ok === true && reply.code === code && valid(reply.action)
                            && reply.action.revision && reply.activated === reply.action.activated) current = reply.action;
                    } catch (error) {
                        if (signal.aborted) return;
                        if (!error.unknown) reason = error.code === 'stale_revision'
                            ? 'Another edit was saved first.' : error.message;
                    }
                }
                if (!current) {
                    status(note, 'Checking current state…');
                    const latest = await api.json(url.edit('/action-catalog'), {signal});
                    if (signal.aborted) return;
                    current = [...latest.actions, ...latest.custom].find(item => item.code === code);
                    if (current && !valid(current)) throw new Error();
                }
                if (!current?.offers.narrator) {
                    row.remove();
                    refreshActionNote();
                    status(actionStatus, code + ' is no longer offered to the narrator.');
                    return;
                }
                action = current;
                checkOnly = false;
                if (action.activated === wanted) {
                    wanted = !action.activated;
                    show();
                    status(note, '');
                    toast(code + (action.activated ? ' is on.' : ' is off.'));
                } else {
                    show();
                    button.textContent = wanted ? 'Retry Switch On' : 'Retry Switch Off';
                    status(note, (reason || 'Change not confirmed.') + (wanted ? ' Currently off. Requested on.' : ' Currently on. Requested off.')
                        + (action.revision ? '' : ' This server cannot check for concurrent edits.'), 'error');
                }
            } catch (error) {
                if (signal.aborted) return;
                checkOnly = true;
                button.textContent = 'Check Current State';
                status(note, 'Could not verify the switch.' + (wanted ? ' Requested on.' : ' Requested off.'), 'error');
            } finally {
                button.disabled = false;
            }
        });
        return row;
    };
    const loadActions = async () => {
        try {
            const catalog = await api.json(url.edit('/action-catalog'), {signal});
            if (signal.aborted) return;
            const actions = [...(catalog.actions ?? []), ...(catalog.custom ?? [])].filter(action => action.offers?.narrator);
            status(actionStatus, actions.length ? '' : 'No action is offered to the narrator.');
            actionRows.replaceChildren(...actions.map(actionRow));
            refreshActionNote();
            $('[data-actions]').hidden = false;
        } catch (error) {
            if (error?.name === 'AbortError') return;
            $('[data-actions]').hidden = false;
            actionStatus.closest('.nr-shared').open = true;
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
    const search = $('[data-private-search]');
    const recordStatus = $('[data-record-status]');
    const newRecord = $('[data-private-new]');
    const requested = new URLSearchParams(location.search).getAll('narrator_definition');
    let editingId = '';
    let editingRevision;
    let privateBusy = false;
    let libraryReady = false;
    let baseline;
    const objectRows = $('[data-object-rows]');
    const objectHint = $('[data-object-hint]');
    const privateValues = () => [...PRIVATE_FIELDS, 'profile_id', 'scope', 'object_hint'].map(field => privateForm.elements[field].value)
        .concat(privateForm.elements.narrator_actions_enabled.checked);
    // A talking object (scope "object") is bound in game instead of selected, and its hint describes the thing it speaks from.
    const showScope = () => {
        objectHint.hidden = privateForm.elements.scope.value !== 'object';
        $('[data-private-actions]').hidden = !objectHint.hidden;
    };
    privateForm.elements.scope.addEventListener('change', showScope);
    const privateDirty = () => baseline && !same(baseline, privateValues());
    const recordUrl = id => url.ui('/configuration', {tab: 'narration', narrator_definition: id}) + '#private-narrators';
    const filterDirectory = () => {
        const term = search.value.trim().toLowerCase();
        let count = 0;
        for (const card of [...privateRows.children, ...objectRows.children]) {
            card.hidden = !card.dataset.search.includes(term);
            if (!card.hidden) count++;
            const link = card.querySelector('a');
            if (link) {
                if (card.dataset.id === editingId) link.setAttribute('aria-current', 'true');
                else link.removeAttribute('aria-current');
            }
        }
        $('[data-private-count]').textContent = count ? count + ' of ' + (privateRows.childElementCount + objectRows.childElementCount) : 'No matching narrators';
    };
    search.addEventListener('input', filterDirectory);
    // Fragment history can restore an older definition URL while the same editor stays mounted.
    window.addEventListener('popstate', () => {
        if (!baseline) return;
        const current = new URL(location.href);
        if (editingId) current.searchParams.set('narrator_definition', editingId);
        else current.searchParams.delete('narrator_definition');
        if (current.href !== location.href) history.replaceState(history.state, '', current);
    }, {signal});
    const privatePost = (path, body) => api.json(url.root('/narrator/private' + path),
        {method: 'POST', purpose: api.EDIT, body: {...body, csrf_token: root.dataset.csrf || ''}, signal});
    const chooseProfile = value => {
        const select = privateForm.elements.profile_id;
        if (value && ![...select.options].some(option => option.value === value)) {
            select.append(h('option', {value, text: 'Profile ' + value + ' (unavailable)', disabled: true}));
        }
        select.value = value;
    };
    const editor = $('.nr-editor');
    const heading = $('[data-private-form-title]');
    const buttons = privateSave.parentElement;
    const saveError = h('p', {class: 'synth-status', role: 'alert', tabindex: '-1'});
    const bar = h('div', {class: 'nr-editor-bar'});
    // Keep keyboard focus between the wrapped actions and the bottom of the dialog.
    editor.addEventListener('focusin', ({target}) => {
        if (bar.contains(target)) return;
        const field = target.getBoundingClientRect();
        const bounds = editor.getBoundingClientRect();
        const top = Math.max(bounds.top, bar.getBoundingClientRect().bottom) + 8;
        const bottom = bounds.bottom - 8;
        if (field.top < top) editor.scrollTop -= top - field.top;
        else if (field.bottom > bottom) editor.scrollTop += Math.min(field.bottom - bottom, field.top - top);
    });
    editor.addEventListener('cancel', event => {
        event.preventDefault();
        navigate(null);
    });
    // narrator: a record to edit, 'new' for an empty editor (New Narrator), or null for no editor.
    const editPrivate = target => {
        const creating = target === 'new';
        const narrator = creating ? null : target;
        status(recordStatus, '');
        editingRevision = narrator?.revision_id;
        editingId = narrator ? narrator.definition_id : '';
        PRIVATE_FIELDS.forEach(field => { privateForm.elements[field].value = narrator ? narrator[field] : ''; });
        chooseProfile(narrator?.profile_id == null ? '' : String(narrator.profile_id));
        privateForm.elements.scope.value = narrator?.scope === 'object' ? 'object' : 'narrator';
        privateForm.elements.scope.disabled = !!narrator;
        privateForm.elements.narrator_actions_enabled.checked = narrator?.narrator_actions_enabled ?? true;
        privateForm.elements.object_hint.value = narrator?.object_hint ?? '';
        showScope();
        heading.textContent = narrator ? 'Edit ' + narrator.name + ' (new revision)' : 'New Private Narrator';
        privateSave.textContent = narrator ? 'Save Revision' : 'Create Narrator';
        privateCancel.hidden = !narrator;
        $('[data-private-id]').textContent = editingId;
        $('[data-private-id]').hidden = !editingId;
        baseline = privateValues();
        privateForm.hidden = privateSave.disabled = !libraryReady;
        filterDirectory();
        // Keep one form and one revision baseline. As CHIM, every narrator, new or named, is edited in the editor window.
        if (narrator || creating) {
            status(saveError, '');
            buttons.prepend(privateCancel);
            bar.append(heading, buttons, recordStatus, privateStatus, saveError);
            privateForm.prepend(bar);
            editor.append(privateForm);
            editor.showModal();
            heading.focus();
        } else if (editor.open) {
            editor.close();
            privateForm.prepend(heading);
            buttons.append(privateCancel);
            privateForm.append(buttons);
            $('[data-private-list]').before(recordStatus);
            $('[data-private-list]').before(privateStatus);
            bar.remove();
            editor.after(privateForm);
            $('#nr-private-title').focus();
        }
        if (!narrator && !creating) privateForm.hidden = true;
    };
    // Moving between definitions never changes a save's selection or drops other dashboard drafts.
    const navigate = narrator => {
        if (privateBusy) return;
        if (narrator && narrator !== 'new' && narrator.definition_id === editingId && narrator.revision_id === editingRevision) {
            privateForm.elements.name.focus();
            return;
        }
        if (privateDirty() && !window.confirm('Discard unsaved private narrator edits?')) return;
        history.replaceState(history.state, '', recordUrl(narrator === 'new' ? undefined : narrator?.definition_id));
        editPrivate(narrator);
    };
    const checkpoint = roster => JSON.stringify([roster.playthrough_id, roster.state_id]);
    const choices = new Map();
    const rosterStatus = $('[data-roster-status]');
    let loadVersion = 0;
    // Each playthrough saves guest choices separately from revision offers and shared narration settings.
    const guestControls = (roster, available) => {
        const key = checkpoint(roster);
        const prefs = roster.conversation;
        const draft = guestDrafts.get(key) ?? prefs;
        const summary = h('summary', {text: 'Conversation guests'});
        const details = h('details', {}, summary);
        details.open = guestDrafts.has(key);
        const form = h('form', {class: 'nr-private-form'});
        const boxes = available.filter(item => item.definition_id !== roster.selected).map(item => {
            const box = h('input', {type: 'checkbox', value: item.definition_id});
            box.checked = (draft.included ?? []).includes(item.definition_id);
            return {box, label: h('label', {class: 'st-context-option'}, box, ' ', item.name)};
        });
        if (!boxes.length && !draft.included?.length && !guestDrafts.has(key)) return null;
        const chance = h('input', {type: 'number', min: 0, max: 100, step: 1});
        chance.required = true;
        chance.value = draft.chance ?? 15;
        const limit = h('select', {}, h('option', {value: '1', text: '1'}), h('option', {value: '2', text: '2'}), h('option', {value: '3', text: '3'}));
        limit.value = draft.limit ?? 2;
        // Who makes the chorus's automatic comments; the decision model is asked only while chorus decisions are on.
        const automatic = h('select', {}, h('option', {value: 'lead', text: 'Lead voice only'}), h('option', {value: 'decide', text: 'Decision model picks'}));
        automatic.value = draft.automatic === 'decide' ? 'decide' : 'lead';
        const save = h('button', {type: 'submit', class: 'btn-save', text: 'Save Guests'});
        const message = h('p', {class: 'synth-status', role: 'status'});
        const clear = h('button', {type: 'button', class: 'btn-sm', text: 'Clear All'});
        const reset = h('button', {type: 'button', class: 'btn-sm', text: 'Reload Guests'});
        reset.addEventListener('click', () => {
            if (guestDrafts.has(key) && !window.confirm('Discard these guest edits and reload the saved choices?')) return;
            fields.disabled = true;
            loadPrivate(key).finally(() => { fields.disabled = false; });
        });
        const fields = h('fieldset', {}, h('legend', {text: 'Invited narrators'}),
            h('div', {class: 'nr-private-actions'}, ...boxes.map(item => item.label)),
            h('div', {class: 'nr-private-grid'}, h('label', {}, 'Chance (%)', chance), h('label', {}, 'Max Replies', limit), h('label', {}, 'Automatic Comments', automatic)), h('div', {class: 'nr-private-actions'}, save, clear, reset));
        form.append(fields, message);
        // A different save can have a smaller roster. Preserve guests absent here unless explicitly cleared.
        let hidden = (draft.included ?? []).filter(id => !boxes.some(item => item.box.value === id));
        const values = () => ({revision: draft.revision, chance: chance.value, limit: Number(limit.value), automatic: automatic.value,
            included: [...hidden, ...boxes.filter(item => item.box.checked).map(item => item.box.value)]});
        const showCount = () => {
            summary.textContent = 'Conversation Guests (' + boxes.filter(item => item.box.checked).length + ' here'
                + (hidden.length ? ', ' + hidden.length + ' inactive' : '') + ')';
        };
        showCount();
        if (draft.revision !== prefs.revision || hidden.some(id => !prefs.included?.includes(id))) {
            save.disabled = true;
            status(message, 'Guest choices changed. Reload guests to discard these edits and see the saved choices.', 'error');
        }
        form.addEventListener('input', () => { guestDrafts.set(key, values()); showCount(); });
        clear.addEventListener('click', () => {
            hidden = [];
            boxes.forEach(item => { item.box.checked = false; });
            guestDrafts.set(key, values());
            showCount();
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (save.disabled || fields.disabled) return;
            const body = values();
            if (body.included.length > 16) { status(message, 'Clear inactive guests before adding more.', 'error'); return; }
            fields.disabled = true;
            try {
                const result = await privatePost('/conversation', {...body, chance: Number(body.chance),
                    state_id: roster.state_id, playthrough_id: roster.playthrough_id});
                if (!form.isConnected) return;
                draft.revision = result.revision;
                guestDrafts.delete(key);
                status(message, 'Guest settings saved.');
            } catch (error) {
                if (error?.name === 'AbortError') return;
                save.disabled = error.status === 409 || error.unknown;
                status(message, save.disabled ? 'Save unconfirmed. Reload guests to check the current save and choices.' : error.message, 'error');
            } finally {
                fields.disabled = false;
            }
        });
        details.append(form);
        return details;
    };
    const loadPrivate = async discardKey => {
        const version = ++loadVersion;
        let library;
        try {
            library = await api.json(url.root('/narrator/private'), {signal});
            if (signal.aborted || version !== loadVersion) return;
        } catch (error) {
            if (signal.aborted || version !== loadVersion || error?.name === 'AbortError') return;
            privateCard.hidden = false;
            status(privateStatus, error.message || 'The private narrators could not be read.', 'error');
            return;
        }
        privateCard.hidden = false;
        libraryReady = library.ready;
        if (!libraryReady) {
            newRecord.disabled = true;
            $('[data-roster-list]').hidden = $('[data-private-list]').hidden = true;
            privateForm.hidden = !editor.open;
            privateSave.disabled = true;
            status(privateStatus, 'Private narrator tables are not installed yet. Run the database update, then reload this page.');
            return;
        }
        const labels = new Map(library.profiles.map(item => [item.id, item.label || 'Profile ' + item.id]));
        const select = privateForm.elements.profile_id;
        const chosen = select.value;
        select.replaceChildren(h('option', {value: '', text: 'Server Default'}),
            ...library.profiles.map(item => h('option', {value: String(item.id), text: labels.get(item.id)})));
        chooseProfile(chosen);
        newRecord.disabled = false;
        status(privateStatus, '');
        $('[data-private-list]').hidden = library.narrators.length === 0;
        // Only a unique private definition can be addressed by the library write routes.
        const editable = item => typeof item.definition_id === 'string' && /^nd-[0-9a-f]{32}$/.test(item.definition_id) && !item.builtIn && !item.built_in
            && library.narrators.filter(other => other.definition_id === item.definition_id).length === 1;
        const cards = library.narrators.map(narrator => {
            const id = narrator.definition_id;
            const profile = narrator.profile_id === null ? 'Server Default'
                : (labels.get(narrator.profile_id) ?? 'Profile ' + narrator.profile_id + ' (unavailable)');
            const voice = narrator.voice || 'Profile default';
            const edit = h('a', {class: 'button btn-sm', href: recordUrl(id), text: 'Edit', 'aria-label': 'Edit ' + narrator.name});
            edit.addEventListener('click', event => {
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
                event.preventDefault();
                navigate(narrator);
            });
            const retire = h('button', {type: 'button', class: 'btn-sm', text: 'Retire', 'aria-label': 'Retire ' + narrator.name});
            retire.addEventListener('click', async () => {
                if (privateBusy) return;
                if (editingId === id && privateDirty()) {
                    status(recordStatus, 'Save or cancel your edits before retiring this narrator.', 'error');
                    return;
                }
                if (!window.confirm('Retire ' + narrator.name + '? Saves that already use it keep their revision.')) return;
                privateBusy = privateForm.inert = retire.disabled = true;
                try {
                    await privatePost('/' + encodeURIComponent(narrator.definition_id) + '/retire', {expected_revision: narrator.revision_id});
                    if (editingId === id) {
                        history.replaceState(history.state, '', recordUrl());
                        editPrivate(null);
                    }
                    toast('Narrator retired. Saves that already use it keep their revision.');
                    await loadPrivate();
                } catch (error) {
                    if (error?.name === 'AbortError') return;
                    retire.disabled = false;
                    status(privateStatus, error.message || 'The narrator could not be retired.', 'error');
                } finally {
                    privateBusy = privateForm.inert = false;
                }
            });
            const revisions = h('details', {}, h('summary', {}, 'Revision ' + narrator.revision_id, ' ', h('span', {class: 'synth-muted', text: '(' + narrator.revisions + ' total)'})),
                h('small', {class: 'synth-muted', text: id}),
                h('ul', {class: 'nr-private-history synth-muted'}, ...narrator.history.map(item => h('li', {text: item.revision_id + ' · ' + item.name + ' · ' + item.created_at}))));
            const openable = editable(narrator);
            const card = h('article', {'data-id': id, 'data-search': [narrator.name, id, profile, voice].join(' ').toLowerCase()},
                h('h3', {text: narrator.name}),
                h('div', {class: 'nr-divider'}),
                h('div', {class: 'nr-body'},
                    h('div', {class: 'nr-fields'},
                        h('div', {}, h('span', {class: 'synth-muted', text: 'Profile: '}), profile),
                        h('div', {}, h('span', {class: 'synth-muted', text: 'Voice: '}), voice),
                        narrator.scope === 'object' && narrator.object_hint
                            ? h('div', {}, h('span', {class: 'synth-muted', text: 'Object: '}), narrator.object_hint) : null,
                        h('div', {class: 'nr-excerpt synth-muted', text: narrator.personality?.trim() || narrator.style?.trim() || ''})),
                    h('span', {class: 'nr-portrait', 'aria-hidden': 'true', text: Array.from(narrator.name.trim())[0]?.toUpperCase() || '?'})),
                h('div', {class: 'nr-private-actions nr-foot'}, revisions, openable ? [edit, retire] : null));
            if (openable) {
                card.classList.add('nr-openable');
                const controls = '.nr-foot, details, summary, a, button, input, label, select, textarea, [contenteditable]';
                // A press on a control and release outside it can send the click to the card.
                let startedOnControl = false;
                card.addEventListener('pointerdown', event => {
                    if (event.isPrimary) startedOnControl = !!event.target.closest(controls);
                }, true);
                card.addEventListener('click', event => {
                    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                    if (startedOnControl || event.target.closest(controls)) return;
                    if (window.getSelection()?.toString()) return;
                    navigate(narrator);
                });
            }
            return card;
        });
        // Talking objects are listed apart from the narrators and are never offered as a save's narrator.
        privateRows.replaceChildren(...cards.filter((card, index) => library.narrators[index].scope !== 'object'));
        objectRows.replaceChildren(...cards.filter((card, index) => library.narrators[index].scope === 'object'));
        document.querySelectorAll('[data-object-heading]').forEach(node => { node.hidden = objectRows.childElementCount === 0; });
        filterDirectory();
        if (!baseline) {
            const match = requested.length === 1 && library.narrators.find(item => item.definition_id === requested[0] && editable(item));
            if (!requested.length || match) editPrivate(match || null);
            else {
                status(recordStatus, 'This narrator link is invalid or unavailable. Choose a narrator or create one.', 'error');
                recordStatus.scrollIntoView({block: 'center'});
            }
        } else {
            privateForm.hidden = !editor.open;
            const stale = editingId && !library.narrators.some(item => item.definition_id === editingId
                && item.revision_id === editingRevision && editable(item));
            privateSave.disabled = !!stale;
            status(recordStatus, stale ? 'This narrator changed or is unavailable. Your draft is preserved. Reopen a current record or cancel.' : '', stale ? 'error' : 'status');
        }
        // A save's roster changes only in game. "Send to game" offers a newer library revision; the player accepts it there.
        const rosters = library.rosters ?? [];
        const latest = new Map(library.narrators.filter(narrator => narrator.scope !== 'object')
            .map(narrator => [narrator.definition_id, narrator.revision_id]));
        const objectIds = new Set(library.narrators.filter(narrator => narrator.scope === 'object').map(narrator => narrator.definition_id));
        const offers = library.offers ?? {};
        if (discardKey) guestDrafts.delete(discardKey);
        const parked = [...guestDrafts.keys()].filter(key => !rosters.some(row => checkpoint(row) === key));
        status(rosterStatus, parked.length ? 'Guest edits for another checkpoint are held until you return to it.' : '');
        $('[data-discard-parked]').hidden = !parked.length;
        $('[data-discard-parked]').onclick = () => {
            parked.forEach(key => guestDrafts.delete(key));
            status(rosterStatus, '');
            $('[data-discard-parked]').hidden = true;
        };
        $('[data-roster-empty]').hidden = rosters.length !== 0;
        $('[data-roster-list]').hidden = rosters.length === 0;
        $('[data-roster-rows]').replaceChildren(...rosters.map(roster => {
            const key = checkpoint(roster);
            const bound = roster.playthrough_id && Number.isSafeInteger(roster.state_id) && roster.state_id > 0;
            const waiting = bound && offers[roster.state_id];
            const available = roster.applied.filter(item => latest.has(item.definition_id));
            const actions = h('div', {class: 'nr-private-actions'});
            const message = h('p', {class: 'synth-status', role: 'status'});
            const offer = async (id, revision, changeSelection) => {
                const buttons = cell.querySelectorAll(':scope > .nr-private-actions > :is(button, select), .nr-roster button');
                buttons.forEach(button => { button.disabled = true; });
                try {
                    await privatePost('/' + encodeURIComponent(id) + '/offer', {playthrough_id: roster.playthrough_id,
                        state_id: roster.state_id, revision_id: revision, switch: changeSelection});
                    choices.delete(key);
                    toast('Sent. Use /narrator accept or /narrator decline in game.');
                    await loadPrivate();
                } catch (error) {
                    if (error?.name === 'AbortError') return;
                    status(message, (error.message || 'Offer unconfirmed.') + ' Refresh rosters before trying again.', 'error');
                }
            };
            if (bound && available.length && !waiting) {
                const choice = h('select', {'aria-label': 'Narrator for ' + roster.playthrough_id},
                    h('option', {value: '', text: 'Choose narrator'}),
                    ...available.map(item => h('option', {value: item.definition_id, text: item.name + ' (rev ' + item.revision_id + ')'})));
                const requested = choices.get(key) ?? roster.selected;
                choice.value = available.some(item => item.definition_id === requested) ? requested : '';
                const change = h('button', {type: 'button', class: 'btn-sm', text: 'Request Switch'});
                const refreshChoice = () => { change.disabled = !choice.value || choice.value === roster.selected; };
                choice.addEventListener('change', () => { choices.set(key, choice.value); refreshChoice(); });
                refreshChoice();
                change.addEventListener('click', () => offer(choice.value,
                    available.find(item => item.definition_id === choice.value).revision_id, true));
                actions.append(choice, change);
            }
            if (Object.values(offers).some(item => item.playthrough_id === roster.playthrough_id && item !== waiting))
                actions.append(h('span', {class: 'synth-muted', text: 'Another save has a pending offer.'}));
            const items = roster.applied.map(item => {
                const label = item.name + ' (rev ' + item.revision_id + ')' + (item.definition_id === roster.selected ? ', selected' : '')
                    + (objectIds.has(item.definition_id) ? ', talking object' : '');
                const newest = latest.get(item.definition_id);
                if (waiting?.definition_id === item.definition_id) return h('li', {}, label, ' ', h('strong', {
                    text: (waiting.switch ? 'Switch' : 'Revision ' + waiting.revision_id) + ' waiting in game'}));
                if (!bound || waiting || newest === undefined || newest <= item.revision_id) return h('li', {text: label});
                const send = h('button', {type: 'button', class: 'btn-sm', text: 'Send rev ' + newest + ' to game',
                    'aria-label': 'Send revision ' + newest + ' of ' + item.name + ' to ' + roster.playthrough_id});
                send.addEventListener('click', () => offer(item.definition_id, newest, false));
                return h('li', {}, label, ' ', send);
            });
            const cell = h('div', {}, actions, message, items.length === 0 ? h('span', {class: 'synth-muted', text: 'None'}) : h('ul', {class: 'nr-roster'}, ...items));
            if (!bound) status(message, 'Refresh rosters after the game reports a checkpoint.');
            const guests = bound && roster.conversation && guestControls(roster, available);
            if (guests) cell.append(guests);
            return h('section', {class: 'nr-checkpoint'},
                h('div', {class: 'nr-private-actions'}, h('strong', {text: roster.playthrough_id}),
                    h('span', {class: 'synth-muted', text: 'Last played ' + roster.updated_at})), cell);
        }));
    };
    $('[data-refresh-rosters]').addEventListener('click', () => loadPrivate());
    privateCancel.addEventListener('click', () => navigate(null));
    newRecord.addEventListener('click', () => navigate('new'));
    privateForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (privateBusy || privateForm.hidden || privateSave.disabled) return;
        const feedback = editor.open ? saveError : privateStatus;
        status(feedback, '');
        if (!privateForm.elements.name.value.trim()) { status(feedback, 'A narrator needs a name.', 'error'); return; }
        if (privateForm.elements.profile_id.selectedOptions[0]?.disabled) {
            status(feedback, 'Choose an available profile or Server default.', 'error');
            return;
        }
        const body = Object.fromEntries(PRIVATE_FIELDS.map(field => [field, privateForm.elements[field].value]));
        body.profile_id = privateForm.elements.profile_id.value === '' ? null : Number(privateForm.elements.profile_id.value);
        // The scope is chosen once, on Create; only a talking object sends its hint.
        if (!editingId) body.scope = privateForm.elements.scope.value;
        if (privateForm.elements.scope.value === 'object') body.object_hint = privateForm.elements.object_hint.value;
        else body.narrator_actions_enabled = privateForm.elements.narrator_actions_enabled.checked;
        if (editingId) {
            body.definition_id = editingId;
            body.expected_revision = editingRevision;
        }
        privateBusy = privateForm.inert = true;
        try {
            const answer = await privatePost('', body);
            if (signal.aborted) return;
            toast('Saved ' + body.name.trim() + ' as revision ' + answer.revision_id + (privateForm.elements.scope.value === 'object'
                ? '. Bind it to an object in game with /narrator object bind.' : '. Select it in game to apply it.'));
            history.replaceState(history.state, '', recordUrl());
            editPrivate(null);
            await loadPrivate();
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError') return;
            status(feedback, error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, 'error');
        } finally {
            privateBusy = privateForm.inert = false;
            if (!signal.aborted && editor.open && saveError.textContent) saveError.focus();
        }
    });

    // The built-in narrator's card, first in the directory as on CHIM; it opens the shared settings in their own window.
    const builtinEditor = $('[data-builtin-editor]');
    const builtinCard = (settings, profileList) => {
        const profile = profileList.find(item => String(item.id) === String(settings.profile_id ?? ''));
        const name = String(settings.roleplay_name || '').trim() || 'The Narrator';
        const open = h('button', {type: 'button', class: 'nr-card-open', 'aria-label': 'Edit ' + name});
        const card = h('article', {class: 'nr-openable'},
            h('h3', {text: name}),
            h('div', {class: 'nr-divider'}),
            h('div', {class: 'nr-body'},
                h('div', {class: 'nr-fields'},
                    h('div', {}, h('span', {class: 'synth-muted', text: 'Profile: '}), profile ? (profile.name || 'Profile ' + profile.id) : 'Global'),
                    h('div', {}, h('span', {class: 'synth-muted', text: 'Voice: '}), String(settings.voiceid || '').trim() || 'Not set'),
                    h('div', {class: 'nr-excerpt synth-muted', text: 'The lead voice the player hears: when it speaks, who it is and how narration text is handled.'}))),
            h('div', {class: 'nr-chips'}, h('span', {class: 'synth-pill nr-chip-builtin', text: 'Built-In'})),
            open);
        const show = () => { builtinEditor.showModal(); builtinEditor.querySelector('#nr-builtin-title').focus(); };
        card.addEventListener('click', show);
        $('[data-builtin-rows]').replaceChildren(card);
    };
    // Closing keeps the drafts; Save All and Discard stay in the window's bar.
    $('[data-builtin-close]').addEventListener('click', () => builtinEditor.close());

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
        builtinCard(answer.settings, profiles.items ?? []);
        loadActions();
        loadPrivate();
    })();

    return release;
});
