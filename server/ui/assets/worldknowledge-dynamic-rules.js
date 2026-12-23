/**
 * World State rules: list, editor, upload and export (mounted on view=dynamic), laid out as CHIM 4's World Oghma.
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

    const PAGE_SIZE = 50;

    const boot = () => {
        const root = document.querySelector('[data-page="worldknowledge-dynamic"]');
        const sec = root?.querySelector('[data-wk-rules]');
        if (!root || !sec || !window.SynthUi) return;

        const {h, api, status, toast} = SynthUi;
        const {filterRow, countBar, pager: pagerButtons, tags, badge, words, playerText, empty} = WkList;
        const url = SynthUi.url.for(root);
        const controller = new AbortController();
        const signal = controller.signal;
        window.addEventListener('pagehide', event => { if (!event.persisted) controller.abort(); });

        const filterHost = sec.querySelector('[data-rules-filters]');
        const countsLine = root.querySelector('[data-rules-counts]');
        const searchForm = sec.querySelector('[data-rules-search-form]');
        const statusLine = sec.querySelector('[data-rules-status]');
        const listHost = sec.querySelector('[data-rules-list]');
        const pager = sec.querySelector('[data-rules-pager]');
        const addBtn = sec.querySelector('[data-rules-add]');
        const exportBtn = root.querySelector('[data-rules-export]');

        const importFile = root.querySelector('[data-rules-import-file]');
        const importText = root.querySelector('[data-rules-import-text]');
        const replaceManual = root.querySelector('[data-rules-replace-manual]');
        const importPreviewBtn = root.querySelector('[data-rules-import-preview]');
        const importApplyBtn = root.querySelector('[data-rules-import-apply]');
        const importResult = root.querySelector('[data-rules-import-result]');

        const dialog = root.querySelector('[data-rule-dialog]');
        const dialogForm = dialog.querySelector('form');
        const dialogTitle = dialog.querySelector('[data-rule-dialog-title]');
        const dialogFields = dialog.querySelector('[data-rule-fields]');
        const dialogSave = dialog.querySelector('[data-rule-save]');
        const dialogToggle = dialog.querySelector('[data-rule-toggle]');
        const dialogRemove = dialog.querySelector('[data-rule-remove]');

        // Adopt the shared dialog frame.
        dialog.querySelector('.library-dialog-head')?.classList.add('synth-dialog-head');
        dialog.querySelector('[data-rule-close]')?.classList.add('synth-dialog-close');
        dialog.querySelector('.library-dialog-actions')?.classList.add('synth-dialog-foot');

        const filter = {source: '', state: '', q: '', offset: 0};
        let jsonMode = false;
        let choicesCache = null;
        // The rule open in the dialog, so parts the form has no field for (further articles, faction triggers) are saved back.
        let openItem = null;
        let baseRule = null;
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

        const renderFilters = () => {
            const row = (label, key, options) => filterRow({label, options, value: filter[key], onPick: value => {
                filter[key] = value;
                filter.offset = 0;
                renderFilters();
                load();
            }});
            filterHost.replaceChildren(
                row('Source', 'source', [['', 'All'], ['stock', 'Stock'], ['plugin', 'Plugin'], ['custom', 'Custom'], ['manual', 'Manual']]),
                row('State', 'state', [['', 'All'], ['applies', 'Applies'], ['off', 'Off'], ['reached', 'Reached'], ['waiting', 'Not Reached']]));
        };

        // "MQ102 · stage 10", "PrestonGarvey · death", "Sanctuary · settlement control".
        const describeTrigger = trigger => {
            const kind = trigger?.kind || 'quest_stage';
            const name = trigger?.editor_id || trigger?.owner || trigger?.settlement || trigger?.form_id || '?';
            if (kind === 'quest_stage') return `${name} · stage ${trigger?.stage ?? '?'}`;
            return `${name} · ${kind === 'actor_death' ? 'death' : words(kind).toLowerCase()}`;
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
            const trigger = {...(baseRule?.trigger?.kind === kind ? baseRule.trigger : {}), kind};
            for (const field of ['plugin', 'form_id', 'editor_id', 'stage']) delete trigger[field];
            if (f.plugin.value.trim()) trigger.plugin = f.plugin.value.trim();
            if (f.form_id.value.trim()) trigger.form_id = f.form_id.value.trim();
            if (f.editor_id.value.trim()) trigger.editor_id = f.editor_id.value.trim();
            if (kind === 'quest_stage') trigger.stage = Number.parseInt(f.stage.value || '0', 10) || 0;
            const append = {...baseRule?.appends?.[0], topic};
            for (const field of ['basic_text', 'basic_tags', 'advanced_text', 'advanced_tags']) delete append[field];
            if (basicText) append.basic_text = basicText;
            if (f.basic_tags.value.trim()) append.basic_tags = f.basic_tags.value.trim();
            if (advText) append.advanced_text = advText;
            if (f.advanced_tags.value.trim()) append.advanced_tags = f.advanced_tags.value.trim();
            const ruleObj = {...baseRule, id, trigger, appends: [append, ...(baseRule?.appends || []).slice(1)]};
            delete ruleObj.note;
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
            openItem = existingItem;
            baseRule = rule;
            const removable = isEdit && (existingItem.source === 'manual' || existingItem.source === 'custom' || existingItem.overridden);
            dialogToggle.hidden = !isEdit;
            dialogToggle.textContent = existingItem?.status === 'active' ? 'Turn Off' : 'Turn On';
            dialogRemove.hidden = !removable;
            dialogRemove.textContent = existingItem?.overridden ? 'Revert To Stock' : 'Delete';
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
                        baseRule = parsed;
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
                ? h('p', {class: 'synth-muted', text: `${words(existingItem.source || 'stock')}${existingItem.overridden ? ' (replaces the stock rule)' : ''} · ${existingItem.status === 'active' ? 'Applies' : 'Off'}`
                    + (rule?.appends?.length > 1 ? ` · Adds to ${rule.appends.length} articles; this form edits the first, and Edit As JSON shows them all.` : '')
                    + (existingItem.source === 'stock' ? ' · Saving keeps the stock rule and stores your version in its place.' : '')})
                : null;

            dialogFields.replaceChildren(...(subtitle ? [subtitle] : []), errLine, datalist, formSections, advancedBox);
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
            dialogToggle.disabled = true;
            try {
                await api.json(url.edit(`/worldknowledge-updates/rules/${encodeURIComponent(ruleId)}/${enable ? 'enable' : 'disable'}`), {
                    method: 'POST',
                    body: {},
                    purpose: api.EDIT,
                    signal,
                });
                dialog.close();
                toast(enable ? 'Rule turned on.' : 'Rule turned off.');
                await load();
                window.dispatchEvent(new CustomEvent('wk:rules-changed'));
                window.dispatchEvent(new CustomEvent('wk:dynamic-changed'));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(dialogFields.querySelector('[data-rule-error]'), err?.message || 'Could not update rule status.', 'error');
            } finally {
                dialogToggle.disabled = false;
            }
        };

        const revertOrDeleteRule = async item => {
            const label = item.overridden ? `Remove your version of ${item.rule_id} and use the stock rule again?` : `Delete the rule ${item.rule_id}?`;
            if (!window.confirm(label)) return;
            try {
                await api.json(url.edit(`/worldknowledge-updates/rules/${encodeURIComponent(item.rule_id)}`), {
                    method: 'DELETE',
                    purpose: api.EDIT,
                    signal,
                });
                dialog.close();
                toast(item.overridden ? 'Rule reverted to stock.' : 'Rule deleted.');
                await load();
                window.dispatchEvent(new CustomEvent('wk:rules-changed'));
                window.dispatchEvent(new CustomEvent('wk:dynamic-changed'));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(dialogFields.querySelector('[data-rule-error]'), err?.message || 'Could not remove rule.', 'error');
            }
        };

        // One text cell: the full appended text, under its article's name when the rule adds to several.
        const textCell = (appends, field) => {
            const parts = appends.filter(append => append[field]);
            if (!parts.length) return h('td', {class: 'wk-none', text: 'None'});
            return h('td', {class: 'wk-text'}, parts.map(append => h('div', {class: 'wk-append'},
                appends.length > 1 ? h('strong', {text: `${words(append.topic)}: `}) : null, playerText(append[field]))));
        };
        const ruleRow = item => {
            const applies = item.status === 'active';
            const appends = Array.isArray(item.rule?.appends) ? item.rule.appends : [];
            const source = item.source || 'stock';
            const trigger = item.rule?.trigger;
            const edit = h('button', {type: 'button', text: 'Edit', 'aria-label': `Edit rule ${item.rule_id}`});
            edit.addEventListener('click', () => openRuleModal(item));
            return h('tr', {class: applies ? null : 'is-off', 'data-rule-id': item.rule_id},
                h('td', {title: `Rule ID: ${item.rule_id}`}, h('strong', {text: describeTrigger(trigger)}),
                    item.rule?.note ? h('div', {class: 'wk-none', text: item.rule.note}) : null),
                h('td', {}, tags(appends.map(append => append.topic))),
                textCell(appends, 'basic_text'),
                textCell(appends, 'advanced_text'),
                h('td', {}, h('span', {class: `wk-source-pill is-${source}`, text: words(source)}), item.overridden ? h('div', {class: 'wk-none', text: 'Replaces stock'}) : null),
                h('td', {}, badge(applies ? 'Applies' : 'Off', applies ? 'on' : 'off')),
                h('td', {class: item.reached ? null : 'wk-none', text: item.reached ? 'Reached' : 'Not reached'}),
                h('td', {}, h('div', {class: 'wk-row-actions'}, edit)));
        };
        const renderRows = res => {
            const counts = res.counts || {};
            countsLine.textContent = `${counts.stock || 0} stock, ${counts.plugin || 0} plugin, ${counts.custom || 0} custom and ${counts.manual || 0} manual rules; ${counts.reached || 0} reached in this save.`;
            const items = Array.isArray(res.items) ? res.items : [];
            const total = Number(res.total || 0);
            status(statusLine, '');
            pager.replaceChildren(...(items.length ? pagerButtons({offset: filter.offset, total, size: PAGE_SIZE, onGo: offset => { filter.offset = offset; load(); }}) : []));
            if (!items.length) {
                const clear = h('button', {type: 'button', text: 'Clear search and filters'});
                clear.addEventListener('click', () => {
                    Object.assign(filter, {source: '', state: '', q: '', offset: 0});
                    searchForm.reset();
                    renderFilters();
                    load();
                });
                listHost.replaceChildren(empty('No rules match.', clear));
                return;
            }
            const columns = ['Trigger', 'Appends To', 'Basic Text', 'Advanced Text', 'Source', 'State', 'This Save', 'Actions'];
            listHost.replaceChildren(
                countBar({offset: filter.offset, shown: items.length, total, size: PAGE_SIZE, noun: total === 1 ? 'rule' : 'rules'}),
                h('div', {class: 'wk-pane', tabindex: '0', role: 'region', 'aria-label': 'World State rules'},
                    h('table', {class: 'synth-table wk-rules-table'},
                        h('thead', {}, h('tr', {}, columns.map(text => h('th', {scope: 'col', text})))),
                        h('tbody', {}, items.map(ruleRow)))));
        };

        const load = async () => {
            status(statusLine, 'Loading rules…');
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
                status(statusLine, err?.message || 'Could not load the rules.', 'error');
            }
        };

        exportBtn.addEventListener('click', async () => {
            try {
                const res = await api.json(url.edit('/worldknowledge-updates/rules/export'), {signal});
                downloadJson('worldknowledge-dynamic-rules.json', res);
                toast(`Exported ${res.count || 0} custom and manual rules.`);
            } catch (err) {
                if (err?.name === 'AbortError') return;
                importResult.replaceChildren(h('p', {class: 'synth-status', 'data-kind': 'error', role: 'alert', text: err?.message || 'Could not export the rules.'}));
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
                    text: `Reviewed ${s.total || 0} rules: ${s.new || 0} new, ${s.override_stock || 0} replacing stock rules, ${s.update_existing || 0} updates, ${s.skipped_manual || 0} manual rules kept. Store Upload saves them.`,
                }));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                importResult.replaceChildren(h('p', {class: 'synth-status', 'data-kind': 'error', role: 'alert', text: err?.message || 'The upload could not be reviewed.'}));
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
                    text: `Stored ${res.imported || 0} rules. This save: ${res.appends_added || 0} texts added, ${res.appends_removed || 0} removed.`,
                }));
                toast(`Stored ${res.imported || 0} rules.`);
                await load();
                window.dispatchEvent(new CustomEvent('wk:rules-changed'));
                window.dispatchEvent(new CustomEvent('wk:dynamic-changed'));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                importResult.replaceChildren(h('p', {class: 'synth-status', 'data-kind': 'error', role: 'alert', text: err?.message || 'The upload was not stored.'}));
            }
        });

        addBtn.addEventListener('click', () => openRuleModal(null));
        dialogToggle.addEventListener('click', () => toggleRule(openItem.rule_id, openItem.status !== 'active'));
        dialogRemove.addEventListener('click', () => revertOrDeleteRule(openItem));
        searchForm.addEventListener('submit', event => {
            event.preventDefault();
            filter.q = searchForm.elements.q.value.trim();
            filter.offset = 0;
            load();
        });

        renderFilters();
        load();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
