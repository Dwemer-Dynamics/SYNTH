/**
 * Action Catalog (templates/action-catalog.twig): the built-in actions of the action registry with their Action Editor
 * overrides, and the custom actions, from GET /api/v1/edit/action-catalog. Filters work in the page and live in the
 * address. NPC check reads GET /api/v1/edit/action-catalog/actor only when Check is pressed (or the address names an
 * NPC), and adds each action's state for that NPC to the list. The NPC name list comes from the edit API's npc entity
 * as the name is typed. Every server value is placed as text.
 */
SynthUi.page('action-catalog', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const filters = root.querySelector('[data-filters]');
    const families = root.querySelector('[data-family]');
    const resetButton = root.querySelector('[data-reset]');
    const shown = root.querySelector('[data-shown]');
    const rows = root.querySelector('[data-rows]');
    const customBox = root.querySelector('[data-custom]');
    const customRows = root.querySelector('[data-custom-rows]');
    const dialog = root.querySelector('[data-dialog]');
    const npcForm = root.querySelector('[data-npc-form]');
    const npcNames = root.querySelector('[data-npc-names]');
    const npcStatus = root.querySelector('[data-npc-status]');
    const npcResult = root.querySelector('[data-npc-result]');
    const npcClear = root.querySelector('[data-npc-clear]');
    const choosingBox = root.querySelector('[data-choosing]');

    const SCOPES = {npc: 'NPC', follower: 'Follower', narrator: 'Narrator'};
    const STATES = ['active', 'off', 'confirm', 'cooldown', 'edited'];
    const NPC_STATES = {
        offered: ['Offered', 'is-ok', 'It may be offered on the next turn.'],
        confirm: ['Needs Yes', 'is-warning', 'Sent only to a flat game that can ask the player, and run only after the player says Yes.'],
        cooldown: ['Cooldown', 'is-warning', 'Its cooldown still holds at the last game time the server saw.'],
        not_offered: ['Not offered', '', 'It is not offered in this scope.'],
        off: ['Off', 'is-error', 'It is switched off in the Action Editor.'],
    };
    const RECEIPTS = {action_result: 'Action result', inventory_result: 'Result with the NPC\'s inventory', transfer_result: 'Transfer result with both inventories', confirm_result: 'Player confirm result'};
    const DISPATCH = {plugin_command: 'The game carries it out', server_action: 'The server carries it out'};

    const params = new URLSearchParams(window.location.search);
    const state = {
        q: (params.get('q') ?? '').trim().slice(0, 100),
        family: params.get('family') ?? '',
        state: STATES.includes(params.get('show')) ? params.get('show') : '',
        // CHIM has no scope filter; the Test An NPC dialog keeps its own scope.
        scope: '',
        npc: (params.get('npc') ?? '').trim().slice(0, 128),
        npcScope: Object.hasOwn(SCOPES, params.get('npc_as') ?? '') ? params.get('npc_as') : 'npc',
    };
    let catalog = null;
    let npcView = null;
    // code => the other settings it waits on (ActionCatalog::needs), from the page read. An edit's reply row has none,
    // so they are kept here rather than on the row.
    const gates = new Map();
    // A needs entry that is not on yet: ready false (off) or null (a game setting the server cannot read).
    const pending = code => (gates.get(code) ?? []).filter(need => need.ready !== true);
    // On, but held back as a whole by a setting that is off (ActionCatalog::needs, part '').
    const heldBack = action => action.activated && pending(action.code).some(need => need.ready === false && !need.part);
    const needLink = need => typeof need.href === 'string' && need.href.startsWith('/') && need.link
        ? h('a', {href: url.ui(need.href), text: need.link}) : null;
    const needLine = need => h('p', {class: 'ac-row-needs'}, (need.part ? need.part + ' also need: ' : 'Also needs: ') + need.text,
        need.link ? ' ' : '', needLink(need));

    // The address keeps the filters and the checked NPC, so a reload or a shared link shows the same view.
    const remember = () => {
        const address = url.ui('/configuration', {tab: params.get('tab') || 'actions', q: state.q, family: state.family, show: state.state, as: state.scope,
            npc: state.npc, npc_as: state.npc && state.npcScope !== 'npc' ? state.npcScope : ''});
        window.history.replaceState(null, '', address);
    };

    // Game seconds as a short duration: "45 s", "5 min", "2 h 30 min".
    const gameTime = seconds => {
        const s = Math.max(0, Math.round(Number(seconds) || 0));
        if (s < 60) return s + ' s';
        const hours = Math.floor(s / 3600);
        const minutes = Math.floor((s % 3600) / 60);
        return hours ? hours + ' h' + (minutes ? ' ' + minutes + ' min' : '') : minutes + ' min';
    };
    // A game clock in game seconds as "Day 10, 23:59".
    const gameClock = seconds => {
        const s = Math.max(0, Math.floor(Number(seconds) || 0));
        const pad = n => String(n).padStart(2, '0');
        return 'Day ' + Math.floor(s / 86400) + ', ' + pad(Math.floor((s % 86400) / 3600)) + ':' + pad(Math.floor((s % 3600) / 60));
    };
    const localTime = value => SynthUi.formatLocalTime(value) || String(value ?? '');
    const pill = (text, kind = '', title = '') => h('span', {class: 'synth-pill' + (kind ? ' ' + kind : ''), text, title});
    const familyLabel = key => catalog.families.find(family => family.key === key)?.label ?? key;
    const offeredAs = offers => Object.keys(SCOPES).filter(scope => offers?.[scope]).map(scope => SCOPES[scope]).join(', ') || 'None';
    // CHIM's chips: All, On, Off, Changed, Built-In, Plugin. Every registry action is built in; SYNTH has no plugin
    // content actions, so Plugin shows none (the Action Editor's own actions are listed below the catalog).
    const matchesState = action => ({
        '': true,
        active: action.activated,
        off: !action.activated,
        edited: action.edited.length > 0,
        builtin: true,
        plugin: false,
    })[state.state] ?? true;
    // The readable name and text CHIM shows: the prompt name split into words and the runtime tokens filled in
    // (#PLAYER_NAME# as Player, #SYNTH_NAME# as the NPC). Stored values and the editor keep the tokens.
    const title = action => String(action.prompt_name || action.code).replaceAll('#PLAYER_NAME#', '_Player_').replaceAll('#SYNTH_NAME#', '_NPC_')
        .replace(/(?<=[a-z0-9])(?=[A-Z])/g, '_').split(/[_\s]+/).filter(Boolean)
        .map(word => word.charAt(0).toUpperCase() + word.slice(1)).join(' ');
    const plain = text => String(text ?? '').replace(/(^|[.!?]\s+)#SYNTH_NAME#/g, '$1The NPC').replaceAll('#SYNTH_NAME#', 'the NPC')
        .replace(/(^|[.!?]\s+)#PLAYER_NAME#/g, '$1The player').replaceAll('#PLAYER_NAME#', 'the player');
    const matchesText = action => {
        if (!state.q) return true;
        const needle = state.q.toLowerCase();
        return [title(action), action.prompt_name, action.code, action.wire, action.description].some(value => String(value).toLowerCase().includes(needle));
    };

    // ---- Edit (R13b, the Action Editor's text and activation): PATCH /api/v1/edit/action-catalog/{code} ----
    // The text is shown as stored, with the runtime tokens #PLAYER_NAME# and #SYNTH_NAME#; typing PLAYER or NPC stores the
    // same tokens. Only changed fields are sent; a retry requires review of the latest values.
    // Match the server's public storage rules on a lost reply. Configured names are server-only.
    const stored = (key, value) => {
        if (key === 'activated') return value;
        const text = value.replace(/(?<![\p{L}\p{N}_])(?:[Tt]he\s+)?(PLAYER|NPC)(?![\p{L}\p{N}_])/gu,
            (_, token) => token === 'PLAYER' ? '#PLAYER_NAME#' : '#SYNTH_NAME#');
        if (key !== 'action_name') return text;
        return text.replaceAll('The Narrator', 'Npc').replaceAll('Narrator', 'Npc').replace(/\b[Tt]he\s+(Npc|Player)\b/g, '$1')
            .replace(/[\s-]+/g, '_').replace(/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])|(?<=[A-Za-z])(?=\d)|(?<=\d)(?=[A-Za-z])/g, '_')
            .replace(/_+/g, '_').replace(/^_|_$/g, '');
    };
    // Older single-action servers can omit the revision. Batch operations require it.
    const valid = (row, code) => typeof code === 'string' && code.length > 0 && row?.code === code && typeof row.activated === 'boolean'
        && ['prompt_name', 'description', 'return_message'].every(key => typeof row[key] === 'string')
        && Array.isArray(row.edited) && Array.isArray(row.parameters) && Array.isArray(row.scopes)
        && typeof row.offers?.narrator === 'boolean'
        && (!Object.hasOwn(row, 'revision') || (typeof row.revision === 'string' && /^[a-f0-9]{64}$/.test(row.revision)));
    const editForm = action => {
        const name = h('input', {type: 'text', maxlength: 128, value: action.prompt_name, required: true, spellcheck: 'false'});
        const description = h('textarea', {rows: 4, maxlength: 4000});
        description.value = action.description ?? '';
        const returned = h('textarea', {rows: 2, maxlength: 4000});
        returned.value = action.return_message ?? '';
        const activated = h('input', {type: 'checkbox', checked: action.activated});
        const note = h('p', {class: 'synth-status', role: 'status'});
        const save = h('button', {type: 'submit', class: 'btn-save', text: 'Save'});
        const comparison = h('dl', {class: 'ac-fields', hidden: true});
        const form = h('form', {class: 'ac-edit'}, h('h3', {class: 'ac-subtitle', text: 'Edit'}),
            h('label', {}, 'Prompt name', name), h('label', {}, 'Description', description), h('label', {}, 'Return message', returned),
            h('label', {class: 'ac-check'}, activated, ' Active: offered to NPCs in its scopes'),
            h('p', {class: 'synth-muted', text: '#PLAYER_NAME# and #SYNTH_NAME# are filled in at runtime; PLAYER and NPC are stored as those tokens.'}),
            comparison, note, h('div', {class: 'ac-actions'}, save));
        let base = action;
        let checkOnly = false;
        let reason = '';
        // A dismissed editor must never close a newer dialog or update its draft.
        const active = () => !signal.aborted && dialog.open && dialog.contains(form);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (save.disabled || rows.inert || !active()) return;
            const changes = {};
            if (name.value.trim() !== base.prompt_name) changes.action_name = name.value.trim();
            if (description.value !== base.description.replace(/\r\n?/g, '\n')) changes.description = description.value;
            if (returned.value !== base.return_message.replace(/\r\n?/g, '\n')) changes.return_message = returned.value;
            if (activated.checked !== base.activated) changes.activated = activated.checked;
            if (!checkOnly && !Object.keys(changes).length) { status(note, 'Nothing changed.'); return; }
            rows.inert = true;
            if (batchStatus) status(batchStatus, '');
            for (const control of form.elements) control.disabled = true;
            try {
                let current;
                if (!checkOnly && valid(base, action.code)) {
                    reason = '';
                    status(note, 'Saving…');
                    const body = {...changes, expected_revision: base.revision};
                    try {
                        const reply = await api.json(url.edit('/action-catalog/' + encodeURIComponent(action.code)),
                            {method: 'PATCH', body, purpose: api.EDIT, signal});
                        if (!active()) return;
                        if (reply.ok === true && reply.code === action.code && valid(reply.action, action.code)
                            && reply.action.revision && reply.activated === reply.action.activated) current = reply.action;
                    } catch (error) {
                        if (!active()) return;
                        if (error.code === 'name_taken') {
                            status(note, 'That prompt name is taken. Choose a different name.', 'error');
                            name.disabled = false;
                            name.focus();
                            return;
                        }
                        if (!error.unknown) reason = error.code === 'stale_revision'
                            ? 'Another edit was saved first.' : error.message;
                    }
                }
                const confirmed = !!current;
                if (!current) {
                    status(note, 'Checking current values…');
                    const latest = await api.json(url.edit('/action-catalog'), {signal});
                    if (!active()) return;
                    current = latest.actions.find(row => row.code === action.code);
                    if (!valid(current, action.code)) throw new Error();
                }
                catalog.actions = catalog.actions.map(row => row.code === action.code ? current : row);
                render();
                checkOnly = false;
                const matches = Object.entries(changes).every(([key, value]) =>
                    current[key === 'action_name' ? 'prompt_name' : key] === stored(key, value));
                if (confirmed && !matches) reason = 'The saved action differs from your draft.';
                if (!reason && matches && Object.keys(changes).length) {
                    dialog.close();
                    toast(action.code + (confirmed ? ' saved. NPCs use it from their next turn.' : ' matches your changes.'));
                    return;
                }
                // Carry forward only intended edits. Never resend untouched fields from the old snapshot.
                if (!('action_name' in changes)) name.value = current.prompt_name;
                if (!('description' in changes)) description.value = current.description;
                if (!('return_message' in changes)) returned.value = current.return_message;
                if (!('activated' in changes)) activated.checked = current.activated;
                comparison.hidden = false;
                comparison.replaceChildren(field('Current name', current.prompt_name), field('Current description', current.description),
                    field('Current return message', current.return_message), field('Current state', current.activated ? 'On' : 'Off'),
                    field('Currently offered as', offeredAs(current.offers)));
                base = current;
                save.textContent = 'Save reviewed changes';
                status(note, (reason || 'Save not confirmed.') + ' Review your draft against current values.'
                    + (current.revision ? '' : ' This server cannot check for concurrent edits.'), 'error');
            } catch (error) {
                if (!active()) return;
                checkOnly = true;
                save.textContent = 'Check current values';
                status(note, 'Could not verify the action. Check current values to resume editing.', 'error');
            } finally {
                rows.inert = false;
                // Compare the exact submitted draft until a recovery read confirms the stored values.
                for (const control of form.elements) control.disabled = checkOnly && control !== save;
            }
        });
        return form;
    };

    // ---- Details dialog ----
    let opener = null;
    const field = (label, value) => h('div', {}, h('dt', {text: label}), h('dd', {}, value));
    const openDetails = (action, button, toggle = false) => {
        if (rows.inert) return;
        opener = button;
        root.querySelector('[data-dialog-title]').textContent = title(action);
        const npc = npcView?.actions.find(item => item.code === action.code);
        const parameters = action.parameters.length
            ? h('ul', {class: 'ac-params'}, action.parameters.map(p => h('li', {},
                h('code', {text: p.name}), ' ', h('span', {class: 'synth-muted', text: [p.type, p.required ? 'required' : 'optional'].filter(Boolean).join(', ')}),
                p.description ? h('div', {text: p.description}) : null,
                p.enum.length ? h('div', {class: 'synth-muted', text: 'One of: ' + p.enum.join(', ')}) : null)))
            : h('span', {class: 'synth-muted', text: 'None'});
        root.querySelector('[data-dialog-body]').replaceChildren(
            h('p', {class: 'ac-description', text: action.description}),
            h('dl', {class: 'ac-fields'},
                field('Code', h('code', {text: action.code})),
                field('Family', familyLabel(action.family)),
                field('Wire name', h('code', {text: action.wire})),
                field('Capability', h('code', {text: action.capability})),
                field('Status', action.activated ? 'Active' : 'Switched off in the Action Editor'),
                field('Offered as', offeredAs(action.offers)),
                field('Declared scopes', action.scopes.map(scope => SCOPES[scope] ?? scope).join(', ')),
                field('Cooldown', action.cooldown_seconds > 0 ? gameTime(action.cooldown_seconds) + ' of game time per NPC' : 'None'),
                field('Player confirms', action.confirmation === 'player_confirm'
                    ? 'Yes. Sent only to a flat game that negotiated player confirmation; never on VR. It runs only after the player says Yes.' : 'No'),
                field('Receipt', RECEIPTS[action.receipt] ?? action.receipt),
                field('Carried out by', DISPATCH[action.dispatch] ?? action.dispatch),
                field('Return message', action.return_message || h('span', {class: 'synth-muted', text: 'None'})),
                field('Edited in the Action Editor', action.edited.length ? action.edited.join(', ') : 'Nothing'),
                (gates.get(action.code) ?? []).length ? field('Also needs', h('ul', {class: 'ac-params'}, gates.get(action.code).map(need =>
                    h('li', {}, (need.part ? need.part + ': ' : '') + need.text + (need.ready === true ? ' (on)' : need.ready === false ? ' (off)' : ''),
                        need.link ? ' ' : '', needLink(need))))) : null,
                npc ? field('NPC check (' + npcView.actor + ')', NPC_STATES[npc.state][2]
                    + (npc.remaining_seconds > 0 ? ' ' + gameTime(npc.remaining_seconds) + ' left.' : '')) : null,
                field('Parameters', parameters)),
            editForm(action));
        dialog.showModal();
        if (toggle) {
            // Stage activation in the existing editor. Save remains the only write.
            const active = dialog.querySelector('.ac-edit input[type="checkbox"]');
            active.checked = !action.activated;
            active.focus();
        } else {
            dialog.querySelector('[data-close]').focus();
        }
    };
    dialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('close', () => { opener?.focus(); opener = null; });

    const testDialog = root.querySelector('[data-test-dialog]');
    root.querySelector('[data-test]').addEventListener('click', () => {
        testDialog.showModal();
        npcForm.elements.name.focus();
    });
    testDialog.querySelectorAll('[data-test-close]').forEach(btn => btn.addEventListener('click', () => testDialog.close()));

    const actionRow = action => {
        const npc = npcView?.actions.find(item => item.code === action.code);
        const toggle = h('button', {type: 'button', class: 'ac-toggle', 'aria-haspopup': 'dialog',
            'aria-label': (action.activated ? 'Deactivate ' : 'Activate ') + title(action) + ' in editor'});
        toggle.addEventListener('click', () => openDetails(action, toggle, true));
        const main = h('button', {type: 'button', class: 'ac-row-main', 'aria-haspopup': 'dialog'},
            h('span', {class: 'action-name-text', text: title(action)}),
            h('span', {class: 'ac-row-summary', text: plain(action.description)}));
        const edit = h('button', {type: 'button', class: 'ac-row-edit', text: 'Edit', 'aria-haspopup': 'dialog',
            'aria-label': 'Edit ' + title(action)});
        for (const button of [main, edit]) button.addEventListener('click', () => openDetails(action, button));
        const badge = (text, title, kind = '') => h('span', {class: 'ac-badge' + kind, text, title});
        return h('div', {class: 'ac-row', 'data-enabled': action.activated ? '1' : '0'},
            toggle, main, h('span', {class: 'ac-badges'},
                action.confirmation === 'player_confirm' ? badge('Ask', 'Player confirms') : null,
                action.edited.length ? badge('Changed', action.edited.join(', '), ' ac-badge-changed') : null,
                heldBack(action) ? badge('Not offered yet', 'On, but not offered until the setting below is on', ' ac-badge-warn') : null,
                npc ? badge(NPC_STATES[npc.state][0] + (npc.remaining_seconds > 0 ? ' ' + gameTime(npc.remaining_seconds) : ''),
                    NPC_STATES[npc.state][2]) : null), edit, ...pending(action.code).map(needLine));
    };

    const batchStatus = root.querySelector('[data-batch-status]');
    const checkBatch = root.querySelector('[data-check-batch]');
    const complete = row => valid(row, row?.code)
        && !!row.revision && ['family', 'wire', 'capability', 'receipt', 'confirmation', 'dispatch'].every(key => typeof row[key] === 'string')
        && row.parameters.every(parameter => Array.isArray(parameter?.enum))
        && Number.isInteger(row.cooldown_seconds) && Object.keys(SCOPES).every(key => typeof row.offers[key] === 'boolean');

    // Clear any NPC result read before or during the batch without resetting the NPC form.
    const showBatch = actions => {
        catalog.actions = actions;
        if (state.npc) {
            npcSequence++;
            npcView = null;
            npcResult.hidden = true;
            status(npcStatus, 'Check the NPC again for current offers.');
        }
        render();
        rows.inert = false;
    };

    // Keep writes locked until a complete read resolves a refusal or an unknown outcome.
    const recoverBatch = async (reason = '') => {
        checkBatch.hidden = true;
        status(batchStatus, 'Checking saved actions…');
        try {
            const latest = await api.json(url.edit('/action-catalog'), {signal});
            if (signal.aborted) return;
            const current = new Map(latest.actions.map(row => [row.code, row]));
            if (current.size !== catalog.actions.length || current.size !== latest.actions.length || !latest.actions.every(complete)
                || !catalog.actions.every(row => current.get(row.code)?.family === row.family)) throw new Error();
            showBatch(latest.actions);
            status(batchStatus, reason + 'Showing current actions. Review the filtered list before making another change.', reason ? 'error' : 'status');
        } catch {
            if (signal.aborted) return;
            status(batchStatus, reason + 'Could not check saved actions. The list may be out of date.', 'error');
            checkBatch.hidden = false;
            checkBatch.focus();
        }
    };
    checkBatch?.addEventListener('click', () => { if (!checkBatch.hidden) recoverBatch(); });

    // Freeze the displayed set, including rows already in the requested state.
    const switchFamily = async (family, actions, activated) => {
        if (rows.inert || dialog.open || signal.aborted) return;
        const changes = actions.map(row => ({code: row.code, expected_revision: row.revision}));
        const body = {family: family.key, activated, changes};
        if (new TextEncoder().encode(JSON.stringify(body)).length > 65536) {
            status(batchStatus, 'Too many actions to send. Narrow the filters first.', 'error');
            return;
        }
        const target = actions.length + ' shown ' + family.label + (actions.length === 1 ? ' action' : ' actions');
        const direction = activated ? 'on' : 'off';
        if (!window.confirm('Turn ' + direction + ' ' + target + '? This changes activation in all offered scopes.')) return;
        rows.inert = true;
        status(batchStatus, 'Saving…');
        let reason = 'Save not confirmed.';
        try {
            const scope = state.scope === 'narrator' ? '?scope=narrator' : '';
            const reply = await api.send(url.edit('/action-catalog/batch') + scope, {method: 'POST', body, purpose: api.EDIT, signal});
            if (signal.aborted) return;
            const data = reply.data;
            if (reply.status === 200 && data?.ok === true && data.family === family.key && data.activated === activated
                && Array.isArray(data.actions) && data.actions.length === changes.length
                && data.actions.every((row, i) => complete(row) && row.code === changes[i].code
                    && row.family === family.key && row.activated === activated)) {
                const saved = new Map(data.actions.map(row => [row.code, row]));
                showBatch(catalog.actions.map(row => saved.get(row.code) ?? row));
                status(batchStatus, 'Turned ' + direction + ' ' + target + '.');
                return;
            }
            if (reply.status === 409 && data?.code === 'stale_revision') reason = 'Another edit was saved first. No actions changed.';
            else if ([400, 403, 404].includes(reply.status)) reason = 'The server refused the change.';
        } catch {
            if (signal.aborted) return;
        }
        await recoverBatch(reason + ' ');
    };

    const render = () => {
        const list = catalog.actions.filter(action => matchesText(action)
            && (!state.scope || action.offers[state.scope]) && matchesState(action));
        resetButton.hidden = !(state.q || state.family || state.state || state.scope);
        const counts = families.querySelectorAll('.ac-chip-count');
        counts[0].textContent = String(list.length);
        const groups = [];
        let count = 0;
        catalog.families.forEach((family, index) => {
            const actions = list.filter(action => action.family === family.key);
            counts[index + 1].textContent = String(actions.length);
            if (!actions.length || (state.family && state.family !== family.key)) return;
            count += actions.length;
            const codes = new Set(actions.map(row => row.code));
            const available = actions.length <= 128 && actions.every(complete)
                && codes.size === actions.length && catalog.actions.filter(row => codes.has(row.code)).length === actions.length;
            // CHIM's group head: the family name, then "All" and one switch that turns the shown actions on or off.
            const allOn = actions.every(row => row.activated);
            const groupSwitch = h('button', {type: 'button', class: 'ac-toggle ac-group-toggle', role: 'switch', 'aria-checked': allOn ? 'true' : 'false',
                'aria-label': (allOn ? 'Turn off ' : 'Turn on ') + actions.length + ' shown in ' + family.label, disabled: !available});
            groupSwitch.addEventListener('click', () => {
                if (groupSwitch.isConnected && !groupSwitch.disabled) switchFamily(family, actions, !allOn);
            });
            groups.push(h('section', {class: 'ac-group'},
                h('div', {class: 'ac-group-head'}, h('h2', {text: family.label}),
                    h('span', {class: 'ac-group-count', text: String(actions.length)}),
                    ...(batchStatus && checkBatch ? [h('span', {class: 'ac-group-all'}, 'All', groupSwitch)] : [])),
                h('div', {class: 'ac-group-rows'}, actions.map(actionRow))));
        });
        rows.replaceChildren(...groups);
        shown.textContent = (count === catalog.actions.length ? '' : count + ' of ') + catalog.actions.length + ' actions';
        root.querySelector('[data-actor]').textContent = npcView ? npcView.actor + ' as ' + SCOPES[npcView.scope] : state.npc ? npcStatus.textContent : '';
        status(line, count ? '' : 'No action matches these filters.');
        fillChoosing(choosingNow());
        remember();
    };

    // Re-run the switched_off test of ActionCatalog::choosing on the current rows so the banner follows in-page edits.
    // The connector part (skipped) reads settings, so it keeps the server's answer.
    const choosingNow = () => {
        const on = [...catalog.actions, ...(catalog.custom ?? [])]
            .some(action => action.activated && Object.values(action.offers ?? {}).includes(true));
        if (!on) return {ready: false, reason: 'switched_off', skipped: []};
        return catalog.choosing?.reason === 'switched_off' ? {ready: true, reason: '', skipped: []} : catalog.choosing;
    };

    const fillCatalog = () => {
        families.replaceChildren();
        [{key: '', label: 'All'}, ...catalog.families].forEach((family, index) => {
            const id = 'ac-family-' + index;
            const radio = h('input', {type: 'radio', name: 'family', id, value: family.key});
            radio.defaultChecked = index === 0;
            families.append(radio, h('label', {for: id, title: family.about || ''}, family.label, h('span', {class: 'ac-chip-count'})));
        });
        if (!catalog.families.some(family => family.key === state.family)) state.family = '';
        for (const name of ['family', 'state']) filters.elements[name].value = state[name];
        filters.elements.q.value = state.q;
        filters.hidden = false;
        customRows.replaceChildren(...catalog.custom.map(action => h('tr', {},
            h('th', {scope: 'row'}, h('span', {class: 'ac-name', text: action.prompt_name || action.code}), h('code', {class: 'ac-code', text: action.code}),
                action.description ? h('div', {class: 'synth-muted ac-custom-text', text: action.description}) : null),
            h('td', {text: offeredAs(action.offers)}),
            h('td', {text: action.game_function ? 'Yes' : 'No'}),
            h('td', {}, action.activated ? pill('Active', 'is-ok') : pill('Off', 'is-error')))));
        customBox.hidden = catalog.custom.length === 0;
        gates.clear();
        for (const action of catalog.actions) if (Array.isArray(action.needs)) gates.set(action.code, action.needs);
    };

    // The banner from ActionCatalog::choosing: an error when no action can be chosen, a warning when a switched-on
    // chooser has no usable connector and is skipped. It reads settings only.
    const CHOOSERS = {
        decision: ['Decision Actions is on, but neither a Decision Model nor a Small Tasks Model is usable, so it is skipped.', '/configuration?tab=settings#setting-global-CORE_CONNECTOR_DECISION', 'Decision Connector'],
        two_step: ['Two-Step Actions is on, but neither an Actions Backup model nor a Small Tasks Model is usable, so it is skipped.', '/configuration?tab=settings#setting-global-CORE_CONNECTOR_TWO_STEP', 'Two-Step Action Connector'],
    };
    const fillChoosing = choosing => {
        if (!choosingBox) return;
        choosingBox.replaceChildren();
        choosingBox.hidden = true;
        if (choosing?.ready === false && choosing.reason === 'switched_off') {
            choosingBox.className = 'synth-callout is-error ac-choosing';
            choosingBox.setAttribute('role', 'alert');
            choosingBox.append(h('strong', {text: 'No action can be chosen: '}), 'every action is switched off or offered nowhere. Switch on the actions NPCs may take.');
            choosingBox.hidden = false;
        } else if (choosing?.ready === true && choosing.reason === 'no_connector') {
            choosingBox.className = 'synth-callout is-warning ac-choosing';
            choosingBox.setAttribute('role', 'status');
            for (const key of choosing.skipped ?? []) {
                const [text, href, link] = CHOOSERS[key] ?? [];
                if (text) choosingBox.append(h('p', {}, text + ' NPCs still choose actions in their own replies. ', h('a', {href: url.ui(href), text: link})));
            }
            choosingBox.hidden = !choosingBox.childElementCount;
        }
    };

    // Arrow keys move focus to the hidden radio. Keep its visible label in the narrow strip.
    families.addEventListener('focusin', event => {
        event.target.nextElementSibling?.scrollIntoView({block: 'nearest', inline: 'nearest'});
    });
    filters.addEventListener('input', () => {
        state.q = filters.elements.q.value.trim().slice(0, 100);
        state.family = filters.elements.family.value;
        state.state = filters.elements.state.value;
        if (catalog) render();
    });
    filters.addEventListener('submit', event => event.preventDefault());
    resetButton.addEventListener('click', () => {
        filters.reset();
        families.scrollLeft = 0;
        Object.assign(state, {q: '', family: '', state: '', scope: ''});
        render();
        filters.elements.q.focus();
    });

    // ---- NPC check ----
    const receiptRows = root.querySelector('[data-receipts]');
    const fillNpc = () => {
        const counts = npcView.counts;
        root.querySelector('[data-npc-counts]').replaceChildren(...Object.keys(NPC_STATES).map(key =>
            h('span', {class: 'ac-chip', title: NPC_STATES[key][2]}, NPC_STATES[key][0] + ': ', h('strong', {text: String(counts[key] ?? 0)}))));
        receiptRows.replaceChildren(...npcView.receipts.map(receipt => h('tr', {},
            h('td', {class: 'ac-nowrap', title: String(receipt.created_at ?? ''), text: localTime(receipt.created_at)}),
            h('td', {}, h('code', {text: receipt.action})),
            h('td', {}, pill(receipt.outcome, receipt.outcome === 'applied' ? 'is-ok' : receipt.outcome === 'refused' || receipt.outcome === 'failed' ? 'is-error' : 'is-warning')),
            h('td', {text: receipt.reason ?? ''}),
            h('td', {class: 'ac-nowrap', text: receipt.game_seconds > 0 ? gameClock(receipt.game_seconds) : ''}))));
        root.querySelector('[data-receipts-region]').hidden = npcView.receipts.length === 0;
        root.querySelector('[data-receipts-empty]').hidden = npcView.receipts.length > 0;
        npcResult.hidden = false;
        npcClear.hidden = false;
        const clock = npcView.now_game_seconds === null
            ? 'No game time is recorded yet, so no cooldown is counted.'
            : 'Cooldowns are counted at the last game time the server saw.';
        status(npcStatus, npcView.actor + ' as ' + SCOPES[npcView.scope] + '. ' + clock);
    };
    // A newer check or Clear supersedes any earlier lookup still in flight.
    let npcSequence = 0;
    const checkNpc = async () => {
        const sequence = ++npcSequence;
        npcView = null;
        npcResult.hidden = true;
        npcClear.hidden = false;
        status(npcStatus, 'Checking ' + state.npc + '…');
        if (catalog) render();
        try {
            const result = await api.json(url.edit('/action-catalog/actor') + '?' + new URLSearchParams({name: state.npc, scope: state.npcScope}), {signal});
            if (sequence !== npcSequence) return;
            npcView = result;
        } catch (error) {
            if (sequence !== npcSequence || error?.name === 'AbortError') return;
            npcView = null;
            npcResult.hidden = true;
            status(npcStatus, error.status === 400 ? error.message : 'The NPC check could not be read right now.', 'error');
            npcStatus.focus();
            if (catalog) render();
            return;
        }
        fillNpc();
        if (catalog) render();
    };
    npcForm.addEventListener('submit', event => {
        event.preventDefault();
        const name = npcForm.elements.name.value.trim();
        if (!name) {
            status(npcStatus, 'Type an NPC name first.', 'error');
            npcForm.elements.name.focus();
            return;
        }
        state.npc = name.slice(0, 128);
        state.npcScope = npcForm.elements.scope.value;
        checkNpc();
    });
    npcClear.addEventListener('click', () => {
        npcSequence++;
        npcForm.reset();
        state.npc = '';
        state.npcScope = 'npc';
        npcView = null;
        npcResult.hidden = true;
        npcClear.hidden = true;
        status(npcStatus, '');
        if (catalog) render();
        npcForm.elements.name.focus();
    });

    // Name suggestions from the edit API's NPC list, read once the name has two characters and typing pauses.
    let suggestTimer = 0;
    let suggestFor = '';
    npcForm.elements.name.addEventListener('input', () => {
        window.clearTimeout(suggestTimer);
        const text = npcForm.elements.name.value.trim();
        if (text.length < 2 || text === suggestFor) return;
        suggestTimer = window.setTimeout(async () => {
            suggestFor = text;
            try {
                const page = await api.json(url.edit('/npc') + '?' + new URLSearchParams({q: text, limit: '20'}), {signal});
                const names = [...new Set((page.items ?? []).map(item => item?.npc_name).filter(name => typeof name === 'string' && name !== ''))];
                npcNames.replaceChildren(...names.map(name => h('option', {value: name})));
            } catch (error) {
                // Suggestions are optional: a failed read leaves the list as it was.
            }
        }, 300);
    });

    const load = async () => {
        try {
            catalog = await api.json(url.edit('/action-catalog'), {signal});
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(line, error.status === 503 ? error.message : 'The action catalog could not be read right now.', 'error');
            line.focus();
            return;
        }
        fillCatalog();
        render();
        // Counts affect chip widths. Reveal the linked family after they are populated.
        const selected = families.querySelector(':checked + label');
        families.scrollLeft = selected.offsetLeft - families.querySelector('label').offsetLeft;
    };

    npcForm.elements.name.value = state.npc;
    npcForm.elements.scope.value = state.npcScope;
    load();
    if (state.npc) checkNpc();

    return () => window.clearTimeout(suggestTimer);
});
