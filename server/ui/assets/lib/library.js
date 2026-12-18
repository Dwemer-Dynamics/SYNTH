/**
 * SynthUi.library: the shared list of the library pages (NPC Biographies, Descriptions, World Knowledge), in the shape
 * of chevo's library-source.js and library-list.js. Loaded only by layouts/library.twig, after the shell's lib files.
 *
 * Every row has a Source, named the same on each page: Stock (shipped with SYNTH, never changed here) or Custom (yours,
 * typed here or uploaded on the classic page); a Custom row with a stock row of the same key carries "replaces stock".
 * World Knowledge adds Removed: your articles taken out of use, kept so they can be recovered.
 *
 * SynthUi.library.mount(ctx, config) fills layouts/library.twig's toolbar, table, pager and edit dialog. config:
 *   noun          plural noun of the count line ("biographies").
 *   sources       source keys offered by the Source filter, besides All ('stock', 'custom', 'removed').
 *   load({listAll}) resolves every row: {id, source, replaces, name, text, ...page data}. name drives the letter filter and
 *                 the order; text is what Search matches (lower case is applied here).
 *   columns       [{label, cell(row) -> Node|string, class}]; the Source and Actions columns are added here.
 *   actions(row)  [{label, run(row), danger, title}] buttons of one row.
 * It returns {reload, edit(title, fields, values), write(run, done), offerUndo(text, undo)}:
 *   edit opens the dialog with fields [{name, label, kind: 'text'|'textarea', required, maxlength, readonly, help}] and
 *   resolves the trimmed values, or null on Cancel. write runs one change, toasts `done`, reloads, and keeps the API's
 *   own refusal text. offerUndo shows one Undo button under the toolbar until the next change.
 * Every value from a row enters the page as text (SynthUi.h); nothing becomes markup.
 * mount also wires the Batch card's CSV tools (R13c): Import CSV (multipart POST /api/v1/library/{kind}/import), Delete all
 * of yours (typed words, checked again by the server) and, for World Knowledge, Sync stock catalog; each reloads the list.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};
    const LABELS = {stock: 'Stock', custom: 'Custom', removed: 'Removed'};
    const HINTS = {stock: 'Shipped with SYNTH; never changed here', custom: 'Yours: typed here or uploaded', removed: 'Yours, taken out of use; it can be recovered'};
    const PAGE = 50;
    const LETTERS = ['#', ...'ABCDEFGHIJKLMNOPQRSTUVWXYZ'];

    const badge = (h, row, labels, hints) => h('span', {class: 'library-source'},
        h('span', {class: 'synth-pill library-source-' + row.source, title: hints[row.source], text: labels[row.source] || row.source}),
        row.replaces ? h('small', {class: 'synth-muted', text: 'replaces ' + labels.stock.toLowerCase()}) : null);
    const letterOf = name => {
        const first = String(name || '').trim().charAt(0).toUpperCase();
        return first >= 'A' && first <= 'Z' ? first : '#';
    };

    const mount = (ctx, config) => {
        // Keep existing stock bookmarks when a library includes other read-only sources.
        const labels = config.stockLabel ? {...LABELS, stock: config.stockLabel} : LABELS;
        const hints = config.stockHint ? {...HINTS, stock: config.stockHint} : HINTS;
        const {root, h, api, status, toast, signal} = ctx;
        const q = selector => root.querySelector(selector);
        const line = q('[data-library-status]');
        const undoBox = q('[data-library-undo]');
        const head = q('[data-library-head]');
        const body = q('[data-library-rows]');
        const pager = q('[data-library-pager]');
        const lettersBox = q('[data-library-letters]');
        const sourcesBox = q('[data-library-sources]');
        const categories = q('[data-library-categories]');
        const sortBox = q('[data-library-sort]');
        const search = q('[data-library-search]');
        const dialog = q('[data-library-dialog]');
        const form = dialog.querySelector('form');
        const params = new URLSearchParams(window.location.search);
        const state = {
            ...(categories ? {category: params.get('category') || ''} : {}),
            ...(sortBox ? {order: params.get('order') === 'desc' ? 'desc' : ''} : {}),
            source: ['', ...config.sources].includes(params.get('source') ?? '') ? params.get('source') ?? '' : '',
            letter: LETTERS.includes(params.get('letter') ?? '') ? params.get('letter') : '',
            q: (params.get('q') ?? '').slice(0, 128),
            page: /^[1-9][0-9]{0,5}$/.test(params.get('page') ?? '') ? Number(params.get('page')) : 1,
        };
        let rows = [];
        let busy = false;
        // Ends the open edit dialog with null (Cancel, the close button, Escape); set while a dialog is open.
        let dismiss = null;
        let loaded = false;
        search.elements.q.value = state.q;
        head.replaceChildren(h('tr', {}, config.columns.map(column => h('th', {scope: 'col', class: column.class, text: column.label})),
            h('th', {scope: 'col', text: 'Source'}), h('th', {scope: 'col', text: 'Actions'})));

        // The filters live in the address, so a reload or a shared link opens the same view.
        const remember = () => {
            const next = new URLSearchParams(window.location.search);
            Object.entries(state).forEach(([key, value]) => {
                if (value === '' || (key === 'page' && value === 1)) next.delete(key); else next.set(key, String(value));
            });
            window.history.replaceState(null, '', window.location.pathname + '?' + next.toString());
        };
        const set = changes => {
            Object.assign(state, changes);
            remember();
            render();
            // A new result set starts at its first row, even when the table reuses its viewport.
            body.closest('.synth-table-scroll')?.scrollTo({top: 0});
        };

        const filterButton = (label, active, changes, title) => {
            const button = h('button', {type: 'button', class: 'library-filter' + (active ? ' is-active' : ''), 'aria-pressed': active ? 'true' : 'false', title, text: label});
            button.addEventListener('click', () => {
                const group = button.parentElement;
                set({...changes, page: 1});
                group.querySelector('[aria-pressed="true"]')?.focus({preventScroll: true});
            });
            return button;
        };

        const render = () => {
            const counts = {};
            rows.forEach(row => { counts[row.source] = (counts[row.source] || 0) + 1; });
            sourcesBox.replaceChildren(...['', ...config.sources].map(source => filterButton(
                (source ? labels[source] : 'All') + ' ' + (source ? counts[source] || 0 : rows.filter(row => row.source !== 'removed').length),
                state.source === source, {source}, source ? hints[source] : 'Everything in use')));
            lettersBox.replaceChildren(filterButton('All', state.letter === '', {letter: ''}),
                ...LETTERS.map(letter => filterButton(letter, state.letter === letter, {letter})));

            // Only libraries with a name-ordered list opt into reversing it before pagination.
            sortBox?.replaceChildren(filterButton('Ascending', !state.order, {order: ''}),
                filterButton('Descending', state.order === 'desc', {order: 'desc'}));
            if (categories) {
                const names = new Set(rows.map(row => row.category).filter(Boolean));
                if (state.category) names.add(state.category);
                categories.replaceChildren(...['', ...Array.from(names).sort((a, b) => a.localeCompare(b))]
                    .map(category => filterButton(category || 'All Categories', state.category === category, {category})));
                const letterFilter = lettersBox.closest('details');
                if (letterFilter && state.letter) letterFilter.open = true;
            }
            const needle = state.q.toLowerCase();
            const shown = rows.filter(row => (state.source === '' ? row.source !== 'removed' : row.source === state.source)
                && (!state.category || row.category === state.category)
                && (state.letter === '' || letterOf(row.name) === state.letter)
                && (needle === '' || row.text.toLowerCase().includes(needle)));
            if (state.order === 'desc') shown.reverse();
            const pages = Math.max(1, Math.ceil(shown.length / PAGE));
            const page = Math.min(state.page, pages);
            const slice = shown.slice((page - 1) * PAGE, page * PAGE);
            body.replaceChildren(...slice.map(row => h('tr', {},
                config.columns.map(column => h('td', {class: column.class}, column.cell(row))),
                h('td', {}, badge(h, row, labels, hints)),
                h('td', {class: 'library-actions'}, config.actions(row).map(action => {
                    const button = h('button', {type: 'button', class: 'btn-sm' + (action.danger ? ' danger' : ''), title: action.title, text: action.label, disabled: action.disabled});
                    button.addEventListener('click', () => action.run(row));
                    return button;
                })))));
            if (!slice.length) {
                body.replaceChildren(h('tr', {}, h('td', {colspan: config.columns.length + 2, class: 'synth-muted', text: loaded ? 'Nothing matches these filters.' : 'Loading…'})));
            }
            if (loaded) {
                status(line, shown.length ? 'Showing ' + ((page - 1) * PAGE + 1) + '–' + Math.min(page * PAGE, shown.length) + ' of ' + shown.length + ' ' + config.noun + (pages > 1 ? ' · page ' + page + ' of ' + pages : '') : 'No ' + config.noun + ' match.');
            }
            pager.hidden = pages <= 1;
            const pageButton = (label, target, current) => {
                const button = h('button', {type: 'button', class: 'btn-sm' + (current ? ' is-active' : ''), text: label, disabled: target < 1 || target > pages || current, 'aria-current': current ? 'page' : null});
                button.addEventListener('click', () => { set({page: target}); head.closest('table')?.scrollIntoView({block: 'start'}); });
                return button;
            };
            const numbers = [];
            for (let n = Math.max(1, page - 2); n <= Math.min(pages, page + 2); n++) numbers.push(pageButton(String(n), n, n === page));
            pager.replaceChildren(pageButton('« Previous', page - 1, false), ...numbers, pageButton('Next »', page + 1, false));
        };

        const reload = async () => {
            try {
                rows = await config.load({listAll});
                loaded = true;
                render();
            } catch (error) {
                if (error?.name !== 'AbortError') status(line, 'The list could not be loaded: ' + error.message, 'error');
            }
        };

        // Every page of one edit API list, at the API's largest page size.
        const listAll = async (path, query = '') => {
            const items = [];
            for (let offset = 0; ; offset += 500) {
                const page = await api.json(ctx.url.edit(path) + '?limit=500&offset=' + offset + query, {signal});
                items.push(...(page.items || []));
                if (items.length >= page.total || !(page.items || []).length) return items;
            }
        };

        const offerUndo = (text, undo, retry = false) => {
            const button = h('button', {type: 'button', class: 'btn-sm', text: 'Undo'});
            button.addEventListener('click', async () => {
                if (busy) return;
                if (!await write(undo, 'Restored.') && retry && !signal.aborted) undoBox.hidden = false;
            });
            undoBox.replaceChildren(h('span', {text}), button);
            undoBox.hidden = false;
        };

        let pendingDeletion = null;

        // One change, then a fresh list. A refusal keeps the API's own fixed text.
        const write = async (run, done) => {
            if (busy) return false;
            if (pendingDeletion && run !== pendingDeletion) {
                status(line, 'Check the unconfirmed deletion before making another change.', 'error');
                return false;
            }
            busy = true;
            if (!config.collection) undoBox.hidden = true;
            root.setAttribute('aria-busy', 'true');
            let failure = '';
            try {
                const answer = await run();
                undoBox.hidden = true;
                toast(typeof done === 'function' ? done(answer) : done);
            } catch (error) {
                if (error?.name === 'AbortError') return false;
                failure = error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message;
                toast(failure, {kind: 'error'});
            } finally {
                if (!signal.aborted) await reload();
                busy = false;
                root.removeAttribute('aria-busy');
            }
            if (failure) status(line, failure, 'error');
            return failure === '';
        };

        // Only authored descriptions and biographies use this contract. Never infer absence from a list.
        const validRevision = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
        const address = item => ctx.url.edit(config.collection + '/' + config.keys.map(k => encodeURIComponent(item[k])).join('/'));
        const matchesKey = (item, record) => item && validRevision(item.revision)
            && config.keys.every(k => item[k] === record[k])
            && (!config.keys.includes('plugin') || ['manual', 'import'].includes(item.origin));
        const exact = async (record, purpose = 'read') => {
            const params = new URLSearchParams({exact: '1'});
            config.keys.forEach(k => params.set(k, record[k]));
            const answer = await api.json(ctx.url.edit(config.collection) + '?' + params, {signal});
            if (answer.ok === true && answer.absent === true && answer.item === null) {
                // Database case folding can differ from JavaScript. Compare replies with the spelling the server will store.
                if (purpose === 'create' && config.keys.includes('npc_name')) {
                    const name = answer.insert_name;
                    if (typeof name !== 'string' || !name.trim() || [...name].length > 128) {
                        throw new Error('Could not verify the biography name. Check the server version.');
                    }
                    record.npc_name = name;
                }
                return null;
            }
            if (answer.ok === true && answer.absent === false) {
                const item = answer.item;
                if (matchesKey(item, record)) return item;
                // An alias proves a conflicting biography exists, never that a save succeeded.
                if (purpose === 'deletion' && config.keys.includes('npc_name') && validRevision(item?.revision)
                    && typeof item.npc_name === 'string' && item.npc_name.trim() && record.biography_alias?.trim()
                    && item.biography_alias?.trim() === record.biography_alias.trim()) return item;
            }
            throw new Error('Could not verify the saved entry. Check the server version.');
        };

        // If even the confirming read fails, the next Save for this key only checks the stored values.
        const unconfirmed = new Map();
        const store = async (draft, editing) => {
            const record = {...draft};
            const key = address(record);
            const pending = unconfirmed.get(key);
            if (pending) Object.assign(record, pending);
            const current = await exact(record, !editing && !pending ? 'create' : 'read');
            const body = {...record};
            if (editing) config.keys.forEach(k => delete body[k]);
            const matches = item => matchesKey(item, record) && Object.keys(body).every(k =>
                Object.hasOwn(item, k) && item[k] === body[k]);
            if (unconfirmed.delete(key)) {
                if (matches(current)) return;
                throw new Error('Save unconfirmed. Review your draft before retrying.');
            }
            if (editing ? !current || current.revision !== editing.revision : current) {
                throw new Error(editing ? 'This entry changed. Copy your draft and reopen the entry.'
                    : 'An entry with this key already exists. Choose a different key or edit that entry.');
            }
            const target = editing ? key + '?expected_revision=' + editing.revision
                : ctx.url.edit(config.collection) + '?expected_revision=absent';
            try {
                const result = await api.json(target, {method: editing ? 'PATCH' : 'POST', body: editing ? body : draft, purpose: api.EDIT, signal});
                if (result.ok === true && (result.changed === true || (editing && result.changed === false))
                    && matches(result.item)) return;
            } catch (error) {
                if (signal.aborted || (!error.unknown && error.status >= 400 && error.status < 500)) throw error;
            }
            unconfirmed.set(key, Object.fromEntries(config.keys.map(k => [k, record[k]])));
            const saved = await exact(record);
            unconfirmed.delete(key);
            if (!matches(saved)) throw new Error('Save unconfirmed. Check the saved entry before retrying.');
        };

        const removeAuthored = async (item, snapshot, label) => {
            // Undo posts the full record, including JSON escaping, through the edit API.
            if (new Blob([JSON.stringify(snapshot)]).size > 1048576) {
                toast('This entry is too large to restore. Nothing was deleted.', {kind: 'error'});
                return;
            }
            // An uncertain DELETE may only be checked, never replayed. Keep the snapshot across read failures.
            const previousUndo = undoBox.hidden ? [] : [...undoBox.childNodes];
            let uncertain = false;
            const check = async () => {
                const current = await exact(item, 'deletion');
                uncertain = false;
                if (pendingDeletion === check) {
                    pendingDeletion = null;
                    undoBox.replaceChildren(...previousUndo);
                    undoBox.hidden = !previousUndo.length;
                }
                if (current) throw new Error('An entry still exists. Review it before deleting.');
            };
            const remove = async () => {
                if (!validRevision(item.revision)) throw new Error('Missing revision. Reload before deleting.');
                try {
                    const result = await api.json(address(item) + '?expected_revision=' + item.revision,
                        {method: 'DELETE', purpose: api.EDIT, signal});
                    if (result.ok === true && result.changed === true && result.deleted === true) return;
                } catch (error) {
                    if (signal.aborted || (!error.unknown && error.status >= 400 && error.status < 500)) throw error;
                }
                uncertain = true;
                await check();
            };
            const confirm = async run => {
                if (busy) return;
                if (await write(run, label + ' deleted.')) {
                    offerUndo('Deleted ' + label + '.', () => store(snapshot, null), true);
                } else if (uncertain && !signal.aborted) {
                    pendingDeletion = check;
                    const button = h('button', {type: 'button', class: 'btn-sm', text: 'Check deletion'});
                    button.addEventListener('click', () => confirm(check));
                    undoBox.replaceChildren(h('span', {text: 'Deletion unconfirmed for ' + label + '.'}), button);
                    undoBox.hidden = false;
                }
            };
            await confirm(remove);
        };

        // Return a field to focus after the dialog re-enables its controls on refusal.
        const authored = (title, fields, values, prepare) => {
            const notice = h('div', {role: 'alert', class: 'synth-status', hidden: true});
            form.querySelector('.library-dialog-actions').before(notice);
            const save = async draft => {
                const {record, editing, done, error, field} = prepare(draft);
                const missing = fields.find(f => f.required && !draft[f.name]);
                notice.hidden = false;
                if (missing || error) {
                    status(notice, missing ? missing.label + ' is required.' : error, 'error');
                    return {field: missing?.name || field};
                }
                status(notice, 'Checking the saved entry…');
                if (await write(() => store(record, editing), done)) return true;
                status(notice, line.textContent || 'Save unconfirmed. Check the saved entry.', 'error');
                return {};
            };
            return edit(title, fields, values, {save}).finally(() => notice.remove());
        };

        // The edit dialog: one labelled control per field, filled from values; resolves the trimmed values or null.
        // An optional layout groups the generated labels. A save callback keeps the draft open until confirmed.
        const edit = (title, fields, values = {}, options = {}) => new Promise(resolve => {
            dialog.querySelector('[data-library-dialog-title]').textContent = title;
            const box = dialog.querySelector('[data-library-fields]');
            box.replaceChildren(...fields.map(field => {
                const control = h(field.kind === 'textarea' ? 'textarea' : 'input', {
                    name: field.name, maxlength: field.maxlength || null, required: Boolean(field.required), readonly: Boolean(field.readonly),
                    rows: field.kind === 'textarea' ? (field.rows || 4) : null, type: field.kind === 'textarea' ? null : 'text',
                    autocomplete: 'off', spellcheck: field.kind === 'textarea' ? 'true' : 'false',
                    'aria-describedby': field.help ? 'library-help-' + field.name : null,
                });
                control.value = values[field.name] ?? '';
                return h('label', {class: 'library-field' + (field.kind === 'textarea' ? ' is-wide' : '')},
                    h('span', {text: field.label + (field.required ? ' *' : '')}), control,
                    field.help ? h('small', {class: 'synth-muted', id: 'library-help-' + field.name, text: field.help}) : null);
            }));
            if (options.layout) {
                options.layout(box);
                box.scrollTop = 0;
            }
            const opener = document.activeElement;
            const baseline = options.save ? fields.map(field => form.elements[field.name].value) : [];
            let saving = false;
            let lastField;
            const rememberField = event => {
                if (box.contains(event.target) && !event.target.readOnly) lastField = event.target;
            };
            form.addEventListener('focusin', rememberField);
            const finish = result => {
                form.removeEventListener('submit', submit);
                form.removeEventListener('focusin', rememberField);
                dismiss = null;
                dialog.close();
                if (options.save && !opener?.isConnected) body.closest('.synth-table-scroll')?.focus({preventScroll: true});
                resolve(result);
            };
            const submit = async event => {
                event.preventDefault();
                if (saving) return;
                if (event.submitter?.value !== 'save') { dismiss(); return; }
                if (!form.reportValidity()) return;
                const draft = Object.fromEntries(fields.map(field => [field.name, String(form.elements[field.name].value).trim()]));
                if (options.save) {
                    let focus;
                    saving = true;
                    const controls = [...form.elements].filter(node => !node.disabled);
                    controls.forEach(node => { node.disabled = true; });
                    try {
                        const result = await options.save(draft);
                        if (result !== true) {
                            if (result) focus = result.field ? form.elements.namedItem(result.field) : lastField;
                            return;
                        }
                    } finally {
                        controls.forEach(node => { node.disabled = false; });
                        saving = false;
                        focus?.focus();
                    }
                }
                finish(draft);
            };
            // Not the dialog's close event: it fires after close(), so it would end a dialog reopened in the meantime.
            dismiss = () => {
                if (saving) return;
                if (options.save && fields.some((field, index) => form.elements[field.name].value !== baseline[index])
                    && !window.confirm('Discard unsaved changes?')) return;
                finish(null);
            };
            form.addEventListener('submit', submit);
            dialog.showModal();
            box.querySelector('input:not([readonly]), textarea')?.focus();
        });
        dialog.querySelector('[data-library-close]').addEventListener('click', () => dismiss?.());
        dialog.addEventListener('cancel', event => { event.preventDefault(); dismiss?.(); });

        search.addEventListener('submit', event => {
            event.preventDefault();
            set({q: search.elements.q.value.trim().slice(0, 128), page: 1});
        });
        // ---- The Batch card's CSV tools (R13c). Writes carry the session token (data-csrf) and the edit API header. ----
        const files = root.querySelector('[data-library-files]');
        if (files) {
            const kind = files.dataset.kind;
            const filesLine = root.querySelector('[data-library-files-status]');
            const post = (action, body) => ctx.api.json(ctx.url.root('/library/' + kind + '/' + action),
                {method: 'POST', purpose: ctx.api.EDIT, body: {...body, csrf_token: root.dataset.csrf || ''}, signal: ctx.signal});
            const run = async (button, work) => {
                button.disabled = true;
                try {
                    await work();
                    await reload();
                } catch (error) {
                    if (error?.name !== 'AbortError') ctx.status(filesLine, error.message || 'The change failed.', 'error');
                } finally {
                    button.disabled = false;
                }
            };
            const importForm = files.querySelector('[data-library-import]');
            importForm.addEventListener('submit', event => {
                event.preventDefault();
                const file = importForm.elements.file.files[0];
                if (!file) return;
                run(importForm.querySelector('button'), async () => {
                    const form = new FormData();
                    form.append('csrf_token', root.dataset.csrf || '');
                    form.append('file', file, file.name);
                    ctx.status(filesLine, 'Importing…');
                    const response = await fetch(ctx.url.root('/library/' + kind + '/import'), {method: 'POST', body: form, cache: 'no-store',
                        credentials: 'same-origin', signal: ctx.signal, headers: {Accept: 'application/json', 'X-Synth-Request': ctx.api.EDIT}});
                    const answer = await response.json().catch(() => ({}));
                    if (!response.ok) throw new Error(typeof answer.error === 'string' ? answer.error : 'The server answered HTTP ' + response.status + '.');
                    const skipped = answer.skipped ? `, ${answer.skipped} skipped` : '';
                    ctx.status(filesLine, `Imported ${answer.imported}${skipped} (${answer.encoding}).` + (answer.errors.length ? ' ' + answer.errors.join(' ') : ''),
                        answer.errors.length ? 'error' : '');
                    importForm.reset();
                });
            });
            const deleteAll = files.querySelector('[data-library-delete-all]');
            deleteAll.addEventListener('click', () => {
                const words = files.dataset.deleteWords;
                const typed = window.prompt(`This deletes every entry of yours in this library and cannot be undone. Stock entries stay.

Type ${words} to continue.`);
                if (typed === null) return;
                if (typed.trim() !== words) { ctx.toast('Nothing was deleted: the words did not match.', {kind: 'error'}); return; }
                run(deleteAll, async () => { await post('delete-all', {confirm: words}); ctx.status(filesLine, ''); ctx.toast('All of your entries were deleted.'); });
            });
            files.querySelector('[data-library-sync]')?.addEventListener('click', event => {
                if (!window.confirm('Reinstall the stock catalog shipped with SYNTH? Your own articles stay.')) return;
                run(event.currentTarget, async () => {
                    const answer = await post('catalog-sync', {});
                    ctx.status(filesLine, `Stock catalog synced: ${answer.catalog_id}/${answer.catalog_version} (${answer.articles} articles).`);
                });
            });
        }

        const unguard = ctx.guard(() => busy || dialog.open);
        render();
        reload();
        return {reload, edit, authored, removeAuthored, write, offerUndo, listAll, dispose: unguard};
    };

    SynthUi.library = Object.freeze({LABELS, HINTS, mount});
})();
