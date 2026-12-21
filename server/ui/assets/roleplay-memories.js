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

    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        let date = null;
        if (value instanceof Date) date = value;
        else if (typeof value === 'number' && Number.isFinite(value)) date = new Date(value > 1e12 ? value : value * 1000);
        else {
            const text = String(value).trim();
            if (!text) return '';
            const iso = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/.exec(text);
            date = iso ? new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00') : `${iso[1]}T${iso[2]}Z`) : new Date(text);
        }
        if (!date || Number.isNaN(date.getTime())) return String(value ?? '');
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);
    const isoOfSeconds = seconds => Number(seconds) > 0 ? new Date(Number(seconds) * 1000).toISOString() : '';
    const time = seconds => Number(seconds) > 0 ? formatLocalTime(isoOfSeconds(seconds)) : '';
    // Upgrade edit and read-only Change History dialogs to shared .synth-dialog-* framing.
    const upgradeDialog = (dlg, isReadOnly) => {
        const head = dlg?.querySelector('.control-dialog-head');
        if (!head) return;
        head.classList.add('synth-dialog-head');
        const actionsBox = head.querySelector('.control-dialog-actions');
        const saveBtn = actionsBox?.querySelector('button[type="submit"]');
        const oldClose = actionsBox?.querySelector('[data-close]');
        actionsBox?.remove();
        const closeX = h('button', {type: 'button', class: 'synth-dialog-close', 'data-close': true, 'aria-label': 'Close', text: '×'});
        head.append(closeX);
        const footBtn = oldClose || h('button', {type: 'button', 'data-close': true, text: 'Close'});
        footBtn.textContent = isReadOnly ? 'Close' : 'Cancel';
        const host = dlg.querySelector('form') || dlg;
        host.append(h('div', {class: 'synth-dialog-foot'}, footBtn, saveBtn || null));
    };
    upgradeDialog(editDialog, false);
    upgradeDialog(historyDialog, true);
    const openTypedConfirm = ({title, description, word, okLabel}) => new Promise(resolve => {
        const input = h('input', {type: 'text', name: 'confirm', autocomplete: 'off', spellcheck: 'false'});
        const okBtn = h('button', {type: 'submit', class: 'danger', disabled: true, text: okLabel});
        const cancelBtn = h('button', {type: 'button', text: 'Cancel'});
        const closeBtn = h('button', {type: 'button', class: 'synth-dialog-close', 'aria-label': 'Close', text: '×'});
        const confirmDialog = h('dialog', {class: 'roleplay-confirm-dialog', 'aria-labelledby': 'memories-confirm-title'},
            h('form', {method: 'dialog'},
                h('div', {class: 'synth-dialog-head'},
                    h('h2', {id: 'memories-confirm-title', class: 'synth-keep-case', text: title}), closeBtn),
                h('p', {text: description}),
                h('label', {class: 'roleplay-confirm-label synth-keep-case'}, h('span', {}, 'Type ', h('code', {text: word}), ' to confirm'), input),
                h('div', {class: 'synth-dialog-foot'}, cancelBtn, okBtn)));
        let settled = false;
        const finish = confirmed => {
            if (settled) return;
            settled = true;
            confirmDialog.close();
            confirmDialog.remove();
            resolve(confirmed);
        };
        input.addEventListener('input', () => { okBtn.disabled = input.value.trim() !== word; });
        cancelBtn.addEventListener('click', () => finish(false));
        closeBtn.addEventListener('click', () => finish(false));
        confirmDialog.addEventListener('cancel', event => { event.preventDefault(); finish(false); });
        confirmDialog.querySelector('form').addEventListener('submit', event => {
            event.preventDefault();
            if (input.value.trim() !== word) return;
            finish(true);
        });
        root.append(confirmDialog);
        confirmDialog.showModal();
        input.focus();
    });
    const validId = id => (typeof id === 'number' || typeof id === 'string') && /^[1-9][0-9]*$/.test(id) && Number.isSafeInteger(Number(id));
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
        const picked = items.filter(item => validId(item.rowid) && ids.includes(Number(item.rowid)));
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
    const pickedWith = wanted => items.filter(item => validId(item.rowid) && chosen().includes(Number(item.rowid)) && (item.status === 'forgotten') === wanted).map(item => Number(item.rowid));
    forgetSelected.addEventListener('click', () => setStatus('forget', pickedWith(false)));
    restoreSelected.addEventListener('click', () => setStatus('restore', pickedWith(true)));

    // ---- Edit ----
    let editing = null;
    const editStatus = editDialog.querySelector('[data-edit-status]');
    const lockEdit = busy => {
        for (const field of ['summary', 'companions', 'tags']) editForm.elements[field].readOnly = busy;
        editForm.querySelector('[type="submit"]').disabled = busy;
    };
    const openEdit = item => {
        // A reopened record starts a new edit even when its row ID is unchanged.
        editing = {...item};
        lockEdit(false);
        editDialog.querySelector('[data-edit-title]').textContent = 'Edit Memory';
        editForm.elements.summary.value = item.summary ?? '';
        editForm.elements.companions.value = item.companions ?? '';
        editForm.elements.tags.value = item.tags ?? '';
        status(editStatus, '');
        editDialog.showModal();
    };
    editDialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => editDialog.close()));
    editForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!editing || !editDialog.open || editForm.querySelector('[type="submit"]').disabled) return;
        const session = editing;
        lockEdit(true);
        status(editStatus, 'Saving…');
        try {
            const result = await admin({action: 'edit', id: Number(editing.rowid), revision: Number(editing.revision ?? 0), fields: {
                summary: editForm.elements.summary.value, companions: editForm.elements.companions.value, tags: editForm.elements.tags.value,
            }});
            if (editing === session && editDialog.open) editDialog.close();
            done('Memory saved. Its embedding is refreshed by the memory workers.', result);
        } catch (error) {
            // A late conflict still invalidates the list, even after the original dialog closed.
            if (error.status === 409) load();
            if (editing !== session || !editDialog.open) return;
            lockEdit(false);
            if (error?.name === 'AbortError') return;
            status(editStatus, error.status === 409 ? 'Someone changed this memory in the meantime. Close and edit the latest version again.' : error.message || 'The memory could not be saved.', 'error');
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
        const confirmed = await openTypedConfirm({
            title: 'Delete all memory summaries?',
            description: 'This deletes every summary memory for every NPC and cannot be undone. Events, diaries and digests stay.',
            word: words,
            okLabel: 'Delete All Summaries',
        });
        if (!confirmed) return;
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
                return h('li', {title: targets.length ? 'Memory IDs: ' + targets.slice(0, 12).join(', ') : null}, h('div', {class: 'roleplay-recent-head'},
                    h('strong', {text: (ACTIONS[entry.action] ?? entry.action) + ' · ' + targets.length + (targets.length === 1 ? ' memory' : ' memories')}),
                    h('span', {class: 'synth-muted'}, h('time', {class: 'control-time', datetime: String(entry.created_at ?? ''), title: String(entry.created_at ?? ''), text: formatLocalTime(entry.created_at)}), entry.channel ? ' · ' + entry.channel : ''),
                    action));
            }));
        } catch (error) {
            if (error?.name !== 'AbortError') status(historyStatus, error.message || 'Changes could not be read.', 'error');
        }
    };
    root.querySelector('[data-history-open]').addEventListener('click', () => {
        historyDialog.showModal();
        showHistory();
    });
    historyDialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => historyDialog.close()));
    historyDialog.addEventListener('click', event => { if (event.target === historyDialog) historyDialog.close(); });

    // ---- List ----
    const inspector = root.querySelector('#memory-inspector');
    const details = inspector.querySelector('[data-details]');
    rows.addEventListener('keydown', event => {
        const buttons = [...rows.querySelectorAll('.memory-row')];
        const index = buttons.indexOf(event.target);
        if (index < 0 || !['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const target = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 :
            Math.max(0, Math.min(buttons.length - 1, index + (event.key === 'ArrowDown' ? 1 : -1)));
        buttons[target].focus();
    });
    // Resolve the URL hint against fresh rows before showing actions.
    const requested = params.getAll('memory');
    let selectedId = requested.length === 1 && validId(requested[0]) ? Number(requested[0]) : null;
    const remember = id => {
        selectedId = id;
        const address = new URL(window.location.href);
        if (id === null) address.searchParams.delete('memory');
        else address.searchParams.set('memory', String(id));
        history.replaceState(history.state, '', address);
    };
    if (requested.length && selectedId === null) remember(null);
    const retry = h('button', {type: 'button', class: 'btn-sm', hidden: true, text: 'Retry loading memories'});
    line.after(retry);
    line.tabIndex = -1;
    let returnFocus = null;
    // A conflict refresh can replace the opener while the user reviews their draft.
    editDialog.addEventListener('close', () => {
        if (signal.aborted || editDialog.open || selectedId !== Number(editing?.rowid)) return;
        if (document.activeElement !== document.body && !editDialog.contains(document.activeElement)) return;
        if (inspector.hidden) returnFocus = 'edit';
        else details.querySelector('[data-memory-action="edit"]')?.focus();
    });
    const render = list => {
        items = list.items;
        const counts = new Map();
        for (const {rowid} of items) {
            if (!validId(rowid)) continue;
            const id = Number(rowid);
            counts.set(id, (counts.get(id) ?? 0) + 1);
        }
        const unique = id => validId(id) && counts.get(Number(id)) === 1;
        const missing = selectedId !== null && !unique(selectedId);
        let selectedButton;
        rows.replaceChildren();
        details.textContent = items.length ? 'Choose a memory to read its full text and edit it.' : '';
        inspector.hidden = !items.length;
        let day, group;
        for (const item of items) {
            const rawIso = isoOfSeconds(item.localts);
            const stamp = time(item.localts);
            const split = stamp.lastIndexOf(' ');
            const date = split > 0 ? stamp.slice(0, split).replace(/\u00a0/g, ' ') : (stamp || 'Time not recorded');
            const clock = split > 0 ? stamp.slice(split + 1) : '';
            if (date !== day) {
                day = date;
                group = h('ol', {class: 'memory-rows'});
                rows.append(h('h3', {class: 'memory-day', text: day}), group);
            }
            const forgotten = item.status === 'forgotten';
            const button = h('button', {type: 'button', class: 'memory-row', 'aria-pressed': 'false', 'aria-controls': inspector.id, title: 'Memory #' + item.rowid},
                h('span', {class: 'memory-row-meta'}, clock ? h('strong', {class: 'control-time', title: rawIso || null, text: clock}) : null,
                    forgotten ? h('span', {text: 'Forgotten'}) : null, item.companions || 'Memory'),
                h('span', {class: 'memory-row-text', text: item.summary ?? ''}));
            const id = unique(item.rowid) ? Number(item.rowid) : null;
            const inspect = moveFocus => {
                if (moveFocus) remember(id);
                rows.querySelector('[aria-pressed="true"]')?.setAttribute('aria-pressed', 'false');
                button.setAttribute('aria-pressed', 'true');
                const back = h('button', {type: 'button', class: 'memory-back', 'data-memory-action': 'back', text: 'Back to timeline'});
                back.addEventListener('click', () => button.focus());
                const edit = h('button', {type: 'button', class: 'btn-sm', 'data-memory-action': 'edit', text: 'Edit'});
                edit.addEventListener('click', () => openEdit(item));
                const toggle = h('button', {type: 'button', class: 'btn-sm' + (forgotten ? '' : ' danger'), 'data-memory-action': 'toggle', text: forgotten ? 'Restore' : 'Forget'});
                toggle.addEventListener('click', () => setStatus(forgotten ? 'restore' : 'forget', [Number(item.rowid)]));
                details.replaceChildren(back,
                    h('div', {class: 'synth-muted', title: 'Memory #' + item.rowid + (rawIso ? ' · ' + rawIso : '')}, stamp ? h('time', {class: 'control-time', datetime: rawIso, title: rawIso, text: stamp}) : null, stamp ? ' · ' : '', forgotten ? 'Forgotten' : 'Remembered'),
                    h('p', {class: 'memory-full', text: item.summary ?? ''}),
                    h('div', {class: 'synth-muted', text: [item.companions, item.location, item.tags].filter(Boolean).join(' · ')}),
                    id === null ? 'This memory has no unique ID on this page.' : h('div', {class: 'synth-toolbar'}, edit, toggle));
                inspector.scrollTop = 0;
                if (moveFocus && window.matchMedia('(max-width: 900px)').matches) inspector.focus();
            };
            button.addEventListener('click', () => inspect(true));
            if (id !== null && id === selectedId) {
                selectedButton = button;
                inspect(false);
            }
            group.append(h('li', {class: forgotten ? 'roleplay-forgotten' : null},
                id !== null ? h('input', {type: 'checkbox', autocomplete: 'off', value: String(item.rowid), 'data-pick': true, 'aria-label': 'Select memory ' + item.rowid}) : null,
                button));
        }
        rows.querySelectorAll('input[data-pick]').forEach(box => box.addEventListener('change', refreshChoice));
        refreshChoice();
        region.hidden = items.length === 0;
        if (selectedButton) {
            // Reveal the row inside the list without scrolling the page away from the inspector.
            const box = selectedButton.getBoundingClientRect();
            const bounds = region.getBoundingClientRect();
            if (box.top < bounds.top + rows.querySelector('.memory-day').offsetHeight || box.bottom > bounds.bottom) {
                region.scrollTop += box.top - bounds.top - bounds.height / 2 + box.height / 2;
            }
            if (returnFocus && document.activeElement === document.body) {
                const target = returnFocus === 'row' ? selectedButton : details.querySelector('[data-memory-action="' + returnFocus + '"]');
                target?.focus();
            }
        }
        returnFocus = null;
        const first = items.length ? state.offset + 1 : 0;
        const summary = items.length === 0
            ? (state.offset > 0 ? 'No memories on this page.' : filtered ? 'No memories match these filters.' : 'No memories yet. They are written as you talk with NPCs.')
            : `Showing ${first}–${state.offset + items.length} of ${list.total} memories.`;
        status(line, missing ? 'The selected memory is missing or appears more than once on this page. ' + summary : summary);
        pager.hidden = list.total <= LIMIT && state.offset === 0;
        const previous = pager.querySelector('[data-previous]');
        const next = pager.querySelector('[data-next]');
        previous.hidden = state.offset === 0;
        previous.href = pageUrl({offset: Math.max(0, state.offset - LIMIT) || ''});
        next.hidden = state.offset + items.length >= list.total;
        next.href = pageUrl({offset: state.offset + LIMIT});
        pager.querySelector('[data-range]').textContent = 'Page ' + (Math.floor(state.offset / LIMIT) + 1) + ' of ' + Math.max(1, Math.ceil(list.total / LIMIT));
        selectAll.disabled = !items.length;
        if (missing) remember(null);
    };
    let listVersion = 0;
    const load = async () => {
        if (signal.aborted) return;
        const version = ++listVersion;
        const active = document.activeElement;
        const retrying = active === retry;
        retry.hidden = true;
        status(line, 'Loading memories…');
        if (active !== document.body) {
            returnFocus = details.contains(active) ? active.dataset.memoryAction :
                active === rows.querySelector('[aria-pressed="true"]') ? 'row' : null;
        }
        selectAll.disabled = true;
        region.hidden = inspector.hidden = pager.hidden = true;
        items = [];
        rows.replaceChildren();
        details.replaceChildren();
        refreshChoice();
        const query = new URLSearchParams({limit: String(LIMIT), offset: String(state.offset), order: '-rowid'});
        if (state.status !== 'all') query.set('filter[status]', state.status);
        if (state.q) query.set('q', state.q);
        try {
            const list = await api.json(url.edit('/memory?' + query), {signal});
            if (signal.aborted || version !== listVersion) return;
            if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('Memories could not be read.');
            render(list);
            if (retrying && document.activeElement === document.body) {
                (rows.querySelector('[aria-pressed="true"]') ?? line).focus();
            }
        } catch (error) {
            if (signal.aborted || version !== listVersion) return;
            returnFocus = null;
            region.hidden = inspector.hidden = pager.hidden = true;
            items = [];
            rows.replaceChildren();
            refreshChoice();
            details.replaceChildren();
            if (error?.name === 'AbortError') return;
            status(line, error.message || 'Memories could not be read.', 'error');
            retry.hidden = false;
            if (retrying && document.activeElement === document.body) retry.focus();
        }
    };

    retry.addEventListener('click', load);
    readAdmin().catch(() => {});
    load();
});
