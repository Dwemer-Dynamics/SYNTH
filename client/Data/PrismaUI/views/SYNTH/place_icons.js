/* Place icons for the Background Life map (CHIM 4's place_icons.js, for Fallout 4): one SYNTH glyph (16 x 16 path data)
   per place kind the server derives from the location catalog's keywords (LocationTags: city, vault, workshop, settlement,
   military, raider, inn, shop, dungeon, else place), drawn in the Pip-Boy colour on a dark disc. SYNTH ships no game art:
   the glyphs are drawn here.
   window.SynthPlaceIcons.draw(context, x, y, r, kind, colours) draws one and returns false when this browser cannot draw
   path data (the map then keeps its plain dot); label(kind) names a kind for the cards. */
(function () {
    'use strict';
    var KINDS = {
        city: {label: 'City', ring: 2, path: 'M2 14V6h2.5v2H6V4.5h4V8h1.5V6H14v8z'},
        vault: {label: 'Vault', path: 'M3 8a5 5 0 1 0 10 0a5 5 0 1 0-10 0M5.5 8a2.5 2.5 0 1 0 5 0a2.5 2.5 0 1 0-5 0M8 3v2.5M8 10.5V13M3 8h2.5M10.5 8H13'},
        workshop: {label: 'Workshop Settlement', path: 'M2.5 13.5V8L8 3.5 13.5 8v5.5zM6 13.5v-3.5h4v3.5M8 1.5v2'},
        settlement: {label: 'Settlement', path: 'M1.5 13.5v-5L5 5.5l3.5 3v5zM8.5 13.5V7l3-2.5 3 2.5v6.5zM1.5 13.5h13'},
        military: {label: 'Military Site', path: 'M8 2l1.8 3.8 4.2.5-3.1 2.9.8 4.2L8 11.3l-3.7 2.1.8-4.2L2 6.3l4.2-.5z'},
        raider: {label: 'Raider Hideout', path: 'M4 6.5a4 4 0 1 1 8 0v2.5l-1.5 1v3h-5v-3L4 9zM6.3 7h.4M9.3 7h.4M7 13.5v-2M9 13.5v-2'},
        inn: {label: 'Inn', path: 'M4.5 3h6v3.5a3 3 0 0 1-6 0zM10.5 4h1.5a1.5 1.5 0 0 1 0 3h-1.5M7.5 9.5v3.5M5 13.5h5'},
        shop: {label: 'Shop', path: 'M8 2v12M10.8 4.5C10.3 3.5 9.3 3 8 3c-1.7 0-3 .9-3 2.3 0 3 6 1.7 6 4.6 0 1.4-1.3 2.3-3 2.3-1.4 0-2.5-.6-3-1.7'},
        dungeon: {label: 'Dangerous Place', path: 'M1.5 13.5C2.5 7 5 3.5 8 3.5s5.5 3.5 6.5 10M5 13.5c0-3 1.3-5 3-5s3 2 3 5'},
        place: {label: 'Place', path: 'M8 2.5L13 8l-5 5.5L3 8z'}
    };
    var canDraw = typeof Path2D === 'function';
    var key;
    for (key in KINDS) {
        if (Object.prototype.hasOwnProperty.call(KINDS, key)) {
            try { KINDS[key].glyph = canDraw ? new Path2D(KINDS[key].path) : null; } catch (e) { canDraw = false; }
        }
    }

    // A dark disc ringed in the glyph colour, the glyph inside; a city gets a second ring.
    function draw(context, x, y, r, kind, colours) {
        var entry = Object.prototype.hasOwnProperty.call(KINDS, kind) ? KINDS[kind] : null;
        if (!canDraw || !entry || !entry.glyph) { return false; }
        context.save();
        context.beginPath();
        context.arc(x, y, r + 1.5, 0, Math.PI * 2);
        context.fillStyle = colours.halo;
        context.fill();
        context.lineWidth = 1.2;
        context.strokeStyle = colours.glyph;
        context.stroke();
        if (entry.ring) {
            context.beginPath();
            context.arc(x, y, r + 4, 0, Math.PI * 2);
            context.lineWidth = 1;
            context.stroke();
        }
        var scale = r * 1.3 / 16;
        context.translate(x - 8 * scale, y - 8 * scale);
        context.scale(scale, scale);
        context.lineWidth = 1.4;
        context.lineJoin = 'round';
        context.lineCap = 'round';
        context.strokeStyle = colours.glyph;
        context.stroke(entry.glyph);
        context.restore();
        return true;
    }

    function label(kind) {
        return Object.prototype.hasOwnProperty.call(KINDS, kind) ? KINDS[kind].label : KINDS.place.label;
    }

    window.SynthPlaceIcons = {draw: draw, label: label, kinds: Object.keys(KINDS)};
}());
