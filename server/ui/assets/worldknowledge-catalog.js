/**
 * World Knowledge Stock Catalog Admin (view=catalog-admin).
 *
 * Calls:
 * - GET  /api/v1/edit/worldknowledge-catalog/status
 * - POST /api/v1/edit/worldknowledge-catalog/sync/preview  (X-Synth-Request: edit-api, body {})
 * - POST /api/v1/edit/worldknowledge-catalog/sync/apply    (X-Synth-Request: edit-api, body {preview_digest})
 *
 * Displays primary Fallout 4 1,014-row catalog metadata, K3 subjects supplement counts (423 subjects,
 * 154 reader-tag topics), category breakdown, preview diff, collision refusal messages,
 * preview-digest confirmation, and uncertain-write guard.
 */
SynthUi.page('worldknowledge-catalog', ctx => {
    'use strict';

    const {root, h, api, status, toast, signal, url} = ctx;
    const notice = root.querySelector('[data-catalog-notice]');
    const warning = root.querySelector('[data-catalog-uncertain]');
    const statusHost = root.querySelector('[data-catalog-status]');
    const previewCard = root.querySelector('[data-catalog-preview-card]');
    const previewHost = root.querySelector('[data-catalog-preview]');
    const refreshBtn = root.querySelector('[data-catalog-refresh]');
    const reviewBtn = root.querySelector('[data-catalog-review]');

    let currentStatus = null;
    let activePreview = null;
    let reading = false;
    let writing = false;
    let uncertain = false;

    const onBeforeUnload = event => {
        if (writing || uncertain) event.preventDefault();
    };
    window.addEventListener('beforeunload', onBeforeUnload);

    const syncControls = () => {
        refreshBtn.disabled = reading || writing;
        reviewBtn.disabled = reading || writing || uncertain || !currentStatus;
    };

    const setUncertain = msg => {
        uncertain = !!msg;
        warning.hidden = !uncertain;
        warning.textContent = msg || '';
        syncControls();
    };

    const statBox = (label, value, mono = false) => h('div', {class: 'wk-stat-box'},
        h('small', {text: label}),
        h('strong', {class: mono ? 'synth-mono' : '', text: String(value ?? '—')})
    );

    const renderStatus = data => {
        const customRows = data.custom_rows || {};
        const additions = Number(customRows.addition || 0);
        const standalone = Number(customRows.custom_only || 0);
        const categories = Array.isArray(data.categories) ? data.categories : [];
        const supplements = data.supplements && typeof data.supplements === 'object' ? Object.entries(data.supplements) : [];

        const nodes = [
            h('div', {class: 'wk-stat-grid'},
                statBox('Catalog Status', data.status || 'unknown'),
                statBox('Catalog ID', data.catalog_id || 'fallout-4'),
                statBox('Catalog Version', data.catalog_version || 'Not imported', true),
                statBox('Stored Stock Articles', Number(data.stored_articles || 0).toLocaleString()),
                statBox('Package Row Count', Number(data.package_row_count || 0).toLocaleString()),
                statBox('K3 Subject Bindings', Number(data.subject_bindings || 0).toLocaleString()),
                statBox('K3 Reader-Tag Topics', Number(data.reader_tag_topics || 0).toLocaleString()),
                statBox('Authored Overlays / Custom', `${additions.toLocaleString()} additions · ${standalone.toLocaleString()} standalone`),
                statBox('Last Imported (UTC)', data.imported_at || 'Never', true)
            ),
            h('p', {class: 'wk-digest synth-mono', text: `Articles SHA-256: ${data.articles_sha256 || '—'}`}),
            h('p', {class: 'wk-digest synth-mono', text: `Manifest SHA-256: ${data.manifest_sha256 || '—'}`}),
        ];

        if (supplements.length) {
            nodes.push(
                h('h3', {text: 'Installed Supplements'}),
                h('div', {class: 'wk-stat-grid'}, supplements.map(([name, info]) =>
                    statBox(`Supplement: ${name}`, `${info?.catalog_version || 'bundled'} · ${Number(info?.row_count || 0).toLocaleString()} rows`, true)
                ))
            );
        }

        if (categories.length) {
            nodes.push(
                h('h3', {text: `Supplied Categories (${categories.length})`}),
                h('div', {class: 'wk-pill-list'}, categories.map(cat =>
                    h('a', {
                        class: 'synth-pill',
                        href: url.ui('/configuration', {tab: 'worldknowledge', category: cat}),
                        text: cat,
                    })
                ))
            );
        }

        statusHost.replaceChildren(...nodes);
    };

    const renderPreview = preview => {
        activePreview = preview;
        previewCard.hidden = false;
        const pkg = preview.package || {};
        const plan = preview.plan || {};
        const collisions = Array.isArray(plan.collisions) ? plan.collisions : [];
        const suppEntries = preview.supplement_plans && typeof preview.supplement_plans === 'object'
            ? Object.entries(preview.supplement_plans) : [];
        const suppBlocked = suppEntries.some(([, sp]) =>
            (sp?.collisions?.length || 0) > 0
            || (sp?.owned_elsewhere?.length || 0) > 0
            || (sp?.subject_unknown_topics?.length || 0) > 0
        );
        const blocked = !plan.would_import || collisions.length > 0 || suppBlocked;

        const nodes = [
            h('div', {class: 'wk-stat-grid'},
                statBox('Bundled Version', pkg.catalog_version || '—', true),
                statBox('Bundled Rows', Number(pkg.row_count || 0).toLocaleString()),
                statBox('Sync State', preview.in_sync ? 'Already In Sync' : (blocked ? 'Blocked by Collisions' : 'Update Available')),
                statBox('To Insert', Number(plan.inserted || 0).toLocaleString()),
                statBox('To Update', Number(plan.updated || 0).toLocaleString()),
                statBox('Unchanged', Number(plan.unchanged || 0).toLocaleString()),
                statBox('Kept Absent', Number(plan.kept_absent || 0).toLocaleString())
            ),
            h('p', {class: 'wk-digest synth-mono', text: `Preview Digest: ${preview.preview_digest}`}),
        ];

        if (suppEntries.length) {
            nodes.push(
                h('h3', {text: 'Supplement Sync Plans'}),
                h('div', {class: 'wk-stat-grid'}, suppEntries.map(([name, sp]) =>
                    statBox(
                        `Supplement: ${name}`,
                        `+${sp.inserted || 0} ins, ${sp.updated || 0} upd · subjects: +${sp.subjects?.inserted || 0}/${sp.subjects?.updated || 0} · reader tags: +${sp.reader_tags?.inserted || 0}/${sp.reader_tags?.updated || 0}`
                    )
                ))
            );
        }

        if (collisions.length > 0) {
            let offset = 0;
            const list = h('ol', {class: 'wk-review-list'});
            const range = h('span', {class: 'synth-muted'});
            const prevBtn = h('button', {type: 'button', class: 'btn-sm', text: 'Previous'});
            const nextBtn = h('button', {type: 'button', class: 'btn-sm', text: 'Next'});
            const renderPage = () => {
                list.start = offset + 1;
                const slice = collisions.slice(offset, offset + 50);
                list.replaceChildren(...slice.map(topic => h('li', {},
                    h('span', {class: 'synth-mono', text: topic}),
                    ' — ',
                    h('a', {href: url.ui('/configuration', {tab: 'worldknowledge', topic}), text: 'Open conflicting custom entry'})
                )));
                range.textContent = `${offset + 1}–${Math.min(offset + 50, collisions.length)} of ${collisions.length}`;
                prevBtn.disabled = offset === 0;
                nextBtn.disabled = offset + 50 >= collisions.length;
            };
            prevBtn.addEventListener('click', () => { offset = Math.max(0, offset - 50); renderPage(); });
            nextBtn.addEventListener('click', () => { offset += 50; renderPage(); });
            renderPage();

            nodes.push(
                h('div', {class: 'synth-callout is-error', role: 'alert'},
                    h('strong', {text: `Sync refused: ${collisions.length} standalone custom topic(s) collide with the packaged stock catalog.`}),
                    ' Rename or remove the conflicting custom entries first; no stock articles were changed.'
                ),
                list,
                h('div', {class: 'wk-btn-row'}, prevBtn, range, nextBtn)
            );
        }

        if (preview.in_sync) {
            nodes.push(h('p', {class: 'synth-muted', text: 'Stored articles, supplements, and SHA-256 digests already match the packaged Fallout 4 catalog.'}));
        }

        const confirmBox = h('input', {type: 'checkbox', 'data-catalog-confirm': ''});
        const applyBtn = h('button', {
            type: 'submit',
            class: 'btn-save',
            'data-catalog-apply': '',
            disabled: true,
            text: preview.in_sync ? 'Already In Sync' : 'Apply Reviewed Stock Sync',
        });
        confirmBox.disabled = blocked || preview.in_sync || uncertain;
        confirmBox.addEventListener('change', () => {
            applyBtn.disabled = !confirmBox.checked || blocked || preview.in_sync || writing || uncertain;
        });

        const form = h('form', {'data-catalog-apply-form': ''},
            h('label', {class: 'wk-check'},
                confirmBox,
                'I reviewed this catalog sync plan and preview digest, and want to sync while keeping all Custom and Manual entries.'
            ),
            h('div', {class: 'wk-btn-row'}, applyBtn)
        );

        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (writing || uncertain || blocked || preview.in_sync || !confirmBox.checked) return;
            writing = true;
            confirmBox.disabled = true;
            applyBtn.disabled = true;
            syncControls();
            status(notice, 'Applying reviewed stock catalog sync…');
            try {
                const res = await api.json(url.edit('/worldknowledge-catalog/sync/apply'), {
                    method: 'POST',
                    body: {preview_digest: preview.preview_digest},
                    purpose: api.EDIT,
                    signal,
                });
                activePreview = null;
                currentStatus = res.status || currentStatus;
                if (currentStatus) renderStatus(currentStatus);
                previewHost.replaceChildren(h('p', {class: 'synth-status', role: 'status', text: 'Stock catalog sync completed cleanly. All Custom and Manual entries were preserved.'}));
                status(notice, `Synced catalog ${pkg.catalog_version || ''}.`);
                toast('Stock catalog synced.');
            } catch (err) {
                if (err?.name === 'AbortError') return;
                activePreview = null;
                if (err?.unknown) {
                    setUncertain('Catalog sync outcome is uncertain. Refresh status and reload this page before retrying.');
                }
                status(notice, err?.message || 'Catalog sync failed. Review the catalog again before retrying.', 'error');
            } finally {
                writing = false;
                syncControls();
            }
        });

        nodes.push(form);
        previewHost.replaceChildren(...nodes);
    };

    const loadStatus = async () => {
        reading = true;
        syncControls();
        status(notice, 'Loading stock catalog status…');
        try {
            const res = await api.json(url.edit('/worldknowledge-catalog/status'), {signal});
            currentStatus = res;
            renderStatus(res);
            status(notice, `Loaded catalog status (${Number(res.stored_articles || 0).toLocaleString()} stock articles, ${Number(res.subject_bindings || 0).toLocaleString()} K3 subject bindings).`);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(notice, err?.message || 'Could not read stock catalog status.', 'error');
        } finally {
            reading = false;
            syncControls();
        }
    };

    const runPreview = async () => {
        if (reading || writing || uncertain) return;
        reading = true;
        syncControls();
        status(notice, 'Reviewing packaged Fallout 4 catalog and supplements…');
        try {
            const res = await api.json(url.edit('/worldknowledge-catalog/sync/preview'), {
                method: 'POST',
                body: {},
                purpose: api.EDIT,
                signal,
            });
            renderPreview(res);
            status(notice, res.in_sync ? 'Packaged catalog is already in sync.' : 'Sync preview ready. Review digest and confirm to apply.');
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(notice, err?.message || 'Could not preview packaged catalog.', 'error');
        } finally {
            reading = false;
            syncControls();
        }
    };

    refreshBtn.addEventListener('click', loadStatus);
    reviewBtn.addEventListener('click', runPreview);
    loadStatus();

    return () => window.removeEventListener('beforeunload', onBeforeUnload);
});
