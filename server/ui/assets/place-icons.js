/**
 * Fallout 4 place icons shared by the Background Life Canvas 2D map (roleplay-bgl-map.js) and Locations views:
 * crisp 16x16 Path2D / SVG glyphs colour-coded by Fallout 4 place family.
 *
 *   SynthPlaceIcons.kindOf(tags)        first kind whose catalog tags match (lower-case), else generic landmark
 *   SynthPlaceIcons.svgHtml(kind, size) inline SVG markup matching the canvas rendering
 *   SynthPlaceIcons.drawIcon(ctx, x, y, r, kind, highlight)
 *   SynthPlaceIcons.drawPlayer(ctx, x, y, r)
 */
(() => {
    'use strict';

    const FAMILIES = {
        settled: '#d8e05a',
        vault: '#63b8ff',
        military: '#9bb8d3',
        work: '#d5a849',
        medical: '#7bd8a8',
        hostile: '#e88a5c',
        dungeon: '#d9675a',
        water: '#7ab8e8',
        wild: '#85c97a',
        other: '#c6c2b4',
    };

    const KINDS = [
        {key: 'vault', label: 'Vault', family: 'vault', tags: ['vault'],
            path: 'M8 2.5a5.5 5.5 0 1 0 0 11a5.5 5.5 0 1 0 0-11M8 5a3 3 0 1 0 0 6a3 3 0 1 0 0-6M1.5 8h2M12.5 8h2'},
        {key: 'city', label: 'City', family: 'settled', tags: ['city', 'diamond city', 'goodneighbor'], fill: true,
            path: 'M2 14V6h2.5v2H6V3.5h4V8h1.5V5.5H14V14z'},
        {key: 'settlement', label: 'Settlement / Workshop', family: 'settled', tags: ['settlement', 'workshop', 'town'],
            path: 'M2 13.5v-5L5.5 5l3.5 3.5v5zM9 13.5V7.5l2.5-2 2.5 2v6zM1.5 13.5h13'},
        {key: 'military', label: 'Military / Bunker', family: 'military', tags: ['military', 'bunker', 'fort', 'barracks', 'brotherhood', 'institute', 'police'],
            path: 'M8 2l5.5 2v4c0 3.2-2.5 5.2-5.5 6-3-.8-5.5-2.8-5.5-6V4zM6 8l1.5 1.5L10.5 6.5'},
        {key: 'hospital', label: 'Hospital / Clinic', family: 'medical', tags: ['hospital', 'clinic', 'medical', 'doctor'],
            path: 'M6.5 2.5h3v4h4v3h-4v4h-3v-4h-4v-3h4z'},
        {key: 'factory', label: 'Factory / Plant', family: 'work', tags: ['factory', 'industrial', 'plant', 'power', 'foundry', 'refinery', 'brewery'],
            path: 'M2 13.5V7l3.5 2V7l3.5 2V3.5h3V13.5zM1.5 13.5h13'},
        {key: 'farm', label: 'Farm', family: 'work', tags: ['farm', 'homestead', 'greenhouse', 'nursery'],
            path: 'M8 14V3M8 5.5L5.5 3.5M8 5.5l2.5-2M8 8.5L5.5 6.5M8 8.5l2.5-2M8 11.5L5.5 9.5M8 11.5l2.5-2'},
        {key: 'inn', label: 'Bar / Inn', family: 'settled', tags: ['inn', 'bar', 'tavern', 'hotel', 'lounge'],
            path: 'M4 4.5h6v9H4zM10 6.5h1.5a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H10M4 7h6'},
        {key: 'shop', label: 'Shop / Market', family: 'settled', tags: ['shop', 'store', 'market', 'vendor', 'merchant'],
            path: 'M8 3v10M5 13.5h6M3 5.5h10M3 5.5l-1.3 3.8a1.4 1.4 0 0 0 2.6 0zM13 5.5l-1.3 3.8a1.4 1.4 0 0 0 2.6 0z'},
        {key: 'water', label: 'Harbor / Pier / Water', family: 'water', tags: ['harbor', 'pier', 'dock', 'water', 'ship', 'shipwreck', 'island', 'lighthouse', 'coast'],
            path: 'M8 4.5v9.5M5.5 6.5h5M3 10c0 2.5 2.5 4 5 4s5-1.5 5-4M8 1.5a1.5 1.5 0 1 1 0 3a1.5 1.5 0 1 1 0-3'},
        {key: 'camp', label: 'Raider / Camp', family: 'hostile', tags: ['raider', 'gunner', 'super mutant', 'camp', 'outpost', 'encampment'],
            path: 'M1.5 13.5h13M3 13.5L8 4l5 9.5M8 13.5l-1.5-3h3z'},
        {key: 'cave', label: 'Cave / Subway / Dungeon', family: 'dungeon', tags: ['cave', 'subway', 'metro', 'tunnel', 'sewer', 'dungeon', 'quarry', 'mine'],
            path: 'M1.5 13.5C2.5 7 5 3.5 8 3.5s5.5 3.5 6.5 10M5 13.5c0-3 1.3-5 3-5s3 2 3 5'},
        {key: 'ruin', label: 'Ruin', family: 'other', tags: ['ruin', 'ruins', 'wreck', 'crash', 'crater', 'scrapyard'],
            path: 'M2.5 13.5V6l3 1.5 2.5-4 2.5 3 3-1v8zM1.5 13.5h13'},
        {key: 'landmark', label: 'Landmark / Monument', family: 'wild', tags: ['landmark', 'monument', 'park', 'tower', 'radio', 'observatory', 'church', 'cemetery'],
            path: 'M5.5 14l1-9.5L8 2l1.5 2.5 1 9.5zM3.5 14h9'},
        {key: 'interior', label: 'Building / Interior Door', family: 'settled', tags: ['house', 'building', 'interior', 'home', 'office', 'school', 'library', 'station'],
            path: 'M2.5 8L8 3.5 13.5 8M4 7v6.5h8V7M7 13.5v-3h2v3'},
        {key: 'place', label: 'Location', family: 'other', tags: [],
            path: 'M8 2.5L13 8l-5 5.5L3 8z'},
    ];

    const BY_KEY = Object.fromEntries(KINDS.map(kind => [kind.key, kind]));
    const GLYPHS = typeof Path2D === 'function' ? new Map(KINDS.map(kind => [kind, new Path2D(kind.path)])) : null;

    const kindOf = tags => {
        const list = Array.isArray(tags) ? tags.map(t => String(t).toLowerCase()) : [];
        return KINDS.find(kind => kind.tags.some(tag => list.some(t => t === tag || t.includes(tag)))) || BY_KEY.place;
    };

    const drawIcon = (ctx, x, y, r, kind, highlight = false) => {
        const k = kind || BY_KEY.place;
        const colour = FAMILIES[k.family] || FAMILIES.other;
        ctx.save();
        ctx.beginPath();
        ctx.arc(x, y, r, 0, Math.PI * 2);
        ctx.fillStyle = 'rgba(14, 17, 15, 0.90)';
        ctx.fill();
        ctx.lineWidth = highlight ? 2.2 : 1.25;
        ctx.strokeStyle = highlight ? '#ffffff' : colour;
        ctx.stroke();
        if (k.key === 'city' || k.key === 'vault') {
            ctx.beginPath();
            ctx.arc(x, y, r + 2.5, 0, Math.PI * 2);
            ctx.lineWidth = 1;
            ctx.strokeStyle = colour;
            ctx.stroke();
        }
        if (GLYPHS && GLYPHS.has(k)) {
            const s = (r * 1.25) / 16;
            ctx.translate(x - 8 * s, y - 8 * s);
            ctx.scale(s, s);
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            ctx.lineWidth = 1.6;
            if (k.fill) {
                ctx.fillStyle = colour;
                ctx.fill(GLYPHS.get(k));
            } else {
                ctx.strokeStyle = colour;
                ctx.stroke(GLYPHS.get(k));
            }
        }
        ctx.restore();
    };

    const drawPlayer = (ctx, x, y, r = 8) => {
        ctx.save();
        ctx.translate(x, y);
        ctx.beginPath();
        ctx.moveTo(0, -r);
        ctx.lineTo(r * 0.72, r * 0.85);
        ctx.lineTo(0, r * 0.42);
        ctx.lineTo(-r * 0.72, r * 0.85);
        ctx.closePath();
        ctx.fillStyle = '#cfda52';
        ctx.fill();
        ctx.lineWidth = 1.8;
        ctx.strokeStyle = '#0e110d';
        ctx.stroke();
        ctx.restore();
    };

    const svgHtml = (kind, size = 22) => {
        const k = kind || BY_KEY.place;
        const colour = FAMILIES[k.family] || FAMILIES.other;
        const r = k.key === 'city' || k.key === 'vault' ? 8 : 9;
        const scale = (r * 1.25) / 16;
        const offset = 11 - 8 * scale;
        const glyph = k.fill
            ? `fill="${colour}"`
            : `fill="none" stroke="${colour}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"`;
        return `<svg class="place-icon" width="${size}" height="${size}" viewBox="0 0 22 22" aria-hidden="true" focusable="false">`
            + `<circle cx="11" cy="11" r="${r}" fill="rgba(14, 17, 15, 0.90)" stroke="${colour}" stroke-width="1.2"/>`
            + (k.key === 'city' || k.key === 'vault' ? `<circle cx="11" cy="11" r="${r + 2.5}" fill="none" stroke="${colour}" stroke-width="1"/>` : '')
            + `<path transform="translate(${offset.toFixed(3)} ${offset.toFixed(3)}) scale(${scale.toFixed(4)})" d="${k.path}" ${glyph}/></svg>`;
    };

    window.SynthPlaceIcons = Object.freeze({FAMILIES, KINDS, BY_KEY, kindOf, drawIcon, drawPlayer, svgHtml});
})();
