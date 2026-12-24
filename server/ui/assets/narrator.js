/**
 * The Narrators page (templates/narrator.twig): the narrator cards, their filters, the save picker, bulk actions, import and
 * export. assets/narrator-editor.js owns the editor window. GET /api/v1/narrator/private gives the library, each save's
 * roster, chorus and open offers; GET /api/v1/narrator/settings gives the built-in narrator.
 *
 * A save's roster changes only in game. This page changes who is in the chorus (POST /narrator/private/conversation) and
 * offers a switch or a newer revision (POST /narrator/private/{id}/offer), which the player accepts in game.
 */
SynthUi.page('narrator', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const line = $('[data-status]');
    const picker = $('[data-save]');
    const file = $('[data-import-file]');
    const cards = $('[data-cards]');
    const objectCards = $('[data-object-cards]');
    const MAX_CHORUS = 16;
    const MAX_FILE = 1048576;

    let shared = {};
    let profiles = [];
    let dynamicFields = [];
    let library = {ready: false, narrators: [], retired: [], profiles: [], rosters: [], offers: {}};
    let playthrough = new URLSearchParams(location.search).get('playthrough') || '';
    let letter = '';
    let query = '';
    let everywhere = false;
    let shown = [];
    let version = 0;
    let started = false;
    let working = false;
    let lastKey = null; // The card control used last; a redraw gives focus back to it.
    const picked = new Set();

    const post = (path, body) => api.json(url.root('/narrator/private' + path),
        {method: 'POST', purpose: api.EDIT, body: {...body, csrf_token: root.dataset.csrf || ''}, signal});
    const on = (node, type, run) => { node.addEventListener(type, run); return node; };

    // ---- Records ------------------------------------------------------------------------------------------------------

    const builtIn = () => ({builtIn: true, definition_id: 'builtin', name: String(shared.roleplay_name ?? '').trim() || 'The Narrator',
        voice: String(shared.voiceid ?? '').trim(), profile_id: Number(shared.profile_id) || null, personality: shared.personality ?? '',
        background: shared.background ?? '', style: shared.speechstyle ?? '', behaviour: {prompt_head: shared.prompt_head ?? '', goals: shared.goals ?? ''}});
    const items = () => [builtIn(), ...library.narrators, ...library.retired.map(item => ({...item, retired: true}))];
    // Only one record with a well-formed ID can be addressed by the write routes.
    const find = id => {
        const found = items().filter(item => item.definition_id === id);
        return found.length === 1 && (found[0].builtIn || /^nd-[0-9a-f]{32}$/.test(id)) ? found[0] : null;
    };
    const profileLabel = item => {
        if (item.profile_id === null) return 'Server Default';
        const profile = (item.builtIn ? profiles : library.profiles).find(entry => entry.id === item.profile_id);
        return profile ? profile.label || 'Profile ' + profile.id : 'Profile ' + item.profile_id + ' (unavailable)';
    };
    const link = item => url.ui('/configuration', {tab: 'narration', narrator_definition: item.definition_id}) + '#private-narrators';

    // ---- The chosen save ------------------------------------------------------------------------------------------------

    const roster = () => library.rosters.find(row => row.playthrough_id === playthrough) ?? library.rosters[0] ?? null;
    // Offers and the chorus need the exact save state the game reported.
    const bound = row => !!row?.playthrough_id && Number.isSafeInteger(row.state_id) && row.state_id > 0;
    const saveName = row => {
        const name = row.player || row.playthrough_id;
        return library.rosters.filter(other => (other.player || other.playthrough_id) === name).length > 1 ? name + ' (' + row.playthrough_id + ')' : name;
    };
    // Where a narrator stands in the chosen save, and what this page can do about it.
    const standing = item => {
        const row = roster();
        if (item.builtIn) return {text: row?.selected ? 'Shared settings' : 'Lead Voice', lead: !row?.selected};
        if (item.scope === 'object') return {text: 'Legacy talking object (retired)'};
        const applied = row?.applied.find(entry => entry.definition_id === item.definition_id)?.revision_id ?? 0;
        const lead = !!applied && row.selected === item.definition_id;
        const members = row?.conversation?.included ?? [];
        const joined = !!applied && !lead && members.includes(item.definition_id);
        const waiting = bound(row) ? library.offers[row.state_id] : null;
        const pending = waiting?.definition_id === item.definition_id ? (waiting.switch ? 'Switch' : 'Revision ' + waiting.revision_id) + ' waiting in game' : '';
        const free = !!applied && bound(row) && !item.retired;
        let note = '';
        if (pending) note = pending + '. Use /narrator accept or /narrator decline.';
        else if (!applied) note = 'In game, use /narrator select ' + item.name + ' to add this narrator.';
        else if (!bound(row)) note = 'Load this save in game once, then press Refresh to change it here.';
        else if (waiting) note = 'Another offer is waiting in game. Answer it before sending one from here.';
        else if (item.revision_id > applied) note = 'This save still uses revision ' + applied + '.';
        return {
            applied, lead, joined, pending, note,
            text: lead ? 'Lead Voice' : joined ? 'In the chorus' : applied ? 'In this save' : 'Not in this save',
            canJoin: free && !lead && !!row.conversation && (joined || members.length < MAX_CHORUS),
            canLead: free && !lead && !waiting,
            newer: free && !waiting && item.revision_id > applied,
        };
    };

    // Chorus writes run one after another, because each needs the revision the previous one returned.
    let queue = Promise.resolve();
    const writeGroup = async (key, change) => {
        const row = library.rosters.find(entry => entry.playthrough_id === key);
        if (!bound(row) || !row.conversation) return 'This save cannot be changed here yet.';
        const now = row.conversation;
        const leave = change.leave ?? [];
        const included = change.clear ? [] : [...new Set([...(now.included ?? []), ...(change.join ?? [])])].filter(id => !leave.includes(id));
        if (included.length > MAX_CHORUS) return 'A chorus holds ' + MAX_CHORUS + ' narrators. Take some out first.';
        const next = {included, chance: change.chance ?? now.chance ?? 15, limit: change.limit ?? now.limit ?? 2, automatic: change.automatic ?? now.automatic ?? 'lead'};
        try {
            const answer = await post('/conversation', {...next, playthrough_id: row.playthrough_id, state_id: row.state_id, revision: now.revision});
            // A refresh may have replaced the rosters meanwhile.
            const current = library.rosters.find(entry => entry.playthrough_id === key && entry.state_id === row.state_id);
            if (current) current.conversation = {...next, revision: answer.revision};
            return '';
        } catch (error) {
            if (signal.aborted) return '';
            if (error.unknown || error.status === 409) await load();
            return error.unknown ? 'The server did not confirm the change. The page shows what is saved now.' : error.message;
        }
    };
    const saveGroup = change => {
        const key = roster()?.playthrough_id;
        const result = queue.then(() => writeGroup(key, change)).then(problem => {
            if (signal.aborted) return '';
            status(line, problem ? 'Not saved: ' + problem : '', problem ? 'error' : 'status');
            draw();
            editor.follow();
            return problem;
        });
        queue = result.catch(() => {});
        return result;
    };
    const saveDynamicProfile = async (definitionId, enabled, fields, revision) => {
        const row = roster();
        if (!bound(row)) return {error: 'Play a save with private narrators first.'};
        try {
            const answer = await post('/dynamic-profile', {
                playthrough_id: row.playthrough_id,
                state_id: row.state_id,
                definition_id: definitionId,
                enabled: Boolean(enabled),
                fields,
                revision: Number.isInteger(revision) ? revision : 0,
            });
            if (signal.aborted) return {error: ''};
            const current = library.rosters.find(entry => entry.playthrough_id === row.playthrough_id && entry.state_id === row.state_id);
            if (current) {
                current.dynamic_profiles = {...(current.dynamic_profiles ?? {}), [definitionId]: {
                    enabled: answer.enabled === true,
                    fields: Array.isArray(answer.fields) ? answer.fields : [],
                    revision: Number(answer.revision) || 1,
                }};
            }
            editor.follow();
            return {error: '', saved: answer};
        } catch (error) {
            if (signal.aborted) return {error: ''};
            if (error.unknown || error.status === 409) await load();
            return {error: error.unknown ? 'The server did not confirm the change. The page shows what is saved now.' : error.message};
        }
    };
    const offer = async (item, revision, change) => {
        const row = roster();
        try {
            await post('/' + encodeURIComponent(item.definition_id) + '/offer',
                {playthrough_id: row.playthrough_id, state_id: row.state_id, revision_id: revision, switch: change});
            if (signal.aborted) return;
            toast('Sent. Use /narrator accept or /narrator decline in game.');
            await load();
        } catch (error) {
            if (signal.aborted) return;
            const problem = (error.unknown ? 'The server did not confirm the offer.' : error.message) + ' Refresh the page before trying again.';
            status(line, problem, 'error');
            if (editor.item()) editor.note(problem);
            draw();
        }
    };

    // ---- Cards ------------------------------------------------------------------------------------------------------------

    const shows = key => $(`[data-show="${key}"]`).checked;
    const matches = item => {
        const at = standing(item);
        const profile = $('[data-profile-filter]').value;
        if (!!item.retired !== shows('retired')) return false;
        if (letter && !item.name.trim().toUpperCase().startsWith(letter)) return false;
        if (profile && String(item.profile_id ?? 'default') !== profile) return false;
        if (shows('lead') && !at.lead) return false;
        if (shows('chorus') && !at.joined && !(at.lead && !item.builtIn)) return false;
        if (shows('builtin') && !item.builtIn) return false;
        if (shows('created') && item.builtIn) return false;
        if (shows('voice') && !item.voice) return false;
        if (!query) return true;
        const text = everywhere ? [item.name, item.definition_id, item.voice, profileLabel(item), item.personality, item.background, item.style, item.object_hint,
            item.behaviour?.prompt_head, item.behaviour?.goals].join('\n') : item.name;
        return text.toLowerCase().includes(query);
    };
    const selectable = item => !item.builtIn && !item.retired && find(item.definition_id) !== null;
    const CONTROLS = '.nr-foot, .nr-pick, a, button, input, label, select';
    const card = item => {
        const id = item.definition_id;
        const at = standing(item);
        const opens = find(id) !== null;
        const open = event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
            event.preventDefault();
            navigate(id);
        };
        const opener = (attrs, text) => on(h('a', {href: link(item), ...attrs}, text), 'click', open);
        const field = (label, value) => h('div', {}, h('span', {class: 'synth-muted', text: label + ': '}), value);
        const button = (key, text, title, label, revision, change) => on(h('button', {type: 'button', class: 'btn-sm', text, title, 'data-key': key + id, 'aria-label': label}), 'click', event => {
            event.currentTarget.disabled = true;
            offer(item, revision, change);
        });
        let pick = null;
        if (selectable(item)) {
            pick = h('input', {type: 'checkbox', 'data-key': 'pick-' + id, 'aria-label': 'Select ' + item.name});
            pick.checked = picked.has(id);
            on(pick, 'change', () => {
                if (pick.checked) picked.add(id);
                else picked.delete(id);
                draw();
            });
        }
        const foot = h('div', {class: 'nr-foot'});
        const state = (text, muted = true, title = null) => foot.append(h('span', {class: 'nr-state' + (muted ? ' is-muted' : ''), text, title}));
        if (item.retired) state('Retired');
        else if (at.lead) state('Lead Voice', false);
        else if (item.builtIn) state('Shared settings');
        else if (item.scope === 'object') state('Legacy · rev ' + item.revision_id);
        else if (!at.applied) state('Not in this save', true, 'In game, use /narrator select ' + item.name);
        else {
            const box = h('input', {type: 'checkbox', disabled: !at.canJoin, 'data-key': 'join-' + id});
            box.checked = at.joined;
            on(box, 'change', () => { box.disabled = true; saveGroup({[box.checked ? 'join' : 'leave']: [id]}); });
            foot.append(h('label', {class: 'nr-state', title: at.canJoin ? null : at.note}, box, ' In the chorus'));
            if (at.canLead) foot.append(button('lead-', 'Make active', 'Asks in game. Answer with /narrator accept', 'Make ' + item.name + ' the lead voice', at.applied, true));
        }
        if (at.newer) {
            foot.append(button('send-', 'Send rev ' + item.revision_id, 'This save uses revision ' + at.applied + '. Answer with /narrator accept',
                'Send revision ' + item.revision_id + ' of ' + item.name + ' to the game', item.revision_id, false));
        }
        const readOnly = !!item.retired || item.scope === 'object';
        if (opens) foot.append(opener({class: 'button btn-sm', 'data-key': 'edit-' + id, 'aria-label': (readOnly ? 'View ' : 'Edit ') + item.name}, readOnly ? 'View' : 'Edit'));
        const node = h('article', {class: 'nr-card' + (at.lead ? ' is-active' : '') + (picked.has(id) ? ' is-picked' : '') + (item.retired ? ' is-retired' : '') + (opens ? ' is-openable' : '')},
            pick ? h('label', {class: 'nr-pick'}, pick) : null,
            h('h3', {}, opens ? opener({'data-key': 'name-' + id}, item.name) : item.name), h('div', {class: 'nr-divider'}),
            h('div', {class: 'nr-body'},
                h('div', {class: 'nr-fields'}, field('Profile', profileLabel(item)), field('Voice', item.voice || 'Connector default'),
                    item.scope === 'object' ? field('Object', item.object_hint || 'Any') : field('Status', [at.text, at.pending].filter(Boolean).join(' · ')),
                    item.builtIn ? h('div', {}, h('span', {class: 'synth-pill nr-chip', title: 'Comes with SYNTH', text: 'Built-In'})) : null,
                    h('div', {class: 'nr-excerpt synth-muted', text: String(item.personality).trim() || String(item.style).trim()})),
                h('span', {class: 'nr-portrait', 'aria-hidden': 'true', text: SynthUi.narratorInitial(item.name)})),
            foot);
        if (opens) {
            // A press on a control that is released outside it can send the click to the card.
            let onControl = false;
            node.addEventListener('pointerdown', event => { if (event.isPrimary) onControl = !!event.target.closest(CONTROLS); }, true);
            on(node, 'click', event => {
                if (event.defaultPrevented || onControl || event.target.closest(CONTROLS) || window.getSelection()?.toString()) return;
                open(event);
            });
        }
        return node;
    };

    const chosen = () => library.narrators.filter(item => picked.has(item.definition_id));
    // Redraws everything that depends on the library, the save, the filters or the selection.
    const draw = () => {
        picked.forEach(id => { if (!library.narrators.some(item => item.definition_id === id)) picked.delete(id); });
        const all = items();
        const rank = item => (standing(item).lead ? 0 : item.builtIn ? 1 : 2);
        shown = all.filter(matches).sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name));
        const objects = shown.filter(item => item.scope === 'object');
        cards.replaceChildren(...shown.filter(item => item.scope !== 'object').map(card));
        objectCards.replaceChildren(...objects.map(card));
        $('[data-objects]').hidden = objects.length === 0;
        $('[data-none]').hidden = shown.length > 0;
        const total = all.filter(item => !!item.retired === shows('retired')).length;
        $('[data-count]').replaceChildren('Showing ', h('strong', {text: String(shown.length)}), ' of ', h('strong', {text: String(total)}), total === 1 ? ' narrator' : ' narrators',
            library.ready && !library.rosters.length ? '. No save uses private narrators yet. Add one in game with /narrator select.' : '');

        const selection = chosen();
        $('[data-bulk]').hidden = selection.length === 0;
        $('[data-count]').hidden = selection.length > 0;
        $('[data-bulk-count]').textContent = selection.length + ' selected';
        $('[data-bulk-join]').disabled = working || !selection.some(item => standing(item).canJoin && !standing(item).joined);
        $('[data-bulk-leave]').disabled = working || !selection.some(item => standing(item).canJoin && standing(item).joined);
        $('[data-bulk-retire]').disabled = working;
        const listed = shown.filter(selectable);
        $('[data-select-all]').textContent = listed.length > 0 && listed.every(item => picked.has(item.definition_id)) ? 'Clear selection' : 'Select all shown';
        $('[data-select-all]').disabled = listed.length === 0;

        if (lastKey && !editor.item() && document.activeElement === document.body) {
            const again = key => root.querySelector(`[data-key="${CSS.escape(key)}"]:not(:disabled)`);
            (again(lastKey) ?? again(lastKey.replace(/^[a-z]+-/, 'edit-')) ?? $('#nr-library-title')).focus({preventScroll: true});
        }
    };
    // The toolbar parts that come from the library: the save picker, the profile choices and the Retired pill.
    const drawTools = () => {
        const row = roster();
        const many = library.rosters.length > 1;
        const played = entry => 'last played ' + SynthUi.formatLocalTime(entry.updated_at);
        $('[data-save-picker]').hidden = !row;
        picker.hidden = !many;
        $('[data-save-name]').hidden = many;
        if (row) {
            picker.replaceChildren(...library.rosters.map(entry => h('option', {value: entry.playthrough_id, text: saveName(entry) + ' · ' + played(entry)})));
            picker.value = row.playthrough_id;
            $('[data-save-name]').textContent = saveName(row);
            $('[data-save-name]').title = 'Save ' + row.playthrough_id + ', ' + played(row);
        }
        const choice = $('[data-profile-filter]');
        const before = choice.value;
        const used = new Map(items().map(item => [String(item.profile_id ?? 'default'), profileLabel(item)]));
        choice.replaceChildren(h('option', {value: '', text: 'All Profiles'}), ...[...used].sort((a, b) => a[1].localeCompare(b[1])).map(([value, text]) => h('option', {value, text})));
        choice.value = used.has(before) ? before : '';
        const retired = $('[data-show="retired"]');
        retired.parentElement.hidden = library.retired.length === 0;
        if (!library.retired.length) retired.checked = false;
        retired.nextElementSibling.textContent = 'Retired (' + library.retired.length + ')';
    };

    // Reads the library again. Only the newest read is shown.
    const load = async () => {
        const mine = ++version;
        try {
            const answer = await api.json(url.root('/narrator/private'), {signal});
            if (signal.aborted || mine !== version) return;
            library = answer;
        } catch (error) {
            if (signal.aborted || mine !== version) return;
            status(line, error.message || 'The private narrators could not be read.', 'error');
            if (!started) { drawTools(); draw(); }
            return;
        }
        $('[data-new]').disabled = $('[data-import]').disabled = !library.ready;
        drawTools();
        draw();
        if (!library.ready) status(line, 'Private narrator tables are not installed yet. Run the database update, then reload this page.');
        else if (!started) status(line, '');
        const open = editor.item();
        if (open && !open.isNew && !open.builtIn) editor.sync(find(open.definition_id));
        editor.follow();
    };

    // ---- Opening and closing the editor -----------------------------------------------------------------------------------

    const openId = () => (editor.item()?.isNew ? 'new' : editor.item()?.definition_id ?? null);
    // Puts the open record in the address and keeps the chosen save.
    const address = (id, replace = false) => {
        const next = new URL(location.href);
        if (id) next.searchParams.set('narrator_definition', id);
        else next.searchParams.delete('narrator_definition');
        if (next.href !== location.href) history[replace ? 'replaceState' : 'pushState'](history.state, '', next);
    };
    const reveal = (target, prefill, note) => {
        const before = openId();
        if (target === 'new') {
            editor.show({name: '', voice: '', personality: '', background: '', style: '', profile_id: null, ...prefill, isNew: true, retired: false, definition_id: null}, {draft: !!prefill, note});
        } else {
            editor.show(target ? find(target) : null);
        }
        if (!target && before) (root.querySelector(`[data-key="${CSS.escape('edit-' + before)}"]`) ?? $('#nr-library-title')).focus({preventScroll: true});
    };
    const mayLeave = () => !editor.busy() && (!editor.dirty() || window.confirm('Discard unsaved narrator changes?'));
    // target: a definition ID, 'builtin', 'new', or null to close.
    const navigate = (target, prefill, note) => {
        if (!mayLeave()) return;
        address(target);
        reveal(target, prefill, note);
    };
    const requested = () => {
        const wanted = new URLSearchParams(location.search).getAll('narrator_definition');
        return wanted.length > 1 ? 'invalid' : wanted[0] || null;
    };
    const openRequested = () => {
        const wanted = requested();
        const usable = wanted === null || (wanted === 'new' ? library.ready : find(wanted) !== null);
        reveal(usable ? wanted : null);
        if (!usable) status(line, 'This narrator link is invalid or unavailable. Choose a narrator or create one.', 'error');
    };
    window.addEventListener('popstate', () => {
        if (!started || requested() === openId()) return;
        if (mayLeave()) openRequested();
        else address(openId());
    }, {signal});

    // ---- Import, export and retire -----------------------------------------------------------------------------------------

    const exportItems = list => {
        const exportable = list.filter(item => item.scope !== 'object');
        if (!exportable.length) {
            toast('Legacy talking objects cannot be exported. Manage talking objects as Item NPCs under SYNTH NPCs.');
            return;
        }
        const narrators = exportable.map(item => ({name: item.name, personality: item.personality, background: item.background, style: item.style, voice: item.voice,
            profile: library.profiles.find(profile => profile.id === item.profile_id)?.label ?? null,
            narrator_actions_enabled: item.narrator_actions_enabled, behaviour: {...item.behaviour}}));
        const blob = URL.createObjectURL(new Blob([JSON.stringify({format: 'synth-narrators', version: 1, narrators}, null, 2)], {type: 'application/json'}));
        const name = list.length === 1 ? list[0].name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') : '';
        h('a', {href: blob, download: (name || 'narrators') + '.json'}).click();
        setTimeout(() => URL.revokeObjectURL(blob), 1000);
    };
    const importFile = async source => {
        if (source.size > MAX_FILE) throw new Error('This file is too large to be a narrator export.');
        let data = null;
        try { data = JSON.parse(await source.text()); } catch { /* Reported below. */ }
        const list = data?.format === 'synth-narrators' && data.version === 1 && Array.isArray(data.narrators) ? data.narrators : [];
        if (!list.length || list.some(entry => entry === null || typeof entry !== 'object')) throw new Error('This file is not a narrator export.');
        if (list.some(entry => typeof entry.name !== 'string' || !entry.name.trim())) throw new Error('A narrator in this file has no name.');
        if (list.some(entry => entry.scope === 'object')) throw new Error('Talking objects have been retired in favour of Item NPCs.');
        if (list.length === 1) {
            // One narrator opens as a draft to review. Nothing is stored until it is created.
            const [entry] = list;
            const text = Object.fromEntries(['name', 'voice', 'personality', 'background', 'style'].map(key => [key, typeof entry[key] === 'string' ? entry[key] : '']));
            const found = library.profiles.filter(profile => profile.label === entry.profile);
            navigate('new', {...text, scope: 'narrator', profile_id: found.length === 1 ? found[0].id : null,
                narrator_actions_enabled: entry.narrator_actions_enabled !== false, behaviour: entry.behaviour && typeof entry.behaviour === 'object' ? entry.behaviour : {}},
            'Check this narrator, then create it.' + (entry.profile && found.length !== 1 ? ' This server has no single profile called ' + entry.profile + ', so Server Default is chosen.' : ''));
            return;
        }
        const names = list.slice(0, 8).map(entry => entry.name.trim()).join(', ') + (list.length > 8 ? ' and ' + (list.length - 8) + ' more' : '');
        if (!window.confirm('Create ' + list.length + ' narrators from this file?\n\n' + names)) return;
        const answer = await post('/import', {file: data});
        if (signal.aborted) return;
        toast('Created ' + answer.created.length + ' narrators.');
        await load();
        if (answer.unmatched.length) status(line, 'No matching profile on this server for ' + answer.unmatched.join(', ') + '. They use Server Default.');
    };
    // Retires one after another, and names each narrator that was refused.
    const retire = async list => {
        if (working || !list.length) return;
        const one = list.length === 1;
        if (!window.confirm((one ? 'Retire ' + list[0].name + '?' : 'Retire ' + list.length + ' narrators?\n\n' + list.map(item => item.name).join(', '))
            + '\n\nIt is hidden here and cannot join another save. Older saves keep the revision they already use.')) return;
        working = true;
        draw();
        const failed = [];
        for (const item of list) {
            try {
                await post('/' + encodeURIComponent(item.definition_id) + '/retire', {expected_revision: item.revision_id});
                if (openId() === item.definition_id) { address(null); reveal(null); }
            } catch (error) {
                if (signal.aborted) return;
                failed.push(item.name + ': ' + (error.unknown ? 'the server did not confirm it' : error.message));
            }
        }
        working = false;
        await load();
        if (signal.aborted) return;
        if (!editor.item() && document.activeElement === document.body) $('#nr-library-title').focus({preventScroll: true});
        if (list.length > failed.length) toast(one ? 'Retired ' + list[0].name + '.' : 'Retired ' + (list.length - failed.length) + ' narrators.');
        if (failed.length) {
            status(line, 'Not retired: ' + failed.join('; '), 'error');
            if (editor.item()) editor.note('Not retired: ' + failed.join('; '));
        }
    };

    // ---- Controls --------------------------------------------------------------------------------------------------------------

    const editor = SynthUi.narratorEditor(ctx, {
        get profiles() { return profiles; },
        get dynamicFields() { return dynamicFields; },
        library: () => library, shared: () => shared, roster, saveName, standing, canEditSave: () => bound(roster()) && !!roster().conversation,
        post, saveGroup, saveDynamicProfile, offer, link, navigate, exportItems, retire,
        saved: async id => { address(id, true); await load(); },
        sharedSaved: settings => {
            shared = settings;
            drawTools();
            draw();
            editor.show(builtIn(), {keep: true});
        },
    });

    document.addEventListener('pointerdown', () => { lastKey = null; }, {signal, capture: true});
    on(root, 'focusin', event => { lastKey = event.target.dataset.key ?? null; });
    on($('[data-new]'), 'click', () => navigate('new'));
    on($('[data-refresh]'), 'click', async event => {
        const button = event.currentTarget;
        button.disabled = true;
        status(line, '');
        await load();
        button.disabled = false;
        if (document.activeElement === document.body) button.focus();
    });
    on($('[data-import]'), 'click', () => file.click());
    on(file, 'change', async () => {
        const [source] = file.files;
        file.value = '';
        if (!source || working) return;
        working = $('[data-import]').disabled = true;
        status(line, '');
        try {
            await importFile(source);
        } catch (error) {
            if (!signal.aborted) status(line, error.unknown ? 'The server did not confirm the import. Press Refresh to see what was created.' : error.message, 'error');
        } finally {
            working = $('[data-import]').disabled = false;
            draw();
        }
    });
    on(picker, 'change', () => {
        playthrough = picker.value;
        const next = new URL(location.href);
        next.searchParams.set('playthrough', playthrough);
        history.replaceState(history.state, '', next);
        draw();
    });
    root.querySelectorAll('[data-letter]').forEach((button, i, buttons) => on(button, 'click', () => {
        letter = button.dataset.letter;
        buttons.forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        draw();
    }));
    on($('.nr-pills'), 'change', draw);
    const search = () => {
        query = $('[data-search]').value.trim().toLowerCase();
        everywhere = $('[data-search-all]').checked;
        draw();
    };
    on($('[data-search-form]'), 'submit', event => { event.preventDefault(); search(); });
    on($('[data-search-all]'), 'change', search);
    // The box's own clear button shows everything again.
    on($('[data-search]'), 'search', search);
    on($('[data-select-all]'), 'click', () => {
        const ids = shown.filter(selectable).map(item => item.definition_id);
        const every = ids.every(id => picked.has(id));
        ids.forEach(id => { if (every) picked.delete(id); else picked.add(id); });
        draw();
    });
    on($('[data-bulk-clear]'), 'click', () => { picked.clear(); draw(); $('[data-select-all]').focus(); });
    on($('[data-bulk-export]'), 'click', () => exportItems(chosen()));
    on($('[data-bulk-retire]'), 'click', () => retire(chosen()));
    for (const key of ['join', 'leave']) {
        on($(`[data-bulk-${key}]`), 'click', async () => {
            const ids = chosen().filter(item => standing(item).canJoin && standing(item).joined === (key === 'leave')).map(item => item.definition_id);
            working = true;
            draw();
            const problem = await saveGroup({[key]: ids});
            working = false;
            if (signal.aborted) return;
            draw();
            if (document.activeElement === document.body) (root.querySelector('[data-bulk] button:not(:disabled)') ?? $('[data-select-all]')).focus();
            if (!problem) toast(ids.length + (ids.length === 1 ? ' narrator ' : ' narrators ') + (key === 'join' ? 'joined' : 'left') + ' the chorus.');
        });
    }

    (async () => {
        try {
            const [settings, list] = await Promise.all([
                api.json(url.root('/narrator/settings'), {signal}),
                api.json(url.edit('/profile') + '?limit=500&order=id', {signal}),
            ]);
            shared = settings.settings;
            dynamicFields = settings.dynamic_fields ?? [];
            profiles = list.items ?? [];
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The narrator could not be read.', 'error');
            return;
        }
        $('[data-library]').hidden = false;
        await load();
        if (signal.aborted) return;
        started = true;
        openRequested();
    })();

    return guard(() => editor.dirty() || editor.busy() || working);
});
