/**
 * World Knowledge Dynamic Rules Browser, Editor & Import/Export (mounted on view=dynamic).
 *
 * Calls /api/v1/edit/worldknowledge-updates/rules*:
 * - GET    .../rules?q=&source=&state=&limit=&offset=
 * - GET    .../rules/choices
 * - GET    .../rules/{rule_id}
 * - POST   .../rules                        (create or override rule)
 * - POST   .../rules/{rule_id}/enable|disable
 * - DELETE .../rules/{rule_id}              (revert stock override or delete custom rule)
 * - GET    .../rules/export
 * - POST   .../rules/import                 ({document, preview, replace_manual})
 */
(() => {
    'use strict';

    const PAGE_SIZE = 25;

    const boot = () => {
        const root = document.querySelector('[data-page="worldknowledge-dynamic"]');
        const sec = root?.querySelector('[data-wk-rules]');
        if (!root || !sec || !window.SynthUi) return;

        const {h, api, status, toast} = SynthUi;
        const url = SynthUi.url.for(root);
        const controller = new AbortController();
        const signal = controller.signal;
        window.addEventListener('pagehide', event => { if (!event.persisted) controller.abort(); });

        const sourceGroup = sec.querySelector('[data-rules-source-group]');
        const stateGroup = sec.querySelector('[data-rules-state-group]');
        const searchForm = sec.querySelector('[data-rules-search-form]');
        const statusLine = sec.querySelector('[data-rules-status]');
        const tbody = sec.querySelector('[data-rules-rows]');
        const pager = sec.querySelector('[data-rules-pager]');
        const addBtn = sec.querySelector('[data-rules-add]');
        const exportBtn = sec.querySelector('[data-rules-export]');

        const importFile = sec.querySelector('[data-rules-import-file]');
        const importText = sec.querySelector('[data-rules-import-text]');
        const replaceManual = sec.querySelector('[data-rules-replace-manual]');
        const importPreviewBtn = sec.querySelector('[data-rules-import-preview]');
        const importApplyBtn = sec.querySelector('[data-rules-import-apply]');
        const importResult = sec.querySelector('[data-rules-import-result]');

        const dialog = root.querySelector('[data-rule-dialog]');
        const dialogForm = dialog.querySelector('form');
        const dialogTitle = dialog.querySelector('[data-rule-dialog-title]');
        const dialogFields = dialog.querySelector('[data-rule-fields]');
        const dialogSave = dialog.querySelector('[data-rule-save]');

        // Adopt shared dialog frame and replace the raw Rule ID column with Trigger + This Save.
        dialog.querySelector('.library-dialog-head')?.classList.add('synth-dialog-head');
        dialog.querySelector('[data-rule-close]')?.classList.add('synth-dialog-close');
        dialog.querySelector('.library-dialog-actions')?.classList.add('synth-dialog-foot');
        if (addBtn) addBtn.textContent = 'Add Rule';
        const rulesHeadRow = sec.querySelector('.wk-rules-table thead tr');
        if (rulesHeadRow) {
            rulesHeadRow.replaceChildren(...['Trigger', 'Topics & Appends', 'Source', 'State', 'This Save', 'Actions'].map(label => h('th', {scope: 'col', text: label})));
        }

        const filter = {source: '', state: '', q: '', offset: 0};
        let jsonMode = false;
        let choicesCache = null;
        let lastCounts = null;
        let pendingImportDoc = null;

        const downloadJson = (filename, obj) => {
            const text = typeof obj === 'string' ? obj : JSON.stringify(obj, null, 2);
            const blob = new Blob([text], {type: 'application/json;charset=utf-8'});
            const href = URL.createObjectURL(blob);
            const a = h('a', {href, download: filename});
            document.body.append(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(href), 1500);
        };

        const renderFilterButtons = () => {
            const c = lastCounts || {};
            const sources = [
                ['', `All${c.total != null ? ` (${c.total})` : ''}`],
                ['stock', `Stock${c.stock != null ? ` (${c.stock})` : ''}`],
                ['plugin', `Plugin${c.plugin != null ? ` (${c.plugin})` : ''}`],
                ['custom', `Custom${c.custom != null ? ` (${c.custom})` : ''}`],
                ['manual', `Manual${c.manual != null ? ` (${c.manual})` : ''}`],
            ];
            sourceGroup.replaceChildren(...sources.map(([val, label]) => {
                const btn = h('button', {
                    type: 'button',
                    class: 'btn-sm' + (filter.source === val ? ' btn-primary' : ''),
                    'aria-pressed': String(filter.source === val),
                    'data-rule-source': val || 'all',
                    text: label,
                });
                btn.addEventListener('click', () => { filter.source = val; filter.offset = 0; load(); });
                return btn;
            }));

            const states = [
                ['', 'All States'],
                ['applies', 'Active'],
                ['off', 'Disabled'],
                ['reached', `Reached${c.reached != null ? ` (${c.reached})` : ''}`],
                ['waiting', 'Waiting'],
            ];
            stateGroup.replaceChildren(...states.map(([val, label]) => {
                const btn = h('button', {
                    type: 'button',
                    class: 'btn-sm' + (filter.state === val ? ' btn-primary' : ''),
                    'aria-pressed': String(filter.state === val),
                    'data-rule-state': val || 'all',
                    text: label,
                });
                btn.addEventListener('click', () => { filter.state = val; filter.offset = 0; load(); });
                return btn;
            }));
        };

        const describeTrigger = trig => {
            if (!trig || typeof trig !== 'object') return '—';
            const kind = trig.kind || 'quest_stage';
            if (kind === 'quest_stage') {
                return `Quest ${trig.editor_id || trig.form_id || '?'} (${trig.plugin || 'Fallout4.esm'}) stage ${trig.stage ?? '?'}`;
            }
            if (kind === 'actor_death') {
                return `Actor death: ${trig.editor_id || trig.form_id || '?'} (${trig.plugin || 'Fallout4.esm'})`;
            }
            return `${kind}: ${trig.editor_id || trig.owner || trig.settlement || trig.form_id || ''}`;
        };

        const loadChoices = async () => {
            if (choicesCache) return choicesCache;
            try {
                choicesCache = await api.json(url.edit('/worldknowledge-updates/rules/choices'), {signal});
            } catch {
                choicesCache = {topics: [], quests: [], actors: []};
            }
            return choicesCache;
        };

        const buildRuleFromForm = () => {
            const f = dialogForm.elements;
            const id = f.id.value.trim().toLowerCase();
            const kind = f.trigger_kind.value;
            const topic = f.topic.value.trim().toLowerCase();
            const basicText = f.basic_text.value.trim();
            const advText = f.advanced_text.value.trim();
            const trigger = {kind};
            if (f.plugin.value.trim()) trigger.plugin = f.plugin.value.trim();
            if (f.form_id.value.trim()) trigger.form_id = f.form_id.value.trim();
            if (f.editor_id.value.trim()) trigger.editor_id = f.editor_id.value.trim();
            if (kind === 'quest_stage') trigger.stage = Number.parseInt(f.stage.value || '0', 10) || 0;
            const append = {topic};
            if (basicText) append.basic_text = basicText;
            if (f.basic_tags.value.trim()) append.basic_tags = f.basic_tags.value.trim();
            if (advText) append.advanced_text = advText;
            if (f.advanced_tags.value.trim()) append.advanced_tags = f.advanced_tags.value.trim();
            const ruleObj = {id, trigger, appends: [append]};
            if (f.note.value.trim()) ruleObj.note = f.note.value.trim();
            return ruleObj;
        };

        const openRuleModal = async (existingItem = null) => {
            const choices = await loadChoices();
            const rule = existingItem?.rule || null;
            const trig = rule?.trigger || {};
            const firstAppend = Array.isArray(rule?.appends) && rule.appends[0] ? rule.appends[0] : {};
            const isEdit = !!existingItem;
            jsonMode = false;
            dialogTitle.textContent = isEdit ? 'Edit Rule' : 'Add Rule';

            const topicListId = 'wk-rule-topic-choices';
            const datalist = h('datalist', {id: topicListId},
                ...(Array.isArray(choices.topics) ? choices.topics.slice(0, 600).map(t => h('option', {value: t})) : [])
            );

            const errLine = h('p', {class: 'synth-status', 'data-rule-error': '', role: 'alert'});
            const formSections = h('div', {'data-rule-form-sections': ''},
                h('fieldset', {},
                    h('legend', {text: 'Rule Identity & Trigger'}),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Rule ID'}),
                        h('input', {
                            type: 'text',
                            name: 'id',
                            required: true,
                            readonly: isEdit,
                            value: existingItem?.rule_id || '',
                            placeholder: 'e.g. custom.sanctuary-fortified',
                        })
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Trigger Kind'}),
                        h('select', {name: 'trigger_kind'},
                            ['quest_stage', 'actor_death', 'faction_control', 'settlement_control', 'house_owned'].map(k =>
                                h('option', {value: k, selected: (trig.kind || 'quest_stage') === k, text: k})
                            )
                        )
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Plugin'}),
                        h('input', {type: 'text', name: 'plugin', value: trig.plugin || 'Fallout4.esm', placeholder: 'Fallout4.esm'})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Form ID (6–8 hex)'}),
                        h('input', {type: 'text', name: 'form_id', value: trig.form_id || '', placeholder: 'e.g. 0001CC2A'})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Editor ID'}),
                        h('input', {type: 'text', name: 'editor_id', value: trig.editor_id || '', placeholder: 'e.g. MQ102'})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Quest Stage (for quest_stage triggers)'}),
                        h('input', {type: 'number', name: 'stage', min: 0, max: 65535, value: trig.stage != null ? String(trig.stage) : '10'})
                    )
                ),
                h('fieldset', {},
                    h('legend', {text: 'Article Append'}),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Target Topic'}),
                        h('input', {type: 'text', name: 'topic', list: topicListId, required: true, value: firstAppend.topic || '', placeholder: 'e.g. sanctuary_hills'})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Basic Append Text'}),
                        h('textarea', {name: 'basic_text', rows: 3, text: firstAppend.basic_text || '', placeholder: 'What common Wastelanders hear after this event…'})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Basic Append Tags (optional)'}),
                        h('input', {type: 'text', name: 'basic_tags', value: firstAppend.basic_tags || '', placeholder: 'e.g. minutemen'})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Advanced Append Text (optional)'}),
                        h('textarea', {name: 'advanced_text', rows: 3, text: firstAppend.advanced_text || ''})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Advanced Append Tags (optional)'}),
                        h('input', {type: 'text', name: 'advanced_tags', value: firstAppend.advanced_tags || ''})
                    ),
                    h('label', {class: 'library-field'},
                        h('span', {text: 'Note (optional)'}),
                        h('input', {type: 'text', name: 'note', value: rule?.note || ''})
                    )
                )
            );

            // Tuck raw JSON editing inside an Advanced disclosure rather than crowding the dialog footer.
            const jsonEditor = h('textarea', {
                name: 'rule_json',
                class: 'wk-json-editor',
                rows: 12,
                hidden: true,
                'aria-label': 'Rule JSON',
                text: JSON.stringify(rule || {id: '', trigger: {kind: 'quest_stage', plugin: 'Fallout4.esm', stage: 10}, appends: [{topic: '', basic_text: ''}]}, null, 2),
            });
            const jsonToggle = h('button', {type: 'button', class: 'btn-sm', text: 'Edit As JSON'});
            jsonToggle.addEventListener('click', () => {
                status(errLine, '');
                if (!jsonMode) {
                    jsonEditor.value = JSON.stringify(buildRuleFromForm(), null, 2);
                    jsonMode = true;
                } else {
                    try {
                        const parsed = JSON.parse(jsonEditor.value);
                        if (!parsed || typeof parsed !== 'object') throw new Error('Rule JSON must be an object.');
                        const f = dialogForm.elements;
                        if (typeof parsed.id === 'string' && !isEdit) f.id.value = parsed.id;
                        if (parsed.trigger && typeof parsed.trigger === 'object') {
                            if (parsed.trigger.kind) f.trigger_kind.value = parsed.trigger.kind;
                            f.plugin.value = parsed.trigger.plugin || 'Fallout4.esm';
                            f.form_id.value = parsed.trigger.form_id || '';
                            f.editor_id.value = parsed.trigger.editor_id || '';
                            if (parsed.trigger.stage != null) f.stage.value = String(parsed.trigger.stage);
                        }
                        const ap = Array.isArray(parsed.appends) && parsed.appends[0] ? parsed.appends[0] : {};
                        f.topic.value = ap.topic || '';
                        f.basic_text.value = ap.basic_text || '';
                        f.basic_tags.value = ap.basic_tags || '';
                        f.advanced_text.value = ap.advanced_text || '';
                        f.advanced_tags.value = ap.advanced_tags || '';
                        f.note.value = parsed.note || '';
                        jsonMode = false;
                    } catch (err) {
                        status(errLine, err?.message || 'Fix invalid JSON before returning to the form.', 'error');
                        return;
                    }
                }
                formSections.hidden = jsonMode;
                jsonEditor.hidden = !jsonMode;
                jsonToggle.textContent = jsonMode ? 'Back To The Form' : 'Edit As JSON';
            });
            const advancedBox = h('details', {class: 'wk-json-advanced'},
                h('summary', {text: 'Advanced'}),
                h('div', {class: 'wk-json-tools'}, jsonToggle),
                jsonEditor
            );
            const subtitle = isEdit
                ? h('p', {class: 'synth-muted', text: `${existingItem.source || 'stock'}${existingItem.overridden ? ' (replaces stock rule)' : ''} · ${existingItem.status === 'active' ? 'Active' : 'Disabled'}`})
                : null;

            dialogFields.replaceChildren(subtitle, errLine, datalist, formSections, advancedBox);
            dialog.showModal();
        };

        dialogForm.addEventListener('submit', async event => {
            event.preventDefault();
            const errLine = dialogFields.querySelector('[data-rule-error]');
            let ruleObj;
            if (jsonMode) {
                try {
                    ruleObj = JSON.parse(dialogForm.elements.rule_json.value);
                    if (!ruleObj || typeof ruleObj !== 'object' || !ruleObj.id) {
                        throw new Error('Rule JSON must be an object with an id.');
                    }
                } catch (err) {
                    status(errLine, err?.message || 'Enter valid JSON for this rule.', 'error');
                    return;
                }
            } else {
                ruleObj = buildRuleFromForm();
                const firstAp = ruleObj.appends?.[0] || {};
                if (!ruleObj.id || !firstAp.topic || (!firstAp.basic_text && !firstAp.advanced_text)) {
                    status(errLine, 'Rule ID, target topic, and at least one append text are required.', 'error');
                    return;
                }
            }

            dialogSave.disabled = true;
            status(errLine, 'Saving rule…');
            try {
                await api.json(url.edit('/worldknowledge-updates/rules'), {
                    method: 'POST',
                    body: {rule: ruleObj},
                    purpose: api.EDIT,
                    signal,
                });
                dialog.close();
                toast('Rule saved.');
                await load();
                window.dispatchEvent(new CustomEvent('wk:rules-changed'));
                window.dispatchEvent(new CustomEvent('wk:dynamic-changed'));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(errLine, err?.message || 'Could not save rule.', 'error');
            } finally {
                dialogSave.disabled = false;
            }
        });

        dialog.querySelector('[data-rule-close]').addEventListener('click', () => dialog.close());
        dialog.querySelector('[data-rule-cancel]').addEventListener('click', () => dialog.close());

        const toggleRule = async (ruleId, enable) => {
            try {
                await api.json(url.edit(`/worldknowledge-updates/rules/${encodeURIComponent(ruleId)}/${enable ? 'enable' : 'disable'}`), {
                    method: 'POST',
                    body: {},
                    purpose: api.EDIT,
                    signal,
                });
                toast(enable ? 'Rule turned on.' : 'Rule turned off.');
                await load();
                window.dispatchEvent(new CustomEvent('wk:rules-changed'));
                window.dispatchEvent(new CustomEvent('wk:dynamic-changed'));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(statusLine, err?.message || 'Could not update rule status.', 'error');
            }
        };

        const revertOrDeleteRule = async item => {
            const label = item.overridden ? `Revert stock override for ${item.rule_id}?` : `Delete custom rule ${item.rule_id}?`;
            if (!window.confirm(label)) return;
            try {
                await api.json(url.edit(`/worldknowledge-updates/rules/${encodeURIComponent(item.rule_id)}`), {
                    method: 'DELETE',
                    purpose: api.EDIT,
                    signal,
                });
                toast(item.overridden ? 'Rule reverted to stock.' : 'Rule deleted.');
                await load();
                window.dispatchEvent(new CustomEvent('wk:rules-changed'));
                window.dispatchEvent(new CustomEvent('wk:dynamic-changed'));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(statusLine, err?.message || 'Could not remove rule.', 'error');
            }
        };

        const renderRows = res => {
            lastCounts = res.counts || {};
            renderFilterButtons();
            const items = Array.isArray(res.items) ? res.items : [];
            const total = Number(res.total || 0);
            if (!items.length) {
                status(statusLine, 'No dynamic rules match these filters.');
                tbody.replaceChildren(h('tr', {}, h('td', {colspan: 6, class: 'synth-muted', text: 'No matching rules.'})));
                pager.hidden = true;
                return;
            }
            status(statusLine, `Showing ${filter.offset + 1}–${filter.offset + items.length} of ${total} rules (catalog total: ${lastCounts.total ?? total}).`);

            tbody.replaceChildren(...items.map(item => {
                const isActive = item.status === 'active';
                const appends = Array.isArray(item.rule?.appends) ? item.rule.appends : [];
                const toggleBtn = h('button', {
                    type: 'button',
                    class: 'btn-sm',
                    'data-rule-toggle': item.rule_id,
                    text: isActive ? 'Disable' : 'Enable',
                });
                toggleBtn.addEventListener('click', () => toggleRule(item.rule_id, !isActive));

                const editBtn = h('button', {type: 'button', class: 'btn-sm', text: item.source === 'stock' ? 'Override' : 'Edit'});
                editBtn.addEventListener('click', () => openRuleModal(item));

                const actions = [toggleBtn, editBtn];
                if (item.source === 'manual' || item.source === 'custom' || item.overridden) {
                    const delBtn = h('button', {type: 'button', class: 'btn-sm danger', text: item.overridden ? 'Revert' : 'Delete'});
                    delBtn.addEventListener('click', () => revertOrDeleteRule(item));
                    actions.push(delBtn);
                }

                // Keep the raw Rule ID out of the table; expose it on the Trigger cell tooltip and inside Advanced JSON.
                return h('tr', {class: isActive ? '' : 'is-suppressed', 'data-rule-id': item.rule_id},
                    h('td', {title: `Rule ID: ${item.rule_id}`},
                        describeTrigger(item.rule?.trigger),
                        item.overridden ? h('div', {class: 'wk-sub-meta', text: 'Overridden'}) : null
                    ),
                    h('td', {}, appends.map(ap => h('div', {class: 'wk-rule-append'},
                        h('strong', {class: 'synth-mono', text: ap.topic}),
                        ': ',
                        String(ap.basic_text || ap.advanced_text || '').slice(0, 140)
                    ))),
                    h('td', {}, h('span', {class: 'wk-source-pill is-' + (item.source === 'manual' ? 'manual' : item.source === 'custom' ? 'custom' : 'stock'), text: item.source || 'stock'})),
                    h('td', {}, h('span', {class: 'synth-pill' + (isActive ? ' is-ok' : ''), text: isActive ? 'Active' : 'Disabled'})),
                    h('td', {}, item.reached ? h('span', {class: 'synth-pill is-ok', text: 'Reached'}) : h('span', {class: 'synth-muted', text: 'Waiting'})),
                    h('td', {class: 'library-actions'}, ...actions)
                );
            }));

            const pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
            const curPage = Math.floor(filter.offset / PAGE_SIZE);
            if (pages > 1) {
                pager.hidden = false;
                const prev = h('button', {type: 'button', class: 'btn-sm', disabled: curPage === 0, text: 'Previous'});
                const next = h('button', {type: 'button', class: 'btn-sm', disabled: curPage >= pages - 1, text: 'Next'});
                prev.addEventListener('click', () => { filter.offset = Math.max(0, filter.offset - PAGE_SIZE); load(); });
                next.addEventListener('click', () => { filter.offset += PAGE_SIZE; load(); });
                pager.replaceChildren(prev, h('span', {class: 'synth-muted', text: `Page ${curPage + 1} of ${pages}`}), next);
            } else {
                pager.hidden = true;
            }
        };

        const load = async () => {
            status(statusLine, 'Loading dynamic rules…');
            try {
                const qs = SynthUi.url.query({
                    q: filter.q,
                    source: filter.source,
                    state: filter.state,
                    limit: PAGE_SIZE,
                    offset: filter.offset,
                });
                const res = await api.json(url.edit('/worldknowledge-updates/rules') + (qs ? '?' + qs : ''), {signal});
                renderRows(res);
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(statusLine, err?.message || 'Could not load dynamic rules.', 'error');
            }
        };

        exportBtn.addEventListener('click', async () => {
            try {
                const res = await api.json(url.edit('/worldknowledge-updates/rules/export'), {signal});
                downloadJson('worldknowledge-dynamic-rules.json', res);
                toast(`Exported ${res.count || 0} authored dynamic rule(s).`);
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(statusLine, err?.message || 'Could not export rules.', 'error');
            }
        });

        const readImportDoc = async () => {
            const file = importFile.files?.[0];
            const raw = file ? await file.text() : importText.value.trim();
            if (!raw) throw new Error('Select a JSON file or paste a rules JSON document first.');
            return JSON.parse(raw);
        };

        importPreviewBtn.addEventListener('click', async () => {
            importApplyBtn.disabled = true;
            pendingImportDoc = null;
            try {
                const doc = await readImportDoc();
                const res = await api.json(url.edit('/worldknowledge-updates/rules/import'), {
                    method: 'POST',
                    body: {document: doc, preview: true, replace_manual: replaceManual.checked},
                    purpose: api.EDIT,
                    signal,
                });
                pendingImportDoc = doc;
                importApplyBtn.disabled = false;
                const s = res.summary || {};
                importResult.replaceChildren(h('p', {
                    class: 'synth-status',
                    role: 'status',
                    text: `Preview: ${s.total || 0} rules (${s.new || 0} new, ${s.override_stock || 0} stock overrides, ${s.update_existing || 0} updates, ${s.skipped_manual || 0} manual skipped).`,
                }));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                importResult.replaceChildren(h('p', {class: 'synth-status', 'data-kind': 'error', role: 'alert', text: err?.message || 'Import preview failed.'}));
            }
        });

        importApplyBtn.addEventListener('click', async () => {
            if (!pendingImportDoc) return;
            importApplyBtn.disabled = true;
            try {
                const res = await api.json(url.edit('/worldknowledge-updates/rules/import'), {
                    method: 'POST',
                    body: {document: pendingImportDoc, preview: false, replace_manual: replaceManual.checked},
                    purpose: api.EDIT,
                    signal,
                });
                pendingImportDoc = null;
                importResult.replaceChildren(h('p', {
                    class: 'synth-status',
                    role: 'status',
                    text: `Imported ${res.imported || 0} rule(s). Appends: +${res.appends_added || 0} / -${res.appends_removed || 0}.`,
                }));
                toast(`Imported ${res.imported || 0} dynamic rule(s).`);
                await load();
                window.dispatchEvent(new CustomEvent('wk:rules-changed'));
                window.dispatchEvent(new CustomEvent('wk:dynamic-changed'));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                importResult.replaceChildren(h('p', {class: 'synth-status', 'data-kind': 'error', role: 'alert', text: err?.message || 'Import apply failed.'}));
            }
        });

        addBtn.addEventListener('click', () => openRuleModal(null));
        searchForm.addEventListener('submit', event => {
            event.preventDefault();
            filter.q = searchForm.elements.q.value.trim();
            filter.offset = 0;
            load();
        });

        renderFilterButtons();
        load();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
