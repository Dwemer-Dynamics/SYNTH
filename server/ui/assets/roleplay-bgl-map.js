/**
 * Background Life interactive Canvas 2D map engine (window.SynthBglMap).
 *
 * Renders one Fallout 4 worldspace (Commonwealth, Far Harbor, Nuka-World, or mod worldspace) with:
 * - Multi-zoom terrain tile layer (when tiles exist under /api/v1/bgl/map-tile/<map>/<name>)
 * - Optional user-supplied map image overlay (/api/v1/edit/bgl/map-image/<map>)
 * - Styled Fallout 4 cell-grid, contour lines, and region-hull shading when no tiles/image exist yet
 * - Crisp Fallout 4 place icons (SynthPlaceIcons), pie-chart NPC pin clustering, dead markers, and player arrow
 * - Zoom hierarchy & drill-down (World -> Region -> Settlement/City -> Interior/Building) with breadcrumb bar
 * - Mouse wheel/pinch zoom, drag pan, keyboard arrow/+/-/0/Escape/Backspace navigation, label collision avoidance
 * - Dashed route-line & destination-ring overlays for travelling NPCs and scheduled trips
 * - Live state filtering (setFilter) and read-only embed mode (readOnly: true) for Home Dashboard
 */
(() => {
    'use strict';

    const CELL = 4096;
    const DEFAULT_CELLS = {x0: -64, y0: -64, x1: 63, y1: 63};
    const PAD_UNITS = 16000;
    const LAND_UNITS = 14000;
    const LAND_PX = 640;
    const ZOOM = {regionNames: 3.0, townMarks: 1.15, townNames: 2.0, placeMarks: 3.4, placeNames: 6.0, regionView: 1.7, townView: 22, max: 90};
    const GROUP_PX = 15;
    const TOWN_UNITS = 10500;
    const PIN = 7;
    const TRIP_RING = 16;
    const TERRAIN = {cell: 4096, px: 256, levels: [32, 16, 8, 4], slack: 1.5, loading: 12};

    const STATE_COLOURS = {
        travel: '#d5a849',
        stay: '#5d91bd',
        own: '#b8bdb5',
        dead: '#c65353',
    };
    const TRIP_COLOUR = '#b48cff';
    const REGION_TINTS = [
        '#5a6d49', '#4f6d6a', '#6d6949', '#5a6178', '#786249', '#617254',
        '#6e5968', '#526b5c', '#746750', '#5b6874', '#6b7548', '#755656',
    ];

    const reducedMotion = () => Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

    const create = (host, options = {}) => {
        const icons = window.SynthPlaceIcons;
        const onSelect = typeof options.onSelect === 'function' ? options.onSelect : () => {};
        const readOnly = options.readOnly === true;
        const map = options.map || {id: 'commonwealth', name: 'Commonwealth', cells: DEFAULT_CELLS, grid: {x0: -96, y0: -96}, levels: TERRAIN.levels, regions: 'regions'};
        const cells = map.cells || DEFAULT_CELLS;
        const gridX = Number.isInteger(map.grid?.x0) ? map.grid.x0 : 0;
        const gridY = Number.isInteger(map.grid?.y0) ? map.grid.y0 : 0;
        const withRegions = map.regions === 'regions';
        const levels = TERRAIN.levels.filter(level => !Array.isArray(map.levels) || !map.levels.length || map.levels.includes(level));
        const maps = Array.isArray(options.maps) ? options.maps.filter(m => m && typeof m.id === 'string') : [];
        const marks = withRegions ? ZOOM : {...ZOOM, placeMarks: 1, placeNames: 1.8};

        // ---- Catalog places
        const places = (Array.isArray(options.places) ? options.places : [])
            .filter(p => p && Number.isInteger(p.id) && typeof p.name === 'string')
            .map(p => {
                const labels = Array.isArray(p.tags) ? p.tags.map(String) : [];
                const tags = labels.map(t => t.toLowerCase());
                return {
                    ...p,
                    labels,
                    tags,
                    region: Number.isInteger(p.region) ? p.region : null,
                    parent: Number.isInteger(p.parent) ? p.parent : null,
                    placed: Number.isFinite(p.x) && Number.isFinite(p.y),
                    kind: icons ? icons.kindOf(tags) : null,
                };
            });
        const byId = new Map(places.map(p => [p.id, p]));
        const hasTag = (p, tag) => p.tags.includes(tag);
        const isRegion = p => p.region === p.id;
        const isSettlement = p => !isRegion(p) && (hasTag(p, 'city') || hasTag(p, 'town') || hasTag(p, 'settlement') || hasTag(p, 'workshop'));
        const kids = new Map();
        for (const p of places) {
            if (p.parent !== null && byId.has(p.parent) && p.parent !== p.id) {
                if (!kids.has(p.parent)) kids.set(p.parent, []);
                kids.get(p.parent).push(p);
            }
        }
        const childrenOf = id => kids.get(id) || [];
        const buildingsOf = settlement => {
            const found = [];
            const stack = [...childrenOf(settlement.id)];
            const visited = new Set([settlement.id]);
            while (stack.length && found.length < 400) {
                const p = stack.pop();
                if (visited.has(p.id) || isRegion(p) || isSettlement(p)) continue;
                visited.add(p.id);
                if (p.name !== settlement.name) found.push(p);
                stack.push(...childrenOf(p.id));
            }
            return found.sort((a, b) => a.name.localeCompare(b.name));
        };
        const regions = places.filter(isRegion).sort((a, b) => a.name.localeCompare(b.name));
        const settlements = places.filter(p => isSettlement(p) && p.placed);
        const settlementOf = p => {
            for (let c = p, n = 0; c && n < 12; c = byId.get(c.parent), n++) {
                if (isSettlement(c)) return c;
            }
            return null;
        };
        const regionOf = p => (p && p.region !== null && byId.has(p.region) ? byId.get(p.region) : null);
        const own = places.filter(p => p.placed && p.own !== false && !isRegion(p));
        for (const r of regions) {
            const members = own.filter(p => p.region === r.id);
            const hub = settlements.filter(t => t.region === r.id)
                .sort((a, b) => (hasTag(b, 'city') - hasTag(a, 'city')) || (childrenOf(b.id).length - childrenOf(a.id).length))[0];
            const centre = hub || (members.length
                ? {x: members.reduce((s, p) => s + p.x, 0) / members.length, y: members.reduce((s, p) => s + p.y, 0) / members.length}
                : null);
            r.label = centre ? {x: centre.x, y: centre.y - 7000} : null;
            r.members = members;
        }
        const shown = p => p.discovered !== false;

        // ---- Terrain tiles + optional user image overlay
        const tiles = new Map(levels.map(level => [level, []]));
        for (const row of Array.isArray(options.terrain) ? options.terrain : []) {
            if (Array.isArray(row) && tiles.has(row[0]) && Number.isInteger(row[1]) && Number.isInteger(row[2]) && typeof row[3] === 'string') {
                tiles.get(row[0]).push({level: row[0], x: row[1], y: row[2], name: row[3], img: null, state: 'idle'});
            }
        }
        const hasTerrain = [...tiles.values()].some(list => list.length > 0);
        const tileIndex = new Map(levels.map(level => [level, new Map(tiles.get(level).map(tile => [tile.x + ',' + tile.y, tile]))]));
        let loadingTiles = 0;

        let userImage = null;
        if (map.image && options.imageUrl) {
            const img = new Image();
            img.decoding = 'async';
            img.onload = () => { userImage = {img, nw: map.image.nw, se: map.image.se}; draw(); };
            img.src = options.imageUrl;
        }

        // ---- World bounds
        const B = (() => {
            if (map.image) {
                return {x0: map.image.nw[0], x1: map.image.se[0], y0: map.image.se[1], y1: map.image.nw[1]};
            }
            if (own.length) {
                const xs = own.map(p => p.x), ys = own.map(p => p.y);
                return {x0: Math.min(...xs) - PAD_UNITS, x1: Math.max(...xs) + PAD_UNITS, y0: Math.min(...ys) - PAD_UNITS, y1: Math.max(...ys) + PAD_UNITS};
            }
            if (map.bounds && Number.isFinite(map.bounds.x0)) {
                return {...map.bounds};
            }
            return {x0: cells.x0 * CELL, x1: (cells.x1 + 1) * CELL, y0: cells.y0 * CELL, y1: (cells.y1 + 1) * CELL};
        })();

        // ---- Procedural region-hull land canvas (built once from catalog places)
        const land = (() => {
            const spanX = Math.max(CELL, B.x1 - B.x0);
            const spanY = Math.max(CELL, B.y1 - B.y0);
            const W = LAND_PX;
            const H = Math.max(1, Math.min(960, Math.round(W * spanY / spanX)));
            const upp = spanX / W;
            const anchors = own;
            if (!anchors.length) return {canvas: null, regionAt: () => null};
            const regionIndex = new Map(regions.map((r, i) => [r.id, i + 1]));
            const idx = new Uint8Array(W * H);
            const cover = new Float32Array(W * H);
            const grid = new Map();
            const key = (i, j) => i + ',' + j;
            for (const a of anchors) {
                const k = key(Math.floor(a.x / LAND_UNITS), Math.floor(a.y / LAND_UNITS));
                if (!grid.has(k)) grid.set(k, []);
                grid.get(k).push(a);
            }
            for (let py = 0; py < H; py++) {
                for (let px = 0; px < W; px++) {
                    const x = B.x0 + (px + 0.5) * upp;
                    const y = B.y1 - (py + 0.5) * upp;
                    const ci = Math.floor(x / LAND_UNITS);
                    const cj = Math.floor(y / LAND_UNITS);
                    let best = null, bestD = Infinity;
                    for (let di = -1; di <= 1; di++) {
                        for (let dj = -1; dj <= 1; dj++) {
                            const bucket = grid.get(key(ci + di, cj + dj));
                            if (!bucket) continue;
                            for (const a of bucket) {
                                const d = (a.x - x) ** 2 + (a.y - y) ** 2;
                                if (d < bestD) { bestD = d; best = a; }
                            }
                        }
                    }
                    if (!best) continue;
                    idx[py * W + px] = regionIndex.get(best.region) || 0;
                    cover[py * W + px] = bestD < LAND_UNITS * LAND_UNITS ? 1 : 0;
                }
            }
            const blur = (src, r) => {
                const tmp = new Float32Array(W * H);
                const out = new Float32Array(W * H);
                const n = r * 2 + 1;
                const at = (row, col) => src[row * W + Math.min(W - 1, Math.max(0, col))];
                for (let y = 0; y < H; y++) {
                    let s = 0;
                    for (let x = -r; x <= r; x++) s += at(y, x);
                    for (let x = 0; x < W; x++) {
                        tmp[y * W + x] = s / n;
                        s += at(y, x + r + 1) - at(y, x - r);
                    }
                }
                const atT = (row, col) => tmp[Math.min(H - 1, Math.max(0, row)) * W + col];
                for (let x = 0; x < W; x++) {
                    let s = 0;
                    for (let y = -r; y <= r; y++) s += atT(y, x);
                    for (let y = 0; y < H; y++) {
                        out[y * W + x] = s / n;
                        s += atT(y + r + 1, x) - atT(y - r, x);
                    }
                }
                return out;
            };
            const soft = blur(blur(cover, 8), 8);
            const canvas = document.createElement('canvas');
            canvas.width = W;
            canvas.height = H;
            const g = canvas.getContext('2d');
            const image = g.createImageData(W, H);
            const rgb = hex => [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16));
            const tints = [[72, 82, 56], ...regions.map((r, i) => rgb(REGION_TINTS[i % REGION_TINTS.length]))];
            for (let i = 0; i < W * H; i++) {
                const a = Math.min(1, Math.max(0, (soft[i] - 0.40) / 0.14));
                if (!a) { idx[i] = 0; continue; }
                const h = idx[i];
                const t = tints[h] || tints[0];
                const x = i % W;
                const isCoast = soft[i] < 0.56;
                const isBorder = (x + 1 < W && idx[i + 1] && idx[i + 1] !== h) || (i + W < W * H && idx[i + W] && idx[i + W] !== h);
                const colour = isBorder
                    ? [20, 24, 18]
                    : isCoast
                        ? [110, 122, 46]
                        : [26, 31, 25].map((b, k) => b * 0.72 + t[k] * 0.28);
                image.data.set([colour[0], colour[1], colour[2], Math.round(255 * a)], i * 4);
            }
            g.putImageData(image, 0, 0);
            return {
                canvas,
                regionAt(x, y) {
                    const px = Math.floor((x - B.x0) / upp);
                    const py = Math.floor((B.y1 - y) / upp);
                    if (px < 0 || py < 0 || px >= W || py >= H) return null;
                    const r = idx[py * W + px];
                    return r ? regions[r - 1] : null;
                },
            };
        })();

        // ---- DOM setup
        host.replaceChildren();
        const canvas = document.createElement('canvas');
        canvas.className = 'bgl-map-canvas';
        canvas.tabIndex = 0;
        canvas.setAttribute('role', 'application');
        canvas.setAttribute('aria-roledescription', 'map');
        const crumbs = document.createElement('nav');
        crumbs.className = 'bgl-map-crumbs';
        crumbs.setAttribute('aria-label', 'Map location');
        const zoomControls = document.createElement('div');
        zoomControls.className = 'bgl-map-zoom';
        zoomControls.innerHTML = '<button type="button" data-zoom="in" title="Zoom in" aria-label="Zoom in">+</button>'
            + '<button type="button" data-zoom="out" title="Zoom out" aria-label="Zoom out">−</button>'
            + '<button type="button" data-zoom="fit" title="Whole map" aria-label="Show the whole map">⤢</button>';
        const legend = document.createElement('div');
        legend.className = 'bgl-map-legend';
        const BASE_LEGEND = '<span><span class="bgl-dot bgl-travel"></span>Travelling</span>'
            + '<span><span class="bgl-dot bgl-stay"></span>Kept by Background Life</span>'
            + '<span><span class="bgl-dot bgl-own"></span>Own routine</span>';
        legend.innerHTML = BASE_LEGEND;
        const hint = document.createElement('p');
        hint.className = 'bgl-map-hint';
        const tip = document.createElement('div');
        tip.className = 'bgl-map-tip';
        tip.hidden = true;
        host.append(canvas, crumbs, zoomControls, legend, hint, tip);
        const ctx = canvas.getContext('2d');

        // ---- View state
        let width = 0, height = 0, ratio = 1, fitScale = 1;
        let view = null;
        let townId = null;
        let openedRegion = null, openedTown = null;
        let npcs = [], trips = [], player = null, filter = 'all', selected = null, frame = 0;
        let ringed = new Set();
        const hits = [];
        let destroyed = false;

        const activeView = () => view;
        const zoomLevel = () => (view && fitScale ? view.s / fitScale : 1);
        const toScreen = (x, y) => [width / 2 + (x - view.x) * view.s, height / 2 - (y - view.y) * view.s];
        const toWorld = (sx, sy) => [view.x + (sx - width / 2) / view.s, view.y - (sy - height / 2) / view.s];
        const clampScale = s => Math.max(fitScale * 0.75, Math.min(fitScale * ZOOM.max, s));
        const fitAll = () => ({x: (B.x0 + B.x1) / 2, y: (B.y0 + B.y1) / 2, s: fitScale});
        const fitPoints = (points, pad, minSpan) => {
            const xs = points.map(p => p.x), ys = points.map(p => p.y);
            const span = Math.max(Math.max(...xs) - Math.min(...xs), Math.max(...ys) - Math.min(...ys), minSpan) * pad;
            return {x: (Math.min(...xs) + Math.max(...xs)) / 2, y: (Math.min(...ys) + Math.max(...ys)) / 2, s: clampScale(Math.min(width, height) / span)};
        };

        const layouts = new Map();
        const layoutOf = settlement => {
            if (layouts.has(settlement.id)) return layouts.get(settlement.id);
            const buildings = buildingsOf(settlement);
            const placed = buildings.filter(b => b.own !== false && b.placed);
            const median = values => { const v = [...values].sort((a, b) => a - b); return v.length ? v[Math.floor(v.length / 2)] : 0; };
            const centre = placed.length ? {x: median(placed.map(b => b.x)), y: median(placed.map(b => b.y))} : {x: settlement.x, y: settlement.y};
            const spots = new Map();
            for (const b of placed) if (Math.hypot(b.x - centre.x, b.y - centre.y) < TOWN_UNITS) spots.set(b.id, {x: b.x, y: b.y});
            const layout = {buildings, spots, centre};
            layouts.set(settlement.id, layout);
            return layout;
        };

        const measure = () => {
            const rect = host.getBoundingClientRect();
            ratio = window.devicePixelRatio || 1;
            width = Math.max(1, rect.width);
            height = Math.max(1, rect.height);
            canvas.width = Math.round(width * ratio);
            canvas.height = Math.round(height * ratio);
            const previousFit = fitScale;
            fitScale = Math.min(width / Math.max(1, B.x1 - B.x0), height / Math.max(1, B.y1 - B.y0)) * 0.94;
            if (view === null) view = fitAll();
            else view.s *= fitScale / previousFit;
        };

        let animation = 0;
        const animateTo = (target, after) => {
            cancelAnimationFrame(animation);
            const from = {...view};
            const started = performance.now();
            const duration = reducedMotion() ? 0 : 480;
            const step = now => {
                if (destroyed) return;
                const k = duration ? Math.min(1, (now - started) / duration) : 1;
                const e = k < 0.5 ? 4 * k * k * k : 1 - (-2 * k + 2) ** 3 / 2;
                view = {
                    x: from.x + (target.x - from.x) * e,
                    y: from.y + (target.y - from.y) * e,
                    s: Math.exp(Math.log(from.s) + (Math.log(target.s) - Math.log(from.s)) * e),
                };
                followCamera();
                draw();
                if (k < 1) animation = requestAnimationFrame(step);
                else if (after) after();
            };
            animation = requestAnimationFrame(step);
        };

        const followCamera = () => {
            townId = null;
            if (zoomLevel() >= ZOOM.townView) {
                const opened = openedTown !== null ? byId.get(openedTown) : null;
                if (opened && Math.hypot(layoutOf(opened).centre.x - view.x, layoutOf(opened).centre.y - view.y) < TOWN_UNITS) {
                    townId = opened.id;
                } else {
                    let best = null, bestD = Infinity;
                    for (const t of settlements) {
                        const c = layoutOf(t).centre;
                        const d = Math.hypot(c.x - view.x, c.y - view.y);
                        if (d < bestD && shown(t)) { bestD = d; best = t; }
                    }
                    if (best && bestD < Math.min(width, height) / view.s * 0.7) townId = best.id;
                }
            }
            renderCrumbs();
        };

        const currentRegion = () => {
            if (townId !== null) return regionOf(byId.get(townId));
            if (openedRegion !== null && zoomLevel() > 1.1) {
                const r = byId.get(openedRegion);
                const m = r?.members || [];
                if (m.length && view.x >= Math.min(...m.map(p => p.x)) && view.x <= Math.max(...m.map(p => p.x))
                    && view.y >= Math.min(...m.map(p => p.y)) && view.y <= Math.max(...m.map(p => p.y))) return r;
            }
            return zoomLevel() < ZOOM.regionView ? null : land.regionAt(view.x, view.y);
        };

        // ---- Drawing helpers
        const font = (px, weight = 500) => `${weight} ${px}px system-ui, "Segoe UI", Arial, sans-serif`;
        const label = (text, x, y, o = {}) => {
            ctx.font = o.font || font(12);
            ctx.textAlign = o.align || 'left';
            ctx.textBaseline = 'middle';
            ctx.lineWidth = 3.5;
            ctx.strokeStyle = 'rgba(10, 12, 11, 0.94)';
            ctx.strokeText(text, x, y);
            ctx.fillStyle = o.colour || '#f0ece2';
            ctx.fillText(text, x, y);
        };
        const taken = [];
        const collides = box => taken.some(t => box[0] < t[2] && box[2] > t[0] && box[1] < t[3] && box[3] > t[1]);
        const placeLabel = (text, x, y, o = {}) => {
            ctx.font = o.font || font(12);
            const w = ctx.measureText(text).width;
            const left = o.align === 'center' ? x - w / 2 : x;
            const box = [left - 2, y - 8, left + w + 2, y + 8];
            if (collides(box)) return false;
            label(text, x, y, o);
            taken.push(box);
            return true;
        };

        let settlementBuildings = null;
        const isTownBuilding = id => {
            if (settlementBuildings === null) {
                settlementBuildings = new Set();
                for (const t of settlements) {
                    for (const b of layoutOf(t).spots.keys()) settlementBuildings.add(b);
                }
            }
            return settlementBuildings.has(id);
        };

        const visibleNpcs = () => npcs.filter(n => filter === 'all' || n.state === filter);
        const spotOf = npc => {
            const place = npc.locationId !== null ? byId.get(npc.locationId) : null;
            if (place && townId !== null && place.id !== townId) {
                const t = settlementOf(place);
                if (t && t.id === townId) {
                    const spot = layoutOf(t).spots.get(place.id);
                    if (spot) return spot;
                }
            }
            return {x: npc.x, y: npc.y};
        };

        const terrainLevel = () => {
            const perDevicePixel = 1 / (view.s * ratio);
            return levels.find(level => level * TERRAIN.cell / TERRAIN.px <= perDevicePixel * TERRAIN.slack) || levels[levels.length - 1];
        };
        const loadTile = tile => {
            if (tile.state !== 'idle' || loadingTiles >= TERRAIN.loading || !options.tileUrl) return;
            tile.state = 'loading';
            loadingTiles++;
            tile.img = new Image();
            tile.img.decoding = 'async';
            tile.img.onload = () => { tile.state = 'ready'; loadingTiles--; if (!destroyed) draw(); };
            tile.img.onerror = () => { tile.state = 'failed'; loadingTiles--; if (!destroyed) draw(); };
            tile.img.src = options.tileUrl(tile.name);
        };
        const tilesInView = level => {
            const [wx0, wy1] = toWorld(0, 0);
            const [wx1, wy0] = toWorld(width, height);
            const list = [];
            const index = tileIndex.get(level);
            if (!index || !index.size) return list;
            const snapX = cell => Math.floor((cell - gridX) / level) * level + gridX;
            const snapY = cell => Math.floor((cell - gridY) / level) * level + gridY;
            const startX = snapX(wx0 / TERRAIN.cell);
            const startY = snapY(wy0 / TERRAIN.cell);
            for (let x = startX; x * TERRAIN.cell <= wx1; x += level) {
                for (let y = startY; y * TERRAIN.cell <= wy1; y += level) {
                    if (x + level <= cells.x0 || y + level <= cells.y0 || x > cells.x1 || y > cells.y1) continue;
                    const tile = index.get(x + ',' + y);
                    if (tile) list.push(tile);
                }
            }
            return list;
        };
        const drawTiles = (level, list) => {
            const size = level * TERRAIN.cell;
            ctx.save();
            ctx.imageSmoothingEnabled = true;
            ctx.imageSmoothingQuality = 'high';
            for (const tile of list) {
                if (tile.state !== 'ready' || !tile.img) continue;
                const [x0, y0] = toScreen(tile.x * TERRAIN.cell, tile.y * TERRAIN.cell + size);
                const [x1, y1] = toScreen(tile.x * TERRAIN.cell + size, tile.y * TERRAIN.cell);
                const left = Math.floor(x0);
                const top = Math.floor(y0);
                ctx.drawImage(tile.img, left, top, Math.ceil(x1) - left + 1, Math.ceil(y1) - top + 1);
            }
            ctx.restore();
        };

        const drawGrid = () => {
            const [wx0, wy1] = toWorld(0, 0);
            const [wx1, wy0] = toWorld(width, height);
            const viewW = Math.max(CELL, wx1 - wx0);
            const step = CELL * Math.max(1, 2 ** Math.round(Math.log2(Math.max(1, viewW / CELL / 18))));
            ctx.save();
            ctx.strokeStyle = 'rgba(182, 193, 33, 0.08)';
            ctx.lineWidth = 1;
            ctx.beginPath();
            for (let x = Math.floor(wx0 / step) * step; x <= wx1; x += step) {
                const [sx] = toScreen(x, 0);
                ctx.moveTo(sx, 0);
                ctx.lineTo(sx, height);
            }
            for (let y = Math.floor(wy0 / step) * step; y <= wy1; y += step) {
                const [, sy] = toScreen(0, y);
                ctx.moveTo(0, sy);
                ctx.lineTo(width, sy);
            }
            ctx.stroke();
            ctx.restore();
        };

        const drawNpcRoutes = items => {
            ctx.save();
            ctx.strokeStyle = STATE_COLOURS.travel;
            ctx.globalAlpha = 0.85;
            ctx.lineWidth = 2;
            ctx.setLineDash([6, 4]);
            for (const n of items) {
                if (Array.isArray(n.route) && n.route.length >= 2) {
                    let nearest = 0;
                    let bestD = Infinity;
                    for (let i = 0; i < n.route.length; i++) {
                        const d = Math.hypot(n.route[i][0] - n.x, n.route[i][1] - n.y);
                        if (d < bestD) { bestD = d; nearest = i; }
                    }
                    const rest = n.route.slice(nearest + 1);
                    if (rest.length) {
                        ctx.beginPath();
                        ctx.moveTo(...toScreen(n.x, n.y));
                        for (const [rx, ry] of rest) ctx.lineTo(...toScreen(rx, ry));
                        ctx.stroke();
                    }
                } else if (n.tripTo && Number.isFinite(n.tripTo.x) && Number.isFinite(n.tripTo.y)) {
                    ctx.beginPath();
                    ctx.moveTo(...toScreen(n.x, n.y));
                    ctx.lineTo(...toScreen(n.tripTo.x, n.tripTo.y));
                    ctx.stroke();
                }
            }
            ctx.restore();
        };

        const drawTripLines = () => {
            ctx.save();
            ctx.strokeStyle = TRIP_COLOUR;
            for (const t of trips) {
                if (!t.to || !Number.isFinite(t.to.x) || !Number.isFinite(t.to.y)) continue;
                const chosen = Boolean(selected && selected.kind === 'trip' && selected.id === t.id);
                let path = Array.isArray(t.route) && t.route.length >= 2
                    ? t.route
                    : t.from && Number.isFinite(t.from.x) && Number.isFinite(t.from.y)
                        ? [[t.from.x, t.from.y], [t.to.x, t.to.y]]
                        : null;
                if (path && t.phase !== 'activity') {
                    if (t.phase === 'travel' && t.at && Number.isFinite(t.at.x) && Number.isFinite(t.at.y)) {
                        let nearest = 0;
                        let bestD = Infinity;
                        for (let i = 0; i < path.length; i++) {
                            const d = Math.hypot(path[i][0] - t.at.x, path[i][1] - t.at.y);
                            if (d < bestD) { bestD = d; nearest = i; }
                        }
                        path = [[t.at.x, t.at.y], ...path.slice(nearest + 1)];
                    }
                    ctx.globalAlpha = t.phase === 'upcoming' ? 0.55 : 0.92;
                    ctx.lineWidth = chosen ? 3.5 : 2;
                    ctx.setLineDash(t.phase === 'upcoming' ? [2, 5] : [6, 4]);
                    ctx.beginPath();
                    path.forEach(([px, py], i) => {
                        const [sx, sy] = toScreen(px, py);
                        if (i) ctx.lineTo(sx, sy); else ctx.moveTo(sx, sy);
                    });
                    ctx.stroke();
                }
            }
            ctx.restore();
        };

        const drawTripRings = () => {
            const targets = [];
            ctx.save();
            ctx.strokeStyle = TRIP_COLOUR;
            ctx.fillStyle = TRIP_COLOUR;
            for (const t of trips) {
                if (!t.to || !Number.isFinite(t.to.x) || !Number.isFinite(t.to.y)) continue;
                const chosen = Boolean(selected && selected.kind === 'trip' && selected.id === t.id);
                const [sx, sy] = toScreen(t.to.x, t.to.y);
                const r = TRIP_RING;
                ctx.beginPath();
                ctx.arc(sx, sy, r, 0, Math.PI * 2);
                if (t.phase === 'activity') {
                    ctx.globalAlpha = 0.28;
                    ctx.fill();
                    ctx.globalAlpha = 1;
                }
                ctx.lineWidth = chosen ? 3.5 : 2.2;
                ctx.stroke();
                if (chosen) {
                    ctx.beginPath();
                    ctx.arc(sx, sy, r + 5, 0, Math.PI * 2);
                    ctx.strokeStyle = '#fff';
                    ctx.lineWidth = 2;
                    ctx.stroke();
                    ctx.strokeStyle = TRIP_COLOUR;
                }
                targets.push({kind: 'trip', trip: t, x: sx, y: sy, r: r + 5, inner: r - 3});
            }
            ctx.restore();
            return targets;
        };

        const drawPins = (items, withNames = true) => {
            const groups = [];
            for (const item of items) {
                const group = groups.find(g => Math.hypot(g.x - item.x, g.y - item.y) < GROUP_PX);
                if (group) group.npcs.push(item.npc);
                else groups.push({x: item.x, y: item.y, npcs: [item.npc]});
            }
            for (const g of groups) {
                const r = g.npcs.length > 1 ? PIN + 2.5 : PIN;
                ctx.beginPath();
                ctx.arc(g.x, g.y, r + 3, 0, Math.PI * 2);
                ctx.fillStyle = 'rgba(10, 12, 11, 0.88)';
                ctx.fill();
                g.npcs.forEach((n, i) => {
                    const a0 = -Math.PI / 2 + (i / g.npcs.length) * Math.PI * 2;
                    ctx.beginPath();
                    ctx.moveTo(g.x, g.y);
                    ctx.arc(g.x, g.y, r, a0, a0 + (Math.PI * 2) / g.npcs.length);
                    ctx.closePath();
                    ctx.fillStyle = n.dead ? STATE_COLOURS.dead : (STATE_COLOURS[n.state] || STATE_COLOURS.own);
                    ctx.fill();
                });
                if (g.npcs.length === 1 && g.npcs[0].dead) {
                    ctx.save();
                    ctx.strokeStyle = '#ffffff';
                    ctx.lineWidth = 1.6;
                    ctx.beginPath();
                    ctx.moveTo(g.x - 3, g.y - 3); ctx.lineTo(g.x + 3, g.y + 3);
                    ctx.moveTo(g.x + 3, g.y - 3); ctx.lineTo(g.x - 3, g.y + 3);
                    ctx.stroke();
                    ctx.restore();
                }
                if (selected && ((selected.kind === 'npc' && g.npcs.some(n => n.id === selected.id))
                    || (selected.kind === 'group' && g.npcs.some(n => selected.ids.includes(n.id))))) {
                    ctx.beginPath();
                    ctx.arc(g.x, g.y, r + 6, 0, Math.PI * 2);
                    ctx.strokeStyle = '#ffffff';
                    ctx.lineWidth = 2;
                    ctx.stroke();
                }
                if (!withNames) continue;
                const text = g.npcs.length > 2 ? `${g.npcs[0].name} +${g.npcs.length - 1}` : g.npcs.map(n => n.name).join(', ');
                taken.push([g.x - r - 3, g.y - r - 3, g.x + r + 3, g.y + r + 3]);
                if (!placeLabel(text, g.x + r + 6, g.y, {font: font(12, 600), colour: '#ffffff'})) {
                    ctx.font = font(12, 600);
                    placeLabel(text, g.x - r - 6 - ctx.measureText(text).width, g.y, {font: font(12, 600), colour: '#ffffff'});
                }
                hits.push({kind: 'npcs', npcs: g.npcs, x: g.x, y: g.y, r: r + 7});
            }
        };

        const drawTown = town => {
            const layout = layoutOf(town);
            const c = layout.centre;
            const [cx, cy] = toScreen(c.x, c.y);
            let radius = 1800;
            for (const s of layout.spots.values()) radius = Math.max(radius, Math.hypot(s.x - c.x, s.y - c.y) + 700);
            ctx.beginPath();
            ctx.arc(cx, cy, radius * view.s, 0, Math.PI * 2);
            ctx.fillStyle = hasTerrain || userImage ? 'rgba(14, 17, 15, 0.30)' : 'rgba(28, 34, 26, 0.84)';
            ctx.fill();
            ctx.strokeStyle = 'rgba(207, 218, 82, 0.45)';
            ctx.lineWidth = 1.5;
            ctx.stroke();
            placeLabel(town.name, cx, cy - radius * view.s - 12, {font: font(15, 700), align: 'center', colour: '#cfda52'});
            const drawn = [];
            for (const b of layout.buildings) {
                const spot = layout.spots.get(b.id);
                if (!spot || !shown(b)) continue;
                const [sx, sy] = toScreen(spot.x, spot.y);
                const isSelected = Boolean(selected && selected.kind === 'place' && selected.id === b.id);
                if (icons) icons.drawIcon(ctx, sx, sy, 10, b.kind, isSelected);
                taken.push([sx - 11, sy - 11, sx + 11, sy + 11]);
                drawn.push({b, sx, sy, isSelected});
                hits.push({kind: 'building', place: b, x: sx, y: sy, r: 12});
            }
            drawn.sort((a, b) => Number(b.isSelected) - Number(a.isSelected));
            for (const {b, sx, sy, isSelected} of drawn) {
                placeLabel(b.name, sx, sy + (ringed.has(b.id) ? TRIP_RING + 12 : 19), {
                    font: font(11, isSelected ? 700 : 500),
                    align: 'center',
                    colour: isSelected ? '#ffffff' : '#e8e4da',
                });
            }
        };

        const drawWorld = () => {
            ctx.fillStyle = '#121512';
            ctx.fillRect(0, 0, width, height);

            // 1. Background layer: terrain tiles (coarse 32 -> 16 -> 8 -> 4) -> user map image -> procedural land hull + Fallout cell grid
            let drewTerrain = false;
            if (hasTerrain) {
                const wanted = terrainLevel();
                const coarsestAvailable = levels.find(level => (tiles.get(level) || []).length > 0);
                for (const level of levels) {
                    if (level < wanted) break;
                    const list = tilesInView(level);
                    if (!list.length) continue;
                    if (level === wanted || level === coarsestAvailable || level > wanted) {
                        for (const tile of list) if (tile.state === 'idle') loadTile(tile);
                    }
                    if (list.some(t => t.state === 'ready')) {
                        drawTiles(level, list);
                        drewTerrain = true;
                    }
                }
            }
            if (!drewTerrain && userImage) {
                const [x0, y0] = toScreen(userImage.nw[0], userImage.nw[1]);
                const [x1, y1] = toScreen(userImage.se[0], userImage.se[1]);
                ctx.drawImage(userImage.img, x0, y0, x1 - x0, y1 - y0);
            } else if (!drewTerrain) {
                drawGrid();
                if (land.canvas) {
                    const [x0, y0] = toScreen(B.x0, B.y1);
                    const [x1, y1] = toScreen(B.x1, B.y0);
                    ctx.drawImage(land.canvas, x0, y0, x1 - x0, y1 - y0);
                }
            } else if (land.canvas && withRegions) {
                const [x0, y0] = toScreen(B.x0, B.y1);
                const [x1, y1] = toScreen(B.x1, B.y0);
                ctx.save();
                ctx.globalAlpha = 0.16;
                ctx.drawImage(land.canvas, x0, y0, x1 - x0, y1 - y0);
                ctx.restore();
            }

            const z = zoomLevel();
            const activeNpcs = visibleNpcs().filter(n => Number.isFinite(n.x) && Number.isFinite(n.y));
            drawNpcRoutes(activeNpcs);
            drawTripLines();

            // 2. NPC pins (pass 1: claim labels & click targets)
            const screenNpcs = activeNpcs.map(npc => {
                const pt = spotOf(npc);
                const [sx, sy] = toScreen(pt.x, pt.y);
                return {npc, x: sx, y: sy};
            });
            drawPins(screenNpcs, true);

            // 3. Places (settlements, POIs, or town building drill-down)
            if (townId !== null && byId.has(townId)) {
                drawTown(byId.get(townId));
            } else {
                const drawnPlaces = [];
                for (const p of own) {
                    if (!shown(p)) continue;
                    if (isTownBuilding(p.id) && z < ZOOM.townView) continue;
                    const isTown = isSettlement(p);
                    if (!isTown && z < marks.placeMarks && !(selected && selected.kind === 'place' && selected.id === p.id)) continue;
                    const [sx, sy] = toScreen(p.x, p.y);
                    if (sx < -30 || sy < -30 || sx > width + 30 || sy > height + 30) continue;
                    const isSelected = Boolean(selected && selected.kind === 'place' && selected.id === p.id);
                    const r = isTown ? (hasTag(p, 'city') ? 10 : 8.5) : 6.5;
                    if (icons) icons.drawIcon(ctx, sx, sy, r, p.kind, isSelected);
                    taken.push([sx - r - 2, sy - r - 2, sx + r + 2, sy + r + 2]);
                    drawnPlaces.push({p, sx, sy, r, isTown, isSelected});
                    hits.push({kind: isTown ? 'town' : 'place', place: p, x: sx, y: sy, r: r + 4});
                }
                drawnPlaces.sort((a, b) => (Number(b.isSelected) - Number(a.isSelected)) || (Number(b.isTown) - Number(a.isTown)));
                for (const {p, sx, sy, r, isTown, isSelected} of drawnPlaces) {
                    const showName = isSelected || (isTown ? z >= marks.townNames : z >= marks.placeNames);
                    if (!showName) continue;
                    placeLabel(p.name, sx, sy + (ringed.has(p.id) ? TRIP_RING + 12 : r + 11), {
                        font: font(isTown ? 12 : 11, isSelected || isTown ? 600 : 500),
                        align: 'center',
                        colour: isSelected ? '#ffffff' : (isTown ? '#f2eed8' : '#ccc9be'),
                    });
                }
                if (withRegions && z < marks.regionNames) {
                    for (const r of regions) {
                        if (!r.label || !shown(r)) continue;
                        const [sx, sy] = toScreen(r.label.x, r.label.y);
                        placeLabel(r.name.toUpperCase(), sx, sy, {font: font(11, 700), align: 'center', colour: 'rgba(207, 218, 82, 0.72)'});
                    }
                }
            }

            // 4. Trip rings on top of places, then NPC pins repainted over icons, then player arrow
            const tripTargets = drawTripRings();
            for (const target of tripTargets) hits.push(target);
            drawPins(screenNpcs, false);

            if (player && Number.isFinite(player.x) && Number.isFinite(player.y)) {
                const [px, py] = toScreen(player.x, player.y);
                if (icons) icons.drawPlayer(ctx, px, py, 8.5);
                placeLabel('You', px + 11, py, {font: font(11, 700), colour: '#cfda52'});
            }

            // 5. Scale bar (1 Fallout unit ≈ 1.43 cm)
            if (places.length) {
                const targetPx = 96;
                const rawUnits = targetPx / view.s;
                const rawMetres = rawUnits * 0.0142875;
                const pow = 10 ** Math.floor(Math.log10(Math.max(1, rawMetres)));
                const niceM = [1, 2, 5, 10].find(m => m * pow >= rawMetres) * pow;
                const px = (niceM / 0.0142875) * view.s;
                ctx.fillStyle = 'rgba(232, 228, 218, 0.78)';
                ctx.fillRect(width - 20 - px, height - 38, px, 2);
                label(`≈ ${niceM >= 1000 ? (niceM / 1000).toFixed(niceM % 1000 ? 1 : 0) + ' km' : niceM + ' m'}`,
                    width - 20 - px / 2, height - 48, {font: font(10), align: 'center', colour: '#aaa69e'});
            } else {
                label('No places yet.', width / 2, height / 2 - 9, {align: 'center', colour: '#aaa69e'});
                label('The map fills as you explore.', width / 2, height / 2 + 9, {align: 'center', colour: '#aaa69e'});
            }
        };

        const draw = () => {
            if (destroyed) return;
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => {
                if (destroyed || !view) return;
                hits.length = 0;
                taken.length = 0;
                ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
                drawWorld();
                hint.textContent = townId !== null
                    ? 'Click a building to see who is there. Esc steps out.'
                    : 'Scroll or pinch to zoom, drag to pan. Click a place or NPC.';
            });
        };

        // ---- Breadcrumbs
        const renderCrumbs = () => {
            const parts = [{text: map.name || 'Commonwealth', go: () => goWorld(), root: true}];
            const r = currentRegion();
            if (r) parts.push({text: r.name, go: () => openPlace(r.id)});
            const t = townId !== null ? byId.get(townId) : null;
            if (t) parts.push({text: t.name, go: () => openPlace(t.id)});
            crumbs.replaceChildren();
            parts.forEach((part, i) => {
                if (i) {
                    const sep = document.createElement('span');
                    sep.className = 'bgl-map-sep';
                    sep.textContent = '›';
                    sep.setAttribute('aria-hidden', 'true');
                    crumbs.append(sep);
                }
                if (part.root && parts.length === 1 && maps.length > 1 && options.onMap) {
                    const select = document.createElement('select');
                    select.className = 'bgl-map-switch';
                    select.setAttribute('aria-label', 'Map');
                    for (const m of maps) {
                        const opt = document.createElement('option');
                        opt.value = m.id;
                        opt.textContent = m.name;
                        opt.selected = m.id === map.id;
                        select.append(opt);
                    }
                    select.addEventListener('change', () => options.onMap(select.value));
                    crumbs.append(select);
                    return;
                }
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = part.text;
                if (i === parts.length - 1) btn.setAttribute('aria-current', 'location');
                else btn.addEventListener('click', part.go);
                crumbs.append(btn);
            });
            canvas.setAttribute('aria-label',
                `Map of ${parts.map(p => p.text).join(', ')}. Arrow keys pan, plus and minus zoom, 0 resets, Escape steps out.`);
        };

        // ---- Navigation
        const goWorld = () => { openedRegion = null; openedTown = null; animateTo(fitAll()); };
        const townTarget = settlement => {
            openedTown = settlement.id;
            const layout = layoutOf(settlement);
            const spots = [...layout.spots.values()];
            const span = spots.length ? Math.max(...spots.map(s => Math.hypot(s.x - layout.centre.x, s.y - layout.centre.y))) * 2 + 2000 : 7000;
            return {
                x: layout.centre.x,
                y: layout.centre.y,
                s: clampScale(Math.max(fitScale * (ZOOM.townView + 4), Math.min(width, height) / Math.max(span, 3000))),
            };
        };
        const openPlace = (id, quiet = false) => {
            const place = byId.get(id);
            if (!place) return;
            selected = {kind: 'place', id};
            if (!quiet) onSelect({kind: 'place', id, place});
            if (isRegion(place)) {
                openedRegion = place.id;
                openedTown = null;
                if (place.members.length) animateTo(fitPoints(place.members, 1.15, 24000));
                return;
            }
            if (isSettlement(place) && place.placed && buildingsOf(place).length > 0) {
                animateTo(townTarget(place));
                return;
            }
            const t = settlementOf(place);
            if (t && t.id !== place.id && t.placed) {
                const target = townTarget(t);
                const spot = layoutOf(t).spots.get(place.id);
                animateTo(spot ? {...target, x: spot.x, y: spot.y} : target);
                return;
            }
            if (place.placed) animateTo({x: place.x, y: place.y, s: clampScale(Math.max(view.s, fitScale * 8))});
        };
        const focusNpc = (id, quiet = false) => {
            const npc = npcs.find(n => n.id === id);
            if (!npc) return;
            selected = {kind: 'npc', id};
            if (!quiet) onSelect({kind: 'npc', id});
            const place = npc.locationId !== null ? byId.get(npc.locationId) : null;
            const t = place ? settlementOf(place) : null;
            if (place && t && t.id !== place.id && t.placed && shown(place)) {
                const target = townTarget(t);
                const spot = layoutOf(t).spots.get(place.id);
                animateTo(spot ? {...target, x: spot.x, y: spot.y} : target);
                return;
            }
            if (!Number.isFinite(npc.x) || !Number.isFinite(npc.y)) { draw(); return; }
            animateTo({x: npc.x, y: npc.y, s: clampScale(Math.max(view.s, fitScale * 7))});
        };
        const focusTrip = (id, quiet = false) => {
            const trip = trips.find(t => t.id === id);
            if (!trip) return;
            selected = {kind: 'trip', id};
            if (!quiet) onSelect({kind: 'trip', id});
            if (!trip.to || !Number.isFinite(trip.to.x) || !Number.isFinite(trip.to.y)) { draw(); return; }
            animateTo({x: trip.to.x, y: trip.to.y, s: clampScale(Math.max(view.s, fitScale * 4))});
        };
        const stepOut = () => {
            const back = crumbs.querySelectorAll('button:not([aria-current])');
            if (back.length) back[back.length - 1].click();
        };

        // ---- Pointer & keyboard input
        const pointers = new Map();
        let dragFrom = null, moved = false, pinch = 0;
        const zoomAt = (factor, sx, sy) => {
            cancelAnimationFrame(animation);
            const v = activeView();
            const wx = v.x + (sx - width / 2) / v.s;
            const wy = v.y - (sy - height / 2) / v.s;
            const next = clampScale(v.s * factor);
            v.x = wx - (sx - width / 2) / next;
            v.y = wy + (sy - height / 2) / next;
            v.s = next;
            followCamera();
            draw();
        };
        const local = event => {
            const rect = canvas.getBoundingClientRect();
            return [event.clientX - rect.left, event.clientY - rect.top];
        };
        const hitAt = (x, y) => {
            for (let i = hits.length - 1; i >= 0; i--) {
                const d = Math.hypot(hits[i].x - x, hits[i].y - y);
                if (d <= hits[i].r && d >= (hits[i].inner || 0)) return hits[i];
            }
            return null;
        };
        const hover = (x, y) => {
            const hit = hitAt(x, y);
            canvas.style.cursor = hit ? 'pointer' : '';
            let text = '';
            if (hit && hit.kind === 'npcs') text = hit.npcs.map(n => `${n.name}: ${n.doing}`).join(' · ');
            else if (hit && hit.kind === 'trip') text = `${hit.trip.name}: ${hit.trip.label}`;
            else if (hit) text = hit.place.name;
            else if (zoomLevel() < ZOOM.regionView) {
                const r = land.regionAt(...toWorld(x, y));
                if (r && shown(r)) text = r.name;
            }
            tip.hidden = text === '';
            if (text) {
                tip.textContent = text;
                tip.style.left = `${Math.min(width - 12, Math.max(12, x))}px`;
                tip.style.top = `${Math.max(24, y)}px`;
            }
        };
        const click = (x, y) => {
            const hit = hitAt(x, y);
            if (hit && hit.kind === 'npcs') {
                if (hit.npcs.length === 1) focusNpc(hit.npcs[0].id);
                else {
                    selected = {kind: 'group', ids: hit.npcs.map(n => n.id)};
                    onSelect(selected);
                    draw();
                }
                return;
            }
            if (hit && hit.kind === 'trip') {
                selected = {kind: 'trip', id: hit.trip.id};
                onSelect(selected);
                draw();
                return;
            }
            if (hit) {
                openPlace(hit.place.id);
                return;
            }
            if (zoomLevel() < ZOOM.regionView) {
                const r = land.regionAt(...toWorld(x, y));
                if (r && shown(r)) openPlace(r.id);
            }
        };

        canvas.addEventListener('wheel', event => {
            event.preventDefault();
            zoomAt(event.deltaY < 0 ? 1.2 : 1 / 1.2, ...local(event));
        }, {passive: false});
        canvas.addEventListener('pointerdown', event => {
            canvas.setPointerCapture(event.pointerId);
            pointers.set(event.pointerId, {x: event.clientX, y: event.clientY});
            cancelAnimationFrame(animation);
            moved = false;
            dragFrom = {x: event.clientX, y: event.clientY};
            if (pointers.size === 2) {
                const [a, b] = [...pointers.values()];
                pinch = Math.hypot(a.x - b.x, a.y - b.y);
            }
        });
        canvas.addEventListener('pointermove', event => {
            if (!pointers.has(event.pointerId)) { hover(...local(event)); return; }
            const previous = pointers.get(event.pointerId);
            pointers.set(event.pointerId, {x: event.clientX, y: event.clientY});
            if (pointers.size === 2 && pinch) {
                const [a, b] = [...pointers.values()];
                const d = Math.hypot(a.x - b.x, a.y - b.y);
                const rect = canvas.getBoundingClientRect();
                zoomAt(d / pinch, (a.x + b.x) / 2 - rect.left, (a.y + b.y) / 2 - rect.top);
                pinch = d;
                moved = true;
                return;
            }
            if (Math.hypot(event.clientX - dragFrom.x, event.clientY - dragFrom.y) > 4) moved = true;
            if (!moved) return;
            canvas.classList.add('dragging');
            tip.hidden = true;
            const v = activeView();
            v.x -= (event.clientX - previous.x) / v.s;
            v.y += (event.clientY - previous.y) / v.s;
            followCamera();
            draw();
        });
        canvas.addEventListener('pointerup', event => {
            pointers.delete(event.pointerId);
            canvas.classList.remove('dragging');
            if (pointers.size < 2) pinch = 0;
            if (!moved && pointers.size === 0) click(...local(event));
        });
        canvas.addEventListener('pointercancel', event => {
            pointers.delete(event.pointerId);
            pinch = 0;
            canvas.classList.remove('dragging');
        });
        canvas.addEventListener('pointerleave', () => { tip.hidden = true; });
        canvas.addEventListener('keydown', event => {
            const v = activeView();
            const step = 80 / v.s;
            if (event.key === 'ArrowLeft') v.x -= step;
            else if (event.key === 'ArrowRight') v.x += step;
            else if (event.key === 'ArrowUp') v.y += step;
            else if (event.key === 'ArrowDown') v.y -= step;
            else if (event.key === '+' || event.key === '=') { event.preventDefault(); zoomAt(1.25, width / 2, height / 2); return; }
            else if (event.key === '-') { event.preventDefault(); zoomAt(0.8, width / 2, height / 2); return; }
            else if (event.key === '0') { event.preventDefault(); goWorld(); return; }
            else if (event.key === 'Escape' || event.key === 'Backspace') { event.preventDefault(); stepOut(); return; }
            else return;
            event.preventDefault();
            followCamera();
            draw();
        });
        zoomControls.addEventListener('click', event => {
            const btn = event.target.closest('[data-zoom]');
            if (!btn) return;
            if (btn.dataset.zoom === 'fit') goWorld();
            else zoomAt(btn.dataset.zoom === 'in' ? 1.5 : 1 / 1.5, width / 2, height / 2);
        });

        const observer = new ResizeObserver(() => { measure(); draw(); });
        observer.observe(host);

        measure();
        renderCrumbs();
        draw();

        return {
            readOnly,
            setNpcs(list) { npcs = Array.isArray(list) ? list : []; draw(); },
            setPlayer(pos) { player = pos && Number.isFinite(pos.x) && Number.isFinite(pos.y) ? pos : null; draw(); },
            setTrips(list) {
                trips = Array.isArray(list) ? list : [];
                ringed = new Set(trips.filter(t => t.to && Number.isInteger(t.toId)).map(t => t.toId));
                legend.innerHTML = BASE_LEGEND + (trips.length ? '<span><span class="bgl-dot bgl-trip"></span>Scheduled trip</span>' : '');
                draw();
            },
            setFilter(next) { filter = next || 'all'; draw(); },
            select(next) { selected = next; draw(); },
            focusNpc,
            focusTrip,
            openPlace,
            place: id => byId.get(id) || null,
            nameOf: id => byId.get(id)?.name ?? null,
            childrenOf: id => {
                const p = byId.get(id);
                if (!p) return [];
                const list = isRegion(p) ? settlements.filter(t => t.region === p.id) : isSettlement(p) ? buildingsOf(p) : childrenOf(p.id);
                return list.filter(shown).map(c => c.id);
            },
            destroy() {
                destroyed = true;
                observer.disconnect();
                cancelAnimationFrame(animation);
                cancelAnimationFrame(frame);
            },
        };
    };

    window.SynthBglMap = {create};
})();
