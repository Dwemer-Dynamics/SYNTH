/**
 * SYNTH NPCs (templates/npcs.twig): chevo's NPC list and editor (abeiro/chevo npc-editor.js), ported as behaviour.
 *
 * List: GET /api/v1/edit/npc pages of 48 by name, with q (search), filter[profile_id|npc_favorite|lock_profile],
 * npc_own[] (Recollections, Auto Greeting), npc_created and prefix[npc_name] (the letter row); First, Previous, a ten-number
 * window, Next and Last. The view lives in the address (q, profile, favorite, locked, recollections, greeting, created,
 * letter, page, npc) so a reload or a shared link opens the same list and NPC. The profile filter reads the profiles in
 * pages of 50 when it is opened.
 *
 * Editor (a dialog, also ?npc=<id> or ?npc=new): chevo's tabs General, Roleplay, Relationships, Schedule, Tasks, Background Life,
 * History and Info. Save sends only the changed columns with PATCH /edit/npc/{id} ({purpose: EDIT}); a new NPC is POST /edit/npc.
 * The per-NPC overrides are stored where the server reads them:
 * - Private thoughts (P11): extended_data.PRIVATE_THOUGHTS_ENABLED (true, false or absent for Inherit);
 * - Recollections and Auto Greeting: extended_data.middle_term_enabled and .salutation_after_a_while, likewise;
 * - Dynamic profile: the dynamic_profile column (1, 0 or null) and metadata.DYNAMIC_PROFILE_FIELDS (absent: the profile's);
 * GET /edit/npc/{id}/settings explains what Inherit means for each. Authored relationships (P12) use the playthrough routes
 * of docs/AUTHORED-RELATIONSHIPS.md with the NPC's actor identity as the source. Background Life waits for P28.
 * R13c: Export writes the classic export file from the record; Import (new or into the open NPC) and Restore of a History
 * snapshot save through the edit API like Save; the bulk actions and Picture post to /api/v1/npcs/… with the session token.
 * R13d: From template fills the form from the biography template with the NPC's saved name (GET /npcs/{id}/template; Save
 * keeps it). AI Generate previews the events it would use and rewrites the profile (POST /npcs/{id}/ai-profile[/preview]);
 * Evolution report on History asks the Memory summary connector (POST /npcs/{id}/evolution-report). Model calls run only
 * when pressed.
 * P13b: Update now (General, beside the dynamic profile) asks the game to refresh this NPC's dynamic profile at once
 * (POST /edit/npc/{id}/profile-refresh); History lists each recorded change of the profile text with Revert
 * (GET and POST /edit/npc/{id}/profile-revisions).
 * Hypnosis (More): one instruction rewrites core, backstory, occupation, personality, speech style and goals (POST /npcs/{id}/hypnosis, one model call,
 * off unless NPC_HYPNOSIS_ENABLED); Undo is a Revert of exactly that change.
 * In game (Info; CHIM 4 #567): Visit, Bring here and Send back move in the loaded flat game (POST /edit/npc/{id}/travel),
 * and Say a line has the NPC speak one fixed line (POST /edit/npc/{id}/say). One request per press, never retried.
 */
SynthUi.page('npcs', ctx => {
    'use strict';
    const {root, h, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    // A write can outlive its editor. Keep bulk review exclusive until those requests settle.
    let editing = 0;
    const trackEdit = send => async (path, options) => {
        if (!options?.method || options.method === 'GET') return send(path, options);
        if (bulk.open) throw new Error('Close bulk actions before editing.');
        editing++;
        try { return await send(path, options); }
        finally { editing--; }
    };
    const api = {...ctx.api, json: trackEdit(ctx.api.json), send: trackEdit(ctx.api.send)};
    const PAGE = 48;
    const LETTERS = [...'ABCDEFGHIJKLMNOPQRSTUVWXYZ'];
    const THOUGHTS = 'PRIVATE_THOUGHTS_ENABLED';
    // The NPC's own On/Off/Inherit switches: [control, stored key, edit API field].
    const OWN_SWITCHES = [
        ['thoughts', THOUGHTS, 'private_thoughts_enabled'],
        ['recollections', 'middle_term_enabled', 'recollections_enabled'],
        ['greeting', 'salutation_after_a_while', 'auto_greeting_enabled'],
    ];
    const MUSIC_PERFORMER = 'MUSIC_PERFORMER';
    const MUSIC_SINGING_VOICE = 'MUSIC_SINGING_VOICE';
    const BGL_NPC_HOME = 'BGL_NPC_HOME';
    const BGL_ENCOUNTER_RULES = [
        {
            key: 'BGL_ENCOUNTER_PARTICIPATE',
            label: 'Combat Participation',
            note: 'Allow this NPC to take part in nearby Background Life combat encounters. Both NPCs must opt in.',
        },
        {
            key: 'BGL_ENCOUNTER_INITIATE',
            label: 'Initiate Combat',
            note: 'Allow this participant to initiate a Background Life combat encounter when drive actions are active.',
        },
        {
            key: 'BGL_ENCOUNTER_LETHAL',
            label: 'Lethal Outcomes',
            note: 'Allow this participant to die in a fight. Belongs strictly to this NPC; otherwise lethal outcomes become incapacitated.',
        },
        {
            key: 'BGL_ENCOUNTER_LOOT',
            label: 'Loot Encounters',
            note: 'Allow this winner to take eligible plain, unequipped items from a defeated participant.',
        },
    ];
    const bglEncounterRuleOn = (meta, key) => meta[key] === true;
    const BIO_REWRITE_FIELDS = [
        ['core', 'Summary Bio'],
        ['npc_static_bio', 'Backstory'],
        ['personality', 'Personality'],
        ['occupation', 'Occupation'],
        ['speechstyle', 'Speech Style'],
        ['goals', 'Goals'],
    ];
    let locationPickerLoader = null;
    const ensureLocationPicker = () => {
        if (window.SynthLocationPicker) return Promise.resolve(window.SynthLocationPicker);
        if (!locationPickerLoader) {
            locationPickerLoader = new Promise(resolve => {
                const script = document.createElement('script');
                script.src = url.ui('/assets/location-picker.js');
                script.async = true;
                script.addEventListener('load', () => resolve(window.SynthLocationPicker || null), {once: true});
                script.addEventListener('error', () => resolve(null), {once: true});
                document.head.append(script);
            });
        }
        return locationPickerLoader;
    };
    const MUSIC_PERFORMER_VALUES = ['auto', 'allow', 'deny'];
    const MUSIC_VOICE_RE = /^[A-Za-z0-9_-]{0,128}$/;
    const DYNAMIC_FIELDS = ['personality', 'occupation', 'skills', 'speechstyle', 'goals'];
    const SOURCES = {npc: 'this NPC', profile: 'its profile', global: 'Global Settings', default: 'the SYNTH default'};
    const TYPES = ['neutral', 'friend', 'close_friend', 'ally', 'lover', 'family', 'rival', 'enemy', 'acquaintance', 'employer', 'employee'];

    const filters = $('[data-filters]');
    const lettersBox = $('[data-letters]');
    const line = $('[data-status]');
    const cards = $('[data-cards]');
    const pager = $('[data-pager]');
    const clear = $('[data-clear]');
    const empty = $('[data-empty]');
    $('[data-reload]').addEventListener('click', () => loadList());
    const dialog = $('[data-editor]');
    const form = $('[data-editor-form]');
    const editorTitle = $('[data-editor-title]');
    const editorLine = $('[data-editor-status]');
    const tabsBox = $('[data-editor-tabs]');
    const panelsBox = $('[data-editor-panels]');
    const saveButton = $('[data-editor-save]');

    const params = new URLSearchParams(window.location.search);
    // Inspect the original link before the list rewrites it. Profile is a list filter.
    const validId = value => (typeof value === 'string' || typeof value === 'number')
        && /^[1-9][0-9]{0,9}$/.test(value) && Number(value) <= 2147483647;
    const wanted = params.get('npc');
    // Search can request General once without changing the tab used by ordinary links and cards.
    const general = params.get('npcTab') === 'general';
    const bracketed = /^(?:npc|actor|tab|npcTab)\[/;
    const invalidLink = [...params.keys()].some(key => bracketed.test(key))
        || params.has('actor') || params.getAll('npc').length > 1
        || (wanted !== null && wanted !== 'new' && !validId(wanted))
        || (wanted !== null && (params.getAll('tab').length !== 1 || params.get('tab') !== 'npc'))
        || (params.has('npcTab') && (!general || params.getAll('npcTab').length !== 1 || !validId(wanted)));
    const invalidProfile = params.getAll('profile').length > 1
        || [...params.keys()].some(key => key.startsWith('profile['))
        || (params.has('profile') && !validId(params.get('profile')));
    const view = {
        q: (params.get('q') ?? '').slice(0, 128),
        profile: invalidProfile ? '' : params.get('profile') ?? '',
        favorite: params.get('favorite') === '1' ? '1' : '',
        dynamic: params.get('dynamic') === '1' ? '1' : '',
        locked: params.get('locked') === '1' ? '1' : '',
        recollections: params.get('recollections') === '1' ? '1' : '',
        greeting: params.get('greeting') === '1' ? '1' : '',
        created: params.get('created') === '1' ? '1' : '',
        object_npc: params.get('object_npc') === '1' ? '1' : '',
        all: params.get('all') === '1' ? '1' : '',
        letter: LETTERS.includes(params.get('letter') ?? '') ? params.get('letter') : '',
        page: /^[1-9][0-9]{0,5}$/.test(params.get('page') ?? '') ? Number(params.get('page')) : 1,
    };
    let profiles = [];
    let listRequest = 0;
    let editor = null;
    let pending = null;

    const remember = () => {
        const next = new URLSearchParams(window.location.search);
        Object.entries(view).forEach(([key, value]) => {
            if (value === '' || (key === 'page' && value === 1)) next.delete(key); else next.set(key, String(value));
        });
        next.delete('npcTab');
        for (const key of [...next.keys()]) {
            if (bracketed.test(key) || key.startsWith('profile[') || key === 'actor') next.delete(key);
        }
        const selection = editor || pending;
        if (selection) next.set('npc', selection.id === null ? 'new' : String(selection.id)); else next.delete('npc');
        const query = next.toString();
        window.history.replaceState(null, '', window.location.pathname + (query ? '?' + query : ''));
    };
    const profileName = id => profiles.find(profile => String(profile.id) === String(id))?.name ?? (id ? String(id) : 'No Profile');
    const profileOption = profile => h('option', {value: String(profile.id), text: profile.name});

    // Keep an unlisted assignment visible without offering it as a new choice.
    const selectProfile = (control, id) => {
        control.querySelector('option[disabled]')?.remove();
        control.value = String(id ?? '');
        if (control.selectedIndex < 0 && id) {
            control.append(h('option', {value: String(id), text: String(id), disabled: true, selected: true}));
        }
    };
    const failure = (error, fallback) => (error?.unknown && error.status >= 500 ? fallback + ' The server did not confirm it; reload to check.' : error?.message || fallback);

    // ---- List ----

    // CHIM's profile picker: the profiles in pages of 50 by ID, read when it is first opened. A failed or inconsistent page
    // keeps the choices and the selection; a selection outside the page stays listed.
    const profilePicker = (() => {
        const PROFILES = 50;
        const details = $('[data-npc-profiles]');
        const summary = details.querySelector('summary');
        const select = filters.elements.profile;
        const note = details.querySelector('[role="status"]');
        const [previous, next, refresh] = ['prev', 'next', 'refresh'].map(name => details.querySelector('[data-' + name + ']'));
        let offset = 0;
        let total = 0;
        let reading = false;
        let loaded = false;
        const buttons = () => {
            previous.disabled = reading || offset === 0;
            next.disabled = reading || offset + PROFILES >= total;
            refresh.disabled = reading;
        };
        const nameOf = id => profiles.find(profile => String(profile.id) === String(id))?.name ?? 'Profile #' + id;
        const sync = () => {
            select.querySelector('[data-pinned]')?.remove();
            select.value = view.profile;
            if (view.profile && select.selectedIndex < 0) {
                select.append(h('option', {value: view.profile, text: nameOf(view.profile), selected: true, 'data-pinned': ''}));
            }
            summary.textContent = view.profile ? nameOf(view.profile) : 'All Profiles';
            details.classList.toggle('is-active', Boolean(view.profile));
        };
        const load = async (wantedOffset = 0, moved = false) => {
            if (reading) return;
            const pressed = details.contains(document.activeElement) ? document.activeElement : null;
            reading = true;
            buttons();
            note.textContent = 'Loading profile choices…';
            let last = null;
            try {
                const data = await api.json(url.edit('/profile') + '?' + new URLSearchParams({limit: String(PROFILES), offset: String(wantedOffset), order: 'id'}), {signal});
                if (!Number.isSafeInteger(data.total) || data.total < 0 || data.limit !== PROFILES || data.offset !== wantedOffset || !Array.isArray(data.items)
                    || data.items.length !== Math.min(PROFILES, Math.max(0, data.total - wantedOffset))
                    || data.items.some((item, index) => !validId(item?.id) || (index > 0 && Number(item.id) <= Number(data.items[index - 1].id)))) {
                    throw new Error('The profile choices could not be verified.');
                }
                if (data.total > 0 && wantedOffset >= data.total) {
                    // The page is gone because profiles were deleted: open the last one, once.
                    if (moved) throw new Error('Profile choices changed.');
                    last = Math.floor((data.total - 1) / PROFILES) * PROFILES;
                    return;
                }
                offset = wantedOffset;
                total = data.total;
                loaded = true;
                select.replaceChildren(h('option', {value: '', text: 'Any profile'}), ...data.items.map(item => h('option', {value: String(item.id),
                    text: typeof item.label === 'string' && item.label.trim() ? item.label.trim().replace(/\s+/g, ' ') + ' · #' + item.id : 'Unnamed Profile · #' + item.id})));
                sync();
                note.textContent = (total ? (offset + 1) + '–' + (offset + data.items.length) + ' of ' + total + ' profiles, by ID.' : 'There are no profiles.')
                    + (select.querySelector('[data-pinned]') ? ' Your selected profile is on another page.' : '');
            } catch (error) {
                if (error?.name !== 'AbortError') note.textContent = failure(error, 'The profiles could not be read.') + ' Your choices are kept. Refresh Profiles to retry.';
            } finally {
                reading = false;
                buttons();
                if (pressed && details.open && document.activeElement === document.body) (pressed.disabled ? summary : pressed).focus();
                if (last !== null) load(last, true);
            }
        };
        const close = focus => {
            if (!details.open) return;
            details.open = false;
            if (focus) summary.focus();
        };
        details.addEventListener('toggle', () => { if (details.open && !loaded) load(); });
        // On the page, because a button that is switched off while it reads drops the focus.
        document.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || !details.open || event.defaultPrevented) return;
            event.preventDefault();
            close(true);
        }, {signal});
        document.addEventListener('click', event => { if (!details.contains(event.target)) close(false); }, {signal});
        select.addEventListener('change', () => close(true));
        previous.addEventListener('click', () => load(Math.max(0, offset - PROFILES)));
        next.addEventListener('click', () => load(offset + PROFILES));
        refresh.addEventListener('click', () => load());
        return {sync};
    })();

    const syncFilters = () => {
        filters.elements.q.value = view.q;
        filters.elements.favorite.checked = view.favorite === '1';
        filters.elements.locked.checked = view.locked === '1';
        filters.elements.dynamic.checked = view.dynamic === '1';
        for (const name of ['recollections', 'greeting', 'created', 'object_npc']) filters.elements[name].checked = view[name] === '1';
        profilePicker.sync();
        filters.elements.search_all.checked = view.all === '1';
        clear.hidden = !(view.profile || view.favorite || view.dynamic || view.locked || view.recollections || view.greeting || view.created || view.object_npc || view.letter);
        const letter = (label, value) => {
            const active = view.letter === value;
            const button = h('button', {type: 'button', class: 'npcs-letter' + (active ? ' is-active' : ''), 'aria-pressed': active ? 'true' : 'false', text: label});
            button.addEventListener('click', () => { view.letter = value; view.page = 1; loadList(); });
            return button;
        };
        lettersBox.replaceChildren(letter('All', ''), ...LETTERS.map(value => letter(value, value)));
    };

    const base = (root.dataset.uiBase || '').replace(/\/ui\/?$/, '');
    const pageVersion = '?v=' + Date.now();

    // Only accept the local filenames and opaque IDs issued by NpcAdmin and PipVision.
    const portrait = (npc, initials) => {
        const {portrait: picture, portrait_media_id: media} = objectOf(npc.metadata);
        const sources = [];
        if (typeof picture === 'string' && /^profile\/[A-Za-z0-9_-]+\.(?:jpe?g|png|webp|gif)$/.test(picture)) {
            sources.push(base + '/data/pictures/' + picture + pageVersion);
        }
        if (typeof media === 'string' && /^media\/[a-f0-9]{64}$/.test(media)) sources.push(base + '/media.php/' + media);
        if (!initials) {
            const gender = String(npc.gender || '').trim().toLowerCase();
            const silhouette = ['female', 'f'].includes(gender) ? 'female' : ['male', 'm'].includes(gender) ? 'male' : 'unknown';
            sources.push(url.ui('/images/npc/portrait-' + silhouette + '.svg'));
        }

        const initial = Array.from(String(npc.npc_name || '').trim())[0]?.toUpperCase() || '?';
        const holder = h('span', {class: 'npcs-portrait', 'aria-hidden': 'true', text: initials || initial});
        if (!sources.length) return holder;
        const image = h('img', {alt: '', loading: 'lazy'});
        image.addEventListener('error', () => {
            if (sources.length) image.src = sources.shift();
            else image.remove();
        });
        image.addEventListener('load', () => { image.classList.add('is-loaded'); holder.replaceChildren(image); }, {once: true});
        holder.append(image);
        image.src = sources.shift();
        return holder;
    };

    const card = npc => {
        const detail = (label, value) => value ? h('span', {}, h('span', {class: 'synth-muted', text: label + ': '}), String(value)) : null;
        const open = h('button', {type: 'button', class: 'npcs-card-open', 'aria-label': 'Edit ' + npc.npc_name},
            h('span', {class: 'npcs-identity'}, h('span', {class: 'npcs-card-name', text: npc.npc_name}),
                h('span', {class: 'npcs-id', text: '#' + npc.id})),
            h('span', {class: 'npcs-flags'},
                isObjectNpc(npc) ? h('span', {class: 'synth-pill is-item', title: 'Item NPC', text: 'Item'}) : null,
                isPrivateObjectNpc(npc) ? h('span', {class: 'synth-pill is-private', title: 'Private Item NPC: only you hear it', text: 'Private'}) : null,
                Number(npc.lock_profile) === 1 ? h('span', {class: 'synth-pill is-warning', title: 'The game does not overwrite this NPC', text: 'Locked'}) : null,
                npc.dynamic_profile === 1 ? h('span', {class: 'synth-pill is-ok', title: 'Dynamic profile on for this NPC', text: 'Dynamic'}) : null),
            h('span', {class: 'npcs-card-row'},
                h('span', {class: 'npcs-card-meta'},
                    detail('Race', npc.race), detail('Gender', npc.gender), detail('Profile', profileName(npc.profile_id)),
                    detail('Voice', npc.voiceid || 'Not set'), detail('Occupation', npc.occupation),
                    h('span', {class: 'npcs-card-bio', text: String(npc.core || npc.npc_static_bio || 'No summary yet.').slice(0, 220)})),
                portrait(npc)));
        open.addEventListener('click', () => openEditor(npc.id));
        const favorite = Number(npc.npc_favorite) === 1;
        const star = h('button', {type: 'button', class: 'npcs-star' + (favorite ? ' is-active' : ''), 'aria-pressed': favorite ? 'true' : 'false',
            title: favorite ? 'Remove from favorites' : 'Add to favorites', 'aria-label': (favorite ? 'Remove ' : 'Add ') + npc.npc_name + (favorite ? ' from favorites' : ' to favorites'), text: favorite ? '★' : '☆'});
        star.addEventListener('click', async () => {
            star.disabled = true;
            try {
                await api.json(url.edit('/npc/' + npc.id), {method: 'PATCH', body: {npc_favorite: favorite ? 0 : 1}, purpose: api.EDIT, signal});
                toast(npc.npc_name + (favorite ? ' removed from favorites.' : ' added to favorites.'));
                loadList();
            } catch (error) {
                if (error?.name === 'AbortError') return;
                star.disabled = false;
                toast(failure(error, 'The favorite could not be saved.'), {kind: 'error'});
            }
        });
        return h('article', {class: 'npcs-card'}, open, star);
    };

    const pageButton = (label, target, pages, current, aria) => {
        const button = h('button', {type: 'button', class: 'btn-sm' + (current ? ' is-active' : ''), text: label, 'aria-label': aria,
            disabled: target < 1 || target > pages || current, 'aria-current': current ? 'page' : null});
        button.addEventListener('click', () => { view.page = target; loadList(); $('.npcs-filters')?.scrollIntoView({block: 'start'}); });
        return button;
    };

    const loadList = async (readSignal = signal) => {
        const request = ++listRequest;
        syncFilters();
        remember();
        root.setAttribute('aria-busy', 'true');
        const offset = (view.page - 1) * PAGE;
        const query = new URLSearchParams({limit: String(PAGE), offset: String(offset), order: 'npc_name'});
        if (view.q) query.set('q', view.q);
        if (view.profile) query.set('filter[profile_id]', view.profile);
        if (view.favorite) query.set('filter[npc_favorite]', '1');
        if (view.locked) query.set('filter[lock_profile]', '1');
        if (view.dynamic) query.set('filter[dynamic_profile]', '1');
        if (view.recollections) query.append('npc_own[]', 'recollections');
        if (view.greeting) query.append('npc_own[]', 'auto_greeting');
        if (view.created) query.set('npc_created', '1');
        if (view.object_npc) query.set('npc_object', '1');
        // Search All Text looks in every text column; unticked, the search matches the start of the name (it then
        // replaces the letter, which filters the same column).
        if (view.q && !view.all) query.delete('q');
        if (view.q && !view.all) query.set('prefix[npc_name]', view.q);
        else if (view.letter) query.set('prefix[npc_name]', view.letter);
        let data;
        try {
            data = await api.json(url.edit('/npc') + '?' + query.toString(), {signal: readSignal});
        } catch (error) {
            if (error?.name === 'AbortError' || request !== listRequest) return;
            root.removeAttribute('aria-busy');
            status(line, 'The NPCs could not be loaded: ' + failure(error, 'unknown error.'), 'error');
            return;
        }
        if (request !== listRequest) return;
        // Count and rows can change between queries. Keep recovery active until a complete page arrives.
        if (data.ok !== true || data.entity !== 'npc' || data.limit !== PAGE || data.offset !== offset
            || !Number.isSafeInteger(data.total) || data.total < 0 || !Array.isArray(data.items)
            || data.items.length !== Math.min(PAGE, Math.max(0, data.total - offset))
            || data.items.some(item => !validId(item?.id))
            || new Set(data.items.map(item => Number(item.id))).size !== data.items.length) {
            root.removeAttribute('aria-busy');
            status(line, 'The NPC list could not be verified.', 'error');
            return;
        }
        const total = data.total;
        const pages = Math.max(1, Math.ceil(total / PAGE));
        // A bookmarked page past the end opens the last page, once.
        if (view.page > pages && total > 0) { view.page = pages; return loadList(readSignal); }
        root.removeAttribute('aria-busy');
        const items = data.items;
        cards.replaceChildren(...items.map(card));
        const first = (view.page - 1) * PAGE + 1;
        // CHIM's status row: "Showing 1–48 of 120 NPCs · Page 1 of 3", First/Prev/numbers/Next/Last, then Reload NPCs.
        status(line, '');
        line.replaceChildren('Showing ', h('strong', {text: items.length ? first + '–' + (first + items.length - 1) : '0'}),
            ' of ', h('strong', {text: String(total)}), ' NPCs · Page ' + view.page + ' of ' + pages);
        empty.hidden = total > 0;
        pager.hidden = false;
        const start = Math.max(1, Math.min(view.page - 2, pages - 4));
        const numbers = [];
        for (let n = start; n <= Math.min(pages, start + 4); n++) numbers.push(pageButton(String(n), n, pages, n === view.page, 'Page ' + n));
        pager.replaceChildren(pageButton('First', view.page === 1 ? 0 : 1, pages, false, 'First page'), pageButton('Prev', view.page - 1, pages, false, 'Previous page'),
            ...numbers, pageButton('Next', view.page + 1, pages, false, 'Next page'), pageButton('Last', view.page === pages ? pages + 1 : pages, pages, false, 'Last page'));
        return true;
    };

    filters.addEventListener('submit', event => {
        event.preventDefault();
        view.q = filters.elements.q.value.trim().slice(0, 128);
        view.profile = filters.elements.profile.value;
        view.favorite = filters.elements.favorite.checked ? '1' : '';
        view.locked = filters.elements.locked.checked ? '1' : '';
        view.dynamic = filters.elements.dynamic.checked ? '1' : '';
        for (const name of ['recollections', 'greeting', 'created', 'object_npc']) view[name] = filters.elements[name].checked ? '1' : '';
        view.all = filters.elements.search_all.checked ? '1' : '';
        view.page = 1;
        loadList();
    });
    filters.addEventListener('change', event => {
        if (!event.target.name) return;
        if (event.target.name !== 'q' && (event.target.name !== 'search_all' || view.q)) filters.requestSubmit();
    });
    clear.addEventListener('click', () => {
        Object.assign(view, {profile: '', favorite: '', dynamic: '', locked: '', recollections: '', greeting: '', created: '', object_npc: '', letter: '', page: 1});
        loadList();
    });
    clear.setAttribute('role', 'button');
    clear.setAttribute('tabindex', '0');
    clear.addEventListener('keydown', event => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); clear.click(); } });

    // ---- Editor ----

    const TABS = [
        {key: 'general', icon: '🧭', label: 'General'},
        {key: 'roleplay', icon: '📖', label: 'Roleplay'},
        {key: 'relationships', icon: '🤝', label: 'Relationships'},
        {key: 'schedule', icon: '🕰', label: 'Schedule'},
        {key: 'tasks', icon: '📋', label: 'Tasks'},
        {key: 'life', icon: '🌍', label: 'Background Life'},
        {key: 'history', icon: '📜', label: 'History'},
        {key: 'info', icon: '🛠', label: 'Info'},
    ];
    const ITEM_TAB = {key: 'item', icon: '🏺', label: 'Item'};
    const ITEM_HIDDEN_TABS = new Set(['relationships', 'schedule', 'tasks', 'life']);
    const ITEM_SETTINGS = [
        {key: 'private', label: 'Private', note: 'Only you hear it. Other NPCs never know it exists.', fallback: false},
        {key: 'talk_while_carried', label: 'Talk while carried', note: 'When off, it only talks while it lies in the world, never from your inventory.', fallback: true},
    ];
    // Record columns by tab and group; kind: text (default), textarea, profile, flag (0/1 checkbox).
    const FIELDS = {
        general: [
            {group: 'Identity', name: 'npc_name', label: 'NPC Name', required: true, maxlength: 128, help: 'The name the game reports. Renaming an NPC the game registered can make it register again under its game name.'},
            {name: 'voiceid', label: 'Voice ID', maxlength: 256},
            {name: 'gender', label: 'Gender', maxlength: 64},
            {name: 'race', label: 'Race', maxlength: 128, help: 'Fallout race or species, such as Human, Ghoul, Synth or Super Mutant.'},
            {name: 'refid', label: 'Ref ID', maxlength: 16, help: 'The in-game reference id (hex).'},
            {group: 'Profile And Preferences', name: 'profile_id', label: 'Profile', kind: 'profile', help: 'Connectors and prompts this NPC uses. Lock the NPC so profile rules and the game keep this choice.'},
            {name: 'lock_profile', label: 'Lock This NPC', kind: 'flag', help: 'The game and profile rules do not overwrite a locked NPC.'},
            {name: 'npc_favorite', label: 'Favorite', kind: 'flag'},
            {group: 'Knowledge And Tags', name: 'worldknowledge_tags', label: 'World Knowledge Tags', help: 'Includes saved name, biography template, race and faction tags. Remove with ×. Type a tag and press Enter to add or restore it. Location tags vary by turn.'},
            {name: 'tags', label: 'Tags'},
            {group: 'Prompt', name: 'prompt_head', label: 'Prompt Head', kind: 'textarea', rows: 3, help: 'Only for this NPC: replaces the profile\'s prompt head. Empty uses the profile\'s.'},
        ],
        roleplay: [
            {group: 'Biography', name: 'core', label: 'Summary Bio', kind: 'textarea', rows: 4},
            {name: 'npc_static_bio', label: 'Backstory', kind: 'textarea', rows: 6, help: 'The dynamic profile never changes the backstory.'},
            {group: 'Character', name: 'appearance', label: 'Appearance', kind: 'textarea', rows: 3},
            {name: 'personality', label: 'Personality', kind: 'textarea', rows: 3},
            {name: 'occupation', label: 'Occupation', kind: 'textarea', rows: 2},
            {name: 'skills', label: 'Skills', kind: 'textarea', rows: 2},
            {name: 'goals', label: 'Goals', kind: 'textarea', rows: 3},
            {group: 'Public Profile', name: 'public_summary', label: 'Public Summary', kind: 'textarea', rows: 2, maxlength: 240, help: 'What everyone knows about this NPC. Other NPCs nearby see it when the player talks to them. Leave empty to share nothing.'},
            {name: 'public_appearance', label: 'Public Appearance', kind: 'textarea', rows: 3, maxlength: 480, help: 'How this NPC looks to others. Other NPCs nearby see it when the player talks to them. Leave empty to share nothing.'},
            {group: 'Speech And Expression', name: 'speechstyle', label: 'Speech Style', kind: 'textarea', rows: 2},
            {name: 'emote_moods', label: 'Emote Moods', kind: 'textarea', rows: 2},
        ],
    };
    const RECORD_FIELDS = Object.values(FIELDS).flat();

    const valueOf = (field, control) => {
        if (field.kind === 'flag') return control.checked ? 1 : 0;
        if (field.kind === 'profile') return control.value === '' ? null : Number(control.value);
        const text = control.value;
        return text.trim() === '' && !field.required ? null : text;
    };
    // Match the Fallout access names in synthWorldKnowledgeNormalizeAccessTag, including older templates.
    const knowledgeTag = raw => {
        const clean = value => value.replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '');
        const value = raw.trim().toLowerCase();
        const colon = value.indexOf(':');
        const key = clean(value);
        if (colon < 0) {
            const aliases = {solesurvivor: 'sole_survivor', caravaner: 'traveler', brotherhood: 'brotherhood_of_steel',
                brotherhood_of_steelf: 'brotherhood_of_steel', raiders: 'raider', supermutant: 'super_mutant',
                the_island: 'far_harbor', nukaworld: 'nuka_world'};
            return Object.hasOwn(aliases, key) ? aliases[key] : key;
        }
        const prefix = clean(value.slice(0, colon));
        const label = clean(value.slice(colon + 1));
        if (!prefix || !label) return '';
        const aliases = {'role:caravaner': 'traveler', 'role:military': 'soldier', 'faction:military': 'soldier',
            'faction:brotherhood': 'brotherhood_of_steel', 'faction:brotherhood_of_steelf': 'brotherhood_of_steel',
            'faction:raiders': 'raider', 'race:supermutant': 'super_mutant', 'place:the_island': 'far_harbor'};
        return aliases[prefix + ':' + label] ??
            (['person', 'region', 'community', 'place', 'faction', 'role', 'domain', 'race'].includes(prefix) ? knowledgeTag(label) : knowledgeTag(key));
    };

    // Only the original field participates in PATCH, exports and the save-in-flight comparison.
    const knowledgeEditor = (control, label) => {
        const chips = h('div', {class: 'npcs-knowledge-chips', role: 'list', 'aria-label': 'World Knowledge tags'});
        const hint = h('small', {role: 'status', id: control.id + '-status'});
        const add = h('input', {id: control.id + '-add', type: 'text', autocomplete: 'off', spellcheck: 'false',
            placeholder: 'Add a tag and press Enter', 'aria-describedby': control.id + '-help ' + hint.id});
        control.type = 'hidden';
        label.htmlFor = add.id;
        control.after(h('div', {class: 'npcs-knowledge'}, chips, add, hint));
        let inherited = new Set();
        let prewar = false;
        // Keep unrecognized legacy values intact when a different chip changes.
        const read = () => {
            const own = new Set(), removed = new Set(), other = [];
            for (const raw of control.value.split(',')) {
                const value = raw.trim();
                if (!value) continue;
                const tag = knowledgeTag(value.replace(/^!/, ''));
                if (!tag || tag.length > 101) other.push(value);
                else (value.startsWith('!') ? removed : own).add(tag);
            }
            return {own, removed, other};
        };
        const write = ({own, removed, other}) => {
            control.value = [...own, ...Array.from(removed, tag => '!' + tag), ...other].join(', ');
            render();
            control.dispatchEvent(new Event('input', {bubbles: true}));
        };
        const render = () => {
            chips.replaceChildren();
            add.disabled = prewar || control.disabled || control.readOnly;
            if (prewar) {
                chips.append(h('span', {role: 'listitem', text: 'Prewar only (actor identity)'}));
                return;
            }
            const {own, removed} = read();
            for (const tag of new Set([...inherited, ...own])) {
                if (removed.has(tag)) continue;
                const source = inherited.has(tag) ? 'Inherited' : 'Custom';
                const remove = h('button', {type: 'button', disabled: add.disabled, text: '×', 'aria-label': 'Remove tag ' + tag + ' (' + source + ')'});
                // Keep a pointer click from blurring the draft and replacing this button before click.
                remove.addEventListener('mousedown', event => event.preventDefault());
                remove.addEventListener('click', () => {
                    const state = read();
                    state.own.delete(tag);
                    if (inherited.has(tag)) state.removed.add(tag);
                    write(state);
                    add.focus();
                });
                chips.append(h('span', {role: 'listitem', title: source, class: inherited.has(tag) ? 'is-inherited' : ''},
                    h('span', {text: tag}), remove));
            }
            if (!chips.childElementCount) chips.append('No tags');
        };
        // Validate the complete paste before changing any part of the NPC draft.
        const commit = () => {
            if (add.disabled || !add.value.trim()) return true;
            const values = add.value.split(',').map(value => value.trim()).filter(Boolean);
            const tags = values.map(value => knowledgeTag(value.replace(/^!+/, '')));
            if (!tags.length || values.some(value => !/^!*[a-z0-9][a-z0-9_ :'-]*$/i.test(value))
                || tags.some(tag => !tag || tag.length > 101 || ['common', 'blocked'].includes(tag))) {
                hint.textContent = 'Use letters, digits, spaces or underscores. Maximum 101 characters per tag. Common and blocked are reserved.';
                add.setAttribute('aria-invalid', 'true');
                return false;
            }
            const state = read();
            let changed = false;
            for (const tag of tags) {
                if (state.removed.delete(tag)) changed = true;
                if (!inherited.has(tag) && !state.own.has(tag)) {
                    state.own.add(tag);
                    changed = true;
                }
            }
            add.value = '';
            if (changed) write(state);
            else refreshSave();
            return true;
        };
        add.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === 'Enter' || event.key === ',') {
                event.preventDefault();
                commit();
            } else if (event.key === 'Backspace' && !add.value && !event.repeat) {
                event.preventDefault();
                chips.querySelector('span:last-child > button')?.click();
            }
        });
        add.addEventListener('input', () => {
            hint.textContent = '';
            add.removeAttribute('aria-invalid');
        });
        add.addEventListener('blur', commit);
        return {add, commit, sync: record => {
            prewar = record.worldknowledge_prewar === true;
            inherited = new Set(Array.isArray(record.worldknowledge_inherited) ? record.worldknowledge_inherited : []);
            render();
        }};
    };

    const fieldControl = field => {
        const id = 'npc-field-' + field.name;
        let control;
        if (field.kind === 'flag') {
            control = h('input', {type: 'checkbox', id, name: field.name});
        } else if (field.kind === 'profile') {
            control = h('select', {id, name: field.name}, h('option', {value: '', text: 'No Profile'}),
                ...profiles.map(profileOption));
        } else if (field.kind === 'textarea') {
            control = h('textarea', {id, name: field.name, rows: field.rows || 3, maxlength: field.maxlength || null, spellcheck: 'true'});
        } else {
            control = h('input', {type: 'text', id, name: field.name, maxlength: field.maxlength || null, required: Boolean(field.required), autocomplete: 'off', spellcheck: 'false'});
        }
        // Keep the disclosure outside the label so tapping help never changes the field.
        const name = h('span', {class: 'npcs-row-name'},
            h('label', {for: id, text: field.label + (field.required ? ' *' : '')}));
        const node = h('div', {class: 'npcs-field npcs-row' + (field.kind === 'textarea' ? ' is-wide' : '')}, name, control);
        if (field.help) {
            const note = h('small', {class: 'synth-muted', id: id + '-help', hidden: true, text: field.help});
            const tip = h('button', {type: 'button', class: 'npcs-tip',
                'aria-label': 'Help for ' + field.label, 'aria-controls': note.id, 'aria-expanded': 'false'}, h('i', {text: 'i'}));
            control.setAttribute('aria-describedby', note.id);
            tip.addEventListener('click', () => {
                note.hidden = !note.hidden;
                tip.setAttribute('aria-expanded', String(!note.hidden));
            });
            name.prepend(tip);
            node.append(note);
        }
        if (field.kind === 'textarea' && field.maxlength) {
            // A live character count; fillForm sends a non-bubbling input event after loading the saved text.
            const count = h('small', {class: 'synth-muted', 'aria-live': 'polite'});
            const showCount = () => { count.textContent = control.value.length + ' / ' + field.maxlength + ' characters'; };
            control.addEventListener('input', showCount);
            showCount();
            node.append(count);
        }
        if (field.kind === 'profile') {
            const saved = h('small', {class: 'synth-muted'});
            const pendingChoice = h('small', {role: 'status'});
            node.append(saved, pendingChoice);
            // Only a confirmed record can change the shared profile destination.
            const showChoice = () => {
                const id = editor.record.profile_id;
                pendingChoice.textContent = control.value === String(id ?? '') ? ''
                    : control.value ? 'Unsaved choice #' + control.value : 'Unsaved choice: no profile';
            };
            control.addEventListener('change', showChoice);
            control.addEventListener('input', showChoice);
            return {control, node, showSaved: id => {
                // The two lists use different orders. Let Profiles verify even an unlisted ID.
                saved.replaceChildren(validId(id) ? h('a', {
                    href: url.ui('/configuration', {tab: 'profiles', profile: id}), target: '_blank', rel: 'noopener',
                    text: 'Open saved shared profile #' + id + ' (new tab)',
                }) : id == null ? 'No saved profile' : 'Saved profile unavailable');
                showChoice();
            }};
        }
        if (field.name === 'worldknowledge_tags') {
            return {control, node, knowledge: knowledgeEditor(control, name.querySelector('label'))};
        }
        return {control, node};
    };

    const tristate = (name, label, options) => h('select', {name, 'aria-label': label}, ...options.map(([value, text]) => h('option', {value, text})));
    const objectOf = value => (value && typeof value === 'object' && !Array.isArray(value) ? value : {});
    const isObjectNpc = record => record?.is_item_npc === true || record?.object_binding != null || objectOf(record?.metadata).object_npc === true;
    const isPrivateObjectNpc = record => isObjectNpc(record) && (record?.private_object === true || objectOf(record?.metadata).private === true);
    const itemSettingOn = (metadata, setting) => (setting.fallback ? metadata[setting.key] !== false : metadata[setting.key] === true);
    const switchValue = (record, key) => {
        const own = objectOf(record.extended_data)[key];
        // A stored empty Recollections counts as Off in the game; the others inherit.
        if (own === undefined || ((own === null || own === '') && key !== 'middle_term_enabled')) return '';
        return own === true || ['1', 'true', 't', 'on', 'yes'].includes(String(own).toLowerCase()) ? 'on' : 'off';
    };
    const when = value => { const d = new Date(String(value ?? '')); return Number.isNaN(d.getTime()) ? String(value ?? '') : d.toLocaleString(); };

    // The override controls of General: the NPC's own switches and the dynamic profile, explained by the settings read.
    const overrideBox = () => {
        const thoughts = tristate('private_thoughts', 'Private thoughts', [['', 'Inherit'], ['on', 'On'], ['off', 'Off']]);
        const recollections = tristate('recollections', 'Recollections', [['', 'Inherit'], ['on', 'On'], ['off', 'Off']]);
        const greeting = tristate('auto_greeting', 'Auto greeting', [['', 'Inherit'], ['on', 'On'], ['off', 'Off']]);
        const dynamic = tristate('dynamic_profile', 'Dynamic profile', [['', 'Inherit'], ['1', 'Yes'], ['0', 'No']]);
        const fieldBoxes = DYNAMIC_FIELDS.map(name => h('input', {type: 'checkbox', name: 'dynamic_field', value: name}));
        const notes = {thoughts: h('small', {class: 'synth-muted'}), recollections: h('small', {class: 'synth-muted'}), greeting: h('small', {class: 'synth-muted'}), dynamic: h('small', {class: 'synth-muted'}), fields: h('small', {class: 'synth-muted'}),
            refresh: h('small', {class: 'synth-muted', role: 'status'})};
        const refresh = h('button', {type: 'button', class: 'btn-sm', text: 'Update Now', disabled: true});
        refresh.addEventListener('click', requestRefresh);
        const musicPerformer = tristate('music_performer', 'Musician capability', [
            ['', 'Inherit'],
            ['auto', 'Follow Only musicians sing'],
            ['allow', 'Always'],
            ['deny', 'Never'],
        ]);
        const musicVoiceError = h('small', {class: 'synth-muted', role: 'alert', hidden: true, 'data-music-voice-error': ''});
        const musicVoice = h('input', {type: 'text', name: 'music_singing_voice', maxlength: 128, autocomplete: 'off', spellcheck: 'false',
            placeholder: 'Blank for original singer, or auto', 'aria-label': 'ElevenLabs singing voice'});
        const validateMusicVoice = () => {
            const ok = MUSIC_VOICE_RE.test(musicVoice.value.trim());
            musicVoice.setAttribute('aria-invalid', ok ? 'false' : 'true');
            musicVoiceError.textContent = ok ? '' : 'Use up to 128 letters, digits, hyphens, or underscores.';
            musicVoiceError.hidden = ok;
            return ok;
        };
        musicVoice.addEventListener('input', validateMusicVoice);
        const musicNode = h('fieldset', {class: 'npcs-group is-wide', 'data-music-settings': ''},
            h('legend', {text: 'Music & Singing'}),
            h('label', {class: 'npcs-field'}, h('span', {text: '🎵 Musician Capability'}), musicPerformer,
                h('small', {class: 'synth-muted', text: 'Override whether this NPC can perform songs. Inherit follows the profile, then Only musicians sing.'})),
            h('label', {class: 'npcs-field'}, h('span', {text: '🎙️ ElevenLabs Singing Voice'}), musicVoice,
                h('small', {class: 'synth-muted', text: 'Optional ElevenLabs voice ID for singing voice conversion (enter auto to use this NPC\'s saved ElevenLabs speech voice, or leave blank for the original singer). Requires Voice Conversion set to ElevenLabs on the active music preset; extra ElevenLabs charges apply.'}),
                musicVoiceError));
        const node = h('fieldset', {class: 'npcs-overrides npcs-group is-wide'}, h('legend', {text: 'Memory And Behaviour'}),
            h('label', {class: 'npcs-field'}, h('span', {text: '🧠 Recollections'}), recollections, notes.recollections),
            h('label', {class: 'npcs-field'}, h('span', {text: '👋 Auto Greeting'}), greeting, notes.greeting),
            h('label', {class: 'npcs-field'}, h('span', {text: '💭 Private Thoughts'}), thoughts, notes.thoughts),
            h('label', {class: 'npcs-field'}, h('span', {text: '♻️ Dynamic Profile'}), dynamic, notes.dynamic),
            h('fieldset', {class: 'npcs-field npcs-dynamic-fields'}, h('legend', {text: 'Dynamic Profile Fields'}),
                h('div', {class: 'npcs-checks'}, fieldBoxes.map(box => h('label', {class: 'npcs-check'}, box, h('span', {text: box.value})))), notes.fields),
            h('div', {class: 'npcs-field npcs-refresh'}, h('span', {text: 'Update The Dynamic Profile'}), h('div', {class: 'npcs-refresh-row'}, refresh, notes.refresh)));
        const homePlaceError = h('small', {class: 'synth-muted', role: 'alert', hidden: true, 'data-home-place-error': ''});
        const homePlace = h('input', {type: 'text', name: 'bgl_npc_home', maxlength: 128, autocomplete: 'off',
            placeholder: 'Search Commonwealth locations…', 'aria-label': 'Home Place', 'data-home-place': ''});
        let homePicker = null;
        const homeNode = h('fieldset', {class: 'npcs-group is-wide'},
            h('legend', {text: 'Background Life · Home Place'}),
            h('label', {class: 'npcs-field'},
                h('span', {text: 'Home Place'}),
                homePlace,
                h('small', {text: 'Choose a known place from the Fallout 4 location catalog. Leave blank for no set home.'}),
                homePlaceError));
        ensureLocationPicker().then(pickerApi => {
            if (!pickerApi || !homePlace.isConnected) return;
            homePicker = pickerApi.attach(homePlace, {endpoint: url.root('/locations/catalog')});
        });
        const resolveHomePlace = async () => {
            const raw = homePlace.value.trim();
            homePlaceError.textContent = '';
            homePlaceError.hidden = true;
            homePlace.setAttribute('aria-invalid', 'false');
            if (!raw) return true;
            if (!homePicker) return true;
            const resolved = await homePicker.resolve(raw);
            if (!resolved.ok) return true;
            if (!resolved.name) {
                homePlace.setAttribute('aria-invalid', 'true');
                homePlaceError.textContent = 'Choose a location from the catalog list (unknown place names are not allowed).';
                homePlaceError.hidden = false;
                return false;
            }
            homePlace.value = resolved.name;
            return true;
        };
        homePlace.addEventListener('input', () => {
            homePlaceError.hidden = true;
            homePlace.setAttribute('aria-invalid', 'false');
        });
        const encounterBoxes = {};
        const encounterNode = h('fieldset', {class: 'npcs-group is-wide', 'data-bgl-encounter-rules': ''},
            h('legend', {text: 'Background Life · Encounter Rules'}),
            h('p', {class: 'synth-muted', text: 'Both NPCs must allow combat. Starting a fight also requires drive actions. Lethal outcomes apply strictly to this NPC as victim, and loot lets this NPC take items after winning. All four rules are per-NPC only and default off.'}));
        for (const rule of BGL_ENCOUNTER_RULES) {
            const id = 'npc-bgl-' + rule.key.toLowerCase();
            const noteId = id + '-note';
            const box = h('input', {type: 'checkbox', role: 'switch', id, name: 'bgl_' + rule.key.toLowerCase(), 'data-bgl-encounter-rule': rule.key, 'aria-describedby': noteId});
            const note = h('small', {class: 'synth-muted', id: noteId, text: rule.note});
            encounterNode.append(h('div', {class: 'npcs-field npcs-row', 'data-bgl-encounter-row': rule.key},
                h('span', {class: 'npcs-row-name'}, h('label', {for: id, text: rule.label})),
                box,
                note));
            encounterBoxes[rule.key] = box;
        }
        return {node, musicNode, homeNode, encounterNode, encounterBoxes, thoughts, recollections, greeting, dynamic, fieldBoxes, musicPerformer, musicVoice, validateMusicVoice, homePlace, resolveHomePlace, notes, refresh};
    };

    // Update now (P13b): POST /edit/npc/{id}/profile-refresh wakes the game, which refreshes this NPC's dynamic profile
    // at once while the NPC is near the player. The button follows the saved record and the settings read.
    const explainRefresh = () => {
        const {overrides, record, settings, id} = editor;
        const reason = id === null ? 'Save the NPC first.'
            : !record.actor_identity_id ? 'Available once the game has registered this NPC.'
                : settings && !settings.dynamic_profile.value ? 'The dynamic profile is off for this NPC.' : '';
        overrides.refresh.disabled = reason !== '';
        overrides.notes.refresh.textContent = reason || 'Asks the game to update this NPC now instead of at its next timed refresh. The NPC must be near the player.';
    };

    async function requestRefresh() {
        if (!editor || editor.id === null) return;
        const current = editor;
        current.overrides.refresh.disabled = true;
        current.overrides.notes.refresh.textContent = 'Sending…';
        try {
            const answer = await api.json(url.edit('/npc/' + current.id + '/profile-refresh'), {method: 'POST', body: {}, purpose: api.EDIT, signal});
            if (editor !== current) return;
            current.overrides.notes.refresh.textContent = answer.woken
                ? 'Sent to the game. The profile updates in a few seconds while the NPC is near the player.'
                : 'Queued. The game\'s wake-up channel is not running, so the NPC updates at its next timed refresh (within 10 minutes).';
        } catch (error) {
            if (error?.name === 'AbortError' || editor !== current) return;
            current.overrides.notes.refresh.textContent = failure(error, 'The update could not be requested.');
        } finally {
            if (editor === current) current.overrides.refresh.disabled = false;
        }
    }

    const explainOverrides = () => {
        explainRefresh();
        const {overrides, settings} = editor;
        if (!settings) {
            const text = editor.id === null ? 'Saved with the NPC. Inherit follows its profile, then Global Settings.' : 'What Inherit means could not be read.';
            [overrides.notes.thoughts, overrides.notes.recollections, overrides.notes.greeting, overrides.notes.dynamic, overrides.notes.fields].forEach(note => { note.textContent = text; });
            return;
        }
        const inherits = setting => ' Inherit: ' + (setting.inherited.value ? 'on' : 'off') + ' (from ' + (SOURCES[setting.inherited.source] || setting.inherited.source) + ').';
        overrides.notes.thoughts.textContent = 'Asks for a short unspoken thought with eligible lines; only this NPC reads it back later.' + inherits(settings.private_thoughts);
        overrides.notes.recollections.textContent = 'Keeps a running summary of what this NPC lately remembers, refreshed in the background from its memories.' + inherits(settings.recollections);
        overrides.notes.greeting.textContent = 'Lets this NPC greet you when you meet again at least one game day after you last spoke. Off keeps it quiet even when its profile is on.' + inherits(settings.auto_greeting);
        const dyn = settings.dynamic_profile;
        overrides.notes.dynamic.textContent = 'Yes updates the ticked fields from what this NPC lived and keeps a short "recent developments" note. '
            + 'Now ' + (dyn.value ? 'on' : 'off') + ' (from ' + (SOURCES[dyn.source] || dyn.source) + ').';
        const fields = settings.dynamic_profile_fields;
        overrides.notes.fields.textContent = 'Pick one to three. None ticked uses the profile\'s: '
            + (fields.source === 'profile' && fields.value.length ? fields.value.join(', ') : fields.source === 'profile' ? 'none set' : 'see the profile') + '.';
    };

    // Send only changed overrides. Chat and PipVision may have updated the same JSON columns since opening.
    const changes = () => {
        if (!editor) return {};
        const out = {};
        for (const field of RECORD_FIELDS) {
            const control = editor.controls[field.name];
            // A missing or truncated profile list must not turn an untouched assignment into "No Profile".
            if (field.kind === 'profile' && (control.selectedIndex < 0 || control.value === String(editor.record[field.name] ?? ''))) continue;
            const value = valueOf(field, control);
            const before = field.kind === 'flag' ? (Number(editor.record[field.name]) === 1 ? 1 : 0) : editor.record[field.name] ?? null;
            // Optional text reads back as null even when the stored field is blank.
            if (value === null && field.kind !== 'profile' && typeof before === 'string' && !before.trim()) continue;
            if (value !== before) out[field.name] = value;
        }
        const {overrides, record} = editor;
        const dynamic = overrides.dynamic.value === '' ? null : Number(overrides.dynamic.value);
        if (dynamic !== (record.dynamic_profile ?? null)) out.dynamic_profile = dynamic;

        for (const [name, key, field] of OWN_SWITCHES) {
            if (overrides[name].value === switchValue(record, key)) continue;
            const enabled = overrides[name].value === '' ? null : overrides[name].value === 'on';
            if (editor.id === null) out.extended_data = {...out.extended_data, [key]: enabled};
            else out[field] = enabled;
        }

        const savedMeta = objectOf(record.metadata);
        let itemChanged = false;
        if (editor.itemSettings) {
            for (const setting of ITEM_SETTINGS) {
                if (editor.itemSettings[setting.key].checked !== itemSettingOn(savedMeta, setting)) {
                    itemChanged = true;
                    break;
                }
            }
        }

        const fields = savedMeta.DYNAMIC_PROFILE_FIELDS;
        const ticked = overrides.fieldBoxes.filter(box => box.checked).map(box => box.value);
        const dynamicFieldsChanged = overrides.fieldBoxes.some(box => box.checked !== (Array.isArray(fields) && fields.includes(box.value)));
        const savedPerformer = MUSIC_PERFORMER_VALUES.includes(savedMeta[MUSIC_PERFORMER]) ? savedMeta[MUSIC_PERFORMER] : '';
        const nextPerformer = overrides.musicPerformer.value;
        const performerChanged = nextPerformer !== savedPerformer;
        const savedVoice = typeof savedMeta[MUSIC_SINGING_VOICE] === 'string' ? savedMeta[MUSIC_SINGING_VOICE].trim() : '';
        const nextVoice = overrides.musicVoice.value.trim();
        const voiceChanged = nextVoice !== savedVoice;
        const savedHome = typeof savedMeta[BGL_NPC_HOME] === 'string' ? savedMeta[BGL_NPC_HOME].trim() : '';
        const nextHome = overrides.homePlace.value.trim();
        const homeChanged = nextHome !== savedHome;
        const encounterChanged = BGL_ENCOUNTER_RULES.some(rule => overrides.encounterBoxes[rule.key].checked !== bglEncounterRuleOn(savedMeta, rule.key));
        const musicChanged = performerChanged || voiceChanged || homeChanged || encounterChanged;
        if (editor.id === null) {
            const initialMeta = {};
            if (ticked.length) initialMeta.DYNAMIC_PROFILE_FIELDS = ticked;
            if (nextPerformer) initialMeta[MUSIC_PERFORMER] = nextPerformer;
            if (nextVoice) initialMeta[MUSIC_SINGING_VOICE] = nextVoice;
            if (nextHome) initialMeta[BGL_NPC_HOME] = nextHome;
            for (const rule of BGL_ENCOUNTER_RULES) {
                if (overrides.encounterBoxes[rule.key].checked) initialMeta[rule.key] = true;
            }
            if (Object.keys(initialMeta).length) out.metadata = initialMeta;
        } else if (itemChanged || musicChanged) {
            const nextMeta = {...savedMeta};
            if (itemChanged) {
                for (const setting of ITEM_SETTINGS) {
                    const checked = editor.itemSettings[setting.key].checked;
                    if (checked === itemSettingOn(savedMeta, setting)) {
                        if (Object.hasOwn(savedMeta, setting.key)) nextMeta[setting.key] = savedMeta[setting.key];
                        else delete nextMeta[setting.key];
                    } else {
                        nextMeta[setting.key] = checked;
                    }
                }
            }
            if (dynamicFieldsChanged) {
                if (ticked.length) nextMeta.DYNAMIC_PROFILE_FIELDS = ticked;
                else delete nextMeta.DYNAMIC_PROFILE_FIELDS;
            }
            if (performerChanged) {
                if (nextPerformer) nextMeta[MUSIC_PERFORMER] = nextPerformer;
                else delete nextMeta[MUSIC_PERFORMER];
            }
            if (voiceChanged) {
                if (nextVoice) nextMeta[MUSIC_SINGING_VOICE] = nextVoice;
                else delete nextMeta[MUSIC_SINGING_VOICE];
            }
            if (homeChanged) {
                if (nextHome) nextMeta[BGL_NPC_HOME] = nextHome;
                else delete nextMeta[BGL_NPC_HOME];
            }
            if (encounterChanged) {
                for (const rule of BGL_ENCOUNTER_RULES) {
                    if (overrides.encounterBoxes[rule.key].checked) nextMeta[rule.key] = true;
                    else delete nextMeta[rule.key];
                }
            }
            out.metadata = nextMeta;
        } else if (dynamicFieldsChanged) {
            out.dynamic_profile_fields = ticked;
        }
        return out;
    };
    const families = {
        RPG_COMMENTS_COMPANION_CHANCE: 'After-fight comments',
        RPG_COMMENTS_QUEST_CHANCE: 'Quest comments',
    };
    const percentage = value => Number.isInteger(value) && value >= 0 && value <= 100;
    const versioned = item => typeof item?.revision === 'string' && /^[a-f0-9]{64}$/.test(item.revision)
        && Object.hasOwn(item, 'metadata') && Object.hasOwn(item, 'extended_data');
    const chanceDirty = () => Boolean(editor?.chanceDraft?.size);

    // Keep the raw draft across biography saves and conflict reads. Absence and explicit zero differ.
    const showChances = () => {
        const current = editor;
        const {record, panels} = current;
        const drafts = current.chanceDraft ??= new Map();
        const box = h('fieldset', {class: 'npcs-group', 'data-comment-chances': ''},
            h('legend', {text: 'Unprompted Speech'}));
        panels.general.querySelector('[data-comment-chances]')?.remove();
        panels.general.lastElementChild.append(box);
        if (current.id === null) {
            box.append('New NPCs inherit comment chances. Save the NPC first to set percentages.');
            return;
        }
        const metadata = objectOf(record.metadata);
        const extended = objectOf(record.extended_data);
        const save = h('button', {type: 'button', text: 'Save Chances'});
        const reload = h('button', {type: 'button', text: 'Reload Chances'});
        const note = h('small', {role: 'status'});
        const rows = [];
        box.append(h('small', {text: 'For eligible companion fights and quest updates only. Blank inherits. Zero turns comments off. Save chances separately.'}));
        for (const [key, label] of Object.entries(families)) {
            const shadow = Object.hasOwn(extended, key);
            const own = Object.hasOwn(metadata, key);
            const before = own && percentage(metadata[key]) ? String(metadata[key]) : '';
            const locked = shadow || !versioned(record);
            const value = shadow ? extended[key] : own ? metadata[key] : undefined;
            const input = h('input', {type: 'text', inputmode: 'numeric', placeholder: 'Inherit',
                'aria-label': label + ' (%)', disabled: locked});
            const track = h('input', {type: 'range', min: 0, max: 100, step: 1, 'aria-label': label, disabled: locked});
            const hint = h('small', {class: 'synth-muted'});
            const ticks = h('div', {class: 'npcs-refresh-row npcs-frequency'});
            if (shadow && drafts.has(key)) {
                const discard = h('button', {type: 'button', text: 'Discard Blocked Edit'});
                discard.addEventListener('click', () => {
                    drafts.delete(key);
                    showChances();
                    refreshSave();
                });
                ticks.append(discard);
            }
            input.value = shadow ? (percentage(value) ? String(value) : '') : drafts.get(key) ?? (percentage(value) ? before : '');
            // A blank exact input has no inherited percentage to plot.
            const paint = () => {
                const raw = input.value;
                const valid = raw === '' || /^(0|[1-9][0-9]?|100)$/.test(raw);
                input.setAttribute('aria-invalid', String(!valid));
                track.value = valid && raw ? raw : '0';
                track.setAttribute('aria-valuetext', !valid ? 'Invalid' : raw ? raw + '%' : 'Inherit');
                const saved = percentage(value) ? value + '%' : shadow || own ? 'invalid value' : 'Inherit';
                hint.textContent = shadow ? 'Extended data overrides this setting (' + saved + ').'
                    : !valid ? 'Enter a whole percentage from 0 to 100.' : 'Saved here — ' + saved;
                if (shadow && drafts.has(key)) hint.textContent += ' Pending edit blocked (' + (drafts.get(key) || 'Inherit') + ').';
            };
            // Only deliberate edits enter the PATCH.
            const edit = raw => {
                if (locked || current.busy) return;
                input.value = raw;
                if (raw === before && (!own || percentage(value))) drafts.delete(key);
                else drafts.set(key, raw);
                paint();
                refreshSave();
            };
            input.addEventListener('input', () => edit(input.value));
            input.addEventListener('keydown', event => {
                if (event.key === 'Enter') event.preventDefault();
            });
            track.addEventListener('input', () => edit(track.value));
            for (const [word, raw] of [['Never', '0'], ['Rare', '5'], ['Sometimes', '25'], ['Often', '50'], ['Always', '100'], ['Inherit', '']]) {
                const button = h('button', {type: 'button', class: 'btn-sm', disabled: locked, text: word,
                    'aria-label': label + ' · ' + word + (raw ? ' ' + raw + '%' : '')});
                button.addEventListener('click', () => edit(raw));
                ticks.append(button);
            }
            paint();
            rows.push({key, input, shadow});
            box.append(h('div', {class: 'npcs-field is-wide'}, h('span', {text: label}),
                h('div', {class: 'npcs-percent'}, track, input, '%'), ticks, hint));
        }
        const reset = h('button', {type: 'button', text: 'Discard Chance Edits'});
        reset.addEventListener('click', () => {
            drafts.clear();
            showChances();
            refreshSave();
        });
        box.append(h('div', {class: 'npcs-refresh-row'}, save, reload, reset), note);
        current.refreshChances = other => {
            const invalid = rows.some(({input}) => input.getAttribute('aria-invalid') === 'true');
            const blocked = rows.some(({key, shadow}) => shadow && drafts.has(key));
            box.disabled = current.busy;
            reset.disabled = !drafts.size;
            reload.disabled = other;
            save.disabled = !drafts.size || other || invalid || blocked || current.recheck || !versioned(record);
            note.textContent = other ? 'Save other changes first.'
                : current.recheck || !versioned(record) ? 'Reload chances before saving. Check saved values against your draft.'
                : blocked ? 'Discard blocked edits before saving.' : '';
        };
        save.addEventListener('click', () => updateChances(false));
        reload.addEventListener('click', () => updateChances(true));
    };

    // A lost response may have committed. Only a fresh read and explicit review permit another write.
    // An empty PHP map can be []. Only stored, untouched columns may also be null.
    const chanceMap = value => value !== null && typeof value === 'object' && (!Array.isArray(value) || !value.length);

    async function updateChances(read) {
        const current = editor;
        if (!current || current.busy || diaryDirty() || biographyDirty()) return;
        const {id, record, chanceDraft} = current;
        const body = {expected_revision: record.revision, comment_chances: {}};
        for (const [key, raw] of chanceDraft) body.comment_chances[key] = raw === '' ? {clear: true} : Number(raw);
        current.busy = true;
        tabsBox.inert = panelsBox.inert = more.inert = true;
        refreshSave();
        status(editorLine, read ? 'Reloading…' : 'Saving chances…');
        try {
            const answer = await api.json(url.edit('/npc/' + id), read ? {signal} : {method: 'PATCH', body, purpose: api.EDIT, signal});
            if (editor !== current) return;
            const item = answer.item;
            if (answer.ok !== true || Object.keys(answer).length !== 2 || !validId(item?.id) || Number(item.id) !== id
                || !versioned(item) || (!chanceMap(item.metadata) && !(read && item.metadata === null))
                || (item.extended_data !== null && !chanceMap(item.extended_data))
                || (!read && item.revision === record.revision)) throw new Error();
            const metadata = objectOf(item.metadata);
            const extended = objectOf(item.extended_data);
            for (const [key, raw] of chanceDraft) {
                const matched = raw === '' ? !Object.hasOwn(metadata, key)
                    : Object.hasOwn(metadata, key) && percentage(metadata[key]) && String(metadata[key]) === raw;
                if (matched && !Object.hasOwn(extended, key)) chanceDraft.delete(key);
            }
            current.record = item;
            current.recheck = !read && chanceDraft.size > 0;
            fillForm();
            // Rebuild Info lazily without starting unrelated consent reads here.
            current.panels.info.querySelector('[data-info]').replaceChildren();
            const message = read ? 'Chances reloaded.' : 'Chances saved.';
            status(editorLine, current.recheck ? 'Save not confirmed. Reload chances before trying again.'
                : chanceDraft.size ? 'Review the remaining chance edits before saving.' : message);
        } catch (error) {
            if (editor !== current || signal.aborted) return;
            current.recheck = true;
            status(editorLine, error?.status === 409 ? 'The NPC changed. Reload chances to review your draft.'
                : 'Chances could not be confirmed. Reload chances to check your draft.', 'error');
        } finally {
            if (editor === current) {
                current.busy = false;
                tabsBox.inert = panelsBox.inert = more.inert = false;
                refreshSave();
            }
        }
    }

    const biographyDirty = () => Boolean(editor?.knowledge.add.value.trim()) || Object.keys(changes()).length > 0;
    const diaryDirty = () => Boolean(Object.keys(editor?.diaryDraft ?? {}).length);
    const dirty = () => diaryDirty() || chanceDirty() || biographyDirty();
    const draft = $('[data-draft]');
    const refreshSave = () => {
        if (!editor) return;
        const changed = biographyDirty();
        editor.refreshChances?.(changed || diaryDirty());
        editor.refreshDiary?.(changed || chanceDirty());
        saveButton.disabled = editor.busy || editor.createUnknown || diaryDirty() || !changed;
        draft.textContent = diaryDirty() ? 'Unsaved diary settings on Info' : chanceDirty() ? 'Unsaved chances on General' : changed ? 'Unsaved changes' : 'No unsaved changes';
    };

    // Apply server normalization only to fields that still match the submitted draft.
    const controlValue = control => control.type === 'checkbox' ? control.checked : control.value;
    const renderSentimentSeeds = () => {
        const host = editor?.panels?.relationships?.querySelector('[data-sentiment-seeds]');
        if (!host) return;
        host.replaceChildren();
        const doc = editor.record?.sentiments;
        const targets = doc && typeof doc === 'object' && !Array.isArray(doc)
            && doc.targets && typeof doc.targets === 'object' && !Array.isArray(doc.targets)
            ? Object.entries(doc.targets)
            : [];
        if (!targets.length) return;
        const text = value => typeof value === 'string' ? value.trim() : '';
        const list = h('ul', {class: 'npcs-seed-list'});
        for (const [name, target] of targets) {
            if (!target || typeof target !== 'object' || Array.isArray(target)) continue;
            const head = h('div', {class: 'npcs-seed-head'},
                h('strong', {text: name}),
                h('span', {class: 'npcs-seed-badge', text: target.kind === 'group' ? 'Group' : 'NPC'})
            );
            if (text(target.relation)) {
                head.append(h('span', {class: 'npcs-seed-relation', text: text(target.relation)}));
            }
            const labels = (Array.isArray(target.evidence) ? target.evidence : [])
                .map(rec => text(rec?.type))
                .filter(Boolean);
            for (const label of labels) {
                head.append(h('span', {class: 'npcs-seed-label', text: label}));
            }
            const feelings = Object.entries(target.vector ?? {})
                .filter(([, score]) => Number.isInteger(score) && score > 0)
                .sort((left, right) => right[1] - left[1]);
            const item = h('li', {class: 'npcs-seed-item'}, head);
            if (feelings.length) {
                item.append(h('div', {
                    class: 'npcs-seed-feelings synth-muted',
                    text: feelings.map(([feeling, score]) => feeling + ' ' + score).join(' · '),
                }));
            }
            if (text(target.note)) {
                item.append(h('p', {class: 'npcs-seed-note', text: text(target.note)}));
            }
            for (const [key, heading] of [['best', 'Best'], ['worst', 'Worst']]) {
                if (text(target[key])) {
                    item.append(h('p', {class: 'npcs-seed-extra synth-muted'},
                        h('strong', {text: heading + ': '}),
                        document.createTextNode(text(target[key]))));
                }
            }
            list.append(item);
        }
        if (!list.childElementCount) return;
        const view = h('details', {class: 'npcs-sentiment-seeds npcs-section'},
            h('summary', {text: 'Sentiment Seeds (' + list.childElementCount + ')'}),
            h('p', {class: 'synth-muted', text: 'Starting feelings from the biography. Read only; not used in dialogue yet.'}),
            list);
        host.append(view);
    };

    const fillForm = submitted => {
        showChances();
        renderSentimentSeeds();
        const changed = control => submitted && controlValue(control) !== submitted.get(control);
        const {record, controls, overrides} = editor;
        for (const field of RECORD_FIELDS) {
            const control = controls[field.name];
            if (changed(control)) continue;
            if (field.kind === 'flag') control.checked = Number(record[field.name]) === 1;
            else if (field.kind === 'profile') selectProfile(control, record[field.name]);
            else control.value = record[field.name] === null || record[field.name] === undefined ? '' : String(record[field.name]);
            if (field.maxlength && field.kind === 'textarea') control.dispatchEvent(new Event('input'));
        }
        editor.knowledge.sync(record);
        editor.showSavedProfile(record.profile_id);
        for (const [name, key] of OWN_SWITCHES) if (!changed(overrides[name])) overrides[name].value = switchValue(record, key);
        if (!changed(overrides.dynamic)) overrides.dynamic.value = record.dynamic_profile === null || record.dynamic_profile === undefined ? '' : String(record.dynamic_profile ? 1 : 0);
        const metaForMusic = objectOf(record.metadata);
        const fields = metaForMusic.DYNAMIC_PROFILE_FIELDS;
        overrides.fieldBoxes.forEach(box => { if (!changed(box)) box.checked = Array.isArray(fields) && fields.includes(box.value); });
        if (!changed(overrides.musicPerformer)) {
            overrides.musicPerformer.value = MUSIC_PERFORMER_VALUES.includes(metaForMusic[MUSIC_PERFORMER]) ? metaForMusic[MUSIC_PERFORMER] : '';
        }
        if (!changed(overrides.musicVoice)) {
            overrides.musicVoice.value = typeof metaForMusic[MUSIC_SINGING_VOICE] === 'string' ? metaForMusic[MUSIC_SINGING_VOICE] : '';
            overrides.validateMusicVoice();
        }
        if (!changed(overrides.homePlace)) {
            overrides.homePlace.value = typeof metaForMusic[BGL_NPC_HOME] === 'string' ? metaForMusic[BGL_NPC_HOME] : '';
        }
        for (const rule of BGL_ENCOUNTER_RULES) {
            const box = overrides.encounterBoxes[rule.key];
            if (!changed(box)) box.checked = bglEncounterRuleOn(metaForMusic, rule.key);
        }
        if (editor.itemSettings) {
            const meta = objectOf(record.metadata);
            for (const setting of ITEM_SETTINGS) {
                const box = editor.itemSettings[setting.key];
                if (!changed(box)) box.checked = itemSettingOn(meta, setting);
            }
        }
        editorTitle.replaceChildren(portrait(record), h('span', {},
            editor.id === null ? 'New NPC' : h('small', {text: 'Edit NPC'}),
            editor.id === null ? null : record.npc_name || 'NPC ' + editor.id));
        refreshSave();
    };

    const selectTab = (key, focus, persist = true) => {
        if (!editor.tabs.some(entry => entry.key === key)) key = 'general';
        editor.tab = key;
        tabsBox.querySelectorAll('[role="tab"]').forEach(tab => {
            const on = tab.dataset.tab === key;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
            if (on && focus) tab.focus();
        });
        panelsBox.querySelectorAll('[role="tabpanel"]').forEach(panel => { panel.hidden = panel.dataset.panel !== key; });
        if (persist) {
            try { window.localStorage.setItem('synth.npcs.tab', key); } catch { /* storage blocked: General next time */ }
        }
        if (key === 'info') {
            if (editor.id !== null && !editor.panels.info.querySelector('[data-info]').hasChildNodes()) fillInfo();
            loadObservations();
        }
        if (key === 'history') loadHistory();
        if (key === 'relationships') loadRelationships();
        if (key === 'schedule') loadSchedule();
        if (key === 'tasks') loadTasks();
    };

    const buildEditor = (itemNpc = false) => {
        const controls = {};
        let showSavedProfile;
        const panels = {};
        const tabList = itemNpc ? [TABS[0], ITEM_TAB, ...TABS.slice(1)] : TABS;
        const visibleTabs = tabList.filter(tab => !(itemNpc && ITEM_HIDDEN_TABS.has(tab.key)));
        tabsBox.replaceChildren(...visibleTabs.map(tab => {
            const button = h('button', {type: 'button', role: 'tab', id: 'npc-tab-' + tab.key, 'data-tab': tab.key, 'aria-controls': 'npc-panel-' + tab.key},
                h('span', {'aria-hidden': 'true', text: tab.icon}), tab.label);
            button.addEventListener('click', () => selectTab(tab.key, false));
            return button;
        }));
        panelsBox.replaceChildren(...tabList.map(tab => {
            const panel = h('section', {role: 'tabpanel', id: 'npc-panel-' + tab.key, 'data-panel': tab.key, 'aria-labelledby': 'npc-tab-' + tab.key, class: 'npcs-panel', hidden: true});
            panels[tab.key] = panel;
            return panel;
        }));
        let itemSettings = null;
        if (itemNpc && panels.item) {
            itemSettings = {};
            const group = h('fieldset', {class: 'npcs-group is-wide', 'data-item-settings': ''},
                h('legend', {text: 'Item Settings'}),
                h('p', {class: 'synth-muted', text: 'Settings for this talking item. Saved changes reach the game straight away.'}));
            for (const setting of ITEM_SETTINGS) {
                const id = 'npc-item-' + setting.key;
                const noteId = id + '-note';
                const box = h('input', {type: 'checkbox', role: 'switch', id, name: 'item_' + setting.key, 'aria-describedby': noteId});
                const note = h('small', {class: 'synth-muted', id: noteId, text: setting.note});
                const row = h('div', {class: 'npcs-field npcs-row', 'data-npc-item-setting': setting.key},
                    h('span', {class: 'npcs-row-name'}, h('label', {for: id, text: setting.label})),
                    box,
                    note);
                group.append(row);
                itemSettings[setting.key] = box;
            }
            panels.item.append(group);
        }
        const overrides = overrideBox();
        let knowledge;
        // A group starts at its first field. Keep one control per column across tab switches.
        for (const [tab, fields] of Object.entries(FIELDS)) {
            let group;
            for (const field of fields) {
                if (!group || field.group) {
                    group = h('fieldset', {class: 'npcs-group is-wide'}, h('legend', {text: field.group || field.label}));
                    panels[tab].append(group);
                }
                const {control, node, showSaved, knowledge: tags} = fieldControl(field);
                if (tags) knowledge = tags;
                if (showSaved) showSavedProfile = showSaved;
                controls[field.name] = control;
                group.append(node);
            }
        }
        const identity = h('div', {class: 'npcs-column'}, ...panels.general.children);
        panels.general.append(identity, h('div', {class: 'npcs-column'}, overrides.node, overrides.musicNode));
        panels.relationships.append(
            h('div', {class: 'npcs-sentiments npcs-section is-wide', 'data-sentiments-host': ''}),
            h('div', {class: 'npcs-sentiment-seeds-host is-wide', 'data-sentiment-seeds': ''}),
            h('div', {class: 'npcs-authored npcs-section is-wide', 'data-authored': ''})
        );
        panels.schedule.append(h('div', {class: 'npcs-section is-wide', 'data-schedule': ''}));
        panels.tasks.append(h('div', {class: 'npcs-section is-wide', 'data-tasks': ''}));
        panels.life.append(overrides.homeNode, overrides.encounterNode);
        panels.history.append(h('div', {class: 'npcs-section is-wide', 'data-revisions': ''}));
        panels.history.append(h('section', {class: 'npcs-section is-wide'},
            h('h3', {class: 'npcs-subhead', text: 'Snapshots'}),
            h('div', {class: 'npcs-history-tools'}, h('button', {type: 'button', 'data-editor-report': '', text: 'Evolution Report'}),
                h('small', {class: 'synth-muted', text: 'Asks the Memory summary connector how this NPC changed across its snapshots.'})),
            h('div', {'data-history': ''})));
        panels.info.append(h('div', {class: 'is-wide', 'data-info': ''}));
        return {controls, panels, overrides, showSavedProfile, knowledge, itemSettings, tabs: visibleTabs, itemNpc};
    };

    // Refresh on each visit. A save, another visit or a different editor invalidates the pending read.
    const loadObservations = async () => {
        const current = editor;
        const {record, panels} = current;
        const box = panels.info.querySelector('[data-observations]');
        if (!box) return;
        const body = h('div', {text: 'Reading observations…'});
        box.replaceChildren(h('h3', {class: 'npcs-subhead', text: 'Last Observed In Game'}), body);
        try {
            const {observation} = await api.json(url.edit('/npc/' + record.id + '/observations'), {signal});
            if (current !== editor || !body.isConnected) return;
            if (!observation || observation.actor_id !== String(record.actor_identity_id)) {
                body.textContent = 'No matching direct conversation in the latest load.';
                return;
            }
            const stamp = at => new Date(at).toLocaleString();
            const facts = Object.entries(observation.facts);
            const rows = facts.map(([label, fact]) => [
                h('dt', {text: label}),
                h('dd', {}, label === 'Items' && fact.value.includes(' × ')
                    ? h('details', {}, h('summary', {text: 'Show Items'}), h('pre', {class: 'npcs-json', text: fact.value}))
                    : h('span', {text: fact.value}),
                !fact.earlier ? null : h('small', {class: 'synth-muted', text: ' · Earlier reading ' + stamp(fact.earlier)}))
            ]);
            body.replaceChildren(
                h('p', {class: 'synth-muted', text: 'Latest addressed snapshot ' + stamp(observation.latest)
                    + '. Based on up to eight snapshots from this load. Missing readings are unknown.'}),
                h('dl', {class: 'npcs-info'}, rows));
        } catch (error) {
            if (error?.name !== 'AbortError') body.textContent = 'Game observations unavailable.';
        }
    };

    const fillInfo = () => {
        const {record, panels} = editor;
        const rows = [['NPC id', record.id], ['Actor identity', record.actor_identity_id], ['Playthrough scope', record.scope_playthrough_id],
            ['Last updated (game time)', record.gamets_last_updated], ['Change hash', record.md5]];
        panels.info.querySelector('[data-info]').replaceChildren(
            h('section', {class: 'npcs-section'},
                h('h3', {class: 'npcs-subhead', text: 'Registration And Stored Data'}),
                h('dl', {class: 'npcs-info'}, rows.map(([label, value]) => [h('dt', {text: label}), h('dd', {class: 'synth-mono', text: value === null || value === undefined || value === '' ? '—' : String(value)})])),
                h('p', {class: 'synth-muted', text: 'Set by the game registration path; read only. Metadata and extended data hold the overrides set on General.'}),
                h('details', {}, h('summary', {text: 'Metadata'}), h('pre', {class: 'npcs-json', 'data-npc-metadata': '', text: JSON.stringify(record.metadata ?? null, null, 2)})),
                h('details', {}, h('summary', {text: 'Extended Data'}), h('pre', {class: 'npcs-json', text: JSON.stringify(record.extended_data ?? null, null, 2)}))),
            record.id && record.actor_identity_id ? h('section', {class: 'npcs-section', 'data-observations': ''}) : null,
            record.id && record.actor_identity_id ? gameActions(record) : null,
            record.id ? diaryConsent(record) : null);
    };

    // In game: Visit moves the player to the NPC, Bring here moves the NPC to the player and keeps its place, Send back
    // returns it there; Say a line has it speak one fixed line. The server answers fixed states; an unconfirmed move or line
    // is reported as unknown and never sent again by itself.
    const gameActions = record => {
        const name = (record.npc_name || '').trim() || 'The NPC';
        const note = h('small', {class: 'synth-muted', role: 'status',
            text: 'Needs the loaded flat Fallout 4 game, not paused, with this NPC in the playthrough.'});
        const moves = [['visit', 'Visit'], ['teleport', 'Bring here'], ['return', 'Send back']].map(([action, label]) => {
            const button = h('button', {type: 'button', class: 'btn-sm', text: label});
            button.addEventListener('click', () => send('/travel', {action}, answer => ({
                done: action === 'visit' ? 'You are now with ' + name + '.'
                    : action === 'teleport' ? name + ' was brought to you. Send back returns them to where they stood.'
                        : name + ' was sent back.',
                blocked: 'The game refused the move now: a menu, combat, a scene, a quest, a companion or a wait holds the player or the NPC.',
                no_return: name + ' has no kept place to go back to. Bring here keeps one; loading a save forgets it.',
                full: '16 NPCs already have a kept place. Send one of them back first.',
                unavailable: 'The game did not confirm the move. It may or may not have happened; check in game before trying again.',
            })[answer.state]));
            return button;
        });
        const text = h('textarea', {rows: 2, maxlength: 500, 'aria-label': 'Line to say', placeholder: 'A line for ' + name + ' to say'});
        const say = h('button', {type: 'button', class: 'btn-sm', text: 'Say'});
        say.addEventListener('click', () => {
            const line = text.value.trim();
            if (!line) { note.textContent = 'Type a line first.'; return; }
            send('/say', {text: line}, answer => ({
                sent: 'Sent. ' + name + ' says it with their voice and it is written to the event log.',
                not_sent: 'The game did not take the line. ' + name + ' must be loaded near you and SYNTH idle.',
                unavailable: 'The game did not confirm the line. It may or may not be said.',
            })[answer.state]);
        });
        const controls = [...moves, say];
        async function send(path, body, explain) {
            const current = editor;
            controls.forEach(button => { button.disabled = true; });
            note.textContent = 'Sending to the game…';
            try {
                const answer = await api.json(url.edit('/npc/' + record.id + path), {method: 'POST', body, purpose: api.EDIT, signal});
                if (editor === current) note.textContent = explain(answer) || 'The game answered.';
            } catch (error) {
                if (error?.name !== 'AbortError' && editor === current) note.textContent = failure(error, 'The game could not be asked.');
            } finally {
                controls.forEach(button => { button.disabled = false; });
            }
        }
        return h('section', {class: 'npcs-section'},
            h('h3', {class: 'npcs-subhead', text: 'In Game'}),
            h('div', {class: 'npcs-refresh-row'}, ...moves),
            h('label', {class: 'npcs-field'}, h('span', {text: 'Say A Line'}), text),
            h('div', {class: 'npcs-refresh-row'}, say, note));
    };

    // An approval request can outlive its Info panel or even the NPC editor.
    const pendingApprovals = new Set();
    const diaryKeys = ['auto_diary_enabled', 'auto_diary_wait_enabled'];
    const diaryRevision = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
    const diaryValues = ['inherit', 'on', 'off'];
    const resolved = (choice, inherited) => choice === 'inherit' ? inherited : choice === 'on';

    // The settings read joins both rows. Never pair its profile revision with another NPC read.
    const diaryBasis = (id, record, snapshot) => {
        if (!validId(id) || !validId(record?.id) || Number(record.id) !== id || !versioned(record)
            || snapshot?.npc_id !== id || snapshot.revision !== record.revision
            || ![0, 1, '0', '1', false, true].includes(record.lock_profile)
            || snapshot.lock_profile !== Boolean(Number(record.lock_profile))) return null;
        if (record.profile_id === null) {
            if (snapshot.profile_id !== null || snapshot.profile_revision !== null) return null;
        } else if (!validId(record.profile_id) || snapshot.profile_id !== Number(record.profile_id)
            || !diaryRevision(snapshot.profile_revision)) return null;
        return diaryKeys.every(key => {
            const value = snapshot[key];
            return diaryValues.includes(value?.override) && typeof value.inherited === 'boolean'
                && (snapshot.profile_id !== null || !value.inherited)
                && value.effective === resolved(value.override, value.inherited);
        }) ? snapshot : null;
    };

    // Check the untouched sibling too. A profile-only edit can change inheritance without changing the NPC.
    const confirmsDiary = (before, edits, receipt, fresh) => {
        const saved = receipt?.diary_overrides;
        return receipt?.ok === true && receipt.changed === true && saved?.npc_id === before.npc_id
            && saved.lock_profile === false && !fresh.lock_profile && saved.revision === fresh.revision
            && fresh.revision !== before.revision && ['profile_id', 'profile_revision'].every(key =>
                saved[key] === before[key] && fresh[key] === before[key])
            && diaryKeys.every(key => saved[key]?.override === (edits[key] ?? before[key].override)
                && fresh[key].override === saved[key].override && saved[key].inherited === before[key].inherited
                && fresh[key].inherited === saved[key].inherited && fresh[key].effective === saved[key].effective);
    };

    async function updateDiary(current, basis, write) {
        if (editor !== current || current.busy || chanceDirty() || biographyDirty()) return;
        const {id, diaryDraft: edits} = current;
        const path = url.edit('/npc/' + id);
        const timeout = () => AbortSignal.any([signal, AbortSignal.timeout(15000)]);
        current.busy = true;
        tabsBox.inert = panelsBox.inert = more.inert = true;
        refreshSave();
        status(editorLine, write ? 'Saving diary settings…' : 'Checking saved diary settings…');
        let receipt;
        try {
            if (write) {
                const body = {expected_revision: basis.revision, expected_profile_id: basis.profile_id,
                    expected_profile_revision: basis.profile_revision, diary_overrides: edits};
                receipt = await api.json(path, {method: 'PATCH', body, purpose: api.EDIT, signal: timeout()}).catch(() => null);
                if (editor !== current || signal.aborted) return;
            }
            const [row, read] = await Promise.all([api.json(path, {signal: timeout()}), api.json(path + '/settings', {signal: timeout()})]);
            if (editor !== current || signal.aborted) return;
            const fresh = diaryBasis(id, row.item, read.settings?.diary_overrides);
            if (!fresh || row.ok !== true || read.ok !== true || read.npc_id !== id) throw new Error();
            if (!read.settings.private_thoughts?.inherited || !read.settings.recollections?.inherited || !read.settings.auto_greeting?.inherited || !read.settings.dynamic_profile
                || !read.settings.dynamic_profile_fields) throw new Error();
            const confirmed = write && confirmsDiary(basis, edits, receipt, fresh);
            current.record = row.item;
            current.settings = {...read.settings, relationships: read.relationships};
            current.diaryReview = write && !confirmed;
            if (confirmed) current.diaryDraft = {};
            else if (!write) {
                for (const key of diaryKeys) if (edits[key] === fresh[key].override) delete edits[key];
            }
            fillForm();
            explainOverrides();
            status(editorLine, confirmed ? 'Diary settings saved and verified.' : write
                ? 'Save unconfirmed. Compare your draft with saved values, then reload before saving again.'
                : 'Reloaded. Matching choices cleared from the draft. Review remaining changes.');
        } catch {
            if (editor !== current || signal.aborted) return;
            current.diaryReview = true;
            if (current.settings) current.settings.diary_overrides = null;
            status(editorLine, 'Could not verify diary settings. Reload before saving.', 'error');
        } finally {
            if (editor === current && !signal.aborted) {
                current.busy = false;
                tabsBox.inert = panelsBox.inert = more.inert = false;
                fillInfo();
                if (!current.panels.info.hidden) loadObservations();
                refreshSave();
                current.panels.info.querySelector('[data-diary-reload]').focus();
            }
        }
    }

    const diaryConsent = record => {
        const current = editor;
        const npcId = current.id;
        const basis = diaryBasis(npcId, record, current.settings?.diary_overrides);
        const edits = current.diaryDraft ??= {};
        const controls = [];
        const box = h('fieldset', {class: 'npcs-consent', 'data-diary-settings': ''},
            h('legend', {text: 'Automatic Diaries'}),
            h('small', {text: 'Sleep needs Auto Diary, and a wait in your party both switches. An NPC near you but not in your party also needs Nearby Waits & Sleeps in Settings or its profile. Inherit uses the assigned profile or Off by default.'}));
        const state = value => value ? 'On' : 'Off';
        const title = value => value[0].toUpperCase() + value.slice(1);
        diaryKeys.forEach((key, index) => {
            const name = index ? 'Auto Diary on wait' : 'Auto Diary';
            const saved = basis?.[key];
            const select = h('select', {'aria-label': name}, diaryValues.map(value => h('option', {value, text: title(value)})));
            select.value = edits[key] ?? saved?.override ?? '';
            controls.push(select);
            select.addEventListener('change', () => {
                if (select.disabled || !diaryValues.includes(select.value)) return;
                if (select.value === saved.override) delete edits[key];
                else edits[key] = select.value;
                refreshSave();
            });
            box.append(h('label', {class: 'npcs-field'}, h('span', {text: name}), select,
                h('small', {text: saved ? 'Saved ' + title(saved.override) + ' · Inherited ' + state(saved.inherited)
                    + ' · Effective ' + state(saved.effective) : 'Saved value unavailable'})));
        });
        const note = h('small', {role: 'status'});
        const save = h('button', {type: 'button', text: 'Save Diary Settings'});
        const reload = h('button', {type: 'button', 'data-diary-reload': '', text: 'Reload Diary Settings'});
        const discard = h('button', {type: 'button', text: 'Discard Diary Edits'});
        const destinations = new Map();
        current.refreshDiary = other => {
            // Keep approval controls inert even when their status arrives during a General save.
            box.disabled = current.busy;
            const pending = pendingApprovals.has(npcId);
            const approval = pending ? 'Updating destination approval…'
                : destinations.size !== 3 ? 'All approval statuses are required. Reload if unavailable.'
                : new Set(destinations.values()).size > 1
                    ? 'Diary destinations differ. Reload before saving.' : '';
            const reason = !basis ? 'Settings unavailable or outdated. Reload or check server support.'
                : basis.lock_profile ? 'NPC locked. Unlock and save on General first.'
                : current.diaryReview ? 'Save unconfirmed. Reload to compare your draft.'
                : other ? 'Resolve other edits first, or discard diary edits to save them.' : '';
            controls.forEach(select => { select.disabled = current.busy || Boolean(reason); });
            reload.disabled = current.busy || other || pending;
            discard.disabled = current.busy || !diaryDirty();
            save.disabled = current.busy || Boolean(reason) || Boolean(approval) || !diaryDirty();
            note.textContent = reason || approval;
        };
        save.addEventListener('click', () => {
            if (box.isConnected && !save.disabled) updateDiary(current, basis, true);
        });
        reload.addEventListener('click', () => {
            if (box.isConnected && !reload.disabled) updateDiary(current, basis, false);
        });
        discard.addEventListener('click', () => {
            controls.forEach((select, i) => {
                delete edits[diaryKeys[i]];
                select.value = basis?.[diaryKeys[i]].override ?? '';
            });
            refreshSave();
        });
        const call = async (path, body) => {
            try {
                const response = await fetch(url.root('/diary/wait-consent' + path), {method: 'POST', credentials: 'same-origin', cache: 'no-store', signal,
                    headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-Synth-Request': 'wait-consent'}, body: JSON.stringify(body)});
                return response.ok ? await response.json() : null;
            } catch {
                return null;
            }
        };
        const row = (scope, label) => {
            const toggle = h('input', {type: 'checkbox', disabled: true, 'aria-label': 'Consent to automatic diaries ' + label.toLowerCase()});
            const note = h('small', {class: 'synth-muted', text: 'Loading…'});
            let fingerprint = '';
            const show = answer => {
                if (editor !== current || !box.isConnected || pendingApprovals.has(npcId)) return;
                if (answer?.ok !== true || answer.npc_id !== npcId || answer.scope !== scope
                    || typeof answer.granted !== 'boolean' || !(answer.connector === null
                        ? !answer.granted && answer.consent_fingerprint === null
                        : validId(answer.connector?.id) && diaryRevision(answer.consent_fingerprint))) {
                    note.textContent = 'Consent status unavailable.';
                    toggle.disabled = true;
                    toggle.checked = false;
                    return;
                }
                destinations.set(scope, answer.connector ? Number(answer.connector.id) + '/' + answer.consent_fingerprint : null);
                refreshSave();
                fingerprint = answer.consent_fingerprint || '';
                toggle.checked = answer.granted === true;
                toggle.disabled = !answer.connector;
                const c = answer.connector;
                note.textContent = !c ? 'No diary destination available.' : 'Destination — ' + (c.label || 'connector ' + c.id) + ' (' + [c.driver, c.model, c.host].filter(Boolean).join(', ')
                    + '). Fingerprint ' + String(fingerprint).slice(0, 12) + '…' + (answer.granted ? (answer.granted_via === 'upgrade' ? ' Kept on by the upgrade.' : ' Granted.') : ' Not granted.');
            };
            if (!pendingApprovals.has(npcId)) call('', {npc_id: npcId, scope}).then(show);
            toggle.addEventListener('change', async () => {
                if (editor !== current || current.busy || toggle.disabled || !box.isConnected) return;
                pendingApprovals.add(npcId);
                box.querySelectorAll('input[type=checkbox]').forEach(input => { input.disabled = true; });
                refreshSave();
                const body = toggle.checked ? {npc_id: npcId, scope, consent: true, consent_fingerprint: fingerprint} : {npc_id: npcId, scope};
                const answer = await call(toggle.checked ? '/grant' : '/revoke', body);
                pendingApprovals.delete(npcId);
                if (signal.aborted || editor?.id !== npcId) return;
                // All scopes use the same destination. Reread them even if the response was lost.
                const active = editor.panels.info.querySelector('[data-diary-settings]');
                if (active) active.replaceWith(diaryConsent(editor.record));
                if (!answer?.ok) status(editorLine, 'Approval change unconfirmed. Check the refreshed statuses.', 'error');
            });
            return h('label', {class: 'npcs-field npcs-check'}, toggle, h('span', {text: label}), note);
        };
        box.append(h('strong', {text: 'Destination Approvals'}),
            h('small', {text: 'Approval changes apply immediately. Saving switches never grants or revokes approval. Turning On may allow future diaries under an existing approval. Turning Off leaves approval in place.'}),
            row('party_wait', 'Wait (in your party)'), row('nearby_wait', 'Wait (near you)'), row('nearby_sleep', 'Sleep (near you)'),
            h('small', {class: 'synth-muted', text: 'Review the destination again after a name, profile or connector change.'}),
            note, save, reload, discard);
        current.refreshDiary(chanceDirty() || biographyDirty());
        return box;
    };

    // ---- R13c: export, import, history restore, pictures and the bulk actions ----

    const csrf = root.dataset.csrf || '';
    const HISTORY_MARKER = '_synth_history_source';
    const COPIED = ['npc_favorite', 'lock_profile', 'prompt_head', 'npc_static_bio', 'worldknowledge_tags', 'emote_moods', 'personality',
        'occupation', 'appearance', 'skills', 'speechstyle', 'goals', 'voiceid', 'gender', 'race', 'dynamic_profile', 'base', 'core', 'tags'];
    const asObject = value => {
        if (value && typeof value === 'object' && !Array.isArray(value)) return {...value};
        try { const parsed = JSON.parse(String(value ?? '')); return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {}; } catch { return {}; }
    };
    const withoutMarker = value => { const data = asObject(value); delete data[HISTORY_MARKER]; return data; };
    const post = (path, body) => api.json(url.root('/npcs' + path), {method: 'POST', purpose: api.EDIT, body: {...body, csrf_token: csrf}, signal});
    const download = (name, text) => {
        const link = h('a', {href: URL.createObjectURL(new Blob([text], {type: 'application/json'})), download: name});
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };

    // The classic export file (export_version 1.0): the copied columns plus metadata and extended_data as objects.
    $('[data-editor-export]').addEventListener('click', () => {
        if (!editor || editor.id === null) { status(editorLine, 'Save the NPC before exporting it.', 'error'); return; }
        const record = editor.record;
        const data = {export_version: '1.0', export_date: new Date().toISOString(), npc_name: record.npc_name ?? ''};
        COPIED.forEach(column => { data[column] = record[column] ?? (column === 'dynamic_profile' ? null : ''); });
        data.npc_favorite = record.npc_favorite ? 1 : 0;
        data.lock_profile = record.lock_profile ? 1 : 0;
        data.metadata = Object.keys(asObject(record.metadata)).length ? asObject(record.metadata) : null;
        data.extended_data = Object.keys(withoutMarker(record.extended_data)).length ? withoutMarker(record.extended_data) : null;
        download(String(record.npc_name || 'npc').toLowerCase().replace(/[^a-z0-9_-]+/g, '_') + '_export.json', JSON.stringify(data, null, 4));
    });

    // Imports and snapshots cannot supply comment chances or NPC diary overrides.
    const omitProtectedSettings = body => {
        for (const column of ['metadata', 'extended_data']) {
            const data = body[column];
            if (!data || typeof data !== 'object' || Array.isArray(data)) continue;
            body[column] = {...data};
            for (const key of Object.keys(families)) delete body[column][key];
            if (column === 'extended_data') {
                delete body[column].auto_diary_enabled;
                delete body[column].auto_diary_wait_enabled;
            }
        }
        return body;
    };

    // An export file as edit API columns. Sentiment seeds stay server-set.
    const importBody = file => {
        const body = {};
        COPIED.filter(column => column in file).forEach(column => { body[column] = file[column]; });
        if (file.metadata && typeof file.metadata === 'object') body.metadata = file.metadata;
        const extended = file.extended_data && typeof file.extended_data === 'object' ? withoutMarker(file.extended_data) : null;
        if (extended) body.extended_data = {...extended};
        return omitProtectedSettings(body);
    };
    const readFile = async input => {
        const chosen = input.files[0];
        input.value = '';
        if (!chosen) return null;
        if (chosen.size > 1048576) throw new Error('The file is larger than 1 MiB.');
        const parsed = JSON.parse(await chosen.text());
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) throw new Error('The file is not an NPC export.');
        return parsed;
    };
    root.querySelector('[data-npc-import]')?.addEventListener('change', async event => {
        if (bulk.open) return;
        editing++;
        try {
            const file = await readFile(event.target);
            if (!file) return;
            const name = window.prompt('Comment chances are skipped. Auto Diary inherits profile settings. Name of the new NPC:', String(file.npc_name ?? '').trim());
            if (name === null || !name.trim()) return;
            const answer = await api.json(url.edit('/npc'), {method: 'POST', body: {...importBody(file), npc_name: name.trim()}, purpose: api.EDIT, signal});
            toast(name.trim() + ' imported.');
            await loadList();
            openEditor((answer.item ?? answer).id);
        } catch (error) {
            if (error?.name !== 'AbortError') toast(failure(error, 'The NPC could not be imported.'), {kind: 'error'});
        } finally { editing--; }
    });
    $('[data-editor-import]').addEventListener('change', async event => {
        if (!editor || editor.id === null) { event.target.value = ''; status(editorLine, 'Save the NPC before importing into it.', 'error'); return; }
        const current = editor;
        if (current.busy) { event.target.value = ''; return; }
        const record = current.record;
        try {
            const file = await readFile(event.target);
            if (!file || editor !== current || current.record !== record || current.busy) return;
            if (dirty()) { status(editorLine, 'Save or discard your changes before importing.', 'error'); return; }
            if (!window.confirm('Replace this NPC\'s biography with the file? Its name, comment chances and Auto Diary overrides stay.')) return;
            const body = importBody(file);
            // Legacy expertise joins the background once; skills stay clear (the classic import's rule).
            if (typeof body.skills === 'string' && body.skills.trim()) {
                const background = String(body.npc_static_bio ?? editor.record.npc_static_bio ?? '').trim();
                const expertise = body.skills.trim();
                body.npc_static_bio = background.includes(expertise) ? background : (background ? background + '\n\n' : '') + 'Expertise: ' + expertise;
                body.skills = '';
            }
            await saveChanges(body, true);
        } catch (error) {
            if (editor === current && current.record === record && !current.busy && error?.name !== 'AbortError') status(editorLine, failure(error, 'The file could not be imported.'), 'error');
        }
    });

    // Restore: copies one snapshot's columns back over the NPC (refused while the NPC is locked, as before).
    const restoreButton = item => {
        const button = h('button', {type: 'button', class: 'btn-sm', text: 'Restore This Snapshot'});
        button.addEventListener('click', async () => {
            if (!editor || editor.id === null) return;
            if (editor.busy || dirty()) { status(editorLine, 'Save or discard edits before restoring.', 'error'); return; }
            if (editor.record.lock_profile) { status(editorLine, 'Unlock the NPC before restoring a snapshot.', 'error'); return; }
            if (!window.confirm('Copy this snapshot back over the NPC? Comment chances and Auto Diary overrides stay.')) return;
            const body = {};
            ['npc_name', 'profile_id', 'gender', 'race', 'voiceid', 'refid', 'core', 'base', 'npc_static_bio', 'personality',
                'occupation', 'appearance', 'skills', 'speechstyle', 'goals', 'worldknowledge_tags', 'emote_moods', 'prompt_head', 'tags']
                .filter(column => column in item).forEach(column => { body[column] = item[column] ?? ''; });
            body.dynamic_profile = item.dynamic_profile ? 1 : 0;
            if ('metadata' in item) body.metadata = item.metadata;
            if ('extended_data' in item) body.extended_data = withoutMarker(item.extended_data);
            omitProtectedSettings(body);
            button.disabled = true;
            try {
                await api.json(url.edit('/npc/' + editor.id), {method: 'PATCH', body, purpose: api.EDIT, signal});
                toast('Snapshot restored.');
                const id = editor.id;
                editor?.sentimentsHandle?.dispose?.();
                editor = null;
                dialog.close();
                await loadList();
                openEditor(id);
            } catch (error) {
                button.disabled = false;
                if (error?.name !== 'AbortError') status(editorLine, failure(error, 'The snapshot could not be restored.'), 'error');
            }
        });
        return button;
    };

    // Picture: one of the image gallery's pictures becomes the NPC's portrait.
    const pictures = $('[data-pictures]');
    const frameNpcDialog = (dlg, closeSel, closeFn, readOnly = false) => {
        if (!dlg) return;
        dlg.querySelector('.npcs-editor-head')?.classList.add('synth-dialog-head');
        const headClose = dlg.querySelector('.npcs-editor-head ' + closeSel);
        if (headClose) {
            headClose.classList.add('synth-dialog-close');
            headClose.textContent = '×';
            headClose.setAttribute('aria-label', 'Close');
        }
        dlg.querySelector('.npcs-editor-actions')?.classList.add('synth-dialog-foot');
        if (readOnly && !dlg.querySelector('.synth-dialog-foot')) {
            const footClose = h('button', {type: 'button', text: 'Close'});
            footClose.addEventListener('click', closeFn);
            dlg.append(h('div', {class: 'synth-dialog-foot'}, footClose));
        }
    };
    frameNpcDialog(pictures, '[data-pictures-close]', () => pictures.close(), true);
    const aiDlg = $('[data-ai]');
    const hypnosisDlg = $('[data-hypnosis]');
    const reportDlg = $('[data-report]');
    frameNpcDialog(aiDlg, '[data-ai-close]', () => aiDlg.close());
    frameNpcDialog(hypnosisDlg, '[data-hypnosis-close]', () => hypnosisDlg.close());
    frameNpcDialog(reportDlg, '[data-report-close]', () => reportDlg.close(), true);
    $('[data-pictures-close]').addEventListener('click', () => pictures.close());
    $('[data-editor-picture]').addEventListener('click', async () => {
        if (!editor || editor.id === null) { status(editorLine, 'Save the NPC before choosing its picture.', 'error'); return; }
        const id = editor.id;
        const grid = $('[data-pictures-grid]');
        const pictureLine = $('[data-pictures-status]');
        grid.replaceChildren();
        status(pictureLine, 'Loading the gallery…');
        // The Picture button is hidden once More closes. Return to its visible summary.
        more.querySelector('summary').focus({preventScroll: true});
        pictures.showModal();
        try {
            const data = await api.json(url.root('/npcs/pictures'), {signal});
            status(pictureLine, data.pictures.length ? '' : 'The image gallery is empty. Add pictures in the image gallery first.');
            grid.replaceChildren(...data.pictures.map(picture => {
                const button = h('button', {type: 'button', class: 'npcs-picture', title: picture.name},
                    h('img', {src: base + '/data/pictures/gallery/' + picture.path.split('/').map(encodeURIComponent).join('/'), alt: picture.name, loading: 'lazy'}));
                button.addEventListener('click', async () => {
                    button.disabled = true;
                    try {
                        const result = await post('/' + id + '/picture', {source: picture.path});
                        // Mirror the server's selection without resetting unsaved edits.
                        if (editor?.id === id) {
                            editor.record.metadata = {...objectOf(editor.record.metadata), portrait: result.portrait};
                            delete editor.record.metadata.portrait_media_id;
                            editorTitle.querySelector('.npcs-portrait')?.replaceWith(portrait(editor.record));
                            const metadata = $('[data-npc-metadata]');
                            if (metadata) metadata.textContent = JSON.stringify(editor.record.metadata, null, 2);
                        }
                        pictures.close();
                        toast('Picture set.');
                        loadList();
                    } catch (error) {
                        button.disabled = false;
                        if (error?.name !== 'AbortError') status(pictureLine, failure(error, 'The picture could not be set.'), 'error');
                    }
                });
                return button;
            }));
        } catch (error) {
            if (error?.name !== 'AbortError') status(pictureLine, failure(error, 'The gallery could not be read.'), 'error');
        }
    });

    // Bulk actions use a separate modal. Only a complete review for these exact choices can authorize Apply.
    const bulk = $('[data-bulk]');
    const bulkLine = $('[data-bulk-status]');
    const choices = $('[data-bulk-options]');
    const from = $('[data-bulk-source]');
    const to = $('[data-bulk-target]');
    const locked = $('[data-bulk-locked]');
    const preview = $('[data-bulk-preview]');
    const review = $('[data-bulk-review]');
    const names = $('[data-bulk-list]');
    const word = $('[data-bulk-word]');
    const apply = $('[data-bulk-apply]');
    const retry = $('[data-bulk-retry]');
    const closeBulk = $('[data-bulk-close]');
    const operation = () => choices.querySelector('input[name=operation]:checked').value;
    const words = {'switch-profile': 'Switch', unlock: 'Unlock', delete: 'Delete'};
    const optionsFor = action => action === 'switch-profile'
        ? {source_profile_id: Number(from.value), target_profile_id: Number(to.value), include_locked: locked.checked} : {};
    const competing = () => editing || editor || pending || pendingApprovals.size || root.querySelector('dialog[open]:not([data-bulk])');
    let generation = 0;
    let reviewed = null;
    let reading = false;
    let applying = false;
    let recovery = '';
    const sameChoices = sent => sent.action === operation() && JSON.stringify(sent.options) === JSON.stringify(optionsFor(operation()));
    const canApply = () => reviewed && reviewed.preview_digest && sameChoices(reviewed)
        && word.value.trim() === words[operation()] && !applying && !competing();
    const showBulk = () => {
        const action = operation();
        const switching = action === 'switch-profile';
        const help = $('[data-bulk-help]');
        $('[data-bulk-switch]').hidden = !switching;
        help.classList.toggle('bulk-warning', action === 'delete');
        help.textContent = switching ? (profiles.length < 2 ? 'Two profiles are required. Reload if profiles are missing.'
            : 'Choose two different profiles. Locks stay in place. Switching invalidates wait-diary consent. NPC #1 is excluded.')
            : action === 'unlock' ? 'Unlock locked NPCs. Loading saves may bring their history back.'
            : 'Permanently delete unlocked NPCs, including biographies, settings, actor links, consent, private thoughts and biography and profile records. Some history may remain. This cannot be undone.';
        choices.disabled = applying || Boolean(recovery);
        closeBulk.disabled = applying;
        retry.hidden = !recovery || applying;
        preview.disabled = applying || reading || Boolean(recovery) || (switching && (!validId(from.value) || !validId(to.value) || from.value === to.value));
        apply.disabled = !canApply();
    };
    const forget = () => {
        generation++;
        reading = false;
        reviewed = null;
        names.replaceChildren();
        review.hidden = true;
        word.value = '';
        status(bulkLine, '');
        showBulk();
    };
    $('[data-bulk-open]').addEventListener('click', () => {
        if (competing()) { toast('Finish the current NPC edit before opening bulk actions.', {kind: 'error'}); return; }
        forget();
        if (recovery) status(bulkLine, recovery + ' Reload the NPC list before another review.', 'error');
        bulk.showModal();
    });
    closeBulk.addEventListener('click', () => { if (!applying) bulk.close(); });
    bulk.addEventListener('cancel', event => { if (applying) event.preventDefault(); });
    bulk.addEventListener('close', () => { if (!bulk.open) forget(); });
    choices.addEventListener('change', forget);
    word.addEventListener('input', () => { apply.disabled = !canApply(); });

    // Reject partial or inconsistent results, including a digest on a blocked or empty review.
    const completeReview = (data, sent) => {
        const {action, options} = sent;
        const switching = action === 'switch-profile';
        const label = value => value === null || typeof value === 'string';
        const profile = (value, id) => switching ? value?.id === id && label(value.label) : value === null;
        if (data.ok !== true || data.action !== action || !data.options || Array.isArray(data.options)
            || typeof data.options !== 'object' || Object.keys(data.options).length !== Object.keys(options).length
            || !Object.keys(options).every(key => data.options[key] === options[key])
            || !profile(data.source_profile, options.source_profile_id) || !profile(data.target_profile, options.target_profile_id)
            || !Array.isArray(data.items) || data.items.length !== data.matched || data.matched > 2000) return false;
        const ids = new Set();
        let skipped = 0, blocked = 0;
        for (const row of data.items) {
            if (!Number.isSafeInteger(row?.id) || ids.has(row.id) || typeof row.npc_name !== 'string'
                || !label(row.scope_playthrough_id) || !label(row.profile_label)
                || !(row.profile_id === null || Number.isSafeInteger(row.profile_id))
                || !(row.lock_profile === null || Number.isSafeInteger(row.lock_profile))) return false;
            ids.add(row.id);
            const lock = row.lock_profile ?? 0;
            if (switching && (row.id === 1 || row.profile_id !== options.source_profile_id)) return false;
            if (action === 'unlock' && lock !== 1 || action === 'delete' && lock !== 0) return false;
            if (switching && lock !== 0 && !options.include_locked) {
                if (row.disposition !== 'skipped_locked') return false;
                skipped++;
            } else if (action === 'delete' && row.disposition === 'blocked') blocked++;
            else if (row.disposition !== 'affected') return false;
        }
        return data.skipped_locked === skipped && data.blocked === blocked && data.affected === data.matched - skipped
            && (blocked || !data.affected ? data.preview_digest === null : typeof data.preview_digest === 'string' && data.preview_digest.trim().length > 0);
    };
    const profileText = (id, label) => id === null ? 'Unassigned' : (label || 'Profile') + ' (#' + id + ')';
    const drawReview = data => {
        const title = $('#bulk-counts');
        title.textContent = data.matched + ' matched · ' + data.affected + ' affected · ' + data.skipped_locked + ' locked skipped · ' + data.blocked + ' blocked';
        const note = $('[data-bulk-note]');
        note.classList.toggle('bulk-warning', Boolean(data.blocked));
        const {source_profile: source, target_profile: target} = data;
        note.textContent = (source ? profileText(source.id, source.label) + ' → ' + profileText(target.id, target.label) + '. ' : '')
            + (data.blocked ? 'Runtime actors reference blocked NPCs. Nothing can be deleted.' : !data.affected ? 'Nothing to apply.' : '');
        names.replaceChildren(...data.items.map(row => h('li', {},
            h('strong', {text: (row.npc_name.trim() ? row.npc_name : 'Unnamed') + ' (#' + row.id + ')'}),
            h('span', {class: row.disposition === 'blocked' ? 'bulk-warning' : '', text: {affected: 'Affected', skipped_locked: 'Skipped · locked', blocked: 'Blocked'}[row.disposition]}),
            h('small', {text: (row.scope_playthrough_id === null ? 'Unscoped' : 'Save ' + (row.scope_playthrough_id || '(empty)'))
                + ' · ' + profileText(row.profile_id, row.profile_label) + ' · Lock ' + (row.lock_profile ?? 'NULL')}))));
        names.hidden = !data.matched;
        $('[data-bulk-confirm]').hidden = !data.preview_digest;
        $('[data-bulk-label]').textContent = 'Type ' + words[data.action] + ' to confirm';
        apply.textContent = words[data.action];
        apply.classList.toggle('btn-danger', data.action === 'delete');
        review.hidden = false;
        names.scrollTop = 0;
        title.focus();
        review.scrollIntoView({block: 'nearest'});
    };
    const sendBulk = (path, body) => ctx.api.json(url.root('/npcs/bulk/' + path), {
        method: 'POST', purpose: api.EDIT, body: {...body, csrf_token: csrf}, signal: AbortSignal.any([signal, AbortSignal.timeout(30000)]),
    });
    preview.addEventListener('click', async () => {
        if (!bulk.open || preview.disabled || competing()) return;
        forget();
        const request = generation;
        const sent = {action: operation(), options: optionsFor(operation())};
        reading = true;
        showBulk();
        status(bulkLine, 'Reading NPCs…');
        let data;
        try {
            data = await sendBulk(sent.action + '/preview', sent.options);
        } catch (error) {
            if (request !== generation || signal.aborted || !bulk.open) return;
            reading = false;
            status(bulkLine, error.status === 403 ? 'Access refused. Reload the page before reviewing.'
                : error.status === 400 ? 'Preview refused. Check your choices. Reviews are limited to 2,000 NPCs.'
                : 'Preview unavailable. Nothing was applied. Try again.', 'error');
            showBulk();
            bulkLine.focus();
            return;
        }
        if (request !== generation || signal.aborted || !bulk.open) return;
        reading = false;
        if (!sameChoices(sent) || !data || !completeReview(data, sent)) {
            status(bulkLine, 'Incomplete or inconsistent preview. Check your choices and try again.', 'error');
            bulkLine.focus();
        } else {
            reviewed = {...data, options: sent.options};
            status(bulkLine, '');
            drawReview(data);
        }
        showBulk();
    });

    // Once submitted, discard the capability. Recovery can only read the list, even after a lost reply.
    const refreshBulk = async () => {
        applying = true;
        showBulk();
        status(bulkLine, recovery + ' Reloading NPCs…');
        const refreshed = await loadList(AbortSignal.any([signal, AbortSignal.timeout(30000)])).catch(() => false);
        if (signal.aborted) return;
        applying = false;
        if (refreshed) {
            status(bulkLine, recovery + ' NPC list reloaded.');
            recovery = '';
        } else {
            status(bulkLine, recovery + ' List refresh failed. Reload the list before another review.', 'error');
        }
        showBulk();
        bulkLine.focus();
    };
    retry.addEventListener('click', () => { if (recovery && !applying) refreshBulk(); });
    apply.addEventListener('click', async () => {
        if (!bulk.open || !canApply()) return;
        const {action, options, preview_digest, affected, matched, skipped_locked} = reviewed;
        const confirm = word.value.trim();
        applying = true;
        forget();
        status(bulkLine, 'Applying changes…');
        try {
            const answer = await sendBulk(action, {...options, confirm, preview_digest});
            if (answer.ok !== true || answer[{'switch-profile': 'updated', unlock: 'unlocked', delete: 'deleted'}[action]] !== affected
                || (action === 'switch-profile' && (answer.matched !== matched || answer.skipped_locked !== skipped_locked))) throw new Error();
            recovery = action === 'unlock' ? 'Unlocked ' + affected + ' NPCs.' : action === 'delete' ? 'Deleted ' + affected + ' NPCs.'
                : 'Moved ' + affected + ' of ' + matched + ' NPCs (' + skipped_locked + ' locked skipped).';
        } catch (error) {
            if (signal.aborted) return;
            if (error?.unknown === false && [400, 403, 409].includes(error.status)) {
                applying = false;
                status(bulkLine, error.status === 409 ? 'Review expired, changed or busy. Preview again.'
                    : 'Request refused. Check your choices or reload the page.', 'error');
                showBulk();
                bulkLine.focus();
                return;
            }
            recovery = 'Outcome unknown. Check NPCs across saves before making another change.';
        }
        if (signal.aborted) return;
        cards.replaceChildren();
        await refreshBulk();
    });


    // ---- R13d: template reset, AI Generate Profile and the evolution report ----

    // From template: fills the non-empty template fields into the form; Save keeps them (the classic Reset NPC).
    $('[data-editor-template]').addEventListener('click', async () => {
        if (!editor || editor.id === null) { status(editorLine, 'Save the NPC before resetting it from a template.', 'error'); return; }
        const id = editor.id;
        try {
            const {template} = await api.json(url.root('/npcs/' + id + '/template'), {signal});
            if (!editor || editor.id !== id) return;
            if (!template) { status(editorLine, 'No biography template carries the name ' + (editor.record.npc_name || '') + '.', 'error'); return; }
            if (!window.confirm('Fill this NPC from the "' + template.npc_name + '" template? Only fields the template has are replaced; nothing is saved until you press Save.')) return;
            ['core', 'npc_static_bio', 'personality', 'appearance', 'occupation', 'skills', 'speechstyle', 'goals', 'worldknowledge_tags', 'voiceid', 'gender', 'race', 'refid']
                .forEach(name => {
                    const value = String(template[name] ?? '').trim();
                    if (value && editor.controls[name]) editor.controls[name].value = value;
                });
            editor.knowledge.sync(editor.record);
            refreshSave();
            status(editorLine, 'Template values filled in. Review them and press Save.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(editorLine, failure(error, 'The template could not be read.'), 'error');
        }
    });

    // Generate Biography overhaul (#716): pick fields vertically, optional overwrite, optional context sources, model picker, inline preview.
    const ai = $('[data-ai]');
    const aiLine = $('[data-ai-status]');
    const aiEvents = $('[data-ai-events]');
    const aiLimit = $('[data-ai-limit]');
    const aiRun = $('[data-ai-run]');
    const aiConnector = $('[data-ai-connector]');
    let aiState = null;

    // Build overhaul controls cleanly inside the existing [data-ai] dialog without editing npcs.twig.
    const aiDesc = h('p', {class: 'npcs-ai-desc', text: 'Pick which biography fields to write, choose context sources, preview the generated text inline, and apply when ready.'});
    const aiHead = ai.querySelector('.npcs-editor-head');
    if (aiHead) aiHead.insertAdjacentElement('afterend', aiDesc);

    const aiFieldInputs = new Map();
    const aiFieldList = h('div', {class: 'npcs-ai-fields'});
    for (const [col, labelText] of BIO_REWRITE_FIELDS) {
        const box = h('input', {type: 'checkbox', value: col, checked: true, 'data-ai-field': col});
        aiFieldInputs.set(col, box);
        aiFieldList.append(h('label', {class: 'npcs-ai-check'}, box, labelText));
    }
    const aiOverwrite = h('input', {type: 'checkbox', checked: true, 'data-ai-overwrite': ''});
    const aiIncludeSheet = h('input', {type: 'checkbox', checked: true, 'data-ai-include-sheet': ''});
    const aiIncludeDialogue = h('input', {type: 'checkbox', checked: false, 'data-ai-include-dialogue': ''});
    const aiIncludeEvents = h('input', {type: 'checkbox', checked: true, 'data-ai-include-events': ''});
    const aiIncludeMemory = h('input', {type: 'checkbox', checked: true, 'data-ai-include-memory': ''});

    const aiOptionsWrap = h('div', {class: 'npcs-ai-options'},
        h('fieldset', {class: 'npcs-ai-fieldset'},
            h('legend', {text: 'Fields to Generate'}),
            aiFieldList),
        h('fieldset', {class: 'npcs-ai-fieldset'},
            h('legend', {text: 'Options and Context'}),
            h('div', {class: 'npcs-ai-toggles'},
                h('label', {class: 'npcs-ai-check'}, aiOverwrite, 'Overwrite existing text'),
                h('label', {class: 'npcs-ai-check'}, aiIncludeSheet, 'Include Character Sheet'),
                h('label', {class: 'npcs-ai-check'}, aiIncludeDialogue, 'Include Recent Dialogue'),
                h('label', {class: 'npcs-ai-check'}, aiIncludeEvents, 'Include Recent Events'),
                h('label', {class: 'npcs-ai-check'}, aiIncludeMemory, 'Include Recollections'))));
    aiLine.insertAdjacentElement('beforebegin', aiOptionsWrap);

    const aiPreviewBox = h('section', {class: 'npcs-ai-preview', hidden: true, 'data-ai-preview': ''});
    const aiPreviewFields = h('div', {class: 'npcs-ai-fields'});
    const aiApplyBtn = h('button', {type: 'button', class: 'btn-primary', text: 'Apply Generated Biography', 'data-ai-apply': ''});
    const aiDiscardBtn = h('button', {type: 'button', text: 'Discard Preview'});
    aiPreviewBox.append(
        h('h3', {text: 'Generated Biography Preview'}),
        aiPreviewFields,
        h('div', {class: 'npcs-editor-actions'}, aiDiscardBtn, aiApplyBtn));
    aiEvents.insertAdjacentElement('afterend', aiPreviewBox);
    aiRun.textContent = 'Generate Biography';

    const syncEventsVisibility = () => {
        const show = aiIncludeEvents.checked;
        aiEvents.hidden = !show;
        $('[data-ai-reset]').hidden = !show;
    };
    aiIncludeEvents.addEventListener('change', syncEventsVisibility);

    const clearAiPreview = () => {
        if (aiState) aiState.generated = null;
        aiPreviewFields.replaceChildren();
        aiPreviewBox.hidden = true;
    };
    aiDiscardBtn.addEventListener('click', () => {
        clearAiPreview();
        status(aiLine, 'Preview discarded. Adjust fields or instructions and generate again.');
    });

    const renderAiPreview = (fields, skipped) => {
        const labelMap = Object.fromEntries(BIO_REWRITE_FIELDS);
        const entries = Object.entries(fields || {});
        if (!entries.length) {
            clearAiPreview();
            status(aiLine, skipped?.length
                ? 'All chosen fields already have text (enable Overwrite existing text to replace them).'
                : 'No fields were generated.');
            return;
        }
        aiState.generated = {...fields};
        aiPreviewFields.replaceChildren(...entries.map(([col, textVal]) => {
            const area = h('textarea', {rows: col === 'npc_static_bio' ? 5 : 3, 'data-ai-preview-field': col});
            area.value = String(textVal ?? '');
            area.addEventListener('input', () => {
                if (aiState?.generated) aiState.generated[col] = area.value;
            });
            return h('div', {class: 'npcs-ai-preview-item'},
                h('label', {text: labelMap[col] || col}),
                area);
        }));
        aiPreviewBox.hidden = false;
        const skippedNote = skipped?.length ? ' Skipped existing: ' + skipped.map(c => labelMap[c] || c).join(', ') + '.' : '';
        status(aiLine, 'Review the generated answers below and press Apply Generated Biography to save.' + skippedNote);
    };

    const renderAiEvents = () => {
        aiEvents.replaceChildren(...(aiState.events.length ? aiState.events.map(event => {
            const remove = h('button', {type: 'button', class: 'btn-sm', text: 'Leave Out', 'aria-label': 'Leave out this event'});
            remove.addEventListener('click', () => { aiState.events = aiState.events.filter(item => item !== event); renderAiEvents(); });
            return h('li', {}, h('div', {}, h('strong', {text: event.label || 'Event'}), h('p', {text: event.content || ''})), remove);
        }) : [h('li', {class: 'synth-muted', text: 'No events chosen. The biography will be written from the remaining checked context sources and your instructions.'})]));
        status(aiLine, aiState.events.length + ' of ' + aiState.total + ' events chosen.' + (aiState.memory ? ' Saved Recollections available.' : ''));
    };
    const loadAiPreview = async () => {
        const id = aiState.id;
        aiRun.disabled = true;
        status(aiLine, 'Loading the events…');
        $('[data-ai-limit-value]').textContent = aiLimit.value;
        try {
            const data = await post('/' + id + '/ai-profile/preview', {event_limit: Number(aiLimit.value)});
            if (!aiState || aiState.id !== id) return;
            aiState.all = Array.isArray(data.events) ? data.events : [];
            aiState.events = aiState.all.slice();
            aiState.total = Number(data.total_available || aiState.all.length);
            aiState.memory = Boolean(data.middle_term_memory_included);
            renderAiEvents();
            aiRun.disabled = false;
        } catch (error) {
            if (error?.name !== 'AbortError') status(aiLine, failure(error, 'The events could not be read.'), 'error');
        }
    };
    $('[data-editor-ai]').addEventListener('click', async () => {
        if (!editor || editor.id === null) { status(editorLine, 'Save the NPC before generating its biography.', 'error'); return; }
        if (dirty()) { status(editorLine, 'Save or discard your changes first: Generate Biography reads the saved NPC.', 'error'); return; }
        const current = editor;
        const opening = {id: editor.id, all: [], events: [], total: 0, memory: false, generated: null};
        aiState = opening;
        $('[data-ai-title]').textContent = 'Generate Biography: ' + (editor.record.npc_name || 'NPC ' + editor.id);
        $('[data-ai-prompt]').value = '';
        aiFieldInputs.forEach(box => { box.checked = true; });
        aiOverwrite.checked = true;
        aiIncludeSheet.checked = true;
        aiIncludeDialogue.checked = false;
        aiIncludeEvents.checked = true;
        aiIncludeMemory.checked = true;
        syncEventsVisibility();
        clearAiPreview();
        aiEvents.replaceChildren();
        if (aiConnector.options.length <= 1) {
            try {
                const data = await api.json(url.edit('/llm-connector') + '?limit=500&order=label', {signal});
                if (aiState !== opening) return;
                aiConnector.append(...(data.items || []).map(item => h('option', {
                    value: String(item.id),
                    text: (item.label || 'Connector ' + item.id) + (item.model ? ' · ' + item.model : ''),
                })));
            } catch (error) {
                if (error?.name === 'AbortError') return;
            }
        }
        if (editor !== current || aiState !== opening || !dialog.open || dirty()) return;
        more.querySelector('summary').focus({preventScroll: true});
        ai.showModal();
        loadAiPreview();
    });
    aiLimit.addEventListener('input', () => { $('[data-ai-limit-value]').textContent = aiLimit.value; });
    aiLimit.addEventListener('change', loadAiPreview);
    $('[data-ai-reset]').addEventListener('click', () => { if (aiState) { aiState.events = aiState.all.slice(); renderAiEvents(); } });
    $('[data-ai-close]').addEventListener('click', () => { clearAiPreview(); aiState = null; ai.close(); });
    aiRun.addEventListener('click', async () => {
        if (!aiState) return;
        const chosenFields = [...aiFieldInputs.entries()].filter(([, box]) => box.checked).map(([col]) => col);
        if (!chosenFields.length) {
            status(aiLine, 'Select at least one biography field to generate.', 'error');
            return;
        }
        const id = aiState.id;
        aiRun.disabled = true;
        clearAiPreview();
        status(aiLine, 'Generating biography preview. This can take a minute…');
        try {
            const answer = await post('/' + id + '/ai-profile', {
                fields: chosenFields,
                overwrite: aiOverwrite.checked,
                include_sheet: aiIncludeSheet.checked,
                include_dialogue: aiIncludeDialogue.checked,
                include_events: aiIncludeEvents.checked,
                include_memory: aiIncludeMemory.checked,
                preview_only: true,
                event_limit: Number(aiLimit.value),
                selected_events: aiIncludeEvents.checked ? aiState.events : [],
                user_prompt: $('[data-ai-prompt]').value.slice(0, 4000),
                connector_id: aiConnector.value,
            });
            if (!aiState || aiState.id !== id) return;
            renderAiPreview(answer.fields || {}, answer.skipped || []);
        } catch (error) {
            if (error?.name !== 'AbortError') status(aiLine, failure(error, 'The biography could not be generated.'), 'error');
        } finally {
            aiRun.disabled = false;
        }
    });
    aiApplyBtn.addEventListener('click', async () => {
        if (!aiState || !aiState.generated || !Object.keys(aiState.generated).length) return;
        const id = aiState.id;
        aiApplyBtn.disabled = true;
        aiRun.disabled = true;
        status(aiLine, 'Saving generated biography…');
        try {
            const answer = await post('/' + id + '/ai-profile', {
                apply_fields: aiState.generated,
                overwrite: aiOverwrite.checked,
            });
            clearAiPreview();
            aiState = null;
            ai.close();
            toast('Biography updated' + (answer.fields_updated ? ': ' + answer.fields_updated + ' fields saved.' : '.'));
            if (editor && editor.id === id) { editor?.sentimentsHandle?.dispose?.(); editor = null; dialog.close(); }
            await loadList();
            openEditor(id);
        } catch (error) {
            if (error?.name !== 'AbortError') status(aiLine, failure(error, 'The generated biography could not be saved.'), 'error');
        } finally {
            aiApplyBtn.disabled = false;
            aiRun.disabled = false;
        }
    });

    // Hypnosis: confirm, one model call rewrites the saved core, backstory, occupation, personality, speech style and goals; Undo reverts that one change
    // while it is still the newest. Closing the dialog reloads the editor when the profile changed.
    const hypnosis = $('[data-hypnosis]');
    const hypnosisLine = $('[data-hypnosis-status]');
    const hypnosisText = $('[data-hypnosis-instruction]');
    const hypnosisRun = $('[data-hypnosis-run]');
    const hypnosisUndo = $('[data-hypnosis-undo]');
    const hypnosisClose = $('[data-hypnosis-close]');
    let hypnosisState = null;
    $('[data-editor-hypnosis]').addEventListener('click', () => {
        if (!editor || editor.id === null) { status(editorLine, 'Save the NPC before hypnotising it.', 'error'); return; }
        if (dirty()) { status(editorLine, 'Save or discard your changes first: Hypnosis rewrites the saved profile.', 'error'); return; }
        hypnosisState = {id: editor.id, undo: null, changed: false};
        $('[data-hypnosis-title]').textContent = 'Hypnosis: ' + (editor.record.npc_name || 'NPC ' + editor.id);
        hypnosisText.value = '';
        hypnosisRun.disabled = false;
        hypnosisUndo.hidden = true;
        status(hypnosisLine, '');
        more.querySelector('summary').focus({preventScroll: true});
        hypnosis.showModal();
    });
    hypnosisRun.addEventListener('click', async () => {
        const state = hypnosisState;
        const instruction = hypnosisText.value.trim();
        if (!state) return;
        if (!instruction) { status(hypnosisLine, 'Write one instruction first.', 'error'); return; }
        if (!window.confirm('Permanently rewrite this NPC\'s core, backstory, occupation, personality, speech style and goals? This makes one model call.')) return;
        hypnosisRun.disabled = true;
        hypnosisClose.disabled = true;
        state.busy = true;
        status(hypnosisLine, 'Writing the new profile. This can take a minute…');
        try {
            const answer = await post('/' + state.id + '/hypnosis', {instruction: instruction.slice(0, 500)});
            if (hypnosisState !== state) return;
            state.undo = answer.undo || null;
            state.changed = state.changed || Boolean(answer.changed);
            hypnosisUndo.hidden = !state.undo;
            const shadowed = Array.isArray(answer.shadowed) ? answer.shadowed : [];
            status(hypnosisLine, (answer.changed ? 'Saved. Undo puts back the profile from before.' : 'The answer matched the current profile; nothing changed.')
                + (shadowed.length ? ' Not visible in game while a save holds a dynamic profile revision for this NPC: '
                    + shadowed.join(', ') + '.' : '')
                + (answer.changed && answer.shadowed === null ? ' Could not check whether a dynamic profile revision hides it in game.' : ''));
        } catch (error) {
            if (error?.name === 'AbortError' || hypnosisState !== state) return;
            hypnosisRun.disabled = false;
            status(hypnosisLine, failure(error, 'Hypnosis could not be written.'), 'error');
        } finally {
            state.busy = false;
            hypnosisClose.disabled = false;
        }
    });
    hypnosisUndo.addEventListener('click', async () => {
        const state = hypnosisState;
        if (!state || !state.undo) return;
        hypnosisUndo.disabled = true;
        try {
            await api.json(revisionsPath(state.id), {method: 'POST', body: state.undo, purpose: api.EDIT, signal});
            if (hypnosisState !== state) return;
            state.undo = null;
            hypnosisUndo.hidden = true;
            hypnosisRun.disabled = false;
            status(hypnosisLine, 'Undone. The profile from before is back.');
        } catch (error) {
            if (error?.name === 'AbortError' || hypnosisState !== state) return;
            if (error?.status === 409) { state.undo = null; hypnosisUndo.hidden = true; }
            status(hypnosisLine, error?.status === 409 ? 'The profile changed since, so Undo is no longer possible. Use History to revert.'
                : failure(error, 'Undo failed.'), 'error');
        } finally {
            hypnosisUndo.disabled = false;
        }
    });
    hypnosisClose.addEventListener('click', () => hypnosis.close());
    // The answer carries the only Undo, so the dialog stays open while the model writes.
    hypnosis.addEventListener('cancel', event => { if (hypnosisState?.busy) event.preventDefault(); });
    hypnosis.addEventListener('close', async () => {
        const state = hypnosisState;
        hypnosisState = null;
        if (!state?.changed) return;
        if (editor && editor.id === state.id) { editor?.sentimentsHandle?.dispose?.(); editor = null; dialog.close(); }
        await loadList();
        openEditor(state.id);
    });

    // Evolution report: Markdown from the model, shown as text (bold and bullets only).
    const report = $('[data-report]');
    $('[data-report-close]').addEventListener('click', () => report.close());
    const markdown = text => {
        const nodes = [];
        let list = null;
        const inline = line => line.split(/\*\*(.+?)\*\*/g).map((part, index) => index % 2 ? h('strong', {text: part}) : part);
        for (const raw of String(text).split(/\r?\n/)) {
            const line = raw.trim();
            const bullet = /^[*-]\s+(.+)/.exec(line);
            if (bullet) { if (!list) nodes.push(list = h('ul')); list.append(h('li', {}, ...inline(bullet[1]))); continue; }
            list = null;
            if (line) nodes.push(h('p', {}, ...inline(line.replace(/^#+\s*/, ''))));
        }
        return nodes;
    };
    panelsBox.addEventListener('click', async event => {
        if (!event.target.closest('[data-editor-report]') || !editor || editor.id === null) return;
        const id = editor.id;
        const body = $('[data-report-body]');
        $('[data-report-title]').textContent = 'Evolution report: ' + (editor.record.npc_name || 'NPC ' + id);
        body.replaceChildren(h('p', {class: 'synth-muted', text: 'Writing the report. This can take a minute…'}));
        report.showModal();
        try {
            const answer = await post('/' + id + '/evolution-report', {});
            body.replaceChildren(...markdown(answer.report));
        } catch (error) {
            if (error?.name !== 'AbortError') body.replaceChildren(h('p', {class: 'synth-callout', role: 'alert', text: failure(error, 'The report could not be written.')}));
        }
    });

    const loadHistory = async () => {
        if (!editor || editor.id === null || editor.historyLoaded) {
            if (editor?.id === null) editor.panels.history.querySelector('[data-history]').replaceChildren(h('p', {class: 'synth-muted', text: 'History starts once the NPC is saved and the game saves with it nearby.'}));
            return;
        }
        editor.historyLoaded = true;
        loadRevisions();
        const box = editor.panels.history.querySelector('[data-history]');
        const id = editor.id;
        box.replaceChildren(h('p', {class: 'synth-muted', text: 'Loading history…'}));
        try {
            const data = await api.json(url.edit('/npc-history') + '?' + new URLSearchParams({'filter[npc_id]': String(id), order: '-history_id', limit: '25'}).toString(), {signal});
            if (!editor || editor.id !== id) return;
            const items = Array.isArray(data.items) ? data.items : [];
            box.replaceChildren(h('p', {class: 'synth-muted', text: items.length
                    ? 'The newest ' + items.length + ' of ' + data.total + ' snapshots, taken when the game saves. Restore copies one back over the NPC.'
                    : 'No snapshots yet. SYNTH takes one when the game saves.'}),
                ...items.map(item => h('details', {class: 'npcs-history'},
                    h('summary', {}, h('strong', {text: when(item.created)}), h('span', {class: 'synth-muted', text: ' · ' + profileName(item.profile_id) + (item.gamets_last_updated ? ' · game time ' + item.gamets_last_updated : '')})),
                    h('dl', {class: 'npcs-info'}, ['core', 'personality', 'occupation', 'skills', 'speechstyle', 'goals'].filter(name => item[name])
                        .map(name => [h('dt', {text: name}), h('dd', {text: String(item[name])})])),
                    restoreButton(item))));
        } catch (error) {
            if (error?.name === 'AbortError' || !editor || editor.id !== id) return;
            editor.historyLoaded = false;
            box.replaceChildren(h('p', {class: 'synth-callout', role: 'alert', text: 'History could not be read: ' + failure(error, 'unknown error.')}));
        }
    };

    // ---- Profile changes and Revert (P13b) ----

    // GET /edit/npc/{id}/profile-revisions: each recorded change of the profile text, newest first. Revert puts back the
    // profile from before one change (POST, with the list's witness); a refused one (locked, changed since) says why.
    const SOURCE_LABELS = {web: 'NPC editor', revert: 'Revert', game: 'Game', server: 'Server (AI Generate, Hypnosis, template, import)'};
    const revisionsPath = id => url.edit('/npc/' + id + '/profile-revisions');

    const loadRevisions = async () => {
        if (!editor || editor.id === null) return;
        const current = editor;
        const box = current.panels.history.querySelector('[data-revisions]');
        const head = h('h3', {class: 'npcs-subhead', text: 'Profile Changes'});
        box.replaceChildren(head, h('p', {class: 'synth-muted', text: 'Loading…'}));
        let data;
        try {
            data = await api.json(revisionsPath(current.id), {signal});
        } catch (error) {
            if (error?.name === 'AbortError' || editor !== current) return;
            box.replaceChildren(head, h('p', {class: 'synth-callout', role: 'alert', text: 'Profile changes could not be read: ' + failure(error, 'unknown error.')}));
            return;
        }
        if (editor !== current) return;
        const versions = Array.isArray(data.versions) ? data.versions : [];
        const value = text => text === null || text === undefined || text === '' ? '(empty)' : String(text);
        box.replaceChildren(head,
            h('p', {class: 'synth-muted', text: versions.length
                ? 'Each change of the profile text, newest first (the last ' + data.retention + '). Revert puts back the profile from before that change; the revert is kept here too.'
                : 'No changes recorded yet. Saving the profile text here, AI Generate, imports and the game add them.'}),
            ...versions.map(version => {
                const revert = h('button', {type: 'button', class: 'btn-sm', text: 'Revert To Before This Change', disabled: data.locked});
                revert.addEventListener('click', () => revertTo(current, version, data.revision, revert));
                return h('details', {class: 'npcs-history'},
                    h('summary', {}, h('strong', {text: when(version.created_at)}),
                        h('span', {class: 'synth-muted', text: ' · ' + (SOURCE_LABELS[version.source] || version.source) + ' · ' + version.changed_fields.join(', ')})),
                    h('dl', {class: 'npcs-info'}, version.changed_fields.map(name => [h('dt', {text: name}),
                        h('dd', {text: 'Before: ' + value(version.before[name])}), h('dd', {text: 'After: ' + value(version.after[name])})])),
                    data.locked ? h('small', {class: 'synth-muted', text: 'Unlock the NPC on General and save to revert.'}) : revert);
            }));
    };

    const revertTo = async (current, version, witness, button) => {
        if (editor !== current || current.busy) return;
        if (dirty() && !window.confirm('Reverting reloads the NPC and discards the unsaved changes. Continue?')) return;
        if (!window.confirm('Put back the profile text from before this change? The current text stays in the history.')) return;
        button.disabled = true;
        try {
            const answer = await api.json(revisionsPath(current.id), {method: 'POST', body: {revision_id: version.revision_id, expected_revision: witness}, purpose: api.EDIT, signal});
            if (editor !== current) return;
            toast(answer.changed ? 'Profile reverted.' : 'The profile already matches that version.');
            const id = current.id;
            editor?.sentimentsHandle?.dispose?.();
            editor = null;
            dialog.close();
            await loadList();
            openEditor(id);
        } catch (error) {
            if (error?.name === 'AbortError' || editor !== current) return;
            button.disabled = false;
            status(editorLine, failure(error, 'The profile could not be reverted.'), 'error');
            if (error?.status === 409) loadRevisions();
        }
    };

    // ---- Authored relationships (P12) ----

    const relationshipsBase = () => url.edit('/playthrough/' + encodeURIComponent(editor.settings.relationships.playthrough_id) + '/relationships/' + editor.settings.relationships.character_id);

    const mountSentiments = () => {
        const host = editor?.panels?.relationships?.querySelector('[data-sentiments-host]');
        if (!host) return;
        editor.sentimentsHandle?.dispose?.();
        editor.sentimentsHandle = null;
        const name = String(editor.record?.npc_name || '').trim();
        if (name.toLowerCase() === 'the narrator') {
            host.hidden = true;
            host.replaceChildren();
            return;
        }
        host.hidden = false;
        const rel = editor.settings?.relationships;
        if (editor.id === null || !rel?.playthrough_id || !rel?.character_id) {
            host.replaceChildren(
                h('h3', {class: 'npcs-subhead', text: 'Feelings Toward The Player'}),
                h('p', {class: 'synth-muted', text: editor.id === null || editor.settings
                    ? 'Sentiment relationships need the NPC\'s game identity. They open here once the game has registered this NPC in a playthrough.'
                    : 'Sentiment relationships could not be read.'})
            );
            return;
        }
        const apiBase = url.edit('').replace(/\/+$/, '');
        const node = h('div', {
            'data-npc-sentiments': '',
            'data-playthrough-id': String(rel.playthrough_id),
            'data-source-id': String(rel.character_id),
            'data-npc-name': name || ('NPC #' + editor.id),
            'data-api-base': apiBase,
        });
        host.replaceChildren(node);
        if (window.SynthNpcSentiments?.mount) {
            editor.sentimentsHandle = window.SynthNpcSentiments.mount(node, {
                playthroughId: String(rel.playthrough_id),
                sourceId: Number(rel.character_id),
                npcName: name || ('NPC #' + editor.id),
                apiBase,
            });
        }
    };

    const loadRelationships = async () => {
        if (!editor || editor.relationshipsLoaded) return;
        mountSentiments();
        const box = editor.panels.relationships.querySelector('[data-authored]');
        const head = h('h3', {class: 'npcs-subhead', text: 'Authored Relationships'});
        if (editor.id === null || !editor.settings || !editor.settings.relationships) {
            box.replaceChildren(head, h('p', {class: 'synth-muted', text: editor.id === null || editor.settings
                ? 'Authored relationships need the NPC\'s game identity. They open here once the game has registered this NPC in a playthrough.'
                : 'Authored relationships could not be read.'}));
            return;
        }
        editor.relationshipsLoaded = true;
        const id = editor.id;
        box.replaceChildren(head, h('p', {class: 'synth-muted', text: 'Loading…'}));
        let data;
        try {
            data = await api.json(relationshipsBase() + '?limit=200', {signal});
        } catch (error) {
            if (error?.name === 'AbortError' || !editor || editor.id !== id) return;
            editor.relationshipsLoaded = false;
            box.replaceChildren(head, h('p', {class: 'synth-callout', role: 'alert', text: 'Relationships could not be read: ' + failure(error, 'unknown error.')}));
            return;
        }
        if (!editor || editor.id !== id) return;
        const items = Array.isArray(data.items) ? data.items : [];
        const pairEditor = h('div', {class: 'npcs-pair', 'data-pair': '', hidden: true});
        const list = items.length ? h('table', {class: 'npcs-pairs'},
            h('thead', {}, h('tr', {}, ['Toward', 'Stance', 'Type', 'Affinity', ''].map(text => h('th', {scope: 'col', text})))),
            h('tbody', {}, items.map(item => {
                const edit = h('button', {type: 'button', class: 'btn-sm', text: 'Edit', 'aria-label': 'Edit the relationship toward ' + item.target_name});
                edit.addEventListener('click', () => openPair(item.target_character_id, pairEditor));
                return h('tr', {}, h('td', {text: item.target_name}), h('td', {text: item.relation_detail || '—'}), h('td', {text: item.baseline_type}),
                    h('td', {text: String(item.baseline_affinity) + (item.automatic_updates_locked ? ' · locked' : '')}), h('td', {}, edit));
            })))
            : h('p', {class: 'synth-muted', text: 'No authored relationships for this NPC in this playthrough yet.'});

        // A new pair: pick another NPC of the same playthrough by name.
        const pick = h('form', {class: 'npcs-pick', role: 'search'},
            h('label', {}, h('span', {text: 'Add Toward'}), h('input', {type: 'search', name: 'q', maxlength: 128, placeholder: 'Another NPC\'s name', autocomplete: 'off'})),
            h('button', {type: 'submit', class: 'btn-sm', text: 'Find'}), h('div', {class: 'npcs-pick-results', 'data-results': ''}));
        pick.addEventListener('submit', async event => {
            event.preventDefault();
            const results = pick.querySelector('[data-results]');
            const q = pick.elements.q.value.trim();
            if (!q) return;
            try {
                const found = await api.json(url.edit('/npc') + '?' + new URLSearchParams({q: q.slice(0, 128), limit: '20', order: 'npc_name'}).toString(), {signal});
                const targets = (found.items || []).filter(npc => npc.actor_identity_id !== null && Number(npc.actor_identity_id) !== editor.settings.relationships.character_id);
                results.replaceChildren(...(targets.length ? targets.map(npc => {
                    const choose = h('button', {type: 'button', class: 'btn-sm', text: npc.npc_name});
                    choose.addEventListener('click', () => { results.replaceChildren(); openPair(Number(npc.actor_identity_id), pairEditor); });
                    return choose;
                }) : [h('span', {class: 'synth-muted', text: 'No registered NPC matches.'})]));
            } catch (error) {
                if (error?.name !== 'AbortError') results.replaceChildren(h('span', {class: 'synth-muted', text: failure(error, 'The search failed.')}));
            }
        });
        // As CHIM's NPC editor (formerly the Relationships page): the NPC's attitude toward the player, and Build With AI,
        // which asks the relationship connector for proposals (POST .../build-preview, nothing stored) that fill the pair form.
        const attitude = h('p', {class: 'synth-muted', 'data-attitude': ''});
        const proposals = h('div', {class: 'npcs-proposals'});
        const build = h('button', {type: 'button', class: 'btn-sm', text: 'Build With AI', title: 'Proposes relationships from recent history. Nothing is saved until you review a proposal and save it.'});
        build.addEventListener('click', async () => {
            build.disabled = true;
            proposals.replaceChildren(h('p', {class: 'synth-muted', text: 'Asking the relationship connector…'}));
            try {
                const body = await api.json(relationshipsBase() + '/build-preview', {method: 'POST', body: {}, purpose: api.EDIT, signal});
                if (!editor || editor.id !== id) return;
                proposals.replaceChildren(...(body.proposals?.length ? body.proposals.map(proposal => {
                    const use = h('button', {type: 'button', class: 'btn-sm', text: 'Use In Form'});
                    use.addEventListener('click', async () => {
                        await openPair(Number(proposal.target_character_id), pairEditor);
                        const fields = pairEditor.querySelector('form')?.elements;
                        if (!fields) return;
                        fields.baseline_type.value = proposal.relation_type;
                        fields.baseline_affinity.value = proposal.affinity;
                        toast('Proposal filled in. Review and save it to store it.');
                    });
                    return h('p', {}, (proposal.target_name || '#' + proposal.target_character_id) + ': ' + proposal.relation_type + ' '
                        + (proposal.affinity > 0 ? '+' : '') + proposal.affinity + (proposal.reason ? ': ' + proposal.reason : '') + ' ', use);
                }) : [h('p', {class: 'synth-muted', text: 'No proposals from ' + (body.event_count ?? 0) + ' lines.'})]));
            } catch (error) {
                if (error?.name !== 'AbortError') proposals.replaceChildren(h('p', {class: 'synth-callout', role: 'alert', text: failure(error, 'The proposals could not be built.')}));
            } finally {
                build.disabled = false;
            }
        });
        box.replaceChildren(head, h('p', {class: 'synth-muted', text: 'How ' + (editor.record.npc_name || 'this NPC') + ' sees others in playthrough '
            + editor.settings.relationships.playthrough_id + '. Each direction is its own row; the evaluator never rewrites your text.'}), attitude, list, pick,
            h('div', {class: 'npcs-build'}, build), proposals, pairEditor);
        try {
            const read = (await api.json(relationshipsBase() + '/player-attitude', {signal})).attitude ?? {};
            if (!editor || editor.id !== id) return;
            attitude.textContent = read.status === 'not_loaded' ? 'Attitude toward the player: playthrough not loaded.'
                : 'Attitude toward the player: ' + read.type + ' ' + (read.affinity > 0 ? '+' : '') + read.affinity + (read.status === 'neutral' ? ' (neutral, never evaluated).' : '.');
        } catch (error) {
            if (error?.name !== 'AbortError') attitude.textContent = '';
        }
    };

    // One directed pair: GET, then PUT all six fields with expected_revision.
    const openPair = async (target, box) => {
        const id = editor.id;
        const base = relationshipsBase() + '/' + target;
        box.hidden = false;
        box.replaceChildren(h('p', {class: 'synth-muted', text: 'Loading the pair…'}));
        let data;
        try {
            data = await api.json(base, {signal});
        } catch (error) {
            if (error?.name !== 'AbortError') box.replaceChildren(h('p', {class: 'synth-callout', role: 'alert', text: failure(error, 'The pair could not be read.')}));
            return;
        }
        if (!editor || editor.id !== id) return;
        const item = data.item;
        const types = h('datalist', {id: 'npc-relationship-types'}, TYPES.map(type => h('option', {value: type})));
        const pairForm = h('form', {class: 'npcs-pair-form', novalidate: true},
            h('h4', {text: (data.source_name || 'This NPC') + ' → ' + (data.target_name || 'NPC ' + target)}),
            h('label', {class: 'npcs-field is-wide'}, h('span', {text: 'Stance'}), h('input', {type: 'text', name: 'relation_detail', maxlength: 512}),
                h('small', {class: 'synth-muted', text: 'How this NPC sees the other, in a sentence. Shown in the prompt.'})),
            h('label', {class: 'npcs-field is-wide'}, h('span', {text: 'Notes'}), h('textarea', {name: 'custom_info', rows: 3, maxlength: 4096}),
                h('small', {class: 'synth-muted', text: 'What this NPC knows about the other. Shown in the prompt.'})),
            h('label', {class: 'npcs-field is-wide'}, h('span', {text: 'Private Notes'}), h('textarea', {name: 'private_notes', rows: 2, maxlength: 4096}),
                h('small', {class: 'synth-muted', text: 'For you only; never sent to the AI.'})),
            h('label', {class: 'npcs-field'}, h('span', {text: 'Type'}), h('input', {type: 'text', name: 'baseline_type', list: 'npc-relationship-types', maxlength: 50, required: true}), types),
            h('label', {class: 'npcs-field'}, h('span', {text: 'Baseline affinity (-100 to 100)'}), h('input', {type: 'number', name: 'baseline_affinity', min: -100, max: 100, step: 1, required: true})),
            h('label', {class: 'npcs-field npcs-check'}, h('input', {type: 'checkbox', name: 'automatic_updates_locked'}), h('span', {text: 'Lock: the evaluator may not change this pair'})),
            h('p', {class: 'synth-muted npcs-pair-status', role: 'status'}),
            h('div', {class: 'npcs-pair-actions'}, h('button', {type: 'submit', class: 'btn-save', text: 'Save Relationship'}), h('button', {type: 'button', 'data-cancel': '', text: 'Close'})));
        const el = pairForm.elements;
        el.relation_detail.value = item.relation_detail;
        el.custom_info.value = item.custom_info;
        el.private_notes.value = item.private_notes;
        // Default new relationships to non-romantic 'neutral'.
        el.baseline_type.value = item.baseline_type || 'neutral';
        el.baseline_affinity.value = String(item.baseline_affinity);
        el.automatic_updates_locked.checked = item.automatic_updates_locked === true;
        let revision = item.revision;
        pairForm.querySelector('[data-cancel]').addEventListener('click', () => { box.hidden = true; box.replaceChildren(); });
        pairForm.addEventListener('submit', async event => {
            event.preventDefault();
            const note = pairForm.querySelector('.npcs-pair-status');
            const affinity = Number(el.baseline_affinity.value);
            if (!Number.isInteger(affinity) || affinity < -100 || affinity > 100 || !/^[a-z][a-z0-9_-]{0,49}$/.test(el.baseline_type.value.trim())) {
                status(note, 'Type is lower-case letters, digits, _ or -; affinity a whole number from -100 to 100.', 'error');
                return;
            }
            const body = {relation_detail: el.relation_detail.value, custom_info: el.custom_info.value, private_notes: el.private_notes.value,
                automatic_updates_locked: el.automatic_updates_locked.checked, baseline_affinity: affinity, baseline_type: el.baseline_type.value.trim(), expected_revision: revision};
            status(note, 'Saving…');
            const answer = await api.send(base, {method: 'PUT', body, purpose: api.EDIT, signal}).catch(error => ({error}));
            if (answer.error) { if (answer.error.name !== 'AbortError') status(note, answer.error.message, 'error'); return; }
            if (answer.ok && answer.data?.ok) {
                revision = answer.data.item?.revision ?? revision;
                status(note, answer.data.changed ? 'Saved.' : 'Nothing changed.');
                if (answer.data.changed) { toast('Relationship saved.'); editor.relationshipsLoaded = false; loadRelationships(); }
                return;
            }
            if (answer.data?.code === 'stale_revision' && answer.data.item) revision = answer.data.item.revision;
            status(note, answer.data?.error || 'The relationship could not be saved.', 'error');
        });
        box.replaceChildren(pairForm);
        el.relation_detail.focus();
    };

    // ---- Schedule (CHIM 4 ScheduleEditor parity) ----

    // Sleep, work and a one-time meeting set by hand: GET, PUT /{activity} and DELETE /{activity|all} of
    // /edit/npc-schedules/{playthrough}/{npc id}; Add place remembers a discovered catalog location (POST /places).
    const SCHEDULE = [
        {key: 'sleep', label: 'Sleep', from: 22, to: 6},
        {key: 'work', label: 'Work', from: 8, to: 16},
        {key: 'meet', label: 'Meeting', from: 12, to: 14},
    ];

    const scheduleBase = () => url.edit('/npc-schedules/' + encodeURIComponent(editor.settings.relationships.playthrough_id) + '/' + editor.id);

    const loadSchedule = async () => {
        if (!editor) return;
        const box = editor.panels.schedule.querySelector('[data-schedule]');
        const head = h('h3', {class: 'npcs-subhead', text: 'Daily Routine'});
        if (editor.id === null || !editor.settings || !editor.settings.relationships) {
            box.replaceChildren(head, h('p', {class: 'synth-muted', text: editor.id === null || editor.settings
                ? 'A schedule needs the NPC\'s game identity. It opens here once the game has registered this NPC in a playthrough.'
                : 'The schedule could not be read.'}));
            return;
        }
        const id = editor.id;
        const playthrough = editor.settings.relationships.playthrough_id;
        box.replaceChildren(head, h('p', {class: 'synth-muted', text: 'Loading…'}));
        let data;
        try {
            data = await api.json(scheduleBase(), {signal});
        } catch (error) {
            if (error?.name === 'AbortError' || !editor || editor.id !== id) return;
            box.replaceChildren(head, h('p', {class: 'synth-callout', role: 'alert', text: error?.status === 404
                ? 'This NPC has no schedule: it is not a placed NPC of its playthrough.'
                : 'The schedule could not be read: ' + failure(error, 'unknown error.')}));
            return;
        }
        if (!editor || editor.id !== id) return;
        const note = h('p', {class: 'synth-muted npcs-pair-status', role: 'status'});
        const places = Array.isArray(data.places) ? data.places : [];
        const entries = Object.fromEntries((Array.isArray(data.entries) ? data.entries : []).map(entry => [entry.activity, entry]));
        // One write; on success the tab reads the schedule again, a refusal stays in the status line.
        const write = async (path, options, done) => {
            status(note, 'Saving…');
            const answer = await api.send(scheduleBase() + path, {...options, purpose: api.EDIT, signal}).catch(error => ({error}));
            if (answer.error) { if (answer.error.name !== 'AbortError') status(note, answer.error.message, 'error'); return; }
            if (answer.ok && answer.data?.ok) { toast(done); loadSchedule(); return; }
            status(note, answer.data?.error || 'The schedule could not be saved.', 'error');
        };
        const hourSelect = (label, value) => {
            const select = h('select', {'aria-label': label}, Array.from({length: 24}, (_, hour) =>
                h('option', {value: String(hour), text: String(hour).padStart(2, '0') + ':00'})));
            select.value = String(value);
            return select;
        };
        const rows = SCHEDULE.map(activity => {
            const entry = entries[activity.key];
            const meet = activity.key === 'meet';
            const off = meet && !data.meetings_enabled;
            const from = hourSelect(activity.label + ' from', entry?.from_hour ?? activity.from);
            const to = hourSelect(activity.label + ' to', entry?.to_hour ?? activity.to);
            const place = h('select', {'aria-label': activity.label + ' place'},
                h('option', {value: '', text: activity.key === 'sleep' ? 'No place' : 'Choose a place'}),
                places.map(item => h('option', {value: item.name,
                    text: item.name + (item.location_name && item.location_name !== item.name ? ' (' + item.location_name + ')' : '')})));
            place.value = entry?.place ?? '';
            const day = meet ? h('select', {'aria-label': 'Meeting day'},
                h('option', {value: 'today', text: 'Today'}), h('option', {value: 'tomorrow', text: 'Tomorrow'})) : null;
            const save = h('button', {type: 'button', class: 'btn-sm', text: 'Save', disabled: off,
                title: off ? 'Meetings are off (Global Settings: NPC_MEETINGS_ENABLED).' : ''});
            const clearOne = h('button', {type: 'button', class: 'btn-sm', text: 'Clear', disabled: !entry});
            save.addEventListener('click', () => {
                const body = {from_hour: Number(from.value), to_hour: Number(to.value)};
                if (place.value) body.place = place.value;
                if (day) body.day = day.value;
                write('/' + activity.key, {method: 'PUT', body}, activity.label + ' saved.');
            });
            clearOne.addEventListener('click', () => write('/' + activity.key, {method: 'DELETE'}, activity.label + ' cleared.'));
            const detail = meet && entry ? ' · day ' + entry.once_day + (entry.meeting_outcome ? ' · ' + String(entry.meeting_outcome).replace('_', ' ') : '') : '';
            return h('tr', {}, h('th', {scope: 'row', text: activity.label + detail}), h('td', {}, from), h('td', {}, to), h('td', {}, place),
                h('td', {}, day ?? '—'), h('td', {}, save, ' ', clearOne));
        });
        const table = h('table', {class: 'npcs-pairs'},
            h('thead', {}, h('tr', {}, ['Activity', 'From', 'To', 'Place', 'Day', ''].map(text => h('th', {scope: 'col', text})))),
            h('tbody', {}, rows));
        const clearAll = h('button', {type: 'button', class: 'btn-sm', text: 'Clear All', disabled: !Object.keys(entries).length});
        clearAll.addEventListener('click', () => {
            if (window.confirm('Remove this NPC\'s sleep, work and meeting entries?')) write('/all', {method: 'DELETE'}, 'Schedule cleared.');
        });

        // Add place: a location this playthrough discovered, from the catalog, under a name the user chooses.
        const pick = h('form', {class: 'npcs-pick', role: 'search'},
            h('label', {}, h('span', {text: 'Add Place'}), h('input', {type: 'search', name: 'q', maxlength: 128, placeholder: 'A discovered location', autocomplete: 'off'})),
            h('button', {type: 'submit', class: 'btn-sm', text: 'Find'}), h('div', {class: 'npcs-pick-results', 'data-results': ''}));
        pick.addEventListener('submit', async event => {
            event.preventDefault();
            const results = pick.querySelector('[data-results]');
            const q = pick.elements.q.value.trim();
            if (!q) return;
            try {
                const found = await api.json(url.root('/locations/catalog?' + new URLSearchParams({q: q.slice(0, 128), state: 'discovered',
                    playthrough, limit: '20'})), {signal});
                const items = Array.isArray(found.items) ? found.items : [];
                results.replaceChildren(...(items.length ? items.map(item => {
                    const choose = h('button', {type: 'button', class: 'btn-sm', text: item.name});
                    choose.addEventListener('click', () => {
                        const name = window.prompt('Name this place for the NPC (1 to 60 characters):', String(item.name).slice(0, 60));
                        if (name === null || !name.trim()) return;
                        results.replaceChildren();
                        write('/places', {method: 'POST', body: {name: name.trim().slice(0, 60), location_id: Number(item.location_id)}}, 'Place remembered.');
                    });
                    return choose;
                }) : [h('span', {class: 'synth-muted', text: 'No discovered location matches.'})]));
            } catch (error) {
                if (error?.name !== 'AbortError') results.replaceChildren(h('span', {class: 'synth-muted', text: failure(error, 'The search failed.')}));
            }
        });
        box.replaceChildren(head, h('p', {class: 'synth-muted', text: 'When ' + (data.npc?.name || 'this NPC') + ' sleeps and works, and one meeting with '
            + 'the player, in playthrough ' + playthrough + '. Sleep and work may not overlap; work and meetings need a remembered place. '
            + 'The flat game applies the schedule on its own clock while the NPC is loaded.'
            + (data.meetings_enabled ? '' : ' Meetings are off (Global Settings: NPC_MEETINGS_ENABLED).')}),
            h('div', {class: 'npcs-schedule-table'}, table), h('div', {class: 'npcs-pair-actions'}, clearAll), note, pick);
    };

    // ---- Tasks (CHIM 4 authored NPC tasks parity) ----

    // Tasks an author gives the NPC, beside the ones it took on in conversation: GET and POST (assign), PATCH /{id} (edit),
    // DELETE /{id} (cancel) and POST /{id}/done of /edit/npc-tasks/{playthrough}/{npc id}. Open ones reach its <npc_tasks>.
    const TASK_STATES = {open: 'Open', done: 'Done', failed: 'Failed', dropped: 'Cancelled', expired: 'Ran out of time'};

    const tasksBase = () => url.edit('/npc-tasks/' + encodeURIComponent(editor.settings.relationships.playthrough_id) + '/' + editor.id);

    const loadTasks = async () => {
        if (!editor) return;
        const box = editor.panels.tasks.querySelector('[data-tasks]');
        const head = h('h3', {class: 'npcs-subhead', text: 'Tasks'});
        if (editor.id === null || !editor.settings || !editor.settings.relationships) {
            box.replaceChildren(head, h('p', {class: 'synth-muted', text: editor.id === null || editor.settings
                ? 'Tasks need the NPC\'s game identity. They open here once the game has registered this NPC in a playthrough.'
                : 'The tasks could not be read.'}));
            return;
        }
        const id = editor.id;
        const playthrough = editor.settings.relationships.playthrough_id;
        box.replaceChildren(head, h('p', {class: 'synth-muted', text: 'Loading…'}));
        let data;
        try {
            data = await api.json(tasksBase(), {signal});
        } catch (error) {
            if (error?.name === 'AbortError' || !editor || editor.id !== id) return;
            box.replaceChildren(head, h('p', {class: 'synth-callout', role: 'alert', text: error?.status === 404
                ? 'This NPC has no tasks: it is not a placed NPC of its playthrough.'
                : 'The tasks could not be read: ' + failure(error, 'unknown error.')}));
            return;
        }
        if (!editor || editor.id !== id) return;
        const note = h('p', {class: 'synth-muted npcs-pair-status', role: 'status'});
        const kinds = Array.isArray(data.kinds) ? data.kinds : ['other'];
        const tasks = Array.isArray(data.tasks) ? data.tasks : [];
        const openCount = tasks.filter(task => task.state === 'open').length;
        // One write; on success the tab reads the tasks again, a refusal stays in the status line.
        const write = async (path, options, done) => {
            status(note, 'Saving…');
            const answer = await api.send(tasksBase() + path, {...options, purpose: api.EDIT, signal}).catch(error => ({error}));
            if (answer.error) { if (answer.error.name !== 'AbortError') status(note, answer.error.message, 'error'); return; }
            if (answer.ok && answer.data?.ok) { toast(done); loadTasks(); return; }
            status(note, answer.data?.error || 'The task could not be saved.', 'error');
        };
        // Kind, text and optional deadline (game hours) controls, filled from a task when editing one.
        const fields = (task = null) => {
            const kind = h('select', {'aria-label': 'Kind'}, kinds.map(value => h('option', {value, text: value})));
            kind.value = task?.kind ?? 'other';
            const text = h('input', {type: 'text', 'aria-label': 'Task', minlength: 3, maxlength: 200, value: task?.text ?? '',
                placeholder: 'Meet the player at the Diamond City market'});
            const due = h('input', {type: 'number', 'aria-label': 'Due in game hours', min: 1, max: 168, step: 1,
                placeholder: 'No deadline', value: task?.due_in_hours == null ? '' : String(Math.max(1, task.due_in_hours))});
            const body = () => ({kind: kind.value, text: text.value.trim(), due_hours: due.value === '' ? null : Number(due.value)});
            return {kind, text, due, body};
        };
        const rows = tasks.map(task => {
            const open = task.state === 'open';
            const row = h('tr', {}, h('td', {text: task.text}), h('td', {text: task.kind}),
                h('td', {text: (TASK_STATES[task.state] || task.state) + (task.source === 'author' ? ' · given' : ' · own')}),
                h('td', {text: !open ? '—' : task.due_in_hours === null ? 'None' : task.due_in_hours + ' h'}));
            if (!open) { row.append(h('td', {})); return row; }
            const revision = {expected_revision: task.revision};
            const edit = h('button', {type: 'button', class: 'btn-sm', text: 'Edit'});
            const done = h('button', {type: 'button', class: 'btn-sm', text: 'Mark Done'});
            const cancel = h('button', {type: 'button', class: 'btn-sm', text: 'Cancel'});
            done.addEventListener('click', () => write('/' + task.id + '/done', {method: 'POST', body: revision}, 'Task marked done.'));
            cancel.addEventListener('click', () => {
                if (window.confirm('Cancel this task? The NPC will remember it as given up.')) write('/' + task.id, {method: 'DELETE', body: revision}, 'Task cancelled.');
            });
            edit.addEventListener('click', () => {
                const form = fields(task);
                const save = h('button', {type: 'button', class: 'btn-sm', text: 'Save'});
                const back = h('button', {type: 'button', class: 'btn-sm', text: 'Back'});
                save.addEventListener('click', () => write('/' + task.id, {method: 'PATCH', body: {...form.body(), ...revision}}, 'Task saved.'));
                back.addEventListener('click', () => loadTasks());
                row.replaceChildren(h('td', {}, form.text), h('td', {}, form.kind), h('td', {text: TASK_STATES.open}), h('td', {}, form.due),
                    h('td', {}, save, ' ', back));
                form.text.focus();
            });
            row.append(h('td', {}, edit, ' ', done, ' ', cancel));
            return row;
        });
        const table = tasks.length ? h('div', {class: 'npcs-schedule-table'}, h('table', {class: 'npcs-pairs'},
            h('thead', {}, h('tr', {}, ['Task', 'Kind', 'State', 'Due', ''].map(text => h('th', {scope: 'col', text})))),
            h('tbody', {}, rows))) : h('p', {class: 'synth-muted', text: 'No tasks yet.'});

        // Add: an open task the author gives the NPC; the server refuses one past the open-task cap.
        const add = fields();
        const assign = h('form', {class: 'npcs-pick'},
            h('label', {}, h('span', {text: 'New Task'}), add.text),
            h('label', {class: 'npcs-task-short'}, h('span', {text: 'Kind'}), add.kind),
            h('label', {class: 'npcs-task-short'}, h('span', {text: 'Due (game hours)'}), add.due),
            h('button', {type: 'submit', class: 'btn-sm', text: 'Add Task', disabled: openCount >= data.max_open}));
        assign.addEventListener('submit', event => {
            event.preventDefault();
            write('', {method: 'POST', body: add.body()}, 'Task added.');
        });
        box.replaceChildren(head, h('p', {class: 'synth-muted', text: 'What ' + (data.npc?.name || 'this NPC') + ' has to do in playthrough '
            + playthrough + '. Open tasks, given or its own, appear in its prompt; it talks about them and can close them itself. '
            + 'At most ' + data.max_open + ' open at once. Deadlines count from the newest saved game time.'
            + (data.clock ? '' : ' No saved game time yet, so tasks cannot have a deadline.')}),
            table, note, assign);
    };

    // ---- Open, save, close ----

    // A separate modal keeps filtering and Enter outside the editor's save form.
    const knowledge = h('button', {type: 'button', text: 'World Knowledge', disabled: true});
    tabsBox.after(knowledge);
    const more = $('.npcs-more');
    document.addEventListener('focusin', event => {
        if (more.open && !more.contains(event.target)) more.open = false;
    }, {signal});
    $('[data-choose-import]').addEventListener('click', () => $('[data-editor-import]').click());
    dialog.addEventListener('click', event => {
        if (!event.target.closest('.npcs-more summary')) more.open = false;
    });
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        if (more.open) {
            more.open = false;
            more.querySelector('summary').focus();
        } else closeEditor();
    });
    let closeKnowledge = () => {};
    knowledge.addEventListener('click', () => {
        const current = editor;
        const id = current?.id;
        const eligible = () => dialog.open && editor === current && Number.isSafeInteger(id) && id > 0
            && Number(current.record.id) === id && !current.busy && !dirty();
        if (!eligible()) {
            status(editorLine, 'Save or discard changes before opening World Knowledge.', 'error');
            return;
        }
        const back = h('button', {type: 'button', text: '← Back To Editor'});
        const body = h('div', {class: 'wk-map-host'});
        const name = current.record.npc_name || 'NPC ' + id;
        const footClose = h('button', {type: 'button', text: 'Close'});
        const modal = h('dialog', {class: 'wk wk-map-dialog', 'aria-labelledby': 'wk-title'},
            h('header', {class: 'wk-map-dialog-head synth-dialog-head'},
                h('div', {},
                    h('small', {text: 'Commonwealth  /  World Knowledge Map'}),
                    h('h2', {id: 'wk-title', text: name})
                ),
                back
            ),
            body,
            h('div', {class: 'synth-dialog-foot'}, footClose)
        );
        root.append(modal);
        const life = new AbortController();
        const options = {signal: life.signal};

        let portraitUrl = '';
        const meta = objectOf(current.record.metadata);
        if (typeof meta.portrait === 'string' && /^profile\/[A-Za-z0-9_-]+\.(?:jpe?g|png|webp|gif)$/.test(meta.portrait)) {
            portraitUrl = base + '/data/pictures/' + meta.portrait + pageVersion;
        } else if (typeof meta.portrait_media_id === 'string' && /^media\/[a-f0-9]{64}$/.test(meta.portrait_media_id)) {
            portraitUrl = base + '/media.php/' + meta.portrait_media_id;
        }

        let mapHandle = null;
        closeKnowledge = () => {
            life.abort();
            mapHandle?.dispose?.();
            mapHandle = null;
            modal.close();
            modal.remove();
            closeKnowledge = () => {};
        };

        back.onclick = closeKnowledge;
        footClose.onclick = closeKnowledge;
        modal.oncancel = event => { event.preventDefault(); closeKnowledge(); };
        dialog.addEventListener('close', closeKnowledge, options);
        signal.addEventListener('abort', closeKnowledge, options);
        form.addEventListener('submit', closeKnowledge, options);
        form.addEventListener('input', closeKnowledge, options);
        window.addEventListener('pagehide', closeKnowledge, options);
        window.addEventListener('popstate', closeKnowledge, options);
        modal.showModal();
        back.focus();

        if (window.SynthNpcKnowledgeMap?.mount) {
            mapHandle = window.SynthNpcKnowledgeMap.mount(body, {
                npcId: id,
                npcName: name,
                portraitUrl,
                apiBase: url.edit(''),
                onClose: closeKnowledge,
            });
        } else {
            body.replaceChildren(h('p', {role: 'alert', text: 'World Knowledge Map script failed to load.'}));
        }
    });

    // A manual selection during startup supersedes the link even if the user closes it.
    let opened = false;
    const openEditor = async (target, direct = false, startGeneral = false) => {
        if (bulk.open) return;
        if (target !== 'new' && !validId(target)) {
            status(line, 'Invalid NPC selection.', 'error');
            return;
        }
        opened = true;
        closeKnowledge();
        if ((editor || pending) && !closeEditor()) return;
        const id = target === 'new' ? null : Number(target);
        draft.textContent = '';
        knowledge.disabled = true;
        editorTitle.textContent = id === null ? 'New NPC' : 'NPC ' + id;
        tabsBox.replaceChildren();
        panelsBox.replaceChildren();
        more.inert = true;
        // Keep the editor and its actions unavailable until the requested row is verified.
        const current = {id, settings: null, busy: false, tab: 'general', historyLoaded: false, relationshipsLoaded: false};
        pending = current;
        remember();
        status(editorLine, id === null ? '' : 'Loading…');
        saveButton.disabled = true;
        $('[data-editor-delete]')?.remove();
        more.open = false;
        // Direct links and narrow screens use the page frame. Keep one form and one draft.
        if (!dialog.open) {
            if (direct || window.matchMedia('(max-width: 1023px)').matches) dialog.show();
            else dialog.showModal();
        }
        dialog.scrollTop = 0;
        if (id === null) {
            pending = null;
            editor = {...current, ...buildEditor(false)};
            more.inert = false;
            editor.record = {npc_name: '', lock_profile: 1, npc_favorite: 0, dynamic_profile: null, metadata: null, extended_data: null};
            fillForm();
            explainOverrides();
            selectTab('general', false);
            editor.controls.npc_name.focus();
            return;
        }
        try {
            const [record, settings] = await Promise.all([
                api.json(url.edit('/npc/' + id), {signal}),
                api.json(url.edit('/npc/' + id + '/settings'), {signal}).catch(error => { if (error?.name === 'AbortError') throw error; return null; }),
            ]);
            if (pending !== current) return;
            const item = record?.item;
            if (record?.ok !== true || !validId(item?.id) || Number(item.id) !== id
                || (settings && (settings.ok !== true || settings.npc_id !== id))) {
                status(editorLine, 'The server did not return the requested NPC.', 'error');
                return;
            }
            current.record = item;
            current.settings = settings?.settings ? {...settings.settings, relationships: settings.relationships} : null;
        } catch (error) {
            if (error?.name === 'AbortError' || pending !== current) return;
            status(editorLine, error.status === 404 ? 'This NPC no longer exists.' : 'The NPC could not be read: ' + failure(error, 'unknown error.'), 'error');
            return;
        }
        pending = null;
        editor = {...current, ...buildEditor(isObjectNpc(current.record))};
        more.inert = false;
        status(editorLine, editor.settings ? '' : 'Inherited values could not be read; saving still works.', editor.settings ? undefined : 'error');
        fillForm();
        explainOverrides();
        if (!startGeneral) fillInfo();
        enableRecordActions();
        let tab = 'general';
        if (!startGeneral) {
            try { tab = window.localStorage.getItem('synth.npcs.tab') || 'general'; } catch { /* storage blocked */ }
        }
        selectTab(editor.tabs.some(entry => entry.key === tab) ? tab : 'general', false, !startGeneral);
        editorTitle.focus();
    };

    const enableRecordActions = () => {
        knowledge.disabled = Number(editor.record.id) !== editor.id;
        const remove = h('button', {type: 'button', class: 'btn-danger', 'data-editor-delete': '', text: 'Delete'});
        remove.addEventListener('click', deleteNpc);
        $('.npcs-tools').append(remove);
    };

    // Returns true once the dialog is closed; unsaved edits ask first.
    const closeEditor = () => {
        if (editor?.busy) return false;
        if (dirty() && !window.confirm('Discard the unsaved changes to this NPC?')) return false;
        editor?.sentimentsHandle?.dispose?.();
        pending = null;
        editor = null;
        if (dialog.open) dialog.close();
        remember();
        return true;
    };

    const deleteNpc = async () => {
        if (diaryDirty()) { status(editorLine, 'Save or discard diary edits first.', 'error'); return; }
        if (!editor || editor.id === null || editor.busy) return;
        const name = editor.record.npc_name || 'this NPC';
        if (Number(editor.record.lock_profile) === 1) {
            status(editorLine, name + ' is locked. Unlock it on General and save before deleting.', 'error');
            return;
        }
        if (!window.confirm('Delete ' + name + '? Its actors are deleted too. This cannot be undone here.')) return;
        editor.busy = true;
        refreshSave();
        status(editorLine, 'Deleting…');
        try {
            await api.json(url.edit('/npc/' + editor.id), {method: 'DELETE', purpose: api.EDIT, signal});
        } catch (error) {
            if (error?.name === 'AbortError') return;
            editor.busy = false;
            refreshSave();
            status(editorLine, failure(error, 'The NPC could not be deleted.'), 'error');
            return;
        }
        editor?.sentimentsHandle?.dispose?.();
        editor = null;
        dialog.close();
        toast(name + ' deleted.');
        loadList();
    };

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!editor || editor.busy || diaryDirty() || editor.createUnknown) return;
        if (!editor.knowledge.commit()) {
            selectTab('general', false);
            editor.knowledge.add.focus();
            return;
        }
        if (!editor.controls.npc_name.value.trim()) {
            selectTab('general', false);
            editor.controls.npc_name.focus();
            status(editorLine, 'An NPC needs a name.', 'error');
            return;
        }
        if (!editor.overrides.validateMusicVoice()) {
            selectTab('general', false);
            editor.overrides.musicVoice.focus();
            status(editorLine, 'Singing voice ID may only contain letters, digits, hyphens, and underscores (up to 128 characters).', 'error');
            return;
        }
        if (!(await editor.overrides.resolveHomePlace())) {
            selectTab('life', false);
            editor.overrides.homePlace.focus();
            status(editorLine, 'Choose a Home Place from the Fallout 4 location catalog, or leave it blank.', 'error');
            return;
        }
        const ticked = editor.overrides.fieldBoxes.filter(box => box.checked).length;
        if (ticked > 3 && !window.confirm('More than three dynamic profile fields can make the NPC drift. Save anyway?')) return;
        const body = changes();
        if (!Object.keys(body).length) return;
        await saveChanges(body);
    });

    async function saveChanges(body, importing = false) {
        editor.busy = true;
        refreshSave();
        more.inert = true;
        status(editorLine, 'Saving…');
        const current = editor;
        const {thoughts, recollections, greeting, dynamic, fieldBoxes, musicPerformer, musicVoice, homePlace} = current.overrides;
        const controls = [...Object.values(current.controls), thoughts, recollections, greeting, dynamic, ...fieldBoxes, musicPerformer, musicVoice, homePlace, ...Object.values(current.itemSettings ?? {})];
        const submitted = new Map(controls.map(control => [control, controlValue(control)]));
        try {
            const answer = editor.id === null
                ? await api.json(url.edit('/npc'), {method: 'POST', body, purpose: api.EDIT, signal})
                : await api.json(url.edit('/npc/' + editor.id), {method: 'PATCH', body, purpose: api.EDIT, signal});
            if (editor !== current) return;
            const saved = answer.item;
            if (answer.ok !== true || !validId(saved?.id)
                || (Object.hasOwn(body, 'worldknowledge_tags') && saved.worldknowledge_tags !== body.worldknowledge_tags)
                || (current.id === null && (typeof saved.npc_name !== 'string' || !saved.npc_name.trim()))
                || (current.id !== null && Number(saved.id) !== current.id)) {
                throw new Error('The server did not confirm the saved NPC. Reload to check.');
            }
            current.busy = false;
            more.inert = false;
            toast(importing ? 'Biography imported.' : (saved.npc_name || 'NPC') + ' saved.');
            // Keep the live controls so edits made during creation become a draft for this exact row.
            const created = current.id === null;
            if (created) current.id = Number(saved.id);
            editor.record = saved;
            if (created) enableRecordActions();
            loadList();
            // The save may have added a profile change: History reads it again when it is opened next.
            editor.historyLoaded = false;
            fillForm(submitted);
            if (created && editor.tab === 'history') loadHistory();
            status(editorLine, chanceDirty() ? 'NPC saved. Review and save chances separately on General.' : dirty() ? 'Saved. Newer changes are still unsaved.' : 'Saved.');
            fillInfo();
            if (!editor.panels.info.hidden) loadObservations();
            const settings = await api.json(url.edit('/npc/' + editor.id + '/settings'), {signal}).catch(() => null);
            if (editor !== current || editor.record !== saved) return;
            if (settings?.ok === true && settings.npc_id === current.id && settings.settings) editor.settings = {...settings.settings, relationships: settings.relationships};
            explainOverrides();
            const panel = current.panels.info.querySelector('[data-diary-settings]');
            if (panel && !current.busy) panel.replaceWith(diaryConsent(saved));
            if (created && editor.tab === 'relationships') loadRelationships();
        } catch (error) {
            if (editor !== current || signal.aborted) return;
            current.busy = false;
            more.inert = false;
            // Unlike PATCH, repeating an unconfirmed POST can create a second NPC.
            if (current.id === null && (error?.unknown || error?.name === 'AbortError'
                || !(error?.status >= 400 && error.status < 500))) {
                current.createUnknown = true;
                refreshSave();
                status(editorLine, 'Creation was not confirmed. Copy your draft and check the NPC list before creating another NPC.', 'error');
                return;
            }
            refreshSave();
            status(editorLine, error?.unknown || error?.name === 'AbortError'
                ? 'The server did not confirm the write. Reload to check before trying again.'
                : failure(error, 'The NPC could not be saved.'), 'error');
        }
    }
    form.addEventListener('input', refreshSave);
    form.addEventListener('change', refreshSave);
    $('[data-editor-close]').addEventListener('click', () => closeEditor());
    tabsBox.addEventListener('keydown', event => {
        if (!editor) return;
        const visible = editor.tabs;
        const index = visible.findIndex(tab => tab.key === editor.tab);
        const next = {ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: visible.length - 1}[event.key];
        if (next === undefined) return;
        event.preventDefault();
        selectTab(visible[(next + visible.length) % visible.length].key, true);
    });
    root.querySelector('[data-npc-new]')?.addEventListener('click', () => openEditor('new'));
    const release = guard(() => applying || Boolean(editor) && (editor.busy || dirty()));

    // ---- Start ----

    (async () => {
        try {
            const data = await api.json(url.edit('/profile') + '?limit=500&order=label', {signal});
            profiles = (data.items || []).map(item => ({
                id: item.id,
                name: typeof item.label === 'string' && item.label.trim() ? item.label.trim().replace(/\s+/g, ' ') + ' · #' + item.id : String(item.id),
                autoDiary: item.metadata === undefined ? null : [true, 1, '1'].includes(item.metadata?.AUTO_DIARY_ENABLED),
                autoDiaryWait: item.metadata === undefined ? null : [true, 1, '1'].includes(item.metadata?.AUTO_DIARY_WAIT_ENABLED),
            }));
        } catch (error) {
            if (error?.name === 'AbortError') return;
            profiles = [];
            toast('Profiles could not be read; the list shows profile numbers.', {kind: 'error'});
        }
        for (const bulkSelect of [$('[data-bulk-source]'), $('[data-bulk-target]')]) {
            bulkSelect.append(h('option', {value: '', text: 'Choose A Profile'}), ...profiles.map(profileOption));
        }
        if (invalidProfile) {
            clear.hidden = false;
            status(line, 'Invalid profile filter. Choose a profile or clear the filters.', 'error');
            return;
        }
        await loadList();
        if (signal.aborted || opened) return;
        if (invalidLink) status(line, 'Invalid NPC link. Select an NPC from the list.', 'error');
        else if (wanted !== null) openEditor(wanted, true, general);
    })().finally(() => { if (!signal.aborted) $('[data-bulk-open]').disabled = false; });

    return () => { closeKnowledge(); release(); listRequest++; pending = null; editor?.sentimentsHandle?.dispose?.(); editor = null; };
});
