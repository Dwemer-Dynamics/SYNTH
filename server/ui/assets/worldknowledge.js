/**
 * World Knowledge 4-Mode Additive Stock + Custom/Manual Library Editor (templates/worldknowledge.twig).
 *
 * Modes:
 * - factory  : Stock article with no custom overlay -> "Add to stock article" (read-only Stock box + additive Custom fields)
 * - override : Stock article with custom overlay    -> "Edit your addition" (read-only Stock box + editable Custom overlay)
 * - custom   : Standalone custom_only entry         -> "Edit World Knowledge entry"
 * - new      : Creating a new standalone entry      -> "Add new World Knowledge entry" (POST /worldknowledge-library/custom)
 *
 * Reads stock rows from /api/v1/edit/worldknowledge-article + custom rows from /api/v1/edit/worldknowledge-custom-transfer/export
 * + catalog status/categories from /api/v1/edit/worldknowledge-catalog/status.
 * Individual topic inspection uses GET /api/v1/edit/worldknowledge-library/{topic}; edits send minimal PATCH diffs
 * with X-Synth-Request: edit-api, explicit uncertain-write guard, and preview-digest confirmed delete.
 */
SynthUi.page('worldknowledge', ctx => {
    'use strict';

    const {root, h, api, status, toast, signal, url} = ctx;
    const PAGE_SIZE = 50;
    const TOPIC_PATTERN = /^[\p{Ll}\p{Lo}\p{N}][\p{Ll}\p{Lo}\p{N}_'\-]*$/u;
    const ADDITIVE_FIELDS = ['basic_text', 'basic_tags', 'advanced_text', 'advanced_tags'];

    const catalogSummary = root.querySelector('[data-wk-catalog-summary]');
    const uncertainBanner = root.querySelector('[data-wk-uncertain]');
    const categoriesBox = root.querySelector('[data-wk-categories]');
    const sourcesBox = root.querySelector('[data-wk-sources]');
    const sortBox = root.querySelector('[data-wk-sort]');
    const searchForm = root.querySelector('[data-wk-search]');
    const addBtn = root.querySelector('[data-wk-add]');
    const statusLine = root.querySelector('[data-wk-status]');
    const tbody = root.querySelector('[data-wk-rows]');
    const pager = root.querySelector('[data-wk-pager]');

    const dialog = root.querySelector('[data-wk-dialog]');
    const dialogForm = dialog.querySelector('form');
    const dialogTitle = dialog.querySelector('[data-wk-dialog-title]');
    const dialogBody = dialog.querySelector('[data-wk-dialog-body]');
    const dialogDeleteBtn = dialog.querySelector('[data-wk-delete]');
    const dialogSaveBtn = dialog.querySelector('[data-wk-save]');

    const deleteDialog = root.querySelector('[data-wk-delete-dialog]');
    const deleteForm = deleteDialog.querySelector('form');
    const deleteBody = deleteDialog.querySelector('[data-wk-delete-body]');
    const deleteConfirmBtn = deleteDialog.querySelector('[data-wk-delete-confirm]');

    const params = new URLSearchParams(window.location.search);
    const state = {
        q: params.get('q') || '',
        category: params.get('category') || '',
        source: ['stock', 'custom', 'manual'].includes(params.get('source')) ? params.get('source') : '',
        order: params.get('order') === 'desc' ? 'desc' : 'asc',
        page: Math.max(0, Number.parseInt(params.get('page') || '0', 10) || 0),
    };
    searchForm.elements.q.value = state.q;

    let allRows = [];
    let catalogCategories = [];
    let activeEntry = null;
    let dirty = false;
    let writing = false;
    let uncertain = false;
    let deletePreview = null;

    const onBeforeUnload = event => {
        if (dirty || writing || uncertain) event.preventDefault();
    };
    window.addEventListener('beforeunload', onBeforeUnload);

    const setUncertain = msg => {
        uncertain = !!msg;
        uncertainBanner.hidden = !uncertain;
        uncertainBanner.textContent = msg || '';
        addBtn.disabled = uncertain;
    };

    const truncate = (text, max = 140) => {
        const s = String(text || '').trim();
        return s.length > max ? s.slice(0, max).trimEnd() + '…' : (s || '—');
    };

    const renderAccessChips = rule => {
        const parts = String(rule || '').split(',').map(p => p.trim()).filter(Boolean);
        if (!parts.length) return h('div', {class: 'library-chips'}, h('span', {class: 'library-chip', text: 'Everyone'}));
        return h('div', {class: 'library-chips'}, parts.map(tag => (
            tag.startsWith('!')
                ? h('span', {class: 'library-chip is-deny', text: 'except ' + tag.slice(1)})
                : h('span', {class: 'library-chip', text: tag})
        )));
    };

    const sourceBadge = row => {
        const cls = row.source === 'manual' ? 'is-manual' : row.source === 'custom' ? 'is-custom' : 'is-stock';
        const label = row.source === 'manual' ? 'Manual' : row.source === 'custom' ? 'Custom' : 'Stock';
        const pills = [h('span', {class: 'wk-source-pill ' + cls, text: label})];
        if (row.kind === 'addition') {
            pills.push(h('span', {class: 'wk-kind-pill', text: 'Addition'}));
        } else if (row.kind === 'custom_only') {
            pills.push(h('span', {class: 'wk-kind-pill', text: 'Standalone'}));
        } else if (row.hasOverlay) {
            pills.push(h('span', {class: 'wk-kind-pill is-overlay', text: '+ Addition'}));
        }
        return h('div', {class: 'wk-source-cell'}, ...pills);
    };

    const downloadText = (filename, text) => {
        const blob = new Blob([text], {type: 'application/json;charset=utf-8'});
        const href = URL.createObjectURL(blob);
        const a = h('a', {href, download: filename});
        document.body.append(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(href), 1500);
    };

    const renderFilters = () => {
        const cats = ['', ...catalogCategories];
        categoriesBox.replaceChildren(...cats.map(cat => {
            const btn = h('button', {
                type: 'button',
                class: 'btn-sm' + (state.category === cat ? ' btn-primary' : ''),
                'aria-pressed': String(state.category === cat),
                text: cat === '' ? 'All Categories' : cat,
            });
            btn.addEventListener('click', () => {
                state.category = cat;
                state.page = 0;
                renderFilters();
                renderTable();
            });
            return btn;
        }));

        const srcOptions = [
            ['', 'All'],
            ['stock', 'Stock'],
            ['custom', 'Custom'],
            ['manual', 'Manual'],
        ];
        sourcesBox.replaceChildren(...srcOptions.map(([val, label]) => {
            const btn = h('button', {
                type: 'button',
                class: 'btn-sm' + (state.source === val ? ' btn-primary' : ''),
                'aria-pressed': String(state.source === val),
                text: label,
            });
            btn.addEventListener('click', () => {
                state.source = val;
                state.page = 0;
                renderFilters();
                renderTable();
            });
            return btn;
        }));

        const sortOptions = [['asc', 'Ascending'], ['desc', 'Descending']];
        sortBox.replaceChildren(...sortOptions.map(([val, label]) => {
            const btn = h('button', {
                type: 'button',
                class: 'btn-sm' + (state.order === val ? ' btn-primary' : ''),
                'aria-pressed': String(state.order === val),
                text: label,
            });
            btn.addEventListener('click', () => {
                state.order = val;
                state.page = 0;
                renderFilters();
                renderTable();
            });
            return btn;
        }));
    };

    const filteredRows = () => {
        const q = state.q.trim().toLowerCase();
        const list = allRows.filter(row => {
            if (state.source && row.source !== state.source) return false;
            if (state.category && row.category !== state.category) return false;
            if (q && !row.search.includes(q)) return false;
            return true;
        });
        list.sort((a, b) => {
            const cmp = a.topic.localeCompare(b.topic);
            if (cmp !== 0) return state.order === 'desc' ? -cmp : cmp;
            const orderA = a.source === 'stock' ? 0 : 1;
            const orderB = b.source === 'stock' ? 0 : 1;
            return orderA - orderB;
        });
        return list;
    };

    const renderTable = () => {
        const list = filteredRows();
        const total = list.length;
        const pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
        if (state.page >= pages) state.page = pages - 1;
        const start = state.page * PAGE_SIZE;
        const slice = list.slice(start, start + PAGE_SIZE);

        if (total === 0) {
            status(statusLine, allRows.length ? 'No articles match these filters.' : 'No World Knowledge articles found.');
            tbody.replaceChildren(h('tr', {}, h('td', {colspan: 10, class: 'synth-muted', text: 'No matching entries.'})));
            pager.hidden = true;
            return;
        }

        // CHIM's count bar: highlighted range and total on the left, the page on the right.
        status(statusLine, '');
        statusLine.classList.add('library-count');
        statusLine.replaceChildren(
            h('span', {}, 'Showing ', h('strong', {text: `${(start + 1).toLocaleString()}–${(start + slice.length).toLocaleString()}`}), ' of ', h('strong', {text: total.toLocaleString()}), ' entries'),
            h('span', {}, 'Page ', h('strong', {text: String(state.page + 1)}), ' of ', h('strong', {text: String(pages)})));

        tbody.replaceChildren(...slice.map(row => {
            const editLabel = row.source === 'stock'
                ? 'Edit'
                : 'Edit';
            const editBtn = h('button', {
                type: 'button',
                class: 'btn-sm',
                'data-wk-edit': row.topic,
                text: editLabel,
            });
            editBtn.addEventListener('click', () => openTopicModal(row.topic));

            const actions = [editBtn];
            if (row.source !== 'stock') {
                const delBtn = h('button', {
                    type: 'button',
                    class: 'btn-sm danger',
                    'data-wk-del': row.topic,
                    text: 'Delete',
                });
                delBtn.addEventListener('click', () => openDeletePreview(row.topic));
                actions.push(delBtn);
            }

            return h('tr', {'data-topic': row.topic, 'data-source': row.source},
                // CHIM's Oghma columns: advanced before basic, then tags, category and source.
                h('td', {class: 'synth-mono'}, row.topic),
                h('td', {class: 'library-small', text: row.aliases || '—'}),
                h('td', {text: truncate(row.advanced_text)}),
                h('td', {}, renderAccessChips(row.advanced_tags)),
                h('td', {text: truncate(row.basic_text)}),
                h('td', {}, renderAccessChips(row.basic_tags)),
                h('td', {class: 'library-small', text: String(row.tags || '').split(',').map(tag => tag.trim()).filter(Boolean).join(', ') || '—'}),
                h('td', {text: row.category || '—'}),
                h('td', {}, sourceBadge(row)),
                h('td', {class: 'library-actions'}, ...actions)
            );
        }));

        if (pages > 1) {
            pager.hidden = false;
            const prev = h('button', {type: 'button', class: 'btn-sm', disabled: state.page === 0, text: 'Previous'});
            const next = h('button', {type: 'button', class: 'btn-sm', disabled: state.page >= pages - 1, text: 'Next'});
            prev.addEventListener('click', () => { state.page = Math.max(0, state.page - 1); renderTable(); });
            next.addEventListener('click', () => { state.page = Math.min(pages - 1, state.page + 1); renderTable(); });
            pager.replaceChildren(prev, h('span', {class: 'synth-muted', text: `Page ${state.page + 1} of ${pages}`}), next);
        } else {
            pager.hidden = true;
        }
    };

    const fetchAllFactoryArticles = async () => {
        const items = [];
        let offset = 0;
        const limit = 200;
        while (true) {
            const page = await api.json(url.edit('/worldknowledge-article') + `?limit=${limit}&offset=${offset}`, {signal});
            const batch = Array.isArray(page.items) ? page.items : [];
            items.push(...batch);
            if (batch.length < limit) break;
            offset += batch.length;
            if (offset > 10000) break;
        }
        return items;
    };

    const loadLibrary = async () => {
        status(statusLine, 'Loading World Knowledge catalog and custom overlays…');
        try {
            const [catalogStatus, factoryItems, customExport] = await Promise.all([
                api.json(url.edit('/worldknowledge-catalog/status'), {signal}).catch(() => null),
                fetchAllFactoryArticles(),
                api.json(url.edit('/worldknowledge-custom-transfer/export'), {signal}).catch(() => ({document: '{"rows":[]}', rows: 0})),
            ]);

            if (catalogStatus && catalogStatus.ok) {
                const cRows = catalogStatus.custom_rows || {};
                const customTotal = Number(cRows.addition || 0) + Number(cRows.custom_only || 0);
                catalogSummary.textContent =
                    `Installed catalog: ${catalogStatus.catalog_version || 'Unseeded'} · `
                    + `${Number(catalogStatus.stored_articles || 0).toLocaleString()} stock articles · `
                    + `${Number(catalogStatus.subject_bindings || 0).toLocaleString()} K3 subject bindings · `
                    + `${Number(catalogStatus.reader_tag_topics || 0).toLocaleString()} reader-tag topics · `
                    + `${customTotal.toLocaleString()} authored overlays/entries.`;
                catalogCategories = Array.isArray(catalogStatus.categories) ? catalogStatus.categories : [];
            } else {
                catalogSummary.textContent = 'Catalog status unavailable.';
            }

            let customRows = [];
            try {
                const parsed = JSON.parse(String(customExport?.document || '{"rows":[]}'));
                if (Array.isArray(parsed?.rows)) customRows = parsed.rows;
            } catch {
                customRows = [];
            }

            const customByTopic = new Map(customRows.map(r => [String(r.topic || ''), r]));
            const stockByTopic = new Map();
            const merged = [];

            for (const item of factoryItems) {
                const isActive = item.is_active === true || item.is_active === 't' || item.is_active === 1;
                if (item.source_kind !== 'factory' || !isActive) continue;
                const topic = String(item.canonical_topic || item.topic || '').trim();
                if (!topic) continue;
                const stockRow = {
                    topic,
                    source: 'stock',
                    kind: 'stock',
                    hasOverlay: customByTopic.has(topic),
                    aliases: String(item.aliases || ''),
                    category: String(item.category || ''),
                    tags: String(item.tags || ''),
                    basic_text: String(item.topic_desc_basic || ''),
                    basic_tags: String(item.knowledge_class_basic || ''),
                    advanced_text: String(item.topic_desc || ''),
                    advanced_tags: String(item.knowledge_class || ''),
                };
                stockRow.search = `${stockRow.topic} ${stockRow.aliases} ${stockRow.category} ${stockRow.tags} ${stockRow.basic_text} ${stockRow.basic_tags} ${stockRow.advanced_text} ${stockRow.advanced_tags}`.toLowerCase();
                stockByTopic.set(topic, stockRow);
                merged.push(stockRow);
            }

            for (const c of customRows) {
                const topic = String(c.topic || '').trim();
                if (!topic) continue;
                const stockRef = stockByTopic.get(topic);
                const row = {
                    topic,
                    source: c.source === 'manual' ? 'manual' : 'custom',
                    kind: c.kind === 'addition' ? 'addition' : 'custom_only',
                    hasOverlay: false,
                    aliases: stockRef ? stockRef.aliases : String(c.aliases || ''),
                    category: stockRef ? stockRef.category : String(c.category || ''),
                    tags: stockRef ? stockRef.tags : String(c.tags || ''),
                    basic_text: String(c.basic_text || ''),
                    basic_tags: String(c.basic_tags || ''),
                    advanced_text: String(c.advanced_text || ''),
                    advanced_tags: String(c.advanced_tags || ''),
                };
                row.search = `${row.topic} ${row.aliases} ${row.category} ${row.tags} ${row.basic_text} ${row.basic_tags} ${row.advanced_text} ${row.advanced_tags}`.toLowerCase();
                merged.push(row);
            }

            if (!catalogCategories.length) {
                catalogCategories = [...new Set(merged.map(r => r.category).filter(Boolean))].sort();
            }
            allRows = merged;
            renderFilters();
            renderTable();
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(statusLine, err?.message || 'Could not load World Knowledge library.', 'error');
        }
    };

    const buildReadonlyStockBox = stock => h('section', {class: 'wk-stock-readonly', 'aria-label': 'Read-only stock article'},
        h('div', {class: 'wk-stock-readonly-head'},
            h('strong', {text: 'Stock Article (Read-Only)'}),
            h('span', {class: 'synth-muted', text: `${stock.category || 'Uncategorised'} · ${stock.catalog_version || 'bundled'}`})
        ),
        stock.aliases ? h('p', {class: 'wk-stock-meta', text: 'Aliases: ' + stock.aliases}) : null,
        h('div', {class: 'wk-stock-grid'},
            h('div', {class: 'wk-stock-col'},
                h('h4', {text: 'Stock Basic Description'}),
                h('pre', {class: 'wk-stock-pre', text: stock.basic_text || '(None)'}),
                h('p', {class: 'wk-stock-tags'}, h('strong', {text: 'Stock Basic Tags: '}), stock.basic_tags || 'Everyone (unrestricted)')
            ),
            h('div', {class: 'wk-stock-col'},
                h('h4', {text: 'Stock Advanced Description'}),
                h('pre', {class: 'wk-stock-pre', text: stock.advanced_text || '(None)'}),
                h('p', {class: 'wk-stock-tags'}, h('strong', {text: 'Stock Advanced Tags: '}), stock.advanced_tags || 'None')
            )
        )
    );

    const openEditorModal = config => {
        if (uncertain) {
            status(statusLine, 'Reload the page before making another write.', 'error');
            return;
        }
        activeEntry = config;
        dirty = false;
        const {mode, topic, stock, custom} = config;
        const titles = {
            factory: `Add to Stock Article: ${topic}`,
            override: `Edit Your Addition: ${topic}`,
            custom: `Edit World Knowledge Entry: ${topic}`,
            new: 'Add New World Knowledge Entry',
        };
        dialogTitle.textContent = titles[mode] || 'World Knowledge Entry';
        dialogDeleteBtn.hidden = !(mode === 'override' || mode === 'custom');

        const errLine = h('p', {class: 'synth-status', 'data-modal-error': '', role: 'alert'});
        const nodes = [errLine];

        if (stock) {
            nodes.push(buildReadonlyStockBox(stock));
            nodes.push(h('p', {
                class: 'knowledge-intro',
                text: mode === 'factory'
                    ? 'Your text is appended after the stock text. Leave a tag field blank to keep the stock tags; "common" is not allowed on advanced additions.'
                    : 'Editing your additive overlay. Saving sends only changed fields. Clearing all fields removes the overlay.',
            }));
        } else {
            nodes.push(h('p', {
                class: 'knowledge-intro',
                text: 'Standalone World Knowledge entry. On standalone entries, "common" is allowed on basic tags and on advanced tags when it is the only positive tag.',
            }));
        }

        const topicInput = h('input', {
            type: 'text',
            name: 'topic',
            maxlength: 128,
            required: true,
            readonly: mode !== 'new',
            value: topic || '',
            placeholder: 'e.g. minutemen_artillery',
        });
        const basicText = h('textarea', {
            name: 'basic_text',
            rows: 5,
            placeholder: stock ? 'Your basic text (added after stock basic text)…' : 'What most Wastelanders know…',
            text: custom?.basic_text ?? '',
        });
        const basicTags = h('input', {
            type: 'text',
            name: 'basic_tags',
            placeholder: stock ? 'Additional basic tags (blank keeps stock tags)' : 'common',
            value: mode === 'new' ? 'common' : (custom?.basic_tags ?? ''),
        });
        const advText = h('textarea', {
            name: 'advanced_text',
            rows: 5,
            placeholder: stock ? 'Your advanced text (added after stock advanced text)…' : 'Deeper faction or insider knowledge…',
            text: custom?.advanced_text ?? '',
        });
        const advTags = h('input', {
            type: 'text',
            name: 'advanced_tags',
            placeholder: stock ? 'Additional advanced tags (no "common" on stock additions)' : 'e.g. minutemen, railroad or common',
            value: custom?.advanced_tags ?? '',
        });

        nodes.push(
            h('fieldset', {},
                h('legend', {text: stock ? 'Your Additive Overlay' : 'Entry Details'}),
                h('label', {class: 'library-field'}, h('span', {text: 'Topic Slug'}), topicInput),
                h('label', {class: 'library-field'},
                    h('span', {text: stock ? 'Basic Text Addition' : 'Basic Description'}),
                    basicText
                ),
                h('label', {class: 'library-field'},
                    h('span', {text: stock ? 'Additional Basic Tags' : 'Basic Knowledge Tags'}),
                    h('small', {text: 'Comma-separated tags; !tag excludes even knowall.'}),
                    basicTags
                ),
                h('label', {class: 'library-field'},
                    h('span', {text: stock ? 'Advanced Text Addition' : 'Advanced Description'}),
                    advText
                ),
                h('label', {class: 'library-field'},
                    h('span', {text: stock ? 'Additional Advanced Tags' : 'Advanced Knowledge Tags'}),
                    h('small', {text: stock ? 'Merged onto stock advanced tags; "common" is refused on additions.' : 'Comma-separated tags; "common" is allowed alone on standalone entries.'}),
                    advTags
                )
            )
        );

        dialogBody.replaceChildren(...nodes);
        for (const field of dialogBody.querySelectorAll('input, textarea')) {
            field.addEventListener('input', () => { dirty = true; });
        }
        dialog.showModal();
        (mode === 'new' ? topicInput : basicText).focus();
    };

    const openTopicModal = async topic => {
        status(statusLine, `Loading ${topic}…`);
        try {
            const detail = await api.json(url.edit('/worldknowledge-library/' + encodeURIComponent(topic)), {signal});
            status(statusLine, '');
            openEditorModal({
                mode: detail.mode,
                topic: detail.topic,
                stock: detail.stock || null,
                custom: detail.custom || null,
                initial: {
                    basic_text: detail.custom?.basic_text ?? '',
                    basic_tags: detail.custom?.basic_tags ?? '',
                    advanced_text: detail.custom?.advanced_text ?? '',
                    advanced_tags: detail.custom?.advanced_tags ?? '',
                },
            });
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(statusLine, err?.message || `Could not open ${topic}.`, 'error');
        }
    };

    const openDeletePreview = async topic => {
        if (uncertain) {
            status(statusLine, 'Reload the page before making another write.', 'error');
            return;
        }
        deletePreview = null;
        deleteConfirmBtn.disabled = true;
        deleteBody.replaceChildren(h('p', {role: 'status', text: `Preparing removal preview for ${topic}…`}));
        deleteDialog.showModal();
        try {
            const preview = await api.json(url.edit('/worldknowledge-custom-transfer/remove/preview'), {
                method: 'POST',
                body: {operation: 'one', topic},
                purpose: api.EDIT,
                signal,
            });
            deletePreview = {topic, digest: preview.preview_digest, backup: preview.backup || ''};
            const backupBtn = h('button', {type: 'button', text: 'Download Native Backup JSON'});
            backupBtn.addEventListener('click', () => downloadText(`worldknowledge-backup-${topic}.json`, deletePreview.backup));
            const confirmBox = h('input', {type: 'checkbox', 'data-wk-del-ack': ''});
            confirmBox.addEventListener('change', () => { deleteConfirmBtn.disabled = !confirmBox.checked; });

            deleteBody.replaceChildren(
                h('p', {text: `You are about to remove your custom entry for "${topic}". Stock articles are never deleted.`}),
                h('p', {class: 'synth-mono wk-digest', text: 'Preview digest: ' + preview.preview_digest}),
                h('div', {class: 'wk-btn-row'}, backupBtn),
                h('label', {class: 'wk-check'}, confirmBox, 'I reviewed the backup and want to permanently remove this custom entry.')
            );
        } catch (err) {
            if (err?.name === 'AbortError') return;
            deleteBody.replaceChildren(h('p', {role: 'alert', class: 'synth-status', 'data-kind': 'error', text: err?.message || 'Could not preview removal.'}));
        }
    };

    dialogForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!activeEntry || writing) return;
        const errLine = dialogBody.querySelector('[data-modal-error]');
        const values = Object.fromEntries(ADDITIVE_FIELDS.map(f => [f, dialogForm.elements[f]?.value ?? '']));
        const trimmed = Object.fromEntries(ADDITIVE_FIELDS.map(f => [f, values[f].trim()]));

        if (activeEntry.mode === 'new') {
            const rawTopic = String(dialogForm.elements.topic?.value || '').trim().toLowerCase().replace(/\s+/g, '_');
            if (!rawTopic || Array.from(rawTopic).length > 128 || !TOPIC_PATTERN.test(rawTopic)) {
                status(errLine, 'Enter a valid topic slug (lowercase letters, digits, underscores, apostrophes, hyphens).', 'error');
                dialogForm.elements.topic.focus();
                return;
            }
            if (!trimmed.basic_text && !trimmed.advanced_text) {
                status(errLine, 'Enter at least a Basic or Advanced description.', 'error');
                dialogForm.elements.basic_text.focus();
                return;
            }
            const payload = {topic: rawTopic};
            for (const f of ADDITIVE_FIELDS) {
                if (trimmed[f] !== '') payload[f] = trimmed[f];
            }
            writing = true;
            dialogSaveBtn.disabled = true;
            status(errLine, 'Creating entry…');
            try {
                const res = await api.json(url.edit('/worldknowledge-library/custom'), {
                    method: 'POST',
                    body: payload,
                    purpose: api.EDIT,
                    signal,
                });
                dirty = false;
                dialog.close();
                toast(`Created ${res.item?.topic || rawTopic}.`);
                await loadLibrary();
            } catch (err) {
                if (err?.name === 'AbortError') return;
                if (err?.unknown) {
                    setUncertain('Write outcome uncertain (server or network error). Your draft is preserved—reload the page to verify whether the change was saved before retrying.');
                }
                status(errLine, err?.message || 'Could not create entry.', 'error');
            } finally {
                writing = false;
                dialogSaveBtn.disabled = false;
            }
            return;
        }

        // Minimal PATCH diff for factory / override / custom modes
        const patch = {};
        for (const f of ADDITIVE_FIELDS) {
            const before = String(activeEntry.initial?.[f] ?? '');
            const after = trimmed[f];
            if (after !== before) {
                patch[f] = after === '' ? null : after;
            }
        }
        if (Object.keys(patch).length === 0) {
            status(errLine, 'No changes to save.');
            return;
        }

        writing = true;
        dialogSaveBtn.disabled = true;
        status(errLine, 'Saving minimal diff…');
        try {
            await api.json(url.edit('/worldknowledge-library/' + encodeURIComponent(activeEntry.topic)), {
                method: 'PATCH',
                body: patch,
                purpose: api.EDIT,
                signal,
            });
            dirty = false;
            dialog.close();
            toast(`Saved ${activeEntry.topic}.`);
            await loadLibrary();
        } catch (err) {
            if (err?.name === 'AbortError') return;
            if (err?.unknown) {
                setUncertain('Write outcome uncertain (server or network error). Do not silently retry—reload this page to verify saved state.');
            }
            status(errLine, err?.message || 'Could not save entry.', 'error');
        } finally {
            writing = false;
            dialogSaveBtn.disabled = false;
        }
    });

    deleteForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!deletePreview || writing) return;
        writing = true;
        deleteConfirmBtn.disabled = true;
        try {
            await api.json(url.edit('/worldknowledge-library/' + encodeURIComponent(deletePreview.topic)), {
                method: 'DELETE',
                body: {preview_digest: deletePreview.digest},
                purpose: api.EDIT,
                signal,
            });
            const removedTopic = deletePreview.topic;
            deletePreview = null;
            deleteDialog.close();
            if (dialog.open) {
                dirty = false;
                dialog.close();
            }
            toast(`Removed custom entry for ${removedTopic}.`);
            await loadLibrary();
        } catch (err) {
            if (err?.name === 'AbortError') return;
            if (err?.unknown) {
                setUncertain('Removal outcome uncertain. Reload the page to verify whether the entry was removed.');
            }
            deleteBody.append(h('p', {role: 'alert', class: 'synth-status', 'data-kind': 'error', text: err?.message || 'Removal failed.'}));
        } finally {
            writing = false;
        }
    });

    dialogDeleteBtn.addEventListener('click', () => {
        if (activeEntry?.topic) openDeletePreview(activeEntry.topic);
    });
    const closeMainDialog = () => {
        if (dirty && !window.confirm('Discard unsaved edits?')) return;
        dirty = false;
        dialog.close();
    };
    dialog.querySelector('[data-wk-close]').addEventListener('click', closeMainDialog);
    dialog.querySelector('[data-wk-cancel]').addEventListener('click', closeMainDialog);
    deleteDialog.querySelector('[data-wk-delete-close]').addEventListener('click', () => deleteDialog.close());
    deleteDialog.querySelector('[data-wk-delete-cancel]').addEventListener('click', () => deleteDialog.close());

    addBtn.addEventListener('click', () => openEditorModal({mode: 'new', topic: '', stock: null, custom: null, initial: {}}));
    searchForm.addEventListener('submit', event => {
        event.preventDefault();
        state.q = searchForm.elements.q.value;
        state.page = 0;
        renderTable();
    });
    searchForm.elements.q.addEventListener('input', () => {
        state.q = searchForm.elements.q.value;
        state.page = 0;
        renderTable();
    });

    loadLibrary().then(() => {
        const deepTopic = params.get('topic');
        if (deepTopic) openTopicModal(deepTopic);
        else if (params.get('new') === '1') openEditorModal({mode: 'new', topic: '', stock: null, custom: null, initial: {}});
    });

    return () => {
        window.removeEventListener('beforeunload', onBeforeUnload);
    };
});
