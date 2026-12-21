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

    const fmtCount = value => (Number.isFinite(Number(value ?? 0)) ? Number(value ?? 0).toLocaleString('en-US') : String(value ?? '0'));
    const statBox = (label, value, mono = false, title = '') => h('div', {class: 'wk-stat-box'},
        h('small', {text: label}),
        h('strong', {class: mono ? 'synth-mono' : '', title, text: String(value ?? '—')})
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
                statBox('Stored Stock Articles', fmtCount(data.stored_articles)),
                statBox('Package Row Count', fmtCount(data.package_row_count)),
                statBox('K3 Subject Bindings', fmtCount(data.subject_bindings)),
                statBox('K3 Reader-Tag Topics', fmtCount(data.reader_tag_topics)),
                statBox('Authored Overlays / Custom', `${fmtCount(additions)} additions · ${fmtCount(standalone)} standalone`),
                statBox('Last Imported', data.imported_at ? (SynthUi.formatLocalTime(data.imported_at) || data.imported_at) : 'Never', false, String(data.imported_at || ''))
            ),
            h('p', {class: 'wk-digest synth-mono', text: `Articles SHA-256: ${data.articles_sha256 || '—'}`}),
            h('p', {class: 'wk-digest synth-mono', text: `Manifest SHA-256: ${data.manifest_sha256 || '—'}`}),
        ];

        if (supplements.length) {
            nodes.push(
                h('h3', {text: 'Installed Supplements'}),
                h('div', {class: 'wk-stat-grid'}, supplements.map(([name, info]) =>
                    statBox(`Supplement: ${name}`, `${info?.catalog_version || 'bundled'} · ${fmtCount(info?.row_count)} rows`, true)
                ))
            );
        }

        if (categories.length) {
            nodes.push(
                h('h3', {text: `Supplied Categories (${fmtCount(categories.length)})`}),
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
                statBox('Bundled Rows', fmtCount(pkg.row_count)),
                statBox('Sync State', preview.in_sync ? 'Already In Sync' : (blocked ? 'Blocked by Collisions' : 'Update Available')),
                statBox('To Insert', fmtCount(plan.inserted)),
                statBox('To Update', fmtCount(plan.updated)),
                statBox('Unchanged', fmtCount(plan.unchanged)),
                statBox('Kept Absent', fmtCount(plan.kept_absent))
            ),
            h('p', {class: 'wk-digest synth-mono', text: `Preview Digest: ${preview.preview_digest}`}),
        ];

        if (suppEntries.length) {
            nodes.push(
                h('h3', {text: 'Supplement Sync Plans'}),
                h('div', {class: 'wk-stat-grid'}, suppEntries.map(([name, sp]) =>
                    statBox(
                        `Supplement: ${name}`,
                        `+${fmtCount(sp.inserted)} ins, ${fmtCount(sp.updated)} upd · subjects: +${fmtCount(sp.subjects?.inserted)}/${fmtCount(sp.subjects?.updated)} · reader tags: +${fmtCount(sp.reader_tags?.inserted)}/${fmtCount(sp.reader_tags?.updated)}`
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
                range.textContent = `${fmtCount(offset + 1)}–${fmtCount(Math.min(offset + 50, collisions.length))} of ${fmtCount(collisions.length)}`;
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
            status(notice, `Loaded catalog status (${fmtCount(res.stored_articles)} stock articles, ${fmtCount(res.subject_bindings)} K3 subject bindings).`);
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
            status(notice, 'The catalog checked out. Nothing has changed yet.');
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
