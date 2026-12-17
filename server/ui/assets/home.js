/**
 * Home (templates/home.twig). On load it reads, never writes: GET /api/v1/home/summary (counts, dialogue, quests,
 * world state, LLM request counts and, since R13e, the word cloud and Fallout stats), GET /api/v1/health (server and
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
        node.querySelector('[data-sub]').textContent = sub;
        paint();
    };
    const alerts = new Map();
    const alertList = $('[data-home-alerts]');
    const alert = (key, kind, text, help, href, link) => { alerts.set(key, {kind, text, help, href, link}); paint(); };
    const clear = key => { alerts.delete(key); paint(); };
    const paint = () => {
        alertList.replaceChildren(...[...alerts.values()].map(a => h('li', {class: 'hd-alert is-' + a.kind},
            h('span', {class: 'hd-alert-text'}, h('strong', {text: a.text}), ' ', a.help),
            h('a', {class: 'hd-link', href: url.ui(a.href), text: a.link}))));
        alertList.hidden = alerts.size === 0;
        const states = [...tiles.values()].map(node => node.dataset.state);
        const overall = $('[data-home-overall]');
        const [state, text] = states.includes('error') ? ['error', 'Needs attention']
            : states.includes('pending') ? ['pending', 'Checking…']
            : states.includes('warn') ? ['warn', 'Working, with warnings'] : ['ok', 'All systems go'];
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
        $('[data-llm-label]').textContent = `AI requests (${label})`;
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
                $('[data-home-words]').replaceChildren(h('p', {class: 'synth-muted', text: 'Not available.'}));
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

        // Word cloud (R13e): the most used words, sized by how often they were said, in alphabetical order. Hover or
        // focus shows the count.
        const words = Array.isArray(data.words) ? data.words.filter(w => w && typeof w.text === 'string' && Number(w.count) > 0) : [];
        const wordCount = $('[data-word-count]');
        if (!words.length) {
            $('[data-home-words]').replaceChildren(h('p', {class: 'synth-muted', text: 'No recent dialogue words are available yet.'}));
        } else {
            const top = Math.log(Math.max(...words.map(w => Number(w.count))) + 1);
            const sorted = [...words].sort((a, b) => a.text.localeCompare(b.text));
            $('[data-home-words]').replaceChildren(h('ul', {class: 'hd-words', 'aria-label': 'Most used words in recent dialogue'}, ...sorted.map((w, n) => {
                const weight = top > 0 ? Math.log(Number(w.count) + 1) / top : 1;
                const item = h('li', {class: 'hd-word hd-word-' + (n % 4), tabindex: '0', title: `${w.text}: ${number(w.count)}`,
                    style: `font-size: ${(0.85 + weight * 1.65).toFixed(2)}rem`, text: w.text});
                const say = () => { wordCount.textContent = `${w.text} · ${number(w.count)}`; };
                item.addEventListener('mouseenter', say);
                item.addEventListener('focus', say);
                return item;
            })));
        }
    };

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
        statsAll.textContent = expanded ? 'Show fewer' : `Show all (${quiet} more)`;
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
        catalog.querySelector('[data-close]').addEventListener('click', () => catalog.close());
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
    const dialog = $('[data-saves-dialog]');
    $('[data-saves-close]').addEventListener('click', () => dialog.close());
    $('[data-home-saves]').addEventListener('click', async () => {
        dialog.showModal();
        const line = $('[data-saves-status]');
        status(line, 'Loading saved playthroughs…');
        try {
            const list = await api.json(url.edit('/playthrough-profile?limit=100&order=-created_at'), {signal});
            const items = Array.isArray(list.items) ? list.items : [];
            $('[data-saves-rows]').replaceChildren(...items.map(p => h('tr', {},
                h('td', {text: p.name ?? ''}), h('td', {text: p.player_name ?? ''}), h('td', {text: number(p.eventlog_count ?? 0)}),
                h('td', {class: 'synth-mono', text: String(p.created_at ?? '').slice(0, 19).replace('T', ' ')}),
                h('td', {}, p.is_active ? h('span', {class: 'synth-pill is-ok', text: 'Active'}) : ''))));
            $('[data-saves-region]').hidden = items.length === 0;
            status(line, items.length ? `${list.total} saved playthrough${list.total === 1 ? '' : 's'}.` : 'No playthroughs saved yet.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The saved playthroughs could not be read.', 'error');
        }
    });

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
        try {
            const plan = await api.json(endpoint + '?action=plan', {signal});
            const profiles = Array.isArray(plan.plan?.profiles) ? plan.plan.profiles : [];
            const profile = profiles.find(p => p.default_npc) ?? profiles[0];
            const slot = profile?.slots?.find(s => s.field === 'llm_primary_id' && s.connector_id);
            if (!slot) {
                fail('No Standard LLM is chosen for the default NPC profile.', 'Choose one on the Profiles page.');
                return;
            }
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
            if (error?.name !== 'AbortError') fail(error.message || 'The connector test could not run.');
        } finally {
            testButton.disabled = false;
        }
    });

    refresh.addEventListener('click', () => loadSummary(true));
    const settle = promise => promise.catch(error => { if (error?.name !== 'AbortError') throw error; });
    [loadHealth(), loadConnectors(), loadPlaythrough(), loadSummary()].forEach(settle);
});
