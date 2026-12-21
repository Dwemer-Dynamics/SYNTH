/**
 * World Knowledge Gameplay & Happening-Grouped Rumors UI (templates/worldknowledge-play.twig).
 *
 * Calls:
 * - GET  /api/v1/edit/worldknowledge/rumor/status
 * - GET  /api/v1/edit/worldknowledge/rumor?view=rumors|learned&...
 * - POST /api/v1/edit/worldknowledge/rumor                      (Add Rumor: where, type, text, lifetime_days, severity)
 * - POST /api/v1/edit/worldknowledge/rumor/{id}/extend          ({days, playthrough, load_key, source_table})
 * - POST /api/v1/edit/worldknowledge/rumor/{id}/suppress|restore ({playthrough, load_key, revision, source_table})
 * - POST /api/v1/edit/worldknowledge-updates/{update_id}/suppress|restore (for Learned rows)
 * - GET  /api/v1/edit/config + /config/_schema + PATCH /api/v1/edit/config/{key} (grouped WORLDKNOWLEDGE_* settings)
 */
SynthUi.page('worldknowledge-gameplay', ctx => {
    'use strict';

    const {root, h, api, status, toast, signal, url} = ctx;
    const GAME_DAY = 10000000;
    const PAGE_SIZE = 25;

    const refreshBtn = root.querySelector('[data-gp-refresh]');
    const statusLine = root.querySelector('[data-gp-status-line]');
    const summaryHost = root.querySelector('[data-gp-summary]');
    const cursorsHost = root.querySelector('[data-gp-cursors]');

    const addForm = root.querySelector('[data-gp-add-form]');
    const addSubmit = root.querySelector('[data-gp-add-submit]');
    const addStatus = root.querySelector('[data-gp-add-status]');

    const listTitle = root.querySelector('[data-gp-list-title]');
    const viewButtons = [...root.querySelectorAll('[data-gp-view]')];
    const filterForm = root.querySelector('[data-gp-filters]');
    const stateWrap = root.querySelector('[data-gp-filter-state-wrap]');
    const sourceWrap = root.querySelector('[data-gp-filter-source-wrap]');
    const severityWrap = root.querySelector('[data-gp-filter-severity-wrap]');
    const kindWrap = root.querySelector('[data-gp-filter-kind-wrap]');
    const listStatus = root.querySelector('[data-gp-list-status]');
    const listBody = root.querySelector('[data-gp-list-body]');
    const pager = root.querySelector('[data-gp-pager]');

    const settingsStatus = root.querySelector('[data-gp-settings-status]');
    const settingsBody = root.querySelector('[data-gp-settings-body]');

    let viewMode = root.dataset.list === 'learned' ? 'learned' : 'rumors';
    let offset = 0;
    let currentScope = {playthrough_id: null, load_key: null};

    const dayLabel = gamets => Number.isSafeInteger(gamets) && gamets > 0
        ? `Day ${Math.floor(gamets / GAME_DAY).toLocaleString()}`
        : '';

    const statBox = (label, value, tone = '') => h('div', {class: 'wk-stat-box ' + tone},
        h('small', {text: label}),
        h('strong', {text: String(value ?? '—')})
    );

    const pillClassForState = st => {
        if (st === 'live' || st === 'active') return 'is-ok';
        if (st === 'pending' || st === 'lore') return 'is-warning';
        return '';
    };

    const syncViewUI = () => {
        listTitle.textContent = viewMode === 'learned' ? 'Learned In This Save' : 'Happening-Grouped Rumors';
        viewButtons.forEach(btn => {
            const active = btn.dataset.gpView === viewMode;
            btn.classList.toggle('btn-primary', active);
            btn.setAttribute('aria-pressed', String(active));
        });
        const isRumors = viewMode === 'rumors';
        sourceWrap.hidden = !isRumors;
        severityWrap.hidden = !isRumors;
        kindWrap.hidden = isRumors;
        const statusSelect = filterForm.elements.status;
        if (isRumors) {
            statusSelect.replaceChildren(
                h('option', {value: '', text: 'Live & Pending'}),
                h('option', {value: 'live', text: 'Live'}),
                h('option', {value: 'pending', text: 'Pending'}),
                h('option', {value: 'suppressed', text: 'Suppressed'}),
                h('option', {value: 'expired', text: 'Expired'}),
                h('option', {value: 'lore', text: 'Lore'})
            );
        } else {
            statusSelect.replaceChildren(
                h('option', {value: '', text: 'All'}),
                h('option', {value: 'active', text: 'Active'}),
                h('option', {value: 'suppressed', text: 'Suppressed'})
            );
        }
    };

    const loadStatus = async () => {
        status(statusLine, 'Loading gameplay status…');
        try {
            const res = await api.json(url.edit('/worldknowledge/rumor/status'), {signal});
            const pt = res.playthrough || {};
            const c = pt.counts || {};
            const cur = pt.cursors || {};
            const modeLabel = !res.enabled ? 'Off' : (res.shadow ? 'Shadow (Not In Prompts)' : 'Active (Reaches Prompts)');
            const updLabel = !res.updates_enabled ? 'Off' : (res.updates_shadow ? 'Shadow' : 'Active');

            const lastPass = res.worker?.last_run
                ? (SynthUi.formatLocalTime(res.worker.last_run) || res.worker.last_run)
                : 'Waiting for the first check';
            summaryHost.replaceChildren(
                statBox('Gameplay Learning', modeLabel, res.reaches_prompts ? 'is-ok' : ''),
                statBox('World State Rules', updLabel),
                statBox('Active Save', pt.playthrough_id || 'No save is active'),
                statBox('Live & Pending Rumors', `${Number(c.live_rumors || 0).toLocaleString('en-US')} live · ${Number(c.pending_rumors || 0).toLocaleString('en-US')} pending`),
                statBox('Suppressed / Expired / Lore', `${Number(c.suppressed_rumors || 0).toLocaleString('en-US')} / ${Number(c.expired_rumors || 0).toLocaleString('en-US')} / ${Number(c.lore_rumors || 0).toLocaleString('en-US')}`),
                statBox('Names Known / Facts', `${Number(c.knows || 0).toLocaleString('en-US')} knows · ${Number(c.active_facts || 0).toLocaleString('en-US')} facts`),
                statBox('Rumors Spread', Number(c.spread ?? c.rumor_steps ?? c.live_rumors ?? 0).toLocaleString('en-US')),
                statBox('Worker Last Pass', lastPass)
            );

            // Event cursors are database row IDs rather than counts; report plain-English sync status instead.
            if (pt.playthrough_id) {
                const latestId = Number(cur.latest_event_id ?? pt.latest_event_id ?? 0);
                const lastId = Number(cur.last_event_id ?? pt.last_event_id ?? 0);
                const eventsState = latestId > lastId ? 'New game events waiting' : 'All game events read';
                cursorsHost.textContent = `${eventsState} · Contact days tracked: ${Number(c.contact_days || 0).toLocaleString('en-US')}`;
                status(statusLine, `Active save: ${pt.playthrough_id}.`);
            } else {
                cursorsHost.textContent = 'No save is active. Load a save in Fallout 4 first.';
                status(statusLine, 'No save is active.');
            }
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(statusLine, err?.message || 'Could not load gameplay status.', 'error');
        }
    };

    const handleConflictError = err => {
        if (err?.code === 'load_changed' || err?.code === 'rumor_changed') {
            status(listStatus, `${err.message} Refreshing to load the latest playthrough revision…`, 'error');
            loadStatus();
            loadList();
            return;
        }
        status(listStatus, err?.message || 'Action failed.', 'error');
    };

    const mutateRumorVisibility = async (item, suppress) => {
        const body = {
            playthrough: item.playthrough_id || currentScope.playthrough_id,
            load_key: item.load_key || currentScope.load_key,
            revision: item.revision,
            source_table: item.source_table || 'update',
        };
        try {
            const res = await api.json(url.edit(`/worldknowledge/rumor/${item.id}/${suppress ? 'suppress' : 'restore'}`), {
                method: 'POST',
                body,
                purpose: api.EDIT,
                signal,
            });
            toast(`${suppress ? 'Suppressed' : 'Restored'} happening (${res.affected || 1} row(s)).`);
            await Promise.all([loadStatus(), loadList()]);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            handleConflictError(err);
        }
    };

    const extendRumor = async (item, days) => {
        const body = {
            days,
            playthrough: item.playthrough_id || currentScope.playthrough_id,
            load_key: item.load_key || currentScope.load_key,
            source_table: item.source_table || 'update',
        };
        try {
            await api.json(url.edit(`/worldknowledge/rumor/${item.id}/extend`), {
                method: 'POST',
                body,
                purpose: api.EDIT,
                signal,
            });
            toast(`Extended rumor by ${days} game day(s).`);
            await Promise.all([loadStatus(), loadList()]);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            handleConflictError(err);
        }
    };

    const renderReachTimeline = item => {
        const steps = Array.isArray(item.reach) ? item.reach : [];
        if (!steps.length) return null;
        return h('ol', {class: 'wk-reach-timeline', 'aria-label': 'Rumors Spread timeline'}, steps.map(step => {
            const reached = !!step.reached;
            const tags = Array.isArray(step.tags) ? step.tags.join(', ') : '';
            const when = reached
                ? (dayLabel(step.gamets) || 'Reached')
                : (step.due_gamets ? `Due ${dayLabel(step.due_gamets)}` : 'Scheduled');
            return h('li', {class: 'wk-reach-step' + (reached ? ' is-reached' : ' is-pending')},
                h('strong', {text: String(step.step || 'step')}),
                h('span', {class: 'wk-reach-when', text: when}),
                tags ? h('small', {class: 'synth-muted', text: tags}) : null
            );
        }));
    };

    const renderRumors = res => {
        currentScope = {playthrough_id: res.playthrough_id || null, load_key: res.load_key || null};
        const items = Array.isArray(res.items) ? res.items : [];
        const total = Number(res.total || 0);
        const s = res.summary || {};

        if (!items.length) {
            status(listStatus, res.playthrough_id
                ? `No rumors match these filters (${Number(s.total || 0).toLocaleString('en-US')} total happenings in this save).`
                : 'No save is active.');
            listBody.replaceChildren(h('p', {class: 'synth-muted', text: 'No rumors found.'}));
            pager.hidden = true;
            return;
        }

        status(listStatus, `Showing ${offset + 1}–${offset + items.length} of ${total} happening(s) (${s.live || 0} live, ${s.pending || 0} pending, ${s.suppressed || 0} suppressed, ${s.expired || 0} expired, ${s.lore || 0} lore).`);

        listBody.replaceChildren(...items.map(item => {
            const isSuppressed = item.state === 'suppressed';
            const visBtn = h('button', {
                type: 'button',
                class: 'btn-sm' + (isSuppressed ? '' : ' danger'),
                'data-rumor-toggle': String(item.id),
                'data-source-table': item.source_table || 'update',
                text: isSuppressed ? 'Restore' : 'Suppress',
            });
            visBtn.addEventListener('click', () => mutateRumorVisibility(item, !isSuppressed));

            const extendBtn = h('button', {
                type: 'button',
                class: 'btn-sm',
                'data-rumor-extend': String(item.id),
                disabled: isSuppressed || item.state === 'lore',
                text: 'Extend +7d',
            });
            extendBtn.addEventListener('click', () => extendRumor(item, 7));

            const topics = Array.isArray(item.topics) ? item.topics : [];
            const renewals = Array.isArray(item.renewal_history) ? item.renewal_history : [];
            const metaParts = [
                item.where ? `Where: ${item.where}` : null,
                item.rumor_type ? `Type: ${item.rumor_type}` : null,
                item.by_hand ? 'Hand-written' : 'Gameplay',
                item.score != null ? `Score: ${item.score}` : null,
                item.judge ? `Judge: ${item.judge}` : null,
                item.days_remaining != null ? `${item.days_remaining}d left` : null,
                item.renewals > 0 ? `${item.renewals} renewal(s)` : null,
            ].filter(Boolean);

            return h('article', {
                class: 'wk-rumor-card' + (isSuppressed ? ' is-suppressed' : ''),
                'data-happening-id': String(item.id),
                'data-state': item.state || '',
            },
                h('header', {class: 'wk-rumor-head'},
                    h('div', {class: 'wk-rumor-pills'},
                        h('span', {class: 'synth-pill ' + pillClassForState(item.state), text: item.state || 'live'}),
                        item.severity ? h('span', {class: 'wk-sev-pill is-' + item.severity, text: item.severity}) : null,
                        h('span', {class: 'wk-kind-pill synth-mono', text: item.source_table || 'update'})
                    ),
                    h('div', {class: 'wk-rumor-actions'}, extendBtn, visBtn)
                ),
                h('p', {class: 'wk-rumor-text', text: item.text || ''}),
                h('p', {class: 'wk-rumor-meta synth-muted', text: metaParts.join(' · ')}),
                topics.length ? h('div', {class: 'wk-pill-list'}, topics.map(t => h('span', {class: 'library-chip synth-mono', text: t}))) : null,
                renderReachTimeline(item),
                renewals.length ? h('p', {class: 'wk-rumor-renewals synth-muted', text: `Renewal history: ${renewals.map(r => dayLabel(r.gamets) || 'renewed').join(', ')}`}) : null
            );
        }));

        renderPager(total);
    };

    const renderLearned = res => {
        const items = Array.isArray(res.items) ? res.items : [];
        const total = Number(res.total || 0);
        if (!items.length) {
            status(listStatus, 'No gameplay-learned records match these filters.');
            listBody.replaceChildren(h('p', {class: 'synth-muted', text: 'No learned entries found.'}));
            pager.hidden = true;
            return;
        }
        status(listStatus, `Showing ${offset + 1}–${offset + items.length} of ${total} gameplay-learned record(s).`);

        const rows = items.map(item => {
            const suppressed = item.status === 'suppressed';
            const toggleBtn = h('button', {
                type: 'button',
                class: 'btn-sm',
                text: suppressed ? 'Restore' : 'Suppress',
            });
            toggleBtn.addEventListener('click', async () => {
                try {
                    await api.json(url.edit(`/worldknowledge-updates/${item.update_id}/${suppressed ? 'restore' : 'suppress'}`), {
                        method: 'POST',
                        body: {},
                        purpose: api.EDIT,
                        signal,
                    });
                    toast(`${suppressed ? 'Restored' : 'Suppressed'} learned record #${item.update_id}.`);
                    await Promise.all([loadStatus(), loadList()]);
                } catch (err) {
                    if (err?.name === 'AbortError') return;
                    status(listStatus, err?.message || 'Could not update record.', 'error');
                }
            });

            return h('tr', {class: suppressed ? 'is-suppressed' : ''},
                h('td', {class: 'synth-mono', text: item.topic || '—'}),
                h('td', {}, h('span', {class: 'wk-kind-pill', text: item.gameplay_kind || 'fact'})),
                h('td', {}, h('span', {class: 'synth-pill ' + pillClassForState(item.status), text: item.status || 'active'})),
                h('td', {text: item.basic_text || item.advanced_text || '(Knowledge tag unlock)'}),
                h('td', {class: 'synth-mono', text: item.audience_tags || item.basic_tags || item.advanced_tags || '—'}),
                h('td', {}, toggleBtn)
            );
        });

        listBody.replaceChildren(h('div', {class: 'synth-table-scroll', tabindex: 0, role: 'region', 'aria-label': 'Learned records'},
            h('table', {class: 'synth-table wk-learned-table'},
                h('thead', {}, h('tr', {}, ['Topic', 'Kind', 'Status', 'What Was Learned', 'Audience / Tags', 'Actions'].map(t => h('th', {scope: 'col', text: t})))),
                h('tbody', {}, rows)
            )
        ));
        renderPager(total);
    };

    const renderPager = total => {
        const pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
        const cur = Math.floor(offset / PAGE_SIZE);
        if (pages <= 1) {
            pager.hidden = true;
            return;
        }
        pager.hidden = false;
        const prev = h('button', {type: 'button', class: 'btn-sm', disabled: cur === 0, text: 'Previous'});
        const next = h('button', {type: 'button', class: 'btn-sm', disabled: cur >= pages - 1, text: 'Next'});
        prev.addEventListener('click', () => { offset = Math.max(0, offset - PAGE_SIZE); loadList(); });
        next.addEventListener('click', () => { offset += PAGE_SIZE; loadList(); });
        pager.replaceChildren(prev, h('span', {class: 'synth-muted', text: `Page ${cur + 1} of ${pages}`}), next);
    };

    const loadList = async () => {
        status(listStatus, viewMode === 'learned' ? 'Loading learned records…' : 'Loading happening-grouped rumors…');
        try {
            const f = filterForm.elements;
            const qs = SynthUi.url.query({
                view: viewMode,
                q: f.q.value.trim(),
                status: f.status.value,
                source: viewMode === 'rumors' ? f.source.value : '',
                severity: viewMode === 'rumors' ? f.severity.value : '',
                kind: viewMode === 'learned' ? f.kind.value : '',
                limit: PAGE_SIZE,
                offset,
            });
            const res = await api.json(url.edit('/worldknowledge/rumor') + '?' + qs, {signal});
            if (viewMode === 'learned') renderLearned(res);
            else renderRumors(res);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(listStatus, err?.message || 'Could not load records.', 'error');
        }
    };

    // Add Rumor form
    addForm.addEventListener('submit', async event => {
        event.preventDefault();
        const f = addForm.elements;
        const payload = {
            where: f.where.value.trim(),
            type: f.type.value || 'rumor',
            text: f.text.value.trim(),
            lifetime_days: Number.parseInt(f.lifetime_days.value || '7', 10) || 7,
        };
        if (f.severity.value) payload.severity = f.severity.value;
        if (currentScope.playthrough_id) payload.playthrough = currentScope.playthrough_id;
        if (currentScope.load_key) payload.load_key = currentScope.load_key;

        addSubmit.disabled = true;
        status(addStatus, 'Adding rumor…');
        try {
            const res = await api.json(url.edit('/worldknowledge/rumor'), {
                method: 'POST',
                body: payload,
                purpose: api.EDIT,
                signal,
            });
            f.text.value = '';
            status(addStatus, `Added rumor #${res.id} (${res.where}).`);
            toast('Rumor added.');
            viewMode = 'rumors';
            offset = 0;
            syncViewUI();
            await Promise.all([loadStatus(), loadList()]);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(addStatus, err?.message || 'Could not add rumor.', 'error');
        } finally {
            addSubmit.disabled = false;
        }
    });

    // Grouped Gameplay & Rumor Settings panel wired to /api/v1/edit/config
    const loadSettings = async () => {
        status(settingsStatus, 'Loading World Knowledge gameplay & rumor settings…');
        try {
            const [schemaRes, valuesRes] = await Promise.all([
                api.json(url.edit('/config/_schema'), {signal}),
                api.json(url.edit('/config'), {signal}),
            ]);
            const schemaMap = {};
            const schemaSettings = schemaRes?.entity?.settings;
            if (Array.isArray(schemaSettings)) {
                for (const s of schemaSettings) {
                    if (s && typeof s.key === 'string') {
                        schemaMap[s.key] = s;
                    }
                }
            } else if (schemaRes?.items && typeof schemaRes.items === 'object' && !Array.isArray(schemaRes.items)) {
                Object.assign(schemaMap, schemaRes.items);
            } else if (schemaRes?.schema && typeof schemaRes.schema === 'object') {
                Object.assign(schemaMap, schemaRes.schema);
            }
            const rawValues = Array.isArray(valuesRes.items) ? valuesRes.items : [];
            const valueByKey = new Map(rawValues.map(item => [item.key, item]));

            const wkKeys = rawValues
                .map(item => item.key)
                .filter(k => typeof k === 'string' && k.startsWith('WORLDKNOWLEDGE_'))
                .sort();

            const groups = {
                'Core Switches & Shadow Mode': [],
                'Rumor Lifetimes & Spread': [],
                'Rumor Scoring & Thresholds': [],
                'Scanner, Judge & Limits': [],
            };
            for (const key of wkKeys) {
                if (/SHADOW|INFINIUM|GAMEPLAY$|UPDATES_ENABLED|NPC_LEARNS|NPC_TRACKED|LEGENDARY_LORE/.test(key)) {
                    groups['Core Switches & Shadow Mode'].push(key);
                } else if (/LIFETIME|SPREAD|REACH|RETIRE|MAX_AGE/.test(key)) {
                    groups['Rumor Lifetimes & Spread'].push(key);
                } else if (/SCORE|WEIGHT|POINTS|THRESHOLD|GROUP_DEATHS/.test(key)) {
                    groups['Rumor Scoring & Thresholds'].push(key);
                } else {
                    groups['Scanner, Judge & Limits'].push(key);
                }
            }

            const sections = Object.entries(groups)
                .filter(([, keys]) => keys.length > 0)
                .map(([groupTitle, keys]) => h('fieldset', {class: 'wk-settings-group'},
                    h('legend', {text: groupTitle}),
                    ...keys.map(key => {
                        const item = valueByKey.get(key) || {};
                        const def = schemaMap[key] || {};
                        const type = def.type || item.type || typeof item.value;
                        const options = Array.isArray(def.options)
                            ? def.options
                            : (Array.isArray(def.values) ? def.values : []);
                        const minVal = def.min ?? def.minimum;
                        const maxVal = def.max ?? def.maximum;
                        const description = def.description || item.description || '';
                        const rowStatus = h('span', {class: 'wk-setting-saved synth-muted'});
                        let control;
                        if (type === 'boolean') {
                            control = h('input', {type: 'checkbox', checked: Boolean(item.value)});
                        } else if (options.length > 0) {
                            control = h('select', {}, options.map(opt => h('option', {
                                value: String(opt),
                                selected: String(item.value) === String(opt),
                                text: String(opt),
                            })));
                        } else if (type === 'integer' || type === 'number') {
                            control = h('input', {
                                type: 'number',
                                value: item.value != null ? String(item.value) : '',
                                ...(minVal != null ? {min: String(minVal)} : {}),
                                ...(maxVal != null ? {max: String(maxVal)} : {}),
                            });
                        } else {
                            control = h('input', {type: 'text', value: item.value != null ? String(item.value) : ''});
                        }

                        const saveBtn = h('button', {type: 'button', class: 'btn-sm', text: 'Save'});
                        saveBtn.addEventListener('click', async () => {
                            const val = type === 'boolean'
                                ? control.checked
                                : (type === 'integer' ? Number.parseInt(control.value, 10) : (type === 'number' ? Number(control.value) : control.value));
                            saveBtn.disabled = true;
                            rowStatus.textContent = 'Saving…';
                            try {
                                const ans = await api.json(url.edit('/config/' + encodeURIComponent(key)), {
                                    method: 'PATCH',
                                    body: {value: val, expected_revision: item.revision},
                                    purpose: api.EDIT,
                                    signal,
                                });
                                if (ans.item?.revision) item.revision = ans.item.revision;
                                rowStatus.textContent = 'Saved';
                                toast(`Saved ${key}.`);
                                loadStatus();
                            } catch (err) {
                                if (err?.name === 'AbortError') return;
                                rowStatus.textContent = err?.message || 'Save failed';
                            } finally {
                                saveBtn.disabled = false;
                            }
                        });

                        return h('div', {class: 'wk-setting-row', 'data-setting-key': key},
                            h('div', {class: 'wk-setting-info'},
                                h('strong', {class: 'synth-mono', text: key}),
                                description ? h('small', {class: 'synth-muted', text: description}) : null
                            ),
                            h('div', {class: 'wk-setting-ctrl'}, control, saveBtn, rowStatus)
                        );
                    })
                ));

            settingsBody.replaceChildren(...sections);
            status(settingsStatus, `Loaded ${wkKeys.length} World Knowledge setting(s).`);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(settingsStatus, err?.message || 'Could not load settings.', 'error');
        }
    };

    viewButtons.forEach(btn => {
        btn.addEventListener('click', () => {
            viewMode = btn.dataset.gpView === 'learned' ? 'learned' : 'rumors';
            offset = 0;
            syncViewUI();
            loadList();
        });
    });

    filterForm.addEventListener('submit', event => {
        event.preventDefault();
        offset = 0;
        loadList();
    });
    refreshBtn.addEventListener('click', () => {
        loadStatus();
        loadList();
    });

    syncViewUI();
    loadStatus();
    loadList();
    loadSettings();
});
