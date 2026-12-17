/**
 * Locations (templates/locations.twig): one page of the location catalog from GET /api/v1/locations/catalog, by name,
 * filtered by text, map worldspace, region, type and the chosen playthrough's discovered or cleared state, with the
 * catalog's sync state above it. The filters, page and open record live in the address (?location=), so a reload or a
 * shared link shows the same view. A row's Details dialog reads GET /api/v1/locations/catalog/{id}: parent, region,
 * keywords, tags, map position, markers and the places inside. Read-only; the game's export is the only writer.
 */
SynthUi.page('locations', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const LIMIT = 50;
    const form = root.querySelector('[data-filters]');
    const line = root.querySelector('[data-status]');
    const dialog = root.querySelector('[data-dialog]');
    const STATES = ['discovered', 'undiscovered', 'cleared', 'not_cleared'];
    const POSITION = {map_marker: 'map marker', world_marker: 'world marker', center_marker: 'centre or entrance', parent: 'its parent', none: 'no position'};
    const MARKER = {map_marker: 'Map marker', location_center: 'Centre', outside_entrance: 'Outside entrance', inside_entrance: 'Inside entrance',
        boss_treasure: 'Boss / treasure', world_marker: 'World marker', workshop: 'Workshop'};

    const params = new URLSearchParams(window.location.search);
    const digits = (name, max) => new RegExp('^[1-9][0-9]{0,' + (max - 1) + '}$').test(params.get(name) ?? '') ? params.get(name) : '';
    const state = {
        q: (params.get('q') ?? '').trim().slice(0, 80),
        worldspace: digits('worldspace', 10),
        region: digits('region', 18),
        tag: /^[a-z]{1,20}$/.test(params.get('tag') ?? '') ? params.get('tag') : '',
        state: STATES.includes(params.get('state')) ? params.get('state') : '',
        playthrough: /^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/.test(params.get('playthrough') ?? '') ? params.get('playthrough') : '',
        offset: /^(0|[1-9][0-9]{0,8})$/.test(params.get('offset') ?? '') ? Number(params.get('offset')) : 0,
    };
    const filtered = Boolean(state.q || state.worldspace || state.region || state.tag || state.state);
    const pageUrl = (changes = {}) => url.ui('/configuration', {tab: 'locations', ...state, offset: state.offset || '', ...changes});

    for (const name of ['q', 'state']) form.elements[name].value = state[name];
    const clear = root.querySelector('[data-clear]');
    clear.href = url.ui('/configuration', {tab: 'locations', playthrough: state.playthrough});
    clear.hidden = !filtered;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        const value = name => String(data.get(name) ?? '').trim();
        window.location.assign(pageUrl({q: value('q'), worldspace: value('worldspace'), region: value('region'), tag: value('tag'),
            state: value('state'), playthrough: value('playthrough'), offset: '', location: ''}));
    });

    const time = value => { const d = new Date(String(value ?? '')); return Number.isNaN(d.getTime()) ? String(value ?? '') : d.toISOString().slice(0, 16).replace('T', ' ') + ' UTC'; };
    const yesNo = value => value === true ? h('span', {class: 'synth-pill is-ok', text: 'Yes'}) : value === false ? h('span', {class: 'synth-pill', text: 'No'}) : h('span', {class: 'synth-muted', text: '—'});
    const tags = list => (Array.isArray(list) && list.length ? h('div', {class: 'control-chips'}, list.map(tag => h('span', {class: 'control-chip', text: tag}))) : h('span', {class: 'synth-muted', text: '—'}));
    const ref = (plugin, baseid) => plugin + ' · ' + Number(baseid).toString(16).toUpperCase().padStart(6, '0');
    const coordinate = value => (value === null || value === undefined ? '—' : Math.round(Number(value)).toLocaleString());
    // Fills a filter select from [value, label] pairs, keeping a value from the address that is no longer among them.
    const fill = (select, pairs, chosen) => {
        if (chosen && !pairs.some(([value]) => value === chosen)) pairs.unshift([chosen, chosen]);
        select.append(...pairs.map(([value, label]) => h('option', {value, text: label})));
        select.value = chosen;
    };

    const paintSync = sync => {
        if (!sync) return;
        const count = Number(sync.game_locations) === 1 ? '1 location' : Number(sync.game_locations ?? 0).toLocaleString() + ' locations';
        const parts = [count, sync.last_full_export_at ? 'last full sync ' + time(sync.last_full_export_at) : 'no full sync recorded yet'];
        if (sync.sync_requested_at) parts.push('SYNTH last asked the game to resync ' + time(sync.sync_requested_at));
        root.querySelector('[data-sync-summary]').textContent = parts.join(' · ') + '.';
        const warning = {
            empty: 'No locations yet. SYNTH sends them from the game automatically after a save loads (flat Fallout 4 only), or use the export in SYNTH\'s Utilities menu in game.',
            never_exported: 'No full sync has finished yet, so some locations may be missing. SYNTH resyncs automatically after a save loads, or use the export in the Utilities menu.',
            load_order_changed: 'Your plugins changed since the last full sync. SYNTH resyncs automatically after the next save loads, or use the export in the Utilities menu.',
        }[sync.reason];
        const box = root.querySelector('[data-sync-warning]');
        box.hidden = !warning;
        box.textContent = warning || '';
    };
    const paintFilters = data => {
        fill(form.elements.worldspace, (data.worldspaces ?? []).map(w => [String(w.worldspace_id), (w.name || 'Worldspace ' + w.worldspace_id) + ' (' + w.locations + ')']), state.worldspace);
        fill(form.elements.region, (data.regions ?? []).map(r => [String(r.location_id), r.name + ' (' + r.locations + ')']), state.region);
        fill(form.elements.tag, (data.tags ?? []).map(t => [t.tag, t.tag + ' (' + t.locations + ')']), state.tag);
        const playthroughs = (data.playthroughs ?? []).map(p => [p.playthrough_id, p.playthrough_id + ' (' + p.discovered + ' discovered, ' + p.cleared + ' cleared)']);
        fill(form.elements.playthrough, playthroughs, state.playthrough);
        // "Latest" names the playthrough it stands for, so the state columns say whose they are.
        if (!state.playthrough && data.playthrough_id) form.elements.playthrough.options[0].textContent = 'Latest (' + data.playthrough_id + ')';
        form.elements.playthrough.disabled = playthroughs.length === 0;
    };

    // ---- Details dialog ----
    let opener = null, reading = 0;
    const remember = id => history.replaceState(null, '', pageUrl({location: id || ''}));
    // Unnamed records still need a visible link and a matching dialog title.
    const locationName = item => item.name?.trim() || 'Location ' + item.location_id;
    const summary = item => {
        const row = (label, value) => h('div', {}, h('dt', {text: label}), h('dd', {}, value));
        const link = place => place ? h('a', {href: pageUrl({location: place.location_id}), 'data-open': place.location_id, text: locationName(place)}) : h('span', {class: 'synth-muted', text: '—'});
        const position = item.map_x === null ? 'None' : coordinate(item.map_x) + ', ' + coordinate(item.map_y) + ' on ' + (item.worldspace?.name || 'its map');
        return [
            row('Reference', h('span', {class: 'synth-mono', text: ref(item.plugin, item.baseid)})),
            row('Editor ID', h('span', {class: 'synth-mono', text: item.editor_id || '—'})),
            row('Inside', item.parent ? link(item.parent) : item.parent_ref
                ? h('span', {class: 'synth-muted', text: ref(item.parent_ref.plugin, item.parent_ref.baseid) + ' (not synced yet)'}) : link(null)),
            row('Region', link(item.region)),
            row('Map position', h('span', {text: position + (item.position_source !== 'none' ? ' (from ' + (POSITION[item.position_source] ?? item.position_source) + ')' : '')})),
            row('Type', tags(item.tags)),
            row('Keywords', tags(item.keywords)),
            row('Discovered', yesNo(item.state?.discovered)),
            row('Cleared', yesNo(item.state?.cleared)),
            row('Synced', h('span', {text: 'first ' + time(item.created_at) + ', last change ' + time(item.updated_at)})),
        ];
    };
    const open = async (id, from) => {
        if (!/^[1-9][0-9]{0,17}$/.test(String(id))) return;
        opener = from ?? null;
        const sequence = ++reading;
        const body = dialog.querySelector('[data-dialog-body]');
        dialog.querySelector('[data-dialog-title]').textContent = 'Location';
        body.hidden = true;
        status(dialog.querySelector('[data-dialog-status]'), 'Loading the location…');
        remember(id);
        if (!dialog.open) dialog.showModal();
        try {
            const data = await api.json(url.root('/locations/catalog/' + id + (state.playthrough ? '?' + new URLSearchParams({playthrough: state.playthrough}) : '')), {signal});
            if (sequence !== reading) return;
            const item = data.item;
            dialog.querySelector('[data-dialog-title]').textContent = locationName(item);
            dialog.querySelector('[data-summary]').replaceChildren(...summary(item));
            dialog.querySelector('[data-markers]').replaceChildren(...(item.markers.length ? item.markers.map(marker => h('tr', {},
                h('td', {}, MARKER[marker.marker_type] ?? marker.marker_type, marker.disabled ? h('span', {class: 'synth-muted', text: ' (disabled)'}) : null),
                h('td', {class: 'synth-mono control-nowrap', text: ref(marker.plugin, marker.baseid)}),
                h('td', {text: marker.interior ? 'Interior' + (marker.cell ? ' ' + ref(marker.cell.plugin, marker.cell.baseid) : '') : (marker.worldspace || 'Exterior')}),
                h('td', {class: 'synth-mono control-nowrap', text: marker.x === null ? '—' : [marker.x, marker.y, marker.z].map(coordinate).join(', ')})))
                : [h('tr', {}, h('td', {colspan: '4', class: 'synth-muted', text: 'No markers were sent for this location.'}))]));
            dialog.querySelector('[data-children]').replaceChildren(...(item.children.length
                ? item.children.map(child => h('a', {class: 'control-chip', href: pageUrl({location: child.location_id}), 'data-open': child.location_id, text: locationName(child)}))
                : [h('span', {class: 'synth-muted', text: 'None.'})]));
            body.hidden = false;
            status(dialog.querySelector('[data-dialog-status]'), '');
            dialog.querySelector('[data-dialog-title]').focus();
        } catch (error) {
            if (error?.name === 'AbortError' || sequence !== reading) return;
            status(dialog.querySelector('[data-dialog-status]'), error.status === 404 ? 'This location is no longer in the catalog.' : (error.message || 'The location could not be read.'), 'error');
        }
    };
    const close = () => {
        reading++;
        dialog.close();
        remember(null);
        (opener?.isConnected ? opener : form.elements.q).focus();
    };
    dialog.querySelector('[data-close]').addEventListener('click', close);
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    dialog.addEventListener('click', event => {
        if (event.target === dialog) { close(); return; }
        // Parent, region and child links move the dialog to that location instead of reloading the page.
        const target = event.target.closest?.('[data-open]');
        if (target) { event.preventDefault(); open(target.dataset.open, opener); }
    });

    const load = async () => {
        try {
            const query = {limit: String(LIMIT), offset: String(state.offset)};
            for (const name of ['q', 'worldspace', 'region', 'tag', 'state', 'playthrough']) if (state[name]) query[name] = state[name];
            const data = await api.json(url.root('/locations/catalog?' + new URLSearchParams(query)), {signal});
            const items = Array.isArray(data.items) ? data.items : [];
            const total = Number(data.total ?? 0);
            paintSync(data.sync);
            paintFilters(data);
            root.querySelector('[data-rows]').replaceChildren(...items.map(item => h('tr', {},
                h('td', {}, h('button', {type: 'button', 'data-details': item.location_id, 'aria-label': 'Details of ' + locationName(item), text: locationName(item)}), item.editor_id ? h('div', {class: 'synth-mono synth-muted', text: item.editor_id}) : null),
                h('td', {text: item.worldspace || '—'}),
                h('td', {text: item.region || '—'}),
                h('td', {}, tags(item.tags)),
                h('td', {}, yesNo(item.discovered)),
                h('td', {}, yesNo(item.cleared)))));
            root.querySelector('[data-region]').hidden = items.length === 0;
            const pager = root.querySelector('[data-pager]');
            pager.hidden = state.offset === 0 && total <= LIMIT;
            const previous = pager.querySelector('[data-previous]');
            const next = pager.querySelector('[data-next]');
            previous.hidden = state.offset === 0;
            previous.href = pageUrl({offset: Math.max(0, state.offset - LIMIT) || ''});
            next.hidden = state.offset + items.length >= total;
            next.href = pageUrl({offset: state.offset + LIMIT});
            const range = items.length
                ? (state.offset + 1) + '–' + (state.offset + items.length) + ' of ' + total.toLocaleString() : '';
            pager.querySelector('[data-range]').textContent = range;
            status(line, range ? 'Showing ' + range + ' locations.' : filtered ? 'No locations match these filters.' : emptyText(data));
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(line, error.message || 'The locations could not be read.', 'error');
            root.querySelector('[data-sync-summary]').textContent = 'The sync state could not be read.';
        }
    };
    // The empty-list line: past the end of the list, or a catalog the game has not filled yet.
    const emptyText = data => (state.offset > 0 ? 'No locations on this page.' : Number(data.sync?.game_locations ?? 0) === 0
        ? 'No locations have been synced yet.' : 'No locations to show.');
    root.querySelector('[data-rows]').addEventListener('click', event => {
        const button = event.target.closest('[data-details]');
        if (button) open(button.dataset.details, button);
    });

    load();
    const asked = params.get('location');
    if (asked) open(asked, null);
});
