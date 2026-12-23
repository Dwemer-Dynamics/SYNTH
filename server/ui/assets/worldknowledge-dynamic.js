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
        const url = SynthUi.url.for(root);
        const controller = new AbortController();
        const signal = controller.signal;
        window.addEventListener('pagehide', event => { if (!event.persisted) controller.abort(); });

        const filterForm = sec.querySelector('[data-manual-filters]');
        const statusLine = sec.querySelector('[data-manual-status]');
        const tbody = sec.querySelector('[data-manual-rows]');
        const addBtn = sec.querySelector('[data-manual-add]');
        const refreshBtn = sec.querySelector('[data-manual-refresh]');

        const dialog = root.querySelector('[data-manual-dialog]');
        const dialogForm = dialog.querySelector('form');
        const dialogTitle = dialog.querySelector('[data-manual-dialog-title]');
        const dialogFields = dialog.querySelector('[data-manual-fields]');
        const dialogSave = dialog.querySelector('[data-manual-save]');

        // Adopt the shared dialog frame on the manual-fact dialog and clarify save-rollback behavior.
        dialog.querySelector('.library-dialog-head')?.classList.add('synth-dialog-head');
        dialog.querySelector('[data-manual-close]')?.classList.add('synth-dialog-close');
        dialog.querySelector('.library-dialog-actions')?.classList.add('synth-dialog-foot');
        const sectionLead = sec.querySelector('.wk-section-head p.synth-muted');
        if (sectionLead) {
            sectionLead.textContent = 'Inspect active-save updates and manage manual facts. Loading an earlier save discards gameplay-learned facts from after that load point, while manually added facts stay unless suppressed or deleted here.';
        }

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

        const render = res => {
            const items = Array.isArray(res.items) ? res.items : [];
            if (!items.length) {
                status(statusLine, res.playthrough_id
                    ? 'No updates found for this save.'
                    : 'No save is active yet. Load a save in Fallout 4 first.');
                tbody.replaceChildren(h('tr', {}, h('td', {colspan: 5, class: 'synth-muted', text: 'No updates recorded for this save.'})));
                return;
            }
            status(statusLine, `Showing ${items.length.toLocaleString('en-US')} of ${Number(res.total || items.length).toLocaleString('en-US')} updates for this save.`);
            tbody.replaceChildren(...items.map(item => {
                const suppressed = item.status === 'suppressed';
                const visBtn = h('button', {
                    type: 'button',
                    class: 'btn-sm',
                    'data-update-vis': String(item.update_id),
                    text: suppressed ? 'Restore' : 'Suppress',
                });
                visBtn.addEventListener('click', () => toggleVisibility(item, !suppressed));

                const actions = [visBtn];
                if (item.source === 'manual') {
                    const editBtn = h('button', {type: 'button', class: 'btn-sm', text: 'Edit'});
                    editBtn.addEventListener('click', () => openFactModal(item));
                    const delBtn = h('button', {type: 'button', class: 'btn-sm danger', text: 'Delete'});
                    delBtn.addEventListener('click', () => removeManual(item));
                    actions.push(editBtn, delBtn);
                }

                const lines = [];
                if (item.basic_text) lines.push(h('div', {class: 'wk-dyn-level'}, h('span', {class: 'wk-dyn-label', text: 'BASIC'}), item.basic_text));
                if (item.advanced_text) lines.push(h('div', {class: 'wk-dyn-level'}, h('span', {class: 'wk-dyn-label', text: 'ADVANCED'}), item.advanced_text));
                if (item.basic_tags || item.advanced_tags) {
                    lines.push(h('div', {class: 'wk-dyn-tags', text: [item.basic_tags && `basic tags: ${item.basic_tags}`, item.advanced_tags && `advanced tags: ${item.advanced_tags}`].filter(Boolean).join(' · ')}));
                }

                return h('tr', {class: suppressed ? 'is-suppressed' : '', 'data-update-id': String(item.update_id)},
                    h('td', {class: 'synth-mono', title: item.rule_id ? `Rule ID: ${item.rule_id}` : ''}, item.topic),
                    h('td', {}, h('span', {class: 'wk-source-pill is-' + (item.source === 'manual' ? 'manual' : 'stock'), text: item.source + (item.gameplay_kind ? `/${item.gameplay_kind}` : '')})),
                    h('td', {}, h('span', {class: 'synth-pill' + (suppressed ? '' : ' is-ok'), text: item.status})),
                    h('td', {}, ...(lines.length ? lines : [h('span', {class: 'synth-muted', text: '—'})])),
                    h('td', {class: 'library-actions'}, ...actions)
                );
            }));
        };

        const load = async () => {
            status(statusLine, 'Loading active save updates…');
            try {
                const qs = SynthUi.url.query({
                    source: filterForm.elements.source.value,
                    status: filterForm.elements.status.value,
                    q: filterForm.elements.q.value.trim(),
                    limit: 50,
                });
                const res = await api.json(url.edit('/worldknowledge-updates/updates') + (qs ? '?' + qs : ''), {signal});
                render(res);
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(statusLine, err?.message || 'Could not load playthrough updates.', 'error');
            }
        };

        filterForm.addEventListener('submit', event => { event.preventDefault(); load(); });
        addBtn.addEventListener('click', () => openFactModal(null));
        refreshBtn.addEventListener('click', load);
        window.addEventListener('wk:dynamic-changed', load);
        load();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
