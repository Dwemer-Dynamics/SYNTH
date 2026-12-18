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
    const effect = 'The game stops scheduling this routine when it receives the updated list. '
        + 'Travel or sleep already underway may continue.';
    const phases = {waiting_departure: 'Waiting for departure', waiting_return: 'Waiting for return',
        ready: 'Ready to start when both actors are available', travelling: 'Travel phase',
        arrived: 'Arrival recorded', conversing: 'Conversation phase'};
    const pad = n => String(n).padStart(2, '0');
    const clock = minute => pad(Math.floor(minute / 60)) + ':' + pad(minute % 60);
    const stamp = value => new Date(value).toLocaleString();
    let data, request, timer, resultLoad, uncertainWrite;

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
            // An expired lease and a previous load both leave only the recorded phase.
            const phase = phases[row.status] || row.status;
            let step = 'Last recorded · ' + phase;
            if (row.claimed) {
                if (row.status === 'travelling') step = 'Visit claimed · Awaiting arrival';
                else if (row.status === 'arrived') step = 'Arrival recorded · Awaiting spoken confirmation';
                else step = 'Visit claimed · ' + phase;
            }
            title = 'Visit ' + row.recipient + (row.place_name ? ' at ' + row.place_name : '') + ' · ' + step;
            detail = row.recipient_plugin + ' · ' + row.recipient_form_id
                + (row.when === 'on_return' ? ' · On return' : ' · Requested immediately')
                + ' · Revision ' + row.revision + ' · Recorded ' + stamp(row.recorded_at);
        }
        const routine = group === 'routines' && row.cancel_revision;
        const action = routine || (group === 'commitments' && row.revision)
            ? h('button', {type: 'button', text: routine ? 'Cancel routine' : 'Drop commitment'}) : null;
        if (action) action.addEventListener('click', () => withdraw(group, row, identity, title));
        return h('details', {'data-key': JSON.stringify([group, row.id, row.npc_form_id, row.npc_plugin.toLowerCase()]),
            'data-claimed': row.claimed || false},
            h('summary', {}, h('strong', {text: row.npc_name}), h('span', {text: title})),
            h('p', {text: identity + ' · ' + row.id}), h('p', {class: 'synth-muted', text: detail}), action);
    }

    // Confirm the displayed row. Never retry a write after an uncertain response.
    async function withdraw(group, row, identity, title) {
        const currentRow = () => data?.[group].includes(row) && !signal.aborted && !document.hidden;
        const routine = group === 'routines';
        const question = routine ? 'Permanently cancel this daily routine for ' : 'Drop this commitment for ';
        if (!currentRow() || !window.confirm(question + row.npc_name + '?\n' + identity + ' · #' + row.id
            + '\n' + (routine ? title + ' · Revision ' + row.revision : row.task_text)
            + '\n\n' + (routine ? effect : 'This closes the reminder permanently. It cannot stop movement.'))
            || !currentRow()) return;
        request?.abort();
        const body = {id: row.id, revision: routine ? row.cancel_revision : row.revision, load: data.load,
            confirm: routine ? 'CANCEL_ROUTINE' : 'DROP'};
        clearTimeout(timer);
        const current = request = new AbortController();
        const timeout = setTimeout(() => current.abort(), 12000);
        clear('Verifying the loaded game…');
        try {
            const reply = await api.json(url.root('/edit/automations'), {
                method: 'POST', purpose: api.EDIT, body, signal: current.signal,
            });
            if (reply.ok !== true || (routine ? reply.cancelled : reply.dropped) !== true) throw new Error();
            if (current === request) status(result, routine ? 'Routine removed. ' + effect : 'Commitment dropped.');
        } catch (error) {
            if (current === request) {
                const conflict = routine ? 'Game or routine could not be verified. Nothing was cancelled.'
                    : 'Game or commitment could not be verified. Nothing was dropped.';
                const uncertain = routine ? 'Cancellation unconfirmed.' : 'Drop unconfirmed.';
                uncertainWrite = error.status !== 409;
                status(result, uncertainWrite ? uncertain + ' Refresh to verify the saved state.' : conflict, 'error');
            }
        } finally {
            clearTimeout(timeout);
            if (current === request) {
                resultLoad = body.load;
                request = null;
                load();
            }
        }
    }

    // Only terminal records belong here. Older overviews omit this list.
    function recentVisits(query) {
        if (!data.social || !Array.isArray(data.recent_visits)) return null;
        const outcomes = {completed: 'Recorded complete', cancelled: 'Cancelled', failed: 'Failed'};
        const rows = [];
        for (const row of data.recent_visits.slice(0, 5)) {
            if (!row || !Object.hasOwn(outcomes, row.status)) continue;
            const detail = row.npc_name + ' → ' + row.recipient + (row.place_name ? ' at ' + row.place_name : '')
                + (row.when === 'on_return' ? ' · On return' : ' · Requested immediately')
                + ' · ' + outcomes[row.status];
            const actors = row.npc_plugin + ' · ' + row.npc_form_id + ' → ' + row.recipient_plugin + ' · ' + row.recipient_form_id;
            const item = h('li', {'data-outcome': row.status}, h('span', {text: stamp(row.recorded_at)}),
                h('span', {text: detail, title: actors}));
            if (!query || (item.textContent + ' ' + actors + ' ' + row.id).toLowerCase().includes(query)) rows.push(item);
        }
        return rows.length ? h('details', {class: 'visit-history', 'data-key': 'recent-visits'},
            h('summary', {text: 'Recent visits (' + rows.length + ')'}), h('ul', {}, rows)) : null;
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
            const history = key === 'visits' && recentVisits(query);
            if (history) {
                history.open = open.has(history.dataset.key);
                if (sameLoad && focused === history.dataset.key) focus = history.firstChild;
            }
            if (cards.length || history) sections.push(h('section', {},
                h('h2', {text: label + (cards.length ? ' (' + cards.length + ')' : '')}),
                cards.length ? h('div', {class: 'work-grid'}, cards) : null,
                history && h('div', {class: 'work-grid'}, history)));
        }
        work.replaceChildren(...sections);
        if (focused) (focus || refresh).focus({preventScroll: true});
        context.textContent = data.playthrough + ' · ' + data.runtime + ' · Last context ' + stamp(data.context_at)
            + (data.social ? '' : ' · Social visits unavailable for this runtime');
        const message = count ? count + (count === 1 ? ' entry' : ' entries')
            : sections.length ? 'No active entries shown.'
            : query || kind.value ? 'No entries match these filters.' : 'No routines, commitments or visits to show.';
        if (line.textContent !== message) status(line, message);
    }

    // Remove stale records when their context is unavailable.
    function clear(message, type, keepUncertain = false) {
        if (!keepUncertain || !uncertainWrite) {
            resultLoad = null;
            uncertainWrite = false;
        }
        result.hidden = !resultLoad;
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
            if (resultLoad !== next.load) {
                resultLoad = null;
                uncertainWrite = false;
            }
            result.hidden = !resultLoad;
            data = next;
            render(sameLoad);
        } catch {
            if (current === request) clear('Could not read automations. Select Refresh to retry.', 'error', true);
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
