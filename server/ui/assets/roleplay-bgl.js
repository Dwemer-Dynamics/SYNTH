/**
 * Background Life (templates/roleplay-bgl.twig), CHIM 4's Background Life tab, over /api/v1/edit/bgl/{pt}
 * ({pt} is "current", the active playthrough, unless the address names one with ?playthrough=):
 *   GET  .../map       the roster (BglRoster::overview), the maps (Commonwealth, Far Harbor, Nuka-World), their visited
 *                      places and a marker per roster NPC and story trip; drawn as an SVG beside the Roster panel;
 *   GET  .../history   the newest 100 entries (?npc= narrows to one NPC): the panel's Recent feed and the History view;
 *   POST .../run       {form_id}: Run now, the NPC's next inner-life run comes first on the worker's next pass;
 *   POST .../refresh   {}: Refresh Positions, asks the running game where the roster NPCs are now.
 * History opens with &bgl_tab=history, or an npc, kind or q filter. Game units are x east, y north; the SVG flips y.
 */
SynthUi.page('bgl', ctx => {
    'use strict';
    const {root, h, api, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const params = new URLSearchParams(window.location.search);
    const pt = params.get('playthrough') || 'current';
    const base = () => url.root('/edit/bgl/' + encodeURIComponent(state.body?.playthrough_id || pt));
    const NS = 'http://www.w3.org/2000/svg';
    const CELL = 4096;
    const LIMIT = 100;
    const KINDS = {thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move', conversation: 'Conversation',
        encounter: 'Encounter', meeting: 'Meeting', work: 'Work', rest: 'Rest', plan: 'Plan'};
    const STATES = {travel: 'Travelling', stay: 'Kept by Background Life', own: 'Own routine'};
    const STAY_WORDS = {work: 'working at', sell: 'selling at', buy: 'buying at', socialize: 'with others at', rest: 'resting at'};
    const local = value => SynthUi.formatLocalTime(value);
    const formName = form => form ? (form.name || form.form_id) : '';
    // The map is the page itself; History is its sub-view.
    const pageUrl = (filters = {}, history = true) => url.ui('/', {section: 'roleplay', tab: 'backgroundlife',
        bgl_tab: history ? 'history' : '', playthrough: pt === 'current' ? '' : pt, ...filters});

    // ---------------------------------------------------------------- History
    const historyRow = entry => {
        const meta = [entry.title, entry.status, entry.place].filter(Boolean).join(' · ');
        return h('tr', {},
            h('td', {}, entry.date || '—', h('br'), h('small', {class: 'bgl-muted'},
                h('time', {datetime: String(entry.created_at ?? ''), title: 'Local time', text: local(entry.created_at)}))),
            h('td', {text: entry.name || 'Unknown'}),
            h('td', {}, h('span', {class: 'bgl-kind bgl-' + entry.kind, text: KINDS[entry.kind] || entry.kind}),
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
        // Type and text filters apply to the entries this read returned, never to older ones it left out.
        const needle = q.trim().toLocaleLowerCase();
        const shown = entries.filter(entry => (!kind || entry.kind === kind) && (!needle || [entry.text, entry.title, entry.name, entry.reason]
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
    const svg = $('[data-svg]');
    const panel = $('[data-panel]');
    const state = {body: null, entries: [], map: '', view: null, selected: null, filter: 'all'};
    const npcs = () => state.body?.roster?.npcs.filter(npc => npc.state === 'enrolled') ?? [];
    const markerOf = formId => state.body?.markers.find(marker => marker.form_id === formId);
    const mapName = id => (state.body.maps.find(map => map.id === id) || {}).name || id;

    // What Background Life has the NPC do now: its newest done activity of its drive mode, else its own routine.
    const lastDone = npc => npc.rules?.drive !== 'none' ? (npc.activity || []).find(row => row.status === 'done' && row.action !== 'plan') : null;
    const stateOf = npc => {
        const done = lastDone(npc);
        return !done ? 'own' : done.action === 'travel' ? 'travel' : 'stay';
    };
    const doing = npc => {
        const done = lastDone(npc);
        if (!done) return 'on its own routine';
        const place = done.place || 'an unknown place';
        return (done.action === 'travel' ? 'travelling to' : STAY_WORDS[done.action] || 'staying at') + ' ' + place;
    };
    // Where the NPC is, as the server worked it out. While the map shows visited places only, other places are not named.
    const whereText = npc => {
        const marker = markerOf(npc.form_id);
        if (marker && !state.body.reveal_all && marker.place_id == null) return 'Not on the map: no visited place';
        const seen = npc.seen;
        const place = seen ? (formName(seen.location) || formName(seen.cell) || formName(seen.worldspace) || 'an unnamed place') : '';
        const other = marker?.position && marker.position.map !== state.map ? ' (on ' + mapName(marker.position.map) + ')' : '';
        if (npc.where === 'seen') return 'Near you · ' + place + (seen.dead ? ' · dead' : '') + other;
        if (npc.where === 'routine') return npc.routine.place.name + ' (' + (npc.routine.activity === 'sleep' ? 'sleeping' : 'working')
            + ' by routine)' + other;
        if (npc.where === 'last_seen') return place + (seen.interior ? ' (indoors)' : '') + (seen.dead ? ' · dead' : '') + other;
        return 'Not on the map: no position yet';
    };

    const link = (text, data) => h('button', {type: 'button', class: 'bgl-link', ...data, text});
    const back = () => link('← Roster', {'data-back': true});
    const npcRow = npc => h('li', {}, h('button', {type: 'button', 'data-npc': npc.form_id,
        class: 'bgl-row' + (state.selected?.kind === 'npc' && state.selected.id === npc.form_id ? ' selected' : '')},
    h('span', {class: 'bgl-dot bgl-' + stateOf(npc), 'aria-hidden': 'true'}), h('span', {class: 'bgl-row-name', text: npc.name}),
    h('span', {class: 'bgl-row-where', text: whereText(npc) + ' · ' + doing(npc)})));
    const feed = (entries, withName) => entries.length === 0 ? h('p', {class: 'bgl-muted', text: 'Nothing written yet.'})
        : h('ul', {class: 'bgl-feed'}, entries.map(entry => h('li', {}, h('span', {class: 'bgl-feed-kind', text: KINDS[entry.kind] || entry.kind}),
            withName ? [link(entry.name, {'data-npc': entry.form_id}), ': '] : '',
            String(entry.kind === 'letter' && entry.title ? entry.title : entry.text ?? '').slice(0, 220), ' ',
            h('span', {class: 'bgl-muted', text: entry.date || ''}))));

    const rosterPanel = () => {
        const all = npcs();
        const list = all.filter(npc => state.filter === 'all' || stateOf(npc) === state.filter);
        const filters = [['all', 'All'], ['travel', 'Travelling'], ['stay', 'Kept'], ['own', 'Own routine']];
        return [h('h2', {text: 'Roster'}),
            all.length === 0 ? h('p', {class: 'bgl-muted', text: 'No NPC is on the Background Life roster in this playthrough. An NPC joins when its own Background Life setting is on in the NPC editor.'})
                : [h('div', {class: 'bgl-state-filter', role: 'group', 'aria-label': 'Show NPCs'}, filters.map(([key, label]) =>
                    h('button', {type: 'button', 'data-filter': key, 'aria-pressed': String(state.filter === key), text: label}))),
                h('ul', {class: 'bgl-roster'}, list.length ? list.map(npcRow) : h('li', {class: 'bgl-muted', text: 'No NPC matches.'}))],
            h('h3', {text: 'Recent'}), feed(state.entries.slice(0, 5), true),
            h('p', {}, h('a', {href: pageUrl(), text: 'All history →'})),
            h('p', {class: 'bgl-muted bgl-panel-foot'}, 'Background Life settings are in ',
                h('a', {href: url.ui('/configuration', {tab: 'settings', settings_tab: 'world'}), text: 'Settings → World & Lore'}), '.')];
    };
    const npcPanel = npc => {
        const marker = markerOf(npc.form_id);
        const rules = npc.rules.drive === 'none' ? 'Observed only' : 'Drive: ' + npc.rules.drive
            + (npc.rules.job !== 'none' ? ' · job: ' + npc.rules.job : '') + (npc.rules.merchant !== 'none' ? ' · keeps a ' + npc.rules.merchant + ' shop' : '');
        const purse = npc.purse ? npc.purse.caps + ' caps' + Object.entries(npc.purse.goods).map(([goods, count]) => ', ' + count + ' ' + goods).join('') : '';
        const trip = marker?.trip ? 'Went to ' + marker.trip.place + (marker.trip.with ? ' (to see ' + marker.trip.with + ')' : '')
            + (marker.trip.date ? ', ' + marker.trip.date : '') : '';
        const fact = (term, ...value) => [h('dt', {text: term}), h('dd', {}, ...value)];
        return [back(), h('h2', {text: npc.name}), h('span', {class: 'bgl-chip bgl-' + stateOf(npc), text: STATES[stateOf(npc)]}),
            h('dl', {class: 'bgl-facts'},
                fact('Where', whereText(npc) + (npc.track_misses > 0 ? ' · not found in the game ' + npc.track_misses + '×' : '')),
                fact('Doing', doing(npc), trip && [h('br'), h('small', {class: 'bgl-muted', text: trip})]),
                fact('Seen', npc.seen ? h('time', {datetime: String(npc.seen.at), title: String(npc.seen.at), text: local(npc.seen.at)}) : 'No position yet'),
                fact('Lives', h('span', {class: 'bgl-muted', text: rules + (purse ? ' · ' + purse : '')}))),
            h('div', {class: 'bgl-actions'}, h('button', {type: 'button', class: 'primary', 'data-run': npc.form_id, text: 'Run now'})),
            h('p', {role: 'status', class: 'bgl-status', 'data-run-status': true}),
            h('h3', {text: 'Recent'}), feed(state.entries.filter(entry => entry.form_id === npc.form_id).slice(0, 5), false),
            h('p', {}, h('a', {href: pageUrl({npc: npc.form_id}), text: 'All of ' + npc.name + "'s history →"}))];
    };
    const placePanel = place => {
        const here = npcs().filter(npc => markerOf(npc.form_id)?.place_id === place.id);
        return [back(), h('h2', {text: place.name}),
            place.tags.length ? h('div', {}, place.tags.map(tag => h('span', {class: 'bgl-chip', text: tag}))) : '',
            h('h3', {text: 'NPCs here'}),
            here.length ? h('ul', {class: 'bgl-roster'}, here.map(npcRow)) : h('p', {class: 'bgl-muted', text: 'No roster NPC here now.'})];
    };
    const renderPanel = () => {
        const s = state.selected;
        const npc = s?.kind === 'npc' ? npcs().find(row => row.form_id === s.id) : null;
        panel.replaceChildren(...[npc ? npcPanel(npc) : s?.kind === 'place' ? placePanel(s.place) : rosterPanel()].flat(Infinity).filter(Boolean));
    };
    const select = next => {
        state.selected = next;
        // An NPC on another map opens that map first, centred on it.
        const marker = next?.kind === 'npc' ? markerOf(next.id) : null;
        if (marker?.position) {
            if (marker.position.map !== state.map) showMap(marker.position.map);
            centre(marker.position.x, marker.position.y);
        } else if (next?.kind === 'place') {
            centre(next.place.x, next.place.y);
        } else {
            draw();
        }
        renderPanel();
    };

    const renderSummary = () => {
        const all = npcs();
        const count = key => all.filter(npc => stateOf(npc) === key).length;
        const dot = (key, title) => h('span', {class: 'bgl-dot bgl-' + key, title});
        $('[data-summary]').replaceChildren(...(all.length === 0 ? [] : [all.length + ' NPC' + (all.length === 1 ? '' : 's') + ' · ',
            dot('travel', 'Travelling'), ' ' + count('travel') + ' ', dot('stay', 'Kept by Background Life'), ' ' + count('stay') + ' ',
            dot('own', 'Own routine'), ' ' + count('own')]));
        const button = $('[data-refresh]');
        button.disabled = all.length === 0;
        button.title = button.disabled ? 'No NPC is on the roster yet' : "Ask the game for every roster NPC's position now";
    };

    // ---- Drawing: the user's map picture or a cell grid, the visited places, story trips and the roster NPCs.
    const s = (tag, attrs = {}, ...children) => {
        const node = document.createElementNS(NS, tag);
        Object.entries(attrs).forEach(([key, value]) => {
            if (value !== null && value !== undefined && value !== false) node.setAttribute(key, String(value));
        });
        children.flat().forEach(child => child && node.append(child instanceof Node ? child : document.createTextNode(String(child))));
        return node;
    };
    const currentMap = () => state.body?.maps.find(map => map.id === state.map) || null;
    // The whole map in SVG units (x, -y): the user's picture, else the map's bounds widened to every marker on it.
    const fitView = map => {
        const box = map.image ? {x0: map.image.nw[0], y0: map.image.se[1], x1: map.image.se[0], y1: map.image.nw[1]} : {...map.bounds};
        if (!map.image) {
            for (const marker of state.body.markers) {
                for (const point of [marker.position, marker.trip?.position]) {
                    if (!point || point.map !== map.id) continue;
                    box.x0 = Math.min(box.x0, point.x - CELL); box.x1 = Math.max(box.x1, point.x + CELL);
                    box.y0 = Math.min(box.y0, point.y - CELL); box.y1 = Math.max(box.y1, point.y + CELL);
                }
            }
        }
        return {x: box.x0, y: -box.y1, w: box.x1 - box.x0, h: box.y1 - box.y0};
    };
    const centre = (x, y) => {
        if (!state.view) draw();
        if (!state.view) return;
        state.view = {...state.view, x: x - state.view.w / 2, y: -y - state.view.h / 2};
        draw();
    };
    const draw = () => {
        const map = currentMap();
        const places = map ? state.body.places.filter(place => place.map === map.id) : [];
        $('[data-empty]').hidden = places.length > 0;
        if (!map) return svg.replaceChildren();
        const fit = fitView(map);
        state.view ??= fit;
        const v = state.view;
        svg.setAttribute('viewBox', [v.x, v.y, v.w, v.h].join(' '));
        svg.setAttribute('aria-label', 'Map of ' + map.name + '. The roster beside the map lists every NPC.');
        const unit = v.w / Math.max(svg.clientWidth || 800, 1);
        const layers = [];
        if (map.image) {
            layers.push(s('image', {href: url.root('/edit/bgl/map-image/' + encodeURIComponent(map.id)), x: map.image.nw[0], y: -map.image.nw[1],
                width: map.image.se[0] - map.image.nw[0], height: map.image.nw[1] - map.image.se[1], preserveAspectRatio: 'none'}));
        } else {
            const step = CELL * Math.max(1, 2 ** Math.round(Math.log2(Math.max(1, v.w / CELL / 24))));
            const grid = s('g', {class: 'bgl-map-grid', 'stroke-width': unit});
            for (let x = Math.floor(v.x / step) * step; x <= v.x + v.w; x += step) grid.append(s('line', {x1: x, y1: v.y, x2: x, y2: v.y + v.h}));
            for (let y = Math.floor(v.y / step) * step; y <= v.y + v.h; y += step) grid.append(s('line', {x1: v.x, y1: y, x2: v.x + v.w, y2: y}));
            layers.push(grid);
        }
        // Place names once zoomed in to half the whole map; the chosen place is always named.
        const names = v.w <= fit.w / 2;
        const placeLayer = s('g', {});
        for (const place of places) {
            const chosen = state.selected?.kind === 'place' && state.selected.place === place;
            const dot = s('circle', {class: 'bgl-map-place' + (chosen ? ' is-chosen' : ''), cx: place.x, cy: -place.y,
                r: (chosen ? 8 : 4) * unit, 'stroke-width': 2 * unit, 'data-place': place.id}, s('title', {}, place.name));
            placeLayer.append(dot);
            if (names || chosen) {
                placeLayer.append(s('text', {class: 'bgl-map-label', x: place.x + 6 * unit, y: -place.y + 4 * unit, 'font-size': 11 * unit,
                    'stroke-width': 3 * unit}, place.name));
            }
        }
        layers.push(placeLayer);
        const trips = s('g', {});
        const pins = s('g', {});
        let anyTrip = false;
        for (const npc of npcs()) {
            const marker = markerOf(npc.form_id);
            if (!marker) continue;
            const here = marker.position?.map === map.id ? marker.position : null;
            const trip = marker.trip?.position?.map === map.id ? marker.trip.position : null;
            if (trip) {
                anyTrip = true;
                if (here) trips.append(s('line', {class: 'bgl-map-trip-line', x1: here.x, y1: -here.y, x2: trip.x, y2: -trip.y,
                    'stroke-width': 1.5 * unit, 'stroke-dasharray': [5 * unit, 4 * unit].join(' ')}));
                const size = 5 * unit;
                trips.append(s('rect', {class: 'bgl-map-trip', x: trip.x - size, y: -trip.y - size, width: 2 * size, height: 2 * size,
                    transform: 'rotate(45 ' + trip.x + ' ' + -trip.y + ')', 'data-npc': npc.form_id},
                s('title', {}, marker.name + ' went to ' + marker.trip.place + ' (story only; the game keeps them where they are)')));
            }
            if (here) {
                const chosen = state.selected?.kind === 'npc' && state.selected.id === npc.form_id;
                pins.append(s('circle', {class: 'bgl-map-npc bgl-' + stateOf(npc) + (here.precision === 'exact' ? '' : ' is-place')
                    + (marker.dead ? ' is-dead' : '') + (chosen ? ' is-chosen' : ''), cx: here.x, cy: -here.y, r: 6 * unit,
                'stroke-width': 2 * unit, 'data-npc': npc.form_id}, s('title', {}, marker.name + ' · ' + doing(npc))),
                s('text', {class: 'bgl-map-npc-name', x: here.x + 8 * unit, y: -here.y - 6 * unit, 'font-size': 12 * unit,
                    'stroke-width': 3 * unit}, marker.name));
            }
        }
        layers.push(trips, pins);
        svg.replaceChildren(...layers);
        $('[data-trip-key]')?.remove();
        if (anyTrip) $('[data-legend]').append(h('span', {'data-trip-key': true}, h('span', {class: 'bgl-dot bgl-trip'}), 'Story trip'));
    };
    // The worldspace chip: a switch while there are several maps.
    const renderCrumbs = () => {
        const maps = state.body?.maps ?? [];
        if (maps.length > 1) {
            const pick = h('select', {class: 'bgl-map-switch', 'aria-label': 'Map'}, maps.map(map => h('option', {value: map.id, text: map.name})));
            pick.value = state.map;
            pick.addEventListener('change', () => {
                state.selected = null;
                showMap(pick.value);
                renderPanel();
            });
            $('[data-crumbs]').replaceChildren(pick);
        } else {
            $('[data-crumbs]').replaceChildren(h('span', {class: 'bgl-map-root', text: maps[0]?.name || 'Commonwealth'}));
        }
    };
    const showMap = id => {
        state.map = id;
        state.view = null;
        renderCrumbs();
        draw();
    };

    // Zoom about a point of the map and drag to pan.
    const zoomAt = (factor, mx, my) => {
        const v = state.view;
        if (!v) return;
        const w = Math.min(Math.max(v.w * factor, CELL * 2), CELL * 512);
        const k = w / v.w;
        state.view = {x: mx - (mx - v.x) * k, y: my - (my - v.y) * k, w, h: v.h * k};
        draw();
    };
    const toMap = event => {
        const box = svg.getBoundingClientRect();
        const v = state.view;
        return [v.x + (event.clientX - box.left) / box.width * v.w, v.y + (event.clientY - box.top) / box.height * v.h];
    };
    svg.addEventListener('wheel', event => {
        if (!state.view) return;
        event.preventDefault();
        zoomAt(event.deltaY > 0 ? 1.25 : 0.8, ...toMap(event));
    }, {passive: false, signal});
    let drag = null;
    svg.addEventListener('pointerdown', event => {
        if (!state.view || event.target.closest('[data-npc], [data-place]')) return;
        drag = {x: event.clientX, y: event.clientY, view: state.view};
        svg.setPointerCapture(event.pointerId);
        svg.classList.add('dragging');
    }, {signal});
    svg.addEventListener('pointermove', event => {
        if (!drag) return;
        const box = svg.getBoundingClientRect();
        const v = drag.view;
        state.view = {...v, x: v.x - (event.clientX - drag.x) / box.width * v.w, y: v.y - (event.clientY - drag.y) / box.height * v.h};
        svg.setAttribute('viewBox', [state.view.x, state.view.y, state.view.w, state.view.h].join(' '));
    }, {signal});
    const endDrag = () => {
        if (!drag) return;
        drag = null;
        svg.classList.remove('dragging');
        draw();
    };
    svg.addEventListener('pointerup', endDrag, {signal});
    svg.addEventListener('pointercancel', endDrag, {signal});
    svg.addEventListener('click', event => {
        const target = event.target.closest('[data-npc], [data-place]');
        if (!target) return;
        if (target.dataset.npc) select({kind: 'npc', id: target.dataset.npc});
        else select({kind: 'place', place: state.body.places.find(place => String(place.id) === target.dataset.place)});
    }, {signal});
    $('.bgl-map-zoom').addEventListener('click', event => {
        const button = event.target.closest('[data-zoom]');
        if (!button || !state.view) return;
        if (button.dataset.zoom === 'fit') {
            state.view = null;
            draw();
            return;
        }
        const v = state.view;
        zoomAt(button.dataset.zoom === 'in' ? 1 / 1.5 : 1.5, v.x + v.w / 2, v.y + v.h / 2);
    }, {signal});

    // Run now: one inner-life run of the NPC on the next Background Life pass.
    const runNow = async (button, formId) => {
        const status = panel.querySelector('[data-run-status]');
        button.disabled = true;
        status.textContent = 'Queuing…';
        try {
            const queued = await api.json(base() + '/run', {method: 'POST', body: {form_id: formId}, purpose: api.EDIT, signal});
            button.textContent = 'Queued';
            status.textContent = (queued.created === false ? 'Already queued.' : 'Queued.') + ' The next Background Life pass runs it.';
        } catch (error) {
            if (error?.name === 'AbortError') return;
            button.disabled = false;
            status.textContent = error.message;
        }
    };
    panel.addEventListener('click', event => {
        const target = event.target.closest('[data-npc], [data-filter], [data-back], [data-run]');
        if (!target) return;
        if (target.dataset.run) runNow(target, target.dataset.run);
        else if (target.dataset.npc) select({kind: 'npc', id: target.dataset.npc});
        else if (target.dataset.filter) {
            state.filter = target.dataset.filter;
            renderPanel();
        } else select(null);
    }, {signal});

    // Reads the roster, the maps and the newest entries. History failing only empties the Recent feed.
    const read = async () => {
        const [body, history] = await Promise.all([
            api.json(url.root('/edit/bgl/' + encodeURIComponent(pt) + '/map'), {signal}),
            api.json(url.root('/edit/bgl/' + encodeURIComponent(pt) + '/history'), {signal}).catch(error => {
                if (error?.name === 'AbortError') throw error;
                return {entries: []};
            }),
        ]);
        // An unknown map or incomplete coordinates leave the NPC unplaced.
        for (const marker of body.markers ?? []) {
            const point = marker.position;
            if (point && (!Number.isFinite(point.x) || !Number.isFinite(point.y) || !body.maps.some(map => map.id === point.map))) marker.position = null;
        }
        if (!body.maps) Object.assign(body, {maps: [], places: [], markers: [], roster: {npcs: []}});
        state.body = body;
        state.entries = history.entries || [];
    };
    const renderMap = async () => {
        await read();
        // The map where most roster NPCs are, else the first (the Commonwealth).
        const counts = {};
        state.body.markers.forEach(marker => { if (marker.position) counts[marker.position.map] = (counts[marker.position.map] || 0) + 1; });
        const first = state.body.maps.slice().sort((a, b) => (counts[b.id] || 0) - (counts[a.id] || 0))[0];
        $('[data-loading]').remove();
        $('[data-board]').hidden = false;
        showMap(first?.id || '');
        renderSummary();
        renderPanel();
    };

    // Reads every roster NPC's position from the game now, then reads the roster again and moves the pins.
    const refresh = async () => {
        const button = $('[data-refresh]');
        const status = $('[data-refresh-status]');
        button.disabled = true;
        status.textContent = 'Asking the game…';
        try {
            const result = await api.json(base() + '/refresh', {method: 'POST', body: {}, purpose: api.EDIT, signal});
            await read();
            draw();
            renderPanel();
            const missing = result.asked - result.stored;
            status.textContent = 'Updated ' + result.stored + ' of ' + result.asked + '.'
                + (missing > 0 ? ' The game sent nothing for ' + missing + '; they keep their older position.' : '');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status.textContent = error.message;
        } finally {
            renderSummary();
        }
    };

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
