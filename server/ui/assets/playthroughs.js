/**
 * Playthrough Manager (templates/control-playthroughs.twig): the saved playthrough profiles from the read-only edit API
 * (GET /api/v1/edit/playthrough-profile), newest game time first, with the active one marked, and the live event count
 * and game day from GET /api/v1/home/summary. Read-only: snapshots stay paused.
 */
SynthUi.page('playthroughs', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const stats = root.querySelector('[data-stats]');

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
            stats.replaceChildren(stat('Active playthrough', active ? active.name || 'Unnamed' : 'None'));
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
