SynthUi.page('automations', ctx => {
    'use strict';
    const {root, h, api, url, signal, status} = ctx;
    const $ = selector => root.querySelector(selector);
    const kind = $('[data-group]');
    const search = $('[data-search]');
    const line = $('[data-status]');
    const result = $('[data-result]');
    const context = $('[data-context]');
    const work = $('[data-work]');
    const refresh = $('[data-refresh]');
    const groups = {visits: 'Social visits', routines: 'Daily routines', commitments: 'Open commitments'};
    const phases = {waiting_departure: 'Waiting for departure', waiting_return: 'Waiting for return',
        ready: 'Ready', travelling: 'Travelling', arrived: 'Arrived', conversing: 'Conversing'};
    const pad = n => String(n).padStart(2, '0');
    const clock = minute => pad(Math.floor(minute / 60)) + ':' + pad(minute % 60);
    const stamp = value => new Date(value).toLocaleString();
    let data, request, timer, resultLoad;

    // Distinguish a stored plan from a current execution claim.
    function card(group, row, index) {
        const identity = row.npc_plugin + ' · ' + row.npc_form_id;
        let title, detail;
        if (group === 'routines') {
            const start = Number(row.start_minute), end = Number(row.end_minute);
            title = (row.activity === 'sleep' ? 'Sleep' : 'Work') + ' · ' + clock(start) + '–' + clock(end)
                + (end < start ? ' next day' : '') + (row.place_name ? ' · ' + row.place_name : '');
            detail = (!data.schedule_limit ? 'Scheduling unavailable for this runtime'
                : index >= data.schedule_limit ? 'Outside the first ' + data.schedule_limit + ' entries' : 'Scheduled daily')
                + ' · Revision ' + row.revision + ' · Updated ' + stamp(row.updated_at);
        } else if (group === 'commitments') {
            const ticks = Number(row.due_gamets);
            title = row.task_text;
            detail = 'Open · ' + row.kind + ' · Created ' + stamp(row.created_at);
            title += ticks ? ' · Due on game day ' + Math.floor(ticks / 10000000) + ' at '
                + clock(Math.floor(ticks % 10000000 * 1440 / 10000000)) : ' · No deadline';
        } else {
            title = 'Visit ' + row.recipient + (row.place_name ? ' at ' + row.place_name : '')
                + ' · ' + (row.claimed ? 'Claimed · ' : 'Last recorded · ') + (phases[row.status] || row.status);
            detail = row.recipient_plugin + ' · ' + row.recipient_form_id
                + (row.when === 'on_return' ? ' · On return' : ' · Requested immediately')
                + ' · Revision ' + row.revision + ' · Recorded ' + stamp(row.recorded_at);
        }
        const drop = group === 'commitments' && row.revision
            ? h('button', {type: 'button', text: 'Drop commitment'}) : null;
        if (drop) drop.addEventListener('click', () => withdraw(row, identity));
        return h('details', {'data-key': JSON.stringify([group, row.id, row.npc_form_id, row.npc_plugin.toLowerCase()]),
            'data-claimed': row.claimed || false},
            h('summary', {}, h('strong', {text: row.npc_name}), h('span', {text: title})),
            h('p', {text: identity + ' · ' + row.id}), h('p', {class: 'synth-muted', text: detail}), drop);
    }

    // Confirm the displayed actor and task. Never retry a write after an uncertain response.
    async function withdraw(row, identity) {
        if (!data?.commitments.includes(row) || signal.aborted || document.hidden) return;
        if (!window.confirm('Drop this commitment for ' + row.npc_name + '?\n' + identity + ' · #' + row.id
            + '\n' + row.task_text + '\n\nThis closes the reminder permanently. It cannot stop movement.')) return;
        request?.abort();
        const body = {id: row.id, revision: row.revision, load: data.load, confirm: 'DROP'};
        clearTimeout(timer);
        const current = request = new AbortController();
        const timeout = setTimeout(() => current.abort(), 12000);
        clear('Verifying the loaded game…');
        try {
            const reply = await api.json(url.root('/edit/automations'), {
                method: 'POST', purpose: api.EDIT, body, signal: current.signal,
            });
            if (!reply.ok || !reply.dropped) throw new Error();
            if (current === request) status(result, 'Commitment dropped.');
        } catch (error) {
            if (current === request) status(result, error.status === 409
                ? 'Game or commitment could not be verified. Nothing was dropped.'
                : 'Drop unconfirmed. Check the refreshed list.', 'error');
        } finally {
            clearTimeout(timeout);
            if (current === request) {
                resultLoad = body.load;
                request = null;
                load();
            }
        }
    }

    // Restore disclosures and keyboard focus only within the same load.
    function render(sameLoad = true) {
        if (!data) return;
        const open = new Set(sameLoad ? [...work.querySelectorAll('details[open]')].map(node => node.dataset.key) : []);
        const focused = work.contains(document.activeElement) ? document.activeElement.closest('details')?.dataset.key : null;
        const query = search.value.trim().toLowerCase();
        const sections = [];
        let count = 0, focus;
        for (const [key, label] of Object.entries(groups)) {
            if (kind.value && kind.value !== key) continue;
            const cards = [];
            data[key].forEach((row, index) => {
                const node = card(key, row, index);
                if (query && !node.textContent.toLowerCase().includes(query)) return;
                node.open = open.has(node.dataset.key);
                if (sameLoad && focused === node.dataset.key) {
                    focus = document.activeElement.matches('button') ? node.querySelector('button') || node.firstChild : node.firstChild;
                }
                cards.push(node);
            });
            count += cards.length;
            if (cards.length) sections.push(h('section', {}, h('h2', {text: label + ' (' + cards.length + ')'}),
                h('div', {class: 'work-grid'}, cards)));
        }
        work.replaceChildren(...sections);
        if (focused) (focus || refresh).focus({preventScroll: true});
        context.textContent = data.playthrough + ' · ' + data.runtime + ' · Last context ' + stamp(data.context_at)
            + (data.social ? '' : ' · Social visits unavailable for this runtime');
        const message = count ? count + (count === 1 ? ' entry' : ' entries')
            : query || kind.value ? 'No entries match these filters.' : 'No routines, commitments or visits to show.';
        if (line.textContent !== message) status(line, message);
    }

    // Remove stale records when their context is unavailable.
    function clear(message, type) {
        resultLoad = null;
        result.hidden = true;
        data = null;
        if (work.contains(document.activeElement)) refresh.focus();
        work.replaceChildren();
        context.textContent = '';
        status(line, message, type);
    }

    // Allow one visible refresh at a time and ignore retired requests.
    async function load() {
        if (request || document.hidden || signal.aborted) return;
        clearTimeout(timer);
        const current = request = new AbortController();
        const timeout = setTimeout(() => current.abort(), 12000);
        try {
            const body = await api.json(url.root('/edit/automations'), {signal: current.signal});
            if (current !== request) return;
            if (!body.ok || !Object.hasOwn(body, 'overview')) throw new Error();
            if (!body.overview) return clear('Load a playthrough to see its automations.');
            const next = body.overview;
            if (JSON.stringify(next) === JSON.stringify(data)) return;
            const sameLoad = data?.load === next.load;
            if (resultLoad !== next.load) resultLoad = null;
            result.hidden = !resultLoad;
            data = next;
            render(sameLoad);
        } catch {
            if (current === request) clear('Could not read automations. Select Refresh to retry.', 'error');
        } finally {
            clearTimeout(timeout);
            if (current === request) {
                request = null;
                timer = setTimeout(load, 4000);
            }
        }
    }

    // Retire the request when the page becomes hidden.
    function pause() {
        clearTimeout(timer);
        request?.abort();
        request = null;
        clear('Waiting for the loaded playthrough…');
    }

    search.addEventListener('input', () => render(), {signal});
    kind.addEventListener('change', () => render(), {signal});
    $('[data-clear]').addEventListener('click', () => {
        kind.value = search.value = '';
        render();
        search.focus();
    }, {signal});
    refresh.addEventListener('click', load, {signal});
    document.addEventListener('visibilitychange', () => document.hidden ? pause() : load(), {signal});
    window.addEventListener('pagehide', pause, {signal});
    window.addEventListener('pageshow', event => { if (event.persisted) load(); }, {signal});
    status(line, 'Reading automations…');
    load();
    return pause;
});
