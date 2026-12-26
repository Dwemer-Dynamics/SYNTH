/* Background Life map (CHIM 4's bgl_map.js, for Fallout 4): a Canvas 2D view of the Commonwealth, Far Harbor or
   Nuka-World with one pin per roster NPC that has a position and every place of the location catalog, and a settlement
   view of each city or settlement with its own places. SYNTH ships no map picture: the ground is a cell grid, and every
   marker comes from the server's location catalog and Background Life position samples. Places the player has not
   discovered are drawn dimmed.
   World view: wheel zooms around the cursor, dragging pans, Fit shows the whole map. Cities, settlements and vaults are
   always shown, other places from 2.5 times the fitted zoom and their names from 3.2 times.
   Zooming in past the closest zoom over a settlement, or clicking it, opens its view.
   Settlement view: each of its places that has its own map point, with its name, the ground they cover, a compass, and
   NPC pins at their place, fanned out when several share one. Places inside a building (no map point of their own) are
   named in its card. The breadcrumb, Backspace or Escape return to the map.
   On the focused map the arrow keys pan, + and - zoom, Home fits, Tab moves between NPCs and settlements (or places and
   NPCs in a settlement), Enter opens a settlement, a place's NPCs or an NPC's roster row, and H an NPC's History. NPCs
   close together on the map share one pin, marked by their states.
   One map at a time: the server's maps (the Commonwealth, Far Harbor, Nuka-World). With more than one, the breadcrumb's
   first entry picks the map; the page opens on the map where most roster NPCs are. NPCs on other maps or without a
   position are listed beside the map as not drawn. */
(function () {
    'use strict';
    // The map shown: a frame of width x height map pixels over its game bounds (x east, y north, so the frame's y is
    // inverted). setMap changes it in place.
    const MAP = {width: 1950, height: 1950, xMin: -262144, xMax: 262144, yMin: -262144, yMax: 262144};
    const CELL = 4096;
    // Pins closer than this on screen, in CSS pixels, are drawn as one.
    const GROUP_PX = 12;
    // The closest zoom, as a multiple of the zoom that fits the whole map.
    const MAX_ZOOM = 8;
    // Zooms, as multiples of the fitted map, from which settlements, other places and their names appear. The Commonwealth
    // has few cities, so settlements and vaults show from the fitted map (CHIM 4 shows towns from 1.4 times).
    const DETAIL = {town: 1, place: 2.5, label: 3.2};
    const TIER = {city: 'capital', settlement: 'town', workshop: 'town', vault: 'town'};
    // Kinds that open a settlement view when they have places of their own.
    const OPENS = ['city', 'settlement', 'workshop'];
    const UNDISCOVERED_ALPHA = 0.5;
    const PAN_STEP = 80;
    const ZOOM_STEP = 1.25;
    const PIN_RADIUS = 7;
    // A wheel past the closest zoom opens the settlement whose marker is this close to the cursor, in CSS pixels.
    const OPEN_TOWN_PX = 160;
    // The settlement view: game units of ground around its places, and its zoom range as multiples of the fitted view.
    const TOWN_PAD = 1400;
    const TOWN_MIN = 0.6;
    const TOWN_MAX = 6;
    // A settlement's own places further than this from it are not drawn in its view.
    const TOWN_REACH = 24 * CELL;
    // An NPC with an exact position this close to one of the settlement's places is drawn at that place.
    const SNAP_UNITS = 200;
    const FAN_PX = 17;
    const BUILDING_PX = 6;
    const STATE_NAMES = {travel: 'Travelling', stay: 'Staying', own: 'Own Routine'};
    const STATES = ['travel', 'stay', 'own'];
    const TERRAIN = {levels: [32, 16, 8, 4], cell: 4096, tilePx: 256, slack: 1.5, loading: 12, townAlpha: 0.45};
    const DEFAULT_GRIDS = {
        commonwealth: {x0: -96, y0: -96},
        'far-harbor': {x0: -73, y0: -59},
        'nuka-world': {x0: -32, y0: -32},
    };
    const TILE_NAME_RE = /^(4|8|16|32)\.(-?\d{1,4})\.(-?\d{1,4})\.([0-9a-f]{16})\.jpg$/;

    // Where game coordinates fall on the frame, in map pixels.
    function project(x, y) {
        return {x: (x - MAP.xMin) / (MAP.xMax - MAP.xMin) * MAP.width, y: (MAP.yMax - y) / (MAP.yMax - MAP.yMin) * MAP.height};
    }

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    // The convex hull of screen points (monotone chain), in order around the outline.
    function hull(points) {
        const sorted = points.slice().sort((a, b) => a.x - b.x || a.y - b.y);
        const cross = (o, a, b) => (a.x - o.x) * (b.y - o.y) - (a.y - o.y) * (b.x - o.x);
        const lower = [], upper = [];
        for (const point of sorted) {
            while (lower.length >= 2 && cross(lower[lower.length - 2], lower[lower.length - 1], point) <= 0) lower.pop();
            lower.push(point);
        }
        for (let i = sorted.length - 1; i >= 0; i--) {
            while (upper.length >= 2 && cross(upper[upper.length - 2], upper[upper.length - 1], sorted[i]) <= 0) upper.pop();
            upper.push(sorted[i]);
        }
        return lower.slice(0, -1).concat(upper.slice(0, -1));
    }

    function overlaps(box, taken) {
        return taken.some(other => box.x < other.x + other.w && other.x < box.x + box.w && box.y < other.y + other.h && other.y < box.y + box.h);
    }

    // options: onOpen(form) shows an NPC's roster row, onHistory(form) its History, onBuildTiles() rebuilds terrain tiles.
    function create(section, options) {
        // Canvas text uses the theme's font (--fo-font).
        let FONT = 'sans-serif';
        const onOpen = typeof options?.onOpen === 'function' ? options.onOpen : () => {};
        const onHistory = typeof options?.onHistory === 'function' ? options.onHistory : null;
        const onBuildTiles = typeof options?.onBuildTiles === 'function' ? options.onBuildTiles : null;
        section.textContent = '';
        const layout = element('div', 'life-map-layout');
        const main = element('div', 'life-map-main');
        const toolbar = element('div', 'life-map-toolbar');
        // Commonwealth › Settlement: where the map is; the first entry returns to the map.
        const crumb = element('nav', 'life-map-crumb');
        crumb.setAttribute('aria-label', 'Map level');
        crumb.setAttribute('aria-live', 'polite');
        const crumbMaps = element('select', 'life-map-crumb-maps');
        crumbMaps.setAttribute('aria-label', 'Map');
        crumbMaps.hidden = true;
        const crumbWorld = element('button', 'life-map-crumb-world', 'Commonwealth');
        crumbWorld.type = 'button';
        const crumbSep = element('span', 'life-map-crumb-sep', '›');
        crumbSep.setAttribute('aria-hidden', 'true');
        const crumbTown = element('strong', 'life-map-crumb-town');
        crumb.append(crumbMaps, crumbWorld, crumbSep, crumbTown);
        toolbar.append(crumb);
        const legend = element('div', 'life-map-legend');
        legend.setAttribute('aria-label', 'Pin states');
        for (const state of STATES) {
            const item = element('span', 'life-map-legend-item');
            item.append(element('span', 'life-map-key life-' + state), STATE_NAMES[state]);
            legend.append(item);
        }
        toolbar.append(legend);
        const buildBtn = element('button', 'life-map-build-btn', 'Build Map Tiles');
        buildBtn.type = 'button';
        buildBtn.title = 'Extract Fallout 4 terrain LOD tiles from your local archives and upload them to the server';
        buildBtn.hidden = !onBuildTiles;
        const tileProgress = element('span', 'life-map-tile-progress');
        tileProgress.setAttribute('aria-hidden', 'true');
        tileProgress.hidden = true;
        const tileProgressBar = element('span', 'life-map-tile-progress-bar');
        tileProgress.append(tileProgressBar);
        const tileStatus = element('span', 'life-map-tile-status');
        tileStatus.setAttribute('aria-live', 'polite');
        const zoomOut = element('button', '', '−'), zoomIn = element('button', '', '+'), fit = element('button', '', 'Fit');
        zoomOut.type = zoomIn.type = fit.type = 'button';
        zoomOut.setAttribute('aria-label', 'Zoom out');
        zoomIn.setAttribute('aria-label', 'Zoom in');
        toolbar.append(tileStatus, tileProgress, buildBtn, zoomOut, zoomIn, fit);
        main.append(toolbar);
        const frame = element('div', 'life-map-frame');
        const canvas = element('canvas', 'life-map-canvas');
        canvas.tabIndex = 0;
        canvas.setAttribute('role', 'application');
        canvas.setAttribute('aria-roledescription', 'map');
        // The card names the NPCs of the hovered or focused pin and holds their History buttons.
        const card = element('div', 'life-map-card');
        card.setAttribute('role', 'group');
        card.setAttribute('aria-label', 'NPCs at this pin');
        card.id = 'life-map-card';
        card.hidden = true;
        canvas.setAttribute('aria-describedby', card.id);
        // A note over the map's corner while there is nothing to draw.
        const empty = element('p', 'life-map-empty');
        empty.hidden = true;
        frame.append(canvas, card, empty);
        main.append(frame);
        const help = element('p', 'life-map-help');
        main.append(help);
        const side = element('aside', 'life-map-side');
        side.setAttribute('aria-label', 'NPCs');
        side.append(element('h3', '', 'NPCs'));
        const list = element('ul', 'life-map-list');
        const hiddenNote = element('p', 'life-map-note');
        side.append(list, hiddenNote);
        layout.append(main, side);
        section.append(layout);

        const context = canvas.getContext('2d');
        let npcs = [], placed = [], groups = [], spots = [];
        // The places of the map shown: markers with their own point, and the settlements that open.
        let markers = [], towns = [];
        // The server's maps ({id, name, x0, y0, x1, y1}), the one shown, every map's places, and whether the player picked a map.
        let maps = [], shownMap = null, allPlaces = [], byId = new Map(), pickedMap = false;
        const view = {s: 1, ox: 0, oy: 0};
        let fitScale = 1, fitted = false;
        let mode = 'world', town = null, box = null, worldBefore = null;
        const tview = {s: 1, ox: 0, oy: 0, fit: 1};
        let townItems = [];
        let width = 0, height = 0, ratio = 1;
        let focusIndex = -1, hoverTarget = null, drag = null, cardKey = '';
        let palette = {};
        // Terrain tile state for the currently shown map: keyed by level -> Map("x,y" -> {level, x, y, name, src, img, state}).
        let tileMap = new Map(TERRAIN.levels.map(lv => [lv, new Map()]));
        let gridOrigin = {x0: -96, y0: -96};
        let loadingTiles = 0, terrainEpoch = 0, drawScheduled = false, scriptSerial = 0, buildRunning = false, lastReadyCount = 0;
        let playerPoint = null;

        readPalette();
        // theme.js announces a new hue; the canvas reads its colours again.
        document.addEventListener('synththeme', () => { readPalette(); draw(); });
        renderChrome();

        function readPalette() {
            const style = getComputedStyle(section);
            const read = (name, fallback) => (style.getPropertyValue(name) || '').trim() || fallback;
            FONT = read('--fo-font', 'sans-serif');
            palette = {
                frame: read('--life-map-frame', '#030a06'),
                ground: read('--life-map-ground', '#06140c'),
                grid: read('--life-map-grid', 'rgba(26, 255, 128, .07)'),
                edge: read('--life-map-edge', 'rgba(26, 255, 128, .35)'),
                halo: read('--life-map-halo', 'rgba(2, 10, 5, .92)'),
                text: read('--life-map-text', 'rgba(26, 255, 128, .94)'),
                place: read('--life-map-place', 'rgba(26, 255, 128, .5)'),
                building: read('--life-map-building', 'rgba(26, 255, 128, .16)'),
                accent: read('--life-map-accent', 'rgb(26, 255, 128)'),
                travel: read('--life-map-travel', 'rgb(26, 255, 128)'),
                stay: read('--life-map-stay', 'rgba(26, 255, 128, .55)'),
                own: read('--life-map-own', 'rgba(26, 255, 128, .2)'),
                dead: read('--life-map-dead', '#ffb347')
            };
        }

        function renderChrome() {
            const inTown = mode === 'town';
            const mapName = shownMap ? shownMap.name : 'Commonwealth';
            crumbWorld.textContent = mapName;
            crumbWorld.title = 'Back to the map of ' + mapName + ' (Backspace)';
            const choose = !inTown && maps.length > 1;
            crumbMaps.hidden = !choose;
            crumbWorld.hidden = choose;
            crumbWorld.disabled = !inTown;
            crumbSep.hidden = crumbTown.hidden = !inTown;
            crumbTown.textContent = inTown ? town.name : '';
            fit.title = inTown ? 'Show the whole settlement' : 'Show the whole map';
            help.textContent = inTown ? 'Press Esc or Backspace to go back.' : 'Use + and − to zoom. Select a settlement to open it.';
            canvas.setAttribute('aria-label', inTown
                ? 'Map of ' + town.name + '. Arrow keys pan, plus and minus zoom, Tab moves between places and NPCs, Enter opens one, Backspace returns to ' + mapName + '.'
                : 'Map of ' + mapName + '. Arrow keys pan, plus and minus zoom, Tab moves between NPCs and settlements, Enter opens one' + (onHistory ? " and H shows an NPC's History." : '.'));
        }

        function measure() {
            const rect = frame.getBoundingClientRect();
            const nextWidth = Math.max(1, Math.round(rect.width)), nextHeight = Math.max(1, Math.round(rect.height));
            ratio = window.devicePixelRatio || 1;
            if (nextWidth === width && nextHeight === height && canvas.width === Math.round(nextWidth * ratio)) return false;
            width = nextWidth;
            height = nextHeight;
            canvas.width = Math.round(width * ratio);
            canvas.height = Math.round(height * ratio);
            canvas.style.width = width + 'px';
            canvas.style.height = height + 'px';
            return true;
        }

        // Keeps the zoom between the fitted map and MAX_ZOOM, and the map inside the frame.
        function clampView() {
            fitScale = Math.min(width / MAP.width, height / MAP.height);
            view.s = Math.min(fitScale * MAX_ZOOM, Math.max(fitScale, view.s));
            const w = MAP.width * view.s, h = MAP.height * view.s;
            view.ox = w <= width ? (width - w) / 2 : Math.min(0, Math.max(width - w, view.ox));
            view.oy = h <= height ? (height - h) / 2 : Math.min(0, Math.max(height - h, view.oy));
        }

        function clampTown() {
            tview.fit = Math.min(width / (box.x1 - box.x0), height / (box.y1 - box.y0));
            tview.s = Math.min(tview.fit * TOWN_MAX, Math.max(tview.fit * TOWN_MIN, tview.s));
            const middleX = (box.x1 - box.x0) / 2 * tview.s, middleY = (box.y1 - box.y0) / 2 * tview.s;
            tview.ox = Math.min(width - middleX, Math.max(-middleX, tview.ox));
            tview.oy = Math.min(height - middleY, Math.max(-middleY, tview.oy));
        }

        function fitView() {
            measure();
            if (mode === 'town') {
                tview.s = Math.min(width / (box.x1 - box.x0), height / (box.y1 - box.y0));
                tview.ox = (width - (box.x1 - box.x0) * tview.s) / 2;
                tview.oy = (height - (box.y1 - box.y0) * tview.s) / 2;
                clampTown();
            } else {
                view.s = Math.min(width / MAP.width, height / MAP.height);
                fitted = true;
                clampView();
            }
            draw();
        }

        function zoomAt(factor, cx, cy) {
            const current = mode === 'town' ? tview : view;
            const before = current.s;
            current.s = before * factor;
            if (mode === 'town') clampTown(); else clampView();
            const applied = current.s / before;
            current.ox = cx - (cx - current.ox) * applied;
            current.oy = cy - (cy - current.oy) * applied;
            if (mode === 'town') clampTown(); else clampView();
            draw();
        }

        function panBy(dx, dy) {
            const current = mode === 'town' ? tview : view;
            current.ox += dx;
            current.oy += dy;
            if (mode === 'town') clampTown(); else clampView();
            draw();
        }

        const toScreen = point => ({x: view.ox + point.x * view.s, y: view.oy + point.y * view.s});
        const townScreen = (x, y) => ({x: tview.ox + (x - box.x0) * tview.s, y: tview.oy + (box.y1 - y) * tview.s});
        const worldZoom = () => view.s / fitScale;

        // ---- Terrain tiles (coarse 32 -> 16 -> 8 -> 4 with Fallout 4 .LOD grid snapping) ----

        function resolveGrid(mapEntry) {
            if (mapEntry && Number.isInteger(mapEntry.gridX) && Number.isInteger(mapEntry.gridY)) {
                return {x0: mapEntry.gridX, y0: mapEntry.gridY};
            }
            if (mapEntry?.grid && Number.isInteger(mapEntry.grid.x0) && Number.isInteger(mapEntry.grid.y0)) {
                return {x0: mapEntry.grid.x0, y0: mapEntry.grid.y0};
            }
            return DEFAULT_GRIDS[mapEntry?.id] || {x0: 0, y0: 0};
        }

        function resetTerrain() {
            terrainEpoch += 1;
            tileMap = new Map(TERRAIN.levels.map(lv => [lv, new Map()]));
            loadingTiles = 0;
            lastReadyCount = 0;
        }

        function scheduleDraw() {
            if (drawScheduled) return;
            drawScheduled = true;
            const run = () => {
                drawScheduled = false;
                draw();
            };
            if (typeof window.requestAnimationFrame === 'function') window.requestAnimationFrame(run);
            else setTimeout(run, 0);
        }

        const SAFE_TILE_BASE_RE = /^cache\/terrain\/[a-z0-9-]{1,64}\/$/;
        const SAFE_TILE_SCRIPT_RE = /^cache\/terrain\/[a-z0-9-]{1,64}\/index\.js$/;

        function safeTileBase(mapEntry) {
            if (!mapEntry || typeof mapEntry.id !== 'string' || !/^[a-z0-9-]{1,64}$/.test(mapEntry.id)) return '';
            const fallback = 'cache/terrain/' + mapEntry.id + '/';
            return typeof mapEntry.tileBase === 'string' && SAFE_TILE_BASE_RE.test(mapEntry.tileBase) ? mapEntry.tileBase : fallback;
        }

        function ingestTerrainRows(rows, tileBase) {
            if (!Array.isArray(rows) || typeof tileBase !== 'string' || !SAFE_TILE_BASE_RE.test(tileBase)) return 0;
            let added = 0;
            for (const row of rows) {
                let lv, tx, ty, name;
                if (Array.isArray(row) && row.length >= 4) {
                    [lv, tx, ty, name] = row;
                } else if (typeof row === 'string') {
                    const m = TILE_NAME_RE.exec(row);
                    if (!m) continue;
                    lv = Number(m[1]); tx = Number(m[2]); ty = Number(m[3]); name = row;
                } else continue;
                if (!tileMap.has(lv) || !Number.isInteger(tx) || !Number.isInteger(ty) || typeof name !== 'string' || !TILE_NAME_RE.test(name)) continue;
                const key = tx + ',' + ty;
                const bucket = tileMap.get(lv);
                const existing = bucket.get(key);
                const src = tileBase + name;
                if (existing && existing.src === src && existing.state !== 'failed') continue;
                bucket.set(key, {level: lv, x: tx, y: ty, name, src, img: null, state: 'idle'});
                added += 1;
            }
            return added;
        }

        function loadTerrainIndexScript(mapEntry) {
            const tileBase = safeTileBase(mapEntry);
            if (!tileBase) return;
            const scriptUrl = typeof mapEntry.tileScript === 'string' && SAFE_TILE_SCRIPT_RE.test(mapEntry.tileScript) ? mapEntry.tileScript : (tileBase + 'index.js');
            const targetId = mapEntry.id;
            const el = document.createElement('script');
            el.async = true;
            el.src = scriptUrl + '?v=' + (++scriptSerial);
            el.onload = () => {
                el.remove();
                if (!shownMap || shownMap.id !== targetId) return;
                const rows = window.__synthTerrainIndex?.[targetId];
                const added = Array.isArray(rows) ? ingestTerrainRows(rows, tileBase) : 0;
                if (added > 0) {
                    if (!buildRunning) updateTileCountStatus();
                    draw();
                }
            };
            el.onerror = () => { el.remove(); };
            document.head.append(el);
        }

        function hasAnyTerrain() {
            for (const bucket of tileMap.values()) if (bucket.size > 0) return true;
            return false;
        }

        function loadTile(tile) {
            if (tile.state !== 'idle' || loadingTiles >= TERRAIN.loading) return;
            const epoch = terrainEpoch;
            tile.state = 'loading';
            loadingTiles += 1;
            const img = new Image();
            img.decoding = 'async';
            img.onload = () => {
                img.onload = img.onerror = null;
                if (epoch !== terrainEpoch) return;
                loadingTiles = Math.max(0, loadingTiles - 1);
                if (img.naturalWidth > 0 && img.naturalHeight > 0) {
                    tile.img = img;
                    tile.state = 'ready';
                } else {
                    tile.state = 'failed';
                }
                scheduleDraw();
            };
            img.onerror = () => {
                img.onload = img.onerror = null;
                if (epoch !== terrainEpoch) return;
                loadingTiles = Math.max(0, loadingTiles - 1);
                tile.state = 'failed';
                scheduleDraw();
            };
            img.src = tile.src;
        }

        function visibleWorldBounds() {
            if (mode === 'town' && box) {
                return {
                    x0: box.x0 - tview.ox / tview.s,
                    x1: box.x0 + (width - tview.ox) / tview.s,
                    y0: box.y1 - (height - tview.oy) / tview.s,
                    y1: box.y1 + tview.oy / tview.s,
                    perPx: 1 / tview.s,
                };
            }
            const ux = (MAP.xMax - MAP.xMin) / MAP.width;
            const uy = (MAP.yMax - MAP.yMin) / MAP.height;
            const left = Math.max(0, -view.ox / view.s);
            const right = Math.min(MAP.width, (width - view.ox) / view.s);
            const top = Math.max(0, -view.oy / view.s);
            const bottom = Math.min(MAP.height, (height - view.oy) / view.s);
            return {
                x0: MAP.xMin + left * ux,
                x1: MAP.xMin + right * ux,
                y0: MAP.yMax - bottom * uy,
                y1: MAP.yMax - top * uy,
                perPx: ux / view.s,
            };
        }

        function wantedTerrainLevel(perPx) {
            const device = perPx / ratio;
            for (const lv of TERRAIN.levels) {
                if (lv * TERRAIN.cell / TERRAIN.tilePx <= device * TERRAIN.slack) return lv;
            }
            return TERRAIN.levels[TERRAIN.levels.length - 1];
        }

        function drawTerrainLayer(alpha) {
            if (!hasAnyTerrain()) return false;
            const bounds = visibleWorldBounds();
            const wanted = wantedTerrainLevel(bounds.perPx);
            let drewAny = false;
            context.save();
            if (mode === 'world') {
                context.beginPath();
                context.rect(view.ox, view.oy, MAP.width * view.s, MAP.height * view.s);
                context.clip();
            }
            context.globalAlpha = alpha;
            context.imageSmoothingEnabled = true;
            context.imageSmoothingQuality = 'high';
            for (const lv of TERRAIN.levels) {
                if (lv < wanted) break;
                const bucket = tileMap.get(lv);
                if (!bucket || !bucket.size) continue;
                const size = lv * TERRAIN.cell;
                const startX = Math.floor((bounds.x0 / TERRAIN.cell - gridOrigin.x0) / lv) * lv + gridOrigin.x0;
                const startY = Math.floor((bounds.y0 / TERRAIN.cell - gridOrigin.y0) / lv) * lv + gridOrigin.y0;
                for (let tx = startX; tx * TERRAIN.cell < bounds.x1; tx += lv) {
                    for (let ty = startY; ty * TERRAIN.cell < bounds.y1; ty += lv) {
                        const tile = bucket.get(tx + ',' + ty);
                        if (!tile) continue;
                        if (tile.state === 'idle') loadTile(tile);
                        if (tile.state !== 'ready' || !tile.img) continue;
                        const west = tx * TERRAIN.cell, east = west + size;
                        const south = ty * TERRAIN.cell, north = south + size;
                        const nw = mode === 'town' ? townScreen(west, north) : toScreen(project(west, north));
                        const se = mode === 'town' ? townScreen(east, south) : toScreen(project(east, south));
                        const left = Math.floor(nw.x), top = Math.floor(nw.y);
                        const drawW = Math.ceil(se.x) - left + 1, drawH = Math.ceil(se.y) - top + 1;
                        if (drawW <= 0 || drawH <= 0) continue;
                        context.drawImage(tile.img, left, top, drawW, drawH);
                        drewAny = true;
                    }
                }
            }
            context.restore();
            return drewAny;
        }

        function drawNpcRoutes() {
            context.save();
            context.strokeStyle = palette.travel;
            context.globalAlpha = 0.85;
            context.lineWidth = 2;
            context.setLineDash([6, 4]);
            for (const item of placed) {
                const route = item.npc.pos?.route;
                if (!Array.isArray(route) || route.length < 2) continue;
                const nx = item.npc.pos.x, ny = item.npc.pos.y;
                let nearest = 0, bestD = Infinity;
                for (let i = 0; i < route.length; i++) {
                    const d = Math.hypot(route[i][0] - nx, route[i][1] - ny);
                    if (d < bestD) { bestD = d; nearest = i; }
                }
                const rest = route.slice(nearest + 1);
                if (!rest.length) continue;
                const start = toScreen(item.point);
                context.beginPath();
                context.moveTo(start.x, start.y);
                for (const [rx, ry] of rest) {
                    const p = toScreen(project(rx, ry));
                    context.lineTo(p.x, p.y);
                }
                context.stroke();
            }
            context.restore();
        }

        function drawPlayerMarker(taken) {
            if (!playerPoint || !Number.isFinite(playerPoint.x) || !Number.isFinite(playerPoint.y)) return;
            const at = mode === 'town' ? townScreen(playerPoint.x, playerPoint.y) : toScreen(project(playerPoint.x, playerPoint.y));
            if (at.x < -20 || at.y < -20 || at.x > width + 20 || at.y > height + 20) return;
            if (window.SynthPlaceIcons?.drawPlayer) {
                window.SynthPlaceIcons.drawPlayer(context, at.x, at.y, 8);
            } else {
                context.save();
                context.beginPath();
                context.moveTo(at.x, at.y - 8);
                context.lineTo(at.x + 6, at.y + 6);
                context.lineTo(at.x, at.y + 3);
                context.lineTo(at.x - 6, at.y + 6);
                context.closePath();
                context.fillStyle = palette.accent;
                context.strokeStyle = palette.halo;
                context.lineWidth = 2.5;
                context.stroke();
                context.fill();
                context.restore();
            }
            placeLabel('You', at.x, at.y, 9, '700 12px ' + FONT, palette.accent, taken);
        }

        function updateTileCountStatus() {
            let count = 0;
            for (const bucket of tileMap.values()) count += bucket.size;
            tileStatus.textContent = count > 0 ? (count + ' terrain tiles') : '';
        }

        function renderBuildProgress(prog) {
            const wasRunning = buildRunning;
            buildRunning = Boolean(prog && prog.running);
            buildBtn.disabled = buildRunning;
            buildBtn.textContent = buildRunning ? 'Building Tiles…' : 'Build Map Tiles';
            const total = Number.isFinite(prog?.total) && prog.total > 0 ? Math.floor(prog.total) : 0;
            const done = Number.isFinite(prog?.done) && prog.done >= 0 ? Math.floor(prog.done) : 0;
            const ready = Number.isFinite(prog?.ready) && prog.ready >= 0 ? Math.floor(prog.ready) : 0;
            if (buildRunning && total > 0) {
                tileProgress.hidden = false;
                tileProgressBar.style.width = Math.min(100, Math.round(done * 100 / total)) + '%';
            } else {
                tileProgress.hidden = true;
                tileProgressBar.style.width = '0%';
            }
            if (buildRunning) {
                tileStatus.textContent = (typeof prog.message === 'string' && prog.message)
                    ? prog.message
                    : ('Building ' + done + (total ? ' / ' + total : '') + ' tiles…');
            } else if (prog && typeof prog.message === 'string' && prog.message && (done > 0 || ready > 0)) {
                tileStatus.textContent = prog.message;
            } else {
                updateTileCountStatus();
            }
            if (shownMap && (ready > lastReadyCount || (wasRunning && !buildRunning && ready > 0))) {
                lastReadyCount = Math.max(lastReadyCount, ready);
                for (const bucket of tileMap.values()) {
                    for (const tile of bucket.values()) {
                        if (tile.state === 'failed') tile.state = 'idle';
                    }
                }
                loadTerrainIndexScript(shownMap);
            } else if (ready > lastReadyCount) {
                lastReadyCount = ready;
            }
        }

        function shown(tier) {
            if (tier === 'capital') return true;
            return worldZoom() >= (tier === 'town' ? DETAIL.town : DETAIL.place);
        }

        // ---- Places ----

        // The nearest ancestor of a place that has its own map point, or null.
        function ownAncestor(place) {
            let current = place, depth = 0;
            while (current && !current.own && depth++ < 16) current = byId.get(current.parent);
            return current && current.own ? current : null;
        }

        // Whether a place lies under the settlement through its parents.
        function within(place, root) {
            let current = byId.get(place.parent), depth = 0;
            while (current && depth++ < 16) {
                if (current === root) return true;
                current = byId.get(current.parent);
            }
            return false;
        }

        // Settlements open when they have places of their own with a map point near them; their ground covers those
        // places and the settlement's marker. Places inside a building are named in its card.
        function prepareTowns(entries) {
            const result = [];
            for (const entry of entries) {
                if (!entry.own || !OPENS.includes(entry.kind)) continue;
                const buildings = [];
                for (const other of entries) {
                    if (other !== entry && other.own && within(other, entry) &&
                        Math.hypot(other.x - entry.x, other.y - entry.y) <= TOWN_REACH) buildings.push({place: other, name: other.name, x: other.x, y: other.y, inside: []});
                }
                if (!buildings.length) continue;
                const all = [{place: entry, name: entry.name, x: entry.x, y: entry.y, inside: []}].concat(buildings);
                for (const other of entries) {
                    if (other.own || !within(other, entry)) continue;
                    const host = ownAncestor(other);
                    const at = all.find(item => item.place === host);
                    if (at) at.inside.push(other.name);
                }
                const xs = all.map(item => item.x), ys = all.map(item => item.y);
                result.push({
                    place: entry, name: entry.name, capital: entry.kind === 'city', point: project(entry.x, entry.y),
                    // The settlement's own marker first, then its places west to east, so Tab moves across it.
                    buildings: all.slice(0, 1).concat(buildings.sort((a, b) => a.x - b.x || b.y - a.y)),
                    box: {x0: Math.min(...xs) - TOWN_PAD, x1: Math.max(...xs) + TOWN_PAD, y0: Math.min(...ys) - TOWN_PAD, y1: Math.max(...ys) + TOWN_PAD}
                });
            }
            return result.sort((a, b) => a.capital !== b.capital ? (a.capital ? -1 : 1) : a.name.localeCompare(b.name));
        }

        const townNamed = name => towns.find(entry => entry.name === name) || null;

        function openTown(next) {
            if (!next) return;
            if (mode === 'world') worldBefore = {s: view.s, ox: view.ox, oy: view.oy};
            mode = 'town';
            town = next;
            box = next.box;
            townItems = townNpcs();
            focusIndex = -1;
            hoverTarget = null;
            cardKey = '';
            renderChrome();
            fitView();
        }

        function leaveTown() {
            if (mode !== 'town') return;
            const left = town;
            mode = 'world';
            town = box = null;
            townItems = [];
            hoverTarget = null;
            cardKey = '';
            if (worldBefore) Object.assign(view, worldBefore);
            else {
                view.s = fitScale * 4;
                view.ox = width / 2 - left.point.x * view.s;
                view.oy = height / 2 - left.point.y * view.s;
            }
            clampView();
            focusIndex = focusables().findIndex(entry => entry.town === left);
            renderChrome();
            draw();
        }

        // The settlement view's NPCs: those on its ground, each at the place it was seen at when that is one of the
        // settlement's (or inside one), else at its exact position when that is right at a place.
        function townNpcs() {
            const result = [];
            for (const npc of npcs) {
                const pos = npc.pos;
                if (!pos || pos.map !== shownMap?.id || pos.x < box.x0 || pos.x > box.x1 || pos.y < box.y0 || pos.y > box.y1) continue;
                let home = null;
                const known = pos.placeId == null ? null : byId.get(pos.placeId);
                const host = known ? ownAncestor(known) : null;
                if (host) home = town.buildings.find(building => building.place === host) || null;
                if (!home && pos.exact) {
                    let best = SNAP_UNITS;
                    for (const building of town.buildings) {
                        const distance = Math.hypot(building.x - pos.x, building.y - pos.y);
                        if (distance < best) {
                            best = distance;
                            home = building;
                        }
                    }
                }
                result.push({npc, building: home});
            }
            return result;
        }

        function focusables() {
            if (mode === 'town') return town.buildings.map(building => ({building})).concat(townItems.map(item => ({item, npc: item.npc})));
            return placed.map(item => ({item, npc: item.npc})).concat(towns.map(entry => ({town: entry})));
        }

        // ---- Drawing ----

        function placeLabel(text, x, y, r, font, color, taken) {
            context.font = font;
            const w = context.measureText(text).width, h = parseFloat(/(\d+(\.\d+)?)px/.exec(font)[1]) + 4;
            const tries = [[x + r + 5, y - h / 2], [x - r - 5 - w, y - h / 2], [x - w / 2, y - r - 4 - h], [x - w / 2, y + r + 4]];
            for (const [left, top] of tries) {
                const labelBox = {x: left, y: top, w, h};
                if (left < 2 || top < 2 || left + w > width - 2 || top + h > height - 2 || overlaps(labelBox, taken)) continue;
                taken.push(labelBox);
                context.textBaseline = 'middle';
                context.lineJoin = 'round';
                context.lineWidth = 4;
                context.strokeStyle = palette.halo;
                context.strokeText(text, left, top + h / 2);
                context.fillStyle = color;
                context.fillText(text, left, top + h / 2);
                return true;
            }
            return false;
        }

        function dot(x, y, r, fill) {
            context.beginPath();
            context.arc(x, y, r + 1.5, 0, Math.PI * 2);
            context.fillStyle = palette.halo;
            context.fill();
            context.beginPath();
            context.arc(x, y, r, 0, Math.PI * 2);
            context.fillStyle = fill;
            context.fill();
        }

        function buildGroups() {
            groups = [];
            for (const item of placed) {
                const at = toScreen(item.point);
                const group = groups.find(other => Math.abs(other.x - at.x) < GROUP_PX && Math.abs(other.y - at.y) < GROUP_PX);
                if (group) group.items.push(item);
                else groups.push({x: at.x, y: at.y, items: [item]});
            }
            for (const group of groups) group.r = PIN_RADIUS + Math.min(3, group.items.length - 1);
        }

        function buildTownGroups(items) {
            groups = [];
            const byBuilding = [];
            for (const item of items) {
                if (!item.building) {
                    const at = townScreen(item.npc.pos.x, item.npc.pos.y);
                    groups.push({x: at.x, y: at.y, r: PIN_RADIUS, items: [item]});
                    continue;
                }
                let entry = byBuilding.find(other => other.building === item.building);
                if (!entry) byBuilding.push(entry = {building: item.building, items: []});
                entry.items.push(item);
            }
            for (const entry of byBuilding) {
                const at = townScreen(entry.building.x, entry.building.y), count = entry.items.length;
                entry.items.forEach((item, index) => {
                    const angle = -Math.PI / 2 + (count > 1 ? index * Math.PI * 2 / count : 0);
                    const distance = count > 1 ? FAN_PX + Math.max(0, count - 6) * 2 : FAN_PX;
                    groups.push({x: at.x + Math.cos(angle) * distance, y: at.y + Math.sin(angle) * distance, r: PIN_RADIUS - 1, items: [item], anchor: at});
                });
            }
        }

        const groupOf = item => groups.find(group => group.items.includes(item)) || null;

        function spotOf(entry) {
            const spot = spots.find(other => (entry.town && other.town === entry.town) || (entry.building && other.building === entry.building));
            if (spot) return spot;
            if (entry.town) {
                const at = toScreen(entry.town.point);
                return {x: at.x, y: at.y, r: 10, town: entry.town};
            }
            return null;
        }

        // A pin split by its NPCs' states: travel solid, stay half bright, own routine faint; a dead NPC's pin is crossed.
        function drawPin(group) {
            const counts = {travel: 0, stay: 0, own: 0};
            for (const item of group.items) counts[item.npc.state] += 1;
            const total = group.items.length;
            let start = -Math.PI / 2;
            if (group.anchor) {
                context.beginPath();
                context.moveTo(group.anchor.x, group.anchor.y);
                context.lineTo(group.x, group.y);
                context.lineWidth = 1;
                context.strokeStyle = palette.accent;
                context.globalAlpha = 0.5;
                context.stroke();
                context.globalAlpha = 1;
            }
            context.beginPath();
            context.arc(group.x, group.y, group.r + 3, 0, Math.PI * 2);
            context.fillStyle = palette.halo;
            context.fill();
            for (const state of STATES) {
                if (!counts[state]) continue;
                const end = start + Math.PI * 2 * counts[state] / total;
                context.beginPath();
                context.moveTo(group.x, group.y);
                context.arc(group.x, group.y, group.r, start, end);
                context.closePath();
                context.fillStyle = palette[state];
                context.fill();
                start = end;
            }
            context.beginPath();
            context.arc(group.x, group.y, group.r, 0, Math.PI * 2);
            context.lineWidth = 2;
            context.strokeStyle = palette.accent;
            context.stroke();
            if (group.items.every(item => item.npc.pos.dead)) {
                const d = group.r * 0.6;
                context.beginPath();
                context.moveTo(group.x - d, group.y - d);
                context.lineTo(group.x + d, group.y + d);
                context.moveTo(group.x + d, group.y - d);
                context.lineTo(group.x - d, group.y + d);
                context.lineWidth = 2;
                context.strokeStyle = palette.dead;
                context.stroke();
            }
        }

        const labelOf = group => group.items.length > 1 ? group.items[0].npc.name + ' +' + (group.items.length - 1) : group.items[0].npc.name;

        function pinBoxes() {
            return groups.map(group => ({x: group.x - group.r - 5, y: group.y - group.r - 5, w: group.r * 2 + 10, h: group.r * 2 + 10}));
        }

        // Moves a pin that would cover a city or settlement marker to just above it, tied to it by a thin line.
        function clearMarkers(markerSpots) {
            for (const group of groups) {
                const marker = markerSpots.find(other => Math.hypot(group.x - other.x, group.y - other.y) < other.r + group.r + 3);
                if (!marker) continue;
                group.x = marker.x;
                group.y = marker.y - marker.r - group.r - 6;
                group.anchor = {x: marker.x, y: marker.y - marker.r};
            }
        }

        // The ground: hill-shaded terrain tiles underneath the subtle Fallout cell grid.
        function drawGround() {
            const left = view.ox, top = view.oy, w = MAP.width * view.s, h = MAP.height * view.s;
            context.fillStyle = palette.ground;
            context.fillRect(left, top, w, h);
            drawTerrainLayer(1);
            const pxPerCell = CELL / (MAP.xMax - MAP.xMin) * MAP.width * view.s;
            const step = pxPerCell >= 24 ? 1 : 8;
            context.save();
            context.beginPath();
            context.rect(left, top, w, h);
            context.clip();
            context.lineWidth = 1;
            context.strokeStyle = palette.grid;
            context.beginPath();
            for (let cell = Math.ceil(MAP.xMin / CELL / step) * step; cell * CELL <= MAP.xMax; cell += step) {
                const x = Math.round(toScreen(project(cell * CELL, 0)).x) + 0.5;
                context.moveTo(x, top);
                context.lineTo(x, top + h);
            }
            for (let cell = Math.ceil(MAP.yMin / CELL / step) * step; cell * CELL <= MAP.yMax; cell += step) {
                const y = Math.round(toScreen(project(0, cell * CELL)).y) + 0.5;
                context.moveTo(left, y);
                context.lineTo(left + w, y);
            }
            context.stroke();
            context.restore();
            context.strokeStyle = palette.edge;
            context.strokeRect(Math.round(left) + 0.5, Math.round(top) + 0.5, Math.round(w) - 1, Math.round(h) - 1);
        }

        function drawWorld() {
            drawGround();
            drawNpcRoutes();
            spots = [];
            const labels = {capital: [], town: [], place: []};
            const markerSpots = [];
            const zoom = worldZoom();
            for (const marker of markers) {
                if (!shown(marker.tier)) continue;
                const at = toScreen(marker.point);
                if (at.x < -40 || at.y < -40 || at.x > width + 40 || at.y > height + 40) continue;
                let r = marker.tier === 'capital' ? 5 : marker.tier === 'town' ? 3.5 : 2.5;
                if (!marker.found) context.globalAlpha = UNDISCOVERED_ALPHA;
                const iconR = marker.tier === 'capital' ? 8 : marker.tier === 'town' ? 6.5 : 5.5;
                if (window.SynthPlaceIcons?.draw(context, at.x, at.y, iconR, marker.kind, {halo: palette.halo, glyph: palette.accent})) r = iconR;
                else dot(at.x, at.y, r, marker.tier === 'place' ? palette.place : palette.accent);
                context.globalAlpha = 1;
                if (marker.tier !== 'place') markerSpots.push({x: at.x, y: at.y, r});
                if (marker.tier !== 'place' || zoom >= DETAIL.label)
                    labels[marker.tier].push({text: marker.name, x: at.x, y: at.y, r, color: marker.found ? palette.text : palette.place});
            }
            for (const entry of towns) {
                if (!shown(entry.capital ? 'capital' : 'town')) continue;
                const at = toScreen(entry.point);
                spots.push({x: at.x, y: at.y, r: 10, town: entry});
            }
            buildGroups();
            clearMarkers(markerSpots);
            groups.forEach(drawPin);
            const taken = pinBoxes();
            drawPlayerMarker(taken);
            for (const group of groups) placeLabel(labelOf(group), group.x, group.y, group.r, '600 13px ' + FONT, palette.accent, taken);
            for (const label of labels.capital) placeLabel(label.text, label.x, label.y, label.r, '600 14px ' + FONT, label.color, taken);
            for (const label of labels.town) placeLabel(label.text, label.x, label.y, label.r, '600 12px ' + FONT, label.color, taken);
            for (const label of labels.place) placeLabel(label.text, label.x, label.y, label.r, '12px ' + FONT, label.color, taken);
        }

        function drawTown() {
            context.fillStyle = palette.ground;
            context.fillRect(0, 0, width, height);
            drawTerrainLayer(TERRAIN.townAlpha);
            spots = town.buildings.map(building => {
                const at = townScreen(building.x, building.y);
                return {x: at.x, y: at.y, r: BUILDING_PX + 4, building};
            });
            // The ground the places cover: their hull, pushed out a little, dashed.
            if (spots.length > 2) {
                const outline = hull(spots);
                let middleX = 0, middleY = 0;
                for (const point of outline) {
                    middleX += point.x / outline.length;
                    middleY += point.y / outline.length;
                }
                context.beginPath();
                outline.forEach((point, index) => {
                    const dx = point.x - middleX, dy = point.y - middleY, grow = 1 + 30 / Math.max(1, Math.hypot(dx, dy));
                    if (index) context.lineTo(middleX + dx * grow, middleY + dy * grow);
                    else context.moveTo(middleX + dx * grow, middleY + dy * grow);
                });
                context.closePath();
                context.globalAlpha = 0.07;
                context.fillStyle = palette.accent;
                context.fill();
                context.globalAlpha = 0.45;
                context.setLineDash([8, 6]);
                context.lineWidth = 2;
                context.strokeStyle = palette.accent;
                context.stroke();
                context.setLineDash([]);
                context.globalAlpha = 1;
            }
            for (const spot of spots) {
                if (!spot.building.place.found) context.globalAlpha = UNDISCOVERED_ALPHA;
                context.fillStyle = palette.building;
                context.fillRect(spot.x - BUILDING_PX, spot.y - BUILDING_PX, BUILDING_PX * 2, BUILDING_PX * 2);
                context.lineWidth = 1.5;
                context.strokeStyle = palette.accent;
                context.strokeRect(spot.x - BUILDING_PX, spot.y - BUILDING_PX, BUILDING_PX * 2, BUILDING_PX * 2);
                context.globalAlpha = 1;
            }
            buildTownGroups(townItems);
            groups.forEach(drawPin);
            const taken = pinBoxes().concat(spots.map(spot => ({x: spot.x - BUILDING_PX - 1, y: spot.y - BUILDING_PX - 1, w: BUILDING_PX * 2 + 2, h: BUILDING_PX * 2 + 2})));
            drawPlayerMarker(taken);
            const occupied = spot => townItems.some(item => item.building === spot.building);
            const buildingLabel = spot => {
                const font = '12.5px ' + FONT, color = spot.building.place.found ? palette.text : palette.place;
                if (placeLabel(spot.building.name, spot.x, spot.y, BUILDING_PX, font, color, taken)) return;
                if (occupied(spot)) placeLabel(spot.building.name, spot.x, spot.y, FAN_PX + PIN_RADIUS, font, color, taken);
            };
            spots.filter(occupied).forEach(buildingLabel);
            for (const group of groups) placeLabel(group.items[0].npc.name, group.x, group.y, group.r, '600 12.5px ' + FONT, palette.accent, taken);
            spots.filter(spot => !occupied(spot)).forEach(buildingLabel);
            drawCompass();
        }

        function drawCompass() {
            context.save();
            context.translate(width - 34, 46);
            context.beginPath();
            context.moveTo(0, -20);
            context.lineTo(6, 0);
            context.lineTo(0, 20);
            context.lineTo(-6, 0);
            context.closePath();
            context.fillStyle = palette.halo;
            context.fill();
            context.lineWidth = 1.5;
            context.strokeStyle = palette.accent;
            context.stroke();
            context.beginPath();
            context.moveTo(0, -20);
            context.lineTo(6, 0);
            context.lineTo(-6, 0);
            context.closePath();
            context.fillStyle = palette.accent;
            context.fill();
            context.font = '600 12px ' + FONT;
            context.textAlign = 'center';
            context.textBaseline = 'bottom';
            context.fillText('N', 0, -23);
            context.restore();
        }

        function draw() {
            if (!width || !height) return;
            context.setTransform(ratio, 0, 0, ratio, 0, 0);
            context.textAlign = 'left';
            context.fillStyle = palette.frame;
            context.fillRect(0, 0, width, height);
            if (mode === 'town') drawTown(); else drawWorld();
            const entries = focusables();
            const focused = focusIndex >= 0 && focusIndex < entries.length && document.activeElement === canvas ? entries[focusIndex] : null;
            const target = focused ? (focused.item ? groupOf(focused.item) : spotOf(focused)) : null;
            if (target) {
                context.beginPath();
                context.arc(target.x, target.y, (target.r || PIN_RADIUS) + 6, 0, Math.PI * 2);
                context.lineWidth = 2;
                context.setLineDash([4, 3]);
                context.strokeStyle = palette.text;
                context.stroke();
                context.setLineDash([]);
            }
            showCard(target || hoverTarget, target ? focused : null);
        }

        // ---- Card ----

        function showCard(target, focused) {
            if (!target) {
                card.hidden = true;
                cardKey = '';
                return;
            }
            let key, fill;
            if (target.items) {
                const items = focused?.item && target.items.includes(focused.item)
                    ? [focused.item].concat(target.items.filter(item => item !== focused.item)) : target.items;
                key = 'npc:' + items.map(item => item.npc.id).join(',');
                fill = () => fillCard(items, null, focused ? (onHistory ? 'Press Enter for the roster row, H for History' : 'Press Enter for the roster row') : '');
            } else if (target.town) {
                const count = target.town.buildings.length - 1;
                key = 'town:' + target.town.name;
                fill = () => fillCard([], {title: target.town.name, lines: [window.SynthPlaceIcons?.label(target.town.place.kind) || 'Settlement',
                    count + (count === 1 ? ' place' : ' places')]}, focused ? 'Press Enter to open its map' : '');
            } else {
                const building = target.building;
                const inside = townItems.filter(item => item.building === building);
                key = 'building:' + building.name + ':' + inside.map(item => item.npc.id).join(',');
                fill = () => {
                    const lines = [(window.SynthPlaceIcons?.label(building.place.kind) || 'Place') + (building.place.found ? '' : ' · not discovered') +
                        (inside.length ? ' · ' + inside.length + ' on the roster here' : '')];
                    if (building.inside.length) lines.push('Inside: ' + building.inside.slice(0, 4).join(', ') + (building.inside.length > 4 ? ' and ' + (building.inside.length - 4) + ' more' : ''));
                    fillCard(inside, {title: building.name, lines}, focused && inside.length ? 'Press Enter for their cards' : '');
                };
            }
            key += focused ? '|focus' : '';
            if (key !== cardKey || card.hidden) {
                cardKey = key;
                fill();
            }
            card.hidden = false;
            const cardWidth = card.offsetWidth, cardHeight = card.offsetHeight, r = target.r || PIN_RADIUS;
            let left = target.x + r + 12;
            const top = target.y - cardHeight / 2;
            if (left + cardWidth > width - 8) left = target.x - r - 12 - cardWidth;
            card.style.left = Math.max(8, Math.min(width - cardWidth - 8, left)) + 'px';
            card.style.top = Math.max(8, Math.min(height - cardHeight - 8, top)) + 'px';
        }

        function fillCard(items, heading, keys) {
            card.textContent = '';
            if (heading) {
                const head = element('div', 'life-map-card-entry life-map-card-place');
                head.append(element('strong', '', heading.title));
                for (const line of heading.lines) head.append(element('span', '', line));
                card.append(head);
            }
            for (const item of items.slice(0, 4)) {
                const npc = item.npc;
                const entry = element('div', 'life-map-card-entry');
                const title = element('strong');
                title.append(element('span', 'life-map-key life-' + npc.state), npc.name);
                entry.append(title);
                let place = npc.place || npc.pos.place || 'Unknown place';
                if (npc.pos.dead) place += ' · dead';
                entry.append(element('span', '', place));
                if (npc.doing) entry.append(element('span', '', npc.doing));
                entry.append(element('small', '', npc.seen?.date ? 'Last seen ' + npc.seen.date + (npc.seen.near ? ' · near the player' : '') : 'No sighting yet'));
                if (onHistory) {
                    const history = element('button', 'life-map-card-history', 'History');
                    history.type = 'button';
                    history.tabIndex = -1;
                    history.title = 'Show what ' + npc.name + ' thought, wrote and did';
                    history.addEventListener('click', () => onHistory(npc.id));
                    entry.append(history);
                }
                card.append(entry);
            }
            if (items.length > 4) card.append(element('small', '', 'And ' + (items.length - 4) + ' more'));
            if (keys) card.append(element('small', 'life-map-card-keys', keys));
        }

        function nearCard(x, y) {
            if (!hoverTarget || card.hidden) return false;
            const r = hoverTarget.r || PIN_RADIUS;
            const left = Math.min(hoverTarget.x - r, card.offsetLeft) - 4, right = Math.max(hoverTarget.x + r, card.offsetLeft + card.offsetWidth) + 4;
            const top = Math.min(hoverTarget.y - r, card.offsetTop) - 4, bottom = Math.max(hoverTarget.y + r, card.offsetTop + card.offsetHeight) + 4;
            return x >= left && x <= right && y >= top && y <= bottom;
        }

        // ---- List beside the map ----

        const mapNamed = id => maps.find(entry => entry.id === id) || null;

        // Why an NPC has no pin on the map shown, or ''.
        function notDrawn(npc, item) {
            if (!npc.pos) return 'No position yet';
            if (npc.pos.map !== shownMap?.id) return 'On ' + (mapNamed(npc.pos.map)?.name || 'another map');
            return item ? '' : 'Not on this map';
        }

        function renderList() {
            list.textContent = '';
            let hidden = 0;
            for (const npc of npcs) {
                const item = placed.find(entry => entry.npc === npc) || null;
                const otherMap = npc.pos && npc.pos.map !== shownMap?.id ? mapNamed(npc.pos.map) : null;
                const reason = notDrawn(npc, item);
                if (reason) hidden += 1;
                const row = element('li');
                const button = element('button', 'life-map-entry');
                button.type = 'button';
                button.append(element('span', 'life-map-key life-' + npc.state));
                const text = element('span', 'life-map-entry-text');
                text.append(element('strong', '', npc.name), element('small', '', npc.place || npc.pos?.place || 'Unknown place'));
                if (reason) text.append(element('small', 'life-map-off', reason));
                button.append(text);
                button.title = otherMap ? 'Show ' + npc.name + ' on the map of ' + otherMap.name : reason ? 'Open ' + npc.name + ' in the roster' : 'Show ' + npc.name + ' on the map';
                button.addEventListener('click', () => {
                    if (otherMap) {
                        pickedMap = true;
                        setMap(otherMap);
                        const found = placed.find(entry => entry.npc.id === npc.id);
                        if (found) centreOn(found);
                    } else if (item) centreOn(item);
                    else onOpen(npc.id);
                });
                row.append(button);
                list.append(row);
            }
            hiddenNote.textContent = hidden > 0 ? hidden + ' of ' + npcs.length + ' not on this map.' : '';
            if (!npcs.length) list.append(element('li', 'life-map-note', 'No NPCs yet. Look at an NPC, then press Enrol.'));
        }

        function centreOn(item) {
            if (mode === 'town') {
                const inTown = focusables().findIndex(entry => entry.npc === item.npc);
                if (inTown >= 0) {
                    focusIndex = inTown;
                    reveal(focusables()[inTown]);
                    canvas.focus();
                    draw();
                    return;
                }
                leaveTown();
            }
            view.s = Math.max(view.s, fitScale * 3);
            clampView();
            view.ox = width / 2 - item.point.x * view.s;
            view.oy = height / 2 - item.point.y * view.s;
            clampView();
            focusIndex = placed.indexOf(item);
            canvas.focus();
            draw();
        }

        function reveal(entry) {
            if (mode === 'town') {
                const x = entry.building ? entry.building.x : entry.npc.pos.x, y = entry.building ? entry.building.y : entry.npc.pos.y;
                const at = townScreen(x, y);
                if (at.x < 24 || at.y < 24 || at.x > width - 24 || at.y > height - 24) {
                    tview.ox += width / 2 - at.x;
                    tview.oy += height / 2 - at.y;
                    clampTown();
                }
                return;
            }
            const point = entry.item ? entry.item.point : entry.town.point;
            if (entry.town && !entry.town.capital && worldZoom() < DETAIL.town) {
                const before = toScreen(point);
                view.s = fitScale * DETAIL.town;
                clampView();
                view.ox = before.x - point.x * view.s;
                view.oy = before.y - point.y * view.s;
                clampView();
            }
            const screen = toScreen(point);
            if (screen.x < 24 || screen.y < 24 || screen.x > width - 24 || screen.y > height - 24) {
                view.ox += width / 2 - screen.x;
                view.oy += height / 2 - screen.y;
                clampView();
            }
        }

        function hitTest(x, y) {
            for (let i = groups.length - 1; i >= 0; i--) if (Math.hypot(groups[i].x - x, groups[i].y - y) <= groups[i].r + 5) return groups[i];
            for (let i = spots.length - 1; i >= 0; i--) if (Math.hypot(spots[i].x - x, spots[i].y - y) <= spots[i].r) return spots[i];
            return null;
        }

        function townNear(x, y) {
            let best = null, distance = OPEN_TOWN_PX;
            for (const entry of towns) {
                const at = toScreen(entry.point), d = Math.hypot(at.x - x, at.y - y);
                if (d < distance) {
                    distance = d;
                    best = entry;
                }
            }
            return best;
        }

        function pointer(event) {
            const rect = canvas.getBoundingClientRect();
            return {x: event.clientX - rect.left, y: event.clientY - rect.top};
        }

        // ---- Input ----

        canvas.addEventListener('wheel', event => {
            event.preventDefault();
            const at = pointer(event);
            const factor = Math.pow(ZOOM_STEP, -event.deltaY / 100);
            if (mode === 'world' && factor > 1 && view.s >= fitScale * MAX_ZOOM * 0.999) {
                openTown(townNear(at.x, at.y));
                return;
            }
            if (mode === 'town' && factor < 1 && tview.s <= tview.fit * TOWN_MIN * 1.001) {
                leaveTown();
                return;
            }
            zoomAt(factor, at.x, at.y);
        }, {passive: false});
        canvas.addEventListener('pointerdown', event => {
            if (event.button !== 0) return;
            const at = pointer(event), current = mode === 'town' ? tview : view;
            drag = {x: at.x, y: at.y, ox: current.ox, oy: current.oy, moved: false};
            canvas.setPointerCapture?.(event.pointerId);
        });
        canvas.addEventListener('pointermove', event => {
            const at = pointer(event);
            if (drag) {
                if (!drag.moved && Math.hypot(at.x - drag.x, at.y - drag.y) > 4) drag.moved = true;
                if (drag.moved) {
                    const current = mode === 'town' ? tview : view;
                    current.ox = drag.ox + at.x - drag.x;
                    current.oy = drag.oy + at.y - drag.y;
                    if (mode === 'town') clampTown(); else clampView();
                    hoverTarget = null;
                    canvas.classList.add('is-dragging');
                    draw();
                    return;
                }
            }
            const target = hitTest(at.x, at.y);
            canvas.classList.toggle('is-over-pin', !!target);
            if (!target && nearCard(at.x, at.y)) return;
            if (target !== hoverTarget) {
                hoverTarget = target;
                draw();
            }
        });
        function endDrag(event) {
            if (!drag) return;
            const moved = drag.moved;
            drag = null;
            canvas.classList.remove('is-dragging');
            if (moved || event.type === 'pointercancel') return;
            const at = pointer(event), target = hitTest(at.x, at.y);
            if (!target) return;
            if (target.town) {
                openTown(target.town);
                return;
            }
            if (!target.items) return;
            // A shared pin zooms in to split it; at the closest zoom, or for one NPC, it opens the first.
            if (mode === 'world' && target.items.length > 1 && view.s < fitScale * MAX_ZOOM) {
                zoomAt(2, target.x, target.y);
                return;
            }
            onOpen(target.items[0].npc.id);
        }
        canvas.addEventListener('pointerup', endDrag);
        canvas.addEventListener('pointercancel', endDrag);
        canvas.addEventListener('pointerleave', event => {
            if (event.relatedTarget && card.contains(event.relatedTarget)) return;
            if (!drag && hoverTarget) {
                hoverTarget = null;
                draw();
            }
        });
        card.addEventListener('pointerleave', event => {
            if (event.relatedTarget === canvas || !hoverTarget) return;
            hoverTarget = null;
            draw();
        });
        canvas.addEventListener('focus', () => draw());
        canvas.addEventListener('blur', () => draw());
        // Keys the map handles stop here, so the page's own Tab and Escape handling does not also act on them.
        canvas.addEventListener('keydown', event => {
            const key = event.key, entries = focusables();
            const focused = focusIndex >= 0 && focusIndex < entries.length ? entries[focusIndex] : null;
            const handled = () => {
                event.preventDefault();
                event.stopPropagation();
            };
            if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(key)) {
                handled();
                panBy(key === 'ArrowLeft' ? PAN_STEP : key === 'ArrowRight' ? -PAN_STEP : 0, key === 'ArrowUp' ? PAN_STEP : key === 'ArrowDown' ? -PAN_STEP : 0);
            } else if (key === '+' || key === '=' || key === 'Add') {
                handled();
                zoomAt(ZOOM_STEP, width / 2, height / 2);
            } else if (key === '-' || key === '_' || key === 'Subtract') {
                handled();
                zoomAt(1 / ZOOM_STEP, width / 2, height / 2);
            } else if (key === 'Home') {
                handled();
                fitView();
            } else if ((key === 'Backspace' || key === 'Escape' || event.keyCode === 27) && mode === 'town') {
                // Back to the map; Escape on the map itself goes on to the page, which returns to the roster.
                handled();
                leaveTown();
            } else if (key === 'Tab' && entries.length > 0) {
                // Tab moves through the entries; past the last (or before the first) it leaves the map for the page.
                let next = focusIndex + (event.shiftKey ? -1 : 1);
                if (focusIndex < 0 && event.shiftKey) next = entries.length - 1;
                if (next < 0 || next >= entries.length) {
                    focusIndex = -1;
                    draw();
                    return;
                }
                handled();
                focusIndex = next;
                reveal(entries[focusIndex]);
                draw();
            } else if (key === 'Enter' && focused) {
                handled();
                if (focused.town) openTown(focused.town);
                else if (focused.building) {
                    const first = entries.findIndex(entry => entry.item && entry.item.building === focused.building);
                    if (first >= 0) {
                        focusIndex = first;
                        draw();
                    }
                } else onOpen(focused.npc.id);
            } else if ((key === 'h' || key === 'H') && focused?.npc && onHistory) {
                handled();
                onHistory(focused.npc.id);
            }
        });
        crumbWorld.addEventListener('click', () => {
            leaveTown();
            canvas.focus();
        });
        buildBtn.addEventListener('click', () => {
            if (!onBuildTiles || buildRunning) return;
            buildRunning = true;
            buildBtn.disabled = true;
            buildBtn.textContent = 'Building Tiles…';
            tileStatus.textContent = 'Starting terrain tile build…';
            onBuildTiles(shownMap?.id || '');
        });
        zoomIn.addEventListener('click', () => zoomAt(ZOOM_STEP, width / 2, height / 2));
        zoomOut.addEventListener('click', () => {
            if (mode === 'town' && tview.s <= tview.fit * TOWN_MIN * 1.001) leaveTown();
            else zoomAt(1 / ZOOM_STEP, width / 2, height / 2);
        });
        fit.addEventListener('click', fitView);
        if (typeof ResizeObserver === 'function') {
            // A hidden Map panel has no size; measuring it then would clamp the zoom to a 1 x 1 frame.
            new ResizeObserver(() => {
                if (frame.getClientRects().length && measure()) {
                    if (mode === 'town') clampTown(); else clampView();
                    draw();
                }
            }).observe(frame);
        }

        // ---- Maps ----

        function placeNpcs() {
            placed = [];
            for (const npc of npcs) {
                if (!npc.pos || npc.pos.map !== shownMap?.id) continue;
                const point = project(npc.pos.x, npc.pos.y);
                if (point.x >= 0 && point.x <= MAP.width && point.y >= 0 && point.y <= MAP.height) placed.push({npc, point});
            }
        }

        // The markers of the map shown: each place with its own map point (a place inside another shares its point and
        // is named in that place's card instead); cities last, so they sit on top.
        function placePlaces() {
            const order = {place: 0, town: 1, capital: 2};
            const here = allPlaces.filter(place => place.map === shownMap?.id);
            markers = here.filter(place => place.own).map(place => ({name: place.name, kind: place.kind, tier: TIER[place.kind] || 'place',
                found: place.found, point: project(place.x, place.y)}))
                .filter(marker => marker.point.x >= 0 && marker.point.x <= MAP.width && marker.point.y >= 0 && marker.point.y <= MAP.height)
                .sort((a, b) => order[a.tier] - order[b.tier]);
            towns = prepareTowns(here);
        }

        function updateEmpty() {
            empty.hidden = !!shownMap && (markers.length > 0 || placed.length > 0);
            empty.textContent = !shownMap ? 'No map yet. The server has no maps for this game.'
                : 'No places on this map yet. SYNTH sends the location catalog to the server after the save loads.';
        }

        function setMap(next) {
            if (!next || shownMap?.id === next.id) return;
            shownMap = next;
            crumbMaps.value = next.id;
            gridOrigin = resolveGrid(next);
            playerPoint = Number.isFinite(next.playerX) && Number.isFinite(next.playerY) ? {x: next.playerX, y: next.playerY} : null;
            resetTerrain();
            const tileBase = safeTileBase(next);
            if (Array.isArray(next.tiles)) ingestTerrainRows(next.tiles, tileBase);
            if (Array.isArray(window.__synthTerrainIndex?.[next.id])) ingestTerrainRows(window.__synthTerrainIndex[next.id], tileBase);
            loadTerrainIndexScript(next);
            renderBuildProgress(next.buildProgress);
            MAP.xMin = next.x0;
            MAP.xMax = next.x1;
            MAP.yMin = next.y0;
            MAP.yMax = next.y1;
            MAP.width = 1950;
            MAP.height = Math.max(200, Math.round(1950 * (next.y1 - next.y0) / (next.x1 - next.x0)));
            mode = 'world';
            town = box = worldBefore = null;
            townItems = [];
            focusIndex = -1;
            hoverTarget = null;
            cardKey = '';
            card.hidden = true;
            placePlaces();
            placeNpcs();
            renderList();
            renderChrome();
            updateEmpty();
            fitted = false;
            if (frame.getClientRects().length) fitView();
        }

        // The map where most NPCs are, else the first.
        function busiestMap() {
            let best = null, bestCount = 0;
            for (const entry of maps) {
                const count = npcs.filter(npc => npc.pos?.map === entry.id).length;
                if (count > bestCount) {
                    best = entry;
                    bestCount = count;
                }
            }
            return best || maps[0] || null;
        }

        crumbMaps.addEventListener('change', () => {
            const next = maps.find(entry => entry.id === crumbMaps.value);
            if (!next) return;
            pickedMap = true;
            setMap(next);
            canvas.focus();
        });

        const api = {
            // One answer of the server: its maps, places and NPC points, with the roster rows the page shows
            // ({id: form, name, state, doing, place, seen}). NPCs without a point stay in the list. The view keeps its
            // map, zoom and open settlement across a refresh while they are still there.
            set(answer, rows) {
                maps = answer.maps.slice();
                allPlaces = answer.places.slice();
                byId = new Map(allPlaces.map(place => [place.id, place]));
                const points = new Map(answer.npcs.map(point => [point.form, point]));
                npcs = rows.map(row => Object.assign({}, row, {pos: points.get(row.id) || null}));
                crumbMaps.textContent = '';
                for (const entry of maps) {
                    const option = element('option', '', entry.name);
                    option.value = entry.id;
                    crumbMaps.append(option);
                }
                const keep = shownMap ? maps.find(entry => entry.id === shownMap.id) : null;
                const next = keep && pickedMap ? keep : busiestMap();
                if (!next) {
                    shownMap = null;
                    mode = 'world';
                    town = box = worldBefore = null;
                    townItems = [];
                    markers = [];
                    towns = [];
                    placed = [];
                } else if (!shownMap || next.id !== shownMap.id) {
                    shownMap = null;
                    setMap(next);
                    return;
                } else {
                    shownMap = next;
                    crumbMaps.value = next.id;
                    gridOrigin = resolveGrid(next);
                    playerPoint = Number.isFinite(next.playerX) && Number.isFinite(next.playerY) ? {x: next.playerX, y: next.playerY} : null;
                    const tileBase = safeTileBase(next);
                    if (Array.isArray(next.tiles)) ingestTerrainRows(next.tiles, tileBase);
                    if (Array.isArray(window.__synthTerrainIndex?.[next.id])) ingestTerrainRows(window.__synthTerrainIndex[next.id], tileBase);
                    loadTerrainIndexScript(next);
                    renderBuildProgress(next.buildProgress);
                    placePlaces();
                    placeNpcs();
                    if (mode === 'town') {
                        const same = townNamed(town.name);
                        if (same) {
                            town = same;
                            box = same.box;
                            townItems = townNpcs();
                        } else leaveTown();
                    }
                }
                focusIndex = -1;
                hoverTarget = null;
                renderList();
                renderChrome();
                updateEmpty();
                draw();
            },
            // Called when the tab is shown: the frame has a size only once it is visible.
            show() {
                readPalette();
                measure();
                if (!fitted) fitView();
                else {
                    if (mode === 'town') clampTown(); else clampView();
                    draw();
                }
            },
            // A new opening: nothing to draw until the next answer.
            clear() {
                pickedMap = false;
                maps = [];
                allPlaces = [];
                byId = new Map();
                npcs = [];
                placed = [];
                groups = [];
                spots = [];
                markers = [];
                towns = [];
                shownMap = null;
                playerPoint = null;
                resetTerrain();
                renderBuildProgress(null);
                focusIndex = -1;
                hoverTarget = null;
                fitted = false;
                mode = 'world';
                town = box = worldBefore = null;
                townItems = [];
                renderChrome();
                list.textContent = '';
                hiddenNote.textContent = '';
                card.hidden = true;
                cardKey = '';
                empty.hidden = true;
                draw();
            },
            // Live mapTilesState progress update from native: updates progress bar, status, and reloads index.js as tiles land.
            setBuildProgress(prog) {
                renderBuildProgress(prog);
            },
            // For checks: where an NPC's pin is on the canvas, the view, and opening a settlement by name.
            screenOf(id) {
                const group = groups.find(entry => entry.items.some(item => item.npc.id === id));
                return group ? {x: group.x, y: group.y} : null;
            },
            openTown(name) {
                const found = townNamed(name);
                openTown(found);
                return !!found;
            },
            state() {
                let tileCount = 0;
                for (const bucket of tileMap.values()) tileCount += bucket.size;
                return {mode, map: shownMap?.id || null, town: town ? town.name : null, zoom: mode === 'town' ? tview.s / tview.fit : worldZoom(),
                    towns: towns.map(entry => entry.name + ' (' + (entry.buildings.length - 1) + ')'), markers: markers.length, pins: placed.length,
                    tiles: tileCount, grid: {...gridOrigin}, buildRunning};
            }
        };
        section.synthLifeMap = api;
        return api;
    }

    window.SynthLifeMap = {create, project, MAP};
}());
