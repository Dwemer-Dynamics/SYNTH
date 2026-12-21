/**
 * Server Logs (templates/control-server-logs.twig): the server's logs as one newest-first timeline from
 * GET /api/v1/control/server-logs. The filters live in the address, so a reload or a shared link shows the same view.
 * Load older follows the cursor. Live asks every few seconds, while the page is visible, for the entries appended since
 * the last read (after=<tail>), and stops on its own after 15 minutes or repeated failures; when the files rotate it
 * reloads the view. Trace on an entry filters every log by its request ID.
 *
 * Diagnose: the connector line is read on load (no model call). A question is sent only when the player presses Ask
 * (POST .../server-logs/assist), with the earlier turns and the pinned entries. Every value is placed as text.
 */
SynthUi.page('server-logs', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const LEVELS = ['error', 'warn', 'info', 'debug'];
    const LEVEL_SHORT = {error: 'ERR', warn: 'WRN', info: 'INF', debug: 'DBG'};
    const RANGES = ['', '900', '3600', '21600', '86400', '604800'];
    const LIMITS = ['100', '200', '500'];
    const MAX_ROWS = 1500;
    const LIVE_INTERVAL = 4000;
    const LIVE_LIMIT = 15 * 60 * 1000;
    const MAX_PINNED = 8;

    const form = root.querySelector('[data-filters]');
    const sourceSelect = root.querySelector('[data-source]');
    const line = root.querySelector('[data-status]');
    const list = root.querySelector('[data-lines]');
    const empty = root.querySelector('[data-empty]');
    const older = root.querySelector('[data-older]');
    const newButton = root.querySelector('[data-new]');
    const liveButton = root.querySelector('[data-live]');

    // ---- the view's filters, from the address ----
    const params = new URLSearchParams(window.location.search);
    const text = (name, size) => (params.get(name) ?? '').replace(/[\u0000-\u001F\u007F]/g, '').trim().slice(0, size);
    const levelList = (params.get('levels') ?? '').split(',').filter(level => LEVELS.includes(level));
    const state = {
        source: /^[a-z][a-z0-9-]{0,31}$/.test(params.get('source') ?? '') ? params.get('source') : '',
        range: RANGES.includes(params.get('range') ?? '') ? params.get('range') ?? '' : '',
        levels: levelList.length ? levelList : LEVELS.slice(),
        q: text('q', 80),
        request: /^[A-Za-z0-9_.:-]{1,80}$/.test(params.get('request') ?? '') ? params.get('request') : '',
        limit: LIMITS.includes(params.get('limit') ?? '') ? params.get('limit') : '200',
    };
    const pageUrl = changes => url.ui('/', {section: 'control', tab: 'srvlogs', ...addressOf(state), ...changes});
    const addressOf = s => ({source: s.source, range: s.range, levels: s.levels.length === LEVELS.length ? '' : s.levels.join(','),
        q: s.q, request: s.request, limit: s.limit === '200' ? '' : s.limit});
    const filtered = Boolean(state.source || state.range || state.q || state.request || state.levels.length !== LEVELS.length);

    form.elements.range.value = state.range;
    form.elements.q.value = state.q;
    form.elements.request.value = state.request;
    form.elements.limit.value = state.limit;
    for (const box of form.querySelectorAll('input[name="levels"]')) box.checked = state.levels.includes(box.value);
    const clear = root.querySelector('[data-clear]');
    clear.href = url.ui('/', {section: 'control', tab: 'srvlogs'});
    clear.hidden = !filtered;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        const levels = data.getAll('levels').map(String);
        window.location.assign(pageUrl({source: String(data.get('source') ?? ''), range: String(data.get('range') ?? ''),
            levels: levels.length === LEVELS.length || !levels.length ? '' : levels.join(','),
            q: String(data.get('q') ?? '').trim(), request: String(data.get('request') ?? '').trim(),
            limit: data.get('limit') === '200' ? '' : String(data.get('limit') ?? '')}));
    });

    // The query every read of this view shares.
    const query = extra => {
        const q = new URLSearchParams();
        if (state.source) q.set('sources', state.source);
        if (state.levels.length !== LEVELS.length) q.set('levels', state.levels.join(','));
        if (state.q) q.set('q', state.q);
        if (state.request) q.set('request', state.request);
        if (state.range) q.set('since', new Date(Date.now() - Number(state.range) * 1000).toISOString().slice(0, 19) + 'Z');
        q.set('limit', state.limit);
        for (const [key, value] of Object.entries(extra)) q.set(key, value);
        return url.root('/control/server-logs?' + q.toString());
    };

    // ---- trace banner ----
    if (state.request) {
        root.querySelector('[data-trace]').hidden = false;
        root.querySelector('[data-trace-id]').textContent = state.request;
        root.querySelector('[data-trace-requests]').href = url.ui('/', {section: 'control', tab: 'requests', request: state.request});
    }

    // ---- entries ----
    const labels = {};
    const pinned = new Map();
    const pinnedLine = root.querySelector('[data-pinned]');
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
    const formatUtcTime = value => {
        if (value === null || value === undefined || value === '') return '';
        const text = String(value).trim();
        const date = new Date(text);
        if (Number.isNaN(date.getTime())) return text;
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit', timeZone: 'UTC'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}\u00a0UTC`;
    };
    let useLocalTime = true;
    const tzButton = root.querySelector('[data-tz]');
    const time = value => (useLocalTime ? formatLocalTime(value) : formatUtcTime(value));
    const refreshDisplayedTimes = () => {
        list.querySelectorAll('time[data-raw-ts]').forEach(node => {
            node.textContent = time(node.dataset.rawTs);
        });
        list.querySelectorAll('[data-fact-time]').forEach(node => {
            node.textContent = useLocalTime ? 'Time' : 'Time (UTC)';
        });
    };
    if (tzButton) {
        const updateTzButton = () => {
            tzButton.textContent = useLocalTime ? 'Show UTC' : 'Show Local Time';
            tzButton.setAttribute('aria-pressed', useLocalTime ? 'false' : 'true');
        };
        updateTzButton();
        tzButton.addEventListener('click', () => {
            useLocalTime = !useLocalTime;
            updateTzButton();
            refreshDisplayedTimes();
        });
    }
    // Suppress duplicate reason when it repeats the event suffix ("save.recorded" + "recorded") or message text.
    const summaryMessage = row => {
        const msg = String(row.message ?? '').trim();
        const ev = String(row.event ?? '').trim();
        const reason = String(row.reason ?? '').trim();
        const showReason = Boolean(reason)
            && !(ev && ev.endsWith('.' + reason))
            && !(msg && msg.toLowerCase().includes(reason.toLowerCase()));
        const parts = [];
        if (ev && !msg.startsWith(ev)) parts.push(ev);
        if (showReason) parts.push(reason);
        if (msg) parts.push(msg);
        if (parts.length) return parts.join(' ');
        return (row.detail ?? '').split('\n')[0] || '(no text)';
    };
    const plain = row => `${row.ts} ${String(row.severity).toUpperCase()} ${row.source} ${row.component ?? ''}${row.request_id ? ' rid=' + row.request_id : ''} ${row.message}`
        + (row.detail ? '\n' + row.detail : '');
    const download = root.querySelector('[data-download]');
    const exportStatus = root.querySelector('[data-export-status]');
    const displayed = new WeakMap();

    // Freeze only rendered entries in list order, excluding pending Live updates and trimmed rows.
    download?.addEventListener('click', () => {
        const rows = Array.from(list.children, item => displayed.get(item));
        if (!rows.length) return;
        try {
            const file = new Blob([rows.join('\n') + '\n'], {type: 'text/plain;charset=utf-8'});
            const href = URL.createObjectURL(file);
            window.setTimeout(() => URL.revokeObjectURL(href), 30000);
            h('a', {href, download: 'synth-server-logs.txt'}).click();
            status(exportStatus, 'Download requested.');
        } catch {
            status(exportStatus, 'Could not prepare the download.', 'error');
        }
    });
    const showPinned = () => {
        pinnedLine.textContent = pinned.size ? `${pinned.size} ${pinned.size === 1 ? 'entry' : 'entries'} pinned for Diagnose.` : 'No entries pinned.';
    };
    const entry = row => {
        const severity = LEVELS.includes(row.severity) ? row.severity : 'info';
        const key = `${row.source}|${row.ts}|${row.message}`;
        const rowText = plain(row);
        const pin = h('input', {type: 'checkbox', 'aria-label': 'Pin for Diagnose'});
        pin.checked = pinned.has(key);
        pin.addEventListener('change', () => {
            if (pin.checked && pinned.size >= MAX_PINNED) {
                pin.checked = false;
                status(line, `Pin at most ${MAX_PINNED} entries.`, 'error');
                return;
            }
            if (pin.checked) pinned.set(key, rowText.slice(0, 1500)); else pinned.delete(key);
            showPinned();
        });
        const facts = [['time', row.ts], ['Log', labels[row.source] ?? row.source], ['Component', row.component], ['Where', row.where], ['Request ID', row.request_id]]
            .filter(([, value]) => value);
        const copy = h('button', {type: 'button', text: 'Copy row'});
        const feedback = h('span', {class: 'synth-status slv-status', role: 'status'});
        copy.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(rowText);
                status(feedback, 'Row copied.');
            } catch {
                status(feedback, 'Clipboard unavailable. Select and copy the text manually.', 'error');
            }
        });
        const actions = [copy, h('label', {class: 'control-inline'}, pin, 'Pin for Diagnose')];
        if (row.request_id) actions.push(h('a', {class: 'button', href: pageUrl({request: row.request_id, source: '', q: '', range: ''}), text: 'Trace request'}));
        actions.push(feedback);
        const item = h('li', {class: 'slv-line is-' + severity},
            h('details', {},
                h('summary', {},
                    h('time', {class: 'slv-time synth-mono', datetime: String(row.ts ?? ''), title: String(row.ts ?? ''), 'data-raw-ts': String(row.ts ?? ''), text: time(row.ts)}),
                    h('span', {class: 'slv-level-tag', text: LEVEL_SHORT[severity]}),
                    state.source ? null : h('span', {class: 'slv-source', text: labels[row.source] ?? row.source}),
                    h('span', {class: 'slv-message'},
                        summaryMessage(row),
                        row.request_id ? h('small', {class: 'synth-muted', text: '  Request ' + row.request_id}) : null,
                        row.detail ? h('span', {class: 'slv-detail-hint synth-muted', text: 'Entry details'}) : null)),
                h('div', {class: 'slv-body'},
                    h('dl', {class: 'control-summary'}, facts.map(([name, value]) => name === 'time'
                        ? h('div', {}, h('dt', {'data-fact-time': true, text: useLocalTime ? 'Time' : 'Time (UTC)'}), h('dd', {}, h('time', {class: 'control-time', datetime: String(value), title: String(value), 'data-raw-ts': String(value), text: time(value)})))
                        : h('div', {}, h('dt', {text: name}), h('dd', {text: value})))),
                    row.detail ? h('pre', {class: 'control-pre', text: row.detail}) : null,
                    h('div', {class: 'synth-toolbar'}, actions))));
        displayed.set(item, rowText);
        return item;
    };
    const trim = () => {
        while (list.children.length > MAX_ROWS) list.lastElementChild.remove();
        if (!download) return;
        download.hidden = false;
        const count = list.children.length;
        download.disabled = !count;
        download.textContent = `Download ${count} displayed ${count === 1 ? 'row' : 'rows'} (.txt)`;
    };

    let cursor = null;
    let tail = null;
    let reading = false;
    const load = async more => {
        if (reading) return;
        reading = true;
        older.disabled = true;
        if (!more) status(line, 'Loading the logs…');
        try {
            const data = await api.json(query(more && cursor ? {cursor} : {}), {signal});
            const items = Array.isArray(data.items) ? data.items : [];
            if (!more) {
                list.replaceChildren();
                timeline++;
                held = [];
                newButton.hidden = true;
                tail = typeof data.tail === 'string' ? data.tail : null;
            }
            list.append(...items.map(entry));
            trim();
            cursor = typeof data.next_cursor === 'string' ? data.next_cursor : null;
            older.hidden = !cursor || list.children.length >= MAX_ROWS;
            empty.hidden = list.children.length > 0;
            const missing = Array.isArray(data.missing) && state.source && data.missing.includes(state.source) ? ' This log has not been written yet.' : '';
            status(line, `Showing ${list.children.length} ${list.children.length === 1 ? 'entry' : 'entries'}, newest first.${missing}`);
        } catch (error) {
            if (error?.name === 'AbortError') return;
            if (error?.code === 'refresh') { cursor = null; reading = false; return load(false); }
            status(line, error?.message || 'The logs could not be read.', 'error');
        } finally {
            reading = false;
            older.disabled = false;
        }
    };
    older.addEventListener('click', () => load(true));
    root.querySelector('[data-refresh]').addEventListener('click', () => load(false));

    // ---- live mode ----
    let liveTimer = 0;
    let liveSince = 0;
    let failures = 0;
    let held = [];
    let timeline = 0;
    let liveSession = 0;
    const viewport = root.querySelector('.slv-scroll');
    const atTop = () => viewport.scrollTop <= 0;
    const setLive = on => {
        liveSession++;
        window.clearTimeout(liveTimer);
        liveButton.setAttribute('aria-pressed', on ? 'true' : 'false');
        liveButton.textContent = on ? 'Live: On' : 'Live: Off';
        liveSince = on ? Date.now() : 0;
        failures = 0;
        if (on) liveTimer = window.setTimeout(poll, LIVE_INTERVAL);
    };
    const release = () => {
        list.prepend(...held.map(entry));
        held = [];
        newButton.hidden = true;
        trim();
        empty.hidden = list.children.length > 0;
    };
    newButton.addEventListener('click', () => { release(); viewport.scrollTop = 0; });
    const poll = async () => {
        if (!liveSince) return;
        const session = liveSession;
        if (Date.now() - liveSince > LIVE_LIMIT) { setLive(false); status(line, 'Live updates paused after 15 minutes. Turn Live on to continue.'); return; }
        if (document.visibilityState === 'visible' && tail && !reading) {
            const previous = timeline;
            try {
                const data = await api.json(query({after: tail}), {signal});
                if (session !== liveSession) return;
                // A full refresh supersedes any poll started on the previous timeline.
                if (previous !== timeline) {
                    if (liveSince) liveTimer = window.setTimeout(poll, LIVE_INTERVAL);
                    return;
                }
                failures = 0;
                if (Array.isArray(data.refresh) && data.refresh.length) { await load(false); } else {
                    tail = typeof data.tail === 'string' ? data.tail : tail;
                    const items = Array.isArray(data.items) ? data.items : [];
                    if (items.length) {
                        held = items.concat(held).slice(0, MAX_ROWS);
                        if (atTop()) release(); else { newButton.hidden = false; newButton.textContent = `${held.length} new ${held.length === 1 ? 'entry' : 'entries'}: show`; }
                    }
                    if (data.gap) status(line, 'Some entries were skipped: more arrived than one read holds. Refresh to see them all.');
                }
            } catch (error) {
                if (error?.name === 'AbortError') return;
                if (session !== liveSession) return;
                if (previous === timeline && ++failures >= 3) { setLive(false); status(line, 'Live updates stopped: ' + (error?.message || 'the server did not answer.'), 'error'); return; }
            }
        }
        if (session === liveSession && liveSince) liveTimer = window.setTimeout(poll, LIVE_INTERVAL);
    };
    liveButton.addEventListener('click', () => setLive(liveButton.getAttribute('aria-pressed') !== 'true'));

    // Distro uses its own consent, conversation and cancellation. Never forward the Diagnose transcript or pins.
    const distro = root.querySelector('[data-distro]');
    if (distro) {
        const pair = distro.querySelector('[data-pair]');
        const disconnect = distro.querySelector('[data-disconnect]');
        const compose = distro.querySelector('form');
        const submit = compose.querySelector('button');
        const note = distro.querySelector('[data-distro-status]');
        const answer = distro.querySelector('[data-answer]');
        let owner = '', turnId = '', timer;
        const send = (action, fields = {}) => api.json(url.root('/assistant/' + action), {
            method: 'POST', signal, purpose: 'distro-assistant', body: {owner, ...fields},
        });
        const update = (text, ready = false) => {
            note.textContent = text;
            pair.disabled = !!owner;
            disconnect.disabled = !owner;
            submit.disabled = !ready;
        };
        pair.addEventListener('click', async () => {
            owner = Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
            answer.textContent = '';
            pair.disabled = true;
            note.textContent = 'Checking the local registration…';
            try {
                const reply = await send('pair');
                if (reply.state !== 'paired') {
                    owner = '';
                    return update('Another turn is active. Try again after it ends.');
                }
                turnId = reply.next;
                update('Paired with ' + reply.engine + '. Disconnect before changing engines.', true);
            } catch {
                owner = '';
                update('Pairing failed. Check the SYNTH web registration, callback and engine in DwemerDistro.');
            }
        });
        const advance = async (action, tab, fields) => {
            try {
                const reply = await send(action, {turn: turnId, ...fields});
                if (tab !== owner || signal.aborted) return;
                if (['submitted', 'queued', 'running'].includes(reply.state)) {
                    update('Assistant ' + reply.state + '…');
                    timer = window.setTimeout(() => advance('poll', tab), 2000);
                    return;
                }
                if (reply.state === 'outcome_unknown') {
                    owner = turnId = '';
                    return update('Outcome unknown. Check Launcher history before reconnecting.');
                }
                turnId = reply.next;
                answer.textContent = typeof reply.answer === 'string' ? reply.answer : '';
                update('Assistant turn ' + reply.state + '.', !!turnId);
            } catch {
                if (tab === owner) update('Outcome unknown. Disconnect and check Launcher history before asking again.');
            }
        };
        compose.addEventListener('submit', event => {
            event.preventDefault();
            const message = compose.elements.message.value.trim();
            if (!message || submit.disabled) return;
            answer.textContent = '';
            update('Sending…');
            advance('ask', owner, {message});
        });
        disconnect.addEventListener('click', async () => {
            window.clearTimeout(timer);
            const closing = send('disconnect');
            owner = '';
            disconnect.disabled = submit.disabled = true;
            answer.textContent = '';
            try {
                const reply = await closing;
                if (reply.state === 'disconnected') return update('Disconnected.');
                const cancellation = reply.state === 'cancel_requested' ? 'Cancellation requested.'
                    : reply.state === 'cancel_not_requested' ? 'Cancellation was not requested.'
                    : 'Cancellation status unknown.';
                update('Disconnected. ' + cancellation + ' Check Launcher history.');
            } catch {
                update('Disconnect unconfirmed. Callback access for a running turn expires after one minute without polling.');
            }
        });
        signal.addEventListener('abort', () => window.clearTimeout(timer), {once: true});
    }

    // ---- Diagnose ----
    const chat = root.querySelector('[data-chat]');
    const panel = root.querySelector('#slv-panel');
    const toggle = root.querySelector('[data-diagnose]');
    const desktop = window.matchMedia('(min-width: 1280px)');
    const syncPanelTop = () => {
        if (!desktop.matches) {
            panel.style.removeProperty('--slv-panel-top');
            return;
        }
        // Keep the docked Diagnose panel strictly below the top navigation bar and section tabs.
        let top = 12;
        for (const el of document.querySelectorAll('header, .synth-top-nav, .synth-sub-nav, .synth-nav, .synth-page-head, .chim-page-head')) {
            const rect = el.getBoundingClientRect();
            if (rect.height > 0 && rect.bottom > 0 && rect.top < window.innerHeight * 0.5) {
                top = Math.max(top, Math.ceil(rect.bottom) + 8);
            }
        }
        const clamped = Math.min(top, Math.max(12, window.innerHeight - 240));
        panel.style.setProperty('--slv-panel-top', clamped + 'px');
    };
    window.addEventListener('scroll', () => { if (panel.open && desktop.matches) syncPanelTop(); }, {passive: true, signal});
    window.addEventListener('resize', () => { if (panel.open && desktop.matches) syncPanelTop(); }, {passive: true, signal});
    desktop.addEventListener('change', () => { if (panel.open) panel.close(); }, {signal});
    toggle.addEventListener('click', () => {
        if (panel.open) return panel.close();
        syncPanelTop();
        if (desktop.matches) panel.show();
        else panel.showModal();
        toggle.setAttribute('aria-expanded', 'true');
    });
    panel.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => panel.close()));
    panel.addEventListener('keydown', event => {
        if (event.key === 'Escape') panel.close();
    });
    panel.addEventListener('close', () => {
        toggle.setAttribute('aria-expanded', 'false');
        toggle.focus();
    });
    const ask = root.querySelector('[data-ask]');
    const askButton = root.querySelector('[data-ask-button]');
    const connectorLine = root.querySelector('[data-connector]');
    const history = [];
    let available = false;
    const linkOf = link => {
        if (!link || typeof link !== 'object') return null;
        if (link.request_log) return h('a', {href: url.ui('/', {section: 'control', tab: 'requests', record: String(link.request_log)}), text: 'Open in Request Logs'});
        if (link.request) return h('a', {href: pageUrl({request: String(link.request), source: '', q: '', range: ''}), text: 'Trace'});
        if (link.source) return h('a', {href: pageUrl({source: String(link.source), q: String(link.q ?? ''), request: '', range: '',
            levels: String(link.levels ?? '')}), text: 'Open log'});
        return null;
    };
    const turn = (role, body, steps = []) => chat.append(h('div', {class: 'slv-turn is-' + role},
        h('p', {class: 'slv-turn-who', text: role === 'user' ? 'You' : 'Diagnose'}),
        steps.length ? h('ul', {class: 'slv-steps'}, steps.map(step => h('li', {}, String(step.summary ?? step.tool ?? ''), ' ', linkOf(step.link)))) : null,
        h('p', {class: 'slv-turn-text', text: body})));
    const readConnector = async () => {
        try {
            const data = await api.json(url.root('/control/server-logs/assist'), {signal});
            available = Boolean(data.available);
            connectorLine.textContent = available
                ? `Uses the Summaries connector: ${data.connector?.label ?? ''}${data.connector?.model ? ' (' + data.connector.model + ')' : ''}. It runs only when you press Ask.`
                : 'Diagnose needs a Summaries connector. Choose one under Settings > AI & Voice.';
        } catch (error) {
            if (error?.name === 'AbortError') return;
            connectorLine.textContent = 'Diagnose is unavailable: ' + (error?.message || 'the server did not answer.');
        }
        askButton.disabled = !available;
    };
    ask.addEventListener('submit', async event => {
        event.preventDefault();
        const question = String(ask.elements.question.value ?? '').trim();
        if (!question || !available) return;
        askButton.disabled = true;
        turn('user', question);
        const waiting = h('p', {class: 'synth-muted', role: 'status', text: 'Reading the logs… this can take a minute.'});
        chat.append(waiting);
        try {
            const reply = await api.send(url.root('/control/server-logs/assist'), {method: 'POST', purpose: 'diagnose', signal,
                body: {question, history: history.slice(-8), pinned: [...pinned.values()], source: state.source || 'all'}});
            waiting.remove();
            if (!reply.ok) {
                turn('assistant', reply.data?.error || `Diagnose failed (HTTP ${reply.status}).`);
                return;
            }
            const answer = String(reply.data?.answer ?? '');
            turn('assistant', answer, Array.isArray(reply.data?.steps) ? reply.data.steps : []);
            history.push({role: 'user', text: question.slice(0, 3000)}, {role: 'assistant', text: answer.slice(0, 3000)});
            ask.elements.question.value = '';
        } catch (error) {
            waiting.remove();
            if (error?.name === 'AbortError') return;
            turn('assistant', error?.message || 'Diagnose could not be reached.');
        } finally {
            askButton.disabled = !available;
        }
    });

    // ---- start ----
    const start = async () => {
        try {
            const data = await api.json(url.root('/control/server-logs?view=sources'), {signal});
            for (const item of Array.isArray(data.sources) ? data.sources : []) {
                if (typeof item?.id !== 'string') continue;
                labels[item.id] = String(item.label ?? item.id);
                sourceSelect.append(h('option', {value: item.id, text: labels[item.id] + (item.size ? '' : ' (empty)')}));
            }
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
        if (state.source && !labels[state.source]) state.source = '';
        sourceSelect.value = state.source;
        await load(false);
    };
    showPinned();
    start();
    readConnector();
    return () => { liveSince = 0; window.clearTimeout(liveTimer); };
});
