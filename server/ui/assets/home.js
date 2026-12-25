/**
 * Home (templates/home.twig), CHIM 4's roleplay Home. On load it reads, never writes: GET /api/v1/home/summary (counts,
 * quests, world state, LLM request counts and Fallout stats), GET /api/v1/home/dialogue-words, GET /api/v1/health
 * (server, database, schema, worker, catalog and key store), GET /api/v1/init-status, GET /api/v1/edit/bgl/current
 * (Background Life switch and roster), the connector test's read-only plan (the default NPC profile's connectors) and
 * the read-only edit API for the active playthrough and connectors. Nothing here calls an AI provider or the game on load.
 *
 * Test Reply Models runs only when pressed: it asks the legacy connector test (ui/api/profile_connector_tests.php, the test
 * the Profiles page runs) for its plan, picks the default NPC profile's Standard LLM, and POSTs one test of that
 * connector, which sends one short request to its provider.
 */
SynthUi.page('home', ctx => {
    'use strict';
    if ('scrollRestoration' in window.history) window.history.scrollRestoration = 'manual';
    window.scrollTo(0, 0);
    const {root, h, api, status, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const appBase = String(root.dataset.uiBase ?? '').replace(/\/ui\/?$/, '');
    const toAppUrl = raw => {
        if (!raw) return '';
        const text = String(raw);
        return /^(?:https?:)?\//i.test(text) ? text : (appBase + '/' + text.replace(/^\/+/, ''));
    };
    let activeRuntimePlaythroughId = null;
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

    // Service tiles. A tile's state is ok, set, warn, error, off or pending.
    const tiles = new Map([...root.querySelectorAll('[data-health]')].map(tile => [tile.dataset.health, tile]));
    const tile = (key, state, value, sub = '') => {
        const node = tiles.get(key);
        if (!node) return;
        node.dataset.state = state;
        node.querySelector('[data-value]').textContent = value;
        const subNode = node.querySelector('[data-sub]');
        subNode.textContent = sub;
        subNode.title = sub;
    };
    // Alerts: problems and setup gaps, most urgent first. Only some carry the page that fixes them, as in CHIM.
    const alerts = new Map();
    const alertList = $('[data-home-alerts]');
    const RANK = {error: 0, warn: 1, info: 2};
    let settled = false;
    const alert = (key, state, title, detail, href = null, label = '') => { alerts.set(key, {state, title, detail, href, label}); paint(); };
    const clear = key => { if (alerts.delete(key)) paint(); };
    const paint = () => {
        const items = [...alerts.values()].sort((a, b) => RANK[a.state] - RANK[b.state]);
        alertList.replaceChildren(...items.map(a => h('li', {'data-state': a.state},
            h('div', {}, h('strong', {text: a.title}), h('span', {text: a.detail})),
            a.href ? h('a', {class: 'hd-btn hd-btn-small', href: url.ui(a.href), text: a.label}) : null)));
        alertList.hidden = items.length === 0;
        // One overall verdict for the hero: problems first, then setup suggestions, then all good.
        const problems = items.filter(a => a.state !== 'info').length;
        let state = 'pending', text = 'Checking…';
        if (items.some(a => a.state === 'error')) { state = 'error'; text = problems === 1 ? '1 problem' : problems + ' problems'; }
        else if (problems) { state = 'warn'; text = problems === 1 ? '1 thing needs attention' : problems + ' things need attention'; }
        else if (settled) { state = 'ok'; text = items.length ? 'Ready · ' + items.length + (items.length === 1 ? ' tip' : ' tips') : 'All Systems Nominal'; }
        const overall = $('[data-home-overall]');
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

    // Server item: /api/v1/health, which also carries what System Health showed (schema, worker, catalog, key store).
    const loadHealth = async () => {
        const answer = await read(url.root('/health'));
        const data = answer?.data ?? {};
        if (!answer || typeof data.status !== 'string') {
            tile('server', 'error', 'Not responding');
            alert('server', 'error', 'The SYNTH server is not answering', 'Check that DwemerDistro services are running.', '/?section=control&tab=srvlogs', 'Server Logs');
            return;
        }
        const build = data.version ? 'v' + data.version : '';
        if (data.database !== true) {
            tile('server', 'error', 'Database down', 'PostgreSQL unavailable');
            alert('database', 'error', 'The database is unavailable', 'SYNTH cannot read or save anything until PostgreSQL is running.', '/?section=control&tab=srvlogs', 'Server Logs');
            return;
        }
        const worker = data.background_processor === true;
        const notes = ['Database connected', data.schema === true ? '' : 'schema not current', worker ? '' : 'worker stopped', build].filter(Boolean);
        tile('server', data.status === 'ok' && data.schema === true && worker ? 'ok' : 'warn', data.status === 'ok' ? 'Online' : 'Degraded', notes.join(' · '));
        if (data.schema !== true) {
            alert('schema', 'error', 'The database schema is not current', 'Schema migrations: ' + (data.schema_migrations || 'not current') + '. SYNTH may fail to read or save until it is updated.', '/?section=control&tab=srvlogs', 'Server Logs');
        }
        if (data.status !== 'ok' && data.schema === true) {
            alert('server', 'warn', 'The server reports a degraded state', String(data.error || 'Open Server Logs for details.'), '/?section=control&tab=srvlogs', 'Server Logs');
        }
        if (data.catalog === 'empty') {
            alert('catalog', 'warn', 'The SYNTH catalog is empty', 'Biographies, World Knowledge and item descriptions are missing, so NPCs know less about the world.');
        }
        if (!worker) {
            alert('worker', 'warn', 'The background worker is not running', 'Background jobs wait until it starts. Check that DwemerDistro services are running.', '/?section=control&tab=srvlogs', 'Server Logs');
        }
        if (data.api_key_store && data.api_key_store !== 'ok') {
            alert('keys', 'warn', 'Shared API keys are unavailable', String(data.api_key_store_message || 'Only SYNTH-only keys work.'));
        }
    };

    // Voice and microphone drivers are stored as lowercase ids; the items show the product name instead.
    const DRIVER_NAMES = {pockettts: 'PocketTTS', 'xtts-fastapi': 'XTTS', omnivoice: 'OmniVoice', chatterbox: 'Chatterbox', higgs: 'Higgs', cartesia: 'Cartesia',
        inworld: 'Inworld', openai: 'OpenAI', openaijson: 'OpenAI', deepgram: 'Deepgram', localwhisper: 'Local Whisper', local: 'Local', llamacpp: 'llama.cpp', elevenlabs: 'ElevenLabs'};
    const driverName = driver => {
        const text = String(driver ?? '');
        return DRIVER_NAMES[text] ?? (text.charAt(0).toUpperCase() + text.slice(1));
    };
    // The AI model item names the default NPC profile's Standard LLM; its note counts today's requests (summary).
    let llmSelected = null, llmDay = null, llmMode = 'Standard';
    const paintLlm = () => {
        if (!llmSelected || !llmDay) return;
        const completed = Number(llmDay.completed ?? llmDay.success ?? 0);
        const running = Number(llmDay.running ?? 0);
        if (llmDay.total === 0) { tile('llm', 'set', llmSelected, `${llmMode} mode · No requests today`); clear('llm-failures'); return; }
        const sub = `${completed} of ${llmDay.total} ${llmDay.total === 1 ? 'request' : 'requests'} completed today · ${llmMode}`;
        // Exclude in-flight (running) requests from the >=20% failure warning threshold.
        const unfinished = Math.max(0, llmDay.total - completed - running);
        if (unfinished > 0 && unfinished / llmDay.total >= .2) {
            tile('llm', 'warn', llmSelected, sub);
            alert('llm-failures', 'warn', unfinished + (unfinished === 1 ? ' AI request' : ' AI requests') + ' did not complete today', 'Open the request log to see what the provider returned.', '/?section=control&tab=requests', 'Request Logs');
        } else {
            tile('llm', 'ok', llmSelected, sub);
            clear('llm-failures');
        }
    };

    // Listen to the multi-connector batch Test Reply Models dialog (home-health.js).
    root.addEventListener('synthhome:llm-test', event => {
        const detail = event.detail || {};
        if (detail.failed > 0 || detail.dialogueReady === false) {
            alert('llm-test', 'error',
                detail.dialogueReady === false ? 'The main dialogue model did not answer' : 'A reply model did not answer',
                'Open the test results for details.', '/configuration?tab=settings&settings_tab=global-connectors', 'AI Models');
        } else {
            clear('llm-test');
        }
    });

    // Saved settings decide the connector items: the default NPC profile's Standard LLM and voice,
    // and the active STT connector resolved from GLOBAL_STT_CONNECTOR_ID (never stt-connector?limit=1).
    let sttFromSummary = false;
    const applyConnectorsSummary = summary => {
        if (!summary || typeof summary !== 'object') return;
        if (typeof summary.conversation_mode === 'string' && summary.conversation_mode.trim() !== '') {
            llmMode = summary.conversation_mode.trim();
            if (llmSelected && !llmDay) tile('llm', 'set', llmSelected, llmMode + ' mode');
            paintLlm();
        }
        sttFromSummary = true;
        const stt = summary.stt_connector;
        if (stt && stt.id) {
            tile('stt', 'set', stt.label || driverName(stt.driver), driverName(stt.driver));
        } else {
            tile('stt', 'off', 'Not set up', 'Optional');
        }
    };

    const loadConnectors = async () => {
        const plan = await read(url.ui('/api/profile_connector_tests.php?action=plan'));
        const profiles = plan?.ok && Array.isArray(plan.data?.plan?.profiles) ? plan.data.plan.profiles : null;
        const defaults = profiles ? profiles.filter(p => p?.default_npc === true) : [];
        const slotId = field => {
            const slot = defaults.length === 1 && Array.isArray(defaults[0].slots) ? defaults[0].slots.find(s => s?.field === field) : null;
            return Number.isInteger(slot?.connector_id) && slot.connector_id > 0 ? slot.connector_id : null;
        };
        const item = async (entity, id) => {
            if (!id) return null;
            const answer = await read(url.edit('/' + entity + '/' + id));
            return answer?.ok ? (answer.data?.item ?? null) : null;
        };
        const [llm, tts] = await Promise.all([item('llm-connector', slotId('llm_primary_id')), item('tts-connector', slotId('tts_connector_id'))]);
        if (!profiles) {
            for (const key of ['llm', 'tts']) tile(key, 'off', 'Unknown', 'Settings could not be read');
        } else {
            if (llm) {
                llmSelected = llm.model || llm.label || 'Connector ' + llm.id;
                tile('llm', 'set', llmSelected, llmMode + ' mode');
                paintLlm();
            } else {
                tile('llm', 'warn', 'Not set up', 'NPCs cannot reply');
                alert('llm', 'warn', 'Choose an AI model', 'NPCs cannot answer until a dialogue model is selected.', '/configuration?tab=settings&settings_tab=global-connectors', 'AI Models');
            }
            if (tts) tile('tts', 'set', tts.label || driverName(tts.driver), driverName(tts.driver));
            else {
                tile('tts', 'off', 'Not set up', 'Text only');
                alert('tts', 'info', 'Give your NPCs a voice', 'No voice service is selected, so NPC lines are text only. PocketTTS is recommended.', '/configuration?tab=ttscfg', 'Voices');
            }
        }
        if (!sttFromSummary) {
            const cfg = await read(url.edit('/config'));
            const sttEntry = Array.isArray(cfg?.data?.items) ? cfg.data.items.find(i => i?.key === 'GLOBAL_STT_CONNECTOR_ID') : null;
            const sttId = Number(sttEntry?.value || 0);
            if (!sttFromSummary) {
                if (Number.isInteger(sttId) && sttId > 0) {
                    const stt = await item('stt-connector', sttId);
                    if (stt) tile('stt', 'set', stt.label || driverName(stt.driver), driverName(stt.driver));
                    else tile('stt', 'off', 'Not set up', 'Optional');
                } else {
                    tile('stt', 'off', 'Not set up', 'Optional');
                }
            }
        }
    };

    // Background Life: the saved switch and the enrolled roster of the loaded playthrough.
    const loadBgl = async () => {
        const answer = await read(url.root('/edit/bgl/current'));
        const data = answer?.ok ? answer.data : null;
        if (!data || typeof data.settings !== 'object') { tile('bgl', 'off', 'Unknown', 'Settings could not be read'); return; }
        if (data.settings.enabled !== true) { tile('bgl', 'off', 'Off', 'Optional'); return; }
        const npcs = Array.isArray(data.roster?.npcs) ? data.roster.npcs.filter(npc => npc?.state === 'enrolled').length : null;
        if (npcs === null) tile('bgl', 'ok', 'On', 'NPCs live between visits');
        else tile('bgl', npcs > 0 ? 'ok' : 'warn', 'On', npcs + ' NPCs enrolled');
    };

    // Initialize SYNTH: what the game still has to send for this load order. Missing routes stay silent.
    const loadInitStatus = async () => {
        try {
            const response = await fetch(url.root('/init-status'), {cache: 'no-store', credentials: 'same-origin', headers: {Accept: 'application/json'}, signal});
            if (!response.ok) return;
            const data = await response.json().catch(() => null);
            if (!data || data.needs_init !== true) {
                clear('init');
                return;
            }
            const steps = [['locations', 'locations'], ['factions', 'factions'], ['voices', 'voice samples']]
                .filter(([key]) => data[key]?.needs_sync === true)
                .map(([, label]) => label);
            alert('init', 'warn', 'SYNTH is not initialized for this load order',
                'Still to send: ' + (steps.length ? steps.join(', ') : 'locations, voice samples')
                + '. Load a save in Fallout 4 so SYNTH can finish initializing in the background.');
        } catch (error) {
            if (error?.name === 'AbortError') throw error;
        }
    };

    // The active playthrough (edit API, read-only). With none, the welcome replaces the playthrough's own cards.
    const loadPlaythrough = async () => {
        const answer = await read(url.edit('/playthrough-profile?limit=1&filter[is_active]=true'));
        const active = answer?.ok ? answer.data?.items?.[0] ?? null : undefined;
        const state = $('[data-home-status]');
        const name = $('[data-home-character]');
        if (active === undefined) {
            state.textContent = 'The active playthrough could not be read. Refresh Home to retry.';
            state.dataset.state = 'error';
            tile('game', 'off', 'Unknown', 'Playthrough not read');
            return null;
        }
        for (const node of root.querySelectorAll('[data-home-scoped]')) node.hidden = !active;
        $('[data-home-welcome]').hidden = Boolean(active);
        name.hidden = !active;
        if (!active) {
            state.textContent = 'No save is playing now. Timeline widgets are not read.';
            tile('game', 'off', 'Not running', 'No playthrough yet');
            alert('game', 'info', 'Start Fallout 4', 'Load a save with the SYNTH plugin installed; Home fills in as you play.');
            return null;
        }
        state.textContent = active.name || '';
        name.textContent = active.player_name || 'Player name not recorded';
        name.dataset.source = active.player_name ? 'configured' : 'none';
        const scopeId = typeof active.playthrough_id === 'string' && active.playthrough_id.trim() !== ''
            ? active.playthrough_id.trim()
            : activeRuntimePlaythroughId;
        window.SynthHomeEventTypes?.select(scopeId);
        root.dispatchEvent(new CustomEvent('synthhome:playthrough', {detail: {scope: scopeId, active}}));
        return active;
    };
    const playthrough = loadPlaythrough();

    // Requests completed: a button cycles 24h, 72h, 1w and lifetime.
    const PERIODS = [['24h', '24h'], ['72h', '72h'], ['7d', '1w'], ['lifetime', 'lifetime']];
    let llmCounts = null;
    let period = 0;
    const showLlm = () => {
        const [key, label] = PERIODS[period];
        const c = llmCounts?.[key];
        $('[data-llm-label]').textContent = `Requests Completed (${label})`;
        $('[data-llm-value]').textContent = !c ? 'Unavailable' : c.total ? `${Math.round(c.success * 100 / c.total)}%` : 'No requests';
        $('[data-llm-note]').textContent = !c ? 'Unavailable' : (c.total ? `${number(c.success)} of ${number(c.total)} completed · ` : '') + 'Server-wide';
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
                $('[data-home-quests]').replaceChildren(h('p', {class: 'synth-muted', text: 'Not available.'}));
                if ((await playthrough)) tile('game', 'off', 'Unknown', 'Events not read');
            }
        } finally {
            if (!signal.aborted) refresh.disabled = false;
        }
        if (signal.aborted) return;

        if (statsReady && !manual && !statsRequested && !showStats(data?.fallout_stats_stored)) statsFailed();
        const capturedNode = $('[data-stats-captured]');
        if (capturedNode && data?.fallout_stats_captured_at) {
            const formatted = SynthUi.formatLocalTime(data.fallout_stats_captured_at) || String(data.fallout_stats_captured_at).slice(0, 19).replace('T', ' ');
            capturedNode.textContent = 'Captured: ' + formatted;
            capturedNode.hidden = false;
        }

        // Replace all four periods together so cycling never mixes reads.
        const counts = data?.llm_requests;
        if (PERIODS.every(([key]) => {
            const c = counts?.[key];
            return Number.isSafeInteger(c?.total) && Number.isSafeInteger(c?.success) && c.success >= 0 && c.success <= c.total;
        })) {
            llmCounts = counts;
            llmDay = counts['24h'];
            paintLlm();
            $('[data-llm-cycle]').disabled = false;
            status(requestStatus, manual ? 'Request counts refreshed.' : '');
        } else {
            status(requestStatus, llmCounts ? 'Request counts not refreshed. Showing previous counts. Try again.'
                : 'Request counts unavailable. Refresh request counts to retry.', 'error');
        }
        showLlm();
        if (manual) return;
        if (!data) {
            root.dispatchEvent(new CustomEvent('synthhome:summary', {detail: null}));
            return;
        }

        applyConnectorsSummary(data.connectors_summary);
        if (typeof data.active_playthrough_id === 'string' && data.active_playthrough_id.trim() !== '') {
            activeRuntimePlaythroughId = data.active_playthrough_id.trim();
            window.SynthHomeEventTypes?.select(activeRuntimePlaythroughId);
        }
        root.dispatchEvent(new CustomEvent('synthhome:summary', {detail: data}));

        // Hero player portrait (42x56) and race/level/day detail.
        const hero = data.player_hero || {};
        const detailParts = [];
        if (hero.race) detailParts.push(hero.race);
        if (hero.level) detailParts.push('Level ' + hero.level);
        if (Number.isSafeInteger(data.chronicle?.days) && data.chronicle.days > 0) detailParts.push('Day ' + data.chronicle.days);
        const detailNode = $('[data-home-hero-detail]');
        if (detailNode) detailNode.textContent = detailParts.join(' · ');
        const portraitNode = $('[data-home-portrait]');
        if (portraitNode) {
            const showPortrait = src => {
                if (!src) return;
                portraitNode.onerror = () => { portraitNode.hidden = true; };
                portraitNode.src = toAppUrl(src);
                portraitNode.alt = ($('[data-home-character]')?.textContent || 'Player') + ' portrait';
                portraitNode.hidden = false;
            };
            if (hero.portrait_url) {
                showPortrait(hero.portrait_url);
            } else {
                read(url.root('/player/portrait')).then(ans => {
                    const p = ans?.ok ? ans.data?.portrait : null;
                    const pinned = Array.isArray(p?.items)
                        ? p.items.find(i => i && p?.selected !== null && p?.selected !== undefined && String(i.id) === String(p.selected))
                        : null;
                    const mediaId = typeof pinned?.media_id === 'string' && /^media\/[a-f0-9]{64}$/.test(pinned.media_id)
                        ? pinned.media_id : null;
                    const urlStr = p?.selected_url || p?.url || (mediaId ? ('media.php/' + mediaId) : null);
                    if (urlStr) showPortrait(urlStr);
                }).catch(() => {});
            }
        }

        status(line, '');
        for (const key of ['events', 'locations', 'mods']) {
            if (detailTotals[key] === undefined) $(`[data-count="${key}"]`).textContent = number(data[key]);
        }

        const world = data.world ?? {};
        $('[data-home-gametime]').textContent = gameTime(world.game_time);
        $('[data-home-location]').textContent = world.location ? world.location + (world.interior === true ? ' (interior)' : '') : '';

        const quests = Array.isArray(data.quests) ? data.quests : [];
        $('[data-home-quests]').replaceChildren(quests.length ? h('ul', {class: 'hd-quests'}, ...quests.slice(0, 3).map(q => h('li', {},
            h('p', {class: 'hd-quest-name'}, h('span', {text: q.name || 'Unnamed quest'}), q.status === 'selected' ? h('span', {class: 'synth-pill is-ok', text: 'Tracked'}) : ''),
            h('p', {class: 'synth-muted', text: q.objective || 'No current objective reported.'}))))
            : h('p', {class: 'synth-muted', text: 'No quests reported yet.'}));

        // Game: the latest recorded event, only while a playthrough is active. Recorded activity, not a live connection.
        if (!(await playthrough) || signal.aborted) return;
        const last = Number(data.latest_localts) || 0;
        const activity = $('[data-home-activity]');
        if (!last) {
            tile('game', 'off', 'No events yet', 'Load a save');
        } else if (Date.now() / 1000 - last <= 600) {
            tile('game', 'ok', 'Playing', 'Last event ' + ago(last));
            activity.textContent = 'Playing now';
            activity.dataset.state = 'ok';
        } else {
            tile('game', 'set', 'Idle', 'Last event ' + ago(last));
            activity.textContent = 'Last played ' + ago(last);
            activity.dataset.state = 'idle';
        }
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
        // The card shows only while a playthrough is active, as in CHIM; with none, nothing is read.
        playthrough.then(active => { if (active) load(); }, () => {});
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

        // Format mod load-order index in hex (00-FD full, FE:000 light).
        const formatLoadIndex = row => {
            if (row.is_light) {
                const idx = Number(row.small_file_compile_index);
                return Number.isInteger(idx) && idx >= 0
                    ? 'FE:' + idx.toString(16).toUpperCase().padStart(3, '0')
                    : String(row.small_file_compile_index);
            }
            const idx = Number(row.compile_index);
            return Number.isInteger(idx) && idx >= 0
                ? idx.toString(16).toUpperCase().padStart(2, '0')
                : String(row.compile_index);
        };
        const renderRow = row => {
            const cells = mods
                ? [formatLoadIndex(row),
                    row.plugin_name || '—', row.formid_prefix || '—', row.is_light ? 'Light (ESL)' : 'Full (ESM/ESP)']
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

    // Browse saves: every saved playthrough, read-only, with Open In Player links, Updated column, empty-save toggle, and back-button restore.
    const savesDialog = $('[data-saves-dialog]');
    const hideEmptyCheckbox = savesDialog?.querySelector('[data-saves-hide-empty]');
    const applyEmptyFilter = () => {
        if (!savesDialog || !hideEmptyCheckbox) return;
        const hide = hideEmptyCheckbox.checked;
        for (const tr of savesDialog.querySelectorAll('[data-saves-rows] tr')) {
            tr.hidden = hide && tr.dataset.empty === 'true';
        }
    };
    hideEmptyCheckbox?.addEventListener('change', applyEmptyFilter);
    SynthSavePages(ctx, savesDialog, '-created_at', p => {
        const rawUpdated = String(p.updated_at ?? p.created_at ?? '');
        const shownUpdated = SynthUi.formatLocalTime(rawUpdated) || rawUpdated.slice(0, 19).replace('T', ' ');
        const ptScope = typeof p.playthrough_id === 'string' && p.playthrough_id.trim() !== ''
            ? p.playthrough_id.trim()
            : (p.is_active && activeRuntimePlaythroughId ? activeRuntimePlaythroughId : '');
        const playerParams = ptScope ? {tab: 'player', playthrough: ptScope} : {tab: 'player'};
        const eventsParams = ptScope ? {section: 'roleplay', tab: 'events', playthrough: ptScope} : {section: 'roleplay', tab: 'events'};
        const count = Number(p.eventlog_count ?? 0);
        const tr = h('tr', {'data-empty': String(count === 0)},
            h('td', {},
                h('div', {text: p.name ?? ''}),
                (ptScope || p.is_active) ? h('div', {class: 'hd-saves-links'},
                    h('a', {href: url.ui('/configuration', playerParams), text: 'Open In Player'}),
                    h('a', {href: url.ui('/', eventsParams), text: 'Events'})) : null),
            h('td', {text: p.player_name ?? ''}),
            h('td', {text: number(count)}),
            h('td', {title: rawUpdated, text: shownUpdated}),
            h('td', {}, p.is_active ? h('span', {class: 'synth-pill is-ok', text: 'Active'}) : ''));
        if (hideEmptyCheckbox?.checked && count === 0) tr.hidden = true;
        return tr;
    });
    savesDialog?.querySelectorAll('.synth-dialog-foot [data-saves-close]').forEach(btn => btn.addEventListener('click', () => savesDialog.close()));
    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            if (savesDialog?.open) savesDialog.close();
            window.scrollTo(0, 0);
        }
    }, {signal});

    refresh.addEventListener('click', () => loadSummary(true));
    const settle = promise => promise.catch(error => { if (error?.name !== 'AbortError') throw error; });
    const loads = [loadHealth(), loadConnectors(), loadBgl(), loadInitStatus(), playthrough, loadSummary()];
    loads.forEach(settle);
    // The pill says all is well only once every check has answered.
    Promise.allSettled(loads).then(() => { if (!signal.aborted) { settled = true; paint(); } });
});
