/**
 * Manage Saves (templates/control-playthroughs.twig): the saved playthrough profiles from the read-only edit API
 * (GET /api/v1/edit/playthrough-profile), newest game time first, with the active one marked, and the live event count
 * from GET /api/v1/home/summary. Runtime counts use a separate inactive ID from GET /api/v1/control/playthrough-impact.
 * After a count read, "Delete this playthrough's data…" opens a dialog that needs DELETE and the ID's first 8 characters,
 * then POSTs /api/v1/control/playthrough-delete with the counts' digest (the server refuses changed counts), and shows the
 * rows deleted and the safety backup's name.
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
    // The save picker and its status sit in Make A Copy (CHIM 4's layout); Delete A Save and the copy tools share them.
    const picker = root.querySelector('[data-impact-id]');
    const more = root.querySelector('[data-impact-more]');
    const message = root.querySelector('[data-impact-status]');
    const counts = details.querySelector('[data-impact-counts]');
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
        "relationship_config": "Relationship settings",
        "ai_quest": "AI quests",
        "ai_quest_activation": "Quest activations",
        "quest_milestone": "Quest milestones",
        "location_state": "Location states",
        "bgl_enrollment": "Background Life enrollments",
        "bgl_position": "Background Life positions",
        "bgl_npc_rule": "Background Life rules",
        "worldknowledge_fact": "World knowledge facts",
        "worldknowledge_acquaintance": "Acquaintances",
        "plugin_manifest_revision": "Plugin manifests"
    };
    const panel = root.querySelector('[data-timeline]');
    if (!panel?.querySelector('[data-history]') || !panel.querySelector('[data-branch]')) {
        status(panel?.querySelector('[data-status]') || message, 'Refresh the page to load the updated archive controls.', 'error');
        details.inert = true;
        return;
    }
    let revision = 0;
    const deleteButton = details.querySelector('[data-delete]');
    // The last count read: the only playthrough the delete dialog may act on.
    let checked = null;

    // Discard late replies after another selection, a refresh or a collapse.
    async function inspect(mode) {
        const current = ++revision;
        const paging = mode === 'more' && document.activeElement === more;
        counts.replaceChildren();
        checked = null;
        resetTimeline();
        deleteButton.hidden = true;
        if (mode === 'refresh') {
            picker.replaceChildren();
            more.hidden = true;
        }
        const id = picker.value;
        if (mode === 'read' && !id) {
            more.disabled = false;
            status(message, 'Select a runtime ID.');
            return;
        }
        picker.disabled = mode !== 'read';
        more.disabled = true;
        status(message, mode === 'read' ? 'Checking inactivity and counting rows…' : 'Loading inactive IDs…');
        try {
            const query = mode === 'read' ? '?id=' + encodeURIComponent(id)
                : mode === 'more' ? '?after=' + encodeURIComponent(picker.lastElementChild.value) : '';
            const data = await api.json(endpoint + query, {signal});
            if (current !== revision || signal.aborted) return;
            if (mode === 'read') {
                if (data.id !== id || !Object.keys(labels).every(key => Number.isSafeInteger(data.counts?.[key]) && data.counts[key] >= 0)) {
                    throw new Error('Incomplete counts. Refresh the list.');
                }
                counts.replaceChildren(...Object.entries(labels).flatMap(([key, title]) => [
                    h('dt', {text: title}), h('dd', {text: data.counts[key].toLocaleString()})
                ]));
                status(message, 'Rows tagged with ' + id + ' at the last check.');
                if (typeof data.digest === 'string') {
                    checked = {id, digest: data.digest, counts: data.counts};
                    deleteButton.hidden = false;
                    updateTimelineButtons();
                }
            } else {
                if (mode === 'refresh' && data.ids.length) picker.append(h('option', {value: '', text: 'Choose a save'}));
                picker.append(...data.ids.map(value => h('option', {value, text: value})));
                picker.value = '';
                more.hidden = !data.more;
                status(message, picker.options.length ? (picker.options.length - 1) + ' inactive IDs loaded.' : 'No inactive sessions found.');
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
                if (paging && details.open && !signal.aborted && document.activeElement === document.body) {
                    (more.hidden ? picker : more).focus();
                }
            }
        }
    }
    details.addEventListener('toggle', () => {
        if (details.open) inspect('refresh');
        else {
            revision++;
            checked = null;
            resetTimeline();
            counts.replaceChildren();
            picker.replaceChildren();
        }
    });
    picker.addEventListener('change', () => inspect('read'));
    more.addEventListener('click', () => inspect('more'));
    root.querySelector('[data-impact-refresh]').addEventListener('click', () => inspect('refresh'));

    const field = key => panel.querySelector('[data-' + key + ']');
    const snapshotButton = field('snapshot');
    const archive = field('archive');
    const name = field('name');
    const feedback = field('status');
    const lines = field('lines');
    const catalogue = new Map();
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
        const row = catalogue.get(archive.value);
        field('history').disabled = field('branch').disabled = field('state').disabled = !checked || saving || reading;
        field('restore').disabled = !checked || !['state', 'branch', 'history'].includes(row?.kind) || row.source_scope !== checked.id || saving || reading;
        field('copy').disabled = row?.kind !== 'transcript' || row.snapshot_id !== null || saving || reading;
    }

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
            const data = await api.json(url.root('/control/timeline'), {
                method: 'POST', purpose: api.EDIT, signal, body: {csrf_token: csrf, ...body}
            });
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
                    status(feedback, 'Change unconfirmed. Use Refresh archives and check for ' + unconfirmed +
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
    function listArchives(cursor) {
        resetTimeline();
        requestTimeline({action: 'catalogue', after: cursor}, data => {
            if (!cursor) {
                catalogue.clear();
                archive.replaceChildren(h('option', {value: '', text: 'Choose an archive'}));
                lines.replaceChildren();
                field('next').hidden = true;
            }
            for (const row of data.rows) {
                catalogue.set(row.archive_id, row);
                after = row.archive_id;
                archive.append(h('option', {value: after, text: [
                    row.kind === 'history' ? (row.snapshot_id ? 'History undo' : 'History') :
                    row.kind === 'branch' ? (row.snapshot_id ? 'Branch undo' : 'Branch') :
                    row.kind === 'state' ? (row.snapshot_id ? 'Undo' : 'State') :
                        (row.snapshot_id ? 'Transcript copy' : 'Transcript'), row.label, row.source_scope, formatLocalTime(row.created_at), after
                ].join(' · ')}));
            }
            field('more').hidden = !data.more;
            // CHIM shows only "No copies yet." until there is a copy to restore.
            field('copies-empty').hidden = catalogue.size > 0;
            field('copies-form').hidden = catalogue.size === 0;
            resetTimeline();
            let message = catalogue.size + ' archives loaded.';
            if (unconfirmed && catalogue.has(unconfirmed)) {
                message += ' Found saved archive ' + unconfirmed + '.';
                unconfirmed = null;
            } else if (unconfirmed) {
                message += ' Save still unconfirmed for ' + unconfirmed + '.';
            }
            status(feedback, message);
        });
    }

    // Render transcript text as text nodes only, with historical lane and version provenance.
    function readArchive(offset) {
        resetTimeline();
        const row = catalogue.get(archive.value);
        if (!row || row.kind !== 'transcript') {
            readRevision++;
            reading = false;
            resetTimeline();
            if (row) status(feedback, (row.kind === 'history' ? 'History bookmark for ' : row.kind === 'branch' ? 'Server branch for ' : 'State copy for ') + row.source_scope + '. Select that inactive runtime ID to review a restore.');
            return;
        }
        requestTimeline({action: 'read', archive: archive.value, offset}, data => {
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
        const row = catalogue.get(archive.value);
        const source = copy ? row.source_scope : checked.id;
        const snapshot = copy ? archive.value : null;
        const label = name.value.trim();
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
        const snapshot = restore ? archive.value : null;
        const label = name.value.trim();
        if (!source || (restore && catalogue.get(snapshot)?.source_scope !== source)) return;
        if (!label) {
            status(feedback, restore ? 'Name the undo copy first.' : 'Enter a name first.', 'error');
            name.focus();
            return;
        }
        if (restore) branch = catalogue.get(snapshot)?.kind === 'branch';
        if (restore) history = catalogue.get(snapshot)?.kind === 'history';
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
    field('restore').addEventListener('click', () => previewState(true));
    field('word').addEventListener('input', () => {
        if (reviewed?.restore) field('save').disabled = field('word').value !== 'RESTORE';
    });
    name.addEventListener('input', resetTimeline);
    archive.addEventListener('change', () => {
        lines.replaceChildren();
        field('next').hidden = true;
        readArchive(0);
    });
    field('next').addEventListener('click', () => readArchive(lines.childElementCount));
    field('refresh').addEventListener('click', () => listArchives(''));
    field('more').addEventListener('click', () => listArchives(after));
    snapshotButton.addEventListener('click', () => previewTimeline(false));
    field('copy').addEventListener('click', () => previewTimeline(true));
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
            deleteButton.hidden = true;
            counts.replaceChildren();
            details.inert = true;
            status(message, 'Restoring server state…');
        }
        for (const control of [name, archive, field('refresh'), field('more'), field('next')]) control.disabled = true;
        resetTimeline();
        await requestTimeline({action: 'commit', confirm}, data => {
            if (state) {
                const result = expected.history
                    ? (restore ? 'Selected history for the next matching load. Undo copy ' : 'Saved history bookmark ')
                    : expected.branch
                    ? (restore ? 'Restored server branch. Undo copy ' : 'Saved server branch ')
                    : (restore ? 'Restored server state. Undo copy ' : 'Saved state copy ');
                status(feedback, result + data.id +
                    '. Refresh archives to browse. Refresh inactive counts before deleting.');
                return;
            }
            status(feedback, 'Saved ' + data.total + ' replies in ' + data.id + '. Refresh archives to browse.');
        }, expected);
        if (restore) {
            // Retire count requests even when the commit response was lost.
            revision++;
            checked = null;
            deleteButton.hidden = true;
            counts.replaceChildren();
            picker.value = '';
            picker.disabled = !picker.options.length;
            more.disabled = false;
            details.inert = false;
            status(message, 'Refresh inactive IDs to check the new counts.');
        }
        saving = false;
        for (const control of [name, archive, field('refresh'), field('more'), field('next')]) control.disabled = false;
        updateTimelineButtons();
    });
    listArchives('');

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
    deleteButton.addEventListener('click', () => {
        if (!checked || saving) return;
        target = checked;
        finished = false;
        const word = 'DELETE ' + target.id.slice(0, 8);
        dialog.querySelector('[data-delete-id]').textContent = target.id;
        dialog.querySelector('[data-delete-word]').textContent = word;
        dialog.querySelector('[data-delete-counts]').replaceChildren(...Object.entries(labels).flatMap(([key, title]) => [
            h('dt', {text: title}), h('dd', {text: target.counts[key].toLocaleString()})
        ]));
        dialogBody.hidden = false;
        resultList.hidden = true;
        resultList.replaceChildren();
        confirmInput.value = '';
        confirmInput.dataset.word = word;
        okButton.hidden = false;
        okButton.disabled = true;
        cancelButton.textContent = 'Cancel';
        status(dialogStatus, '');
        dialog.showModal();
        confirmInput.focus();
    });
    confirmInput.addEventListener('input', () => { okButton.disabled = deleting || confirmInput.value !== confirmInput.dataset.word; });
    // Escape cannot close the dialog while the backup and delete run, so their answer is always shown.
    dialog.addEventListener('cancel', event => { if (deleting) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        if (finished) {
            finished = false;
            if (details.open) inspect('refresh');
        }
    });
    const closeDelete = () => { if (!deleting) dialog.close(); };
    cancelButton.addEventListener('click', closeDelete);
    dialog.querySelector('[data-delete-close]')?.addEventListener('click', closeDelete);
    dialog.querySelector('[data-delete-form]').addEventListener('submit', async event => {
        event.preventDefault();
        if (!target || deleting || confirmInput.value !== confirmInput.dataset.word) return;
        deleting = true;
        okButton.disabled = true;
        cancelButton.disabled = true;
        confirmInput.disabled = true;
        status(dialogStatus, 'Making a safety backup, then deleting… This can take a few minutes.');
        try {
            const answer = await api.json(url.root('/control/playthrough-delete'), {method: 'POST', purpose: api.EDIT, signal, body: {
                csrf_token: csrf, id: target.id, confirm: confirmInput.value, expected_counts_digest: target.digest,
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
            status(dialogStatus, 'Deleted ' + Number(answer.total || 0).toLocaleString() + ' rows. Safety backup: ' + answer.backup_label + '.', 'ok');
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
            okButton.disabled = confirmInput.value !== confirmInput.dataset.word;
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

    SynthSavePages(ctx, root, '-last_gamets', item => h('tr', {},
        h('td', {}, h('strong', {text: item.name || 'Unnamed'}),
            item.is_active ? [' ', h('span', {class: 'synth-pill is-ok', text: 'Active'})] : '',
            h('div', {class: 'synth-muted', text: [item.player_name, item.game].filter(Boolean).join(' · ')})),
        h('td', {}, h('time', {class: 'control-time', datetime: item.created_at || '', title: item.created_at || '', text: formatLocalTime(item.created_at)}),
            h('div', {class: 'synth-muted', text: gameDay(item.last_gamets)})),
        h('td', {}, 'Events: ' + Number(item.eventlog_count ?? 0).toLocaleString(),
            h('div', {text: 'World knowledge: ' + Number(item.worldknowledge_count ?? 0).toLocaleString()}),
            h('div', {class: 'synth-muted', text: size(item.size_bytes)})),
        h('td', {text: item.notes ?? ''})), refreshActive, total => {
        // As in CHIM, Make A Copy shows its form only once a save is recorded; the save picker then loads.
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
