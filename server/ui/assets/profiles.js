/**
 * Profiles (templates/profiles.twig): the profile list beside one profile's editor, over the edit API entity `profile`
 * (/api/v1/edit/profile), with the LLM and TTS connectors for the connector choices and the config schema for setting
 * overrides. Comment chances have a separate save. Save profile sends one PATCH /api/v1/edit/profile/{id}?expected_revision=<revision> with the changed
 * columns ({purpose: SynthUi.api.EDIT}). Metadata is written whole: the keys this page edits are replaced and every other
 * key the profile stores is kept as read. Switches and backup connectors are stored as the classic page stores them
 * ("1" when on, removed when off; a connector id as text, removed when none).
 *
 * NPC defaults: the profile with default_npc "1" is the one new NPCs start with; default_narrator "1" marks the Narrator's.
 * Neither can be deleted (the server refuses it too). Make NPC default and Make Narrator default move a flag with
 * PUT /api/v1/edit/profile/{id}/default, which unflags the previous default in the same step. Secret values in metadata
 * read as "" and are kept by the server when written back. Leaving or switching profiles with unsaved changes asks first.
 *
 * Header tools (R13b, from the classic page): Export downloads the open profile with the connectors it names as the
 * classic JSON file (export_version 1.0 or 1.1; keys are never exported, api_badges stays empty). Import reads such a file:
 * the edit API creates the profile and connectors together. Choose key bindings on the connector pages. Rules edits the
 * npc-profile-rule entity as a ladder in check order (live counts, on/off, Up/Down through /npc-profile-rule/order, a
 * preview of the NPCs a rule catches) with Apply to existing NPCs and its Undo; Metadata JSON replaces the open profile's
 * metadata whole. Starter profiles previews, creates and removes the shipped Followers starter
 * (/api/v1/edit/profile-starters/{preview,create,remove}); a new rule starts above every existing rule.
 */
SynthUi.page('profiles', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const labels = JSON.parse(root.dataset.labels || '{}');
    const listBox = $('[data-pf-list]');
    const editorBox = $('[data-pf-editor]');
    const sideStatus = $('[data-pf-side-status]');
    const newForm = $('[data-pf-new]');

    // The classic editor's switches (metadata keys), its connector roles and the keys its own controls own.
    const SWITCHES = [
        ['Profiles & Memories', [
            ['DYNAMIC_PROFILE_ENABLED', 'Dynamic Profile', 'Let gameplay evolve the profiles of NPCs using this profile.'],
            ['MIDDLE_TERM_MEMORY_ENABLED', 'Recollections', 'Summarizes recent conversations for each NPC. How many summaries an update needs is in Global Settings. An NPC’s own setting overrides this profile.'],
            ['SALUTATION_AFTER_A_WHILE', 'Auto Greeting', 'NPCs greet you when you meet again at least one game day after you last spoke. An NPC’s own setting overrides this profile.'],
        ]],
        ['Diary', [
            ['AUTO_DIARY_ENABLED', 'Auto Diary', 'Allows automatic diaries for NPCs when the player sleeps. NPC settings can override these defaults. Approve each destination separately in NPC Info.'],
            ['AUTO_DIARY_WAIT_ENABLED', 'Auto Diary On Wait', 'Also allows diaries when the player waits, for party members only. Both Auto Diary and this setting must be on for the NPC.'],
            ['AUTO_DIARY_NEARBY_ENABLED', 'Nearby Waits & Sleeps', 'With Auto Diary on, NPCs near the player but not in the party also write after a finished wait or sleep.'],
            ['LATEST_DIARY_CONTEXT_ENABLED', 'Include Latest Diary Entry', 'Add the NPC’s newest diary entry to every reply prompt.'],
        ]],
        ['LLM', [
            ['LLM_RANDOMIZER_ENABLED', 'LLM Randomizer', 'With Model slots, vary the four response slots. With Rotate between modes, use the eligible mode picked for each exchange. Turn this off to use Standard during mode rotation.'],
            ['LLM_FALLBACK_ENABLED', 'LLM Fallback Chain', 'Retry failed, rate-limited or empty replies through the backup connectors in order.'],
        ]],
    ];
    const CONNECTORS = [
        ['Response Connectors', 'In Chat Modes, choose Model slots to use these four connectors. Unassigned Standard falls back to the primary model.', [
            ['llm_primary_id', 'Standard LLM', 'Normal roleplay replies; also native /talk.'],
            ['llm_secondary_id', 'Fast LLM', 'Lower latency for quick reactions.'],
            ['llm_tertiary_id', 'Powerful LLM', 'Deeper or more complex replies.'],
            ['llm_quaternary_id', 'Experimental LLM', 'A wildcard for variety.'],
        ]],
        ['Other Connectors', 'Voice, vision, diaries and structured background tasks.', [
            ['tts_connector_id', 'TTS Connector', 'The voice of spoken replies.', 'tts'],
            ['PROFILE_ITT_ID', 'PipVision', 'Describes images for this NPC. Untargeted images use Global.', 'itt', true, 'Global connector'],
            ['diary_connector_id', 'Diary LLM', 'Writes diary entries.'],
            ['llm_formatter_id', 'Formatter LLM', 'JSON formatting and structured background tasks.'],
        ]],
        ['Backup Connectors', 'Tried in order when LLM Fallback Chain is on. Native /talk tries them only while no line of the turn has been sent.', [
            ['llm_fallback_id', 'Backup LLM 1', 'Tried first when the active connector fails.'],
            ['LLM_FALLBACK_2_ID', 'Backup LLM 2', 'Tried if backup 1 also fails.', 'llm', true],
            ['LLM_FALLBACK_3_ID', 'Backup LLM 3', 'Tried last.', 'llm', true],
        ]],
    ];
    const chances = {
        RPG_COMMENTS_COMPANION_CHANCE: ['Companion Combat', 'Requires combat end comments and companion participation.'],
        RPG_COMMENTS_QUEST_CHANCE: ['Quest Updates', 'Requires quest update comments and an informed NPC.'],
    };
    const chanceKeys = Object.keys(chances);
    const percentage = value => Number.isInteger(value) && value >= 0 && value <= 100;
    const parseChance = raw => /^(0|[1-9][0-9]?|100)$/.test(raw) ? Number(raw) : NaN;
    const frequency = n => {
        if (n === 0) return 'Never';
        if (n <= 3) return 'Very rare';
        if (n <= 15) return 'Rare';
        if (n <= 35) return 'Sometimes';
        if (n <= 70) return 'Often';
        return n < 100 ? 'Very often' : 'Always';
    };
    // Metadata keys with their own controls on this or the classic page; never offered as setting overrides.
    const RESERVED = new Set([...chanceKeys, ...SWITCHES.flatMap(([, rows]) => rows.map(([key]) => key)), 'LLM_FALLBACK_2_ID', 'LLM_FALLBACK_3_ID',
        'RPG_COMMENTS', 'RPG_COMMENTS_CHANCE', 'DYNAMIC_PROFILE_FIELDS', 'TTSFUNCTION', 'ENFORCE_ACTIONS_PROMPT', 'RECHAT_H', 'RECHAT_P', 'RECHAT_ALLOW_ACTIONS',
        'MUSIC_PERFORMER', 'MUSIC_SINGING_VOICE']);

    let profiles = [];
    // Keep the unloaded count separate so local additions and deletions still update the total.
    let unloaded = null;
    let modes = [];
    let itt = [];
    let llm = [];
    let tts = [];
    let definitions = {};
    let globals = {}; // setting key => current global value, the starting value of a new override
    let current = null; // {profile, read(), saved, dirty()}
    const PAGE = 10;
    let page = 0;
    let busy = false;
    // Profile writes can replace the editor, including writes started from the picker.
    const setBusy = locked => {
        busy = locked;
        for (const section of editorBox.querySelectorAll('.pf-section')) section.inert = locked;
    };

    const isNpcDefaults = profile => String(profile.default_npc ?? '') === '1';
    const isNarratorDefault = profile => String(profile.default_narrator ?? '') === '1';
    const metadataOf = profile => (profile.metadata && typeof profile.metadata === 'object' && !Array.isArray(profile.metadata) ? profile.metadata : {});
    const connectorName = (list, id) => {
        const found = list.find(item => String(item.id) === String(id));
        return found ? (found.label || found.model || '#' + found.id) : '';
    };
    const leaveCurrent = () => !current?.dirty() || window.confirm(`Discard the unsaved changes to “${current.profile.label || 'this profile'}”?`);

    const metadataButton = $('[data-pf-metadata]');
    const side = $('.pf-side');
    const narrow = window.matchMedia('(max-width: 760px)');
    const syncPicker = () => { side.open = !current || !narrow.matches; };
    narrow.addEventListener('change', syncPicker, {signal});
    const create = $('[data-pf-create]');
    create.addEventListener('click', () => {
        newForm.hidden = !newForm.hidden;
        create.setAttribute('aria-expanded', String(!newForm.hidden));
        if (!newForm.hidden) newForm.querySelector('input').focus();
    });

    // Slot shortcuts and list cards share the same draft guard.
    const selectProfile = id => {
        if (busy || (current?.profile.id !== id && !leaveCurrent())) return;
        if (current?.profile.id !== id) open(id);
        syncPicker();
        if (narrow.matches) $('[data-pf-summary]').focus();
        else listBox.querySelector('.is-current')?.focus();
    };

    const drawList = () => {
        if (unloaded === null && !profiles.length) return;
        listBox.removeAttribute('aria-busy');
        const term = $('#pf-search').value.trim().toLowerCase();
        const matches = profiles.filter(profile => (profile.label || 'Profile #' + profile.id).toLowerCase().includes(term));
        // CHIM's list pages: Previous and Next move through the matches, keeping the open profile's page on a redraw.
        const pages = Math.max(1, Math.ceil(matches.length / PAGE));
        page = Math.min(page, pages - 1);
        $('[data-pf-prev]').disabled = page === 0;
        $('[data-pf-next]').disabled = page >= pages - 1;
        for (const name of ['export', 'clone', 'delete']) $('[data-pf-' + name + ']').hidden = !current;
        const count = $('[data-pf-count]');
        if (!profiles.length) {
            count.textContent = 'No profiles yet. Choose New to create one or Import to load a file.';
        } else if (unloaded !== 0) {
            const loaded = unloaded === null ? 'Only locally added profiles are shown.'
                : profiles.length + ' of ' + (profiles.length + unloaded) + ' profiles loaded.';
            count.textContent = !term ? loaded : loaded + (matches.length
                ? ' Matches in loaded profiles: ' + matches.length + '.' : ' No matches in loaded profiles.');
        } else {
            count.textContent = matches.length ? matches.length + ' of ' + profiles.length + ' profiles'
                : 'No matching profiles. Clear the search to see all profiles.';
        }
        $('[data-pf-summary]').textContent = current ? 'Profile: ' + (current.profile.label || '#' + current.profile.id)
            : profiles.length ? 'Choose a profile' : 'Profiles';
        $('[data-pf-slots]').replaceChildren(...[1, 2, 3, 4].map(slot => {
            const assigned = profiles.find(profile => Number(profile.slot) === slot);
            const target = assigned ? h('button', {type: 'button', text: assigned.label || '#' + assigned.id}) : h('span', {text: 'Empty'});
            if (assigned) target.addEventListener('click', () => selectProfile(assigned.id));
            return h('div', {}, h('span', {text: 'Slot ' + slot}), target);
        }));
        listBox.replaceChildren(...matches.slice(page * PAGE, page * PAGE + PAGE).map(profile => {
            const button = h('button', {type: 'button', class: 'pf-item' + (current?.profile.id === profile.id ? ' is-current' : '')
                + (current?.profile.id === profile.id && current.dirty() ? ' is-dirty' : ''), 'aria-current': current?.profile.id === profile.id ? 'true' : null},
                h('span', {class: 'pf-item-name', text: profile.label || 'Profile #' + profile.id}),
                isNpcDefaults(profile) ? h('span', {class: 'synth-pill is-ok', text: 'NPC Defaults'}) : '',
                isNarratorDefault(profile) ? h('span', {class: 'synth-pill', text: 'Narrator Default'}) : '',
                profile.slot ? h('span', {class: 'pf-item-meta', text: 'Slot ' + profile.slot}) : '',
                ...[['Standard LLM', llm, profile.llm_primary_id], ['Diary LLM', llm, profile.diary_connector_id],
                    ['TTS Connector', tts, profile.tts_connector_id]].map(([name, list, id]) =>
                    h('span', {class: 'pf-line'}, h('span', {text: name}), h('span', {text: connectorName(list, id) || (id ? 'Missing connector' : '—')}))));
            button.addEventListener('click', () => selectProfile(profile.id));
            return h('li', {}, button);
        }));
    };
    $('[data-pf-search]').addEventListener('submit', event => { event.preventDefault(); page = 0; drawList(); });
    $('#pf-search').addEventListener('input', () => { page = 0; drawList(); });
    $('[data-pf-prev]').addEventListener('click', () => { page = Math.max(0, page - 1); drawList(); });
    $('[data-pf-next]').addEventListener('click', () => { page += 1; drawList(); });
    $('[data-pf-refresh]').addEventListener('click', async () => {
        if (busy) return;
        try { await refreshProfiles(); } catch (error) { if (error?.name !== 'AbortError') toast(error.message, {kind: 'error'}); }
    });
    $('[data-pf-clone]').addEventListener('click', () => {
        if (!busy && current && leaveCurrent()) cloneProfile(current.profile);
    });

    // Replace all choices together only after every list has been verified.
    const loadChoices = async () => {
        const lists = await Promise.all(['llm-connector', 'tts-connector', 'itt-connector', 'chat-mode'].map(entity =>
            api.json(url.edit('/' + entity) + (entity === 'chat-mode' ? '?limit=8&order=position' : '?limit=500&order=id'), {signal})));
        const chat = lists[3].items;
        if (lists.some(list => list.ok !== true || 'error' in list || !Array.isArray(list.items))
            || !chat.some(mode => mode.mode_key === 'standard')
            || !chat.every(mode => typeof mode.name === 'string' && /^[a-z][a-z0-9_]{0,31}$/.test(mode.mode_key))
            || !lists.slice(0, 3).every(list => list.items.every(item => validId(item?.id)))) {
            throw new Error('The profile connectors or chat modes could not be read.');
        }
        [llm, tts, itt, modes] = lists.map(list => list.items);
    };

    const connectorSelect = (id, kind, value) => {
        const list = kind === 'tts' ? tts : kind === 'itt' ? itt : llm;
        const select = h('select', {id}, h('option', {value: '', text: '— None —'}),
            ...list.map(item => h('option', {value: String(item.id), text: item.label || item.model || (kind.toUpperCase() + ' #') + item.id})));
        const text = value === null || value === undefined ? '' : String(value);
        if (text && ![...select.options].some(option => option.value === text)) select.append(h('option', {value: text, text: `#${text} (missing)`}));
        select.value = text;
        return select;
    };

    // A setting override's control by its declared type. read() returns the value to store, or undefined when unset.
    const overrideControl = (definition, value, id) => {
        const type = String(definition.type || 'string');
        if (type === 'boolean') {
            const box = h('input', {type: 'checkbox', id});
            box.checked = value === true || value === 'true' || value === 1 || value === '1';
            return {node: h('label', {class: 'pf-check'}, box, h('span', {text: 'On'})), read: () => box.checked};
        }
        const options = Array.isArray(definition.options) ? definition.options.map(String) : null;
        if (options || type.startsWith('foreign:')) {
            const select = type.startsWith('foreign:') ? connectorSelect(id, 'llm', value) : h('select', {id}, ...options.map(option => h('option', {value: option, text: option})));
            if (!type.startsWith('foreign:')) select.value = value === null || value === undefined ? options[0] : String(value);
            return {node: select, read: () => (type.startsWith('foreign:') ? Number(select.value || 0) : select.value)};
        }
        if (type === 'integer' || type === 'number') {
            const input = h('input', {type: 'number', id, step: type === 'integer' ? '1' : 'any', value: value ?? ''});
            // An empty number is '': Save profile refuses it, so an override is never dropped without Clear.
            return {node: input, read: () => (input.value.trim() === '' ? '' : Number(input.value))};
        }
        const input = type === 'longstring' ? h('textarea', {id, rows: 4}) : h('input', {type: 'text', id});
        input.value = value === null || value === undefined ? '' : String(value);
        return {node: input, read: () => input.value};
    };

    const extended = metadata => Object.keys(metadata ?? {}).some(key => key === 'PROFILE_ITT_ID' || key.startsWith('CHAT_MODE_CONNECTOR_'));
    const profileSchemaRead = () => api.json(url.edit('/profile/_schema'), {signal});

    // Check the live schema before sending references. Older editors reject this extra body field even after a downgrade.
    const referenceGuard = async (metadata, schema) => {
        if (!extended(metadata)) return {};
        const reply = schema ?? await profileSchemaRead().catch(() => null);
        if (reply?.ok !== true || 'error' in reply || reply.profile_references !== '1.1') {
            throw new Error('Update the server and reload before saving chat or PipVision choices.');
        }
        return {_profile_references: '1.1'};
    };

    const patchPath = profile => url.edit('/profile/' + profile.id) + '?expected_revision=' + encodeURIComponent(profile.revision);

    // Recovery must receive a complete versioned row before replacing either draft.
    const versioned = (item, id) => item?.id === id && typeof item.revision === 'string' && /^[a-f0-9]{64}$/.test(item.revision)
        && Object.hasOwn(item, 'metadata') && Object.hasOwn(item, 'label')
        && (item.label === null || typeof item.label === 'string');
    const readProfile = async id => {
        const answer = await api.json(url.edit('/profile/' + id), {signal});
        if (answer.ok !== true || Object.keys(answer).length !== 2 || !versioned(answer.item, id)
            || (answer.item.metadata !== null && (typeof answer.item.metadata !== 'object'
                || (Array.isArray(answer.item.metadata) && answer.item.metadata.length)))) {
            throw new Error('Could not reload the profile.');
        }
        return answer.item;
    };

    // Keep the original draft and revision until a confirmed reload succeeds.
    const reloadButton = line => {
        const button = h('button', {type: 'button', hidden: true, text: 'Discard Draft And Reload'});
        button.addEventListener('click', async () => {
            if (busy || !window.confirm('Discard this draft and load the stored profile?')) return;
            const id = current.profile.id;
            setBusy(true);
            button.disabled = true;
            metaText.readOnly = metaClose.disabled = true;
            try {
                const fresh = await readProfile(id);
                profiles = profiles.map(item => item.id === id ? fresh : item);
                if (metaDialog.open) metaDialog.close();
                current = null;
                open(id);
            } catch (error) {
                if (error?.name !== 'AbortError') status(line, error.message || 'Could not reload the profile.', 'error');
            } finally {
                setBusy(false);
                button.disabled = metaText.readOnly = metaClose.disabled = false;
            }
        });
        return button;
    };
    // Keep the editor and raw inputs intact. Only the connector controls need rebuilding.
    const referenceMessage = async error => {
        try {
            if (current) await current.refreshChoices();
            else await loadChoices();
            return error.message + ' Choices refreshed. Clear or replace missing selections.';
        } catch {
            return error.message + ' Could not refresh choices. Your draft is still here.';
        }
    };
    const conflict = 'This profile changed elsewhere. Your draft is still here. Copy any changes you want to keep before reloading.';

    // Retain the raw chance inputs across a separate profile save, including unfinished numbers.
    const open = (id, draft = {}) => {
        const profile = profiles.find(item => item.id === id);
        $('#pf-search').value = '';
        if (!profile) { current = null; editorBox.replaceChildren(); drawList(); return; }
        const metadata = metadataOf(profile);
        const fields = {}; // column => () => value
        const metaFields = {}; // metadata key => () => value or undefined (removed)

        const npcDefaults = isNpcDefaults(profile);
        const protectedProfile = npcDefaults || isNarratorDefault(profile);
        const saveProfile = h('button', {type: 'button', class: 'btn-save', text: 'Save Profile', disabled: true});
        const testButton = h('button', {type: 'button', text: 'Test', title: 'Test the saved model slots, background connectors and voice'});
        testButton.addEventListener('click', () => testProfile(profile));
        const remove = h('button', {type: 'button', 'data-pf-delete': true, class: 'danger', text: 'Delete', disabled: protectedProfile || profiles.length <= 1,
            title: protectedProfile ? 'A default profile cannot be deleted. Make another profile the default first.' : ''});
        const line = h('p', {class: 'synth-status', role: 'status'});
        const reload = reloadButton(line);
        const makeDefault = (role, text) => {
            const button = h('button', {type: 'button', class: 'btn-sm', text});
            button.addEventListener('click', async () => {
                if (busy) return;
                if (current?.dirty()) { status(line, 'Save or undo your changes first.', 'error'); return; }
                const column = role === 'npc' ? 'default_npc' : 'default_narrator';
                setBusy(true);
                status(line, 'Saving…');
                let answer;
                try {
                    answer = await api.json(url.edit('/profile/' + id + '/default'), {method: 'PUT', body: {role}, purpose: api.EDIT, signal});
                } catch (error) {
                    if (error?.name === 'AbortError') return;
                    setBusy(false);
                    status(line, error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, 'error');
                    return;
                }

                // The move also revised each previous default. Keep editing locked until every row matches its revision.
                const previous = profiles.filter(item => item.id !== id && String(item[column]) === '1');
                const refresh = async () => {
                    status(line, 'Refreshing profiles…');
                    const rows = new Map();
                    try {
                        rows.set(id, answer.item?.id === id && answer.item.revision ? answer.item : await readProfile(id));
                        for (const item of previous) rows.set(item.id, await readProfile(item.id));
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        status(line, 'Default saved. Could not refresh profiles. Retry or reload the page.', 'error');
                        const retry = h('button', {type: 'button', text: 'Retry refresh'});
                        retry.addEventListener('click', () => { retry.remove(); refresh(); });
                        line.after(retry);
                        return;
                    }
                    profiles = profiles.map(item => rows.get(item.id) ?? item);
                    setBusy(false);
                    current = null;
                    open(id);
                    toast(role === 'npc' ? 'New NPCs now start with this profile.' : 'The Narrator now uses this profile by default.');
                };
                await refresh();
            });
            return button;
        };

        const label = h('input', {type: 'text', id: 'pf-label', maxlength: 200, value: profile.label ?? ''});
        fields.label = () => label.value.trim();
        const taken = new Map(profiles.filter(item => item.id !== id && item.slot).map(item => [Number(item.slot), item.label || '#' + item.id]));
        const slot = h('select', {id: 'pf-slot'}, h('option', {value: '', text: '—'}),
            ...[1, 2, 3, 4].map(n => h('option', {value: String(n), disabled: taken.has(n), text: taken.has(n) ? `${n} (${taken.get(n)})` : String(n)})));
        slot.value = profile.slot ? String(profile.slot) : '';
        fields.slot = () => (slot.value === '' ? null : Number(slot.value));
        const prompt = h('textarea', {id: 'pf-prompt', rows: 4});
        prompt.value = profile.prompt ?? '';
        fields.prompt = () => (prompt.value.trim() === '' ? null : prompt.value);

        const core = h('section', {class: 'pf-section'}, h('h3', {text: 'Profile Core'}),
            h('p', {class: 'st-help', text: 'ⓘ Core identity and runtime options for this profile.'}),
            h('div', {class: 'pf-core'},
                h('div', {}, h('label', {for: 'pf-label', text: 'Name'}), label, h('p', {class: 'st-help', text: 'Shown when you assign the profile.'})),
                h('div', {}, h('label', {for: 'pf-slot', text: 'Slot'}), slot),
                h('div', {class: 'pf-defaults'},
                    npcDefaults ? h('span', {class: 'synth-pill is-ok', text: 'NPC Defaults'}) : makeDefault('npc', 'Make NPC Default'),
                    isNarratorDefault(profile) ? h('span', {class: 'synth-pill', text: 'Narrator Default'}) : makeDefault('narrator', 'Make Narrator Default'))),
            h('label', {for: 'pf-prompt', text: 'Profile Prompt'}), prompt,
            h('p', {class: 'st-help', text: 'Optional instructions added to every request of the NPCs using this profile.'}));

        const switches = h('section', {class: 'pf-section'}, h('h3', {text: 'Switches'}),
            ...SWITCHES.map(([title, rows]) => h('fieldset', {}, h('legend', {text: title}), h('div', {class: 'pf-grid'}, ...rows.map(([key, name, help]) => {
                // Global Settings holds a default for these; the profile follows it until it chooses for itself.
                if (['AUTO_DIARY_ENABLED', 'AUTO_DIARY_WAIT_ENABLED', 'AUTO_DIARY_NEARBY_ENABLED', 'MIDDLE_TERM_MEMORY_ENABLED'].includes(key)) {
                    const pick = h('select', {id: 'pf-meta-' + key}, h('option', {value: '', text: 'Follow Global Settings'}),
                        h('option', {value: '1', text: 'On'}), h('option', {value: '0', text: 'Off'}));
                    const initial = [undefined, null].includes(metadata[key]) ? '' : [true, 1, '1'].includes(metadata[key]) ? '1' : '0';
                    pick.value = initial;
                    // Keep an untouched value as it was stored when another metadata field changes.
                    metaFields[key] = () => pick.value === initial ? metadata[key] : (pick.value || undefined);
                    return h('div', {}, h('label', {for: pick.id, text: name}), pick, h('p', {class: 'st-help', text: help}));
                }
                const box = h('input', {type: 'checkbox', id: 'pf-meta-' + key});
                box.checked = ![undefined, null, '', false, 0, '0'].includes(metadata[key]);
                metaFields[key] = () => (box.checked ? '1' : undefined);
                return h('label', {class: 'pf-check', for: box.id}, box, h('span', {text: name}), h('span', {class: 'st-help', text: help}));
            })))));
        const musicPerformer = h('select', {id: 'pf-meta-MUSIC_PERFORMER'},
            h('option', {value: '', text: 'Inherit'}),
            h('option', {value: 'auto', text: 'Follow Only musicians sing'}),
            h('option', {value: 'allow', text: 'Always'}),
            h('option', {value: 'deny', text: 'Never'}));
        musicPerformer.value = ['auto', 'allow', 'deny'].includes(metadata.MUSIC_PERFORMER) ? metadata.MUSIC_PERFORMER : '';
        metaFields.MUSIC_PERFORMER = () => (musicPerformer.value === '' ? undefined : musicPerformer.value);
        const musicSection = h('section', {class: 'pf-section', 'data-pf-music': ''}, h('h3', {text: 'Music & Singing'}),
            h('div', {class: 'pf-grid'}, h('div', {}, h('label', {for: musicPerformer.id, text: 'Musician Capability'}), musicPerformer,
                h('p', {class: 'st-help', text: 'Override musician eligibility for NPCs using this profile. Individual NPC settings can override this choice.'}))));

        const connectorSection = values => {
            const chat = modes.map(mode => {
                const assigned = connectorName(llm, mode.connector_id);
                const fallback = mode.mode_key === 'standard' ? 'Profile primary' : 'Standard';
                return ['CHAT_MODE_CONNECTOR_' + mode.mode_key, mode.name, 'Used by NPCs in this chat mode.',
                    'llm', true, 'Chat mode default (' + (assigned || fallback) + ')'];
            });
            // A removed mode must remain clearable until its draft assignment is discarded.
            for (const key of Object.keys({...metadata, ...values.metadata})) {
                if (key.startsWith('CHAT_MODE_CONNECTOR_') && !chat.some(row => row[0] === key)) {
                    chat.push([key, key.slice('CHAT_MODE_CONNECTOR_'.length) + ' (missing)', 'Clear this removed mode before saving.', 'llm', true]);
                }
            }
            const groups = [['Chat', 'Override the model for each named chat mode. Rotate uses these choices too.', chat], ...CONNECTORS];
            return h('section', {class: 'pf-section'}, h('h3', {text: 'Connector Selection'}),
                h('p', {class: 'st-help', text: 'ⓘ Choose connector assignments for each role. Saved with Save Profile.'}),
                h('div', {class: 'pf-groups'},
                    ...groups.map(([title, note, rows]) => h('fieldset', {}, h('legend', {text: title}), h('p', {class: 'st-help', text: note}),
                        h('div', {class: 'pf-grid'}, ...rows.map(([key, name, help, kind = 'llm', inMetadata = false, empty]) => {
                            const select = connectorSelect('pf-connector-' + key, kind, inMetadata ? values.metadata[key] : values[key]);
                            if (empty) select.options[0].textContent = empty;
                            if (inMetadata) metaFields[key] = () => (select.value === '' ? undefined : select.value);
                            else fields[key] = () => (select.value === '' ? null : Number(select.value));
                            return h('div', {}, h('label', {for: select.id, text: name}), select, h('p', {class: 'st-help', text: help}));
                        }))))));
        };
        let connectors = connectorSection({...profile, metadata});
        const refreshChoices = async () => {
            await loadChoices();
            const values = read();
            for (const key of Object.keys(metaFields)) {
                if (key.startsWith('CHAT_MODE_CONNECTOR_')) delete metaFields[key];
            }
            const next = connectorSection(values);
            connectors.replaceWith(next);
            connectors = next;
        };

        // Setting overrides: the declared general settings this profile replaces (Global → Profile → NPC).
        const overridable = Object.values(definitions).filter(definition => !definition.global_only && !definition.readonly && !RESERVED.has(definition.key));
        const overrideList = h('div', {});
        const overrideRows = new Map(); // key => {read, node}
        const addOverride = (key, value) => {
            const definition = definitions[key];
            const id = 'pf-override-' + key.replace(/[^A-Za-z0-9_-]/g, '-');
            const ignored = definition.global_only;
            const control = overrideControl(definition, value, id);
            const clear = h('button', {type: 'button', class: 'btn-sm', text: 'Clear'});
            const node = h('div', {class: 'pf-override'},
                h('div', {}, h('label', {for: id, text: labels[key] || key}), control.node),
                clear,
                h('p', {class: 'st-help', text: ignored ? 'Global only: this stored override is not applied. Clear it.'
                    : (definition.description || '').replace(/<[^>]*>/g, ' ')}));
            clear.addEventListener('click', () => { overrideRows.delete(key); node.remove(); drawPicker(); changed(); });
            overrideRows.set(key, {read: control.read, node});
            overrideList.append(node);
        };
        const picker = h('select', {'aria-label': 'Setting to override'});
        const drawPicker = () => {
            picker.replaceChildren(h('option', {value: '', text: 'Add an override…'}),
                ...overridable.filter(definition => !overrideRows.has(definition.key))
                    .sort((a, b) => (labels[a.key] || a.key).localeCompare(labels[b.key] || b.key))
                    .map(definition => h('option', {value: definition.key, text: labels[definition.key] || definition.key})));
        };
        // Only declared settings are listed (the schema leaves out secrets); every other stored key is kept as read.
        for (const [key, value] of Object.entries(metadata)) {
            if (!RESERVED.has(key) && definitions[key]) addOverride(key, value);
        }
        drawPicker();
        picker.addEventListener('change', () => {
            const key = picker.value;
            if (!key) return;
            addOverride(key, globals[key] ?? definitions[key].default ?? null);
            drawPicker();
            changed();
            overrideRows.get(key)?.node.querySelector('input, select, textarea')?.focus();
        });
        const overrides = h('section', {class: 'pf-section'}, h('h3', {text: 'Differences From Global'}),
            h('p', {class: 'st-help', text: 'Global → Profile → NPC. An override here replaces the global value for NPCs using this profile, unless the NPC sets its own. Clear inherits the global value again.'}),
            overrideList, h('div', {class: 'pf-add'}, picker));

        const read = () => {
            const columns = Object.fromEntries(Object.entries(fields).map(([key, get]) => [key, get()]));
            const meta = {...metadata};
            for (const [key, get] of Object.entries(metaFields)) { const value = get(); if (value === undefined) delete meta[key]; else meta[key] = value; }
            for (const key of Object.keys(meta)) if (!RESERVED.has(key) && definitions[key] && !overrideRows.has(key)) delete meta[key];
            for (const [key, row] of overrideRows) { const value = row.read(); if (value === undefined) delete meta[key]; else meta[key] = value; }
            return {...columns, metadata: meta};
        };
        const saved = read();
        const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
        const changes = () => {
            const now = read();
            return Object.fromEntries(Object.keys(now).filter(key => !same(now[key], saved[key])).map(key => [key, now[key]]));
        };
        const chanceSave = h('button', {type: 'button', class: 'btn-save', text: 'Save Chances'});
        const chanceStatus = h('p', {class: 'synth-status', role: 'status'});
        const chanceRows = chanceKeys.map(key => {
            const [name, help] = chances[key];
            const present = Object.hasOwn(metadata, key);
            const stored = present ? metadata[key] : undefined;
            const valid = percentage(stored);
            const limits = {min: 0, max: 100, step: 1};
            const input = h('input', {id: 'pf-' + key, type: 'text', inputmode: 'numeric', 'aria-label': name + ' percent'});
            const range = h('input', {...limits, type: 'range', 'aria-label': name});
            const word = h('span', {class: 'pf-frequency'});
            const clear = h('button', {type: 'button', text: 'Inherit', 'aria-label': 'Inherit ' + name});
            const reset = h('button', {type: 'button', text: 'Undo', 'aria-label': 'Undo ' + name});
            const row = h('div', {class: 'pf-chance'}, h('label', {for: input.id, text: name}),
                h('span', {class: 'st-help', text: help}),
                h('div', {class: 'pf-chance-controls'}, h('div', {class: 'pf-percent'}, range, input, '%', word,
                    h('div', {class: 'pf-ticks'}, [0, 5, 25, 50, 100].map(n => {
                        const tick = h('button', {type: 'button', text: frequency(n), title: name + ' · ' + n + '%',
                            'aria-label': name + ' · ' + frequency(n) + ' · ' + n + '%'});
                        tick.onclick = () => edit(String(n));
                        return tick;
                    }))), h('span', {class: 'pf-chance-actions'}, clear, reset)));
            // Missing means inherited. Only the Inherit button can clear a stored override.
            const paint = () => {
                const inherited = draft[key] === null || (!Object.hasOwn(draft, key) && !present);
                const value = parseChance(input.value);
                input.setAttribute('aria-invalid', String(!inherited && !percentage(value)));
                word.textContent = inherited ? 'Inherited' : percentage(value) ? frequency(value)
                    : present && !valid && !Object.hasOwn(draft, key) ? 'Invalid stored value' : 'Enter a whole number from 0 to 100.';
                range.value = percentage(value) ? value : 0;
                range.style.opacity = percentage(value) ? '' : '0.45';
                range.setAttribute('aria-valuetext', percentage(value) ? value + '%' : word.textContent);
                clear.disabled = inherited;
                reset.disabled = !Object.hasOwn(draft, key);
                row.classList.toggle('is-dirty', !reset.disabled);
            };
            const edit = raw => {
                if (raw !== undefined) input.value = raw ?? '';
                if (raw === null ? !present : valid && parseChance(input.value) === stored) delete draft[key];
                else draft[key] = raw === null ? null : input.value;
                paint();
                changed();
            };
            input.oninput = () => edit();
            range.oninput = () => edit(range.value);
            clear.onclick = () => edit(null);
            reset.onclick = () => {
                delete draft[key];
                input.value = valid ? stored : '';
                paint();
                changed();
            };
            input.value = Object.hasOwn(draft, key) ? draft[key] ?? '' : valid ? stored : '';
            paint();
            return row;
        });
        const chanceSection = h('section', {class: 'pf-section'}, h('h3', {text: 'Comment Chances'}),
            h('p', {class: 'st-help', text: '0% turns that event off. Inherit removes the profile override. These settings leave the event list and shared chance unchanged. Clones and imports keep saved chances. Missing values inherit.'}),
            chanceRows, chanceStatus, chanceSave);
        const hasDraft = () => Object.keys(draft).length > 0;
        current = {profile, refreshChoices, dirty: () => hasDraft() || Object.keys(changes()).length > 0 || !reload.hidden};
        const changed = () => {
            const other = Object.keys(changes()).length > 0;
            const invalid = Object.values(draft).some(raw => raw !== null && !percentage(parseChance(raw)));
            saveProfile.disabled = busy || !reload.hidden || !other;
            chanceSave.disabled = busy || !reload.hidden || !hasDraft() || other || invalid || !versioned(profile, id);
            if (!busy && reload.hidden) {
                const hint = hasDraft() && other ? 'Save Profile first. Your chance edits will stay here.' : '';
                status(chanceStatus, versioned(profile, id) ? hint : 'Reload the page to get the profile revision before saving chances.');
            }
            listBox.querySelector('.pf-item.is-current')?.classList.toggle('is-dirty', current.dirty());
        };

        const head = h('div', {class: 'pf-editor-head'},
            h('div', {}, h('small', {text: 'Editing Profile #' + id}), h('h2', {text: profile.label || 'Profile #' + profile.id})),
            line, saveProfile, reload);
        $('[data-pf-delete]').replaceWith(remove);
        metadataButton.hidden = false;
        const assigned = h('a', {href: url.ui('/configuration', {tab: 'npc', profile: id}),
            target: '_blank', rel: 'noopener', text: 'View Assigned NPCs (New Tab)'});
        const actions = h('div', {class: 'pf-actions'}, metadataButton, testButton, assigned);
        editorBox.replaceChildren(head, actions, core, connectors, switches, musicSection, chanceSection, overrides);
        syncPicker();
        editorBox.oninput = changed;
        editorBox.onchange = changed;
        drawList();
        changed();

        // A lost response can mean the write committed. Require an explicit reload before another save.
        const accept = (answer, remaining) => {
            const item = answer?.item;
            if (answer?.ok !== true || Object.keys(answer).length !== 2 || !versioned(item, id) || item.revision === profile.revision) {
                throw Object.assign(new Error(), {unknown: true});
            }
            profiles = profiles.map(row => row.id === id ? item : row);
            setBusy(false);
            current = null;
            open(id, remaining);
        };
        const failed = async error => {
            if (error?.name === 'AbortError') return;
            const reference = error.status === 409 && error.code === 'reference';
            const reason = reference ? await referenceMessage(error) : error.message;
            setBusy(false);
            const stale = error.code === 'stale_revision';
            if (stale || error.unknown) reload.hidden = false;
            changed();
            const message = stale ? conflict : error.unknown
                ? 'Save unconfirmed. Copy your drafts before reloading to check the stored profile.' : reason;
            status(line, message, 'error');
            status(chanceStatus, message, 'error');
        };
        chanceSave.onclick = async () => {
            changed();
            if (chanceSave.disabled) return;
            const comment_chances = Object.fromEntries(Object.entries(draft)
                .map(([key, raw]) => [key, raw === null ? {clear: true} : parseChance(raw)]));
            setBusy(true);
            changed();
            status(chanceStatus, 'Saving chances…');
            try {
                const {status: code, response, data: answer} = await api.send(patchPath(profile), {
                    method: 'PATCH', body: {comment_chances}, purpose: api.EDIT, signal,
                });
                if (code >= 400 && code < 500 && !response.redirected && answer?.ok === false
                    && typeof answer.error === 'string' && answer.error && !('item' in answer)) {
                    throw Object.assign(new Error(answer.error), {status: code, code: answer.code});
                }
                // Only the exact Profile PATCH receipt confirms a write. An empty PHP map may arrive as [].
                const item = answer?.item;
                const values = item?.metadata;
                if (code !== 200 || response.redirected !== false || answer?.ok !== true || Object.keys(answer).length !== 2
                    || !Object.hasOwn(answer, 'ok') || !Object.hasOwn(answer, 'item') || typeof item?.revision !== 'string'
                    || !values || typeof values !== 'object' || (Array.isArray(values) && values.length)
                    || Object.entries(comment_chances).some(([key, value]) => value.clear
                        ? Object.hasOwn(values, key) : !Object.hasOwn(values, key) || values[key] !== value)) {
                    throw Object.assign(new Error(), {unknown: true});
                }
                accept(answer);
                toast('Comment chances saved.');
            } catch (error) { await failed(error); }
        };

        saveProfile.addEventListener('click', async () => {
            const body = changes();
            if (busy || !reload.hidden || !Object.keys(body).length) return;
            if (body.label === '') { status(line, 'A profile needs a name.', 'error'); label.focus(); return; }
            const empty = [...overrideRows].find(([key, row]) => row.read() === '' && ['integer', 'number'].includes(definitions[key]?.type));
            if (empty) {
                status(line, `Enter a value for “${labels[empty[0]] || empty[0]}”, or Clear that override.`, 'error');
                empty[1].node.querySelector('input')?.focus();
                return;
            }
            setBusy(true);
            changed();
            status(line, 'Saving…');
            try {
                if ('slot' in body && body.slot !== null) {
                    // The slot must still be free: another tab may have taken it since the list was read.
                    const check = await api.json(url.edit('/profile') + '?limit=10&filter[slot]=' + body.slot, {signal});
                    if ((check.items || []).some(item => item.id !== id)) throw Object.assign(new Error(`Slot ${body.slot} is already assigned to another profile.`), {unknown: false});
                }
                Object.assign(body, await referenceGuard(body.metadata));
                const answer = await api.json(patchPath(profile), {method: 'PATCH', body, purpose: api.EDIT, signal});
                accept(answer, draft);
                toast(hasDraft() ? 'Profile saved. Save Chances separately.' : 'Profile saved. NPCs using it pick up the change from their next request.');
            } catch (error) { await failed(error); }
        });
        remove.addEventListener('click', async () => {
            if (busy || signal.aborted || current?.profile !== profile || !remove.isConnected
                || protectedProfile || profiles.length <= 1 || remove.disabled || metaDialog.open) return;
            if (current.dirty()) return status(line, 'Save or undo your changes before deleting this profile.', 'error');
            if (!reload.hidden || !validId(id) || profiles.filter(item => item.id === id).length !== 1
                || typeof profile.revision !== 'string' || !/^[a-f0-9]{64}$/.test(profile.revision)) {
                return status(line, 'Reload the page to check this profile before deleting it.', 'error');
            }
            if (!window.confirm(`Delete profile #${id} “${profile.label || 'Unnamed'}”? This cannot be undone.`)) return;

            setBusy(true);
            remove.disabled = true;
            status(line, 'Deleting…');
            // Older servers reject this query. Never fall back to an unconditional delete.
            const reply = await api.send(patchPath(profile), {method: 'DELETE', purpose: api.EDIT, signal}).catch(() => null);
            if (signal.aborted || current?.profile !== profile || !remove.isConnected) return;
            setBusy(false);
            const {status: code, data, response} = reply || {};
            const restoreFocus = document.activeElement === document.body || document.activeElement === remove;
            if (!response?.redirected && code === 200 && data?.ok === true && data.deleted === true
                && Object.keys(data).length === 2 && !current.dirty()) {
                profiles = profiles.filter(item => item.id !== id);
                current = null;
                open((profiles.find(isNpcDefaults) || profiles[0])?.id);
                if (restoreFocus) (narrow.matches ? $('[data-pf-summary]') : listBox.querySelector('.is-current'))?.focus();
                toast('Profile deleted.');
                return;
            }

            let message = 'Deletion was not confirmed. Reload the page to check whether the profile still exists.';
            if (!response?.redirected && data?.ok === false) {
                if (code === 409 && data.code === 'reference') {
                    message = 'This profile is in use. Check NPC assignments, profile rules and Narrator settings. Reassign it before deleting.';
                    remove.disabled = false;
                } else if (code === 409 && data.code === 'default_profile') {
                    message = 'This profile is now a default. Reload the page and move its default roles first.';
                } else if (code === 409 && data.code === 'stale_revision') {
                    message = 'This profile changed or was removed. Reload the page to review the current profiles.';
                } else if (code === 400 && data.code === 'invalid_revision') {
                    message = 'The server rejected this profile revision. Reload the page before deleting.';
                } else if (code === 400 && data.code === 'unknown_parameter') {
                    message = 'Update the server and reload the page before deleting profiles.';
                }
            }
            status(line, message, 'error');
            if (restoreFocus) {
                line.tabIndex = -1;
                (remove.disabled ? line : remove).focus();
            }
        });
    };

    // ---- Export and import (the classic JSON file)
    const download = (name, text) => {
        const link = h('a', {href: URL.createObjectURL(new Blob([text], {type: 'application/json'})), download: name});
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };
    const copyRequest = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
    const validId = id => Number.isSafeInteger(id) && id > 0 && id <= 2147483647;
    // PostgreSQL can reorder JSON object keys. Keep array order and scalar types significant.
    const same = (a, b) => a === b || (a !== null && b !== null && typeof a === 'object' && typeof b === 'object'
        && Array.isArray(a) === Array.isArray(b) && Object.keys(a).length === Object.keys(b).length
        && Object.keys(a).every(key => Object.hasOwn(b, key) && same(a[key], b[key])));

    const LLM_REFS = ['llm_primary_id', 'llm_secondary_id', 'llm_tertiary_id', 'llm_quaternary_id', 'llm_formatter_id', 'llm_fallback_id', 'diary_connector_id'];
    const llmMetadataKeys = metadata => ['LLM_FALLBACK_2_ID', 'LLM_FALLBACK_3_ID',
        ...Object.keys(metadata ?? {}).filter(key => key.startsWith('CHAT_MODE_CONNECTOR_'))];
    $('[data-pf-export]').addEventListener('click', () => {
        const profile = current?.profile;
        if (!profile) { toast('Choose a profile first.', {kind: 'error'}); return; }
        if (current.dirty()) toast('Unsaved changes are not in the file. Save first to include them.');
        const metadata = metadataOf(profile);
        const ids = new Set([...LLM_REFS.map(column => profile[column]), ...llmMetadataKeys(metadata).map(key => metadata[key])]
            .filter(id => id !== null && id !== undefined && id !== '' && Number(id) > 0).map(String));
        const file = {export_version: extended(metadata) ? '1.1' : '1.0', export_date: new Date().toISOString(), profile: {...profile},
            llm_connectors: llm.filter(item => ids.has(String(item.id))),
            tts_connector: tts.find(item => String(item.id) === String(profile.tts_connector_id ?? '')) ?? null, api_badges: []};
        if (metadata.PROFILE_ITT_ID) file.itt_connector = itt.find(item => String(item.id) === String(metadata.PROFILE_ITT_ID));
        if (ids.size !== file.llm_connectors.length || (metadata.PROFILE_ITT_ID && !file.itt_connector)
            || (profile.tts_connector_id && !file.tts_connector)) {
            toast('A referenced connector is missing from the list. Reload before exporting.', {kind: 'error'});
            return;
        }
        delete file.profile.revision;
        download(String(profile.label || 'profile').toLowerCase().replace(/[^a-z0-9_-]+/g, '_') + '_export.json', JSON.stringify(file, null, 2));
    });

    // A record from a file as the entity takes it on create: writable columns only, values in the column's type.
    const creatable = (fields, row, skip = [], reviver) => {
        const values = {};
        for (const field of fields) {
            if (!field.writable_on_create || field.generated || field.server_set || field.write_only || skip.includes(field.name) || !(field.name in row)) continue;
            let value = row[field.name];
            const type = [].concat(field.type)[0];
            if (value === '' || value === null || value === undefined) { if (field.nullable) values[field.name] = null; continue; }
            if (field.db_type === 'json' && typeof value === 'string') { try { value = JSON.parse(value, reviver); } catch { throw new Error('invalid JSON in ' + field.name); } }
            else if (type === 'integer' && typeof value !== 'number') value = {t: 1, f: 0, true: 1, false: 0}[String(value).toLowerCase()] ?? Number(value);
            else if (type === 'number' && typeof value === 'string') value = field.db_type === 'decimal' ? value : Number(value);
            else if (type === 'boolean' && typeof value !== 'boolean') value = ['1', 't', 'true', 'yes', 'on'].includes(String(value).toLowerCase());
            values[field.name] = value;
        }
        return values;
    };
    const importFile = $('[data-pf-import-file]');
    $('[data-pf-import]').addEventListener('click', () => { if (!busy && leaveCurrent()) importFile.click(); });
    importFile.addEventListener('change', async () => {
        const file = importFile.files[0];
        importFile.value = '';
        if (!file || busy) return;
        setBusy(true);
        status(sideStatus, 'Importing ' + file.name + '…');
        let created;
        let submitted = false;
        try {
            if (file.size > 1048576) throw new Error('the file is larger than 1 MB');
            // Parsing can round a decimal or exponent to an integer. Track its immediate owner
            // so only the profile's own metadata counts, including when stored as JSON text.
            const chanceErrors = new WeakMap();
            function checkChance(key, value, context) {
                if (chanceKeys.includes(key) && typeof value === 'number') {
                    if (!context?.source) chanceErrors.set(this, 'Update your browser to verify comment chances.');
                    else if (!/^-?\d+$/.test(context.source)) chanceErrors.set(this, 'Use whole numbers from 0 to 100 for comment chances.');
                }
                return value;
            }
            let data;
            try { data = JSON.parse(await file.text(), checkChance); } catch { throw new Error('the file is not JSON'); }
            if (!['1.0', '1.1'].includes(data?.export_version) || !data.profile || typeof data.profile !== 'object' || Array.isArray(data.profile)) throw new Error('this is not a profile export (export_version 1.0 or 1.1)');
            const [llmSchema, ttsSchema, ittSchema, schema] = await Promise.all([
                ...['llm-connector', 'tts-connector', 'itt-connector'].map(entity =>
                    api.json(url.edit('/' + entity + '/_schema'), {signal}).then(answer => answer.entity.fields)),
                profileSchemaRead(),
            ]);
            const profileSchema = schema.entity.fields;
            // Reject incomplete schema projections before creating any connector or profile.
            const transfer = (fields, row, skip, reviver) => {
                const values = creatable(fields, row, skip, reviver);
                if (Object.keys(row).some(key => !['id', 'revision', ...skip].includes(key) && !Object.hasOwn(values, key))) {
                    throw new Error('the server cannot copy all fields in this file.');
                }
                return values;
            };
            // Check the file's references before generic form conversion can turn true or [1] into ID 1.
            const sourceId = value => {
                const id = typeof value === 'string' ? Number(value) : value;
                if (!validId(id) || (value !== id && value !== String(id))) throw new Error('invalid connector ID');
                return id;
            };
            const connector = (fields, row) => ({
                source_id: sourceId(row?.id),
                values: transfer(fields, row, ['api_key_id', 'local_api_key_id']),
            });
            for (const key of [...LLM_REFS, 'tts_connector_id']) {
                if (!Object.hasOwn(data.profile, key)) continue;
                const value = data.profile[key];
                data.profile[key] = [null, '', 0, '0'].includes(value) ? null : sourceId(value);
            }
            if (!Array.isArray(data.llm_connectors ?? [])) throw new Error('invalid connector list');
            const llms = (data.llm_connectors ?? []).map(row => connector(llmSchema, row));
            const vision = data.itt_connector == null ? null : connector(ittSchema, data.itt_connector);
            const voice = data.tts_connector == null ? null : connector(ttsSchema, data.tts_connector);
            const values = transfer(profileSchema, data.profile, ['slot', 'default_npc', 'default_narrator'], checkChance);
            if (chanceErrors.has(values.metadata)) throw new Error(chanceErrors.get(values.metadata));
            const sources = new Set([...LLM_REFS.map(key => values[key]), ...llmMetadataKeys(values.metadata).map(key => values.metadata?.[key])]
                .filter(id => ![undefined, null, '', 0, '0'].includes(id)).map(id => String(sourceId(id))));
            if (sources.size !== llms.length || llms.some(row => !sources.delete(String(row.source_id)))
                || (values.metadata?.PROFILE_ITT_ID == null ? null : sourceId(values.metadata.PROFILE_ITT_ID)) !== (vision?.source_id ?? null)
                || (values.tts_connector_id || null) !== (voice?.source_id ?? null)) {
                throw new Error('the connectors do not match the profile references.');
            }
            const taken = new Set(profiles.map(item => String(item.label ?? '').toLowerCase()));
            let label = String(values.label || file.name.replace(/(_export)?\.json$/i, '') || 'Imported profile').trim().slice(0, 200);
            for (let n = 2; taken.has(label.toLowerCase()); n++) label = String(values.label || 'Imported profile').slice(0, 180) + ' (' + n + ')';
            values.label = label;
            const guardFields = await referenceGuard(values.metadata, schema);

            const request = copyRequest();
            submitted = true;
            const {status: code, data: result, response} = await api.send(url.edit('/profile/import'), {
                method: 'POST', purpose: api.EDIT, signal, body: {...guardFields, _copy_request: request, profile: values, llm_connectors: llms, tts_connector: voice, ...(vision ? {itt_connector: vision} : {})},
            });
            if (response.redirected) throw new Error();
            if ([400, 404, 405, 409, 422].includes(code) && result?.schema === 'synth.error.response.v1'
                && result.ok === false && typeof result.error === 'string' && result.error && !('item' in result)) {
                submitted = false;
                if (code === 409 && result.code === 'reference') {
                    throw new Error(await referenceMessage(new Error(result.error)));
                }
                throw new Error(code === 404 || code === 405 ? 'update the server and reload before importing.' : result.error);
            }
            created = result?.item;
            if (code !== 201 || result?.ok !== true || 'error' in result || !validId(created?.id)
                || result.copy_request !== request || result.copy_id !== created.id
                || profiles.some(row => row.id === created.id)
                || typeof created.revision !== 'string' || !/^[a-f0-9]{64}$/.test(created.revision)
                || profileSchema.some(field => !field.write_only && !Object.hasOwn(created, field.name))
                || created.slot != null || isNpcDefaults(created) || isNarratorDefault(created)
                || !Array.isArray(result.llm_ids) || result.llm_ids.length !== llms.length) throw new Error();

            // Reconstruct the expected profile from the ordered source mappings.
            const mapped = new Map();
            const used = new Set(llm.map(row => row.id));
            for (const [index, pair] of result.llm_ids.entries()) {
                if (pair?.source_id !== llms[index].source_id || !validId(pair.id) || used.has(pair.id)) throw new Error();
                mapped.set(String(pair.source_id), pair.id);
                used.add(pair.id);
            }
            if (vision ? !validId(result.itt_id) || itt.some(row => row.id === result.itt_id) : result.itt_id != null) throw new Error();
            if (vision) values.metadata.PROFILE_ITT_ID = String(result.itt_id);
            if (voice ? !validId(result.tts_id) || tts.some(row => row.id === result.tts_id) : result.tts_id !== null) throw new Error();
            for (const column of LLM_REFS) if (column in values) values[column] = mapped.get(String(values[column])) ?? null;
            if ('tts_connector_id' in values) values.tts_connector_id = result.tts_id;
            for (const key of llmMetadataKeys(values.metadata)) {
                if (!Object.hasOwn(values.metadata ?? {}, key)) continue;
                const id = mapped.get(String(values.metadata[key]));
                if (id) values.metadata[key] = String(id);
            }
            if (!Object.keys(values).every(key => same(created[key], values[key]))) throw new Error();
            const saved = await api.send(url.edit('/profile/' + created.id), {signal});
            if (saved.response.redirected || saved.status !== 200 || saved.data?.ok !== true
                || 'error' in saved.data || !same(created, saved.data.item)) throw new Error();
        } catch (error) {
            if (signal.aborted) return;
            setBusy(false);
            side.open = true;
            status(sideStatus, submitted
                ? 'The import may have succeeded. Check Profiles and Connectors in a new tab before trying again.'
                : 'Not imported: ' + error.message, 'error');
            return;
        }
        // Navigation may be cancelled. Keep the current draft usable and the imported connectors intact.
        setBusy(false);
        status(sideStatus, 'Profile imported. Reload to see it if you stay on this page.');
        window.location.assign(url.ui('/configuration', {tab: 'profiles', profile: created.id}));
    });

    // Clone: a new profile with the same columns and metadata (not the slot or the default flags), named "(copy)".
    const cloneProfile = async profile => {
        if (busy) return;
        const focused = document.activeElement;
        let submitted = false;
        let created;
        setBusy(true);
        try {
            const schema = await profileSchemaRead();
            const fields = schema.entity.fields;
            const guardFields = await referenceGuard(profile.metadata, schema);
            const excluded = new Set(['id', 'revision', 'slot', 'default_npc', 'default_narrator']);
            const values = creatable(fields, profile, [...excluded]);
            if (Object.keys(profile).some(key => !excluded.has(key) && !Object.hasOwn(values, key))) throw new Error();
            values.label = String(profile.label || 'Profile').slice(0, 190) + ' (copy)';

            // An older identical copy can be outside the loaded list or have appeared since page load.
            const prior = await api.send(url.edit('/profile') + '?limit=500&filter[label]=' + encodeURIComponent(values.label), {signal});
            const rows = prior.data?.items;
            if (prior.response.redirected || prior.status !== 200 || prior.data?.ok !== true || 'error' in prior.data
                || !Array.isArray(rows) || rows.length !== prior.data.total || rows.some(row => !validId(row?.id))
                || rows.some(row => row.label !== values.label) || new Set(rows.map(row => row.id)).size !== rows.length
                || Object.keys(profile).some(key => key !== 'revision' && !fields.some(field => field.name === key))
                || fields.some(field => !field.write_only && !Object.hasOwn(profile, field.name))) throw new Error();

            const request = copyRequest();
            submitted = true;
            const reply = await api.send(url.edit('/profile'), {
                method: 'POST', body: {...values, ...guardFields, _copy_request: request}, purpose: api.EDIT, signal,
            });
            created = reply.data?.item;
            if (reply.response.redirected || reply.status !== 201 || reply.data?.ok !== true || 'error' in reply.data
                || !validId(created?.id) || profiles.some(row => row.id === created.id) || rows.some(row => row.id === created.id)
                || reply.data.copy_request !== request || reply.data.copy_id !== created?.id
                || created.revision === profile.revision
                || typeof created.revision !== 'string' || !/^[a-f0-9]{64}$/.test(created.revision)
                || fields.some(field => !field.write_only && !Object.hasOwn(created, field.name))
                || created.slot !== null || created.default_npc !== null || created.default_narrator !== null
                || !Object.keys(values).every(key => same(created[key], values[key]))) throw new Error();

            // Keep the original editor until the saved row independently confirms the entire response.
            const saved = await api.send(url.edit('/profile/' + created.id), {signal});
            if (saved.response.redirected || saved.status !== 200 || saved.data?.ok !== true || 'error' in saved.data
                || !same(created, saved.data.item) || current?.profile !== profile || signal.aborted) throw new Error();
        } catch {
            if (signal.aborted) return;
            setBusy(false);
            if (document.activeElement === document.body && focused?.isConnected) focused.focus();
            toast(submitted
                ? 'The copy may have been saved. Check Profiles in a new tab before trying again.'
                : 'Could not check the profile. No copy was submitted.', {kind: 'error'});
            return;
        }
        profiles = [...profiles, created];
        setBusy(false);
        current = null;
        open(created.id);
        toast('Profile cloned.');
    };

    // Test: this profile's connectors (SynthUi.connectorTests, lib/connector-tests.js), only when pressed.
    const testDialog = $('[data-pf-test-dialog]');
    let testing = false;
    const frameProfileDialog = (dlg, readOnly = false) => {
        if (!dlg) return;
        dlg.querySelector('.st-dialog-head')?.classList.add('synth-dialog-head');
        if (readOnly && !dlg.querySelector('.synth-dialog-foot')) {
            const footClose = h('button', {type: 'button', text: 'Close'});
            footClose.addEventListener('click', () => dlg.close());
            dlg.append(h('div', {class: 'synth-dialog-foot'}, footClose));
        }
    };
    frameProfileDialog(testDialog, true);
    testDialog.querySelector('[data-close]').addEventListener('click', () => testDialog.close());
    const testProfile = async profile => {
        testDialog.querySelector('[data-pf-test-title]').textContent = 'Connector test: ' + (profile.label || 'Profile #' + profile.id);
        testDialog.showModal();
        if (testing) return;
        testing = true;
        const line = testDialog.querySelector('[data-pf-test-status]');
        if (current?.dirty()) status(line, 'The test uses the saved connectors, not the unsaved changes.');
        try {
            await SynthUi.connectorTests.run({endpoint: url.ui('/api/profile_connector_tests.php'), scope: 'profiles', profileId: profile.id,
                rows: testDialog.querySelector('[data-pf-test-rows]'), line, signal});
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The test could not run.', 'error');
        } finally {
            testing = false;
        }
    };

    // ---- Metadata JSON: the open profile's metadata, replaced whole.
    const metaDialog = $('[data-pf-meta-dialog]');
    const metaText = metaDialog.querySelector('[data-pf-meta-text]');
    const metaStatus = metaDialog.querySelector('[data-pf-meta-status]');
    frameProfileDialog(metaDialog);
    frameProfileDialog($('[data-pf-rules-dialog]'));
    frameProfileDialog($('[data-pf-starters-dialog]'), true);
    const metaClose = metaDialog.querySelector('[data-close]');
    const metaSave = metaDialog.querySelector('[type="submit"]');
    const metaReload = reloadButton(metaStatus);
    metaStatus.after(metaReload);
    const release = guard(() => Boolean(current?.dirty()) || (metaDialog.open && !metaReload.hidden));
    const canClose = () => !busy && (metaReload.hidden || window.confirm('Discard this metadata draft?'));
    metaClose.addEventListener('click', () => { if (canClose()) metaDialog.close(); });
    metaDialog.addEventListener('cancel', event => { if (!canClose()) event.preventDefault(); });
    metadataButton.addEventListener('click', () => {
        if (busy) return;
        if (!current?.profile) { toast('Choose a profile first.', {kind: 'error'}); return; }
        if (current.dirty()) { toast('Save or discard the open changes first.', {kind: 'error'}); return; }
        metaReload.hidden = true;
        metaSave.disabled = false;
        metaText.value = JSON.stringify(metadataOf(current.profile), null, 2);
        status(metaStatus, '');
        metaDialog.showModal();
    });
    metaDialog.querySelector('[data-pf-meta-form]').addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !metaDialog.open || !metaReload.hidden) return;
        let metadata;
        try { metadata = JSON.parse(metaText.value); } catch (error) { status(metaStatus, 'This is not valid JSON: ' + error.message, 'error'); return; }
        if (!metadata || typeof metadata !== 'object' || Array.isArray(metadata)) { status(metaStatus, 'Metadata must be a JSON object.', 'error'); return; }
        const stored = metadataOf(current.profile);
        if (chanceKeys.some(key => Object.hasOwn(metadata, key) !== Object.hasOwn(stored, key) || (Object.hasOwn(metadata, key) && JSON.stringify(metadata[key]) !== JSON.stringify(stored[key])))) {
            status(metaStatus, 'Leave comment chances unchanged here. Use Comment Chances to edit or clear them.', 'error');
            return;
        }
        const id = current.profile.id;
        setBusy(true);
        metaText.readOnly = metaSave.disabled = metaClose.disabled = true;
        status(metaStatus, 'Saving…');
        try {
            const answer = await api.json(patchPath(current.profile), {method: 'PATCH', body: {metadata, ...await referenceGuard(metadata)}, purpose: api.EDIT, signal});
            profiles = profiles.map(item => (item.id === id ? answer.item : item));
            current = null;
            open(id);
            metaDialog.close();
            toast('Metadata saved.');
        } catch (error) {
            if (error.status === 409 && error.code === 'reference') {
                status(metaStatus, await referenceMessage(error), 'error');
            } else if (error.code === 'stale_revision') {
                metaReload.hidden = false;
                status(metaStatus, conflict, 'error');
            } else if (error?.name !== 'AbortError') status(metaStatus, error.message || 'The metadata could not be saved.', 'error');
        } finally {
            setBusy(false);
            metaText.readOnly = metaClose.disabled = false;
            metaSave.disabled = !metaReload.hidden;
        }
    });

    // ---- Rules (edit API entity npc-profile-rule)
    const rulesDialog = $('[data-pf-rules-dialog]');
    const ruleRows = rulesDialog.querySelector('[data-pf-rules-rows]');
    const rulesStatus = rulesDialog.querySelector('[data-pf-rules-status]');
    const ruleForm = rulesDialog.querySelector('[data-pf-rule-form]');
    const MATCHES = ['match_name', 'match_race', 'match_gender', 'match_base', 'match_faction'];
    let editingRule = null;
    const profileName = id => profiles.find(item => String(item.id) === String(id))?.label || (id ? '#' + id : '—');
    // Saved mod names are exact requirements, separate from the editable regex fields.
    const requiredMods = mods => {
        const box = h('div', {class: 'pf-required-mods'});
        if (mods === null || (Array.isArray(mods) && !mods.length)) {
            box.textContent = 'Required mods: none';
        } else if (!Array.isArray(mods) || mods.some(name => typeof name !== 'string' || !name.trim())) {
            box.textContent = 'Required mods: unknown';
        } else {
            box.append('Required mods (all)', h('ul', {}, mods.map(name => h('li', {}, h('bdi', {text: name})))));
        }
        return box;
    };

    // The ladder: every rule in the order a new NPC is checked, with live counts from GET /npc-profile-rule/preview.
    const ladderPreview = rulesDialog.querySelector('[data-pf-rule-preview]');
    const applyBox = rulesDialog.querySelector('[data-pf-apply]');
    const applyAssigned = rulesDialog.querySelector('[data-pf-apply-assigned]');
    let ladder = [];
    let selectedRule = null;
    let lastApplied = null;
    const ruleSentence = rule => {
        const parts = MATCHES.filter(key => rule[key]).map(key => key.slice(6) + ' matches ' + rule[key]);
        if (Array.isArray(rule.match_mods) && rule.match_mods.length) parts.push('mods ' + rule.match_mods.join(', ') + ' are installed');
        const who = parts.length ? 'NPCs whose ' + parts.join(' and ') : 'Every NPC';
        return who + (rule.profile ? ' get ' + profileName(rule.profile) : ' (no profile: actions only)');
    };
    const ruleLabel = id => {
        const rule = ladder.find(item => item.id === id);
        return rule?.description || 'Rule ' + id;
    };
    const moveRule = async (index, step) => {
        const order = ladder.slice();
        [order[index], order[index + step]] = [order[index + step], order[index]];
        try {
            await api.json(url.edit('/npc-profile-rule/order'), {method: 'POST', purpose: api.EDIT, signal,
                body: {rules: order.map(rule => ({id: rule.id, priority: rule.priority ?? 0}))}});
            await loadRules();
        } catch (error) {
            if (error?.name !== 'AbortError') status(rulesStatus, error.message || 'The order could not be saved.', 'error');
        }
    };
    const showPreview = async ruleId => {
        selectedRule = ruleId;
        ruleRows.querySelectorAll('[data-rule-id]').forEach(row => row.classList.toggle('is-selected', Number(row.dataset.ruleId) === ruleId));
        ladderPreview.hidden = false;
        ladderPreview.replaceChildren(h('p', {class: 'synth-muted', text: 'Reading which NPCs this rule catches…'}));
        try {
            const answer = await api.json(url.edit('/npc-profile-rule/preview') + '?rule=' + ruleId, {signal});
            if (selectedRule !== ruleId) return;
            const rule = answer.rule;
            const own = ladder.find(item => item.id === ruleId);
            const lines = [h('h3', {text: ruleLabel(ruleId)}),
                h('p', {text: `Catches ${rule.catches} of ${answer.known} stored NPCs` + (own?.profile ? `; would give ${rule.decides} of them ${profileName(own.profile)}.` : '.')})];
            if (!own?.enabled) lines.push(h('p', {class: 'synth-muted', text: 'This rule is off. Counts show what it would do when on.'}));
            if (rule.taken_by.length) {
                lines.push(h('p', {class: 'synth-status warning', role: 'note', text: 'A rule above takes some of these NPCs: '
                    + rule.taken_by.map(item => `${ruleLabel(item.id)} takes ${item.count}`).join('; ') + '.'}));
            }
            lines.push(rule.items.length
                ? h('div', {class: 'synth-table-scroll'}, h('table', {class: 'synth-table'},
                    h('thead', {}, h('tr', {}, h('th', {scope: 'col', text: 'NPC'}), h('th', {scope: 'col', text: 'Profile now'}), h('th', {scope: 'col', text: 'Decided by'}))),
                    h('tbody', {}, rule.items.map(item => h('tr', {}, h('td', {}, h('bdi', {text: item.name})), h('td', {text: profileName(item.profile_id)}),
                        h('td', {text: item.winner === null ? 'Default NPC profile' : ruleLabel(item.winner)}))))))
                : h('p', {class: 'synth-muted', text: 'No stored NPC matches this rule.'}));
            if (rule.catches > rule.items.length) lines.push(h('p', {class: 'synth-muted', text: `Showing the first ${rule.items.length}.`}));
            ladderPreview.replaceChildren(...lines);
        } catch (error) {
            if (error?.name !== 'AbortError') ladderPreview.replaceChildren(h('p', {class: 'synth-status error', text: error.message || 'The preview could not be read.'}));
        }
    };

    const loadRules = async () => {
        status(rulesStatus, 'Loading rules…');
        try {
            const [list, counts] = await Promise.all([
                api.json(url.edit('/npc-profile-rule') + '?limit=500&order=-priority', {signal}),
                api.json(url.edit('/npc-profile-rule/preview'), {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return {error: error.message || 'unknown error'};
                }),
            ]);
            // Ladder order: highest priority first, then lowest ID, as registration picks a winner.
            ladder = (list.items ?? []).slice().sort((a, b) => (b.priority ?? 0) - (a.priority ?? 0) || a.id - b.id);
            const countOf = Object.fromEntries((counts.rules ?? []).map(item => [item.id, item]));
            if (counts.error) status(rulesStatus, 'Counts are unavailable: ' + counts.error, 'error');
            else status(rulesStatus, ladder.length ? '' : 'No rules yet.');
            const rows = ladder.map((rule, index) => {
                const count = countOf[rule.id];
                const toggle = h('input', {type: 'checkbox', checked: Boolean(rule.enabled), 'aria-label': 'Rule on'});
                const select = h('button', {type: 'button', class: 'pf-ladder-rule', title: 'Show the NPCs this rule catches'},
                    h('strong', {text: rule.description || 'Rule ' + rule.id}), h('span', {text: ruleSentence(rule)}));
                const up = h('button', {type: 'button', class: 'btn-sm', text: 'Up', disabled: index === 0, 'aria-label': 'Move up'});
                const down = h('button', {type: 'button', class: 'btn-sm', text: 'Down', disabled: index === ladder.length - 1, 'aria-label': 'Move down'});
                const editButton = h('button', {type: 'button', class: 'btn-sm', text: 'Edit'});
                const deleteButton = h('button', {type: 'button', class: 'btn-sm danger', text: 'Delete'});
                select.addEventListener('click', () => showPreview(rule.id));
                up.addEventListener('click', () => moveRule(index, -1));
                down.addEventListener('click', () => moveRule(index, 1));
                toggle.addEventListener('change', async () => {
                    toggle.disabled = true;
                    try {
                        await api.json(url.edit('/npc-profile-rule/' + rule.id), {method: 'PATCH', body: {enabled: toggle.checked}, purpose: api.EDIT, signal});
                        await loadRules();
                    } catch (error) {
                        toggle.checked = !toggle.checked;
                        toggle.disabled = false;
                        if (error?.name !== 'AbortError') status(rulesStatus, error.message || 'The rule could not be switched.', 'error');
                    }
                });
                editButton.addEventListener('click', () => showRule(rule));
                deleteButton.addEventListener('click', async () => {
                    if (!window.confirm(`Delete rule ${rule.id}${rule.description ? ' (' + rule.description + ')' : ''}?`)) return;
                    try {
                        await api.json(url.edit('/npc-profile-rule/' + rule.id), {method: 'DELETE', purpose: api.EDIT, signal});
                        if (selectedRule === rule.id) {
                            selectedRule = null;
                            ladderPreview.hidden = true;
                        }
                        await loadRules();
                    } catch (error) {
                        if (error?.name !== 'AbortError') status(rulesStatus, error.message || 'The rule could not be deleted.', 'error');
                    }
                });
                return h('li', {class: 'pf-ladder-row' + (rule.enabled ? '' : ' is-off') + (selectedRule === rule.id ? ' is-selected' : ''), 'data-rule-id': rule.id},
                    h('span', {class: 'pf-ladder-step', text: index + 1}), h('div', {class: 'pf-ladder-main'}, select, rule.match_mods === null || (Array.isArray(rule.match_mods) && !rule.match_mods.length) ? null : requiredMods(rule.match_mods)),
                    h('span', {class: 'pf-ladder-count', text: count ? `Catches ${count.catches} · decides ${count.decides}` : ''}),
                    h('label', {class: 'pf-check'}, toggle, ' On'), h('span', {class: 'pf-ladder-actions'}, up, down, editButton, deleteButton));
            });
            rows.push(h('li', {class: 'pf-ladder-row pf-ladder-otherwise'}, h('span', {class: 'pf-ladder-step', text: '→'}),
                h('div', {class: 'pf-ladder-main'}, h('strong', {text: 'Otherwise'}), ' default NPC profile'),
                h('span', {class: 'pf-ladder-count', text: counts.error ? '' : `${counts.fallthrough} of ${counts.known} stored NPCs`})));
            ruleRows.replaceChildren(...rows);
            if (selectedRule !== null && ladder.some(rule => rule.id === selectedRule)) showPreview(selectedRule);
        } catch (error) {
            if (error?.name !== 'AbortError') status(rulesStatus, error.message || 'The rules could not be read.', 'error');
        }
    };

    // Apply to existing NPCs: review the exact list, apply it, then offer Undo of exactly what changed.
    const showApplied = (answer, names, undo) => {
        const reasons = {locked: 'locked', stale: 'changed since the review', missing: 'deleted', failed: 'could not be saved'};
        const skipped = answer.skipped.map(item => `${names[item.id] ?? '#' + item.id} (${reasons[item.reason] ?? item.reason})`);
        const parts = [h('p', {role: 'status', text: `${undo ? 'Undid' : 'Changed'} ${answer.changed.length} NPC profile(s).`
            + (skipped.length ? ` Skipped ${skipped.length}: ${skipped.join(', ')}.` : '')})];
        lastApplied = undo ? null : {changed: answer.changed, names};
        if (lastApplied && answer.changed.length) {
            const undoButton = h('button', {type: 'button', text: 'Undo'});
            undoButton.addEventListener('click', async () => {
                undoButton.disabled = true;
                const items = lastApplied.changed.map(item => ({id: item.id, profile_id: item.from, expected_profile_id: item.to}));
                try {
                    const result = await api.json(url.edit('/npc-profile-rule/apply'), {method: 'POST', body: {items}, purpose: api.EDIT, signal});
                    showApplied(result, lastApplied.names, true);
                    toast('Undo done.');
                    await loadRules();
                } catch (error) {
                    undoButton.disabled = false;
                    if (error?.name !== 'AbortError') status(rulesStatus, error.message || 'Undo failed.', 'error');
                }
            });
            parts.push(h('p', {class: 'synth-muted', text: 'Undo puts back the profile each NPC had, unless it changed again since. An NPC that had no profile goes back to the default NPC profile.'}),
                h('div', {class: 'synth-toolbar'}, undoButton));
        }
        applyBox.replaceChildren(...parts);
    };
    rulesDialog.querySelector('[data-pf-apply-open]').addEventListener('click', async () => {
        applyBox.hidden = false;
        applyBox.replaceChildren(h('p', {class: 'synth-muted', text: 'Listing the NPCs the rules would change…'}));
        try {
            const preview = await api.json(url.edit('/npc-profile-rule/apply-preview') + '?include_assigned=' + (applyAssigned.checked ? 1 : 0), {signal});
            const notes = [];
            if (preview.locked) notes.push(`${preview.locked} locked NPC(s) are never changed.`);
            if (!preview.include_assigned && preview.assigned) notes.push(`${preview.assigned} NPC(s) with another profile are left alone. Tick "Also NPCs with another profile" to include them.`);
            if (preview.total > preview.items.length) notes.push(`Showing the first ${preview.items.length} of ${preview.total}. Apply again for the rest.`);
            if (!preview.items.length) {
                applyBox.replaceChildren(h('p', {text: 'No stored NPC would change.'}), ...notes.map(text => h('p', {class: 'synth-muted', text})));
                return;
            }
            const applyButton = h('button', {type: 'button', class: 'btn-save', text: `Apply to ${preview.items.length} NPC(s)`});
            const cancelButton = h('button', {type: 'button', text: 'Cancel'});
            cancelButton.addEventListener('click', () => { applyBox.hidden = true; });
            applyButton.addEventListener('click', async () => {
                applyButton.disabled = cancelButton.disabled = true;
                const names = Object.fromEntries(preview.items.map(item => [item.id, item.name]));
                const items = preview.items.map(item => ({id: item.id, profile_id: item.new_profile_id, expected_profile_id: item.profile_id}));
                try {
                    const answer = await api.json(url.edit('/npc-profile-rule/apply'), {method: 'POST', body: {items}, purpose: api.EDIT, signal});
                    showApplied(answer, names, false);
                    await loadRules();
                } catch (error) {
                    applyButton.disabled = cancelButton.disabled = false;
                    if (error?.name !== 'AbortError') status(rulesStatus, error.message || 'The profiles could not be applied.', 'error');
                }
            });
            applyBox.replaceChildren(h('h3', {text: 'Apply to existing NPCs'}),
                h('p', {text: 'These NPCs get the profile their first matching rule gives. Nothing changes until you press Apply.'}),
                ...notes.map(text => h('p', {class: 'synth-muted', text})),
                h('div', {class: 'synth-table-scroll pf-apply-list'}, h('table', {class: 'synth-table'},
                    h('thead', {}, h('tr', {}, h('th', {scope: 'col', text: 'NPC'}), h('th', {scope: 'col', text: 'Profile now'}), h('th', {scope: 'col', text: 'New profile'}), h('th', {scope: 'col', text: 'Rule'}))),
                    h('tbody', {}, preview.items.map(item => h('tr', {}, h('td', {}, h('bdi', {text: item.name})),
                        h('td', {text: profileName(item.profile_id)}), h('td', {text: profileName(item.new_profile_id)}), h('td', {text: ruleLabel(item.rule_id)})))))),
                h('div', {class: 'synth-toolbar'}, applyButton, cancelButton));
        } catch (error) {
            if (error?.name !== 'AbortError') applyBox.replaceChildren(h('p', {class: 'synth-status error', text: error.message || 'The list could not be read.'}));
        }
    });
    const showRule = rule => {
        editingRule = rule;
        const fields = ruleForm.elements;
        ruleForm.querySelector('[data-pf-rule-title]').textContent = rule ? 'Edit rule ' + rule.id : 'New rule';
        ruleForm.querySelector('.pf-required-mods')?.remove();
        if (rule) ruleForm.querySelector('[data-pf-rule-title]').after(requiredMods(rule.match_mods));
        fields.profile.replaceChildren(h('option', {value: '', text: '— None —'}), ...profiles.map(item => h('option', {value: String(item.id), text: item.label || '#' + item.id})));
        fields.profile.value = rule?.profile ? String(rule.profile) : '';
        fields.description.value = rule?.description ?? '';
        // A new rule starts above every rule so it wins until moved (the ladder checks the highest priority first).
        fields.priority.value = String(rule ? (rule.priority ?? 0) : Math.max(0, ...ladder.map(item => item.priority ?? 0)) + 10);
        fields.enabled.checked = rule ? Boolean(rule.enabled) : true;
        MATCHES.forEach(key => { fields[key].value = rule?.[key] ?? ''; });
        fields.action.value = rule?.action === null || rule?.action === undefined ? '' : JSON.stringify(rule.action, null, 2);
        ruleForm.hidden = false;
        fields.description.focus();
    };
    rulesDialog.querySelector('[data-pf-rule-new]').addEventListener('click', () => showRule(null));
    rulesDialog.querySelector('[data-pf-rule-cancel]').addEventListener('click', () => { ruleForm.hidden = true; });
    rulesDialog.querySelector('[data-close]').addEventListener('click', () => rulesDialog.close());
    ruleForm.addEventListener('submit', async event => {
        event.preventDefault();
        const fields = ruleForm.elements;
        let action = null;
        if (fields.action.value.trim() !== '') {
            try { action = JSON.parse(fields.action.value); } catch (error) { status(rulesStatus, 'The action is not valid JSON: ' + error.message, 'error'); return; }
        }
        const body = {description: fields.description.value.trim(), profile: fields.profile.value ? Number(fields.profile.value) : null,
            priority: Number(fields.priority.value || 0), enabled: fields.enabled.checked, action,
            ...Object.fromEntries(MATCHES.map(key => [key, fields[key].value.trim() || null]))};
        try {
            await api.json(url.edit('/npc-profile-rule' + (editingRule ? '/' + editingRule.id : '')), {method: editingRule ? 'PATCH' : 'POST', body, purpose: api.EDIT, signal});
            ruleForm.hidden = true;
            toast('Rule saved. Existing NPCs keep their profiles until you use Apply to existing NPCs.');
            await loadRules();
        } catch (error) {
            if (error?.name !== 'AbortError') status(rulesStatus, error.message || 'The rule could not be saved.', 'error');
        }
    });
    $('[data-pf-rules]').addEventListener('click', () => {
        ruleForm.hidden = true;
        applyBox.hidden = ladderPreview.hidden = true;
        selectedRule = null;
        rulesDialog.showModal();
        loadRules();
    });

    // Starter profiles: preview what Create or Remove would do, then send that preview's revision back.
    const startersDialog = $('[data-pf-starters-dialog]');
    const startersBox = startersDialog.querySelector('[data-pf-starters-list]');
    const startersStatus = startersDialog.querySelector('[data-pf-starters-status]');
    const STARTER_STATUS = {
        missing: 'Not created yet.',
        current: 'Created and unchanged.',
        upgradable: 'Created from an older version you have not edited. Create updates it.',
        edited: 'Created and edited by you. Create leaves it as it is.',
    };
    const refreshProfiles = async () => {
        const data = await api.json(url.edit('/profile') + '?limit=500&order=id', {signal});
        if (!Array.isArray(data.items)) throw new Error('The profile list could not be read. Reload the page.');
        profiles = data.items;
        unloaded = data.total - data.items.length;
        if (current && !profiles.some(item => item.id === current.profile.id)) {
            current = null;
            open((profiles.find(isNpcDefaults) || profiles[0])?.id);
        } else {
            drawList();
        }
    };
    const showStarters = preview => {
        const follower = preview.follower;
        const followerText = follower.status === 'empty' ? 'The follower profile is None, so Create also makes Followers the follower profile.'
            : follower.status === 'starter' ? 'The follower profile is this starter. Remove sets it back to None.'
                : `The follower profile is “${follower.label ?? '#' + follower.profile_id}”, so Create leaves it.`;
        const canCreate = follower.status === 'empty' || preview.profiles.some(item => item.status === 'missing' || item.status === 'upgradable');
        const canRemove = preview.profiles.some(item => item.id !== null);
        const createButton = h('button', {type: 'button', class: 'btn-save', text: 'Create', disabled: !canCreate});
        const removeButton = h('button', {type: 'button', class: 'danger', text: 'Remove', disabled: !canRemove});
        const send = async action => {
            if (action === 'remove' && current && preview.profiles.some(item => item.id === current.profile.id) && !leaveCurrent()) return;
            createButton.disabled = removeButton.disabled = true;
            status(startersStatus, action === 'create' ? 'Creating…' : 'Removing…');
            try {
                const answer = await api.json(url.edit('/profile-starters/' + action), {method: 'POST', body: {expected_revision: preview.revision}, purpose: api.EDIT, signal});
                showStarters(answer.preview);
                status(startersStatus, action === 'create'
                    ? `Created ${answer.created.length}, updated ${answer.updated.length}.` + (answer.follower_profile_id ? ' Followers is now the follower profile.' : '')
                    : `Removed ${answer.removed.length}.` + (answer.follower_cleared ? ' The follower profile is None again.' : ''));
                await refreshProfiles();
            } catch (error) {
                if (error?.name === 'AbortError') return;
                createButton.disabled = !canCreate;
                removeButton.disabled = !canRemove;
                status(startersStatus, error.message || 'The starter profiles could not be changed.', 'error');
            }
        };
        createButton.addEventListener('click', () => send('create'));
        removeButton.addEventListener('click', () => {
            if (window.confirm('Remove the starter profiles? A starter that an NPC, a rule or the Narrator uses is refused.')) send('remove');
        });
        startersBox.replaceChildren(
            ...preview.profiles.map(item => h('section', {class: 'pf-starter'},
                h('h3', {}, h('bdi', {text: item.label ?? item.name}), ` (version ${item.version})`),
                h('p', {text: item.summary}),
                h('p', {class: 'synth-muted', text: STARTER_STATUS[item.status] ?? item.status}),
                h('ul', {}, item.changes.map(text => h('li', {text}))))),
            h('p', {class: 'synth-muted', text: preview.copy_of
                ? `A new starter starts as a copy of your default NPC profile “${preview.copy_of.label || '#' + preview.copy_of.id}” (connectors, voice, prompt and settings), with the changes above.`
                : 'There is no default NPC profile, so a new starter has no connectors. Choose them before you use it.'}),
            h('p', {class: 'synth-muted', text: followerText + ' Existing NPCs keep their profile; use Apply to existing NPCs in Assignment rules to move them.'}),
            h('div', {class: 'synth-toolbar'}, createButton, removeButton),
            h('p', {class: 'synth-muted', text: 'Preview revision ' + preview.revision.slice(0, 12)}));
    };
    $('[data-pf-starters]').addEventListener('click', async () => {
        startersDialog.showModal();
        startersBox.replaceChildren();
        status(startersStatus, 'Reading the starter profiles…');
        try {
            showStarters(await api.json(url.edit('/profile-starters/preview'), {method: 'POST', body: {}, purpose: api.EDIT, signal}));
            status(startersStatus, '');
        } catch (error) {
            if (error?.name !== 'AbortError') status(startersStatus, error.message || 'The starter profiles could not be read.', 'error');
        }
    });
    startersDialog.querySelector('[data-close]').addEventListener('click', () => startersDialog.close());

    newForm.addEventListener('submit', async event => {
        event.preventDefault();
        const input = newForm.querySelector('input');
        const name = input.value.trim();
        if (!name || busy || !leaveCurrent()) return;
        setBusy(true);
        input.readOnly = true;
        status(sideStatus, 'Creating…');
        try {
            const answer = await api.json(url.edit('/profile'), {method: 'POST', body: {label: name}, purpose: api.EDIT, signal});
            profiles = [...profiles, answer.item];
            input.value = '';
            newForm.hidden = true;
            create.setAttribute('aria-expanded', 'false');
            status(sideStatus, '');
            setBusy(false);
            current = null;
            open(answer.item.id);
            toast('Profile created. Choose its connectors, then Save Profile.');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            setBusy(false);
            status(sideStatus, error.message || 'The profile could not be created.', 'error');
        } finally {
            input.readOnly = false;
        }
    });

    (async () => {
        // Finish the initial landing before a new or imported profile can replace the editor.
        const importButton = $('[data-pf-import]');
        create.disabled = importButton.disabled = true;
        setBusy(true);
        try {
            const [listing, settings, config] = await Promise.all([
                api.send(url.edit('/profile') + '?limit=500&order=id', {signal}),
                api.json(url.edit('/config/_schema'), {signal}),
                api.json(url.edit('/config'), {signal}),
                loadChoices(),
            ]);
            const {status: code, response, data} = listing;
            if (code >= 400) {
                const message = typeof data?.error === 'string' ? data.error : '';
                throw new Error(message || 'The server answered HTTP ' + code + '.');
            }
            const rows = data?.items;
            if (code !== 200 || response?.redirected !== false || data?.ok !== true || 'error' in data
                || data.entity !== 'profile' || data.offset !== 0 || data.limit !== 500
                || !Array.isArray(rows) || !Number.isSafeInteger(data.total) || data.total < 0
                || rows.length !== Math.min(data.limit, data.total)
                || rows.some(row => !validId(row?.id) || (row.label !== null && typeof row.label !== 'string'))
                || new Set(rows.map(row => row.id)).size !== rows.length) {
                throw new Error('The profile list could not be verified. Reload the page.');
            }
            if ([settings, config].some(list => list.ok !== true || 'error' in list)
                || !Array.isArray(settings.entity?.settings) || !Array.isArray(config.items)
                || !settings.entity.settings.every(item => typeof item?.key === 'string')
                || !config.items.every(item => typeof item?.key === 'string')) {
                throw new Error('The profile settings could not be read.');
            }
            definitions = Object.fromEntries(settings.entity.settings.map(definition => [definition.key, definition]));
            globals = Object.fromEntries(config.items.map(item => [item.key, item.value]));
            profiles = rows;
            unloaded = data.total - rows.length;
        } catch (error) {
            if (error?.name === 'AbortError') return;
            listBox.removeAttribute('aria-busy');
            editorBox.replaceChildren(h('p', {class: 'error', role: 'alert', text: error.message || 'The profiles could not be read.'}));
            return;
        } finally {
            setBusy(false);
            create.disabled = importButton.disabled = false;
        }
        // Only a visit without a profile selector may fall back to the default editor.
        const query = new URLSearchParams(window.location.search);
        const ids = query.getAll('profile');
        const nested = [...query.keys()].some(key => key.startsWith('profile['));
        if (!ids.length && !nested) {
            open((profiles.find(isNpcDefaults) || profiles[0])?.id);
            return;
        }
        const id = Number(ids[0]);
        if (!nested && ids.length === 1 && /^[1-9][0-9]{0,9}$/.test(ids[0]) && id <= 2147483647
            && profiles.filter(item => item.id === id).length === 1) {
            open(id);
            return;
        }
        drawList();
        syncPicker();
        editorBox.replaceChildren(h('p', {class: 'error', role: 'alert', text: 'The requested profile is unavailable. Choose a profile from the list.'}));
    })();

    return release;
});
