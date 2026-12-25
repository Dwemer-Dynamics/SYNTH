/**
 * Background Life (templates/roleplay-bgl.twig): interactive Canvas 2D map (SynthBglMap) with clustered pins,
 * Fallout 4 icons, terrain tiles / user overlays, scheduled trips, Inception ("Plant a thought..."), Re-send /
 * Release drive controls, live state filter pills, and enriched History view.
 */
SynthUi.page('bgl', ctx => {
    'use strict';
    const {root, h, api, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const params = new URLSearchParams(window.location.search);
    const pt = params.get('playthrough') || 'current';
    const base = () => url.root('/edit/bgl/' + encodeURIComponent(state.body?.playthrough_id || pt));
    const LIMIT = 100;
    const INCEPTION_MAX = 500;
    const PLAYER_POLL_MS = 30000;
    const KINDS = {
        thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move',
        conversation: 'Conversation', encounter: 'Encounter', meeting: 'Meeting',
        work: 'Work', rest: 'Rest', plan: 'Plan', inception: 'Inception',
    };
    const INCEPTION_STATES = {
        pending: 'waiting for the next run',
        done: 'followed',
        cancelled: 'replaced before a run',
    };
    const DIARY_SOURCES = {
        requested: 'Asked by you',
        after_wait: 'After a wait',
        after_sleep: 'After sleep',
    };
    const STATES = {travel: 'Travelling', stay: 'Kept by Background Life', own: 'Own routine'};
    const STAY_WORDS = {work: 'working at', sell: 'selling at', buy: 'buying at', socialize: 'with others at', rest: 'resting at'};
    const local = value => SynthUi.formatLocalTime(value);
    const formName = form => (form ? (form.name || form.form_id) : '');
    const pageUrl = (filters = {}, history = true) => url.ui('/', {
        section: 'roleplay',
        tab: 'backgroundlife',
        bgl_tab: history ? 'history' : '',
        playthrough: pt === 'current' ? '' : pt,
        ...filters,
    });

    // ---------------------------------------------------------------- History
    const isRefused = entry =>
        (entry.kind === 'deal' && ['refused', 'failed', 'uncertain'].includes(entry.status))
        || (entry.kind === 'move' && ['refused', 'rejected', 'failed'].includes(entry.status));

    const historyRow = entry => {
        const metaParts = [];
        if (entry.kind === 'inception') {
            metaParts.push('Planted by the player', INCEPTION_STATES[entry.status] || entry.status || 'pending');
        } else {
            if (entry.title) metaParts.push(entry.title);
            if (entry.status) metaParts.push(entry.status);
            if (entry.place) metaParts.push(entry.place);
        }
        const meta = metaParts.filter(Boolean).join(' · ');
        const diarySrc = entry.kind === 'diary' && entry.source && Object.hasOwn(DIARY_SOURCES, entry.source)
            ? h('span', {class: 'bgl-diary-src', 'data-source': entry.source, text: DIARY_SOURCES[entry.source]})
            : null;
        return h('tr', {},
            h('td', {}, entry.date || '—', h('br'), h('small', {class: 'bgl-muted'},
                h('time', {datetime: String(entry.created_at ?? ''), title: 'Local time', text: local(entry.created_at)}))),
            h('td', {text: entry.name || 'Unknown'}),
            h('td', {},
                h('span', {class: 'bgl-kind bgl-' + entry.kind + (isRefused(entry) ? ' bgl-refused' : ''), text: KINDS[entry.kind] || entry.kind}),
                diarySrc && ' ', diarySrc,
                meta && h('small', {class: 'bgl-meta', text: ' ' + meta}),
                h('p', {class: 'bgl-text', text: entry.text}),
                entry.reason && !String(entry.text).includes(entry.reason) && h('small', {class: 'bgl-meta', text: 'Reason: ' + entry.reason}),
                !!entry.lines?.length && h('details', {class: 'bgl-conversation'},
                    h('summary', {text: 'Show the conversation (' + entry.lines.length + ' lines)'}),
                    h('ul', {}, entry.lines.map(line => h('li', {}, h('strong', {text: line.speaker + ':'}), ' ' + line.text))))));
    };

    const renderHistory = async () => {
        const npc = params.get('npc') || '';
        if (npc && !/^0x[0-9A-F]{8}$/.test(npc)) throw new Error('Invalid NPC.');
        const kind = Object.hasOwn(KINDS, params.get('kind') ?? '') ? params.get('kind') : '';
        const q = (params.get('q') ?? '').slice(0, 128);
        $('[data-head-actions]').hidden = true;
        $('[data-map-link]').href = pageUrl({}, false);
        const body = await api.json(base() + '/history' + (npc ? '?npc=' + encodeURIComponent(npc) : ''), {signal});
        const roster = body.roster || [];
        const entries = body.entries || [];
        const chosen = roster.find(row => row.form_id === npc);
        const form = $('[data-filters]');
        form.elements.npc.append(...roster.map(row => h('option', {value: row.form_id, text: row.name})));
        form.elements.npc.value = npc;
        form.elements.kind.append(...Object.entries(KINDS).map(([value, text]) => h('option', {value, text})));
        form.elements.kind.value = kind;
        form.elements.q.value = q;
        form.addEventListener('submit', event => {
            event.preventDefault();
            window.location.assign(pageUrl({npc: form.elements.npc.value, kind: form.elements.kind.value, q: form.elements.q.value.trim()}));
        }, {signal});
        const needle = q.trim().toLocaleLowerCase();
        const shown = entries.filter(entry => (!kind || entry.kind === kind)
            && (!needle || [entry.text, entry.title, entry.name, entry.reason]
                .some(value => typeof value === 'string' && value.toLocaleLowerCase().includes(needle))));
        const filtered = kind !== '' || needle !== '';
        $('[data-clear]').href = pageUrl();
        $('[data-clear]').hidden = !(filtered || npc);
        $('[data-history-title]').textContent = 'History' + (chosen ? ' of ' + chosen.name : '');
        $('[data-history-count]').textContent = (filtered ? shown.length + ' of ' : '') + entries.length + ' newest entries'
            + (entries.length >= LIMIT ? ' (at most ' + LIMIT + ' are loaded)' : '') + (filtered ? ' match the filters' : '');
        $('[data-history-empty]').textContent = filtered && entries.length ? 'No loaded entry matches these filters.' : 'Nothing written yet.';
        $('[data-history-empty]').hidden = shown.length > 0;
        $('[data-history-rows]').replaceChildren(...shown.map(historyRow));
        $('[data-history-region]').hidden = shown.length === 0;
    };

    // ---------------------------------------------------------------- Map and panel
    const mapHost = $('[data-map-host]');
    const panel = $('[data-panel]');
    const state = {body: null, entries: [], trips: [], tripsAsOf: null, player: null, mapId: '', map: null, selected: null, filter: 'all'};
    const npcs = () => state.body?.roster?.npcs.filter(npc => npc.state === 'enrolled') ?? [];
    const npcOf = formId => npcs().find(npc => npc.form_id === formId) || null;
    const markerOf = formId => state.body?.markers.find(marker => marker.form_id === formId) || null;
    const tripOf = id => state.trips.find(trip => trip.id === id) || null;
    const mapName = id => (state.body?.maps?.find(map => map.id === id) || {}).name || id;

    const lastDone = npc => (npc.rules?.drive !== 'none'
        ? (npc.activity || []).find(row => row.status === 'done' && row.action !== 'plan')
        : null);
    const stateOf = npc => {
        const done = lastDone(npc);
        if (!done || done.action === 'rest') return 'own';
        return done.action === 'travel' ? 'travel' : 'stay';
    };
    const isDriven = npc => {
        const done = lastDone(npc);
        return Boolean(done && done.action !== 'rest');
    };
    const doing = npc => {
        const done = lastDone(npc);
        if (!done || done.action === 'rest') return 'on its own routine';
        const place = done.place || 'an unknown place';
        return (done.action === 'travel' ? 'travelling to' : STAY_WORDS[done.action] || 'staying at') + ' ' + place;
    };
    const whereText = npc => {
        const marker = markerOf(npc.form_id);
        if (marker && !state.body.reveal_all && marker.place_id == null) return 'Not on the map: no visited place';
        const seen = npc.seen;
        const place = seen ? (formName(seen.location) || formName(seen.cell) || formName(seen.worldspace) || 'an unnamed place') : '';
        const other = marker?.position && marker.position.map !== state.mapId ? ' (on ' + mapName(marker.position.map) + ')' : '';
        if (npc.where === 'seen') return 'Near you · ' + place + (seen.dead ? ' · dead' : '') + other;
        if (npc.where === 'routine') return npc.routine.place.name + ' (' + (npc.routine.activity === 'sleep' ? 'sleeping' : 'working') + ' by routine)' + other;
        if (npc.where === 'last_seen') return place + (seen.interior ? ' (indoors)' : '') + (seen.dead ? ' · dead' : '') + other;
        return 'Not on the map: no position yet';
    };

    const link = (text, data) => h('button', {type: 'button', class: 'bgl-link', ...data, text});
    const back = () => link('← Roster', {'data-back': true});

    const npcRow = npc => h('li', {}, h('button', {
        type: 'button',
        'data-npc': npc.form_id,
        class: 'bgl-row' + (state.selected?.kind === 'npc' && state.selected.id === npc.form_id ? ' selected' : ''),
    },
    h('span', {class: 'bgl-dot bgl-' + stateOf(npc), 'aria-hidden': 'true'}),
    h('span', {class: 'bgl-row-name', text: npc.name}),
    h('span', {class: 'bgl-row-where', text: whereText(npc) + ' · ' + doing(npc)})));

    const tripText = trip => {
        const to = trip.to_discovered ? (trip.to || 'an unknown place') : 'an undiscovered place';
        if (trip.phase === 'travel') return 'on the way to ' + to + (trip.ends ? ', until ' + trip.ends : '');
        if (trip.phase === 'activity' && trip.meeting) return 'meeting ' + (trip.meeting.partner || 'you') + ' at ' + to + (trip.ends ? ' until ' + trip.ends : '');
        if (trip.phase === 'activity') return (trip.kind === 'stay' ? 'staying at ' : 'at ') + to + (trip.ends ? ' until ' + trip.ends : '');
        return 'leaves for ' + to + (trip.starts ? ' at ' + trip.starts : '');
    };

    const tripRow = trip => h('li', {}, h('button', {
        type: 'button',
        'data-trip': trip.id,
        class: 'bgl-row' + (state.selected?.kind === 'trip' && state.selected.id === trip.id ? ' selected' : ''),
    },
    h('span', {class: 'bgl-dot bgl-trip', 'aria-hidden': 'true'}),
    h('span', {class: 'bgl-row-name', text: trip.name}),
    h('span', {class: 'bgl-row-where', text: trip.title + ' · ' + tripText(trip)})));

    const feed = (entries, withName) => entries.length === 0
        ? h('p', {class: 'bgl-muted', text: 'Nothing written yet.'})
        : h('ul', {class: 'bgl-feed'}, entries.map(entry => h('li', {},
            h('span', {class: 'bgl-feed-kind', text: KINDS[entry.kind] || entry.kind}),
            withName ? [link(entry.name, {'data-npc': entry.form_id}), ': '] : '',
            String(entry.kind === 'letter' && entry.title ? entry.title : entry.text ?? '').slice(0, 220),
            ' ',
            h('span', {class: 'bgl-muted', text: entry.date || ''}))));

    const rosterPanel = () => {
        const all = npcs();
        const list = all.filter(npc => state.filter === 'all' || stateOf(npc) === state.filter);
        const filters = [['all', 'All'], ['travel', 'Travelling'], ['stay', 'Kept'], ['own', 'Own routine']];
        return [
            h('h2', {text: 'Roster'}),
            all.length === 0
                ? h('p', {class: 'bgl-muted', text: 'No NPC is on the Background Life roster in this playthrough. An NPC joins when its own Background Life setting is on in the NPC editor.'})
                : [
                    h('div', {class: 'bgl-state-filter', role: 'group', 'aria-label': 'Show NPCs'}, filters.map(([key, label]) =>
                        h('button', {type: 'button', 'data-filter': key, 'aria-pressed': String(state.filter === key), text: label}))),
                    h('ul', {class: 'bgl-roster'}, list.length ? list.map(npcRow) : h('li', {class: 'bgl-muted', text: 'No NPC matches.'})),
                ],
            state.trips.length > 0 && [
                h('h3', {text: 'Scheduled trips'}),
                h('ul', {class: 'bgl-roster'}, state.trips.map(tripRow)),
                state.tripsAsOf?.date && h('p', {class: 'bgl-muted', text: 'As of ' + state.tripsAsOf.date + ': newest game time seen.'}),
            ],
            h('h3', {text: 'Recent'}),
            feed(state.entries.slice(0, 5), true),
            h('p', {}, h('a', {href: pageUrl(), text: 'All history →'})),
            h('p', {class: 'bgl-muted bgl-panel-foot'}, 'Background Life settings are in ',
                h('a', {href: url.ui('/configuration', {tab: 'settings', settings_tab: 'world'}), text: 'Settings → World & Lore'}), '.'),
        ];
    };

    const npcPanel = npc => {
        const marker = markerOf(npc.form_id);
        const rules = npc.rules.drive === 'none'
            ? 'Observed only'
            : 'Drive: ' + npc.rules.drive
                + (npc.rules.job !== 'none' ? ' · job: ' + npc.rules.job : '')
                + (npc.rules.merchant !== 'none' ? ' · keeps a ' + npc.rules.merchant + ' shop' : '');
        const purse = npc.purse
            ? npc.purse.caps + ' caps' + Object.entries(npc.purse.goods).map(([g, count]) => ', ' + count + ' ' + g).join('')
            : '';
        const trip = marker?.trip
            ? 'Went to ' + marker.trip.place + (marker.trip.with ? ' (to see ' + marker.trip.with + ')' : '')
                + (marker.trip.date ? ', ' + marker.trip.date : '')
            : '';
        const run = npc.last_run;
        const lastRunText = !run
            ? 'Never'
            : (run.status === 'done' ? (run.manual ? 'Done (Run now)' : 'Done') : (run.status === 'invalid' ? 'Invalid answer' : 'Failed'))
                + (run.date ? ', ' + run.date : '');
        const pkg = npc.routine
            ? 'Routine: ' + npc.routine.activity + ' at ' + (npc.routine.place?.name || 'unknown')
            : '';
        const fact = (term, ...value) => [h('dt', {text: term}), h('dd', {}, ...value)];
        const driven = isDriven(npc);
        return [
            back(),
            h('h2', {text: npc.name}),
            h('span', {class: 'bgl-chip bgl-' + stateOf(npc), text: STATES[stateOf(npc)]}),
            h('dl', {class: 'bgl-facts'},
                fact('Where', whereText(npc) + (npc.track_misses > 0 ? ' · not found in the game ' + npc.track_misses + '×' : '')),
                fact('Doing', doing(npc),
                    pkg && [h('br'), h('small', {class: 'bgl-muted', text: pkg})],
                    trip && [h('br'), h('small', {class: 'bgl-muted', text: trip})]),
                fact('Seen', npc.seen ? [h('time', {datetime: String(npc.seen.at), title: String(npc.seen.at), text: local(npc.seen.at)}), npc.seen.loaded ? ' · near you' : ''] : 'No position yet'),
                fact('Last run', lastRunText, run?.error && [h('br'), h('small', {class: 'bgl-muted', text: run.error})]),
                fact('Lives', h('span', {class: 'bgl-muted', text: rules + (purse ? ' · ' + purse : '')}))),
            h('div', {class: 'bgl-actions'},
                h('button', {
                    type: 'button',
                    class: 'primary',
                    'data-run': npc.form_id,
                    disabled: npc.run_pending === true,
                    text: npc.run_pending ? 'Queued' : 'Run now',
                }),
                h('button', {
                    type: 'button',
                    'data-thought-toggle': true,
                    'aria-expanded': 'false',
                    'aria-controls': 'bgl-thought',
                    text: 'Plant a thought…',
                }),
                driven && h('button', {
                    type: 'button',
                    'data-drive': 'resend',
                    'data-form-id': npc.form_id,
                    title: 'Re-send the active travel or stay to the game',
                    text: 'Re-send',
                }),
                driven && h('button', {
                    type: 'button',
                    class: 'danger',
                    'data-drive': 'release',
                    'data-form-id': npc.form_id,
                    title: 'Release the NPC back to its own routine',
                    text: 'Release…',
                })),
            h('form', {id: 'bgl-thought', class: 'bgl-thought', 'data-inception': npc.form_id, hidden: true},
                h('label', {for: 'bgl-thought-text', text: 'A thought ' + npc.name + ' takes as its own. Its next run follows it.'}),
                h('textarea', {
                    id: 'bgl-thought-text',
                    name: 'thought',
                    rows: '3',
                    maxlength: String(INCEPTION_MAX),
                    placeholder: 'I should head to Diamond City and check in at the market.',
                }),
                h('button', {type: 'submit', class: 'primary', text: 'Plant and run'})),
            npc.inception && h('p', {class: 'bgl-planted', text: 'Planted: “' + npc.inception + '”'}),
            h('p', {role: 'status', class: 'bgl-status', 'data-run-status': true}),
            h('h3', {text: 'Recent'}),
            feed(state.entries.filter(entry => entry.form_id === npc.form_id).slice(0, 5), false),
            h('p', {}, h('a', {href: pageUrl({npc: npc.form_id}), text: 'All of ' + npc.name + "'s history →"})),
        ];
    };

    const groupPanel = ids => [
        back(),
        h('h2', {text: ids.length + ' NPCs here'}),
        h('ul', {class: 'bgl-roster'}, ids.map(npcOf).filter(Boolean).map(npcRow)),
    ];

    const placePanel = place => {
        if (!place) return rosterPanel();
        const here = npcs().filter(npc => markerOf(npc.form_id)?.place_id === place.id);
        const children = state.map ? state.map.childrenOf(place.id) : [];
        return [
            back(),
            h('h2', {text: place.name}),
            place.tags?.length ? h('div', {}, place.tags.map(tag => h('span', {class: 'bgl-chip', text: tag}))) : '',
            h('h3', {text: 'NPCs here'}),
            here.length ? h('ul', {class: 'bgl-roster'}, here.map(npcRow)) : h('p', {class: 'bgl-muted', text: 'No roster NPC here now.'}),
            children.length > 0 && [
                h('h3', {text: 'Places (' + children.length + ')'}),
                h('ul', {class: 'bgl-places'}, children.map(cid => {
                    const name = state.map.nameOf(cid);
                    return name ? h('li', {}, link(name, {'data-place': String(cid)})) : null;
                }).filter(Boolean)),
            ],
        ];
    };

    const tripPanel = trip => {
        const npc = npcOf(trip.form_id);
        const fact = (term, ...value) => [h('dt', {text: term}), h('dd', {}, ...value)];
        return [
            back(),
            h('h2', {text: trip.name}),
            h('span', {class: 'bgl-chip bgl-trip', text: trip.title}),
            h('dl', {class: 'bgl-facts'},
                fact('Now', tripText(trip), trip.status && [h('br'), h('small', {class: 'bgl-muted', text: trip.status})]),
                fact('From', trip.from || 'Not recorded'),
                fact('To', (trip.to_discovered ? (trip.to || 'Unknown') : 'An undiscovered place') + ' (' + trip.kind + ')'),
                trip.starts && fact('Starts', trip.starts),
                trip.ends && fact('Ends', trip.ends),
                trip.meeting && fact('Meeting', trip.meeting.partner || 'You')),
            npc && h('p', {}, link(npc.name + ' on the roster →', {'data-npc': npc.form_id})),
        ];
    };

    const renderPanel = () => {
        const s = state.selected;
        let nodes;
        if (s?.kind === 'npc' && npcOf(s.id)) nodes = npcPanel(npcOf(s.id));
        else if (s?.kind === 'group') nodes = groupPanel(s.ids || []);
        else if (s?.kind === 'place') nodes = placePanel(s.place || state.map?.place(s.id));
        else if (s?.kind === 'trip' && tripOf(s.id)) nodes = tripPanel(tripOf(s.id));
        else nodes = rosterPanel();
        panel.replaceChildren(...[nodes].flat(Infinity).filter(Boolean));
    };

    const npcsForMap = () => npcs().map(npc => {
        const marker = markerOf(npc.form_id);
        const pos = marker?.position?.map === state.mapId ? marker.position : null;
        const tripTo = marker?.trip?.position?.map === state.mapId ? marker.trip.position : null;
        return {
            id: npc.form_id,
            name: npc.name,
            state: stateOf(npc),
            dead: Boolean(marker?.dead),
            doing: doing(npc),
            x: pos ? pos.x : null,
            y: pos ? pos.y : null,
            locationId: pos && Number.isInteger(marker?.place_id) ? marker.place_id : null,
            tripTo: tripTo ? {x: tripTo.x, y: tripTo.y} : null,
            route: Array.isArray(marker?.route) && marker.route.length >= 2 ? marker.route : null,
        };
    });

    const tripsForMap = () => state.trips
        .filter(trip => trip.to_position?.map === state.mapId)
        .map(trip => {
            const marker = markerOf(trip.form_id);
            const atPos = marker?.position?.map === state.mapId ? {x: marker.position.x, y: marker.position.y} : null;
            return {
                id: trip.id,
                name: trip.name,
                label: tripText(trip),
                phase: trip.phase,
                toId: trip.to_place_id,
                from: trip.from_position?.map === state.mapId ? {x: trip.from_position.x, y: trip.from_position.y} : null,
                to: {x: trip.to_position.x, y: trip.to_position.y},
                at: atPos,
                route: Array.isArray(trip.route) && trip.route.length >= 2 ? trip.route : null,
            };
        });

    const syncMapEntities = () => {
        if (!state.map) return;
        state.map.setNpcs(npcsForMap());
        state.map.setTrips(tripsForMap());
        const pPos = state.player?.position?.map === state.mapId ? state.player.position : null;
        state.map.setPlayer(pPos ? {x: pPos.x, y: pPos.y} : null);
        state.map.setFilter(state.filter);
    };

    const select = (next, quiet = false) => {
        state.selected = next;
        if (!quiet && state.map) state.map.select(next);
        renderPanel();
    };

    const mountMap = id => {
        const mapMeta = state.body?.maps?.find(m => m.id === id) || state.body?.maps?.[0] || null;
        if (!mapMeta) return;
        if (state.map) state.map.destroy();
        state.mapId = mapMeta.id;
        const places = (state.body.places || []).filter(p => p.map === state.mapId);
        const terrain = state.body.terrain?.[state.mapId] || [];
        state.map = window.SynthBglMap.create(mapHost, {
            map: mapMeta,
            maps: (state.body.maps || []).map(m => ({id: m.id, name: m.name})),
            onMap: nextId => {
                state.selected = null;
                mountMap(nextId);
                renderPanel();
            },
            places,
            terrain,
            tileUrl: name => url.root('/bgl/map-tile/' + encodeURIComponent(state.mapId) + '/' + encodeURIComponent(name)),
            imageUrl: mapMeta.image ? url.root('/edit/bgl/map-image/' + encodeURIComponent(state.mapId)) : null,
            onSelect: next => select(next, true),
        });
        syncMapEntities();
    };

    const followNpc = formId => {
        const marker = markerOf(formId);
        if (marker?.position?.map && marker.position.map !== state.mapId && state.body.maps.some(m => m.id === marker.position.map)) {
            mountMap(marker.position.map);
        }
        select({kind: 'npc', id: formId}, true);
        state.map?.focusNpc(formId, true);
    };

    const renderSummary = () => {
        const all = npcs();
        const count = key => all.filter(npc => stateOf(npc) === key).length;
        const dot = (key, title) => h('span', {class: 'bgl-dot bgl-' + key, title});
        $('[data-summary]').replaceChildren(...(all.length === 0 ? [] : [
            all.length + ' NPC' + (all.length === 1 ? '' : 's') + ' · ',
            dot('travel', 'Travelling'), ' ' + count('travel') + ' ',
            dot('stay', 'Kept by Background Life'), ' ' + count('stay') + ' ',
            dot('own', 'Own routine'), ' ' + count('own'),
        ]));
        const button = $('[data-refresh]');
        button.disabled = all.length === 0;
        button.title = button.disabled ? 'No NPC is on the roster yet' : "Ask the game for every roster NPC's position now";
    };

    // ---- Actions: Run now, Plant a thought (Inception), Re-send / Release drive
    const runNow = async (button, formId) => {
        const statusEl = panel.querySelector('[data-run-status]');
        button.disabled = true;
        statusEl.textContent = 'Queuing…';
        try {
            const queued = await api.json(base() + '/run', {method: 'POST', body: {form_id: formId}, purpose: api.EDIT, signal});
            const npc = npcOf(formId);
            if (npc) npc.run_pending = true;
            button.textContent = 'Queued';
            statusEl.textContent = (queued.created === false ? 'Already queued.' : 'Queued.') + ' The next Background Life pass runs it.';
        } catch (error) {
            if (error?.name === 'AbortError') return;
            button.disabled = false;
            statusEl.textContent = error.message;
        }
    };

    const plantThought = async (form, formId) => {
        const statusEl = panel.querySelector('[data-run-status]');
        const field = form.elements.thought;
        const submit = form.querySelector('button[type="submit"]');
        const thought = field.value.trim();
        if (!thought) {
            statusEl.textContent = 'Write the thought first.';
            field.focus();
            return;
        }
        submit.disabled = true;
        statusEl.textContent = 'Planting…';
        try {
            await api.json(base() + '/inception', {method: 'POST', body: {form_id: formId, thought}, purpose: api.EDIT, signal});
            const npc = npcOf(formId);
            if (npc) {
                npc.inception = thought;
                npc.run_pending = true;
            }
            renderPanel();
            const fresh = panel.querySelector('[data-run-status]');
            if (fresh) fresh.textContent = 'Thought planted. The next Background Life pass runs the NPC with it.';
        } catch (error) {
            if (error?.name === 'AbortError') return;
            statusEl.textContent = error.message;
            submit.disabled = false;
        }
    };

    const driveCommand = async (button, formId, operation) => {
        const npc = npcOf(formId);
        if (operation === 'release' && !window.confirm(`Release ${npc?.name || 'this NPC'}? Its active travel or stay ends and it returns to its own routine.`)) {
            button.focus();
            return;
        }
        const statusEl = panel.querySelector('[data-run-status]');
        const buttons = panel.querySelectorAll('[data-drive]');
        for (const b of buttons) b.disabled = true;
        statusEl.textContent = operation === 'resend' ? 'Re-sending…' : 'Releasing…';
        try {
            const res = await api.json(base() + '/drive', {method: 'POST', body: {form_id: formId, operation}, purpose: api.EDIT, signal});
            if (res.done === 'released') {
                await read();
                syncMapEntities();
                renderSummary();
                renderPanel();
                const fresh = panel.querySelector('[data-run-status]');
                if (fresh) fresh.textContent = 'Released. The NPC is back on its own routine.';
            } else {
                statusEl.textContent = 'Re-sent. Background Life re-evaluated the drive.';
            }
        } catch (error) {
            if (error?.name === 'AbortError') return;
            statusEl.textContent = error.message;
        } finally {
            for (const b of buttons) b.disabled = false;
        }
    };

    panel.addEventListener('click', event => {
        const target = event.target.closest('[data-npc], [data-trip], [data-place], [data-filter], [data-back], [data-run], [data-thought-toggle], [data-drive]');
        if (!target) return;
        if (target.dataset.run) { runNow(target, target.dataset.run); return; }
        if (target.dataset.drive) { driveCommand(target, target.dataset.formId, target.dataset.drive); return; }
        if (target.hasAttribute('data-thought-toggle')) {
            const form = panel.querySelector('[data-inception]');
            if (form) {
                form.hidden = !form.hidden;
                target.setAttribute('aria-expanded', String(!form.hidden));
                if (!form.hidden) form.elements.thought.focus();
            }
            return;
        }
        if (target.dataset.npc) { followNpc(target.dataset.npc); return; }
        if (target.dataset.trip) {
            const trip = tripOf(target.dataset.trip);
            if (trip?.to_position?.map && trip.to_position.map !== state.mapId && state.body.maps.some(m => m.id === trip.to_position.map)) {
                mountMap(trip.to_position.map);
            }
            select({kind: 'trip', id: target.dataset.trip}, true);
            state.map?.focusTrip(target.dataset.trip, true);
            return;
        }
        if (target.dataset.place) {
            const id = Number(target.dataset.place);
            select({kind: 'place', id, place: state.map?.place(id)}, true);
            state.map?.openPlace(id, true);
            return;
        }
        if (target.dataset.filter) {
            state.filter = target.dataset.filter;
            state.map?.setFilter(state.filter);
            renderPanel();
            return;
        }
        select(null);
    }, {signal});

    panel.addEventListener('submit', event => {
        const form = event.target.closest('[data-inception]');
        if (!form) return;
        event.preventDefault();
        plantThought(form, form.dataset.inception);
    }, {signal});

    // ---- Initial read + Refresh Positions
    const read = async () => {
        const [body, history, playerRes] = await Promise.all([
            api.json(url.root('/edit/bgl/' + encodeURIComponent(pt) + '/map'), {signal}),
            api.json(url.root('/edit/bgl/' + encodeURIComponent(pt) + '/history'), {signal}).catch(error => {
                if (error?.name === 'AbortError') throw error;
                return {entries: []};
            }),
            api.json(url.root('/edit/bgl/' + encodeURIComponent(pt) + '/player'), {signal}).catch(() => ({player: null})),
        ]);
        for (const marker of body.markers ?? []) {
            const point = marker.position;
            if (point && (!Number.isFinite(point.x) || !Number.isFinite(point.y) || !body.maps.some(map => map.id === point.map))) {
                marker.position = null;
            }
        }
        if (!body.maps) Object.assign(body, {maps: [], places: [], markers: [], terrain: {}, trips: [], roster: {npcs: []}});
        state.body = body;
        state.entries = history.entries || [];
        state.trips = Array.isArray(body.trips) ? body.trips : [];
        state.tripsAsOf = body.trips_as_of || null;
        state.player = playerRes?.player || null;
    };

    let playerPollTimer = 0;
    let playerPollBusy = false;
    const pollPlayer = async () => {
        if (signal.aborted || document.hidden || playerPollBusy || !state.map) return;
        playerPollBusy = true;
        try {
            const res = await api.json(url.root('/edit/bgl/' + encodeURIComponent(state.body?.playthrough_id || pt) + '/player'), {signal});
            state.player = res?.player || null;
            if (state.map) {
                const pPos = state.player?.position?.map === state.mapId ? state.player.position : null;
                state.map.setPlayer(pPos ? {x: pPos.x, y: pPos.y} : null);
            }
        } catch (error) {
            if (error?.name === 'AbortError') return;
        } finally {
            playerPollBusy = false;
        }
    };
    const startPlayerPolling = () => {
        if (playerPollTimer) clearInterval(playerPollTimer);
        playerPollTimer = window.setInterval(pollPlayer, PLAYER_POLL_MS);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) pollPlayer();
        }, {signal});
    };

    const renderMap = async () => {
        await read();
        const counts = {};
        for (const marker of state.body.markers) {
            if (marker.position) counts[marker.position.map] = (counts[marker.position.map] || 0) + 1;
        }
        const first = state.body.maps.slice().sort((a, b) => (counts[b.id] || 0) - (counts[a.id] || 0))[0];
        $('[data-loading]').remove();
        $('[data-board]').hidden = false;
        mountMap(first?.id || 'commonwealth');
        renderSummary();
        renderPanel();
        startPlayerPolling();
    };

    const refresh = async () => {
        const button = $('[data-refresh]');
        const statusEl = $('[data-refresh-status]');
        button.disabled = true;
        statusEl.textContent = 'Asking the game…';
        try {
            const result = await api.json(base() + '/refresh', {method: 'POST', body: {}, purpose: api.EDIT, signal});
            await read();
            syncMapEntities();
            renderPanel();
            const missing = result.asked - result.stored;
            statusEl.textContent = 'Updated ' + result.stored + ' of ' + result.asked + '.'
                + (missing > 0 ? ' The game sent nothing for ' + missing + '; they keep their older position.' : '');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            statusEl.textContent = error.message;
        } finally {
            renderSummary();
        }
    };

    signal.addEventListener('abort', () => {
        if (playerPollTimer) { clearInterval(playerPollTimer); playerPollTimer = 0; }
        state.map?.destroy();
    });

    const history = params.get('bgl_tab') === 'history' || params.has('npc') || params.has('kind') || params.has('q');
    if (!history) $('[data-refresh]').addEventListener('click', refresh, {signal});
    (history ? renderHistory().then(() => {
        $('[data-loading]').remove();
        $('[data-history]').hidden = false;
    }) : renderMap()).catch(error => {
        if (error?.name === 'AbortError') return;
        const notice = $('[data-loading]') || h('p');
        notice.setAttribute('role', 'alert');
        notice.textContent = error.message || 'Background Life could not be loaded.';
        root.append(notice);
    });
});
