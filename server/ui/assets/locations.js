/**
 * Locations (templates/locations.twig): one page of the location catalog from GET /api/v1/locations/catalog, by name,
 * filtered by text, map worldspace, region, type and the chosen playthrough's discovered or cleared state, with the
 * catalog's sync state above it. The filters, page and open record live in the address (?location=), so a reload or a
 * shared link shows the same view. A row's Details dialog reads GET /api/v1/locations/catalog/{id}: parent, region,
 * keywords, tags, map position, markers and the places inside. The game's export is the only writer of the catalog rows.
 * The dialog's Edit button reads GET /api/v1/edit/locations/overrides/{id} and PATCHes it with the revision it read: the shown
 * name, description and Hidden NPC prompts use instead of the game's values; "Use game values" clears all three.
 *
 * Custom locations (CHIM's Source chips: All, Game, Custom (Shared), Custom (This Save); ?view=places opens the last) are the
 * places the player named in the current save or for every save, from GET /api/v1/edit/locations/places/{pt}, listed above the
 * game rows. Add Custom Location POSTs .../{pt}/here (the server asks the running game where the player is); a name opens Edit,
 * which PATCHes .../{pt}/{id} with the updated_at it read, Share With All Saves adds shared: true, and Delete removes one after
 * a confirm.
 */
SynthUi.page('locations', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const LIMIT = 50;
    const MAX_OFFSET = 1000000;
    const form = root.querySelector('[data-filters]');
    const line = root.querySelector('[data-status]');
    const dialog = root.querySelector('[data-dialog]');
    const STATES = ['discovered', 'undiscovered', 'cleared', 'not_cleared'];
    const POSITION = {map_marker: 'map marker', world_marker: 'world marker', center_marker: 'centre or entrance', parent: 'its parent', none: 'no position'};
    const MARKER = {map_marker: 'Map marker', location_center: 'Centre', outside_entrance: 'Outside entrance', inside_entrance: 'Inside entrance',
        boss_treasure: 'Boss / treasure', world_marker: 'World marker', workshop: 'Workshop'};

    const params = new URLSearchParams(window.location.search);
    const digits = (name, max) => new RegExp('^[1-9][0-9]{0,' + (max - 1) + '}$').test(params.get(name) ?? '') ? params.get(name) : '';
    // Match the catalog route and LocationTags::TAGS so invalid filters cannot block a linked place.
    const validTags = ['city', 'settlement', 'workshop', 'vault', 'dungeon', 'inhabited', 'military', 'raider', 'inn', 'shop'];
    const worldspace = digits('worldspace', 10);
    const offset = Number(digits('offset', 7));
    const state = {
        q: Array.from((params.get('q') ?? '').replace(/[\p{Cc}\p{Cf}]/gu, '').trim()).slice(0, 80).join(''),
        worldspace: Number(worldspace) <= 2147483647 ? worldspace : '',
        region: digits('region', 18),
        tag: validTags.includes(params.get('tag')) ? params.get('tag') : '',
        state: STATES.includes(params.get('state')) ? params.get('state') : '',
        playthrough: /^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/.test(params.get('playthrough') ?? '') ? params.get('playthrough') : '',
        offset: offset <= MAX_OFFSET ? offset : 0,
        // CHIM's Source filter: '' all, game (the catalog), shared or playthrough (custom locations of every save or of this
        // one). The old Custom places link (?view=places) opens this save's.
        source: ['game', 'shared', 'playthrough'].includes(params.get('source')) ? params.get('source') : params.get('view') === 'places' ? 'playthrough' : '',
    };
    const customOnly = ['shared', 'playthrough'].includes(state.source);
    const filtered = Boolean(state.q || state.worldspace || state.region || state.tag || state.state);
    const pageUrl = (changes = {}) => url.ui('/configuration', {tab: 'locations', ...state, offset: state.offset || '', ...changes});
    for (const button of root.querySelectorAll('[data-source]')) {
        button.setAttribute('aria-pressed', button.dataset.source === state.source ? 'true' : 'false');
        button.addEventListener('click', () => window.location.assign(pageUrl({source: button.dataset.source, offset: '', location: ''})));
    }

    for (const name of ['q', 'state']) form.elements[name].value = state[name];
    const clear = root.querySelector('[data-clear]');
    clear.href = url.ui('/configuration', {tab: 'locations', playthrough: state.playthrough});
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        const value = name => String(data.get(name) ?? '').trim();
        window.location.assign(pageUrl({q: value('q'), region: value('region'), tag: value('tag'),
            state: value('state'), offset: '', location: ''}));
    });

    const time = value => SynthUi.formatLocalTime(value) || String(value ?? '');
    const yesNo = value => value === true ? h('span', {class: 'synth-pill is-ok', text: 'Yes'}) : value === false ? h('span', {class: 'synth-pill', text: 'No'}) : h('span', {class: 'synth-muted', text: '—'});
    const tags = list => (Array.isArray(list) && list.length ? h('div', {class: 'control-chips'}, list.map(tag => h('span', {class: 'control-chip', text: tag}))) : h('span', {class: 'synth-muted', text: '—'}));
    const ref = (plugin, baseid) => plugin + ' · ' + Number(baseid).toString(16).toUpperCase().padStart(6, '0');
    const coordinate = value => (value === null || value === undefined ? '—' : Math.round(Number(value)).toLocaleString());
    // Fills a filter select from [value, label] pairs, keeping a value from the address that is no longer among them.
    const fill = (select, pairs, chosen) => {
        if (chosen && !pairs.some(([value]) => value === chosen)) pairs.unshift([chosen, chosen]);
        select.replaceChildren(select.options[0], ...pairs.map(([value, label]) => h('option', {value, text: label})));
        select.value = chosen;
    };

    // Seed applied choices before the first read so edits made while waiting survive it too.
    for (const name of ['region', 'tag']) fill(form.elements[name], [], state[name]);

    const paintSync = sync => {
        if (!sync) return;
        const count = Number(sync.game_locations) === 1 ? '1 location' : Number(sync.game_locations ?? 0).toLocaleString() + ' locations';
        const parts = [count, sync.last_full_export_at ? 'last full sync ' + time(sync.last_full_export_at) : 'no full sync recorded yet'];
        if (sync.sync_requested_at) parts.push('SYNTH last asked the game to resync ' + time(sync.sync_requested_at));
        root.querySelector('[data-sync-summary]').textContent = parts.join(' · ') + '.';
        const warning = {
            empty: 'No game locations yet.',
            never_exported: 'No full sync has finished yet, so some locations may be missing.',
            load_order_changed: 'Your plugins changed since the last full sync.',
        }[sync.reason];
        const box = root.querySelector('[data-sync-warning]');
        box.hidden = !warning;
        // As CHIM: the banner replaces the summary line while the catalog needs a sync.
        root.querySelector('[data-sync-summary]').hidden = Boolean(warning);
        box.textContent = warning ? warning + ' SYNTH syncs them automatically after a save loads in flat Fallout 4; you can also choose SYNTH Control → Send Locations in game.' : '';
    };
    const paintFilters = data => {
        fill(form.elements.region, (data.regions ?? []).map(r => [String(r.location_id), r.name + ' (' + r.locations + ')']), form.elements.region.value);
        fill(form.elements.tag, (data.tags ?? []).map(t => [t.tag, t.tag + ' (' + t.locations + ')']), form.elements.tag.value);
    };

    // ---- Details dialog ----
    // Latest is resolved once per list. A null result cannot be pinned by the API.
    let listedSave = null;
    let opener = null, reading = 0, shownId = null;
    const remember = id => history.replaceState(null, '', pageUrl({location: id || ''}));
    // Unnamed records still need a visible link and a matching dialog title.
    const locationName = item => item.name?.trim() || 'Location ' + item.location_id;
    const summary = (item, sameSave) => {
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
            row('List playthrough', listedSave || 'None when the list loaded'),
            row('Discovered', yesNo(sameSave ? item.state?.discovered : null)),
            row('Cleared', yesNo(sameSave ? item.state?.cleared : null)),
            row('Synced', h('span', {text: 'first ' + time(item.created_at) + ', last change ' + time(item.updated_at)})),
        ];
    };
    const open = async (id, from) => {
        if (!/^[1-9][0-9]{0,17}$/.test(String(id))) return;
        opener = from ?? null;
        const sequence = ++reading;
        const body = dialog.querySelector('[data-dialog-body]');
        dialog.querySelector('[data-dialog-title]').textContent = 'Location';
        dialog.querySelector('[data-override-open]').hidden = true;
        shownId = null;
        body.hidden = true;
        status(dialog.querySelector('[data-dialog-status]'), 'Loading the location…');
        remember(id);
        if (!dialog.open) dialog.showModal();
        try {
            const data = await api.json(url.root('/locations/catalog/' + id + (listedSave ? '?' + new URLSearchParams({playthrough: listedSave}) : '')), {signal});
            if (signal.aborted || sequence !== reading) return;
            const sameSave = listedSave !== null && data.playthrough_id === listedSave;
            const item = data.item;
            dialog.querySelector('[data-dialog-title]').textContent = locationName(item);
            dialog.querySelector('[data-summary]').replaceChildren(...summary(item, sameSave));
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
            shownId = String(item.location_id);
            dialog.querySelector('[data-override-open]').hidden = false;
            status(dialog.querySelector('[data-dialog-status]'), data.playthrough_id === listedSave ? ''
                : 'Details returned ' + (data.playthrough_id || 'no playthrough') + '. State is hidden. Close Details and refresh the list.');
            dialog.querySelector('[data-dialog-title]').focus();
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError' || sequence !== reading) return;
            status(dialog.querySelector('[data-dialog-status]'), error.status === 404 ? 'This location is no longer in the catalog.' : (error.message || 'The location could not be read.'), 'error');
        }
    };
    const close = () => {
        reading++;
        dialog.close();
        remember(null);
        (opener?.isConnected ? opener : form.elements.q).focus();
    };
    // Adopt shared dialog frame on Details, Edit Location and Edit Custom Place dialogs.
    const upgradeDialog = (dlg, closeSelector, closeFn, readOnly = false) => {
        if (!dlg) return;
        const head = dlg.querySelector('.control-dialog-head');
        head?.classList.add('synth-dialog-head');
        if (readOnly && !dlg.querySelector('.synth-dialog-foot')) {
            const footClose = h('button', {type: 'button', text: 'Close'});
            footClose.addEventListener('click', closeFn);
            dlg.append(h('div', {class: 'synth-dialog-foot'}, footClose));
        }
        dlg.querySelectorAll(closeSelector).forEach(btn => btn.addEventListener('click', closeFn));
    };
    const prevPager = root.querySelector('[data-previous]');
    const nextPager = root.querySelector('[data-next]');
    if (prevPager) prevPager.textContent = 'Previous';
    if (nextPager) nextPager.textContent = 'Next';
    upgradeDialog(dialog, '[data-close]', close, true);
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    dialog.addEventListener('click', event => {
        if (event.target === dialog) { close(); return; }
        // Parent, region and child links move the dialog to that location instead of reloading the page.
        const target = event.target.closest?.('[data-open]');
        if (target) { event.preventDefault(); open(target.dataset.open, opener); }
    });

    // ---- Game location overrides (Edit in the record dialog) ----
    const overrideDialog = root.querySelector('[data-override-dialog]');
    const overrideForm = overrideDialog.querySelector('[data-override-form]');
    const overrideLine = overrideDialog.querySelector('[data-override-status]');
    const overrideOpen = dialog.querySelector('[data-override-open]');
    let override = null, overrideBusy = false;
    const overrideUrl = id => url.edit('/locations/overrides/' + encodeURIComponent(id));
    const overrideFields = enabled => { for (const element of overrideForm.elements) element.disabled = !enabled; };
    overrideOpen.addEventListener('click', async () => {
        if (!shownId || overrideBusy) return;
        override = null;
        overrideFields(false);
        overrideForm.elements.shown_name.value = '';
        overrideForm.elements.description.value = '';
        overrideForm.elements.hidden.checked = false;
        overrideDialog.querySelector('[data-override-title]').textContent = 'Edit location';
        status(overrideLine, 'Loading…');
        overrideDialog.showModal();
        overrideDialog.querySelector('[data-override-cancel]').disabled = false;
        try {
            const data = await api.json(overrideUrl(shownId), {signal});
            if (signal.aborted) return;
            override = data.override;
            overrideDialog.querySelector('[data-override-title]').textContent = 'Edit ' + (override.game_name?.trim() || 'location ' + override.location_id);
            overrideForm.elements.shown_name.placeholder = override.game_name || '';
            overrideForm.elements.shown_name.value = override.shown_name ?? '';
            overrideForm.elements.description.value = override.description ?? '';
            overrideForm.elements.hidden.checked = override.hidden === true;
            overrideFields(true);
            status(overrideLine, '');
            overrideForm.elements.shown_name.focus();
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError') return;
            status(overrideLine, error.message || 'The location could not be read.', 'error');
        }
    });
    const closeOverride = () => { overrideDialog.close(); override = null; overrideOpen.focus(); };
    upgradeDialog(overrideDialog, '[data-override-cancel]', closeOverride);
    overrideDialog.addEventListener('cancel', event => { event.preventDefault(); closeOverride(); });
    // Saves the given values with the revision read; "Use game values" sends all three empty.
    const saveOverride = async values => {
        if (!override || overrideBusy) return;
        overrideBusy = true;
        status(overrideLine, 'Saving…');
        try {
            const reply = await api.send(overrideUrl(override.location_id), {method: 'PATCH', purpose: api.EDIT, signal,
                body: {expected_revision: Number(override.revision), ...values}});
            if (signal.aborted) return;
            if (!reply.ok) {
                status(overrideLine, typeof reply?.data?.error === 'string' ? reply.data.error : 'The location could not be saved.', 'error');
                return;
            }
            const saved = reply.data?.override;
            closeOverride();
            status(dialog.querySelector('[data-dialog-status]'), saved?.hidden ? 'Saved. NPCs are not told of this location.'
                : saved?.shown_name || saved?.description ? 'Saved. NPCs use the shown name and description.' : 'Saved. NPCs use the game values.', 'ok');
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError') return;
            status(overrideLine, error.message || 'The location could not be saved.', 'error');
        } finally {
            overrideBusy = false;
        }
    };
    overrideForm.addEventListener('submit', event => {
        event.preventDefault();
        const name = overrideForm.elements.shown_name.value.trim();
        const description = overrideForm.elements.description.value.trim();
        saveOverride({shown_name: name || null, description: description || null, hidden: overrideForm.elements.hidden.checked});
    });
    overrideDialog.querySelector('[data-override-reset]').addEventListener('click', () => saveOverride({shown_name: null, description: null, hidden: false}));

    let loading = false;
    let asked = params.get('location');
    const refresh = root.querySelector('[data-refresh]');
    const load = async () => {
        if (loading || dialog.open) return;
        loading = true;
        refresh?.setAttribute('aria-disabled', 'true');
        root.querySelector('[data-region]').hidden = true;
        root.querySelector('[data-pager]').hidden = true;
        root.querySelector('[data-sync-warning]').hidden = true;
        root.querySelector('[data-sync-summary]').textContent = 'Reading the sync state…';
        status(line, 'Loading locations…');
        try {
            const query = {limit: String(LIMIT), offset: String(state.offset)};
            for (const name of ['q', 'worldspace', 'region', 'tag', 'state', 'playthrough']) if (state[name]) query[name] = state[name];
            const data = await api.json(url.root('/locations/catalog?' + new URLSearchParams(query)), {signal});
            if (signal.aborted) return;
            listedSave = data.playthrough_id ?? null;
            const items = Array.isArray(data.items) ? data.items : [];
            const total = Number(data.total ?? 0);
            paintSync(data.sync);
            paintFilters(data);
            const games = customOnly ? [] : items;
            root.querySelector('[data-rows]').replaceChildren(...games.map(item => h('tr', {},
                h('td', {}, h('button', {type: 'button', 'data-details': item.location_id,
                    'aria-label': 'Details of ' + locationName(item) + ', ' + ref(item.plugin, item.baseid), text: locationName(item)}),
                    h('div', {class: 'synth-mono synth-muted', text: item.editor_id?.trim() || ref(item.plugin, item.baseid)})),
                h('td', {}, h('span', {class: 'synth-pill', text: 'Game'})),
                h('td', {text: item.region || '—'}),
                h('td', {}, tags(item.tags)),
                h('td', {}, yesNo(item.cleared)))));
            const placeCount = await customRows(listedSave);
            root.querySelector('[data-region]').hidden = games.length + placeCount === 0;
            const pager = root.querySelector('[data-pager]');
            pager.hidden = customOnly || (state.offset === 0 && total <= LIMIT);
            const previous = pager.querySelector('[data-previous]');
            const next = pager.querySelector('[data-next]');
            previous.hidden = state.offset === 0;
            previous.href = pageUrl({offset: Math.max(0, state.offset - LIMIT) || ''});
            next.hidden = state.offset + items.length >= total || state.offset + LIMIT > MAX_OFFSET;
            next.href = pageUrl({offset: state.offset + LIMIT});
            const range = items.length
                ? (state.offset + 1) + '–' + (state.offset + items.length) + ' of ' + total.toLocaleString() : '';
            pager.querySelector('[data-range]').textContent = range;
            const message = customOnly
                ? (placeCount ? 'Showing ' + placeCount + (state.source === 'shared' ? ' shared' : '') + ' custom location' + (placeCount === 1 ? '.' : 's.')
                    : filtered ? 'No locations match these filters.'
                        : state.source === 'shared' ? 'No shared custom locations yet. Use Add Custom Location to add one.'
                            : 'No custom locations in this save. Use Add Custom Location to add one.')
                : range ? 'Showing ' + range + ' locations.' : filtered && !state.offset ? 'No locations match these filters.' : emptyText(data, placeCount);
            status(line, message);
            root.querySelector('[data-scope]').textContent = listedSave ? '' : 'No save is active: custom locations of a save are not listed, and custom locations cannot be added until one is.';
            // A direct link waits for this list, including a retry after a failed read.
            if (asked) {
                open(asked, null);
                asked = null;
            }
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError') return;
            status(line, error.message || 'The locations could not be read.', 'error');
            root.querySelector('[data-sync-summary]').textContent = 'The sync state could not be read.';
        } finally {
            loading = false;
            refresh?.removeAttribute('aria-disabled');
        }
    };
    // The empty-list line: past the end of the list, or a catalog the game has not filled yet.
    const emptyText = (data, placeCount) => (state.offset > 0 ? 'No locations on this page.' : Number(data.sync?.game_locations ?? 0) !== 0
        ? 'No locations to show.' : placeCount || state.source === 'game' ? 'No game locations synced yet.'
        : 'No custom locations either. Use Add Custom Location to add one.');
    root.querySelector('[data-rows]').addEventListener('click', event => {
        const button = event.target.closest('[data-details]');
        if (button) open(button.dataset.details, button);
    });

    if (refresh) {
        refresh.hidden = false;
        refresh.addEventListener('click', load);
    }

    // ---- Custom locations (the named places of this save and of every save, /api/v1/edit/locations/places/{pt}) ----
    // Listed above the game rows on the first page of All, and on the two Custom sources. The Region, Type and Cleared filters
    // keep game locations only; search matches a custom location's name.
    const placeRows = root.querySelector('[data-place-rows]');
    const addDialog = root.querySelector('[data-place-add-dialog]');
    const placeForm = addDialog.querySelector('[data-place-form]');
    const placeLine = addDialog.querySelector('[data-place-status]');
    const editDialog = root.querySelector('[data-place-dialog]');
    const editForm = editDialog.querySelector('[data-place-edit]');
    const shareButton = editDialog.querySelector('[data-place-share]');
    const editLine = editDialog.querySelector('[data-place-edit-status]');
    const addButton = root.querySelector('[data-place-add]');
    let placeSave = '';
    let byId = new Map();
    let editing = null;
    let busy = false;
    // Without a save the shared places can still be changed; the server then needs no playthrough.
    const base = pt => url.edit('/locations/places/' + encodeURIComponent(pt || 'current'));
    const failure = (reply, fallback) => (typeof reply?.data?.error === 'string' ? reply.data.error : fallback);
    const customRows = async save => {
        placeRows.replaceChildren();
        if (state.source === 'game' || state.offset > 0 || state.region || state.tag || state.state) return 0;
        try {
            const data = await api.json(base(save), {signal});
            if (signal.aborted) return 0;
            placeSave = data.playthrough_id ?? '';
            addButton.disabled = !placeSave;
            const needle = state.q.toLowerCase();
            const list = (Array.isArray(data.places) ? data.places : [])
                .filter(place => (!customOnly || place.shared === (state.source === 'shared')) && (!needle || String(place.name).toLowerCase().includes(needle)));
            byId = new Map(list.map(place => [String(place.place_id), place]));
            placeRows.replaceChildren(...list.map(place => h('tr', {},
                h('td', {}, h('button', {type: 'button', 'data-place-change': place.place_id, 'aria-label': 'Edit ' + place.name, text: place.name}),
                    place.description ? h('div', {class: 'synth-muted', text: place.description}) : null),
                h('td', {}, h('span', {class: 'synth-pill', text: place.shared ? 'Custom (Shared)' : 'Custom (This Save)'})),
                h('td', {text: place.worldspace || '—'}),
                h('td', {}, h('span', {class: 'synth-muted', text: '—'})),
                h('td', {}, h('button', {type: 'button', class: 'btn-sm btn-danger', 'data-place-delete': place.place_id, 'aria-label': 'Delete ' + place.name, text: 'Delete'})))));
            return list.length;
        } catch (error) {
            if (!signal.aborted && error?.name !== 'AbortError') root.querySelector('[data-scope]').textContent = error.message || 'The custom locations could not be read.';
            return 0;
        }
    };

    addButton.addEventListener('click', async () => {
        // The save is read on demand when the list did not need custom rows (a filter or a later page).
        if (!placeSave) {
            try { placeSave = (await api.json(base(''), {signal})).playthrough_id ?? ''; } catch { placeSave = ''; }
        }
        if (!placeSave) { status(line, 'No save is active: custom locations cannot be added until one is.', 'error'); return; }
        status(placeLine, '');
        placeForm.elements.shared.value = state.source === 'shared' ? 'yes' : 'no';
        addDialog.showModal();
        placeForm.elements.name.focus();
    });
    const closeAdd = () => { addDialog.close(); addButton.focus(); };
    upgradeDialog(addDialog, '[data-place-add-cancel]', closeAdd);
    addDialog.addEventListener('cancel', event => { event.preventDefault(); closeAdd(); });
    placeForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !placeSave) return;
        const name = placeForm.elements.name.value.trim();
        const radius = Number(placeForm.elements.radius.value);
        const description = placeForm.elements.description.value.trim();
        if (!name) { status(placeLine, 'Give the place a name.', 'error'); placeForm.elements.name.focus(); return; }
        const body = {name, ...(Number.isFinite(radius) && placeForm.elements.radius.value !== '' ? {radius} : {}), ...(description ? {description} : {}),
            ...(placeForm.elements.shared.value === 'yes' ? {shared: true} : {})};
        busy = true;
        status(placeLine, 'Asking the game where the player stands…');
        try {
            const reply = await api.send(base(placeSave) + '/here', {method: 'POST', body, purpose: api.EDIT, signal});
            if (signal.aborted) return;
            if (!reply.ok) { status(placeLine, failure(reply, 'The place could not be saved.'), 'error'); return; }
            placeForm.elements.name.value = '';
            placeForm.elements.description.value = '';
            closeAdd();
            busy = false;
            await load();
            status(line, 'Named "' + (reply.data?.place?.name ?? name) + '"' + (reply.data?.place?.shared ? ' for every save.' : '.'), 'ok');
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError') return;
            status(placeLine, error.message || 'The place could not be saved.', 'error');
        } finally {
            busy = false;
        }
    });

    placeRows.addEventListener('click', async event => {
        const change = event.target.closest('[data-place-change]');
        const remove = event.target.closest('[data-place-delete]');
        const place = byId.get((change ?? remove)?.dataset.placeChange ?? (change ?? remove)?.dataset.placeDelete ?? '');
        if (!place || busy) return;
        if (change) {
            editing = {place, opener: change};
            editForm.elements.name.value = place.name;
            editForm.elements.radius.value = String(Math.round(place.radius));
            editForm.elements.description.value = place.description ?? '';
            editDialog.querySelector('[data-place-scope]').textContent = place.shared ? 'Every save sees this place.' : 'Only this save sees this place.';
            shareButton.hidden = place.shared;
            status(editLine, '');
            editDialog.showModal();
            editForm.elements.name.focus();
            return;
        }
        if (!window.confirm('Delete "' + place.name + '"' + (place.shared ? ' from every save' : '') + '? NPCs will no longer know it.')) return;
        busy = true;
        try {
            const reply = await api.send(base(placeSave) + '/' + place.place_id, {method: 'DELETE', purpose: api.EDIT, signal});
            if (signal.aborted) return;
            if (!reply.ok && reply.status !== 404) { status(line, failure(reply, 'The place could not be deleted.'), 'error'); return; }
            busy = false;
            await load();
            status(line, 'Deleted "' + place.name + '".', 'ok');
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError') return;
            status(line, error.message || 'The place could not be deleted.', 'error');
        } finally {
            busy = false;
        }
    });

    const closeEdit = () => {
        editDialog.close();
        (editing?.opener?.isConnected ? editing.opener : form.elements.q).focus();
        editing = null;
    };
    upgradeDialog(editDialog, '[data-place-cancel]', closeEdit);
    editDialog.addEventListener('cancel', event => { event.preventDefault(); closeEdit(); });
    // Saves the edited fields; share also gives the place to every save.
    const saveEdit = async share => {
        if (!editing || busy || !editForm.reportValidity()) return;
        const {place} = editing;
        if (share && !window.confirm('Share "' + place.name + '" with every save? It cannot be moved back into this save afterwards.')) return;
        const body = {expected_updated_at: place.updated_at, ...(share ? {shared: true} : {})};
        const name = editForm.elements.name.value.trim();
        const radius = Number(editForm.elements.radius.value);
        const description = editForm.elements.description.value.trim();
        if (name !== place.name) body.name = name;
        if (radius !== Math.round(place.radius)) body.radius = radius;
        if (description !== (place.description ?? '')) body.description = description || null;
        if (Object.keys(body).length === 1) { closeEdit(); return; }
        busy = true;
        status(editLine, 'Saving…');
        try {
            const reply = await api.send(base(placeSave) + '/' + place.place_id, {method: 'PATCH', body, purpose: api.EDIT, signal});
            if (signal.aborted) return;
            if (!reply.ok) { status(editLine, failure(reply, 'The place could not be saved.'), 'error'); return; }
            closeEdit();
            busy = false;
            await load();
            status(line, (share ? 'Shared "' : 'Saved "') + (reply.data?.place?.name ?? name) + (share ? '" with every save.' : '".'), 'ok');
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError') return;
            status(editLine, error.message || 'The place could not be saved.', 'error');
        } finally {
            busy = false;
        }
    };
    editForm.addEventListener('submit', event => { event.preventDefault(); saveEdit(false); });
    shareButton.addEventListener('click', () => saveEdit(true));

    load();
});
