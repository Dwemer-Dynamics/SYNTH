/**
 * Manual Playthrough Facts & Materialized Updates panel (mounted on view=dynamic).
 *
 * Calls /api/v1/edit/worldknowledge-updates*:
 * - GET    .../updates?source=&status=&q=&limit=&offset=
 * - POST   .../updates                      (add manual playthrough fact)
 * - PATCH  .../updates/{update_id}          (edit manual fact)
 * - DELETE .../updates/{update_id}          (delete manual fact)
 * - POST   .../{update_id}/suppress|restore (toggle visibility)
 */
(() => {
    'use strict';

    const boot = () => {
        const root = document.querySelector('[data-page="worldknowledge-dynamic"]');
        const sec = root?.querySelector('[data-wk-manual-facts]');
        if (!root || !sec || !window.SynthUi) return;

        const {h, api, status, toast} = SynthUi;
        const {filterRow, countBar, pager, tags, badge, words, playerText, empty} = WkList;
        const PAGE_SIZE = 50;
        const filter = {source: '', status: '', offset: 0};
        const url = SynthUi.url.for(root);
        const controller = new AbortController();
        const signal = controller.signal;
        window.addEventListener('pagehide', event => { if (!event.persisted) controller.abort(); });

        const filterHost = sec.querySelector('[data-manual-filters]');
        const searchForm = sec.querySelector('[data-manual-search]');
        const statusLine = sec.querySelector('[data-manual-status]');
        const listHost = sec.querySelector('[data-manual-list]');
        const pagerHost = sec.querySelector('[data-manual-pager]');
        const addBtn = root.querySelector('[data-manual-add]');
        const refreshBtn = sec.querySelector('[data-manual-refresh]');

        const dialog = root.querySelector('[data-manual-dialog]');
        const dialogForm = dialog.querySelector('form');
        const dialogTitle = dialog.querySelector('[data-manual-dialog-title]');
        const dialogFields = dialog.querySelector('[data-manual-fields]');
        const dialogSave = dialog.querySelector('[data-manual-save]');

        // Adopt the shared dialog frame on the manual-fact dialog.
        dialog.querySelector('.library-dialog-head')?.classList.add('synth-dialog-head');
        dialog.querySelector('[data-manual-close]')?.classList.add('synth-dialog-close');
        dialog.querySelector('.library-dialog-actions')?.classList.add('synth-dialog-foot');
        let editingUpdate = null;

        const openFactModal = (item = null) => {
            editingUpdate = item;
            dialogTitle.textContent = item ? `Edit Fact For This Save (${item.topic})` : 'Add A Fact To This Save';
            const errLine = h('p', {class: 'synth-status', 'data-manual-error': '', role: 'alert'});
            dialogFields.replaceChildren(
                h('p', {class: 'wk-rollback-note', text: 'Appended to one existing article for the active save only. Loading an earlier save keeps manually added facts, whereas gameplay-learned facts after the load point are discarded. Suppress or delete it here if you no longer want it.'}),
                errLine,
                h('fieldset', {},
                    h('legend', {text: 'Manual Save Fact'}),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Topic Slug'}),
                        h('input', {
                            type: 'text',
                            name: 'topic',
                            required: true,
                            readonly: !!item,
                            value: item?.topic || '',
                            placeholder: 'e.g. diamond_city',
                        })
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Basic Fact Text'}),
                        h('textarea', {name: 'basic_text', rows: 3, text: item?.basic_text || '', placeholder: 'Short Commonwealth fact appended for this save…'})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Basic Tags (optional)'}),
                        h('input', {type: 'text', name: 'basic_tags', value: item?.basic_tags || ''})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Advanced Fact Text (optional)'}),
                        h('textarea', {name: 'advanced_text', rows: 3, text: item?.advanced_text || ''})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Advanced Tags (optional)'}),
                        h('input', {type: 'text', name: 'advanced_tags', value: item?.advanced_tags || ''})
                    )
                )
            );
            dialog.showModal();
            (item ? dialogForm.elements.basic_text : dialogForm.elements.topic).focus();
        };

        dialogForm.addEventListener('submit', async event => {
            event.preventDefault();
            const errLine = dialogFields.querySelector('[data-manual-error]');
            const f = dialogForm.elements;
            const topic = f.topic.value.trim().toLowerCase();
            const basicText = f.basic_text.value.trim();
            const advText = f.advanced_text.value.trim();
            if (!topic || (!basicText && !advText)) {
                status(errLine, 'Enter a topic slug and at least a Basic or Advanced fact text.', 'error');
                return;
            }
            const body = {
                basic_text: basicText || null,
                basic_tags: f.basic_tags.value.trim() || null,
                advanced_text: advText || null,
                advanced_tags: f.advanced_tags.value.trim() || null,
            };
            dialogSave.disabled = true;
            status(errLine, editingUpdate ? 'Updating manual fact…' : 'Adding manual fact…');
            try {
                if (editingUpdate) {
                    await api.json(url.edit(`/worldknowledge-updates/updates/${editingUpdate.update_id}`), {
                        method: 'PATCH',
                        body,
                        purpose: api.EDIT,
                        signal,
                    });
                    toast(`Updated manual fact #${editingUpdate.update_id}.`);
                } else {
                    await api.json(url.edit('/worldknowledge-updates/updates'), {
                        method: 'POST',
                        body: {topic, ...body},
                        purpose: api.EDIT,
                        signal,
                    });
                    toast(`Added manual fact on ${topic}.`);
                }
                dialog.close();
                sec.open = true;
                await load();
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(errLine, err?.message || 'Could not save manual fact.', 'error');
            } finally {
                dialogSave.disabled = false;
            }
        });

        dialog.querySelector('[data-manual-close]').addEventListener('click', () => dialog.close());
        dialog.querySelector('[data-manual-cancel]').addEventListener('click', () => dialog.close());

        const toggleVisibility = async (item, suppress) => {
            try {
                await api.json(url.edit(`/worldknowledge-updates/${item.update_id}/${suppress ? 'suppress' : 'restore'}`), {
                    method: 'POST',
                    body: {},
                    purpose: api.EDIT,
                    signal,
                });
                toast(`${suppress ? 'Suppressed' : 'Restored'} update #${item.update_id}.`);
                await load();
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(statusLine, err?.message || 'Could not change visibility.', 'error');
            }
        };

        const removeManual = async item => {
            if (!window.confirm(`Delete manual fact #${item.update_id} on ${item.topic}?`)) return;
            try {
                await api.json(url.edit(`/worldknowledge-updates/updates/${item.update_id}`), {
                    method: 'DELETE',
                    purpose: api.EDIT,
                    signal,
                });
                toast(`Deleted manual fact #${item.update_id}.`);
                await load();
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(statusLine, err?.message || 'Could not delete manual fact.', 'error');
            }
        };

        const updateRow = item => {
            const suppressed = item.status === 'suppressed';
            const action = (text, onClick, cls = null) => {
                const button = h('button', {type: 'button', class: cls, text, 'aria-label': `${text} the update on ${item.topic}`});
                button.addEventListener('click', onClick);
                return button;
            };
            const text = value => (value ? h('td', {class: 'wk-text'}, playerText(value)) : h('td', {class: 'wk-none', text: 'None'}));
            return h('tr', {class: suppressed ? 'is-off' : null, 'data-update-id': String(item.update_id)},
                h('td', {title: item.rule_id ? `Rule ID: ${item.rule_id}` : null}, h('strong', {text: item.topic})),
                text(item.basic_text),
                h('td', {}, tags(item.basic_tags)),
                text(item.advanced_text),
                h('td', {}, tags(item.advanced_tags)),
                h('td', {}, h('span', {class: `wk-source-pill is-${item.source === 'manual' ? 'manual' : 'stock'}`, text: item.source === 'rule' ? 'World rule' : words(item.source)})),
                h('td', {}, badge(suppressed ? 'Suppressed' : 'Active', suppressed ? 'off' : 'on')),
                h('td', {}, h('div', {class: 'wk-row-actions'},
                    item.source === 'manual' ? action('Edit', () => openFactModal(item)) : null,
                    action(suppressed ? 'Restore' : 'Suppress', () => toggleVisibility(item, !suppressed)),
                    item.source === 'manual' ? action('Delete', () => removeManual(item), 'danger') : null)));
        };
        const render = res => {
            const items = Array.isArray(res.items) ? res.items : [];
            const total = Number(res.total || items.length);
            status(statusLine, '');
            pagerHost.replaceChildren(...(items.length ? pager({offset: filter.offset, total, size: PAGE_SIZE, onGo: offset => { filter.offset = offset; load(); }}) : []));
            if (!items.length) {
                listHost.replaceChildren(res.playthrough_id
                    ? empty('No updates match.', h('p', {text: 'Reached rules, things learned in play and facts you add are listed here.'}))
                    : empty('No save is active.', h('p', {text: 'Load a save in the game first.'})));
                return;
            }
            const columns = ['Article', 'Basic Text', 'Known To (Basic)', 'Advanced Text', 'Known To (Advanced)', 'Source', 'State', 'Actions'];
            listHost.replaceChildren(
                countBar({offset: filter.offset, shown: items.length, total, size: PAGE_SIZE, noun: total === 1 ? 'update' : 'updates'}),
                h('div', {class: 'wk-pane', tabindex: '0', role: 'region', 'aria-label': "This save's updates"},
                    h('table', {class: 'synth-table wk-updates-table'},
                        h('thead', {}, h('tr', {}, columns.map(text => h('th', {scope: 'col', text})))),
                        h('tbody', {}, items.map(updateRow)))));
        };

        const renderFilters = () => {
            const row = (label, key, options) => filterRow({label, options, value: filter[key], onPick: value => {
                filter[key] = value;
                filter.offset = 0;
                renderFilters();
                load();
            }});
            filterHost.replaceChildren(
                row('Source', 'source', [['', 'All'], ['rule', 'World Rules'], ['gameplay', 'From Play'], ['manual', 'Written By Hand']]),
                row('State', 'status', [['', 'All'], ['active', 'Active'], ['suppressed', 'Suppressed']]));
        };

        const load = async () => {
            status(statusLine, 'Loading updates…');
            try {
                const qs = SynthUi.url.query({
                    ...filter,
                    q: searchForm.elements.q.value.trim(),
                    limit: PAGE_SIZE,
                });
                const res = await api.json(url.edit('/worldknowledge-updates/updates') + (qs ? '?' + qs : ''), {signal});
                // A page emptied by a delete steps back to the previous page.
                if (!res.items?.length && filter.offset > 0) {
                    filter.offset = Math.max(0, filter.offset - PAGE_SIZE);
                    await load();
                    return;
                }
                render(res);
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(statusLine, err?.message || 'Could not load playthrough updates.', 'error');
            }
        };

        searchForm.addEventListener('submit', event => { event.preventDefault(); filter.offset = 0; load(); });
        addBtn.addEventListener('click', () => openFactModal(null));
        refreshBtn.addEventListener('click', load);
        window.addEventListener('wk:dynamic-changed', load);
        renderFilters();
        load();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
