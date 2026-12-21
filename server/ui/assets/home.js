/**
 * Home (templates/home.twig). On load it reads, never writes: GET /api/v1/home/summary (counts, dialogue, quests,
 * world state, LLM request counts and Fallout stats), GET /api/v1/home/dialogue-words, GET /api/v1/health (server and
 * database), and the read-only edit API for the active playthrough and the connector counts. Nothing here calls an AI provider or the game on load.
 *
 * Test LLM runs only when pressed: it asks the legacy connector test (ui/api/profile_connector_tests.php, the test
 * the Profiles page runs) for its plan, picks the default NPC profile's Standard LLM, and POSTs one test of that
 * connector, which sends one short request to its provider.
 */
SynthUi.page('home', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const number = value => (Number.isFinite(Number(value)) ? Number(value).toLocaleString() : '–');
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    // How long ago a Unix time was, in words ("3 min ago").
    const ago = seconds => {
        const diff = Math.max(0, Date.now() / 1000 - seconds);
        if (diff < 90) return 'just now';
        if (diff < 5400) return Math.round(diff / 60) + ' min ago';
        if (diff < 129600) return Math.round(diff / 3600) + ' h ago';
        return Math.round(diff / 86400) + ' days ago';
    };
    // The game's reported date and time ("October 23, 2287 · 9:05 AM"), or '' when it was not reported.
    const gameTime = t => {
        if (!t) return '';
        const parts = [];
        const [y, m, d] = [Number(t.year), Number(t.month), Number(t.day)];
        if (y > 0 && m >= 1 && m <= 12 && d > 0) parts.push(`${MONTHS[m - 1]} ${d}, ${y}`);
        if (Number.isFinite(Number(t.hour))) {
            const raw = Math.min(23.999, Math.max(0, Number(t.hour)));
            const hour = Math.floor(raw);
            const minute = Math.floor((raw - hour) * 60);
            parts.push(`${hour % 12 || 12}:${String(minute).padStart(2, '0')} ${hour >= 12 ? 'PM' : 'AM'}`);
        }
        return parts.join(' · ');
    };

    // Service tiles and alerts. A tile's state is ok, warn, error, off or pending; the hero shows the worst.
    const tiles = new Map([...root.querySelectorAll('[data-health]')].map(tile => [tile.dataset.health, tile]));
    const tile = (key, state, value, sub = '') => {
        const node = tiles.get(key);
        if (!node) return;
        node.dataset.state = state;
        node.querySelector('[data-value]').textContent = value;
        const subNode = node.querySelector('[data-sub]');
        subNode.textContent = sub;
        subNode.title = sub;
        paint();
    };
    const alerts = new Map();
    const alertList = $('[data-home-alerts]');
    const alert = (key, kind, text, help, href, link) => { alerts.set(key, {kind, text, help, href, link}); paint(); };
    const clear = key => { alerts.delete(key); paint(); };
    const paint = () => {
        alertList.replaceChildren(...[...alerts.values()].map(a => h('li', {class: 'hd-alert is-' + a.kind},
            h('span', {class: 'hd-alert-text'}, h('strong', {text: a.text}), ' ', a.help),
            a.href && a.link ? h('a', {class: 'hd-link', href: url.ui(a.href), text: a.link}) : null)));
        alertList.hidden = alerts.size === 0;
        const states = [...tiles.values()].map(node => node.dataset.state);
        const overall = $('[data-home-overall]');
        const [state, text] = states.includes('error') ? ['error', 'Needs attention']
            : states.includes('pending') ? ['pending', 'Checking…']
            : states.includes('warn') ? ['warn', 'Working, with warnings'] : ['ok', 'All Systems Nominal'];
        overall.dataset.state = state;
        overall.querySelector('[data-overall-text]').textContent = text;
    };

    // GET a JSON answer; null when it fails (the caller words the failure). 503 answers still carry JSON.
    const read = async path => {
        try {
            const answer = await api.send(path, {signal});
            return answer.readable ? answer : null;
        } catch (error) {
            if (error?.name === 'AbortError') throw error;
            return null;
        }
    };

    const loadHealth = async () => {
        const answer = await read(url.root('/health'));
        const data = answer?.data ?? {};
        if (!answer) {
            tile('server', 'error', 'No answer', 'The health check did not answer');
            tile('db', 'error', 'Unknown');
            alert('server', 'error', 'The server health check failed.', 'Open System Health for details.', '/?section=control&tab=health', 'System Health');
            return;
        }
        const worker = data.background_processor === true;
        tile('server', data.status === 'ok' ? (worker ? 'ok' : 'warn') : 'error', data.status === 'ok' ? 'Online' : 'Degraded',
            [data.version ? 'v' + data.version : '', worker ? 'worker running' : 'worker stopped'].filter(Boolean).join(' · '));
        if (data.database === true) {
            tile('db', data.schema === true ? 'ok' : 'warn', 'Connected', data.schema === true ? 'Schema current' : 'Schema ' + (data.schema_migrations || 'not current'));
        } else {
            tile('db', 'error', 'Unavailable', 'SYNTH cannot reach PostgreSQL');
            alert('db', 'error', 'The database is unavailable.', 'Start PostgreSQL, then refresh.', '/?section=control&tab=health', 'System Health');
        }
        if (data.status !== 'ok' && data.database === true) {
            alert('server', 'warn', 'The server reports a degraded state.', String(data.error || ''), '/?section=control&tab=health', 'System Health');
        }
    };

    // Connector counts from the edit API: limit=1 reads the total without the rows.
    const loadConnectors = async () => {
        const count = async entity => {
            const answer = await read(url.edit('/' + entity + '?limit=1'));
            return answer?.ok && Number.isFinite(answer.data?.total) ? answer.data.total : null;
        };
        const [llm, tts, stt] = await Promise.all([count('llm-connector'), count('tts-connector'), count('stt-connector')]);
        if (llm === null) tile('llm', 'error', 'Unknown', 'Connectors could not be read');
        else if (llm === 0) {
            tile('llm', 'error', 'Not set up', 'No LLM connector');
            alert('llm', 'error', 'No AI model is set up.', 'NPCs cannot answer until an LLM connector is saved.', '/configuration?tab=llm', 'LLM connectors');
        } else tile('llm', 'ok', 'Configured', llm + ' connector' + (llm === 1 ? '' : 's') + ' · press Test LLM to check');
        if (tts === null) tile('tts', 'warn', 'Unknown');
        else if (tts === 0) {
            tile('tts', 'warn', 'Text only', 'No TTS connector');
            alert('tts', 'warn', 'NPCs have no voice.', 'Add a TTS connector to hear them speak.', '/configuration?tab=ttscfg', 'TTS connectors');
        } else tile('tts', 'ok', 'Configured', tts + ' connector' + (tts === 1 ? '' : 's'));
        if (stt === null) tile('stt', 'warn', 'Unknown');
        else tile('stt', stt === 0 ? 'off' : 'ok', stt === 0 ? 'Off' : 'Configured', stt === 0 ? 'Optional: speak to NPCs' : stt + ' connector' + (stt === 1 ? '' : 's'));
    };

    // Initialize SYNTH: check whether Locations or Missing Voice Samples still need initialization.
    // Handles 404 or network errors silently so standalone UI sessions log no console errors.
    const loadInitStatus = async () => {
        try {
            const response = await fetch(url.root('/init-status'), {cache: 'no-store', credentials: 'same-origin', headers: {Accept: 'application/json'}, signal});
            if (!response.ok) return;
            const data = await response.json().catch(() => null);
            if (!data || data.needs_init !== true) {
                clear('init');
                return;
            }
            const steps = [['locations', 'Locations'], ['voices', 'Missing Voice Samples']]
                .filter(([key]) => data[key]?.needs_sync === true)
                .map(([, label]) => label);
            const pending = steps.length ? steps.join(' and ') : 'Locations or Missing Voice Samples';
            alert('init', 'warn', 'SYNTH is not initialized for this load order.',
                `Still to initialize: ${pending}. Load a save in Fallout 4 so SYNTH can finish initializing in the background.`,
                '/quickstart', 'Quickstart');
        } catch (error) {
            if (error?.name === 'AbortError') throw error;
        }
    };

    // The active playthrough (edit API, read-only).
    const loadPlaythrough = async () => {
        const answer = await read(url.edit('/playthrough-profile?limit=1&filter[is_active]=true'));
        const active = answer?.ok ? answer.data?.items?.[0] : null;
        $('[data-home-status]').textContent = active ? 'Active' : answer?.ok ? 'None' : 'Unknown';
        $('[data-home-character]').textContent = active ? [active.player_name, active.name].filter(Boolean).join(' · ') || 'Unnamed playthrough' : 'No active playthrough';
        $('[data-home-welcome]').hidden = Boolean(active);
    };

    // LLM requests: a button cycles 24h, 72h, 7d and lifetime.
    const PERIODS = [['24h', '24h'], ['72h', '72h'], ['7d', '7 days'], ['lifetime', 'lifetime']];
    let llmCounts = null;
    let period = 0;
    const showLlm = () => {
        const [key, label] = PERIODS[period];
        const c = llmCounts?.[key];
        $('[data-llm-label]').textContent = `AI Requests (${label})`;
        $('[data-llm-value]').textContent = c?.total ? `${Math.round(c.success * 100 / c.total)}%` : '–';
        $('[data-llm-note]').textContent = !c ? 'Unavailable' : c.total ? `${number(c.success)} of ${number(c.total)} answered` : 'None recorded';
    };
    $('[data-llm-cycle]').addEventListener('click', () => { period = (period + 1) % PERIODS.length; showLlm(); });

    // Share one in-flight read with startup. A retry owns only the request tile.
    const refresh = $('[data-llm-refresh]');
    const requestStatus = $('[data-llm-status]');
    const loadSummary = async (manual = false) => {
        if (signal.aborted || refresh.disabled) return;
        refresh.disabled = true;
        if (manual) status(requestStatus, 'Refreshing request counts…');
        const line = $('[data-summary-status]');
        let data;
        try {
            data = await api.json(url.root('/home/summary'), {signal});
        } catch (error) {
            if (signal.aborted) return;
            if (!manual) {
                status(line, error.message || 'The dashboard figures could not be read.', 'error');
                $('[data-home-dialogue]').replaceChildren(h('p', {class: 'synth-muted', text: 'Not available.'}));
                $('[data-home-quests]').replaceChildren(h('p', {class: 'synth-muted', text: 'Not available.'}));
                tile('game', 'warn', 'Unknown');
            }
        } finally {
            if (!signal.aborted) refresh.disabled = false;
        }
        if (signal.aborted) return;

        if (statsReady && !manual && !statsRequested && !showStats(data?.fallout_stats_stored)) statsFailed();

        // Replace all four periods together so cycling never mixes reads.
        const counts = data?.llm_requests;
        if (PERIODS.every(([key]) => {
            const c = counts?.[key];
            return Number.isSafeInteger(c?.total) && Number.isSafeInteger(c?.success) && c.success >= 0 && c.success <= c.total;
        })) {
            llmCounts = counts;
            $('[data-llm-cycle]').disabled = false;
            status(requestStatus, manual ? 'Request counts refreshed.' : '');
        } else {
            status(requestStatus, llmCounts ? 'Request counts not refreshed. Showing previous counts. Try again.'
                : 'Request counts unavailable. Refresh request counts to retry.', 'error');
        }
        showLlm();
        if (manual || !data) return;

        status(line, '');
        for (const key of ['events', 'locations', 'mods']) {
            if (detailTotals[key] === undefined) $(`[data-count="${key}"]`).textContent = number(data[key]);
        }

        const world = data.world ?? {};
        $('[data-home-gametime]').textContent = gameTime(world.game_time);
        $('[data-home-location]').textContent = world.location ? world.location + (world.interior === true ? ' (interior)' : '') : '';
        const last = Number(data.latest_localts) || 0;
        $('[data-home-activity]').textContent = last ? 'Last event ' + ago(last) : '';
        if (!last) {
            tile('game', 'warn', 'No events yet', 'Load a save in Fallout 4');
            alert('game', 'warn', 'No game events recorded yet.', 'Start Fallout 4 with SYNTH installed and load a save.', '/?section=roleplay&tab=eventlog', 'Event Log');
        } else {
            const recent = Date.now() / 1000 - last < 900;
            tile('game', recent ? 'ok' : 'off', recent ? 'Connected' : 'Idle', 'Last event ' + ago(last));
        }

        const dialogue = Array.isArray(data.dialogue) ? data.dialogue : [];
        $('[data-home-dialogue]').replaceChildren(dialogue.length ? h('ul', {class: 'hd-dialogue'}, ...dialogue.map(line => h('li', {},
            h('p', {class: 'hd-dialogue-text', text: line.text}),
            h('p', {class: 'hd-dialogue-meta synth-muted', text: [line.location, line.localts ? ago(line.localts) : ''].filter(Boolean).join(' · ')}))))
            : h('p', {class: 'synth-muted', text: 'No dialogue has been recorded yet.'}));

        const quests = Array.isArray(data.quests) ? data.quests : [];
        // The summary is capped, so indicate truncation without claiming a total.
        $('#home-quests-heading').textContent = quests.length > 3 ? 'Active quests (first 3)' : 'Active quests';
        $('[data-home-quests]').replaceChildren(quests.length ? h('ul', {class: 'hd-quests'}, ...quests.slice(0, 3).map(q => h('li', {},
            h('p', {class: 'hd-quest-name'}, h('span', {text: q.name || 'Unnamed quest'}), q.status === 'selected' ? h('span', {class: 'synth-pill is-ok', text: 'Tracked'}) : ''),
            h('p', {class: 'synth-muted', text: q.objective || 'No current objective reported.'}))))
            : h('p', {class: 'synth-muted', text: 'No quests reported yet.'}));
    };

    // Keep a cached summary-only template separate from the loaded player's public dialogue.
    const card = $('[data-public-words]');
    if (!card) {
        const legacy = $('[data-home-words]');
        if (legacy) legacy.textContent = 'Reload Home to read word counts.';
    } else {
        card.querySelector('[data-home-words]').remove();
        card.setAttribute('data-home-words', '');
        card.querySelector('[data-words-tools]').hidden = false;
        const svg = card.querySelector('svg');
        const count = card.querySelector('[data-word-count]');
        const line = card.querySelector('[data-words-status]');
        const refresh = card.querySelector('button');
        const details = card.querySelector('details');
        const body = details.querySelector('tbody');
        const cloud = card.querySelector('.home-cloud-box');
        const ns = 'http://www.w3.org/2000/svg';
        const colors = ['var(--synth-accent)', 'var(--synth-accent-bright)', 'var(--synth-text)',
            'color-mix(in srgb, var(--synth-accent), var(--synth-text))', 'var(--synth-text-muted)'];
        let snapshot = null, frame = null, lastWidth = 0, current = null, pending = null;

        // One tab stop for the whole cloud (roving tabindex): the current word is focusable, the rest are reached with keys.
        const words = () => [...svg.querySelectorAll('text')];
        const choose = (target, focus) => {
            for (const word of words()) {
                const chosen = word === target;
                word.setAttribute('tabindex', chosen ? '0' : '-1');
                word.setAttribute('aria-selected', String(chosen));
            }
            current = target?.textContent ?? null;
            if (focus) target?.focus();
        };
        svg.addEventListener('keydown', event => {
            const list = words(), index = list.indexOf(event.target);
            if (index < 0 || event.altKey || event.ctrlKey || event.metaKey) return;
            const positions = {
                ArrowRight: index + 1, ArrowDown: index + 1, ArrowLeft: index - 1, ArrowUp: index - 1,
                Home: 0, End: list.length - 1,
            };
            if (!Object.hasOwn(positions, event.key)) return;
            event.preventDefault();
            const target = list[positions[event.key]];
            if (target) choose(target, true);
        });

        // Measure glyphs in SVG units. If the spiral fills, stack the remaining words below it.
        const draw = () => {
            frame = null;
            if (signal.aborted || !snapshot) return;
            const focused = svg.contains(document.activeElement);
            svg.replaceChildren();
            svg.removeAttribute('hidden');
            count.textContent = '';
            const boxes = [];
            const aspect = Math.max(320, svg.clientWidth || 640) / Math.max(160, svg.clientHeight || 260);
            try {
                for (const [index, item] of snapshot.items.entries()) {
                    const text = document.createElementNS(ns, 'text');
                    text.textContent = item.text;
                    text.setAttribute('font-size', String(Math.log(item.count * 5) * 8 + 20));
                    text.setAttribute('fill', colors[index % colors.length]);
                    text.setAttribute('text-anchor', 'middle');
                    text.setAttribute('tabindex', '-1');
                    text.setAttribute('role', 'option');
                    text.setAttribute('aria-label', item.text + ': ' + item.count + (item.count === 1 ? ' occurrence' : ' occurrences'));
                    svg.append(text);
                    const bounds = text.getBBox();
                    if (![bounds.x, bounds.y, bounds.width, bounds.height].every(Number.isFinite)
                        || bounds.width <= 0 || bounds.height <= 0) throw new Error();

                    const rectangle = (x, y) => ({
                        left: x + bounds.x - 5, top: y + bounds.y - 5,
                        right: x + bounds.x + bounds.width + 5, bottom: y + bounds.y + bounds.height + 5,
                    });
                    let box, x, y;
                    for (let step = 0; step < 3000; step++) {
                        const angle = step * .35, radius = 12 * Math.sqrt(step);
                        x = Math.cos(angle) * radius * aspect;
                        y = Math.sin(angle) * radius;
                        const candidate = rectangle(x, y);
                        if (!boxes.some(other => candidate.left < other.right && candidate.right > other.left
                            && candidate.top < other.bottom && candidate.bottom > other.top)) {
                            box = candidate;
                            break;
                        }
                    }
                    if (!box) {
                        x = 0;
                        y = Math.max(0, ...boxes.map(other => other.bottom)) - bounds.y + 6;
                        box = rectangle(x, y);
                    }
                    boxes.push(box);
                    text.setAttribute('transform', 'translate(' + x + ',' + y + ')');
                    const show = () => { count.textContent = item.text + ' [' + item.count + ']'; };
                    text.addEventListener('mouseenter', show);
                    text.addEventListener('focus', () => {
                        if (current !== item.text) choose(text, false);
                        show();
                    });
                    text.addEventListener('click', () => { choose(text, true); show(); });
                    text.addEventListener('keydown', event => {
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            show();
                        }
                    });
                    text.addEventListener('mouseleave', () => {
                        if (document.activeElement !== text) count.textContent = '';
                    });
                    text.addEventListener('blur', () => { count.textContent = ''; });
                }
                const left = Math.min(...boxes.map(box => box.left)) - 10;
                const top = Math.min(...boxes.map(box => box.top)) - 10;
                const width = Math.max(...boxes.map(box => box.right)) - left + 10;
                const height = Math.max(...boxes.map(box => box.bottom)) - top + 10;
                svg.setAttribute('viewBox', [left, top, width, height].join(' '));
                const list = words();
                choose(list.find(text => text.textContent === current) ?? list[0], focused);
                card.querySelector('[data-layout-status]').textContent = '';
            } catch {
                svg.replaceChildren();
                svg.setAttribute('hidden', '');
                card.querySelector('[data-layout-status]').textContent = 'Cloud layout unavailable. All word counts are listed below.';
            }
        };

        // Reject partial samples and inconsistent rankings before building either view.
        const valid = value => {
            if (value.ok !== true || value.scope !== 'loaded_player_public_dialogue'
                || typeof value.playthrough_id !== 'string' || !value.playthrough_id.trim()
                || typeof value.load_id !== 'string' || !/^[a-f0-9]{64}$/.test(value.load_id)
                || value.sample_limit !== 10000 || value.sampled_lines > 10000 || value.sample_bytes > 8388608
                || !['sampled_lines', 'sample_bytes', 'counted_words', 'distinct_words'].every(key =>
                    Number.isSafeInteger(value[key]) && value[key] >= 0)
                || (!value.sampled_lines && value.sample_bytes) || value.counted_words > value.sample_bytes
                || value.distinct_words > 100000 || !Array.isArray(value.items)
                || value.items.length !== Math.min(100, value.distinct_words)) return false;

            const seen = new Set();
            let sum = 0, previous = null;
            for (const item of value.items) {
                if (typeof item?.text !== 'string' || !/^[a-z0-9_]{3,256}$/.test(item.text) || seen.has(item.text)
                    || !Number.isSafeInteger(item.count) || item.count < 1 || item.count > value.counted_words
                    || (previous && (item.count > previous.count ||
                        (item.count === previous.count && item.text <= previous.text)))) return false;
                seen.add(item.text);
                sum += item.count;
                previous = item;
            }
            const omitted = value.distinct_words - seen.size;
            return sum + omitted <= value.counted_words && value.counted_words <= sum + omitted * (previous?.count ?? 0);
        };

        // A failed refresh cannot confirm the old load. Remove both views before starting a new read.
        const clear = () => {
            snapshot = null;
            cloud.hidden = details.hidden = true;
            svg.replaceChildren();
            body.replaceChildren();
            count.textContent = card.querySelector('[data-layout-status]').textContent = '';
        };
        const load = async () => {
            if (signal.aborted || pending) return;
            const focused = document.activeElement === refresh;
            const previous = snapshot;
            clear();
            refresh.disabled = true;
            status(line, 'Counting dialogue words…');
            const read = pending = new AbortController();
            try {
                const request = AbortSignal.any([signal, read.signal, AbortSignal.timeout(10000)]);
                const value = await api.json(url.root('/home/dialogue-words'), {signal: request});
                if (signal.aborted || pending !== read) return;
                if (request.aborted || !valid(value)) throw new Error();
                if (previous?.playthrough_id !== value.playthrough_id || previous.load_id !== value.load_id) {
                    current = null;
                    details.open = false;
                }
                if (!value.items.length) {
                    status(line, value.sampled_lines ? 'No words remain after filtering.' : 'No matching dialogue in this save.');
                    return;
                }
                snapshot = value;
                for (const item of value.items) {
                    body.append(h('tr', {}, h('td', {text: item.text}), h('td', {text: String(item.count)})));
                }
                cloud.hidden = details.hidden = false;
                status(line, '');
                draw();
            } catch (error) {
                if (signal.aborted || pending !== read) return;
                clear();
                const message = error.status === 409 && error.code === 'no_loaded_save' ? 'Could not identify a loaded save.'
                    : error.status === 409 && error.code === 'invalid_sample' ? 'Could not count the complete sample.'
                    : error.status === 403 ? 'Access to word counts was denied.' : 'Could not read word counts.';
                status(line, message + ' Refresh to retry.', 'error');
            } finally {
                if (!signal.aborted && pending === read) {
                    pending = null;
                    refresh.disabled = false;
                    if (focused && document.activeElement === document.body) refresh.focus();
                }
            }
        };

        const resize = () => {
            if (!snapshot || svg.clientWidth === lastWidth) return;
            lastWidth = svg.clientWidth;
            if (frame === null) frame = requestAnimationFrame(draw);
        };
        const observer = new ResizeObserver(resize);
        observer.observe(card);
        signal.addEventListener('abort', () => {
            observer.disconnect();
            if (frame !== null) cancelAnimationFrame(frame);
        });
        // A restored page may now belong to another save. Retire even a response that ignores cancellation.
        window.addEventListener('pagehide', event => {
            if (!event.persisted) return;
            pending?.abort();
            pending = null;
            clear();
        }, {signal});
        window.addEventListener('pageshow', event => { if (event.persisted) load(); }, {signal});
        refresh.addEventListener('click', load);
        load();
    }

    // Only the presence-aware projection distinguishes stored zeroes from missing settings.
    const stats = $('[data-home-stats]');
    const statsStatus = $('[data-stats-status]');
    const statsAll = $('[data-stats-all]');
    const statsRefresh = $('[data-stats-refresh]');
    let statsRequested = false;
    let quiet = 0;
    const expandStats = expanded => {
        stats.classList.toggle('is-all', expanded);
        // Keep disclosure functional even when the browser has cached the previous grid styles.
        for (const row of stats.querySelectorAll('[data-quiet]')) row.hidden = !expanded;
        statsAll.setAttribute('aria-expanded', String(expanded));
        statsAll.textContent = expanded ? 'Show Fewer' : `Show All (${quiet} more)`;
    };
    // An older cached template must not prevent the other Home cards from starting.
    const statsTools = $('[data-stats-tools]');
    const statsReady = statsTools && stats && statsStatus && statsAll && statsRefresh;
    if (statsReady) {
        stats.classList.add('hd-fo-stats');
        statsTools.classList.add('hd-card-tools');
        statsTools.hidden = false;
        status(statsStatus, 'Loading…');
    } else if (stats) {
        stats.textContent = 'Reload Home to read shared stats.';
    }
    if (statsReady) statsAll.addEventListener('click', () => expandStats(!stats.classList.contains('is-all')));

    // Validate the whole response before replacing any previously displayed rows.
    const showStats = groups => {
        const map = value => value && typeof value === 'object' && !Array.isArray(value);
        const categories = [];
        let hidden = 0;
        let stored = 0;
        if (!map(groups)) return false;
        for (const [category, values] of Object.entries(groups)) {
            if (!category.trim() || !map(values)) return false;
            const rows = [];
            let active = false;
            for (const [name, value] of Object.entries(values)) {
                if (!name.trim() || (value !== null && (!Number.isInteger(value) || value < 0 || value > 2147483647))) return false;
                if (value !== null) stored++;
                if (value > 0) active = true;
                else hidden++;
                rows.push(h('div', {'data-quiet': !value}, h('dt', {text: name}),
                    h('dd', {'data-missing': value === null, text: value === null ? 'Not recorded' : number(value)})));
            }
            if (!rows.length) return false;
            categories.push(h('section', {class: 'hd-fo-category', 'data-quiet': !active},
                h('h3', {text: category}), h('dl', {}, rows)));
        }
        if (categories.length && !stored) return false;
        stats.replaceChildren(...categories);
        stats.hidden = !stored;
        quiet = hidden;
        statsAll.hidden = !quiet;
        expandStats(quiet > 0 && stats.classList.contains('is-all'));
        status(statsStatus, stored ? '' : 'No stored Fallout stats.');
        return true;
    };
    const statsFailed = () => status(statsStatus, 'Could not read shared stats. '
        + (stats.hidden ? '' : 'Previous stats are kept. ') + 'Refresh to retry.', 'error');

    if (statsReady) statsRefresh.addEventListener('click', async () => {
        if (signal.aborted || statsRefresh.disabled) return;
        // Retire the startup summary for this card even if the newer request fails.
        statsRequested = true;
        const focused = document.activeElement === statsRefresh;
        statsRefresh.disabled = true;
        stats.setAttribute('aria-busy', 'true');
        status(statsStatus, 'Reading shared stats…');
        try {
            const read = AbortSignal.any([signal, AbortSignal.timeout(10000)]);
            const data = await api.json(url.root('/home/stats'), {signal: read});
            if (signal.aborted) return;
            if (read.aborted || data.ok !== true || data.scope !== 'shared_settings' || !showStats(data.fallout_stats_stored)) statsFailed();
        } catch {
            if (!signal.aborted) statsFailed();
        } finally {
            if (!signal.aborted) {
                statsRefresh.disabled = false;
                stats.removeAttribute('aria-busy');
                if (focused && document.activeElement === document.body) statsRefresh.focus();
            }
        }
    });

    // The summary can finish after a newer detail read. Keep the verified page total in that case.
    const detailTotals = {};
    // Both identifiers are PostgreSQL bigint strings. Never round them through a JS number.
    const bigint = value => typeof value === 'string' && /^(?:0|-?[1-9]\d{0,18})$/.test(value)
        && BigInt(value) >= -9223372036854775808n && BigInt(value) <= 9223372036854775807n;
    const text = value => value === null || typeof value === 'string';

    // Each dialog owns its request and cursor, including while the other dialog opens.
    for (const key of ['locations', 'mods']) {
        const mods = key === 'mods';
        const scope = mods ? 'shared_plugins' : 'shared_legacy';
        const catalog = $(`[data-${key}-dialog]`);
        const opener = $(`[data-home-${key}]`);
        const previous = catalog.querySelector('[data-prev]');
        const next = catalog.querySelector('[data-next]');
        const restart = catalog.querySelector('[data-refresh]');
        const message = catalog.querySelector('[role="status"]');
        const region = catalog.querySelector('[role="region"]');
        const rows = region.querySelector('tbody');
        let pending = null, offset = 0;

        const validPage = (page, start) => {
            if (page?.ok !== true || page.scope !== scope || page.playthrough_id !== null
                || page.limit !== 50 || page.offset !== start || !Number.isSafeInteger(page.total) || page.total < 0
                || !Array.isArray(page.items) || page.items.length !== Math.min(50, Math.max(0, page.total - start))) return false;
            const ids = new Set();
            for (const row of page.items) {
                if (mods) {
                    if (typeof row?.plugin_name !== 'string' || ids.has(row.plugin_name)
                        || typeof row.is_light !== 'boolean' || typeof row.formid_prefix !== 'string'
                        || !Number.isSafeInteger(row.compile_index) || !Number.isSafeInteger(row.small_file_compile_index)) return false;
                    ids.add(row.plugin_name);
                    continue;
                }
                if (!bigint(row?.rowid) || ids.has(row.rowid) || !text(row.name) || !text(row.worldspace)
                    || !(row.formid === null || bigint(row.formid))) return false;
                ids.add(row.rowid);
            }
            return true;
        };

        // Display the stored prefix verbatim. Even a valid index cannot establish a missing prefix.
        const renderRow = row => {
            const cells = mods
                ? [String(row.is_light ? row.small_file_compile_index : row.compile_index),
                    row.plugin_name || '—', row.formid_prefix || '—', row.is_light ? 'Light' : 'Full']
                : [row.name?.trim() || 'Unnamed', row.worldspace?.trim() || '—', row.formid ?? '—'];
            return h('tr', {}, ...cells.map(value => h('td', {}, value)));
        };
        // Keep keyboard focus on the paging button while it is temporarily unavailable.
        const controls = () => {
            previous.setAttribute('aria-disabled', String(!!pending || region.hidden || offset === 0));
            next.setAttribute('aria-disabled', String(!!pending || region.hidden || offset + 50 >= detailTotals[key]));
            restart.setAttribute('aria-disabled', String(!!pending));
            region.setAttribute('aria-busy', String(!!pending));
        };
        const loadPage = async start => {
            if (pending || signal.aborted || !catalog.open) return;
            const read = pending = new AbortController();
            controls();
            status(message, 'Loading ' + key + '…');
            try {
                for (let attempt = 0; attempt < 2; attempt++) {
                    const path = url.root('/home/' + key + '?limit=50&offset=' + start);
                    const page = await api.json(path, {signal: read.signal});
                    if (pending !== read || !catalog.open) return;
                    if (!validPage(page, start)) throw new Error();
                    // A new export may have removed the requested page. Restart once.
                    if (start && (page.total !== detailTotals[key] || start >= page.total)) {
                        start = 0;
                        continue;
                    }
                    rows.replaceChildren(...page.items.map(renderRow));
                    region.hidden = !page.total;
                    region.scrollTop = 0;
                    detailTotals[key] = page.total;
                    offset = start;
                    $(`[data-count="${key}"]`).textContent = number(page.total);
                    status(message, page.total ? (start + 1) + '–' + (start + page.items.length) + ' of ' + number(page.total)
                        : mods ? 'No shared plugin records.' : 'No shared legacy locations.');
                    return;
                }
            } catch (error) {
                if (pending !== read || !catalog.open) return;
                if (error.status === 403 || error.status === 401) {
                    rows.replaceChildren();
                    region.hidden = true;
                    status(message, 'Management access required.', 'error');
                } else {
                    status(message, (mods ? 'Mods' : 'Locations') + ' unavailable. ' + (region.hidden ? '' : 'Previous results shown. ') + 'Refresh to retry.', 'error');
                }
            } finally {
                if (pending === read) {
                    pending = null;
                    controls();
                }
            }
        };
        const retire = () => {
            pending?.abort();
            pending = null;
            rows.replaceChildren();
            region.hidden = true;
        };
        signal.addEventListener('abort', retire);
        catalog.addEventListener('close', () => {
            if (!catalog.open) {
                retire();
                if (document.activeElement === document.body) opener.focus();
            }
        });
        catalog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => catalog.close()));
        catalog.addEventListener('click', event => {
            if (event.target !== catalog) return;
            const box = catalog.getBoundingClientRect();
            if (event.clientX < box.left || event.clientX > box.right
                || event.clientY < box.top || event.clientY > box.bottom) catalog.close();
        });
        previous.addEventListener('click', () => { if (!region.hidden && offset) loadPage(offset - 50); });
        next.addEventListener('click', () => { if (!region.hidden && offset + 50 < detailTotals[key]) loadPage(offset + 50); });
        restart.addEventListener('click', () => loadPage(0));
        opener.addEventListener('click', () => {
            if (signal.aborted || catalog.open) return;
            retire();
            catalog.showModal();
            loadPage(0);
        });
    }

    // Browse saves: every saved playthrough, read-only.
    const savesDialog = $('[data-saves-dialog]');
    SynthSavePages(ctx, savesDialog, '-created_at', p => {
        const rawCreated = String(p.created_at ?? '');
        const shownCreated = SynthUi.formatLocalTime(rawCreated) || rawCreated.slice(0, 19).replace('T', ' ');
        return h('tr', {},
            h('td', {text: p.name ?? ''}), h('td', {text: p.player_name ?? ''}), h('td', {text: number(p.eventlog_count ?? 0)}),
            h('td', {title: rawCreated, text: shownCreated}),
            h('td', {}, p.is_active ? h('span', {class: 'synth-pill is-ok', text: 'Active'}) : ''));
    });
    savesDialog?.querySelectorAll('.synth-dialog-foot [data-saves-close]').forEach(btn => btn.addEventListener('click', () => savesDialog.close()));

    // Test LLM: only on a press. The legacy test reads its plan with GET and runs one test with POST.
    const testButton = $('[data-test-llm]');
    const testResult = $('[data-test-result]');
    testButton.addEventListener('click', async () => {
        if (testButton.disabled) return;
        testButton.disabled = true;
        testResult.textContent = 'Testing…';
        const endpoint = url.ui('/api/profile_connector_tests.php');
        const fail = (message, help) => {
            testResult.textContent = 'Test failed';
            tile('llm', 'error', 'Test failed', message);
            alert('llm-test', 'error', 'The AI model did not answer.', help || message, '/?section=control&tab=requests', 'Request Logs');
        };
        const skip = (message, help) => {
            testResult.textContent = 'Test skipped. ' + message;
            tile('llm', 'error', 'Test skipped', message);
            alert('llm-test', 'error', message, help, '/configuration?tab=profiles', 'Profiles');
        };
        let submitted = false;
        try {
            const plan = await api.json(endpoint + '?action=plan', {signal});
            const profiles = plan?.plan?.profiles;
            // The plan emits boolean roles and integer IDs. Never guess a paid test target from row order.
            const validId = id => Number.isInteger(id) && id > 0 && id <= 2147483647;
            if (plan?.ok !== true || !Array.isArray(profiles)
                || profiles.some(p => !validId(p?.id) || typeof p.default_npc !== 'boolean')
                || new Set(profiles.map(p => p.id)).size !== profiles.length) {
                skip('Could not verify NPC defaults.', 'Refresh Home and try again. If this continues, check Profiles.');
                return;
            }
            const defaults = profiles.filter(p => p.default_npc);
            if (defaults.length !== 1) {
                skip(defaults.length ? 'Multiple NPC defaults.' : 'No NPC default.',
                    defaults.length ? 'Check Profiles. If the intended profile is already marked, ask the server admin to repair duplicate NPC defaults.'
                        : 'Open or create a profile and choose Make NPC default.');
                return;
            }
            const slots = defaults[0].slots;
            const standard = Array.isArray(slots) ? slots.filter(s => s?.field === 'llm_primary_id') : [];
            const slot = standard[0];
            if (standard.length !== 1 || slot.type !== 'llm' || !validId(slot.connector_id)
                || slot.status !== 'pending' || slot.job_key !== 'llm:' + slot.connector_id) {
                skip('No valid Standard LLM.', 'Choose a Standard LLM on the NPC defaults profile and select Save profile.');
                return;
            }
            submitted = true;
            const response = await fetch(endpoint, {
                method: 'POST', cache: 'no-store', credentials: 'same-origin', signal,
                headers: {Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({action: 'test', type: 'llm', id: String(slot.connector_id)}),
            });
            const result = (await response.json().catch(() => null))?.result;
            if (result && ['pass', 'warn'].includes(result.status)) {
                testResult.textContent = 'AI answered ✓';
                clear('llm-test');
                tile('llm', result.status === 'pass' ? 'ok' : 'warn', 'Answered', `${result.details?.label || 'Standard LLM'} · ${result.elapsed_ms} ms`);
            } else {
                fail(result?.message || 'The connector test did not answer.');
            }
        } catch (error) {
            if (error?.name === 'AbortError') return;
            if (submitted) fail(error.message || 'The connector test could not run.');
            else skip('Could not read the test plan.', 'Refresh Home and try again.');
        } finally {
            testButton.disabled = false;
        }
    });

    refresh.addEventListener('click', () => loadSummary(true));
    const settle = promise => promise.catch(error => { if (error?.name !== 'AbortError') throw error; });
    [loadHealth(), loadConnectors(), loadInitStatus(), loadPlaythrough(), loadSummary()].forEach(settle);
});
