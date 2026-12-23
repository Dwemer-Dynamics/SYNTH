/**
 * Database (templates/control-database.twig): the backups from GET /api/v1/edit/database, and the page's actions on the
 * POST routes of api/v1/editing/database.php, each with the session token (data-csrf) and X-Synth-Request: edit-api.
 * The safety backups a restore made (kind pre-restore) fill Previous Databases Kept After A Restore; the rest fill the list.
 * Download asks for a single-use token, then navigates to it. Delete, restore and reset open one dialog that shows what
 * will happen and enables Confirm only when the typed word matches; restore and reset send only their preview token.
 */
SynthUi.page('database', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
    const csrf = root.dataset.csrf || '';
    const line = root.querySelector('[data-status]');
    const notReady = root.querySelector('[data-not-ready]');
    const live = root.querySelector('[data-live]');
    const create = root.querySelector('[data-create]');
    const createButton = root.querySelector('[data-create-button]');
    const upload = root.querySelector('[data-upload]');
    const uploadButton = root.querySelector('[data-upload-button]');
    const report = root.querySelector('[data-report]');
    const dialog = root.querySelector('[data-dialog]');
    const confirmInput = dialog.querySelector('[data-confirm]');
    const okButton = dialog.querySelector('[data-dialog-ok]');
    const dialogStatus = dialog.querySelector('[data-dialog-status]');
    let busy = false;
    let pending = null;

    const size = bytes => (bytes >= 1073741824 ? (bytes / 1073741824).toFixed(2) + ' GB' : bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB'
        : bytes >= 1024 ? (bytes / 1024).toFixed(1) + ' KB' : bytes + ' B');
    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        const text = String(value).trim();
        if (!text) return '';
        const iso = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/.exec(text);
        const date = iso ? new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00') : `${iso[1]}T${iso[2]}Z`) : new Date(text);
        if (Number.isNaN(date.getTime())) return text;
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);
    const when = iso => (typeof iso === 'string' && iso.trim() ? formatLocalTime(iso) : '');
    const number = value => Number(value || 0).toLocaleString();
    const post = (path, body = {}) => api.json(url.edit('/database' + path), {method: 'POST', purpose: api.EDIT, body: {...body, csrf_token: csrf}, signal});
    const kindLabel = {'manual': 'Manual', 'pre-restore': 'Before restore', 'pre-reset': 'Before reset', 'pre-delete': 'Before save delete', 'uploaded': 'Uploaded', 'scheduled': 'Scheduled'};
    const sessionText = sessions => sessions.map(s => s.playthrough_id + ' (' + s.runtime_variant + ', last seen ' + when(s.last_seen) + ')').join('; ');

    const showLive = (sessions, minutes) => {
        live.hidden = !sessions.length;
        live.textContent = sessions.length ? 'A game session is in progress: ' + sessionText(sessions) + '. Restore and reset wait until '
            + 'the game is closed or has been quiet for ' + minutes + ' minutes.' : '';
    };

    const protectButton = backup => h('button', {type: 'button', 'data-protect': backup.id, 'aria-pressed': backup.protected ? 'true' : 'false',
        text: backup.protected ? 'Unprotect' : 'Protect'});
    const deleteButton = backup => h('button', {type: 'button', class: 'btn-danger', 'data-delete': backup.id, text: 'Delete…',
        ...(backup.protected ? {disabled: '', title: 'Unprotect this backup before deleting it.'} : {})});
    const row = backup => {
        if (!backup.readable) {
            return h('tr', {}, h('td', {class: 'synth-mono', text: backup.id}), h('td', {colspan: '3', text: 'The manifest of this backup cannot be read.'}),
                h('td', {class: 'db-actions'}, protectButton(backup), deleteButton(backup)));
        }
        const counts = Object.entries(backup.row_counts || {}).map(([table, count]) => table.replace(/^core_/, '') + ' ' + number(count)).join(', ');
        return h('tr', {},
            h('td', {class: 'control-nowrap'}, h('time', {class: 'control-time', datetime: backup.created_at || '', title: backup.created_at || '', text: when(backup.created_at)})),
            h('td', {}, h('span', {class: 'synth-pill db-kind', text: kindLabel[backup.kind] || backup.kind}),
                backup.protected ? h('span', {class: 'synth-pill db-kind db-protected', text: 'Protected'}) : '', backup.label ? h('div', {text: backup.label}) : ''),
            h('td', {class: 'control-nowrap', text: size(Number(backup.bytes) || 0)}),
            h('td', {class: 'db-counts'}, counts || '', backup.request_logs_included ? '' : h('div', {text: 'No request logs'}),
                h('details', {class: 'db-advanced'}, h('summary', {text: 'Backup ID'}), h('span', {class: 'synth-mono', text: backup.id}),
                    backup.schema_version ? h('div', {class: 'synth-mono', text: 'Schema ' + String(backup.schema_version).replace(/^Version/, '')}) : '')),
            h('td', {class: 'db-actions'},
                h('button', {type: 'button', 'data-restore': backup.id, text: 'Restore…'}),
                h('button', {type: 'button', 'data-download': backup.id, text: 'Download'}),
                protectButton(backup), deleteButton(backup)));
    };

    // keepStatus leaves the message of an action that just failed on the page.
    const load = async (keepStatus = false) => {
        try {
            const data = await api.json(url.edit('/database'), {signal});
            const reasons = {
                missing: 'The backup folder ' + data.directory + ' does not exist. Create it and let the web server write to it.',
                not_writable: 'The web server cannot write to the backup folder ' + data.directory + '.',
                not_absolute: 'The backup folder setting (SYNTH_DB_BACKUP_DIR) must be an absolute path.',
                tools_missing: 'Missing PostgreSQL programs: ' + (data.missing_tools || []).join(', ') + '.',
                database_mismatch: 'The server is connected to a different database than its settings name, so this page will not act on it.',
            };
            notReady.hidden = Boolean(data.ready);
            notReady.textContent = data.ready ? '' : (reasons[data.reason] || 'Backups are not available on this server.');
            createButton.disabled = !data.ready || busy;
            const facts = root.querySelector('[data-facts]');
            facts.replaceChildren('Folder: ', h('code', {text: data.directory}), ' Scheduled backups keep the newest ' + (data.keep_scheduled ?? 7)
                + '; safety backups the newest ' + data.keep_safety + ' of each kind; manual, uploaded and protected backups are never pruned.');
            const schema = root.querySelector('[data-schema]');
            schema.hidden = !data.schema_version;
            root.querySelector('[data-schema-text]').textContent = 'Database ' + data.database + ', schema ' + String(data.schema_version || '').replace(/^Version/, '')
                + (data.newest_migration && data.newest_migration !== data.schema_version ? ' (this server ships ' + String(data.newest_migration).replace(/^Version/, '') + ')' : '');
            uploadButton.disabled = !data.ready || busy || !upload.elements.file.files.length;
            showLive(data.live_sessions || [], data.live_session_minutes);
            const every = Array.isArray(data.backups) ? data.backups : [];
            const kept = every.filter(backup => backup.id.includes('-pre-restore-'));
            const backups = every.filter(backup => !kept.includes(backup));
            root.querySelector('[data-kept-rows]').replaceChildren(...kept.map(row));
            root.querySelector('[data-kept-list]').hidden = kept.length === 0;
            root.querySelector('[data-kept-empty]').hidden = kept.length !== 0;
            root.querySelector('[data-kept-note]').textContent = 'Each is a backup of the whole database as it was just before a restore. The newest '
                + data.keep_safety + ' are kept; protect one to keep it until you delete it.';
            root.querySelector('[data-rows]').replaceChildren(...backups.map(row));
            root.querySelector('[data-region]').hidden = backups.length === 0;
            if (!keepStatus) status(line, backups.length ? '' : data.ready ? 'No backups yet. Press Back Up Now to make the first one.' : '');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The backups could not be read.', 'error');
        }
    };

    // Runs one action with the page's buttons held, and reports the server's message on failure.
    const run = async (text, work) => {
        if (busy) return;
        busy = true;
        createButton.disabled = true;
        status(line, text);
        try {
            await work();
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(line, error.message || 'The request failed.', 'error');
            busy = false;
            await load(true);
            return;
        }
        busy = false;
        await load();
    };

    create.addEventListener('submit', event => {
        event.preventDefault();
        const form = new FormData(create);
        run('Making a backup… This can take a few minutes.', async () => {
            const answer = await post('/backups', {label: String(form.get('label') || ''), include_request_logs: form.get('include_request_logs') !== null});
            create.elements.label.value = '';
            toast('Backup made: ' + answer.backup.id);
        });
    });
    root.querySelector('[data-refresh]').addEventListener('click', () => load());
    // Upload: the .dump file a Download made, sent as the raw body with the session token; the server verifies it.
    upload.elements.file.addEventListener('change', () => { uploadButton.disabled = busy || !upload.elements.file.files.length; });
    upload.addEventListener('submit', event => {
        event.preventDefault();
        const file = upload.elements.file.files[0];
        if (!file) return;
        run('Uploading ' + file.name + '… Large backups take a while.', async () => {
            const response = await fetch(url.edit('/database/uploads'), {method: 'POST', signal, cache: 'no-store', credentials: 'same-origin', body: file,
                headers: {Accept: 'application/json', 'Content-Type': 'application/octet-stream', 'X-Synth-Request': api.EDIT, 'X-CSRF-Token': csrf,
                    'X-Backup-Label': encodeURIComponent(file.name.replace(/\.dump$/i, '').slice(0, 80))}});
            const data = await response.json().catch(() => null);
            if (!response.ok || !data?.backup) throw new Error(data?.error || 'The upload failed (HTTP ' + response.status + ').');
            upload.reset();
            uploadButton.disabled = true;
            toast('Backup uploaded: ' + data.backup.id);
        });
    });

    // The dialog: a title, what will happen, the word to type, and the action Confirm runs.
    const cancelButton = dialog.querySelector('[data-dialog-cancel]');
    const closeDialog = () => { pending = null; dialog.close(); };
    const openDialog = ({title, body, word, label, action}) => {
        pending = action;
        dialog.querySelector('[data-dialog-title]').textContent = title;
        dialog.querySelector('[data-dialog-body]').replaceChildren(...body);
        dialog.querySelector('[data-confirm-label]').hidden = !word;
        dialog.querySelector('[data-confirm-word]').textContent = word || '';
        confirmInput.value = '';
        confirmInput.dataset.word = word || '';
        okButton.hidden = !action;
        okButton.textContent = label;
        okButton.disabled = Boolean(word) || !action;
        cancelButton.textContent = action ? 'Cancel' : 'Close';
        status(dialogStatus, '');
        dialog.showModal();
        if (word) confirmInput.focus();
    };
    confirmInput.addEventListener('input', () => { okButton.disabled = !pending || confirmInput.value !== confirmInput.dataset.word; });
    cancelButton.addEventListener('click', closeDialog);
    dialog.querySelector('[data-dialog-close]')?.addEventListener('click', closeDialog);
    dialog.querySelector('[data-dialog-form]').addEventListener('submit', event => {
        event.preventDefault();
        if (!pending || okButton.disabled) return;
        const action = pending;
        const typed = confirmInput.value;
        pending = null;
        dialog.close();
        action(typed);
    });

    const sessionsWarning = sessions => (sessions && sessions.length
        ? [h('p', {class: 'synth-callout is-warning', text: 'A game session is in progress (' + sessionText(sessions) + '). This will be refused until the game is closed.'})] : []);

    const rowClick = async event => {
        const button = event.target.closest('button');
        if (!button || busy) return;
        if (button.dataset.download) {
            try {
                const answer = await post('/backups/' + encodeURIComponent(button.dataset.download) + '/download-token');
                window.location.assign(url.edit('/database/download/' + answer.token));
            } catch (error) {
                if (error?.name !== 'AbortError') status(line, error.message || 'The download could not start.', 'error');
            }
        } else if (button.dataset.protect) {
            const id = button.dataset.protect;
            const protect = button.getAttribute('aria-pressed') !== 'true';
            run(protect ? 'Protecting the backup…' : 'Removing the protection…', async () => {
                await post('/backups/' + encodeURIComponent(id) + '/protect', {protected: protect});
                toast(protect ? 'Backup protected. It is never pruned and cannot be deleted.' : 'Backup unprotected.');
            });
        } else if (button.dataset.delete) {
            const id = button.dataset.delete;
            openDialog({title: 'Delete this backup?', label: 'Delete Backup', word: id,
                body: [h('p', {text: 'The backup ' + id + ' will be deleted from this server. This cannot be undone.'})],
                action: typed => run('Deleting the backup…', async () => {
                    await post('/backups/' + encodeURIComponent(id) + '/delete', {confirm: typed});
                    toast('Backup deleted.');
                })});
        } else if (button.dataset.restore) {
            const id = button.dataset.restore;
            try {
                const preview = await post('/backups/' + encodeURIComponent(id) + '/restore-preview');
                const schema = {same: 'It has the same schema as this server.',
                    older: 'It comes from an older schema; the server brings it up to date after the restore.',
                    newer: 'It comes from a newer server.'}[preview.schema] || '';
                openDialog({title: 'Restore this backup?', label: 'Restore', word: preview.restorable ? 'RESTORE' : '',
                    body: [h('p', {text: 'Restoring replaces the whole SYNTH database with the backup made ' + when(preview.backup.created_at)
                        + (preview.backup.label ? ' (' + preview.backup.label + ')' : '') + '. ' + schema}),
                        h('p', {text: 'A safety backup of the current database is made first. If any step fails, the database is left as it was.'}),
                        ...(preview.restorable ? sessionsWarning(preview.live_sessions) : [h('p', {class: 'synth-callout is-error', text: preview.why_not})])],
                    action: preview.restorable ? () => run('Restoring… Keep this page open; this can take several minutes.', async () => {
                        const answer = await post('/restore', {preview_token: preview.preview_token, confirm: 'RESTORE'});
                        if (answer.migration_message) {
                            throw new Error(answer.migration_message + ' The database from before the restore is kept as ' + answer.safety_backup_id + '.');
                        }
                        toast('Backup restored. The previous database is kept as ' + answer.safety_backup_id);
                    }) : null});
            } catch (error) {
                if (error?.name !== 'AbortError') status(line, error.message || 'The restore preview failed.', 'error');
            }
        }
    };
    root.querySelector('[data-rows]').addEventListener('click', rowClick);
    root.querySelector('[data-kept-rows]').addEventListener('click', rowClick);

    root.querySelector('[data-reset]').addEventListener('click', async () => {
        if (busy) return;
        try {
            const preview = await post('/reset/preview', {include_logs: root.querySelector('[data-reset-logs]').checked});
            const tables = Object.entries(preview.tables || {});
            openDialog({title: 'Reset game data?', label: 'Reset Game Data', word: 'RESET',
                body: [h('p', {text: number(preview.total) + ' rows will be deleted' + (tables.length ? ':' : '.')}),
                    tables.length ? h('ul', {class: 'db-reset-list'}, ...tables.slice(0, 20).map(([table, count]) => h('li', {text: table + ': ' + number(count)})),
                        tables.length > 20 ? h('li', {text: 'and ' + (tables.length - 20) + ' more tables'}) : '') : '',
                    h('p', {text: 'A safety backup is made first and can restore everything.'}), ...sessionsWarning(preview.live_sessions)],
                action: () => run('Making the safety backup, then resetting…', async () => {
                    const answer = await post('/reset', {preview_token: preview.preview_token, confirm: 'RESET'});
                    toast(number(answer.total) + ' rows deleted. Safety backup: ' + answer.safety_backup_id);
                })});
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The reset preview failed.', 'error');
        }
    });

    const tableOf = (caption, rows, columns) => h('div', {class: 'synth-table-scroll', tabindex: '0', role: 'region', 'aria-label': caption},
        h('table', {class: 'synth-table control-table'}, h('caption', {text: caption}),
            h('thead', {}, h('tr', {}, ...columns.map(([label]) => h('th', {scope: 'col', text: label})))),
            h('tbody', {}, ...rows.map(item => h('tr', {}, ...columns.map(([, value]) => h('td', {text: value(item)})))))));
    const tableColumns = [['Table', t => t.schema + '.' + t.table], ['Size', t => size(t.bytes)], ['Live rows', t => number(t.live_rows)],
        ['Dead rows', t => number(t.dead_rows)], ['Last vacuum', t => when(t.last_vacuum) || 'never'], ['Last analyze', t => when(t.last_analyze) || 'never']];

    root.querySelector('[data-size]').addEventListener('click', () => run('Reading the database statistics…', async () => {
        const {report: data} = await api.json(url.edit('/database/size'), {signal});
        root.querySelector('[data-vacuum]').hidden = false;
        report.replaceChildren(h('p', {class: 'db-meta', text: 'Database ' + data.database + ': ' + size(data.database_bytes) + ' (checked ' + when(data.checked_at) + ').'}),
            tableOf('Largest tables', data.largest || [], tableColumns),
            (data.dead || []).length ? tableOf('Tables with dead rows', data.dead, tableColumns) : h('p', {class: 'db-meta', text: 'No table has dead rows.'}));
    }));
    root.querySelector('[data-vacuum]').addEventListener('click', () => run('Vacuuming and analyzing… This can take a few minutes.', async () => {
        const {result} = await post('/maintenance/vacuum');
        toast('Vacuum and analyze done: ' + size(result.database_bytes_before) + ' before, ' + size(result.database_bytes_after) + ' after.');
    }));

    load();
});
