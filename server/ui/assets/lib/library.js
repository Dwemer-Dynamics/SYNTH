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
 *   removed(item) optional; the row ({name, text, ...page data}) of one deleted entry. The page then has a Recently Deleted
 *                 view (?view=deleted, the card's data-library-view buttons), where the only action is Restore.
 * It returns {reload, edit(title, fields, values), write(run, done), offerUndo(text, undo)}:
 *   edit opens the dialog with fields [{name, label, kind: 'text'|'textarea', required, maxlength, readonly, help}] and
 *   resolves the trimmed values, or null on Cancel. write runs one change, toasts `done`, reloads, and keeps the API's
 *   own refusal text. offerUndo shows one Undo button under the toolbar until the next change.
 * Every value from a row enters the page as text (SynthUi.h); nothing becomes markup.
 * mount also wires the Batch card's file tools (R13c): review an authored CSV or JSON file or import articles, export JSON,
 * restore every deleted entry, Delete all of yours (typed words, checked again by the server) and, for World Knowledge, Sync stock catalog; each reloads the list.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};
    const LABELS = {stock: 'Stock', custom: 'Custom', manual: 'Manual', removed: 'Removed'};
    const HINTS = {stock: 'Shipped with SYNTH; never changed here', custom: 'Added by uploading a file', manual: 'Typed in the editor', removed: 'Yours, taken out of use; it can be recovered'};
    const PAGE = 50;
    const LETTERS = [...'ABCDEFGHIJKLMNOPQRSTUVWXYZ'];

    const badge = (h, row, labels, hints) => h('span', {class: 'library-source'},
        h('span', {class: 'synth-pill library-source-' + row.source, title: hints[row.source], text: labels[row.source] || row.source}),
        row.replaces || row.note ? h('small', {class: 'synth-muted', text: row.note || 'replaces ' + labels.stock.toLowerCase()}) : null);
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
            ...(config.removed ? {view: params.get('view') === 'deleted' ? 'deleted' : ''} : {}),
            source: ['', ...config.sources].includes(params.get('source') ?? '') ? params.get('source') ?? '' : '',
            letter: LETTERS.includes(params.get('letter') ?? '') ? params.get('letter') : '',
            q: (params.get('q') ?? '').slice(0, 128),
            page: /^[1-9][0-9]{0,5}$/.test(params.get('page') ?? '') ? Number(params.get('page')) : 1,
        };
        let rows = [];
        let busy = false;
        let reviewing = false;
        let uncertain = false;
        const blocked = () => {
            if (uncertain) toast('Reload and check the unconfirmed import before making changes.', {kind: 'error'});
            return busy || reviewing || uncertain;
        };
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

        const viewButtons = [...root.querySelectorAll('[data-library-view]')];
        const render = () => {
            const deleted = state.view === 'deleted';
            viewButtons.forEach(button => {
                const active = button.dataset.libraryView === (state.view || '');
                button.setAttribute('aria-pressed', String(active));
                button.classList.toggle('is-active', active);
            });
            // Recently Deleted holds only the owner's entries, so its Source filter would say nothing.
            sourcesBox.closest('.library-filter').hidden = deleted;
            // As CHIM's library-source.js: All, Stock, Custom, Manual (plus Removed where a page keeps it), without counts.
            sourcesBox.replaceChildren(...['', ...config.sources].map(source => filterButton(
                source ? labels[source] : 'All', state.source === source, {source}, source ? hints[source] : 'Everything in use')));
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
            const shown = rows.filter(row => (deleted || state.source === '' ? row.source !== 'removed' : row.source === state.source)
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
                h('td', {class: 'library-actions'}, (deleted ? [restoreAction] : config.actions(row)).map(action => {
                    const button = h('button', {type: 'button', class: 'btn-sm' + (action.danger ? ' btn-danger' : ''), title: action.title, text: action.label, disabled: action.disabled});
                    button.addEventListener('click', () => action.run(row));
                    return button;
                })))));
            if (!slice.length) {
                body.replaceChildren(h('tr', {}, h('td', {colspan: config.columns.length + 2, class: 'synth-muted', text: loaded ? 'Nothing matches these filters.' : 'Loading…'})));
            }
            if (loaded) {
                // CHIM's count bar (library-list.js countHtml): highlighted range and total left, page and Refresh right.
                status(line, '');
                line.classList.add('library-count');
                const noun = (deleted ? 'deleted ' : '') + config.noun;
                const refresh = h('button', {type: 'button', class: 'library-refresh', text: 'Refresh'});
                refresh.addEventListener('click', () => reload());
                line.replaceChildren(
                    h('span', {}, shown.length ? ['Showing ', h('strong', {text: ((page - 1) * PAGE + 1).toLocaleString() + '–' + Math.min(page * PAGE, shown.length).toLocaleString()}),
                        ' of ', h('strong', {text: shown.length.toLocaleString()}), ' ' + noun] : 'No ' + noun + ' match.'),
                    h('span', {}, 'Page ', h('strong', {text: String(page)}), ' of ', h('strong', {text: String(pages)}), ' · ', refresh));
            }
            pager.hidden = pages <= 1;
            // CHIM's pager: Previous, the first page, two pages either side of the current one, the last page, Next.
            const pageButton = (label, target, name) => {
                const button = h('button', {type: 'button', text: label, 'aria-label': name, disabled: target < 1 || target > pages});
                button.addEventListener('click', () => {
                    set({page: target});
                    pager.querySelector('[aria-current="page"]')?.focus({preventScroll: true});
                });
                return button;
            };
            const numbers = [];
            let last = 0;
            for (let n = 1; n <= pages; n++) {
                if (n !== 1 && n !== pages && Math.abs(n - page) > 2) continue;
                if (n - last > 1) numbers.push(h('span', {class: 'library-pager-gap', 'aria-hidden': 'true', text: '…'}));
                numbers.push(n === page ? h('span', {'aria-current': 'page', tabindex: '-1', text: String(n)}) : pageButton(String(n), n, 'Go to page ' + n));
                last = n;
            }
            pager.replaceChildren(pageButton('« Previous', page - 1, 'Previous page'), ...numbers, pageButton('Next »', page + 1, 'Next page'));
        };

        const libraryKind = root.querySelector('[data-library-files]')?.dataset.kind;
        // The deleted entries, as rows of the same table with the source they had and the day they were deleted.
        const loadRemoved = async () => (await api.json(ctx.url.root('/library/' + libraryKind + '/removed'), {signal})).rows
            .map(item => ({source: item.origin === 'manual' ? 'manual' : 'custom', note: 'deleted ' + new Date(item.removed_at).toLocaleDateString(),
                item, ...config.removed(item)}))
            .sort((a, b) => a.name.localeCompare(b.name));

        const reload = async () => {
            const view = state.view;
            try {
                const next = view === 'deleted' ? await loadRemoved() : await config.load({listAll});
                if (state.view !== view) return;
                rows = next;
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

        // One deleted entry back as it was: the server keeps the whole row, its source and its exact spelling.
        const restore = item => api.json(ctx.url.root('/library/' + libraryKind + '/restore'), {method: 'POST', purpose: api.EDIT, signal,
            body: {key: config.keys.includes('npc_name') ? [item.npc_name] : [item.plugin, item.baseid], csrf_token: root.dataset.csrf || ''}});
        const restoreAction = {label: 'Restore', title: 'Put this entry back', run: row => {
            undoBox.hidden = true;
            return write(() => restore(row.item), 'Restored ' + row.name + '.');
        }};
        // A link to ?view=deleted opens the card its buttons are in.
        if (state.view === 'deleted') viewButtons[0]?.closest('details')?.setAttribute('open', '');
        viewButtons.forEach(button => button.addEventListener('click', () => {
            if (busy || reviewing || (state.view || '') === button.dataset.libraryView) return;
            rows = [];
            loaded = false;
            status(line, 'Loading…');
            set({view: button.dataset.libraryView, source: '', letter: '', q: '', page: 1});
            search.elements.q.value = '';
            reload();
        }));

        let pendingDeletion = null;

        // One change, then a fresh list. A refusal keeps the API's own fixed text.
        const write = async (run, done) => {
            if (blocked()) return false;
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
            const sameValue = (left, right) => {
                if (left === right) return true;
                if (!left || !right || typeof left !== 'object' || typeof right !== 'object') return false;
                if (Array.isArray(left) !== Array.isArray(right)) return false;
                if (Array.isArray(left)) return left.length === right.length && left.every((v, i) => sameValue(v, right[i]));
                const lKeys = Object.keys(left), rKeys = Object.keys(right);
                return lKeys.length === rKeys.length && lKeys.every(k => Object.hasOwn(right, k) && sameValue(left[k], right[k]));
            };
            const matches = item => matchesKey(item, record) && Object.keys(body).every(k =>
                Object.hasOwn(item, k) && sameValue(item[k], body[k]));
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

        // Deleting moves the entry to Recently Deleted; Undo restores it from there.
        const removeAuthored = async (item, label) => {
            // An uncertain DELETE may only be checked, never replayed.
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
                    offerUndo('Deleted ' + label + '.', () => restore(item), true);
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
            if (blocked()) return;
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
        // ---- The Batch card's file tools (R13c). Writes carry the session token (data-csrf) and the edit API header. ----
        const files = root.querySelector('[data-library-files]');
        if (files) {
            const kind = files.dataset.kind;
            const filesLine = root.querySelector('[data-library-files-status]');
            const post = (action, body) => ctx.api.json(ctx.url.root('/library/' + kind + '/' + action),
                {method: 'POST', purpose: ctx.api.EDIT, body: {...body, csrf_token: root.dataset.csrf || ''}, signal: ctx.signal});
            const run = async (button, work) => {
                if (authoredCsv && (pendingDeletion || blocked() || dialog.open)) return;
                if (authoredCsv) busy = true;
                button.disabled = true;
                try {
                    await work();
                    await reload();
                } catch (error) {
                    if (error?.name !== 'AbortError') ctx.status(filesLine, error.message || 'The change failed.', 'error');
                } finally {
                    if (authoredCsv) busy = false;
                    button.disabled = false;
                }
            };
            const importForm = files.querySelector('[data-library-import]');
            // A legacy import POST writes immediately. Only World Knowledge may use it.
            const input = importForm.elements.file;
            const opener = importForm.querySelector('button');
            const authoredCsv = kind === 'items' || kind === 'npcbio';
            if (authoredCsv) {
                input.disabled = opener.disabled = !importForm.hasAttribute('data-library-review');
            }

            // Check the entire manifest before offering Apply, including replacement risk counts.
            const validPreview = data => {
                const text = value => typeof value === 'string' && value.trim() !== '';
                if (data?.ok !== true || data.action !== 'preview' || !text(data.encoding)
                    || !Array.isArray(data.rows) || !data.rows.length || data.rows.length > 20000
                    || data.total !== data.rows.length) return false;
                const keys = new Set();
                const counts = {create: 0, replace: 0, duplicate: 0, invalid: 0};
                let previous = 0, changes = 0;
                for (const row of data.rows) {
                    if (!Number.isSafeInteger(row?.record) || row.record <= previous
                        || typeof row.status !== 'string' || !Object.hasOwn(counts, row.status)) return false;
                    previous = row.record;
                    counts[row.status]++;
                    const rejected = row.status === 'invalid' || row.status === 'duplicate';
                    if (rejected ? !text(row.error) : row.error !== null) return false;
                    if (row.status === 'invalid' && row.key === null) continue;
                    // Legacy exports can include an empty plugin. Keep it distinct from every named plugin.
                    if (kind === 'npcbio' ? !text(row.key?.npc_name)
                        : (row.key?.plugin !== '' && !text(row.key?.plugin)) || !text(row.key?.baseid)) return false;
                    if (!rejected && (row.new_origin !== 'import'
                        || (row.status === 'replace' ? !text(row.origin) : row.origin !== null))) return false;
                    if (row.status === 'replace' && row.origin !== 'import') changes++;
                    if (!rejected) {
                        const id = kind === 'items' ? JSON.stringify([row.key.plugin, row.key.baseid]) : row.key.npc_name;
                        if (keys.has(id)) return false;
                        keys.add(id);
                    }
                }
                return data.creates === counts.create && data.collisions === counts.replace
                    && data.duplicates === counts.duplicate && data.invalid === counts.invalid && data.origin_changes === changes
                    && (counts.invalid || counts.duplicate ? data.review_token === null : validRevision(data.review_token));
            };

            const reviewFile = async file => {
                const cancel = h('button', {type: 'button', text: 'Cancel', autofocus: true});
                const apply = h('button', {type: 'button', class: 'btn-primary', text: 'Apply', hidden: true});
                const summary = h('div', {class: 'library-key library-field is-wide', role: 'status', text: 'Checking file…'});
                const records = h('div', {class: 'library-key library-field is-wide', tabindex: 0});
                const review = h('dialog', {class: 'library-dialog', 'aria-label': 'Review file'},
                    h('form', {method: 'dialog'},
                        h('div', {class: 'library-dialog-head'}, h('h2', {text: 'Review File · ' + file.name})),
                        h('div', {class: 'library-fields'}, summary, records),
                        h('div', {class: 'library-dialog-actions'}, cancel, apply)));
                let applying = false;
                const controller = new AbortController();
                const close = () => {
                    controller.abort();
                    review.close();
                    review.remove();
                    input.removeEventListener('change', dismissReview);
                    signal.removeEventListener('abort', close);
                    reviewing = false;
                    opener.focus();
                };
                const dismissReview = () => { if (!applying) close(); };
                review.addEventListener('submit', event => event.preventDefault());
                review.addEventListener('cancel', event => { event.preventDefault(); dismissReview(); });
                cancel.addEventListener('click', dismissReview);
                input.addEventListener('change', dismissReview);
                signal.addEventListener('abort', close, {once: true});
                reviewing = true;
                root.append(review);
                review.showModal();
                status(filesLine, '');
                const send = async token => {
                    const body = new FormData();
                    body.append('csrf_token', root.dataset.csrf || '');
                    body.append('file', file, file.name);
                    body.append('action', token ? 'apply' : 'preview');
                    if (token) body.append('review_token', token);
                    const response = await fetch(ctx.url.root('/library/' + kind + '/import/review'), {
                        method: 'POST', body, cache: 'no-store', redirect: 'error', credentials: 'same-origin',
                        signal: controller.signal, headers: {Accept: 'application/json', 'X-Synth-Request': api.EDIT}
                    });
                    const data = await response.json();
                    return {code: response.status, data};
                };
                try {
                    const {code, data} = await send();
                    if (!review.open) return;
                    if (code !== 200 || !validPreview(data)) {
                        status(summary, code === 400 && typeof data?.error === 'string' ? data.error
                            : 'Preview unavailable. Check the file and server version.', 'error');
                        return;
                    }
                    summary.replaceChildren(
                        h('p', {text: `${data.total} rows · ${data.encoding}`}),
                        h('p', {text: `New: ${data.creates} · Replacements: ${data.collisions} · Duplicates: ${data.duplicates} · Invalid: ${data.invalid}`}),
                        h('p', {text: (kind === 'items' ? 'Replaces the full name and description.'
                            : 'Replaces the whole template. Blank or omitted optional fields become null, except worldknowledge_tags, which becomes empty text.')
                            + ` Existing origins changing to import: ${data.origin_changes}.`}));
                    if (!data.review_token) summary.append('Fix every invalid or duplicate row and preview again. Nothing was imported.');
                    // Append bounded groups so a large upload does not build 20,000 nodes on open.
                    let offset = 0;
                    const more = h('button', {type: 'button', text: 'Show more rows'});
                    const showRows = () => {
                        more.remove();
                        for (const row of data.rows.slice(offset, offset + PAGE)) {
                            const name = !row.key ? 'Missing key' : kind === 'items'
                                ? (row.key.plugin || '(no plugin, read-only in editor)') + ' / ' + row.key.baseid : row.key.npc_name;
                            const origin = row.status === 'replace' ? ' · ' + row.origin + ' → import' : '';
                            records.append(h('p', {text: `Row ${row.record} · ${row.status} · ${name}${origin}` + (row.error ? ' · ' + row.error : '')}));
                        }
                        offset += PAGE;
                        if (offset < data.total) records.append(more);
                    };
                    more.addEventListener('click', showRows);
                    showRows();
                    if (!data.review_token) return;
                    apply.hidden = false;
                    apply.addEventListener('click', async () => {
                        if (!review.open || applying || input.files[0] !== file) return;
                        applying = cancel.disabled = apply.disabled = true;
                        summary.textContent = 'Applying reviewed rows…';
                        try {
                            const result = await send(data.review_token);
                            if (!review.open) return;
                            const answer = result.data;
                            if (result.code === 409 && answer?.ok === false && answer.code === 'stale_review') {
                                status(filesLine, 'Review expired or changed. Preview the file again.', 'error');
                            } else {
                                if (result.code !== 200 || answer?.ok !== true || answer.action !== 'apply'
                                    || answer.review_token !== data.review_token || answer.imported !== data.total
                                    || answer.encoding !== data.encoding || answer.skipped !== 0
                                    || !Array.isArray(answer.errors) || answer.errors.length) throw new Error();
                                undoBox.hidden = true;
                                importForm.reset();
                                status(filesLine, `Imported ${answer.imported} rows.`);
                                await reload();
                            }
                        } catch {
                            if (!review.open) return;
                            uncertain = true;
                            status(filesLine, 'Import unconfirmed. Reload this page and check saved entries before making further changes.', 'error');
                        } finally {
                            if (review.open) close();
                        }
                    }, {once: true});
                } catch {
                    if (review.open) status(summary, 'Preview failed. Check the file and try again.', 'error');
                }
            };
            importForm.addEventListener('submit', event => {
                event.preventDefault();
                const file = importForm.elements.file.files[0];
                if (!file) return;
                if (kind !== 'worldknowledge') {
                    if (authoredCsv && !opener.disabled && !pendingDeletion && !blocked() && !dialog.open) reviewFile(file);
                    return;
                }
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
                const typed = window.prompt((authoredCsv
                    ? `This moves every Custom and Manual entry here to Recently Deleted, where Restore can bring them back. Stock entries stay.`
                    : `This deletes every entry of yours in this library and cannot be undone. Stock entries stay.`) + `

Type ${words} to continue.`);
                if (typed === null) return;
                if (typed.trim() !== words) { ctx.toast('Nothing was deleted: the words did not match.', {kind: 'error'}); return; }
                run(deleteAll, async () => { await post('delete-all', {confirm: words}); ctx.status(filesLine, ''); ctx.toast(authoredCsv ? 'All of your entries moved to Recently Deleted.' : 'All of your entries were deleted.'); });
            });
            files.querySelector('[data-library-restore-all]')?.addEventListener('click', event => {
                if (!window.confirm(`Restore every deleted Custom and Manual entry? If one clashes with a current entry, nothing is restored.`)) return;
                run(event.currentTarget, async () => {
                    const answer = await post('restore-all', {});
                    undoBox.hidden = true;
                    ctx.status(filesLine, `Restored ${answer.restored.toLocaleString()} ${answer.restored === 1 ? 'entry' : 'entries'}.`);
                });
            });
            // Fetched rather than linked, so a refusal (nothing to export, or too much for one file) shows here.
            files.querySelector('[data-library-export-json]')?.addEventListener('click', async event => {
                const button = event.currentTarget;
                button.disabled = true;
                ctx.status(filesLine, '');
                try {
                    const response = await fetch(ctx.url.root('/library/' + kind + '/export.json'), {cache: 'no-store', credentials: 'same-origin', signal});
                    if (!response.ok) throw new Error((await response.json().catch(() => ({}))).error || 'The export failed.');
                    const link = h('a', {href: URL.createObjectURL(await response.blob()), download: 'synth_' + kind + '_custom.json'});
                    link.click();
                    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
                } catch (error) {
                    if (error?.name !== 'AbortError') ctx.status(filesLine, error.message, 'error');
                } finally {
                    button.disabled = false;
                }
            });
            files.querySelector('[data-library-sync]')?.addEventListener('click', event => {
                if (!window.confirm('Reinstall the stock catalog shipped with SYNTH? Your own articles stay.')) return;
                run(event.currentTarget, async () => {
                    const answer = await post('catalog-sync', {});
                    ctx.status(filesLine, `Stock catalog synced: ${answer.catalog_id}/${answer.catalog_version} (${answer.articles} articles).`);
                });
            });
        }

        const unguard = ctx.guard(() => busy || reviewing || dialog.open);
        render();
        reload();
        return {reload, edit, authored, removeAuthored, write, offerUndo, listAll, dispose: unguard};
    };

    SynthUi.library = Object.freeze({LABELS, HINTS, mount});
})();
