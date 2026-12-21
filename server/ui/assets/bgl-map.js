/**
 * Background Life Map (templates/roleplay-bgl-map.twig), over /api/v1/edit/bgl/{pt}:
 *   GET .../bgl/{pt}/map      the playthroughs, the enrolled roster (overview), the maps, their places and the markers;
 *   GET .../bgl/{pt}/player   where the player is, asked again every 30 seconds while the page is shown;
 *   GET .../bgl/map-image/{id} the user's picture of a map, when the map lists one.
 * The panel's place picker lists this map's visible places and the roster's remembered places; a visible dot opens
 * the same place, with the roster NPCs seen, working or remembering there.
 * Game units are x east, y north; the SVG flips y. Wheel or the pinch zooms, dragging pans, Fit shows the whole map. The
 * playthrough, the map and the chosen NPC live in the address (?playthrough=, ?map=, ?npc=).
 */
SynthUi.page('bglmap', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const line = $('[data-status]');
    const svg = $('[data-svg]');
    const ptSelect = $('[data-playthrough]');
    const params = new URLSearchParams(window.location.search);
    const NS = 'http://www.w3.org/2000/svg';
    const CELL = 4096;
    const PLAYER_SECONDS = 30;
    const state = {pt: '', map: params.get('map') || '', npc: params.get('npc') || '', place: null, body: null, player: null, view: null};

    // An SVG element; attribute values enter as strings only.
    const s = (tag, attrs = {}, ...children) => {
        const node = document.createElementNS(NS, tag);
        Object.entries(attrs).forEach(([key, value]) => {
            if (value !== null && value !== undefined && value !== false) node.setAttribute(key, String(value));
        });
        children.flat().forEach(child => child && node.append(child instanceof Node ? child : document.createTextNode(String(child))));
        return node;
    };
    const remember = () => {
        const next = new URLSearchParams(window.location.search);
        for (const [key, value] of [['playthrough', state.pt], ['map', state.map], ['npc', state.npc]]) {
            if (value) next.set(key, value); else next.delete(key);
        }
        window.history.replaceState(null, '', window.location.pathname + '?' + next.toString());
    };

    const REASONS = {companion: 'Companion', met: 'Talked with you', manual: 'Added by you'};
    const ACTIONS = {work: 'Worked', sell: 'Sold', buy: 'Bought', travel: 'Went somewhere', socialize: 'Visited', rest: 'Rested'};
    const LIFE_KINDS = {thought: 'Thought', diary: 'Diary', letter: 'Letter to you'};
    const DELIVERY = {stored: 'not delivered yet', delivered: 'delivered', read: 'read'};
    const SENT = {travelling: 'on its way', arrived: 'arrived, not read yet', read: 'read'};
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
    const formName = form => form ? (form.name || form.form_id) : '';
    const mapName = id => (state.body.maps.find(map => map.id === id) || {}).name || id;

    // Where the NPC is, as the server worked it out (the roster page's wording).
    const whereText = (npc, marker) => {
        if (!state.body.reveal_all && marker.place_id == null) return 'No visited place on the map';
        const seen = npc.seen;
        const place = seen ? (formName(seen.location) || formName(seen.cell) || formName(seen.worldspace) || 'an unnamed place') : '';
        if (npc.where === 'seen') return 'Near you · ' + place + (seen.dead ? ' · dead' : '');
        if (npc.where === 'routine') return npc.routine.place.name + ' (' + (npc.routine.activity === 'sleep' ? 'sleeping' : 'working')
            + ' by routine)';
        if (npc.where === 'last_seen') return 'Last seen at ' + place + (seen.interior ? ' · indoors' : '') + (seen.dead ? ' · dead' : '');
        return 'Not read yet';
    };
    const onMapText = marker => {
        if (!marker.position) return 'not on a map';
        const where = marker.position.map === state.map ? '' : ' · ' + mapName(marker.position.map);
        return (marker.position.precision === 'exact' ? 'exact' : 'at its place') + where;
    };

    // The side panel: the chosen NPC's overview from the roster.
    const entryList = items => items.length ? h('ul', {}, ...items) : h('p', {class: 'synth-muted', text: 'Nothing yet.'});
    const item = (title, meta, text) => h('li', {}, h('strong', {text: title}),
        meta && h('span', {class: 'synth-muted', text: ' ' + meta}), text && h('p', {text}));
    const placeLabel = name => state.body.reveal_all || state.body.places.some(place => place.name === name) ? name : '';
    const renderDetail = () => {
        const detail = $('[data-detail]');
        detail.hidden = !!state.place;
        const panel = $('[data-place-detail]');
        panel.hidden = !state.place;
        panel.replaceChildren();
        if (state.place) {
            const place = state.place;
            const back = h('button', {type: 'button', text: 'Back to roster'});
            back.addEventListener('click', () => choose('', false));
            panel.append(back, h('h2', {text: place.name}),
                h('p', {text: place.map ? [mapName(place.map), ...place.tags].join(' · ') : 'No map point'}));
            for (const {marker, label} of place.links) {
                const link = h('button', {type: 'button', text: marker.name});
                link.addEventListener('click', () => choose(marker.form_id, true));
                panel.append(h('p', {}, link, ' · ' + label));
            }
            if (!place.links.length) panel.append(h('p', {text: 'No roster NPC linked to this place.'}));
            return;
        }
        const npc = state.body.roster.npcs.find(row => row.form_id === state.npc && row.state === 'enrolled');
        const marker = state.body.markers.find(row => row.form_id === state.npc);
        if (!npc || !marker) {
            detail.replaceChildren(h('p', {class: 'synth-muted', text: 'Choose an NPC on the map or in the list.'}));
            return;
        }
        const rules = npc.rules.drive === 'none' ? 'Observed only'
            : 'Drive: ' + npc.rules.drive + (npc.rules.job !== 'none' ? ' · job: ' + npc.rules.job : '');
        const purse = npc.purse ? npc.purse.caps + ' caps' + Object.entries(npc.purse.goods).map(([goods, count]) => ', ' + count + ' ' + goods).join('') : '';
        const trip = marker.trip ? 'Went to ' + marker.trip.place + (marker.trip.with ? ' (to see ' + marker.trip.with + ')' : '') + (marker.trip.date ? ', ' + marker.trip.date : '')
            + (!marker.trip.position ? ' · not on a map' : '') : '';
        const locate = marker.position && marker.position.map !== state.map
            ? h('button', {type: 'button', text: 'Locate on ' + mapName(marker.position.map)}) : null;
        locate?.addEventListener('click', () => {
            choose(npc.form_id, true);
            detail.querySelector('h2').focus();
        });
        detail.replaceChildren(
            h('h2', {text: npc.name, tabindex: -1}),
            h('a', {text: 'Roster', href: url.ui('/', {section: 'roleplay', tab: 'bgl',
                playthrough: state.pt, npc: npc.form_id})}), ' · ',
            h('a', {text: 'History', href: url.ui('/', {section: 'roleplay', tab: 'bglhistory',
                playthrough: state.pt, npc: npc.form_id})}),
            locate ? h('p', {}, locate) : '',
            h('p', {text: (REASONS[npc.reason] || npc.reason) + ' · ' + whereText(npc, marker)}),
            h('p', {class: 'synth-muted', title: npc.seen?.at || null, text: 'Marker: ' + onMapText(marker) + (npc.seen ? ' · read ' + formatLocalTime(npc.seen.at) : '')
                + (npc.track_misses > 0 ? ' · not found in the game ' + npc.track_misses + '×' : '')}),
            h('h3', {text: 'Days'}),
            h('p', {text: rules + (npc.rules.merchant !== 'none' ? ' · keeps a ' + npc.rules.merchant + ' shop' : '')}),
            purse && h('p', {text: 'Purse: ' + purse}),
            trip && h('p', {text: trip}),
            entryList((npc.activity || []).map(row => item(ACTIONS[row.action] || row.action, [row.date, placeLabel(row.place)].filter(Boolean).join(' · '), row.text))),
            h('h3', {text: 'Inner life'}),
            entryList((npc.life || []).map(entry => item(LIFE_KINDS[entry.kind] + (entry.title ? ': ' + entry.title : '')
                + (entry.delivery ? ' (' + DELIVERY[entry.delivery] + ')' : ''), [entry.date, placeLabel(entry.place)].filter(Boolean).join(' · '), entry.text))),
            h('h3', {text: 'Letters from you'}),
            entryList((npc.player_letters || []).map(letter => item('Your letter (' + SENT[letter.state] + ')', letter.date || '', letter.text))),
            h('h3', {text: 'Meetings'}),
            entryList((npc.encounters || []).map(met => item(met.with === null ? 'Ran into you' : (met.summary ? 'Talked with ' : 'Met ') + met.with,
                [met.date, placeLabel(met.place)].filter(Boolean).join(' · '), met.summary))),
        );
    };

    const renderList = () => {
        $('[data-list]').replaceChildren(...state.body.markers.map(marker => {
            const button = h('button', {type: 'button', 'aria-pressed': String(marker.form_id === state.npc)},
                h('span', {text: marker.name}), h('span', {class: 'synth-muted', text: onMapText(marker)}));
            button.addEventListener('click', event => {
                choose(marker.form_id, true);
                // Choosing rebuilds the roster and removes the activated button.
                if (event.detail === 0) $('[data-detail] h2')?.focus();
            });
            return h('li', {}, button);
        }));
    };

    const search = $('[data-search]');
    const picker = $('[data-places]');
    let results = [];

    // Keep aliases with their owner. Unresolved memories have no map and can only be opened in the panel.
    const indexPlaces = body => {
        const known = new Map();
        const entries = [];
        for (const place of body.places) {
            place.links = [];
            entries.push(place);
            if (place.id != null) known.set(place.id, place);
        }
        for (const marker of body.markers) {
            const here = known.get(marker.place_id);
            if (here && marker.position?.map === here.map) {
                here.links.push({marker, label: marker.where === 'routine' ? 'By routine' : 'Last seen here'});
            }
            for (const memory of marker.remembered ?? []) {
                let place = known.get(memory.place_id);
                if (!place && !body.reveal_all) continue;
                if (!place) {
                    place = {name: memory.name, tags: [], links: []};
                    entries.push(place);
                }
                place.links.push({marker, label: 'Remembers as ' + memory.name});
            }
        }
        return entries.sort((a, b) => a.name.localeCompare(b.name));
    };
    const renderPlaces = () => {
        const term = search.value.trim().toLocaleLowerCase();
        results = state.body.entries.filter(place => (!place.map || place.map === state.map)
            && [place.name, ...place.tags, ...place.links.map(link => link.marker.name + ' ' + link.label)]
                .some(value => value.toLocaleLowerCase().includes(term)));
        picker.replaceChildren(...results.map(place => h('option', {
            text: place.name + (place.map ? '' : ' · ' + place.links[0].marker.name + ' (unplaced)')
        })));
        picker.selectedIndex = results.indexOf(state.place);
        $('[data-count]').textContent = results.length ? results.length + (results.length === 1 ? ' place' : ' places') : 'No matching places';
    };
    const openPlace = place => {
        if (!place) return;
        state.npc = '';
        state.place = place;
        if (!results.includes(place)) {
            search.value = '';
            renderPlaces();
        }
        picker.selectedIndex = results.indexOf(place);
        if (place.map) centre(place.x, place.y); else draw();
        renderList();
        renderDetail();
        $('.bglmap-panel').scrollTop = 0;
        remember();
    };
    search.addEventListener('input', renderPlaces, {signal});
    picker.addEventListener('change', () => openPlace(results[picker.selectedIndex]), {signal});

    // The chosen NPC: its panel, its marker highlighted, and its map shown (centred on it) when asked.
    const choose = (formId, focus) => {
        state.place = null;
        picker.selectedIndex = -1;
        state.npc = formId;
        const marker = state.body.markers.find(row => row.form_id === formId);
        if (focus && marker && marker.position) {
            if (marker.position.map !== state.map) {
                state.map = marker.position.map;
                renderPlaces();
                $('[data-player]').textContent = playerText();
                state.view = null;
            }
            draw();
            centre(marker.position.x, marker.position.y);
        } else {
            draw();
        }
        renderList();
        renderDetail();
        if (formId) {
            const panel = $('.bglmap-panel');
            panel.scrollTop += $('[data-detail]').getBoundingClientRect().top - panel.getBoundingClientRect().top;
        }
        remember();
    };

    // The view box in SVG units (x, -y). Fit: the user's picture, else the map's bounds widened to every marker on it.
    const fitView = map => {
        const box = map.image ? {x0: map.image.nw[0], y0: map.image.se[1], x1: map.image.se[0], y1: map.image.nw[1]} : {...map.bounds};
        if (!map.image) {
            for (const [x, y] of points(map.id)) {
                box.x0 = Math.min(box.x0, x - CELL); box.x1 = Math.max(box.x1, x + CELL);
                box.y0 = Math.min(box.y0, y - CELL); box.y1 = Math.max(box.y1, y + CELL);
            }
        }
        return {x: box.x0, y: -box.y1, w: box.x1 - box.x0, h: box.y1 - box.y0};
    };
    const points = mapId => {
        const list = [];
        for (const marker of state.body.markers) {
            if (marker.position && marker.position.map === mapId) list.push([marker.position.x, marker.position.y]);
            if (marker.trip && marker.trip.position && marker.trip.position.map === mapId) list.push([marker.trip.position.x, marker.trip.position.y]);
        }
        const player = state.player && state.player.position;
        if (player && player.map === mapId) list.push([player.x, player.y]);
        return list;
    };
    const applyView = () => {
        const v = state.view;
        svg.setAttribute('viewBox', [v.x, v.y, v.w, v.h].join(' '));
        draw();
    };
    const centre = (x, y) => {
        const v = state.view;
        state.view = {...v, x: x - v.w / 2, y: -y - v.h / 2};
        applyView();
    };

    // Draws the chosen map: picture or cell grid, places, trips, NPCs and the player. Sizes follow the zoom.
    const draw = () => {
        const map = state.body.maps.find(row => row.id === state.map);
        if (!map) return;
        state.view ??= fitView(map);
        const v = state.view;
        svg.setAttribute('viewBox', [v.x, v.y, v.w, v.h].join(' '));
        svg.setAttribute('aria-label', 'Map of ' + map.name);
        const unit = v.w / Math.max(svg.clientWidth || 800, 1);
        const layers = [];
        if (map.image) {
            layers.push(s('image', {href: url.root('/edit/bgl/map-image/' + encodeURIComponent(map.id)), x: map.image.nw[0], y: -map.image.nw[1],
                width: map.image.se[0] - map.image.nw[0], height: map.image.nw[1] - map.image.se[1], preserveAspectRatio: 'none'}));
        } else {
            const step = CELL * Math.max(1, 2 ** Math.round(Math.log2(Math.max(1, v.w / CELL / 24))));
            const grid = s('g', {class: 'bglmap-grid', 'stroke-width': unit});
            for (let x = Math.floor(v.x / step) * step; x <= v.x + v.w; x += step) grid.append(s('line', {x1: x, y1: v.y, x2: x, y2: v.y + v.h}));
            for (let y = Math.floor(v.y / step) * step; y <= v.y + v.h; y += step) grid.append(s('line', {x1: v.x, y1: y, x2: v.x + v.w, y2: y}));
            layers.push(grid);
        }
        const names = $('[data-names]').checked;
        const font = 11 * unit;
        const places = s('g', {});
        for (const place of state.body.places) {
            if (place.map !== map.id) continue;
            const chosen = place === state.place;
            const dot = s('circle', {class: 'bglmap-place is-discovered' + (chosen ? ' is-chosen' : ''),
                cx: place.x, cy: -place.y, r: (chosen ? 10 : 4) * unit, 'stroke-width': 2 * unit},
                s('title', {}, place.name));
            dot.addEventListener('click', () => openPlace(place));
            places.append(dot);
            if (names) {
                places.append(s('text', {class: 'bglmap-label', x: place.x + 4 * unit, y: -place.y + 4 * unit, 'font-size': font, 'stroke-width': 3 * unit}, place.name));
            }
        }
        layers.push(places);
        const trips = s('g', {});
        const npcs = s('g', {});
        for (const marker of state.body.markers) {
            const here = marker.position && marker.position.map === map.id ? marker.position : null;
            const trip = marker.trip && marker.trip.position && marker.trip.position.map === map.id ? marker.trip.position : null;
            const open = () => choose(marker.form_id, false);
            if (trip) {
                if (here) trips.append(s('line', {class: 'bglmap-trip-line', x1: here.x, y1: -here.y, x2: trip.x, y2: -trip.y,
                    'stroke-width': 1.5 * unit, 'stroke-dasharray': [5 * unit, 4 * unit].join(' ')}));
                const size = 5 * unit;
                const diamond = s('rect', {class: 'bglmap-trip', x: trip.x - size, y: -trip.y - size, width: 2 * size, height: 2 * size,
                    transform: 'rotate(45 ' + trip.x + ' ' + -trip.y + ')'},
                    s('title', {}, marker.name + ' went to ' + marker.trip.place + ' (story only; the game keeps them where they are)'));
                diamond.addEventListener('click', open);
                trips.append(diamond);
            }
            if (here) {
                const dot = s('circle', {class: 'bglmap-npc' + (here.precision === 'exact' ? '' : ' is-place') + (marker.dead ? ' is-dead' : '')
                    + (marker.form_id === state.npc ? ' is-chosen' : ''), cx: here.x, cy: -here.y, r: 6 * unit, 'stroke-width': 2 * unit},
                    s('title', {}, marker.name + (here.place ? ' · ' + here.place : '')));
                dot.addEventListener('click', open);
                npcs.append(dot, s('text', {class: 'bglmap-npc-name', x: here.x + 8 * unit, y: -here.y - 6 * unit, 'font-size': 12 * unit,
                    'stroke-width': 3 * unit}, marker.name));
            }
        }
        layers.push(trips, npcs);
        const player = state.player && state.player.position;
        if (player && player.map === map.id) {
            const size = 8 * unit;
            layers.push(s('polygon', {class: 'bglmap-player' + (player.precision === 'exact' ? '' : ' is-place'), 'stroke-width': 2 * unit,
                points: [[player.x, -player.y - size], [player.x + size, -player.y + size], [player.x - size, -player.y + size]].map(p => p.join(',')).join(' ')},
                s('title', {}, 'You' + (state.player.place ? ' · ' + state.player.place : '') + (state.player.live ? '' : ' (last known place)'))));
        }
        svg.replaceChildren(...layers);
        $('[data-attribution]').textContent = map.image ? '· your own map picture' : (map.places ? '' : '· no places yet: the game has not sent its location catalog');
        for (const button of $('[data-maps]').children) button.setAttribute('aria-pressed', String(button.dataset.map === map.id));
    };

    // Zoom about the pointer and drag to pan.
    const toMap = event => {
        const box = svg.getBoundingClientRect();
        const v = state.view;
        return [v.x + (event.clientX - box.left) / box.width * v.w, v.y + (event.clientY - box.top) / box.height * v.h];
    };
    svg.addEventListener('wheel', event => {
        if (!state.view) return;
        event.preventDefault();
        const [mx, my] = toMap(event);
        const factor = event.deltaY > 0 ? 1.25 : 0.8;
        const v = state.view;
        const w = Math.min(Math.max(v.w * factor, CELL * 2), CELL * 512);
        const k = w / v.w;
        state.view = {x: mx - (mx - v.x) * k, y: my - (my - v.y) * k, w, h: v.h * k};
        applyView();
    }, {passive: false, signal});
    let drag = null;
    svg.addEventListener('pointerdown', event => {
        if (!state.view || event.target.closest('.bglmap-npc, .bglmap-trip, .bglmap-place.is-discovered')) return;
        drag = {x: event.clientX, y: event.clientY, view: state.view};
        svg.setPointerCapture(event.pointerId);
        svg.classList.add('is-dragging');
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
        svg.classList.remove('is-dragging');
        draw();
    };
    svg.addEventListener('pointerup', endDrag, {signal});
    svg.addEventListener('pointercancel', endDrag, {signal});
    $('[data-fit]').addEventListener('click', () => { state.view = null; draw(); }, {signal});
    $('[data-names]').addEventListener('change', draw, {signal});
    ptSelect.addEventListener('change', () => {
        window.location.assign(url.ui('/', {section: 'roleplay', tab: 'bglmap', playthrough: ptSelect.value}));
    }, {signal});

    const playerText = () => {
        const player = state.player;
        if (!player) return 'You: not placed yet';
        const where = player.place ? player.place : 'an unnamed place';
        const map = player.position ? (player.position.map === state.map ? '' : ' (' + mapName(player.position.map) + ')') : ' (not on a map)';
        return (player.live ? 'You are at ' : 'Your last known place: ') + where + (player.interior ? ', indoors' : '') + map;
    };
    const loadPlayer = async () => {
        if (!state.pt || document.hidden) return;
        try {
            const body = await api.json(url.root('/edit/bgl/' + encodeURIComponent(state.pt) + '/player'), {signal});
            state.player = body.player;
            $('[data-player]').textContent = playerText();
            draw();
        } catch (error) {
            if (error?.name !== 'AbortError') $('[data-player]').textContent = 'Your position could not be read.';
        }
    };

    const load = async () => {
        const body = await api.json(url.root('/edit/bgl/' + encodeURIComponent(params.get('playthrough') || 'current') + '/map'), {signal});
        if (!body.playthrough_id) {
            status(line, 'No playthrough has NPCs yet. The map fills once the game has sent the NPCs of a playthrough.');
            return;
        }
        // An older server returns the entire catalog, including hidden names and coordinates.
        if (typeof body.reveal_all !== 'boolean') {
            status(line, 'Update the server to load the visited map.', 'error');
            return;
        }
        // The server can fall back to the loaded save. A form ID belongs to the requested save only.
        const requested = params.get('playthrough');
        if (state.npc && requested && requested !== 'current' && requested !== body.playthrough_id) {
            status(line, 'The requested playthrough is unavailable. Open the map again to choose another.', 'error');
            return;
        }
        state.pt = body.playthrough_id;
        $('[data-history]').href = url.ui('/', {section: 'roleplay', tab: 'bglhistory', playthrough: state.pt});
        $('[data-history]').hidden = false;
        // Keep the selected playthrough when History is opened from the dashboard menu.
        for (const link of document.querySelectorAll('a[href$="tab=bglhistory"]')) {
            link.href = $('[data-history]').href;
        }
        // An unknown map or incomplete coordinates leave the actor unplaced, even if a trip has a point.
        for (const marker of body.markers) {
            const point = marker.position;
            if (point && (!Number.isFinite(point.x) || !Number.isFinite(point.y) ||
                !body.maps.some(map => map.id === point.map))) marker.position = null;
        }
        state.body = body;
        body.entries = indexPlaces(body);
        ptSelect.replaceChildren(...body.playthroughs.map(row => h('option', {value: row.playthrough_id,
            text: row.playthrough_id + (row.playthrough_id === body.loaded_playthrough_id ? ' · loaded' : '')})));
        ptSelect.value = state.pt;
        const explicitMap = body.maps.some(map => map.id === state.map);
        const missing = state.npc && (!body.markers.some(marker => marker.form_id === state.npc) ||
            !body.roster.npcs.some(npc => npc.form_id === state.npc && npc.state === 'enrolled'));
        if (missing) state.npc = '';
        if (!explicitMap) {
            // The map with the most roster NPCs, else the first.
            const counts = {};
            body.markers.forEach(marker => { if (marker.position) counts[marker.position.map] = (counts[marker.position.map] || 0) + 1; });
            state.map = (body.maps.slice().sort((a, b) => (counts[b.id] || 0) - (counts[a.id] || 0))[0] || {}).id || '';
        }
        $('[data-maps]').replaceChildren(...body.maps.map(map => {
            const button = h('button', {type: 'button', 'data-map': map.id, 'aria-pressed': 'false', text: map.name});
            button.addEventListener('click', () => {
                state.map = map.id;
                state.view = null;
                state.place = null;
                renderPlaces();
                $('[data-player]').textContent = playerText();
                draw();
                renderList();
                renderDetail();
                remember();
            });
            return button;
        }));
        $('[data-body]').hidden = false;
        renderPlaces();
        status(line, (missing ? 'The selected NPC is no longer on this roster. ' : '')
            + (body.reveal_all ? '' : 'Showing recorded visits for the active flat save and places inside them. ')
            + (body.enabled ? '' : 'Background Life is off: the map shows the last positions read. ')
            + (body.markers.length ? '' : 'No NPC is on the roster yet (Roleplay › Background Life).'));
        // The SVG is visible now. Centre once on arrival and leave later pans and player refreshes alone.
        choose(state.npc, !explicitMap);
        await loadPlayer();
    };

    load().catch(error => {
        if (error?.name !== 'AbortError') status(line, error.message || 'The map could not be read.', 'error');
    });
    const timer = window.setInterval(loadPlayer, PLAYER_SECONDS * 1000);
    return () => window.clearInterval(timer);
});
