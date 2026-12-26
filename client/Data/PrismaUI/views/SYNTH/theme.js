/*
 * Shared SYNTH theme setter. The plugin calls synthTheme('r,g,b') with the in-game Theme Colour once the page
 * is ready. The colour goes into a style element placed just before theme/override.css, so it wins over
 * theme/default.css and a theme pack's override.css still wins over it.
 *
 * The default look is the Pip-Boy green of theme/default.css. For any other effective hue (the in-game choice
 * or a pack's --synth-hue), the tinted near-black surfaces and inks are recomputed from that hue, so one
 * "r, g, b" recolours every page. Pages that draw with canvas listen for the 'synththeme' event.
 */
(() => {
    'use strict';
    const base = '26,255,128';
    const tinted = ['--synth-ink', '--synth-surface', '--synth-surface-raised', '--synth-panel', '--synth-panel-strong',
        '--synth-panel-soft', '--synth-panel-raised', '--synth-backdrop', '--synth-wheel-backdrop',
        '--synth-dialog-backdrop', '--synth-dialog-backdrop-soft', '--synth-portrait', '--synth-button-top',
        '--synth-button-bottom', '--synth-life-surface', '--synth-life-text', '--synth-life-popover',
        '--synth-map-frame', '--synth-map-ground', '--synth-map-halo'];
    let game = '';

    const triple = text => {
        const parts = String(text).split(',').map(part => part.trim());
        return parts.length === 3 && parts.every(part => /^\d{1,3}$/.test(part) && Number(part) <= 255)
            ? parts.map(Number) : null;
    };
    // Read "#rgb[a]", "#rrggbb[aa]" or "rgb[a](r, g, b[, a])" into [r, g, b, a].
    const colour = text => {
        const value = String(text).trim();
        let match = /^#([0-9a-f]{3,8})$/i.exec(value);
        if (match && [3, 4, 6, 8].includes(match[1].length)) {
            const hex = match[1].length < 6 ? [...match[1]].map(c => c + c).join('') : match[1];
            const bytes = hex.match(/../g).map(pair => parseInt(pair, 16));
            return [bytes[0], bytes[1], bytes[2], bytes.length > 3 ? bytes[3] / 255 : 1];
        }
        match = /^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)$/i.exec(value);
        return match ? [+match[1], +match[2], +match[3], match[4] === undefined ? 1 : +match[4]] : null;
    };
    // Dark tints keep their brightness in the new hue; light tints keep their distance from white.
    const tint = (c, hue) => {
        const top = Math.max(...c.slice(0, 3));
        let rgb;
        if (top < 128) {
            const peak = Math.max(1, ...hue);
            rgb = hue.map(h => Math.round(h * top / peak));
        } else {
            const t = Math.min(1, (255 - Math.min(...c.slice(0, 3))) / (255 - 26));
            rgb = hue.map(h => Math.round(255 - (255 - h) * t));
        }
        return `rgba(${rgb.join(', ')}, ${+c[3].toFixed(3)})`;
    };

    // Amber hues (hue 25-55 degrees, saturated, bright) would hide the amber warnings, which move to orange-red.
    // ui/theme_colour.hpp uses the same rule for the native prompts and HUD.
    const amber = ([r, g, b]) => {
        const top = Math.max(r, g, b), low = Math.min(r, g, b);
        if (top < 128 || r !== top || (top - low) * 100 < top * 45) return false;
        const degrees = 60 * (g - b) / (top - low);
        return degrees >= 25 && degrees <= 55;
    };

    function apply() {
        const head = document.head;
        if (!head) return;
        let style = document.getElementById('synth-theme-game');
        if (!style) {
            style = document.createElement('style');
            style.id = 'synth-theme-game';
            const override = head.querySelector('link[href^="theme/override.css"]');
            head.insertBefore(style, override || null);
        }
        style.textContent = game ? `:root { --synth-hue: ${game}; }` : '';
        const root = getComputedStyle(document.documentElement);
        const hue = triple(root.getPropertyValue('--synth-hue'));
        const lines = [];
        if (hue && hue.join(',') !== base) {
            for (const name of tinted) {
                const value = colour(root.getPropertyValue(name));
                if (value) lines.push(`${name}: ${tint(value, hue)};`);
            }
            if (amber(hue)) lines.push('--synth-warn: #ff7a3d;');
        }
        if (game || lines.length) style.textContent = `:root { ${game ? `--synth-hue: ${game}; ` : ''}${lines.join(' ')} }`;
        document.dispatchEvent(new Event('synththeme'));
    }

    window.synthTheme = rgb => {
        const hue = triple(rgb);
        if (!hue) return false;
        game = hue.join(', ');
        apply();
        return true;
    };
    // A pack's --synth-hue applies without any call from the plugin.
    apply();
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', apply, {once: true});

    // Show the keyboard focus ring when navigating with Tab or arrow keys, and clear it on pointer clicks.
    document.addEventListener('keydown', event => {
        if (event.key === 'Tab' || (event.key && event.key.indexOf('Arrow') === 0)) {
            if (document.body) document.body.classList.add('synth-keyboard');
        }
    }, true);
    document.addEventListener('mousedown', () => {
        if (document.body) document.body.classList.remove('synth-keyboard');
    }, true);
})();
