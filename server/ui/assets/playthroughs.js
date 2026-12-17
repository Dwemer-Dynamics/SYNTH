/**
 * Playthrough Manager (templates/control-playthroughs.twig): the saved playthrough profiles from the read-only edit API
 * (GET /api/v1/edit/playthrough-profile), newest game time first, with the active one marked, and the live event count
 * from GET /api/v1/home/summary. Runtime counts use a separate inactive ID from GET /api/v1/control/playthrough-impact.
 */
SynthUi.page('playthroughs', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const stats = root.querySelector('[data-stats]');

    const details = root.querySelector('[data-impact] details');
    const picker = details.querySelector('[data-impact-id]');
    const more = details.querySelector('[data-impact-more]');
    const message = details.querySelector('[data-impact-status]');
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
    let revision = 0;

    // Discard late replies after another selection, a refresh or a collapse.
    async function inspect(mode) {
        const current = ++revision;
        const paging = mode === 'more' && document.activeElement === more;
        counts.replaceChildren();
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
            } else {
                if (mode === 'refresh' && data.ids.length) picker.append(h('option', {value: '', text: 'Choose a playthrough'}));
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
            counts.replaceChildren();
            picker.replaceChildren();
        }
    });
    picker.addEventListener('change', () => inspect('read'));
    more.addEventListener('click', () => inspect('more'));
    details.querySelector('[data-impact-refresh]').addEventListener('click', () => inspect('refresh'));

    const gameDay = gamets => Number(gamets) > 0 ? 'Day ' + (Math.floor(Number(gamets) / 10000000) + 1) : '—';
    const size = bytes => {
        let value = Number(bytes) || 0;
        const units = ['B', 'KB', 'MB', 'GB'];
        let unit = 0;
        while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit += 1; }
        return value.toFixed(unit ? 1 : 0) + ' ' + units[unit];
    };
    const stat = (label, value) => h('div', {class: 'synth-card'}, h('p', {class: 'synth-stat-label', text: label}), h('div', {class: 'synth-stat-value', text: value}));

    (async () => {
        try {
            const list = await api.json(url.edit('/playthrough-profile') + '?limit=200&order=-last_gamets', {signal});
            const items = Array.isArray(list.items) ? list.items : [];
            const active = items.find(item => item.is_active === true);
            rows.replaceChildren(...items.map(item => h('tr', {},
                h('td', {}, h('strong', {text: item.name || 'Unnamed'}),
                    item.is_active ? [' ', h('span', {class: 'synth-pill is-ok', text: 'Active'})] : '',
                    h('div', {class: 'synth-muted', text: [item.player_name, item.game].filter(Boolean).join(' · ')})),
                h('td', {}, String(item.created_at ?? '').slice(0, 19).replace('T', ' '),
                    h('div', {class: 'synth-muted', text: gameDay(item.last_gamets)})),
                h('td', {}, 'Events: ' + Number(item.eventlog_count ?? 0).toLocaleString(),
                    h('div', {text: 'World knowledge: ' + Number(item.worldknowledge_count ?? 0).toLocaleString()}),
                    h('div', {class: 'synth-muted', text: size(item.size_bytes)})),
                h('td', {text: item.notes ?? ''}))));
            region.hidden = items.length === 0;
            status(line, items.length ? `${list.total} saved playthrough${list.total === 1 ? '' : 's'}.` : 'No playthroughs saved yet.');
            stats.replaceChildren(stat('Active saved profile', active ? active.name || 'Unnamed' : 'None'));
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The playthroughs could not be read.', 'error');
        }
        try {
            const summary = await api.json(url.root('/home/summary'), {signal});
            const events = summary.events;
            if (Number.isFinite(Number(events))) stats.append(stat('Events recorded', Number(events).toLocaleString()));
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
    })();
});
