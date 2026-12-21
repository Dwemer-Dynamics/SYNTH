/**
 * PipVision Gallery (templates/roleplay-pipvision.twig): every capture from GET /api/v1/roleplay/pipvision, locked ones
 * first, filtered in the page by use and text (?show=, ?q=). A card opens the capture; Save
 * sends PATCH /api/v1/edit/pipvision/{id} with the changed values (a native capture's description is never sent), Delete
 * sends DELETE. The capture's actions post to /api/v1/edit/pipvision/{id}/portrait|appearance|place-look; the person is
 * picked by name from GET /api/v1/edit/npc. The Descriptions view (?view=looks) lists GET /api/v1/roleplay/looks and edits one
 * description through /api/v1/edit/looks/{id}.
 */
SynthUi.page('roleplay-pipvision', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
    const form = root.querySelector('[data-filters]');
    const line = root.querySelector('[data-status]');
    const grid = root.querySelector('[data-grid]');
    const dialog = root.querySelector('[data-dialog]');
    const editForm = root.querySelector('[data-form]');
    const dialogStatus = dialog.querySelector('[data-dialog-status]');
    const image = dialog.querySelector('[data-image]');
    // Pictures are served below the application root (media.php/… or data/pictures/gallery/…), one level above /ui.
    const appBase = String(root.dataset.uiBase ?? '').replace(/\/ui$/, '');
    const SHOWS = {'': () => true, looks: item => item.locked, prompts: item => item.active, unused: item => !item.active};

    const looksBox = root.querySelector('[data-looks]');
    const npcOptions = root.querySelector('[data-npc-options]');

    const params = new URLSearchParams(window.location.search);
    const state = {view: params.get('view') === 'looks' ? 'looks' : '', show: Object.hasOwn(SHOWS, params.get('show') ?? '') ? params.get('show') ?? '' : '', q: (params.get('q') ?? '').trim().slice(0, 200)};
    form.elements.view.value = state.view;
    form.elements.show.value = state.show;
    form.elements.q.value = state.q;
    let items = [];
    let looks = null;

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
    // Upgrade capture and description dialogs to shared .synth-dialog-head / .synth-dialog-close / .synth-dialog-foot.
    const upgradeFormDialog = (dlg, closeAttr) => {
        const formEl = dlg?.querySelector('form');
        const head = formEl?.querySelector('.control-dialog-head');
        if (!head || !formEl) return;
        head.classList.add('synth-dialog-head');
        const actionsBox = head.querySelector('.control-dialog-actions');
        const buttons = actionsBox ? [...actionsBox.querySelectorAll('button')] : [];
        const saveBtn = buttons.find(b => b.type === 'submit');
        const closeBtn = buttons.find(b => b.hasAttribute(closeAttr));
        const extras = buttons.filter(b => b !== saveBtn && b !== closeBtn);
        actionsBox?.remove();
        const closeX = h('button', {type: 'button', class: 'synth-dialog-close', [closeAttr]: true, 'aria-label': 'Close', text: '×'});
        head.append(closeX);
        const foot = h('div', {class: 'synth-dialog-foot'}, ...extras, closeBtn || null, saveBtn || null);
        formEl.append(foot);
    };
    upgradeFormDialog(dialog, 'data-close');
    upgradeFormDialog(root.querySelector('[data-look-dialog]'), 'data-look-close');
    const where = item => [item.worldspace_name, item.location_name].filter(Boolean).join(' / ');
    const subject = item => item.subject_name || (item.subject_type ? item.subject_type[0].toUpperCase() + item.subject_type.slice(1) : 'Scene');
    const render = () => {
        grid.hidden = state.view === 'looks';
        looksBox.hidden = state.view !== 'looks';
        root.querySelector('[data-show-filter]').hidden = state.view === 'looks';
        if (state.view === 'looks') {
            renderLooks();
            return;
        }
        const words = state.q.toLowerCase();
        const shown = items.filter(SHOWS[state.show]).filter(item => !words
            || [item.location_name, item.worldspace_name, item.subject_name, item.description].some(text => String(text ?? '').toLowerCase().includes(words)));
        history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'pipvision', show: state.show, q: state.q}));
        grid.replaceChildren(...shown.map(item => {
            const card = h('button', {type: 'button', class: 'pipvision-card' + (item.locked ? ' is-locked' : ''), 'aria-label': 'Open capture ' + item.id + ': ' + subject(item)},
                item.image ? h('img', {src: appBase + '/' + item.image, alt: '', loading: 'lazy'}) : h('span', {class: 'pipvision-missing', text: 'Picture unavailable'}),
                h('span', {class: 'pipvision-card-body'},
                    h('strong', {text: subject(item)}),
                    h('span', {class: 'synth-muted', text: where(item)}),
                    h('span', {class: 'pipvision-flags'},
                        item.locked ? h('span', {class: 'synth-pill is-ok', text: 'Locked'}) : '',
                        item.active ? '' : h('span', {class: 'synth-pill', text: 'Not in prompts'}))));
            if (item === current) opener = card;
            card.addEventListener('click', () => open(item, card));
            return card;
        }));
        status(line, !items.length ? 'No captures yet. Use the PipVision hotkey in game to capture the scene in front of you.'
            : shown.length ? `${shown.length} of ${items.length} captures.` : 'No captures match these filters.');
    };
    form.addEventListener('input', () => {
        state.view = form.elements.view.value;
        state.show = form.elements.show.value;
        state.q = form.elements.q.value.trim().slice(0, 200);
        render();
    });
    form.addEventListener('submit', event => event.preventDefault());

    // A write belongs to one capture, even when the dialog is reused for another.
    const pending = new Set();
    const setPending = (capture, busy) => {
        if (busy) pending.add(capture);
        else pending.delete(capture);
        if (current !== capture) return;
        for (const field of editForm.querySelectorAll('input, textarea, button:not([data-close])')) field.disabled = busy;
    };
    let captureSession = 0;
    let current = null;
    let opener = null;
    const open = (item, from) => {
        if (pending.has(item)) {
            toast('This capture is still updating. Try again shortly.');
            return;
        }
        captureSession++;
        npcQuery = null;
        npcIds.clear();
        npcOptions.replaceChildren();
        current = item;
        opener = from;
        setPending(item, false);
        dialog.querySelector('[data-dialog-title]').textContent = subject(item);
        image.hidden = !item.image;
        if (item.image) {
            image.src = appBase + '/' + item.image;
            image.alt = 'PipVision capture of ' + subject(item);
        }
        const metaNode = dialog.querySelector('[data-meta]');
        metaNode.textContent = [where(item), item.captured_at ? formatLocalTime(item.captured_at) : '', [item.provider, item.model].filter(Boolean).join(' / ')].filter(Boolean).join(' · ');
        metaNode.title = item.captured_at || '';
        editForm.elements.description.value = item.description;
        editForm.elements.description.readOnly = item.native;
        dialog.querySelector('[data-native-note]').hidden = !item.native;
        editForm.elements.locked.checked = item.locked;
        editForm.elements.active.checked = item.active;
        editForm.elements.npc.value = item.subject_type === 'actor' ? item.subject_name : '';
        status(dialogStatus, '');
        dialog.showModal();
    };
    const close = () => {
        dialog.close();
        (opener?.isConnected ? opener : root).focus?.();
    };
    dialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', close));
    // A gallery redraw can replace the card remembered by native Escape.
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        close();
    });
    editForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!current || pending.has(current)) return;
        const changes = {};
        if (editForm.elements.locked.checked !== current.locked) changes.locked = editForm.elements.locked.checked;
        if (editForm.elements.active.checked !== current.active) changes.active = editForm.elements.active.checked;
        if (!current.native && editForm.elements.description.value !== current.description) changes.description = editForm.elements.description.value;
        if (!Object.keys(changes).length) {
            close();
            return;
        }
        const capture = current;
        setPending(capture, true);
        status(dialogStatus, 'Saving…');
        try {
            await api.json(url.edit('/pipvision/' + capture.id), {method: 'PATCH', body: changes, purpose: api.EDIT, signal});
            Object.assign(capture, changes);
            if (state.view !== 'looks') render();
            if (dialog.open && current === capture) close();
            toast('Capture saved.');
        } catch (error) {
            if (error?.name !== 'AbortError') {
                const message = error.message || 'The capture could not be saved.';
                if (dialog.open && current === capture) status(dialogStatus, message, 'error');
                else toast(message);
            }
        } finally {
            setPending(capture, false);
        }
    });
    dialog.querySelector('[data-delete]').addEventListener('click', async () => {
        if (!current || pending.has(current) || !window.confirm('Delete this capture across saves? NPCs stop seeing it. This cannot be undone.')) return;
        const capture = current;
        setPending(capture, true);
        try {
            await api.json(url.edit('/pipvision/' + capture.id), {method: 'DELETE', purpose: api.EDIT, signal});
            items = items.filter(item => item !== capture);
            if (current === capture) {
                current = null;
                dialog.close();
            }
            toast('Capture deleted.');
            if (state.view !== 'looks') render();
        } catch (error) {
            if (error?.name !== 'AbortError') {
                const message = error.message || 'The capture could not be deleted.';
                if (dialog.open && current === capture) status(dialogStatus, message, 'error');
                else toast(message);
            }
        } finally {
            setPending(capture, false);
        }
    });

    // The person for Use as portrait and Describe appearance, picked by name from the NPC list.
    const npcIds = new Map();
    let npcQuery = null;
    const findNpcs = async text => {
        const words = text.trim().slice(0, 128);
        if (words === npcQuery?.words) return npcQuery.request;
        const query = new URLSearchParams({limit: '20', offset: '0', order: 'npc_name'});
        if (words) query.set('q', words);
        const request = api.json(url.edit('/npc') + '?' + query.toString(), {signal});
        npcQuery = {words, request};
        let found;
        try {
            found = (await request).items ?? [];
        } catch (error) {
            if (npcQuery?.request === request) npcQuery = null;
            throw error;
        }
        if (!dialog.open || npcQuery?.request !== request) return;
        for (const npc of found) npcIds.set(String(npc.npc_name).toLowerCase(), Number(npc.id));
        npcOptions.replaceChildren(...found.map(npc => h('option', {value: npc.npc_name})));
    };
    editForm.elements.npc.addEventListener('input', () => findNpcs(editForm.elements.npc.value).catch(() => {}));
    const npcId = async () => {
        const name = editForm.elements.npc.value.trim();
        if (!name) return null;
        if (!npcIds.has(name.toLowerCase())) await findNpcs(name);
        return npcIds.get(name.toLowerCase()) ?? null;
    };
    const ACTIONS = {
        portrait: {busy: 'Making the portrait…', done: () => 'Portrait updated.'},
        appearance: {busy: 'Asking the vision connector…', done: answer => answer.stored
            ? "Saved this person's description." : "This person's description is locked. The new text was not saved."},
        'place-look': {busy: 'Locking the description…', done: () => "Saved and locked this place's description. See Descriptions."},
    };
    for (const button of dialog.querySelectorAll('[data-action]')) {
        button.addEventListener('click', async () => {
            if (!current || pending.has(current)) return;
            const session = captureSession;
            const capture = current;
            const active = () => dialog.open && session === captureSession;
            const reportFailure = message => {
                status(dialogStatus, message, 'error');
                if (document.activeElement === document.body || document.activeElement === button) {
                    dialogStatus.tabIndex = -1;
                    dialogStatus.focus();
                    dialogStatus.scrollIntoView({block: 'nearest'});
                }
            };
            const action = button.dataset.action;
            const body = {};
            if (action !== 'place-look') {
                const person = editForm.elements.npc.value;
                const id = await npcId().catch(() => null);
                if (!active() || pending.has(capture) || person !== editForm.elements.npc.value) return;
                if (id === null) {
                    reportFailure('Pick the person in the picture from the NPC list first.');
                    return;
                }
                body.npc_id = id;
            }
            if (action === 'appearance'
                && !window.confirm('Send this picture to your vision connector once to describe this person’s appearance? This may be a paid call.')) return;
            status(dialogStatus, ACTIONS[action].busy);
            setPending(capture, true);
            try {
                const answer = await api.json(url.edit('/pipvision/' + capture.id + '/' + action), {method: 'POST', body, purpose: api.EDIT, signal});
                looks = null;
                if (action === 'place-look') {
                    capture.locked = true;
                    if (active()) editForm.elements.locked.checked = true;
                    if (state.view !== 'looks') render();
                }
                if (!active()) return;
                status(dialogStatus, action === 'appearance' ? answer.description ?? '' : '');
                toast(ACTIONS[action].done(answer));
            } catch (error) {
                if (active() && error?.name !== 'AbortError') reportFailure(error.message || 'That did not work.');
            } finally {
                setPending(capture, false);
            }
        });
    }

    // Descriptions: one card per place (every playthrough) and per person (one playthrough).
    const lookDialog = root.querySelector('[data-look-dialog]');
    const lookForm = root.querySelector('[data-look-form]');
    const lookStatus = lookDialog.querySelector('[data-look-status]');
    let look = null;
    let lookOpener = null;
    const loadLooks = async () => {
        try {
            looks = (await api.json(url.root('/roleplay/looks'), {signal})).items ?? [];
            if (state.view === 'looks') render();
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Descriptions could not be read.', 'error');
        }
    };
    function renderLooks() {
        history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'pipvision', view: 'looks', q: state.q}));
        if (looks === null) {
            status(line, 'Loading descriptions…');
            loadLooks();
            return;
        }
        const words = state.q.toLowerCase();
        const shown = looks.filter(item => !words
            || [item.name, item.worldspace, item.description, item.authored].some(text => String(text ?? '').toLowerCase().includes(words)));
        looksBox.replaceChildren(...shown.map(item => {
            const row = h('button', {type: 'button', class: 'pipvision-look' + (item.locked ? ' is-locked' : ''), 'aria-label': 'Open the description of ' + item.name},
                h('span', {class: 'pipvision-flags'},
                    h('span', {class: 'pipvision-kind', text: item.kind === 'npc' ? 'Person' : 'Place'}),
                    h('strong', {text: item.name}),
                    item.locked ? h('span', {class: 'synth-pill is-ok', text: 'Locked'}) : '',
                    item.authored ? h('span', {class: 'synth-pill', text: 'Your text'}) : ''),
                h('span', {class: 'pipvision-look-text', text: item.authored || item.description || 'No description yet.'}),
                h('span', {class: 'synth-muted', text: item.kind === 'npc' ? (item.worn ? 'Seen wearing: ' + item.worn : '') : item.worldspace}));
            row.addEventListener('click', () => openLook(item, row));
            return row;
        }));
        status(line, !looks.length ? "No descriptions yet. Use Describe in game for a place or Describe appearance on a capture for a person."
            : shown.length ? `${shown.length} of ${looks.length} descriptions.` : 'No descriptions match this search.');
    }
    const openLook = (item, from) => {
        look = item;
        lookOpener = from;
        lookDialog.querySelector('[data-look-title]').textContent = item.name;
        const lookMeta = lookDialog.querySelector('[data-look-meta]');
        lookMeta.textContent = [item.kind === 'npc' ? 'Person' : 'Place: ' + item.worldspace,
            item.described_at ? 'described ' + formatLocalTime(item.described_at) : 'not described yet', item.worn ? 'seen wearing ' + item.worn : ''].filter(Boolean).join(' · ');
        lookMeta.title = item.described_at || '';
        lookForm.elements.description.value = item.description;
        lookForm.elements.authored.value = item.authored ?? '';
        lookForm.elements.locked.checked = item.locked;
        lookDialog.querySelector('[data-forget]').disabled = item.locked || !item.description;
        status(lookStatus, '');
        lookDialog.showModal();
    };
    const closeLook = () => {
        lookDialog.close();
        (lookOpener?.isConnected ? lookOpener : root).focus?.();
    };
    const lookChanged = message => {
        closeLook();
        toast(message);
        looks = null;
        render();
    };
    lookDialog.querySelectorAll('[data-look-close]').forEach(btn => btn.addEventListener('click', closeLook));
    lookForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!look) return;
        status(lookStatus, 'Saving…');
        try {
            await api.json(url.edit('/looks/' + look.id), {method: 'PATCH', purpose: api.EDIT, signal,
                body: {authored: lookForm.elements.authored.value, locked: lookForm.elements.locked.checked, expected: look.updated_at}});
            lookChanged('Description saved.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(lookStatus, error.message || 'The description could not be saved.', 'error');
        }
    });
    lookDialog.querySelector('[data-forget]').addEventListener('click', async () => {
        if (!look) return;
        try {
            await api.json(url.edit('/looks/' + look.id + '/forget'), {method: 'POST', body: {}, purpose: api.EDIT, signal});
            lookChanged('Description forgotten. The next capture describes it again.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(lookStatus, error.message || 'The description could not be forgotten.', 'error');
        }
    });
    lookDialog.querySelector('[data-look-delete]').addEventListener('click', async () => {
        if (!look || !window.confirm('Delete this description, including your text? This cannot be undone.')) return;
        try {
            await api.json(url.edit('/looks/' + look.id), {method: 'DELETE', purpose: api.EDIT, signal});
            lookChanged('Description deleted.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(lookStatus, error.message || 'The description could not be deleted.', 'error');
        }
    });

    (async () => {
        try {
            items = (await api.json(url.root('/roleplay/pipvision'), {signal})).items ?? [];
            render();
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Captures could not be read.', 'error');
        }
    })();
});
