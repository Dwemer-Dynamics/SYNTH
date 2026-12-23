/**
 * Searchable Fallout 4 location-catalog picker for the NPC editor's Home Place field.
 *
 * Reads GET /api/v1/locations/catalog (read-only), deduplicates by name, supports keyboard
 * navigation (ArrowDown/ArrowUp/Enter/Escape), and exposes resolve(name) to verify that a
 * typed place exists in the catalog before saving.
 */
window.SynthLocationPicker = (() => {
    'use strict';

    const SHOWN = 20;
    const FETCH_LIMIT = 80;
    const TYPING_MS = 180;
    const WAIT_MS = 10000;
    let nextId = 0;

    const fold = value => String(value ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
    const usable = item => Boolean(item && typeof item.name === 'string' && item.name.trim() !== '');
    const oncePerName = items => {
        const seen = new Set();
        const out = [];
        for (const item of items) {
            if (!usable(item)) continue;
            const key = fold(item.name);
            if (seen.has(key)) continue;
            seen.add(key);
            out.push(item);
        }
        return out;
    };
    const detail = item => [item.region_name, item.worldspace_name].filter(v => typeof v === 'string' && v.trim() !== '').join(' · ');

    const attach = (input, {endpoint, onPick = null} = {}) => {
        const id = 'synth-loc-picker-' + (++nextId);
        const element = document.createElement('div');
        element.className = 'location-picker';
        const popup = document.createElement('div');
        popup.className = 'location-picker-popup';
        popup.hidden = true;
        const list = document.createElement('ul');
        list.id = id;
        list.className = 'location-picker-list';
        list.setAttribute('role', 'listbox');
        const note = document.createElement('p');
        note.className = 'location-picker-note';
        note.setAttribute('role', 'status');
        popup.append(list, note);

        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', id);
        input.autocomplete = 'off';

        if (input.parentNode) {
            input.parentNode.insertBefore(element, input);
        }
        element.append(input, popup);

        let options = [];
        let active = -1;
        let timer = null;
        let abort = null;
        let request = 0;

        const say = text => {
            note.textContent = text;
            note.hidden = !text;
        };
        const setActive = index => {
            active = index;
            [...list.children].forEach((row, i) => {
                const selected = i === active;
                row.setAttribute('aria-selected', String(selected));
                row.classList.toggle('is-active', selected);
                if (selected) row.scrollIntoView({block: 'nearest'});
            });
            if (active >= 0 && list.children[active]) {
                input.setAttribute('aria-activedescendant', list.children[active].id);
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        };
        const close = () => {
            clearTimeout(timer);
            abort?.abort();
            popup.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            setActive(-1);
        };
        const read = async (query, signal) => {
            const url = new URL(endpoint, window.location.origin);
            url.searchParams.set('limit', String(FETCH_LIMIT));
            const trimmed = String(query ?? '').trim();
            if (trimmed !== '') url.searchParams.set('q', trimmed.slice(0, 128));
            const response = await fetch(url.toString(), {headers: {Accept: 'application/json'}, cache: 'no-store', signal});
            if (!response.ok) throw new Error('HTTP ' + response.status);
            const data = await response.json();
            if (!data || !Array.isArray(data.items)) throw new Error('Unreadable location catalog.');
            return data;
        };
        const choose = index => {
            const item = options[index];
            if (!item) return;
            input.value = item.name;
            input.dispatchEvent(new Event('input', {bubbles: true}));
            input.dispatchEvent(new Event('change', {bubbles: true}));
            onPick?.(item);
            close();
        };
        const draw = (data, query) => {
            const wanted = fold(query);
            const rank = item => {
                const name = fold(item.name);
                return name === wanted ? 0 : name.startsWith(wanted) ? 1 : name.includes(wanted) ? 2 : 3;
            };
            const found = oncePerName(data.items).sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name));
            options = found.slice(0, SHOWN);
            list.replaceChildren(...options.map((item, index) => {
                const row = document.createElement('li');
                const nameEl = document.createElement('span');
                const whereEl = document.createElement('small');
                row.id = `${id}-${index}`;
                row.setAttribute('role', 'option');
                nameEl.textContent = item.name;
                whereEl.textContent = detail(item);
                row.append(nameEl, whereEl);
                return row;
            }));
            list.hidden = options.length === 0;
            setActive(-1);
            say(!options.length
                ? (wanted ? 'No location matches.' : 'No locations yet. Export them from Fallout 4 first (see the Locations page).')
                : (found.length > SHOWN || Number(data.total || 0) > data.items.length ? 'Type to narrow the list.' : ''));
        };
        const search = async query => {
            clearTimeout(timer);
            abort?.abort();
            const mine = ++request;
            const controller = abort = new AbortController();
            const limit = setTimeout(() => controller.abort(), WAIT_MS);
            popup.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            if (!options.length) say('Loading locations…');
            try {
                const data = await read(query, controller.signal);
                if (mine !== request) return;
                draw(data, query);
                popup.scrollIntoView({block: 'nearest'});
            } catch {
                if (mine !== request) return;
                options = [];
                list.replaceChildren();
                list.hidden = true;
                setActive(-1);
                say('The locations could not be read. You can still type the name.');
            } finally {
                clearTimeout(limit);
            }
        };
        const open = () => {
            if (!popup.hidden || input.disabled || input.readOnly) return;
            input.select();
            search('');
        };

        input.addEventListener('click', open);
        input.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(() => search(input.value), TYPING_MS);
        });
        input.addEventListener('blur', close);
        input.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (popup.hidden) { open(); return; }
                if (!options.length) return;
                const step = event.key === 'ArrowDown' ? 1 : -1;
                setActive(active < 0 ? (step > 0 ? 0 : options.length - 1) : (active + step + options.length) % options.length);
            } else if (event.key === 'Enter' && !popup.hidden && active >= 0) {
                event.preventDefault();
                event.stopImmediatePropagation();
                choose(active);
            } else if (event.key === 'Escape' && !popup.hidden) {
                event.preventDefault();
                event.stopPropagation();
                close();
            }
        });
        popup.addEventListener('mousedown', event => event.preventDefault());
        list.addEventListener('click', event => {
            const row = event.target.closest('[role="option"]');
            if (row) choose([...list.children].indexOf(row));
        });

        const resolve = async name => {
            const wanted = fold(name);
            if (!wanted) return {ok: true, name: ''};
            const controller = new AbortController();
            const limit = setTimeout(() => controller.abort(), WAIT_MS);
            try {
                const items = (await read(name, controller.signal)).items;
                const shown = oncePerName(items).find(item => fold(item.name) === wanted);
                const own = shown ?? items.filter(usable).find(item => fold(item.game_name) === wanted);
                return {ok: true, name: own ? own.name : ''};
            } catch {
                return {ok: false, name: ''};
            } finally {
                clearTimeout(limit);
            }
        };

        return {element, resolve, close};
    };

    return {attach};
})();
