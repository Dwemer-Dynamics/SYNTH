/**
 * Player (templates/player.twig): GET /api/v1/player/summary fills the background form, the newest player diary
 * entries, the reported quests and the newest reads. Save sends only the changed background fields with
 * PATCH /api/v1/player/background ({purpose: SynthUi.api.EDIT}); leaving with unsaved changes asks first. R13c: the player
 * voice fields save the same way (TTS connectors from the edit API), Preview speaks the saved voice (POST /api/v1/tts/studio)
 * and Generate asks for a speech style (POST /api/v1/player/speech-style), each only when pressed and with the session
 * token; Stats & Inventory shows what the game last reported.
 */
SynthUi.page('player', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, guard, toast} = ctx;
    const $ = selector => root.querySelector(selector);
    const form = $('[data-background]');
    const save = $('[data-save]');
    const fields = [...form.querySelectorAll('[data-field]')].filter(node => !node.readOnly);
    const valueOf = node => (node.type === 'checkbox' ? node.checked : node.value);
    let saved = {};

    const changes = () => Object.fromEntries(fields.filter(node => valueOf(node) !== saved[node.dataset.field])
        .map(node => [node.dataset.field, valueOf(node)]));
    const dirty = () => Object.keys(changes()).length > 0;
    const previewStatus = $('[data-preview-status]');
    let previewNeedsSave = false;
    const refreshSave = () => {
        save.disabled = !dirty();
        if (save.disabled && previewNeedsSave) {
            status(previewStatus, '');
            previewNeedsSave = false;
        }
    };
    form.addEventListener('input', refreshSave);
    form.addEventListener('change', refreshSave);
    const release = guard(dirty);

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const body = changes();
        if (!Object.keys(body).length) return;
        const line = $('[data-save-status]');
        save.disabled = true;
        status(line, 'Saving…');
        try {
            await api.json(url.root('/player/background'), {method: 'PATCH', body, purpose: api.EDIT, signal});
            saved = {...saved, ...body};
            status(line, 'Saved.');
            toast('Player background saved.');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(line, error.message || 'The player background could not be saved.', 'error');
        }
        refreshSave();
    });

    // ---- Player voice: the ElevenLabs overrides show only for an ElevenLabs connector. ----
    const connectorSelect = $('[data-field="tts_connector_id"]');
    const drivers = new Map();
    const syncEleven = () => { $('[data-eleven]').hidden = !/elevenlabs/i.test(drivers.get(connectorSelect.value) ?? ''); };
    connectorSelect.addEventListener('change', syncEleven);
    const csrf = root.dataset.csrf || '';
    const preview = $('[data-preview]');
    preview.addEventListener('click', async () => {
        const line = previewStatus;
        previewNeedsSave = dirty();
        if (previewNeedsSave) {
            status(line, 'Save first: Preview speaks the saved voice.', 'error');
            line.scrollIntoView({block: 'nearest'});
            return;
        }
        preview.disabled = true;
        status(line, 'Speaking the test line…');
        try {
            const response = await api.send(url.root('/tts/studio'), {method: 'POST', body: {csrf_token: csrf}, signal});
            const answer = response.data ?? {};
            if (!response.ok || answer.status !== 'success' || !answer.url) throw new Error(answer.message || answer.error || 'The voice could not be previewed.');
            const audio = $('[data-preview-audio]');
            // Run through /api, the preview names the file from the server root; put the install path in front.
            const base = (root.dataset.uiBase || '').replace(/\/ui\/?$/, '');
            audio.src = base && !answer.url.startsWith(base + '/') ? base + answer.url : answer.url;
            audio.hidden = false;
            audio.play().catch(() => {});
            status(line, '');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The voice could not be previewed.', 'error');
        } finally {
            preview.disabled = false;
        }
    });
    const generate = $('[data-generate]');
    generate.addEventListener('click', async () => {
        const line = $('[data-save-status]');
        const speech = $('[data-field="speech_style"]');
        generate.disabled = true;
        status(line, 'Generating a speech style…');
        try {
            const response = await api.send(url.root('/player/speech-style'), {method: 'POST', purpose: api.EDIT, signal,
                body: {csrf_token: csrf, player_guidance: $('[data-guidance]').value, current_speech_style: speech.value}});
            const answer = response.data ?? {};
            const text = answer.new_value ?? '';
            if (!response.ok || answer.status !== 'success' || !text) throw new Error(answer.message || answer.error || 'No speech style came back.');
            speech.value = text;
            refreshSave();
            status(line, 'Generated. Save keeps it.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'No speech style came back.', 'error');
        } finally {
            generate.disabled = false;
        }
    });

    // ---- Stats & Inventory: the game's last report, read only. ----
    const SURVIVAL = {
        hunger: ['Hunger', ['Well fed', 'Peckish', 'Hungry', 'Starving', 'Critically starving', 'Dying of starvation']],
        dehydration: ['Thirst', ['Hydrated', 'Thirsty', 'Dehydrated', 'Severely dehydrated', 'Critically dehydrated', 'Dying of dehydration']],
        sleep_deprivation: ['Sleep', ['Well rested', 'Tired', 'Sleep deprived', 'Severely sleep deprived', 'Critically sleep deprived', 'Near collapse']],
        radiation: ['Radiation', ['No radiation sickness', 'Minor radiation poisoning', 'Advanced radiation poisoning', 'Critical radiation poisoning', 'Deadly radiation poisoning', 'Fatal radiation exposure']],
    };
    const label = key => String(key).replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
    const card = (title, ...body) => h('div', {class: 'pl-game-card'}, h('h3', {text: title}), ...body);
    const pairs = list => h('dl', {class: 'pl-pairs'}, ...list.flatMap(([name, value]) => [h('dt', {text: name}), h('dd', {text: String(value)})]));
    const renderGame = game => {
        const stats = game.stats ?? {};
        const survival = game.survival ?? {};
        const inventory = Array.isArray(game.inventory) ? [...game.inventory] : Object.values(game.inventory ?? {});
        const equipment = Object.entries(game.equipment ?? {}).filter(([, value]) => value !== '' && value !== null && typeof value !== 'object');
        const skills = Object.entries(game.skills ?? {}).filter(([, value]) => Number.isFinite(Number(value)));
        const cards = [];
        if (Object.keys(stats).length) {
            const ratio = (a, b) => `${Math.round(Number(stats[a] ?? 0))} / ${Math.round(Number(stats[b] ?? 0))}`;
            cards.push(card('Character', pairs([['Level', Number(stats.level ?? 1)], ['Health', ratio('health', 'health_max')],
                ['Action Points', ratio('action_points', 'action_points_max')], ['Karma', Number(stats.karma ?? 0)]])));
        }
        if (Object.keys(survival).length) {
            const rows = [['Hardcore mode', survival.hardcore_enabled ? 'On' : 'Off']];
            for (const [key, [name, stages]] of Object.entries(SURVIVAL)) {
                const item = key === 'radiation' ? survival.radiation : survival.needs?.[key];
                if (!item) continue;
                const stage = Math.max(0, Math.min(5, Number(item.stage ?? 0) | 0));
                rows.push([name, `${stages[stage]} (${Math.round(Number(item.value ?? 0) * 10) / 10}${key === 'radiation' ? ' rads' : ''})`]);
            }
            cards.push(card('Survival', pairs(rows), survival.updated_at ? h('p', {class: 'synth-muted', text: 'Synced ' + localTime(survival.updated_at)}) : ''));
        }
        if (equipment.length) cards.push(card('Equipment', pairs(equipment.map(([slot, item]) => [label(slot), item]))));
        if (skills.length) cards.push(card('Skills', pairs(skills.sort((a, b) => Number(b[1]) - Number(a[1])).map(([name, value]) => [label(name), Math.round(Number(value))]))));
        if (inventory.length) {
            inventory.sort((a, b) => String(a?.name ?? '').localeCompare(String(b?.name ?? '')));
            cards.push(card(`Inventory (${inventory.length})`, h('ul', {class: 'pl-inventory'},
                ...inventory.map(item => h('li', {}, h('span', {text: item?.name || 'Unknown item'}), h('span', {class: 'synth-muted', text: '×' + (Number(item?.count ?? 1) | 0)}))))));
        }
        $('[data-game]').replaceChildren(...(cards.length ? cards : [empty('Nothing reported yet. Load a save; the game sends stats, survival, equipment and inventory as you play.')]));
    };

    const when = value => { const d = new Date(String(value ?? '')); return Number.isNaN(d.getTime()) ? '' : d.toLocaleString(); };
    const localTime = seconds => (Number(seconds) > 0 ? new Date(Number(seconds) * 1000).toLocaleString() : '');
    const empty = text => h('p', {class: 'synth-muted', text});

    (async () => {
        const line = $('[data-status]');
        let data;
        try {
            const [summary, connectors] = await Promise.all([api.json(url.root('/player/summary'), {signal}),
                api.json(url.edit('/tts-connector') + '?limit=500&order=id', {signal}).catch(() => ({items: []}))]);
            data = summary;
            for (const item of connectors.items ?? []) {
                drivers.set(String(item.id), String(item.driver ?? ''));
                connectorSelect.append(h('option', {value: String(item.id), text: item.label || 'Connector #' + item.id}));
            }
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The player could not be read.', 'error');
            return;
        }
        status(line, '');
        line.hidden = true;

        const player = {...(data.player ?? {}), ...(data.voice ?? {})};
        if (player.tts_connector_id && !drivers.has(player.tts_connector_id)) {
            connectorSelect.append(h('option', {value: player.tts_connector_id, text: '#' + player.tts_connector_id + ' (missing)'}));
        }
        form.querySelector('[data-field="name"]').value = player.name || 'Not reported yet';
        for (const node of fields) {
            const value = player[node.dataset.field];
            if (node.type === 'checkbox') node.checked = value === true; else node.value = typeof value === 'string' ? value : '';
            saved[node.dataset.field] = valueOf(node);
        }
        form.hidden = false;
        syncEleven();
        refreshSave();
        renderGame(data.game ?? {});

        const diary = Array.isArray(data.diary) ? data.diary : [];
        $('[data-diary]').replaceChildren(diary.length ? h('ul', {class: 'pl-diary'}, ...diary.map(entry => h('li', {},
            h('details', {},
                h('summary', {}, h('strong', {text: entry.topic}), h('span', {class: 'synth-muted', text: ' · ' + [when(entry.written_at), entry.location].filter(Boolean).join(' · ')})),
                h('p', {class: 'pl-entry-text', text: entry.content})))))
            : empty(player.diary_enabled ? 'No diary entries written yet.' : 'The player diary is off. Turn it on under Player Diary.'));

        const quests = Array.isArray(data.quests) ? data.quests : [];
        $('[data-quests]').replaceChildren(quests.length ? h('ul', {class: 'hd-quests'}, ...quests.map(q => h('li', {},
            h('p', {class: 'hd-quest-name'}, h('strong', {text: q.name || 'Unnamed quest'}), q.status === 'selected' ? h('span', {class: 'synth-pill is-ok', text: 'Tracked'}) : '',
                q.id ? h('span', {class: 'synth-mono synth-muted', text: q.id}) : ''),
            h('ul', {class: 'pl-objectives'}, h('li', {text: q.objective || 'No current objective reported.'})))))
            : empty('No quests reported yet. They appear once the game sends the quest log.'));

        const readables = Array.isArray(data.readables) ? data.readables : [];
        $('[data-readables]').replaceChildren(readables.length ? h('ul', {class: 'pl-readables'}, ...readables.map(item => {
            const text = String(item.text ?? '');
            const title = text.length > 140 ? text.slice(0, 139) + '…' : text;
            return h('li', {}, h('details', {},
                h('summary', {}, h('span', {text: title}), h('span', {class: 'synth-muted', text: ' · ' + [item.location, localTime(item.localts)].filter(Boolean).join(' · ')})),
                h('p', {class: 'pl-entry-text', text})));
        })) : empty('Nothing read yet. Notes, terminal entries, magazines and holotapes appear here after the player reads them.'));
        // The summary reveals the quest target after the browser handles the initial fragment.
        if (!signal?.aborted && (location.hash === '#player-quests' || location.hash === '#player-game')) {
            $(location.hash)?.scrollIntoView({block: 'start'});
        }
    })();

    return release;
});
