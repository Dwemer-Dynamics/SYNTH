/**
 * Memories (templates/roleplay-memories.twig): one page of core_memory from the read-only edit API (GET
 * /api/v1/edit/memory), newest first, filtered by status and text; filters and page live in the address. Every change goes
 * to POST /api/v1/edit/memory-edits with X-Synth-Request: memory-admin: edit (summary, people, tags, at the row's
 * revision), forget and restore (one row or the selection), undo (from the toast bar or Change history), sync (wakes the
 * memory workers), digest.legacy (rebuilds one NPC's middle-term digest) and delete_summaries (every summary memory,
 * after the typed words). GET memory-edits gives the chain's backlog and
 * the change history.
 */
SynthUi.page('roleplay-memories', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
    const ADMIN = 'memory-admin';
    const LIMIT = 50;
    const form = root.querySelector('[data-filters]');
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const pager = root.querySelector('[data-pager]');
    const selectAll = root.querySelector('[data-select-all]');
    const forgetSelected = root.querySelector('[data-forget-selected]');
    const restoreSelected = root.querySelector('[data-restore-selected]');
    const editDialog = root.querySelector('[data-edit-dialog]');
    const editForm = root.querySelector('[data-edit-form]');
    const historyDialog = root.querySelector('[data-history-dialog]');

    const params = new URLSearchParams(window.location.search);
    const state = {
        status: ['active', 'forgotten', 'all'].includes(params.get('status')) ? params.get('status') : 'active',
        q: (params.get('q') ?? '').trim().slice(0, 200),
        offset: /^(0|[1-9][0-9]{0,8})$/.test(params.get('offset') ?? '') ? Number(params.get('offset')) : 0,
    };
    const filtered = Boolean(state.q || state.status !== 'active');
    const pageUrl = (changes = {}) => url.ui('/', {section: 'roleplay', tab: 'memory', status: state.status === 'active' ? '' : state.status, q: state.q, offset: '', ...changes});
    form.elements.status.value = state.status === 'all' ? '' : state.status;
    form.elements.q.value = state.q;
    const clear = root.querySelector('[data-clear]');
    clear.href = url.ui('/', {section: 'roleplay', tab: 'memory'});
    clear.hidden = !filtered;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        const chosenStatus = String(data.get('status') ?? '');
        window.location.assign(pageUrl({status: chosenStatus === '' ? 'all' : chosenStatus === 'active' ? '' : chosenStatus, q: String(data.get('q') ?? '').trim()}));
    });

    const time = seconds => Number(seconds) > 0 ? new Date(Number(seconds) * 1000).toISOString().slice(0, 16).replace('T', ' ') : '';
    const validId = id => Number.isSafeInteger(Number(id)) && Number(id) > 0;
    const admin = body => api.json(url.edit('/memory-edits'), {method: 'POST', body, purpose: ADMIN, signal});
    let items = [];

    // A change with an audit row can be undone from the toast; the history dialog keeps every one.
    const done = (message, result) => {
        if (result?.audit_id) {
            const bar = h('div', {class: 'roleplay-undo', role: 'status'}, h('span', {text: message}));
            const undoButton = h('button', {type: 'button', class: 'btn-sm', text: 'Undo'});
            undoButton.addEventListener('click', async () => {
                undoButton.disabled = true;
                if (await undo(result.audit_id)) bar.remove(); else undoButton.disabled = false;
            });
            bar.append(undoButton);
            root.querySelector('[data-undo-bar]')?.remove();
            bar.dataset.undoBar = '';
            line.before(bar);
        } else {
            toast(message);
        }
        load();
    };
    const fail = (error, fallback) => {
        if (error?.name === 'AbortError') return;
        toast(error.status === 409 ? 'This memory changed in the meantime. The list was reloaded; try again.' : error.message || fallback, {kind: 'error'});
        if (error.status === 409) load();
    };
    const undo = async auditId => {
        try {
            await admin({action: 'undo', audit_id: auditId});
            toast('Change undone.');
            load();
            return true;
        } catch (error) {
            fail(error, 'The change could not be undone.');
            return false;
        }
    };
    const setStatus = async (action, ids) => {
        if (!ids.length) return;
        if (action === 'forget' && !window.confirm(`Forget ${ids.length === 1 ? 'this memory' : ids.length + ' memories'}? NPCs stop recalling ${ids.length === 1 ? 'it' : 'them'}; you can restore or undo it.`)) return;
        try {
            const result = await admin({action, store: 'legacy', ids});
            done(action === 'forget' ? `Forgot ${result.changed} ${result.changed === 1 ? 'memory' : 'memories'}.` : `Restored ${result.changed} ${result.changed === 1 ? 'memory' : 'memories'}.`, result);
        } catch (error) {
            fail(error, 'The memories could not be changed.');
        }
    };

    // ---- Selection ----
    const chosen = () => [...rows.querySelectorAll('input[data-pick]:checked')].map(box => Number(box.value));
    const refreshChoice = () => {
        const ids = chosen();
        const picked = items.filter(item => ids.includes(Number(item.rowid)));
        forgetSelected.disabled = !picked.some(item => item.status !== 'forgotten');
        restoreSelected.disabled = !picked.some(item => item.status === 'forgotten');
        const boxes = rows.querySelectorAll('input[data-pick]');
        selectAll.checked = boxes.length > 0 && ids.length === boxes.length;
        selectAll.indeterminate = ids.length > 0 && ids.length < boxes.length;
    };
    selectAll.addEventListener('change', () => {
        rows.querySelectorAll('input[data-pick]').forEach(box => { box.checked = selectAll.checked; });
        refreshChoice();
    });
    const pickedWith = wanted => items.filter(item => chosen().includes(Number(item.rowid)) && (item.status === 'forgotten') === wanted).map(item => Number(item.rowid));
    forgetSelected.addEventListener('click', () => setStatus('forget', pickedWith(false)));
    restoreSelected.addEventListener('click', () => setStatus('restore', pickedWith(true)));

    // ---- Edit ----
    let editing = null;
    const editStatus = editDialog.querySelector('[data-edit-status]');
    const openEdit = item => {
        editing = item;
        editDialog.querySelector('[data-edit-title]').textContent = 'Edit memory ' + item.rowid;
        editForm.elements.summary.value = item.summary ?? '';
        editForm.elements.companions.value = item.companions ?? '';
        editForm.elements.tags.value = item.tags ?? '';
        status(editStatus, '');
        editDialog.showModal();
    };
    editDialog.querySelector('[data-close]').addEventListener('click', () => editDialog.close());
    editForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!editing) return;
        status(editStatus, 'Saving…');
        try {
            const result = await admin({action: 'edit', id: Number(editing.rowid), revision: Number(editing.revision ?? 0), fields: {
                summary: editForm.elements.summary.value, companions: editForm.elements.companions.value, tags: editForm.elements.tags.value,
            }});
            editDialog.close();
            done('Memory saved. Its embedding is refreshed by the memory workers.', result);
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(editStatus, error.status === 409 ? 'Someone changed this memory in the meantime. Close, reload and edit again.' : error.message || 'The memory could not be saved.', 'error');
        }
    });

    // ---- Sync, backlog and digest ----
    const chain = root.querySelector('[data-chain]');
    const historyStatus = historyDialog.querySelector('[data-history-status]');
    const historyList = historyDialog.querySelector('[data-history-list]');
    const ACTIONS = {edit: 'Edited', forget: 'Forgot', restore: 'Restored', undo: 'Undid a change', 'digest.rebuild': 'Rebuilt a digest'};
    const readAdmin = async () => {
        const data = await api.json(url.edit('/memory-edits'), {signal});
        const backlog = data.status ?? {};
        chain.textContent = `Waiting: ${Number(backlog.uncopied_diaries ?? 0)} diary copies, ${Number(backlog.missing_embeddings ?? 0)} embeddings.`;
        return data.history ?? [];
    };
    root.querySelector('[data-sync]').addEventListener('click', async () => {
        try {
            const result = await admin({action: 'sync'});
            toast(result.woken?.length ? 'Memory workers woken. New summaries, diary copies and embeddings follow within a minute.' : 'No memory worker answered. Check System Health.', {kind: result.woken?.length ? 'status' : 'error'});
            readAdmin().catch(() => {});
        } catch (error) {
            fail(error, 'The memory workers could not be woken.');
        }
    });
    root.querySelector('[data-digest]').addEventListener('click', async () => {
        const npc = root.querySelector('[data-digest-npc]').value.trim();
        if (!npc) {
            toast('Type the NPC whose digest to rebuild.', {kind: 'error'});
            return;
        }
        if (!window.confirm(`Rebuild ${npc}'s middle-term digest from their remembered memories? The old digest can be restored with Undo.`)) return;
        try {
            done(`${npc}'s digest is being written again.`, await admin({action: 'digest.legacy', npc_name: npc}));
        } catch (error) {
            fail(error, 'The digest could not be rebuilt.');
        }
    });
    // Delete all memory summaries: typed words, checked again by the server; not audited, so no Undo.
    root.querySelector('[data-delete-summaries]').addEventListener('click', async () => {
        const words = 'DELETE ALL MEMORY SUMMARIES';
        const typed = window.prompt(`This deletes every summary memory for every NPC and cannot be undone. Events, diaries and digests stay.

Type ${words} to continue.`);
        if (typed === null) return;
        if (typed.trim() !== words) {
            toast('Nothing was deleted: the words did not match.', {kind: 'error'});
            return;
        }
        try {
            const result = await admin({action: 'delete_summaries', confirm: words});
            toast(`Deleted ${result.deleted} memory summaries.`);
            await load();
        } catch (error) {
            fail(error, 'The memory summaries could not be deleted.');
        }
    });
    const showHistory = async () => {
        status(historyStatus, 'Loading changes…');
        historyList.replaceChildren();
        try {
            const entries = await readAdmin();
            status(historyStatus, entries.length ? '' : 'No memory has been changed yet.');
            historyList.replaceChildren(...entries.map(entry => {
                const action = entry.undone_by ? h('span', {class: 'synth-pill', text: 'Undone'})
                    : entry.action === 'undo' ? '' : h('button', {type: 'button', class: 'btn-sm', text: 'Undo'});
                if (action instanceof HTMLButtonElement) {
                    action.addEventListener('click', async () => {
                        action.disabled = true;
                        if (await undo(entry.id)) showHistory(); else action.disabled = false;
                    });
                }
                const targets = Array.isArray(entry.target_ids) ? entry.target_ids : [];
                return h('li', {}, h('div', {class: 'roleplay-recent-head'},
                    h('strong', {text: (ACTIONS[entry.action] ?? entry.action) + ' · ' + targets.length + (targets.length === 1 ? ' memory' : ' memories')}),
                    h('span', {class: 'synth-muted', text: String(entry.created_at ?? '').slice(0, 19).replace('T', ' ') + ' · ' + (entry.channel ?? '')}),
                    action), h('div', {class: 'synth-muted synth-mono', text: 'IDs ' + targets.slice(0, 12).join(', ') + (targets.length > 12 ? ' …' : '')}));
            }));
        } catch (error) {
            if (error?.name !== 'AbortError') status(historyStatus, error.message || 'Changes could not be read.', 'error');
        }
    };
    root.querySelector('[data-history-open]').addEventListener('click', () => {
        historyDialog.showModal();
        showHistory();
    });
    historyDialog.querySelector('[data-close]').addEventListener('click', () => historyDialog.close());

    // ---- List ----
    const render = list => {
        items = list.items;
        rows.replaceChildren(...items.map(item => {
            const forgotten = item.status === 'forgotten';
            const edit = h('button', {type: 'button', class: 'btn-sm', text: 'Edit'});
            edit.addEventListener('click', () => openEdit(item));
            const toggle = h('button', {type: 'button', class: 'btn-sm' + (forgotten ? '' : ' danger'), text: forgotten ? 'Restore' : 'Forget'});
            toggle.addEventListener('click', () => setStatus(forgotten ? 'restore' : 'forget', [Number(item.rowid)]));
            return h('tr', {class: forgotten ? 'roleplay-forgotten' : null},
                h('td', {}, validId(item.rowid) ? h('input', {type: 'checkbox', value: String(item.rowid), 'data-pick': true, 'aria-label': 'Select memory ' + item.rowid}) : ''),
                h('td', {class: 'synth-mono', text: item.rowid}),
                h('td', {class: 'control-nowrap', text: time(item.localts)}),
                h('td', {class: 'roleplay-people', text: item.companions ?? ''}),
                h('td', {class: 'roleplay-text'}, h('div', {text: item.summary ?? ''}),
                    item.tags || item.location ? h('div', {class: 'synth-muted', text: [item.location, item.tags].filter(Boolean).join(' · ')}) : ''),
                h('td', {}, h('span', {class: 'synth-pill' + (forgotten ? '' : ' is-ok'), text: forgotten ? 'Forgotten' : 'Remembered'})),
                h('td', {class: 'control-nowrap'}, edit, ' ', toggle));
        }));
        rows.querySelectorAll('input[data-pick]').forEach(box => box.addEventListener('change', refreshChoice));
        refreshChoice();
        region.hidden = items.length === 0;
        const first = items.length ? state.offset + 1 : 0;
        status(line, items.length === 0
            ? (state.offset > 0 ? 'No memories on this page.' : filtered ? 'No memories match these filters.' : 'No memories yet. They are written as you talk with NPCs.')
            : `Showing ${first}–${state.offset + items.length} of ${list.total} memories.`);
        pager.hidden = list.total <= LIMIT && state.offset === 0;
        const previous = pager.querySelector('[data-previous]');
        const next = pager.querySelector('[data-next]');
        previous.hidden = state.offset === 0;
        previous.href = pageUrl({offset: Math.max(0, state.offset - LIMIT) || ''});
        next.hidden = state.offset + items.length >= list.total;
        next.href = pageUrl({offset: state.offset + LIMIT});
        pager.querySelector('[data-range]').textContent = 'Page ' + (Math.floor(state.offset / LIMIT) + 1) + ' of ' + Math.max(1, Math.ceil(list.total / LIMIT));
    };
    const load = async () => {
        const query = new URLSearchParams({limit: String(LIMIT), offset: String(state.offset), order: '-rowid'});
        if (state.status !== 'all') query.set('filter[status]', state.status);
        if (state.q) query.set('q', state.q);
        try {
            const list = await api.json(url.edit('/memory?' + query), {signal});
            if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('Memories could not be read.');
            render(list);
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Memories could not be read.', 'error');
        }
    };

    readAdmin().catch(() => {});
    load();
});
