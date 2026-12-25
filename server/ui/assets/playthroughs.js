/**
 * Manage Saves (templates/control-playthroughs.twig): the saved playthrough profiles from the read-only edit API
 * (GET /api/v1/edit/playthrough-profile), newest game time first, with the active one marked, and the live event count
 * from GET /api/v1/home/summary. Runtime counts use a separate inactive ID from GET /api/v1/control/playthrough-impact.
 * After a count read, "Delete this playthrough's data…" opens a dialog that needs DELETE and the ID's first 8 characters,
 * then POSTs /api/v1/control/playthrough-delete with the counts' digest (the server refuses changed counts), and shows the
 * rows deleted and the safety backup's name.
 * Copies, Recovery and Other Timelines come from POST /api/v1/control/timeline. Deleting copies is reviewed on the server and
 * only moves them to Recovery.
 */
SynthUi.page('playthroughs', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const csrf = root.dataset.csrf || '';
    const stats = root.querySelector('[data-stats]');
    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        const text = String(value).trim();
        if (!text) return '';
        const iso = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/.exec(text);
        const date = iso ? new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00') : `${iso[1]}T${iso[2]}Z`) : new Date(text);
        if (Number.isNaN(date.getTime())) return text;
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);

    const details = root.querySelector('[data-impact] details');
    // The save picker and its status sit in Make A Copy; copy tools and Delete A Save share the friendly labels.
    const picker = root.querySelector('[data-impact-id]');
    const more = root.querySelector('[data-impact-more]');
    const message = root.querySelector('[data-impact-status]');
    const sdStatus = details.querySelector('[data-sd-status]');
    const sdEmpty = details.querySelector('[data-sd-empty]');
    const sdRegion = details.querySelector('[data-sd-region]');
    const sdRows = details.querySelector('[data-sd-rows]');
    const sdMore = details.querySelector('[data-sd-more]');
    const endpoint = url.root('/control/playthrough-impact');
    const labels = {
        "runtime_session": "Session bindings",
        "runtime_context": "Context snapshots",
        "actor_identity": "Actor identities",
        "npc": "Scoped NPC profiles",
        "npc_history": "Scoped NPC revisions",
        "npc_runtime_actor": "Runtime actors",
        "npc_schedule": "Schedules",
        "npc_place": "NPC places",
        "npc_task": "NPC tasks",
        "ai_quest": "AI quests",
        "ai_quest_activation": "Quest activations",
        "quest_milestone": "Quest milestones",
        "location_state": "Location states",
        "bgl_enrollment": "Background Life enrollments",
        "bgl_position": "Background Life positions",
        "bgl_npc_rule": "Background Life rules",
        "worldknowledge_fact": "World knowledge facts",
        "worldknowledge_acquaintance": "Acquaintances",
        "plugin_manifest_revision": "Plugin manifests",
        "save_point": "Save points"
    };
    const panel = root.querySelector('[data-timeline]');
    if (!panel?.querySelector('[data-history]') || !panel.querySelector('[data-branch]')) {
        status(panel?.querySelector('[data-status]') || message, 'Refresh the page to load the updated archive controls.', 'error');
        details.inert = true;
        return;
    }
    let revision = 0;
    // The last count read: the only playthrough the copy tools may act on.
    let checked = null;
    // Friendly save labels keyed by playthrough_id, loaded from POST /api/v1/control/timeline {action: 'save_labels'}.
    const saveLabels = new Map();
    const saveNameOf = id => {
        const key = String(id || '');
        const entry = saveLabels.get(key);
        if (entry && typeof entry.label === 'string' && entry.label.trim() !== '') return entry.label.trim();
        return key ? 'Save ' + key.slice(0, 8) : 'Save';
    };
    const saveFullOf = id => {
        const key = String(id || '');
        const entry = saveLabels.get(key);
        if (!entry) return key ? 'Save ' + key.slice(0, 8) : 'Save';
        const parts = [entry.label || ('Save ' + key.slice(0, 8))];
        if (entry.label_detail) parts.push(entry.label_detail);
        return parts.join(' · ') + (entry.active ? ' (playing now)' : '');
    };
    const refreshPickerLabels = () => {
        for (const option of picker.options) {
            if (!option.value) continue;
            option.textContent = saveFullOf(option.value);
            option.title = 'Save ID ' + option.value;
        }
    };

    // Discard late replies after another selection or a refresh.
    async function inspect(mode) {
        const current = ++revision;
        const paging = mode === 'more' && document.activeElement === more;
        checked = null;
        resetTimeline();
        if (mode === 'refresh') {
            picker.replaceChildren();
            more.hidden = true;
        }
        const id = picker.value;
        if (mode === 'read' && !id) {
            more.disabled = false;
            status(message, 'Select a save.');
            return;
        }
        picker.disabled = mode !== 'read';
        more.disabled = true;
        status(message, mode === 'read' ? 'Checking inactivity and counting rows…' : 'Loading inactive saves…');
        try {
            const query = mode === 'read' ? '?id=' + encodeURIComponent(id)
                : mode === 'more' ? '?after=' + encodeURIComponent(picker.lastElementChild.value) : '';
            const data = await api.json(endpoint + query, {signal});
            if (current !== revision || signal.aborted) return;
            if (mode === 'read') {
                if (data.id !== id || !Object.keys(labels).every(key => Number.isSafeInteger(data.counts?.[key]) && data.counts[key] >= 0)) {
                    throw new Error('Incomplete counts. Refresh the list.');
                }
                status(message, 'Ready for ' + saveNameOf(id) + '.');
                if (typeof data.digest === 'string') {
                    checked = {id, digest: data.digest, counts: data.counts};
                    updateTimelineButtons();
                }
            } else {
                if (mode === 'refresh' && data.ids.length) picker.append(h('option', {value: '', text: 'Choose a save'}));
                picker.append(...data.ids.filter(value => ![...picker.options].some(option => option.value === value))
                    .map(value => h('option', {value, text: saveFullOf(value), title: 'Save ID ' + value})));
                picker.value = '';
                more.hidden = !data.more;
                status(message, picker.options.length ? (picker.options.length - 1) + ' inactive saves loaded.' : 'No inactive sessions found.');
            }
        } catch (error) {
            if (current === revision && error?.name !== 'AbortError') {
                picker.value = '';
                status(message, error.message || 'Could not read playthroughs.', 'error');
            }
        } finally {
            if (current === revision) {
                picker.disabled = !picker.options.length;
                more.disabled = false;
                if (paging && !signal.aborted && document.activeElement === document.body) {
                    (more.hidden ? picker : more).focus();
                }
            }
        }
    }

    let deletableRevision = 0;
    let deletableAfter = '';
    const deletableList = [];
    const deletableDay = gamets => (Number.isFinite(Number(gamets)) && Number(gamets) >= 0 && gamets !== null
        ? 'Day ' + (Math.floor(Number(gamets) / 10000000) + 1) : 'Not saved yet');
    const deletablePlural = (n, one, many) => Number(n).toLocaleString() + ' ' + (Number(n) === 1 ? one : many);
    const renderDeletableTable = () => {
        sdRows.replaceChildren(...deletableList.map(save => {
            const label = save.label || saveNameOf(save.playthrough_id);
            const detail = typeof save.label_detail === 'string' ? save.label_detail.trim() : '';
            const removeBtn = h('button', {
                type: 'button',
                class: 'btn-danger',
                'aria-label': 'Delete ' + label + ' (' + save.short_id + ')',
                text: 'Delete…',
            });
            removeBtn.addEventListener('click', () => openDeleteForSave(save, removeBtn));
            return h('tr', {},
                h('th', {scope: 'row', class: 'synth-keep-case'},
                    h('span', {text: label, title: 'Save ID ' + save.short_id}),
                    save.empty ? h('span', {class: 'synth-pill sd-empty', text: 'Empty'}) : '',
                    detail ? h('div', {class: 'sd-detail', text: detail}) : ''),
                h('td', {}, save.last_played_at ? h('time', {class: 'control-time', datetime: save.last_played_at, title: save.last_played_at, text: formatLocalTime(save.last_played_at)}) : '—'),
                h('td', {text: deletableDay(save.last_gamets)}),
                h('td', {text: deletablePlural(save.events, 'event', 'events') + ', ' + deletablePlural(save.memories, 'memory', 'memories') + ', ' + deletablePlural(save.diaries, 'diary entry', 'diary entries')}),
                h('td', {text: Number(save.save_points || 0).toLocaleString()}),
                h('td', {}, removeBtn));
        }));
        sdRegion.hidden = deletableList.length === 0;
        sdEmpty.hidden = deletableList.length > 0;
    };
    async function loadDeletable(append = false) {
        const current = ++deletableRevision;
        if (!append) {
            deletableList.length = 0;
            deletableAfter = '';
            sdRows.replaceChildren();
            sdRegion.hidden = true;
            sdEmpty.hidden = true;
            sdMore.hidden = true;
        }
        sdMore.disabled = true;
        status(sdStatus, 'Loading saves…');
        try {
            const query = append && deletableAfter ? '?after=' + encodeURIComponent(deletableAfter) : '';
            const data = await api.json(endpoint + query, {signal});
            if (current !== deletableRevision || signal.aborted) return;
            const incoming = Array.isArray(data.saves) ? data.saves : [];
            const seen = new Set(deletableList.map(item => item.playthrough_id));
            for (const save of incoming) {
                if (!seen.has(save.playthrough_id)) {
                    deletableList.push(save);
                    seen.add(save.playthrough_id);
                }
            }
            if (Array.isArray(data.ids) && data.ids.length) {
                deletableAfter = data.ids[data.ids.length - 1];
            }
            sdMore.hidden = !data.more;
            status(sdStatus, '');
            renderDeletableTable();
        } catch (error) {
            if (current === deletableRevision && error?.name !== 'AbortError') {
                status(sdStatus, error.message || 'Saves could not be loaded.', 'error');
            }
        } finally {
            if (current === deletableRevision) sdMore.disabled = false;
        }
    }
    details.addEventListener('toggle', () => {
        if (details.open) loadDeletable(false);
        else deletableRevision++;
    });
    sdMore.addEventListener('click', () => loadDeletable(true));
    picker.addEventListener('change', () => inspect('read'));
    more.addEventListener('click', () => inspect('more'));
    root.querySelector('[data-impact-refresh]').addEventListener('click', () => inspect('refresh'));

    const field = key => panel.querySelector('[data-' + key + ']');
    const snapshotButton = field('snapshot');
    const work = field('work');
    const makeSection = work.parentElement;
    const name = field('name');
    const feedback = field('status');
    const lines = field('lines');
    const catalogue = new Map();
    // The copy the review and the reply list are about: a Copies row, or a timeline's bookmark.
    let chosen = null;
    let reviewed = null;
    let unconfirmed = null;
    let reviewRevision = 0;
    let readRevision = 0;
    let reading = false;
    let after = '';
    let saving = false;

    // Keep confirmation unavailable until the selected source finishes loading.
    function updateTimelineButtons() {
        snapshotButton.disabled = !checked || saving || reading;
        for (const button of panel.querySelectorAll('[data-act]')) button.disabled = saving || reading;
        field('history').disabled = field('branch').disabled = field('state').disabled = !checked || saving || reading;
    }

    // Show the review, its answer and any replies in the section that asked for them.
    const showWork = (home = makeSection) => { if (work.parentElement !== home) home.append(work); };
    const send = body => api.json(url.root('/control/timeline'), {method: 'POST', purpose: api.EDIT, signal, body: {csrf_token: csrf, ...body}});

    // A changed name or source invalidates both the visible confirmation and any late preview.
    function resetTimeline() {
        reviewRevision++;
        reviewed = null;
        field('review').hidden = true;
        field('verify').hidden = true;
        field('word').value = '';
        field('save').textContent = 'Save to new inactive archive';
        field('save').disabled = false;
        updateTimelineButtons();
        if (!reading) status(feedback, '');
    }

    // Ignore replies for a different selection. A commit always reports its destination.
    async function requestTimeline(body, receive, expected = null) {
        const read = body.action === 'catalogue' || body.action === 'read';
        const current = read ? ++readRevision : ++reviewRevision;
        const ownsReply = () => !signal.aborted && (body.action === 'commit' ||
            current === (read ? readRevision : reviewRevision));
        if (read) {
            reading = true;
            updateTimelineButtons();
        }
        status(feedback, 'Working…');
        try {
            const data = await send(body);
            if (!ownsReply()) return;
            if (body.action === 'commit') {
                const keys = expected.history ? ['events', 'oldEvents'] : expected.state ? ['locations', 'rules', 'oldLocations', 'oldRules'] : ['total'];
                if (expected.branch) keys.push('places', 'oldPlaces');
                if ((expected.history && (data.saveTag !== expected.saveTag || data.world !== expected.world)) || data.id !== expected.id || keys.some(key => !Number.isSafeInteger(data[key]) ||
                    data[key] < (expected.state ? 0 : 1) || data[key] !== expected[key])) {
                    throw new Error('Invalid archive receipt.');
                }
            }
            receive(data);
        } catch (error) {
            if (ownsReply()) {
                if (body.action === 'commit' && error.unknown !== false) {
                    unconfirmed = body.confirm.split(' ')[1];
                    status(feedback, 'Change unconfirmed. Use Refresh under Copies and check for ' + unconfirmed +
                        ' before retrying.', 'error');
                } else {
                    status(feedback, error.message || 'Refresh the archive list and try again.', 'error');
                }
            }
        } finally {
            if (read && ownsReply()) {
                reading = false;
                updateTimelineButtons();
            }
        }
    }

    // Copies stay discoverable even when there are no inactive runtime sessions left.
    const kindName = row => ({history: 'History bookmark', branch: 'Server branch', state: 'State copy'}[row.kind] || 'Transcript') +
        (!row.snapshot_id ? '' : row.kind === 'transcript' ? ' copy' : ' undo');
    const time = value => h('time', {class: 'control-time', datetime: value || '', title: value || '', text: formatLocalTime(value)});
    const saveCell = row => h('td', {}, h('span', {title: 'Save ID ' + row.source_scope, text: saveNameOf(row.source_scope)}));
    const nameCell = row => h('td', {}, h('strong', {text: row.label}), h('div', {class: 'synth-muted', text: kindName(row)}));
    function act(text, label, run, attributes = {}) {
        const button = h('button', {type: 'button', 'data-act': '', 'aria-label': text + ' ' + label, ...attributes, text});
        button.addEventListener('click', run);
        return button;
    }

    const MAX_PICKED = 50;
    const picked = new Set();
    const newest = () => [...catalogue.values()].sort((a, b) => String(b.created_at).localeCompare(String(a.created_at)));
    function showPicked() {
        const total = picked.size;
        field('picked').textContent = total ? total + ' of up to ' + MAX_PICKED + ' selected.' : 'No copies selected (up to ' + MAX_PICKED + ').';
        field('remove-picked').textContent = total ? 'Delete ' + total + ' selected ' + (total === 1 ? 'copy' : 'copies') + '…' : 'Delete Selected…';
        field('remove-picked').disabled = field('clear-picked').disabled = !total;
        const limit = Math.min(MAX_PICKED, newest().filter(row => !row.in_use).length);
        field('pick-all').disabled = !limit;
        field('pick-all').checked = limit > 0 && total >= limit;
        field('pick-all').indeterminate = total > 0 && total < limit;
        for (const box of panel.querySelectorAll('[data-pick]')) box.checked = picked.has(box.value);
    }
    function showCopies() {
        field('copies').replaceChildren(...newest().map(row => h('tr', {},
            h('td', {class: 'pt-copy-tick'}, h('input', {type: 'checkbox', 'data-pick': '', value: row.archive_id, disabled: !!row.in_use, 'aria-label': 'Select ' + row.label})),
            nameCell(row), saveCell(row), h('td', {}, time(row.created_at)),
            h('td', {}, h('div', {class: 'pt-copy-row-actions'},
                row.kind === 'transcript'
                    ? [act('Read', row.label, () => { chosen = row; lines.replaceChildren(); readArchive(0); }),
                        row.snapshot_id ? '' : act('Copy', row.label, () => { chosen = row; previewTimeline(true); })]
                    : act('Restore', row.label, () => openRestore(row, field('work-copies'))),
                row.in_use ? h('span', {class: 'synth-muted', text: 'In use by its save, so it cannot be deleted now.'})
                    : act('Delete', row.label, () => openRemove([row]), {class: 'btn-danger'}))))));
        field('copies-empty').hidden = catalogue.size > 0;
        field('copies-form').hidden = catalogue.size === 0;
        showPicked();
    }

    // A restore needs its save checked as inactive first. That also reads the counts for Delete A Save.
    async function openRestore(row, home) {
        if (saving || reading) return;
        chosen = row;
        lines.replaceChildren();
        field('next').hidden = true;
        showWork(home);
        if (checked?.id !== row.source_scope) {
            if (![...picker.options].some(option => option.value === row.source_scope)) {
                picker.insertBefore(h('option', {value: row.source_scope, text: row.source_scope}), picker.options[1] || null);
            }
            picker.value = row.source_scope;
            const reading = inspect('read');
            status(feedback, 'Checking that you are not playing this save…');
            await reading;
            if (signal.aborted || chosen !== row) return;
        }
        if (checked?.id !== row.source_scope) {
            status(feedback, 'This save cannot be changed now: ' + (message.textContent || 'it could not be checked.'), 'error');
            return;
        }
        previewState(true);
    }

    function listArchives(cursor) {
        resetTimeline();
        showWork(field('work-copies'));
        requestTimeline({action: 'catalogue', after: cursor}, data => {
            if (!cursor) {
                catalogue.clear();
                picked.clear();
                chosen = null;
                lines.replaceChildren();
                field('next').hidden = true;
            }
            for (const row of data.rows) {
                catalogue.set(row.archive_id, row);
                after = row.archive_id;
            }
            field('more').hidden = !data.more;
            showCopies();
            resetTimeline();
            let message = '';
            if (unconfirmed && catalogue.has(unconfirmed)) {
                message = 'Found saved copy ' + unconfirmed + '.';
                unconfirmed = null;
            } else if (unconfirmed) {
                message = 'Save still unconfirmed for ' + unconfirmed + '.';
            }
            status(feedback, message);
        });
    }

    // Render transcript text as text nodes only, with historical lane and version provenance.
    function readArchive(offset) {
        resetTimeline();
        const row = chosen;
        if (row?.kind !== 'transcript') return;
        showWork(field('work-copies'));
        requestTimeline({action: 'read', archive: row.archive_id, offset}, data => {
            for (const raw of data.entries) {
                const entry = JSON.parse(raw);
                lines.append(h('li', {text: ['Load ' + entry.load, entry.lane,
                    'Client ' + entry.client, 'Runtime ' + entry.runtime, 'Event ' + entry.event,
                    entry.frontier === null ? 'No context marker' : 'Context through ' + entry.frontier,
                    'Game ticks ' + entry.ticks, entry.delivery, entry.text].join(' · ')}));
            }
            field('next').hidden = !data.entries.length || lines.childElementCount >= Number(row.total);
            status(feedback, lines.childElementCount + ' of ' + row.total + ' replies' +
                (row.snapshot_id ? ' from snapshot ' + row.snapshot_id : ''));
        });
    }

    // Bind the displayed review to the source, name and server-generated destination.
    function previewTimeline(copy) {
        resetTimeline();
        showWork(copy ? field('work-copies') : makeSection);
        const source = copy ? chosen.source_scope : checked.id;
        const snapshot = copy ? chosen.archive_id : null;
        const label = name.value.trim() || (copy ? [...('Copy of ' + chosen.label)].slice(0, 64).join('') : '');
        if (!label) {
            status(feedback, 'Enter a name first.', 'error');
            name.focus();
            return;
        }
        requestTimeline({action: 'review', source, snapshot, label}, data => {
            reviewed = {id: data.id, total: data.total};
            status(feedback, (copy ? 'Copy snapshot ' + snapshot : 'Snapshot') + ' from ' + source +
                ' as “' + label + '” · ' + data.total + ' replies across ' + data.loads +
                ' loads (' + (data.total - data.vr) + ' flat, ' + data.vr + ' VR) · New inactive archive ' + reviewed.id);
            field('review').hidden = false;
            field('save').focus();
        });
    }
    // A restore always creates a named undo copy in the same transaction.
    function previewState(restore, branch = false, history = false) {
        resetTimeline();
        const source = checked?.id;
        const snapshot = restore ? chosen.archive_id : null;
        const label = name.value.trim() || (restore ? [...('Before ' + chosen.label)].slice(0, 64).join('') : '');
        if (!restore) showWork();
        if (!source || (restore && chosen.source_scope !== source)) return;
        if (!label) {
            status(feedback, 'Enter a name first.', 'error');
            name.focus();
            return;
        }
        if (restore) branch = chosen.kind === 'branch';
        if (restore) history = chosen.kind === 'history';
        requestTimeline({...(history ? {worlds: 3} : {}), action: history ? 'history' : branch ? 'branch' : 'state', source, snapshot, label}, data => {
            const counts = history ? [data.events, data.oldEvents] : [data.locations, data.oldLocations, data.rules, data.oldRules];
            if (branch) counts.push(data.places, data.oldPlaces);
            if (typeof data.id !== 'string' || !/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(data.id)
                || (history && (typeof data.world !== 'boolean' || typeof data.observations !== 'boolean' || !/^[a-f0-9]{8}$/.test(data.saveTag)))
                || data.id === snapshot || !counts.every(n => Number.isSafeInteger(n) && n >= 0 && n <= 10000)) {
                throw new Error('Invalid server state review.');
            }
            reviewed = {...data, state: true, restore, branch, history};
            const summary = data.locations + ' locations and ' + data.rules + ' NPC rules' +
                (branch ? ' and ' + data.places + ' remembered places on this saved context' : '');
            if (history) {
                status(feedback, 'Save ' + data.saveTag + '. ' + (restore
                    ? 'Use history from ' + snapshot + ' on future loads of this save. Previous selection (' + data.oldEvents +
                        ' events in its history) saved as undo '
                    : 'Bookmark this load for ' + source + ' as ') + label + ' / ' + data.id +
                    '. Target history contains ' + data.events + ' events through its frozen context. ' +
                    (data.world
                        ? (restore ? 'Resume this world on load. ' : 'Copy the current world. ') +
                            'Location flags, named map places, Background Life rules, NPC places, schedules, tasks, errand scripts, quest progress and native memory batches stay separate. ' +
                            (data.observations ? 'Runtime actors, sampled positions, faction observations, acquaintances, facts, rumors and death tallies also stay separate. '
                                : 'This older world shares runtime actors, positions, factions and world knowledge with the original save. ') +
                            'Switching interrupts active errands. Changes persist between visits.'
                        : 'Use the original save’s world on load. No separate world was recorded.'));
            } else status(feedback, restore
                ? 'Replace ' + source + ' (' + data.oldLocations + ' locations and ' + data.oldRules +
                    ' NPC rules' + (branch ? ' and ' + data.oldPlaces + ' remembered places' : '') + ') with ' + summary + ' from ' + snapshot + '. Undo copy “' + label + '” · ' + data.id
                : 'Copy ' + summary + ' from ' + source + ' as “' + label + '” · ' + data.id);
            field('review').hidden = false;
            field('verify').hidden = !restore;
            field('save').disabled = restore;
            field('save').textContent = restore ? 'Restore and save undo copy' : history ? 'Save history bookmark' : (branch ? 'Save server branch' : 'Save state copy');
            field(restore ? 'word' : 'save').focus();
        });
    }
    field('history').addEventListener('click', () => previewState(false, false, true));
    field('branch').addEventListener('click', () => previewState(false, true));
    field('state').addEventListener('click', () => previewState(false));
    field('word').addEventListener('input', () => {
        if (reviewed?.restore) field('save').disabled = field('word').value !== 'RESTORE';
    });
    name.addEventListener('input', resetTimeline);
    field('copies').addEventListener('change', event => {
        const box = event.target;
        if (!box.matches('[data-pick]')) return;
        if (box.checked && picked.size >= MAX_PICKED) {
            status(feedback, 'Up to 50 copies can be deleted at once. Delete or clear some of the selection first.', 'error');
        } else if (box.checked) picked.add(box.value);
        else picked.delete(box.value);
        showPicked();
    });
    field('pick-all').addEventListener('change', event => {
        picked.clear();
        if (event.target.checked) newest().filter(row => !row.in_use).slice(0, MAX_PICKED).forEach(row => picked.add(row.archive_id));
        showPicked();
    });
    field('clear-picked').addEventListener('click', () => { picked.clear(); showPicked(); });
    field('remove-picked').addEventListener('click', () => openRemove(newest().filter(row => picked.has(row.archive_id))));
    field('next').addEventListener('click', () => readArchive(lines.childElementCount));
    field('refresh').addEventListener('click', () => {
        loadSaveLabels().then(() => {
            listArchives('');
            listDeleted('');
            listBranches();
            if (details.open) loadDeletable(false);
        });
    });
    field('more').addEventListener('click', () => listArchives(after));
    snapshotButton.addEventListener('click', () => previewTimeline(false));
    field('cancel').addEventListener('click', resetTimeline);
    field('save').addEventListener('click', async () => {
        if (!reviewed || saving) return;
        const expected = reviewed;
        const {id, restore, state} = expected;
        if (restore && field('word').value !== 'RESTORE') return;
        const confirm = (restore ? 'RESTORE ' : 'SAVE ') + id;
        saving = true;
        if (restore) {
            revision++;
            checked = null;
            details.inert = true;
            status(message, 'Restoring server state…');
        }
        for (const control of [name, field('refresh'), field('more'), field('next')]) control.disabled = true;
        resetTimeline();
        await requestTimeline({action: 'commit', confirm}, data => {
            if (state) {
                const result = expected.history
                    ? (restore ? 'Selected history for the next matching load. Undo copy ' : 'Saved history bookmark ')
                    : expected.branch
                    ? (restore ? 'Restored server branch. Undo copy ' : 'Saved server branch ')
                    : (restore ? 'Restored server state. Undo copy ' : 'Saved state copy ');
                status(feedback, result + data.id +
                    '. Use Refresh under Copies to list it.' + (restore && expected.history ? ' Load that same save to use it.' : ''));
                return;
            }
            status(feedback, 'Saved ' + data.total + ' replies in ' + data.id + '. Use Refresh under Copies to list it.');
        }, expected);
        if (restore) {
            // Retire count requests even when the commit response was lost.
            revision++;
            checked = null;
            picker.value = '';
            picker.disabled = !picker.options.length;
            more.disabled = false;
            details.inert = false;
            status(message, 'Refresh inactive saves to check the new counts.');
        }
        saving = false;
        for (const control of [name, field('refresh'), field('more'), field('next')]) control.disabled = false;
        updateTimelineButtons();
    });

    // Deleting asks the server which exact copies would move, then sends that single-use review back.
    const removal = root.querySelector('[data-remove-dialog]');
    const removePart = key => removal.querySelector('[data-remove-' + key + ']');
    let removing = false;
    let removeReview = null;
    async function openRemove(rows) {
        if (!rows.length || saving || reading) return;
        resetTimeline();
        const one = rows.length === 1;
        removeReview = null;
        removal.querySelector('h2').textContent = one ? 'Delete this copy?' : 'Delete ' + rows.length + ' copies?';
        removePart('text').textContent = (one ? 'This copy moves' : 'These ' + rows.length + ' copies move') +
            ' to Recovery on the server. Nothing is permanently removed, and you can recover ' + (one ? 'it' : 'them') + ' from the Recovery list.';
        removePart('list').replaceChildren(...rows.map(row => h('li', {}, h('strong', {text: row.label}), ' ',
            h('span', {class: 'synth-muted', text: kindName(row) + ' · ' + saveNameOf(row.source_scope) + ' · ' + formatLocalTime(row.created_at)}))));
        removePart('ok').disabled = true;
        removePart('ok').textContent = one ? 'Delete Copy' : 'Delete ' + rows.length + ' Copies';
        status(removePart('status'), 'Checking…');
        removal.showModal();
        const review = {rows};
        removeReview = review;
        try {
            const data = await send({action: 'delete', archives: rows.map(row => row.archive_id)});
            if (removeReview !== review) return;
            if (data.rows?.length !== rows.length || !rows.every(row => data.rows.some(found => found.archive_id === row.archive_id && found.label === row.label))) {
                throw new Error('The copies changed. Refresh and try again.');
            }
            review.id = data.id;
            removePart('ok').disabled = false;
            status(removePart('status'), '');
        } catch (error) {
            if (removeReview === review && error?.name !== 'AbortError') status(removePart('status'), error.message || 'The copies could not be checked.', 'error');
        }
    }
    const closeRemove = () => { if (!removing) removal.close(); };
    removePart('cancel').addEventListener('click', closeRemove);
    removePart('close').addEventListener('click', closeRemove);
    removal.addEventListener('cancel', event => { if (removing) event.preventDefault(); });
    removal.addEventListener('close', () => { removeReview = null; });
    removePart('form').addEventListener('submit', async event => {
        event.preventDefault();
        const review = removeReview;
        if (!review?.id || removing) return;
        removing = true;
        removePart('ok').disabled = removePart('cancel').disabled = true;
        status(removePart('status'), 'Moving to Recovery…');
        try {
            const data = await send({action: 'commit', confirm: 'DELETE ' + review.id});
            if (data.id !== review.id || data.total !== review.rows.length) throw new Error('Unexpected answer. Refresh to see the lists.');
            removal.close();
            listArchives('');
            await listDeleted('');
            status(field('recovery-status'), review.rows.length === 1 ? 'Copy “' + review.rows[0].label + '” was moved to Recovery.'
                : review.rows.length + ' copies were moved to Recovery.', 'ok');
        } catch (error) {
            // The review is spent either way, so another try starts from a fresh one.
            if (error?.name !== 'AbortError') status(removePart('status'), (error.message || 'Delete unconfirmed.') + ' Close this and use Refresh to see the lists.', 'error');
        } finally {
            removing = false;
            removePart('cancel').disabled = false;
        }
    });

    let deletedAfter = '';
    async function listDeleted(cursor) {
        const body = field('recovery');
        try {
            const data = await send({action: 'deleted', after: cursor});
            if (!cursor) body.replaceChildren();
            for (const row of data.rows) {
                deletedAfter = row.archive_id;
                body.append(h('tr', {}, nameCell(row), saveCell(row), h('td', {}, time(row.created_at)), h('td', {}, time(row.deleted_at)),
                    h('td', {}, act('Recover', row.label, () => recover(row)))));
            }
            field('recovery-region').hidden = !body.children.length;
            field('recovery-empty').hidden = !!body.children.length;
            field('recovery-empty').textContent = 'No deleted copies.';
            field('recovery-pager').hidden = !data.more;
        } catch (error) {
            if (error?.name !== 'AbortError') status(field('recovery-status'), error.message || 'Deleted copies could not be loaded.', 'error');
        }
    }
    async function recover(row) {
        if (saving || reading) return;
        status(field('recovery-status'), 'Recovering…');
        try {
            await send({action: 'recover', archive: row.archive_id});
            listArchives('');
            await listDeleted('');
            status(field('recovery-status'), 'Copy “' + row.label + '” was recovered to the Copies list.', 'ok');
        } catch (error) {
            if (error?.name !== 'AbortError') status(field('recovery-status'), error.message || 'The copy could not be recovered.', 'error');
        }
    }
    field('recovery-more').addEventListener('click', () => listDeleted(deletedAfter));

    const plural = (count, one, many) => Number(count).toLocaleString() + ' ' + (Number(count) === 1 ? one : many);
    let timelineBusy = false;
    async function decideBranch(row, decision) {
        if (timelineBusy) return;
        if (decision === 'delete_timeline' && !window.confirm(
            'Delete this timeline for good? ' + plural(row.events, 'event', 'events') + ' and ' +
            plural(row.memories, 'memory', 'memories') + ' from it cannot be brought back. Your current game is not changed.')) {
            return;
        }
        timelineBusy = true;
        status(field('branches-status'), decision === 'keep_timeline' ? 'Keeping timeline…' : 'Deleting timeline…');
        try {
            await send({
                action: decision,
                playthrough_id: row.playthrough_id,
                runtime_variant: row.runtime_variant,
                line: row.id,
            });
            await listBranches();
            status(field('branches-status'), decision === 'keep_timeline' ? 'The timeline is kept.' : 'The timeline was deleted.', 'ok');
        } catch (error) {
            if (error?.name !== 'AbortError') {
                status(field('branches-status'), error.message || 'Could not update timeline.', 'error');
            }
        } finally {
            timelineBusy = false;
        }
    }

    async function listBranches() {
        try {
            const data = await send({action: 'timelines'});
            const thresholdNode = field('branches-threshold');
            if (thresholdNode && Number.isFinite(Number(data.threshold_days))) {
                const days = Number(data.threshold_days);
                thresholdNode.textContent = days > 0
                    ? `Rollbacks of ${days} in-game day${days === 1 ? '' : 's'} or more are kept here until you answer them (History setting “Keep Rollbacks Of At Least”).`
                    : 'Rollbacks are deleted without asking (threshold 0).';
                thresholdNode.hidden = false;
            }
            field('branches').replaceChildren(...data.rows.map(row => {
                const actions = h('div', {class: 'pt-copy-row-actions'});
                if (!row.kept) {
                    actions.append(act('Keep', 'timeline from ' + saveNameOf(row.playthrough_id), () => decideBranch(row, 'keep_timeline')));
                }
                if (!row.selected) {
                    actions.append(act('Delete…', 'timeline from ' + saveNameOf(row.playthrough_id), () => decideBranch(row, 'delete_timeline'), {class: 'btn-danger'}));
                }
                if (row.selected) {
                    actions.append(h('span', {class: 'synth-muted', text: 'Chosen. Load its save to switch.'}));
                } else if (row.bookmark) {
                    actions.append(act('Switch…', 'to ' + row.bookmark.label, () => openRestore({
                        archive_id: row.bookmark.id, label: row.bookmark.label,
                        kind: 'history', snapshot_id: null, source_scope: row.playthrough_id,
                    }, field('work-branches'))));
                }
                return h('tr', {},
                    h('td', {}, time(row.made)),
                    h('td', {}, h('span', {title: 'Save ID ' + row.playthrough_id, text: saveNameOf(row.playthrough_id)}),
                        row.playing ? ' (playing now)' : '',
                        h('div', {class: 'synth-muted', text: row.runtime_variant === 'vr' ? 'VR' : 'Flat'})),
                    h('td', {text: row.days === null ? '—' : plural(row.days, 'in-game day', 'in-game days')}),
                    h('td', {text: plural(row.events, 'event', 'events') + ', ' + plural(row.memories, 'memory', 'memories')}),
                    h('td', {}, h('span', {class: 'synth-pill' + (row.kept ? ' is-ok' : ''), text: row.kept ? 'Kept' : 'Not answered'})),
                    h('td', {}, actions));
            }));
            field('branches-region').hidden = !data.rows.length;
            field('branches-empty').hidden = !!data.rows.length;
            field('branches-empty').textContent = 'No other timelines.';
            status(field('branches-status'), data.more ? 'Showing the newest timelines only.' : '');
        } catch (error) {
            if (error?.name !== 'AbortError') {
                field('branches-empty').textContent = 'Timelines could not be loaded.';
                status(field('branches-status'), error.message || 'Use Refresh to try again.', 'error');
            }
        }
    }

    async function loadSaveLabels() {
        try {
            const data = await send({action: 'save_labels'});
            if (data?.saves && typeof data.saves === 'object') {
                saveLabels.clear();
                Object.entries(data.saves).forEach(([id, entry]) => saveLabels.set(id, entry));
                refreshPickerLabels();
                if (catalogue.size > 0) showCopies();
            }
        } catch { /* Fall back to short IDs if save labels cannot be read. */ }
    }
    loadSaveLabels().then(() => {
        listArchives('');
        listDeleted('');
        listBranches();
    });

    const renameDialog = root.querySelector('[data-rename-dialog]');
    const renameForm = renameDialog?.querySelector('[data-rename-form]');
    const renameInput = renameDialog?.querySelector('[data-rename-input]');
    const renameStatus = renameDialog?.querySelector('[data-rename-status]');
    const renameOk = renameDialog?.querySelector('[data-rename-ok]');
    const renameCancel = renameDialog?.querySelector('[data-rename-cancel]');
    let renameTargetId = '';
    let renaming = false;
    function openRenameDialog(playthroughId) {
        if (!renameDialog || renaming) return;
        renameTargetId = String(playthroughId || '');
        const existing = saveLabels.get(renameTargetId);
        renameInput.value = existing?.save_name || '';
        status(renameStatus, '');
        renameOk.disabled = false;
        renameDialog.showModal();
        renameInput.focus();
        renameInput.select();
    }
    const closeRename = () => { if (!renaming) renameDialog?.close(); };
    renameCancel?.addEventListener('click', closeRename);
    renameDialog?.querySelector('[data-rename-close]')?.addEventListener('click', closeRename);
    renameDialog?.addEventListener('cancel', event => { if (renaming) event.preventDefault(); });
    renameForm?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!renameTargetId || renaming) return;
        const nextName = renameInput.value.trim();
        if ([...nextName].length > 80) {
            status(renameStatus, 'Use at most 80 characters for the save name.', 'error');
            return;
        }
        renaming = true;
        renameOk.disabled = true;
        status(renameStatus, 'Saving…');
        try {
            await send({action: 'rename_save', playthrough_id: renameTargetId, save_name: nextName});
            renameDialog.close();
            await loadSaveLabels();
            listArchives('');
            listDeleted('');
            listBranches();
            if (details.open) loadDeletable(false);
            root.querySelector('[data-saves-refresh]')?.click();
        } catch (error) {
            if (error?.name !== 'AbortError') {
                status(renameStatus, error.message || 'The save name could not be saved.', 'error');
            }
        } finally {
            renaming = false;
            renameOk.disabled = false;
        }
    });

    const dialog = root.querySelector('[data-delete-dialog]');
    const confirmInput = dialog.querySelector('[data-delete-confirm]');
    const okButton = dialog.querySelector('[data-delete-ok]');
    const cancelButton = dialog.querySelector('[data-delete-cancel]');
    const dialogStatus = dialog.querySelector('[data-delete-status]');
    const dialogBody = dialog.querySelector('[data-delete-body]');
    const resultList = dialog.querySelector('[data-delete-result]');
    let target = null;
    let deleting = false;
    let finished = false;
    const acceptsDeleteConfirm = (meta, typed) => {
        const value = typed.trim().toLowerCase();
        if (!value || !meta) return false;
        const candidates = [
            meta.short_id,
            meta.id,
            'delete ' + meta.short_id,
            (meta.save_name || '').trim(),
            (meta.character_name || '').trim(),
        ];
        return candidates.some(name => name !== '' && name.toLowerCase() === value);
    };
    async function openDeleteForSave(save, opener) {
        if (saving || deleting) return;
        const id = save.playthrough_id;
        status(sdStatus, 'Reading exact row counts for ' + (save.label || save.short_id) + '…');
        if (opener) opener.disabled = true;
        try {
            const data = await api.json(endpoint + '?id=' + encodeURIComponent(id), {signal});
            if (data.id !== id || typeof data.digest !== 'string'
                || !Object.keys(labels).every(key => Number.isSafeInteger(data.counts?.[key]) && data.counts[key] >= 0)) {
                throw new Error('Incomplete counts. Refresh the list.');
            }
            status(sdStatus, '');
            const named = Boolean((save.save_name || '').trim() || (save.character_name || '').trim());
            const word = named ? save.label : save.short_id;
            target = {
                id,
                short_id: save.short_id || id.slice(0, 8),
                label: save.label || saveNameOf(id),
                save_name: save.save_name || '',
                character_name: save.character_name || '',
                digest: data.digest,
                counts: data.counts,
                word,
            };
            finished = false;
            dialog.querySelector('[data-delete-label]').textContent = target.label;
            dialog.querySelector('[data-delete-id]').textContent = target.id;
            dialog.querySelector('[data-delete-word]').textContent = word;
            dialog.querySelector('[data-delete-counts]').replaceChildren(...Object.entries(labels).flatMap(([key, title]) => [
                h('dt', {text: title}), h('dd', {text: target.counts[key].toLocaleString()})
            ]));
            dialogBody.hidden = false;
            resultList.hidden = true;
            resultList.replaceChildren();
            confirmInput.value = '';
            okButton.hidden = false;
            okButton.disabled = true;
            cancelButton.textContent = 'Cancel';
            status(dialogStatus, '');
            dialog.showModal();
            cancelButton.focus();
        } catch (error) {
            if (error?.name !== 'AbortError') {
                status(sdStatus, error.message || 'Could not inspect save.', 'error');
            }
        } finally {
            if (opener) opener.disabled = false;
        }
    }
    confirmInput.addEventListener('input', () => { okButton.disabled = deleting || !acceptsDeleteConfirm(target, confirmInput.value); });
    // Escape cannot close the dialog while the backup and delete run, so their answer is always shown.
    dialog.addEventListener('cancel', event => { if (deleting) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        if (finished) {
            finished = false;
            loadSaveLabels().then(() => {
                if (details.open) loadDeletable(false);
                inspect('refresh');
                listArchives('');
                listDeleted('');
                listBranches();
                root.querySelector('[data-saves-refresh]')?.click();
            });
        }
    });
    const closeDelete = () => { if (!deleting) dialog.close(); };
    cancelButton.addEventListener('click', closeDelete);
    dialog.querySelector('[data-delete-close]')?.addEventListener('click', closeDelete);
    dialog.querySelector('[data-delete-form]').addEventListener('submit', async event => {
        event.preventDefault();
        if (!target || deleting || !acceptsDeleteConfirm(target, confirmInput.value)) return;
        deleting = true;
        okButton.disabled = true;
        cancelButton.disabled = true;
        confirmInput.disabled = true;
        status(dialogStatus, 'Making a safety backup, then deleting… This can take a few minutes.');
        try {
            const answer = await api.json(url.root('/control/playthrough-delete'), {method: 'POST', purpose: api.EDIT, signal, body: {
                csrf_token: csrf, id: target.id, confirm: confirmInput.value.trim(), expected_counts_digest: target.digest,
            }});
            const rows = Object.entries(answer.deleted_rows_by_table || {});
            resultList.replaceChildren(...rows.flatMap(([table, total]) => [
                h('dt', {text: table.replace(/^core_/, '').replaceAll('_', ' ')}), h('dd', {text: Number(total).toLocaleString()})
            ]));
            dialogBody.hidden = true;
            resultList.hidden = !rows.length;
            okButton.hidden = true;
            cancelButton.textContent = 'Close';
            finished = true;
            status(dialogStatus, 'Deleted ' + (answer.label || target.label) + ': ' + Number(answer.total || 0).toLocaleString() + ' rows. Safety backup: ' + answer.backup_label + '.', 'ok');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(dialogStatus, error.message || 'The playthrough could not be deleted.', 'error');
            if (error.code === 'stale' || error.code === 'active' || error.code === 'not_found') {
                okButton.hidden = true;
                finished = true;
            }
        } finally {
            deleting = false;
            cancelButton.disabled = false;
            confirmInput.disabled = false;
            okButton.disabled = !acceptsDeleteConfirm(target, confirmInput.value);
        }
    });

    const gameDay = gamets => Number(gamets) > 0 ? 'Day ' + (Math.floor(Number(gamets) / 10000000) + 1) : '—';
    const size = bytes => {
        let value = Number(bytes) || 0;
        const units = ['B', 'KB', 'MB', 'GB'];
        let unit = 0;
        while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit += 1; }
        return value.toFixed(unit ? 1 : 0) + ' ' + units[unit];
    };
    const stat = (label, value) => h('div', {class: 'synth-card'}, h('p', {class: 'synth-stat-label', text: label}), h('div', {class: 'synth-stat-value', text: value}));

    // The active saved profile may be on any page.
    const active = stat('Active saved profile', 'Loading…');
    stats.append(active);
    let activeSequence = 0;
    async function refreshActive() {
        const token = ++activeSequence;
        let name = 'Unknown';
        try {
            const list = await api.json(url.edit('/playthrough-profile?limit=1&filter[is_active]=true'), {signal});
            if (Array.isArray(list.items)) {
                if (list.items[0]?.is_active === true) name = list.items[0].name || 'Unnamed';
                else if (!list.items.length && list.total === 0) name = 'None';
            }
        } catch { /* A failed lookup cannot establish that there is no active profile. */ }
        if (!signal.aborted && token === activeSequence) active.lastElementChild.textContent = name;
    }

    let portraits = {};
    api.json(url.root('/player/portrait/thumbnails'), {signal}).then(data => {
        if (data?.ok && data.thumbnails && typeof data.thumbnails === 'object') {
            portraits = data.thumbnails;
            root.querySelectorAll('tr[data-save-pt]').forEach(row => {
                const pt = row.dataset.savePt;
                const slot = row.querySelector('[data-save-thumb]');
                if (!pt || !slot || !portraits[pt] || slot.querySelector('img')) return;
                const appBase = String(root.dataset.uiBase ?? '').replace(/\/ui$/, '');
                const img = h('img', {class: 'player-thumbnail', alt: '', width: '36', height: '48', loading: 'lazy',
                    src: appBase + '/' + String(portraits[pt]).replace(/^\/+/, '')});
                img.onerror = () => img.remove();
                slot.prepend(img);
            });
        }
    }).catch(() => {});

    SynthSavePages(ctx, root, '-last_gamets', item => {
        const pt = String(item.name || '');
        const friendly = saveLabels.get(pt)?.label || pt || 'Unnamed';
        const appBase = String(root.dataset.uiBase ?? '').replace(/\/ui$/, '');
        const thumb = pt && portraits[pt]
            ? h('img', {class: 'player-thumbnail', alt: '', width: '36', height: '48', loading: 'lazy',
                src: appBase + '/' + String(portraits[pt]).replace(/^\/+/, '')})
            : null;
        if (thumb) thumb.onerror = () => thumb.remove();
        const renameBtn = pt ? act('Rename', friendly, () => openRenameDialog(pt)) : '';
        return h('tr', {'data-save-pt': pt},
        h('td', {'data-save-thumb': '1'}, thumb, h('strong', {text: friendly, title: pt ? 'Save ID ' + pt : ''}),
            item.is_active ? [' ', h('span', {class: 'synth-pill is-ok', text: 'Active'})] : '',
            h('div', {class: 'synth-muted', text: [item.player_name, item.game].filter(Boolean).join(' · ')})),
        h('td', {}, h('time', {class: 'control-time', datetime: item.created_at || '', title: item.created_at || '', text: formatLocalTime(item.created_at)}),
            h('div', {class: 'synth-muted', text: gameDay(item.last_gamets)})),
        h('td', {}, 'Events: ' + Number(item.eventlog_count ?? 0).toLocaleString(),
            h('div', {text: 'World knowledge: ' + Number(item.worldknowledge_count ?? 0).toLocaleString()}),
            h('div', {class: 'synth-muted', text: size(item.size_bytes)})),
        h('td', {text: item.notes ?? ''}),
        h('td', {}, renameBtn));
    }, refreshActive, total => {
        // Make A Copy shows its form only once a save is recorded; the save picker then loads.
        const had = !field('make-form').hidden;
        field('make-empty').hidden = total > 0;
        field('make-form').hidden = total === 0;
        if (total > 0 && !had && !picker.options.length) inspect('refresh');
    });

    (async () => {
        try {
            const summary = await api.json(url.root('/home/summary'), {signal});
            const events = summary.events;
            if (Number.isFinite(Number(events))) stats.append(stat('Events recorded', Number(events).toLocaleString()));
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
    })();
});
