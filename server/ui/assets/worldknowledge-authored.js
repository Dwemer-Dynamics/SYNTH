/**
 * World Knowledge Authored Transfer & Legacy Converter (view=authored-admin).
 *
 * Calls /api/v1/edit/worldknowledge-custom-transfer/*:
 * - GET  .../export          Native JSON export download
 * - POST .../import/preview  Dry-run native JSON import with preview_digest + backup
 * - POST .../import/apply    Digest-bound import apply (never overwrites differing saved entries)
 * - POST .../remove/preview  Dry-run remove one / remove all with preview_digest + backup
 * - POST .../remove/apply    Digest-bound removal apply
 * - POST .../legacy/review   Non-mutating Legacy CSV / JSON Converter -> downloadable additions.json + review.json
 */
SynthUi.page('worldknowledge-authored', ctx => {
    'use strict';

    const {root, h, api, status, toast, signal, url} = ctx;
    const MAX_BYTES = 16777216;

    const notice = root.querySelector('[data-authored-notice]');
    const warning = root.querySelector('[data-authored-warning]');
    const exportBtn = root.querySelector('[data-authored-export]');
    const fileInput = root.querySelector('[data-authored-file]');
    const importBtn = root.querySelector('[data-authored-import]');
    const oneInput = root.querySelector('[data-authored-one]');
    const removeOneBtn = root.querySelector('[data-authored-remove-one]');
    const removeAllBtn = root.querySelector('[data-authored-all]');
    const legacyFormat = root.querySelector('[data-legacy-format]');
    const legacyFile = root.querySelector('[data-legacy-file]');
    const legacyPaste = root.querySelector('[data-legacy-paste]');
    const legacyConvertBtn = root.querySelector('[data-legacy-convert]');
    const reviewCard = root.querySelector('[data-authored-review-card]');
    const reviewTitle = root.querySelector('[data-authored-review-title]');
    const reviewHost = root.querySelector('[data-authored-review]');
    const cancelBtn = root.querySelector('[data-authored-cancel]');

    let selectedFile = null;
    let selectedLegacyFile = null;
    let busy = false;
    let uncertain = false;

    const onBeforeUnload = event => {
        if (busy || uncertain) event.preventDefault();
    };
    window.addEventListener('beforeunload', onBeforeUnload);

    const syncButtons = () => {
        exportBtn.disabled = busy;
        importBtn.disabled = busy || uncertain || !selectedFile;
        removeOneBtn.disabled = busy || uncertain;
        removeAllBtn.disabled = busy || uncertain;
        legacyConvertBtn.disabled = busy;
    };

    const setUncertain = msg => {
        uncertain = !!msg;
        warning.hidden = !uncertain;
        warning.textContent = msg || '';
        syncButtons();
    };

    const downloadJson = (filename, rawText) => {
        const blob = new Blob([rawText], {type: 'application/json;charset=utf-8'});
        const href = URL.createObjectURL(blob);
        const a = h('a', {href, download: filename});
        document.body.append(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(href), 1500);
    };

    const statBox = (label, value, mono = false) => h('div', {class: 'wk-stat-box'},
        h('small', {text: label}),
        h('strong', {class: mono ? 'synth-mono' : '', text: String(value ?? '—')})
    );

    const openReview = (title, nodes) => {
        reviewCard.hidden = false;
        reviewTitle.textContent = title;
        reviewHost.replaceChildren(...nodes);
        reviewCard.scrollIntoView({behavior: 'smooth', block: 'nearest'});
    };

    // 1. Native JSON Export
    exportBtn.addEventListener('click', async () => {
        if (busy) return;
        busy = true;
        syncButtons();
        status(notice, 'Exporting native JSON authored entries…');
        try {
            const res = await api.json(url.edit('/worldknowledge-custom-transfer/export'), {signal});
            const doc = String(res.document || '');
            const rowCount = Number(res.rows || 0);
            const dlBtn = h('button', {type: 'button', class: 'btn-primary', 'data-authored-download-export': '', text: `Download Export (${rowCount} rows)`});
            dlBtn.addEventListener('click', () => downloadJson('worldknowledge-custom-export.json', doc));
            downloadJson('worldknowledge-custom-export.json', doc);
            openReview('Native JSON Export Ready', [
                h('div', {class: 'wk-stat-grid'},
                    statBox('Exported Authored Rows', rowCount.toLocaleString()),
                    statBox('Payload Size', `${doc.length.toLocaleString()} bytes`)
                ),
                h('div', {class: 'wk-btn-row'}, dlBtn),
            ]);
            status(notice, `Exported ${rowCount.toLocaleString()} authored World Knowledge row(s).`);
            toast(`Exported ${rowCount} authored entries.`);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(notice, err?.message || 'Could not export authored entries.', 'error');
        } finally {
            busy = false;
            syncButtons();
        }
    });

    // 2. Native JSON Import Preview + Apply
    fileInput.addEventListener('change', () => {
        selectedFile = fileInput.files?.[0] || null;
        syncButtons();
    });

    importBtn.addEventListener('click', async () => {
        if (busy || uncertain || !selectedFile) return;
        if (selectedFile.size > MAX_BYTES) {
            status(notice, 'Native JSON files must be at most 16 MiB.', 'error');
            return;
        }
        busy = true;
        syncButtons();
        status(notice, 'Reviewing native JSON import…');
        try {
            const raw = await selectedFile.text();
            const preview = await api.json(url.edit('/worldknowledge-custom-transfer/import/preview'), {
                method: 'POST',
                body: {document: raw},
                purpose: api.EDIT,
                signal,
            });
            const items = Array.isArray(preview.items) ? preview.items : [];
            const backupBtn = h('button', {type: 'button', text: 'Download Current Backup JSON'});
            backupBtn.addEventListener('click', () => downloadJson('worldknowledge-pre-import-backup.json', String(preview.backup || '{}')));

            const ack = h('input', {type: 'checkbox', 'data-import-ack': ''});
            const applyBtn = h('button', {type: 'submit', class: 'btn-save', disabled: true, text: `Apply Import (+${preview.inserted || 0} new)`});
            ack.addEventListener('change', () => { applyBtn.disabled = !ack.checked || busy || uncertain; });

            const form = h('form', {},
                h('label', {class: 'wk-check'}, ack, 'I reviewed the import plan and preview digest, and want to import these native entries.'),
                h('div', {class: 'wk-btn-row'}, backupBtn, applyBtn)
            );
            form.addEventListener('submit', async ev => {
                ev.preventDefault();
                if (busy || uncertain || !ack.checked) return;
                busy = true;
                applyBtn.disabled = true;
                syncButtons();
                status(notice, 'Applying native JSON import…');
                try {
                    const applied = await api.json(url.edit('/worldknowledge-custom-transfer/import/apply'), {
                        method: 'POST',
                        body: {document: preview.document, preview_digest: preview.preview_digest},
                        purpose: api.EDIT,
                        signal,
                    });
                    openReview('Native Import Applied', [
                        h('div', {class: 'wk-stat-grid'},
                            statBox('Inserted', Number(applied.inserted || 0).toLocaleString()),
                            statBox('Unchanged', Number(applied.unchanged || 0).toLocaleString())
                        ),
                        h('p', {class: 'synth-muted', text: 'All reviewed native entries were imported cleanly.'}),
                    ]);
                    status(notice, `Imported ${applied.inserted || 0} new entry/entries (${applied.unchanged || 0} unchanged).`);
                    toast('Native JSON import complete.');
                } catch (err) {
                    if (err?.name === 'AbortError') return;
                    if (err?.unknown) setUncertain('Import outcome uncertain. Reload this page and check your saved articles before retrying.');
                    status(notice, err?.message || 'Native import failed.', 'error');
                } finally {
                    busy = false;
                    syncButtons();
                }
            });

            openReview('Native JSON Import Preview', [
                h('div', {class: 'wk-stat-grid'},
                    statBox('New Rows to Insert', Number(preview.inserted || 0).toLocaleString()),
                    statBox('Already Identical', Number(preview.unchanged || 0).toLocaleString()),
                    statBox('Catalog Version', preview.catalog_version || '—', true)
                ),
                h('p', {class: 'wk-digest synth-mono', text: 'Preview Digest: ' + preview.preview_digest}),
                items.length ? h('ol', {class: 'wk-review-list'}, items.slice(0, 100).map(item =>
                    h('li', {}, h('span', {class: 'synth-mono', text: item.topic}), ` — ${item.action} (${item.kind}, ${item.source})`)
                )) : h('p', {class: 'synth-muted', text: 'The native JSON file contains 0 rows.'}),
                form,
            ]);
            status(notice, 'Import preview ready. Confirm digest to apply.');
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(notice, err?.message || 'Import review failed.', 'error');
        } finally {
            busy = false;
            syncButtons();
        }
    });

    // 3. Remove One / Remove All Preview + Apply (with backup)
    const previewRemove = async operation => {
        if (busy || uncertain) return;
        const body = {operation};
        if (operation === 'one') {
            const topic = oneInput.value.trim().toLowerCase();
            if (!topic) {
                status(notice, 'Enter a topic slug to preview removal.', 'error');
                oneInput.focus();
                return;
            }
            body.topic = topic;
        }
        busy = true;
        syncButtons();
        status(notice, operation === 'all' ? 'Preparing remove-all preview & backup…' : `Preparing removal preview for ${body.topic}…`);
        try {
            const preview = await api.json(url.edit('/worldknowledge-custom-transfer/remove/preview'), {
                method: 'POST',
                body,
                purpose: api.EDIT,
                signal,
            });
            const topics = Array.isArray(preview.topics) ? preview.topics : [];
            const backupBtn = h('button', {type: 'button', text: 'Download Native Backup JSON'});
            backupBtn.addEventListener('click', () => downloadJson(
                operation === 'all' ? 'worldknowledge-remove-all-backup.json' : `worldknowledge-backup-${body.topic}.json`,
                String(preview.backup || '{}')
            ));

            const ack = h('input', {type: 'checkbox', 'data-remove-ack': ''});
            const applyBtn = h('button', {
                type: 'submit',
                class: 'danger',
                disabled: true,
                text: `Confirm Remove (${Number(preview.removed || 0)} rows)`,
            });
            ack.disabled = Number(preview.removed || 0) === 0;
            ack.addEventListener('change', () => { applyBtn.disabled = !ack.checked || busy || uncertain; });

            const form = h('form', {},
                h('label', {class: 'wk-check'}, ack, 'I downloaded a backup if needed and want to permanently remove these authored entries.'),
                h('div', {class: 'wk-btn-row'}, backupBtn, applyBtn)
            );
            form.addEventListener('submit', async ev => {
                ev.preventDefault();
                if (busy || uncertain || !ack.checked) return;
                busy = true;
                applyBtn.disabled = true;
                syncButtons();
                status(notice, 'Applying reviewed removal…');
                try {
                    const res = await api.json(url.edit('/worldknowledge-custom-transfer/remove/apply'), {
                        method: 'POST',
                        body: {...body, preview_digest: preview.preview_digest},
                        purpose: api.EDIT,
                        signal,
                    });
                    openReview('Removal Complete', [
                        h('p', {text: `Removed ${Number(res.removed || 0).toLocaleString()} authored entry/entries. Stock articles were untouched.`}),
                        h('div', {class: 'wk-btn-row'}, backupBtn),
                    ]);
                    status(notice, `Removed ${res.removed || 0} authored entry/entries.`);
                    toast(`Removed ${res.removed || 0} authored entry/entries.`);
                } catch (err) {
                    if (err?.name === 'AbortError') return;
                    if (err?.unknown) setUncertain('Removal outcome uncertain. Reload the page to check remaining authored entries.');
                    status(notice, err?.message || 'Removal failed.', 'error');
                } finally {
                    busy = false;
                    syncButtons();
                }
            });

            openReview(operation === 'all' ? 'Preview Remove All Authored Entries' : `Preview Remove: ${body.topic}`, [
                h('div', {class: 'wk-stat-grid'},
                    statBox('Entries to Remove', Number(preview.removed || 0).toLocaleString())
                ),
                h('p', {class: 'wk-digest synth-mono', text: 'Preview Digest: ' + preview.preview_digest}),
                topics.length ? h('ol', {class: 'wk-review-list'}, topics.slice(0, 100).map(t => h('li', {class: 'synth-mono', text: t})))
                    : h('p', {class: 'synth-muted', text: 'There are no authored entries to remove.'}),
                form,
            ]);
            status(notice, 'Removal preview ready. Download backup and confirm digest to apply.');
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(notice, err?.message || 'Could not preview removal.', 'error');
        } finally {
            busy = false;
            syncButtons();
        }
    };

    removeOneBtn.addEventListener('click', () => previewRemove('one'));
    removeAllBtn.addEventListener('click', () => previewRemove('all'));

    // 4. Non-mutating Older CSV / JSON Converter
    legacyFile.addEventListener('change', () => {
        selectedLegacyFile = legacyFile.files?.[0] || null;
        if (selectedLegacyFile && selectedLegacyFile.size > 67108864) {
            selectedLegacyFile = null;
            status(notice, 'Choose a file no larger than 64 MiB.', 'error');
            return;
        }
        if (selectedLegacyFile && selectedLegacyFile.name.toLowerCase().endsWith('.json')) {
            legacyFormat.value = 'json';
        } else if (selectedLegacyFile && selectedLegacyFile.name.toLowerCase().endsWith('.csv')) {
            legacyFormat.value = 'csv';
        }
    });

    legacyConvertBtn.addEventListener('click', async () => {
        if (busy) return;
        let docText = legacyPaste.value.trim();
        if (selectedLegacyFile) {
            docText = await selectedLegacyFile.text();
        }
        if (!docText) {
            status(notice, 'Choose a CSV or JSON file or paste text to convert first.', 'error');
            return;
        }
        const fmt = legacyFormat.value === 'json' ? 'json' : 'csv';
        busy = true;
        syncButtons();
        status(notice, `Converting ${fmt.toUpperCase()} file for review…`);
        try {
            const res = await api.json(url.edit('/worldknowledge-custom-transfer/legacy/review'), {
                method: 'POST',
                body: {format: fmt, document: docText},
                purpose: api.EDIT,
                signal,
            });
            const s = res.summary || {};
            const dlAdditions = h('button', {
                type: 'button',
                class: 'btn-primary',
                'data-legacy-download-additions': '',
                text: `Download Native Additions JSON (${Number(s.additions || 0)})`,
            });
            dlAdditions.addEventListener('click', () => downloadJson('worldknowledge-converted-additions.json', String(res.document || '{}')));

            const dlReview = h('button', {
                type: 'button',
                'data-legacy-download-review': '',
                text: `Download Manual Review JSON (${Number(s.review || 0)})`,
            });
            dlReview.addEventListener('click', () => downloadJson('worldknowledge-conversion-human-review.json', String(res.review_document || '{}')));

            let reviewItems = [];
            try {
                const parsedReview = JSON.parse(String(res.review_document || '{"rows":[]}'));
                if (Array.isArray(parsedReview?.rows)) reviewItems = parsedReview.rows;
            } catch {
                reviewItems = [];
            }

            openReview('Review Conversion (No Database Changes Made)', [
                h('div', {class: 'wk-stat-grid'},
                    statBox('Catalog Baseline', res.catalog_version || '—', true),
                    statBox('Ready Native Additions', Number(s.additions || 0).toLocaleString()),
                    statBox('Unchanged (Matches Stock)', Number(s.unchanged || 0).toLocaleString()),
                    statBox('Needs Manual Review', Number(s.review || 0).toLocaleString()),
                    statBox('Within Native Import Limits', res.native_import_within_limits ? 'Yes' : 'Exceeds Limit')
                ),
                h('div', {class: 'wk-btn-row'}, dlAdditions, dlReview),
                reviewItems.length ? h('div', {},
                    h('h3', {text: `Manual Review Items (${reviewItems.length})`}),
                    h('ol', {class: 'wk-review-list'}, reviewItems.slice(0, 100).map(item =>
                        h('li', {}, h('span', {class: 'synth-mono', text: item.topic || '(unknown)'}), ' — ', (item.reasons || []).join(', '))
                    ))
                ) : h('p', {class: 'synth-muted', text: 'All converted entries are clean and ready for native JSON import.'}),
            ]);
            status(notice, `Conversion complete: ${s.additions || 0} additions, ${s.review || 0} for manual review. No database rows were modified.`);
            toast('Conversion ready for download.');
        } catch (err) {
            if (err?.name === 'AbortError') return;
            status(notice, err?.message || 'Conversion failed.', 'error');
        } finally {
            busy = false;
            syncButtons();
        }
    });

    cancelBtn.addEventListener('click', () => {
        reviewCard.hidden = true;
        reviewHost.replaceChildren();
    });

    syncButtons();
    return () => window.removeEventListener('beforeunload', onBeforeUnload);
});
