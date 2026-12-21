/**
 * The connector workbench (templates/connectors.twig) for the LLM, TTS, STT and ITT tabs, chevo's connectors.js and
 * connector-workbench.js in SYNTH form. Everything comes from the edit API of the page's entity (data-entity):
 *   GET   /edit/<entity>/_schema       the columns, and which a client may write;
 *   GET   /edit/<entity>/_setup        the drivers with their provider fields and key rule, and the keys by reference;
 *   GET   /edit/<entity>?limit=500     the saved connectors;
 *   GET   /edit/<entity>/<id>/readiness  configured, incomplete or disabled, from stored data (no provider is called);
 *   POST, PATCH, DELETE /edit/<entity>[/<id>]  the record (only changed columns are sent);
 *   PUT   /edit/<entity>/<id>/key      the key the connector names (a reference, never a key).
 * Presets start a new draft from a service's defaults and Import reads the legacy one-connector CSV files; neither writes
 * anything until Create. Driver fields that are not columns are kept in the record's metadata, beside any metadata the
 * editor does not show. Clone starts a draft from a saved connector. Only two buttons reach a provider, and only when
 * pressed: Test opens the kind's test page (TEST_PAGES; the classic popup tools) in a dialog, and Models (LLM, for an
 * OpenRouter or Groq endpoint) lists the provider's models as suggestions for the Model field.
 */
SynthUi.page('connectors', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard, data} = ctx;
    const base = url.edit('/' + data.entity);
    const kind = data.kind;
    const editor = root.querySelector('[data-cw-editor]');
    const list = root.querySelector('[data-cw-list]');
    const filter = root.querySelector('[data-cw-filter]');
    const presetSelect = root.querySelector('[data-cw-preset]');
    const sideStatus = root.querySelector('[data-cw-side-status]');
    const importFile = root.querySelector('[data-cw-import-file]');
    const llm = data.tab === 'llm' && kind === 'LLM';
    const picker = h('button', {type: 'button', class: 'cw-picker', 'aria-expanded': 'true'},
        'Connectors', h('strong'), h('span', {'aria-hidden': 'true', text: '▾'}));
    const side = list.closest('.cw-side');
    side.prepend(picker);
    picker.addEventListener('click', () => {
        const open = picker.getAttribute('aria-expanded') !== 'true';
        picker.setAttribute('aria-expanded', String(open));
        if (open) list.querySelector('.is-current')?.scrollIntoView({block: 'nearest', container: 'nearest'});
    });
    const search = h('button', {type: 'button', text: 'Search'});
    filter.placeholder = 'Search connectors';
    const row = h('div', {class: 'cw-search'});
    filter.before(row);
    row.append(filter, search);
    search.addEventListener('click', () => (list.querySelector('button') || filter).focus());

    // Columns the workbench draws itself, or never writes (the key binding has its own route).
    const OWN = ['id', 'label', 'driver', 'url', 'model', 'metadata', 'api_key_id', 'local_api_key_id'];
    const READY = {configured: 'is-ok', incomplete: 'is-warning', disabled: ''};
    // The test page of each tab, below /ui. STT and ITT test the active connector of their kind, so they take no id.
    const TEST_PAGES = {llm: ['/core/tests/llmtest.php', true], ttscfg: ['/tests/tts-test.php', true],
        sttcfg: ['/tests/stt-test.php', false], pipvision: ['/tests/itt-test.php', false]};
    const testDialog = root.querySelector('#cw-test');
    const testFrame = testDialog.querySelector('iframe');
    testDialog.querySelector('.synth-modal-head, .modal-header')?.classList.add('synth-dialog-head');
    if (!testDialog.querySelector('.synth-dialog-foot')) {
        const footClose = h('button', {type: 'button', text: 'Close'});
        footClose.addEventListener('click', () => testDialog.close());
        testDialog.append(h('div', {class: 'synth-dialog-foot'}, footClose));
    }
    testDialog.querySelector('[data-close]').addEventListener('click', () => testDialog.close());
    testDialog.addEventListener('close', () => { testFrame.src = 'about:blank'; });

    let schema = null;
    let setup = null;
    let records = [];
    let readiness = new Map();
    let current = null;
    let dirty = false;
    let busy = false;
    const unguard = guard(() => dirty || busy);

    const fields = () => schema.fields.filter(field => !OWN.includes(field.name) && !field.server_set && !field.write_only
        && (field.writable_on_create || field.writable_on_update));
    const columnNames = () => new Set(schema.fields.map(field => field.name));
    const driverOf = name => setup.drivers.find(driver => driver.name === name) || null;
    const typeOf = field => [].concat(field.type)[0];
    const metadataOf = record => (record.metadata && typeof record.metadata === 'object' && !Array.isArray(record.metadata) ? record.metadata : {});
    const keyOf = record => record.api_key_id ? 'shared:' + record.api_key_id : (record.local_api_key_id ? 'local:' + record.local_api_key_id : '');
    const failText = error => (error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message);
    const setRecordParam = id => {
        const address = new URL(window.location.href);
        if (id) address.searchParams.set('record', String(id)); else address.searchParams.delete('record');
        window.history.replaceState(null, '', address);
    };

    // ---- List

    const pill = id => {
        const state = readiness.get(id);
        return h('span', {class: 'synth-pill ' + (state ? READY[state.status] ?? '' : ''), text: state ? state.status : '…',
            title: state ? state.message : 'Checking…'});
    };
    const renderList = () => {
        const focused = list.contains(document.activeElement) ? document.activeElement.dataset.record : null;
        const needle = filter.value.trim().toLowerCase();
        const shown = records.filter(record => !needle || [record.label, record.driver, record.model, record.url]
            .some(value => String(value ?? '').toLowerCase().includes(needle)));
        list.replaceChildren(...shown.map(record => {
            const open = h('button', {type: 'button', class: 'cw-item' + (current?.record.id === record.id ? ' is-current' : ''),
                'aria-current': current?.record.id === record.id ? 'true' : false},
            h('span', {class: 'cw-item-name', text: record.label || kind + ' connector ' + record.id}),
            h('span', {class: 'cw-item-meta', text: [driverOf(record.driver)?.label || record.driver, record.model].filter(Boolean).join(' · ')}),
            pill(record.id));
            open.dataset.record = record.id;
            open.addEventListener('click', () => select(record));
            return h('li', {}, open);
        }));
        if (!shown.length) list.replaceChildren(h('li', {class: 'synth-muted', text: records.length ? 'No connector matches the filter.' : 'No ' + kind + ' connectors yet. Choose New or start from a service.'}));
        list.removeAttribute('aria-busy');
        if (focused) [...list.querySelectorAll('button')].find(button => button.dataset.record === focused)?.focus({preventScroll: true});
    };

    // Readiness of every listed connector, four requests at a time.
    const loadReadiness = async ids => {
        const target = readiness;
        const queue = [...ids];
        const worker = async () => {
            while (queue.length && target === readiness) {
                const id = queue.shift();
                try {
                    const answer = await api.json(base + '/' + id + '/readiness', {signal});
                    if (target !== readiness) return;
                    readiness.set(id, {...answer.connector.readiness, key: answer.connector.key});
                } catch (error) {
                    if (error?.name === 'AbortError') return;
                    if (target !== readiness) return;
                    readiness.set(id, {status: 'unknown', message: error.message});
                }
                if (current?.saved && current.record.id === id) editor.querySelector('[data-cw-ready]')?.replaceWith(readinessBox(id));
            }
            renderList();
        };
        await Promise.all([worker(), worker(), worker(), worker()]);
    };

    const loadRecords = async (checkReadiness = true) => {
        const page = await api.json(base + '?limit=500', {signal});
        records = (page.items || []).sort((a, b) => String(a.label ?? '').localeCompare(String(b.label ?? '')) || a.id - b.id);
        status(sideStatus, page.total > records.length ? 'Showing the first ' + records.length + ' of ' + page.total + ' connectors.' : '');
        readiness = new Map();
        if (!checkReadiness) {
            for (const {id} of records) readiness.set(id, {status: 'unknown', message: 'Reload to check readiness.'});
        }
        renderList();
        if (checkReadiness) loadReadiness(records.map(record => record.id));
    };

    // ---- Editor

    // One input for a column or a driver field; `read` turns its value back into what the API stores.
    const control = (name, type, value, options = {}) => {
        const id = 'cw-field-' + name;
        let input;
        if (options.values?.length) {
            input = h('select', {id}, (options.nullable ? [h('option', {value: '', text: '(default)'})] : []),
                options.values.map(choice => h('option', {value: String(choice), text: String(choice), selected: String(choice) === String(value ?? '')})));
        } else if (type === 'boolean') {
            input = h('input', {id, type: 'checkbox', checked: value === true || value === 1 || value === '1' || value === 'true'});
        } else if (type === 'integer' || type === 'number') {
            input = h('input', {id, type: 'number', step: type === 'integer' ? '1' : 'any', value: value ?? '', placeholder: options.placeholder ?? ''});
        } else {
            input = h('input', {id, type: 'text', value: typeof value === 'object' && value !== null ? JSON.stringify(value) : (value ?? ''),
                placeholder: options.placeholder ?? '', autocomplete: 'off', spellcheck: 'false'});
        }
        input.addEventListener('input', () => { dirty = true; });
        input.addEventListener('change', () => { dirty = true; });
        const read = () => {
            if (input.type === 'checkbox') return options.intBoolean ? (input.checked ? 1 : 0) : input.checked;
            const text = input.value.trim();
            if (text === '') return options.nullable === false ? '' : null;
            if (type === 'integer') return Number.isSafeInteger(Number(text)) ? Number(text) : text;
            if (type === 'number') return Number.isFinite(Number(text)) ? (options.decimal ? text : Number(text)) : text;
            return text;
        };
        const wrap = h('label', {for: id, class: input.type === 'checkbox' ? 'cw-check' : ''}, options.label || name, input,
            options.help ? h('span', {class: 'cw-help', text: options.help}) : null);
        return {wrap, input, read};
    };

    const keyListed = ref => setup.badges.some(badge => badge.id === ref);
    const keyPicker = (driver, selected) => {
        const id = 'cw-key';
        const fallback = kind === 'LLM' ? 'No explicit key (use service default if available)'
            : driver?.default_key_provider ? 'Global ' + driver.default_key_provider + ' key (provider default)' : 'No key';
        const group = (store, label) => {
            const badges = setup.badges.filter(badge => badge.store === store);
            return badges.length ? h('optgroup', {label}, badges.map(badge => h('option', {value: badge.id, selected: badge.id === selected,
                text: badge.label + (badge.configured ? '' : ' (no key saved)')}))) : null;
        };
        const select = h('select', {id}, h('option', {value: '', text: fallback, selected: selected === ''}),
            selected && !keyListed(selected) ? h('option', {value: selected, text: 'Saved key (unavailable)', selected: true, disabled: true}) : null,
            group('shared', 'Global keys'), group('local', 'SYNTH-only keys'));
        const need = driver?.api_key === 'required' ? 'This service needs a key.' : driver?.api_key === 'unless_local' ? 'Needed unless the endpoint is a local model server.' : 'Optional for this service.';
        return {select, wrap: h('label', {for: id}, 'API key', select,
            h('span', {class: 'cw-help'}, need + ' Keys are managed on ', h('a', {href: url.ui('/configuration', {tab: 'keys'}), text: 'API Keys'}), '.'))};
    };

    const readinessBox = id => {
        const state = readiness.get(id);
        if (!id) return h('p', {class: 'synth-muted cw-ready', 'data-cw-ready': true, text: 'Not saved yet. Readiness is checked after Create.'});
        if (!state) return h('p', {class: 'synth-muted cw-ready', 'data-cw-ready': true, text: 'Checking readiness…'});
        const badge = state.key?.badge;
        const keyLine = badge ? (state.key.source === 'provider_default' ? 'Uses the global ' + badge.label + ' key (provider default).'
            : 'Uses the ' + (badge.store === 'shared' ? 'global' : 'SYNTH-only') + ' key ' + (badge.label ?? '(missing)') + '.') : '';
        return h('div', {class: 'cw-ready', 'data-cw-ready': true, role: 'status'}, h('span', {class: 'synth-pill ' + (READY[state.status] ?? ''), text: state.status}),
            h('span', {text: ' ' + state.message + (keyLine ? ' ' + keyLine : '')}));
    };

    // Draws the editor for a saved record or a draft ({record: {...}, saved: false}).
    const draw = draft => {
        current = draft;
        dirty = !draft.saved && draft.dirty === true;
        let record = draft.record;
        let recovery = null;
        let edits = 0;
        let submitted = null;
        const metadata = metadataOf(record);
        const columns = columnNames();
        const driverSelect = h('select', {id: 'cw-driver'}, h('option', {value: '', text: 'Choose a service'}),
            setup.drivers.map(driver => h('option', {value: driver.name, text: driver.label, selected: driver.name === record.driver})));
        const label = control('label', 'string', record.label, {label: 'Name', nullable: false});
        const urlField = control('url', 'string', record.url, {label: 'Endpoint URL'});
        const model = kind === 'LLM' ? control('model', 'string', record.model, {label: 'Model'}) : null;
        if (model) {
            // Models: the provider's list as suggestions for the field, read only when pressed.
            const choices = h('datalist', {id: 'cw-model-choices'});
            const browse = h('button', {type: 'button', class: 'btn-sm', text: 'Models', title: 'List the models of an OpenRouter or Groq endpoint'});
            model.input.setAttribute('list', choices.id);
            model.wrap.append(browse, choices);
            browse.addEventListener('click', async event => {
                event.preventDefault();
                const endpoint = (urlField.input.value || urlField.input.placeholder).toLowerCase();
                const groq = endpoint.includes('groq.com');
                if (!groq && !endpoint.includes('openrouter.ai')) { toast('Model lists are available for OpenRouter and Groq endpoints.', {kind: 'error'}); return; }
                browse.disabled = true;
                try {
                    let items;
                    if (groq) {
                        if (selectedKey && !keyListed(selectedKey)) throw new Error('Choose an available key first.');
                        if (!key.select.value) throw new Error('Choose the Groq API key first.');
                        const answer = await api.json(url.ui('/cmd/action_groq_get_models.php'), {method: 'POST', body: {api_key_id: key.select.value}, signal});
                        if (!Array.isArray(answer)) throw new Error(answer?.error || 'Groq did not list its models.');
                        items = answer.map(item => [String(item.id ?? ''), '']);
                    } else {
                        const response = await fetch('https://openrouter.ai/api/v1/models', {signal, credentials: 'omit', cache: 'no-store'});
                        if (!response.ok) throw new Error('OpenRouter answered ' + response.status + '.');
                        items = ((await response.json()).data ?? []).map(item => [String(item.id ?? ''), String(item.name ?? '')]);
                    }
                    items = items.filter(([id]) => id).sort((a, b) => a[0].localeCompare(b[0]));
                    choices.replaceChildren(...items.map(([value, text]) => h('option', {value, text})));
                    toast(items.length + ' models listed. Type in the Model field to pick one.');
                    model.input.focus();
                } catch (error) {
                    if (error?.name !== 'AbortError') toast(error.message || 'The models could not be listed.', {kind: 'error'});
                } finally {
                    browse.disabled = false;
                }
            });
        }
        const providerBox = h('div', {class: 'cw-grid'});
        const providerSet = h('fieldset', {class: 'cw-provider'}, h('legend', {text: 'Service settings'}), providerBox);
        const keyBox = h('div');
        let driverFields = [];
        // Rebuilding the picker must never turn a missing key into a request to use the provider default.
        let key = null;
        let selectedKey = keyOf(record);
        const drawDriver = () => {
            const driver = driverOf(driverSelect.value);
            urlField.input.placeholder = driver?.url.default ?? '';
            urlField.input.disabled = driver ? !driver.url.editable : false;
            driverFields = (driver?.fields ?? []).filter(field => !columns.has(field.name.toLowerCase())).map(field => ({field,
                ...control('meta-' + field.name, field.type === 'boolean' ? 'boolean' : (['integer', 'number'].includes(field.type) ? field.type : 'string'),
                    metadata[field.name] ?? (draft.saved ? null : field.default ?? null),
                    {label: field.name, help: field.description, values: field.values, nullable: true, placeholder: field.default ?? ''})}));
            providerBox.replaceChildren(...driverFields.map(entry => entry.wrap));
            providerSet.hidden = !driverFields.length;
            key = keyPicker(driver, selectedKey);
            key.select.addEventListener('change', () => { selectedKey = key.select.value; dirty = true; });
            keyBox.replaceChildren(key.wrap);
        };
        driverSelect.addEventListener('change', () => { dirty = true; drawDriver(); });
        drawDriver();
        const advanced = fields().map(field => ({field,
            ...control(field.name, typeOf(field), record[field.name], {nullable: field.nullable, decimal: field.db_type === 'decimal',
                intBoolean: typeOf(field) === 'integer' && /^(enforce_json|prefill_json|json_schema|reasoning_model)$/.test(field.name)})}));

        const save = h('button', {type: 'button', class: 'btn-save', text: draft.saved ? 'Save' : 'Create'});
        const exportButton = draft.saved ? h('button', {type: 'button', text: 'Export CSV'}) : null;
        const testButton = draft.saved ? h('button', {type: 'button', class: 'btn-primary', text: 'Test',
            title: TEST_PAGES[data.tab]?.[1] ? 'Test the saved connector with its provider' : 'Test the active ' + kind + ' connector with its provider'}) : null;
        const cloneButton = draft.saved ? h('button', {type: 'button', text: 'Clone'}) : null;
        // STT: the browser's own speech recognition page (ui/addons/pmstt), as on the classic page.
        const browserStt = data.tab === 'sttcfg' ? h('button', {type: 'button', text: 'Google Free STT'}) : null;
        browserStt?.addEventListener('click', () => {
            testFrame.src = url.ui('/addons/pmstt/index.html', {cb: Date.now()});
            testDialog.showModal();
        });
        const remove = draft.saved ? h('button', {type: 'button', class: 'danger', text: 'Delete'}) : null;
        const formStatus = h('p', {class: 'synth-status', role: 'status'});

        // A failed refresh leaves the button in read-only mode. Never infer a created id from a label.
        const checkSave = async (confirmed = false) => {
            const {id, message, revision, key, uncertainRecord} = recovery;
            save.textContent = 'Check status';
            dirty = true;
            state.textContent = 'Check the saved connector.';
            try {
                await loadRecords(confirmed);
                if (draft.saved) editor.querySelector('[data-cw-ready]')?.replaceWith(readinessBox(record.id));
            } catch {
                status(formStatus, message + ' Could not refresh the list. Check status again.', 'error');
                return;
            }
            const matches = records.filter(item => item.id === id);
            if (!id || matches.length !== 1 || !Object.hasOwn(matches[0], 'api_key_id') || !Object.hasOwn(matches[0], 'local_api_key_id')) {
                status(formStatus, message + ' Review the connector list before starting another draft. Nothing was retried.', 'error');
                return;
            }
            const fresh = matches[0];
            if (edits !== revision || uncertainRecord || key !== keyOf(fresh)) {
                // Keep the live controls, but compare the next explicit Save against the stored record.
                submitted = uncertainRecord ? null : recovery.values;
                record = draft.record = fresh;
                if (!draft.saved) editor.querySelector('[data-cw-ready]')?.replaceWith(readinessBox(id));
                draft.saved = true;
                preset.remove();
                heading.textContent = picker.querySelector('strong').textContent = fresh.label;
                save.textContent = 'Save';
                recovery = null;
                state.textContent = 'Unsaved changes.';
                status(formStatus, message + (key !== keyOf(fresh) ? ' The stored key differs from the submitted selection.' : '')
                    + ' Draft retained. Review before saving again.', 'error');
                renderList();
                return;
            }
            draw({record: fresh, saved: true});
            toast((fresh.label || 'Connector') + ' saved.');
        };

        save.addEventListener('click', async () => {
            if (busy || current !== draft) return;
            const layout = root.querySelector('.cw-layout');
            const restore = document.activeElement === save;
            busy = layout.inert = save.disabled = true;
            try {
                if (recovery) await checkSave(); else await submit();
            } finally {
                busy = layout.inert = save.disabled = false;
                if (restore && document.activeElement === document.body && !signal.aborted) {
                    (save.isConnected ? save : editor.querySelector('h2'))?.focus();
                }
            }
        });

        const submit = async () => {
            const values = {label: label.read(), driver: driverSelect.value || null, url: urlField.read()};
            if (model) values.model = model.read();
            advanced.forEach(entry => { values[entry.field.name] = entry.read(); });
            if (driverFields.length || (!draft.saved && Object.keys(metadata).length)) {
                const next = {...metadata};
                driverFields.forEach(entry => { const value = entry.read(); if (value === null) delete next[entry.field.name]; else next[entry.field.name] = value; });
                values.metadata = next;
            }
            if (!values.label) { status(formStatus, 'Give the connector a name.', 'error'); return; }
            if (!values.driver) { status(formStatus, 'Choose a service.', 'error'); return; }
            const changed = draft.saved ? Object.fromEntries(Object.entries(values).filter(([name, value]) =>
                JSON.stringify(value) !== JSON.stringify(submitted ? submitted[name] : name === 'metadata' ? metadataOf(record) : record[name] ?? null)
                && !(value === null && record[name] === undefined))) : values;
            const keyToSave = selectedKey;
            if (!draft.saved && keyToSave && !keyListed(keyToSave)) {
                status(formStatus, 'The copied key is unavailable. Choose a key or clear the selection before creating the connector.', 'error');
                return;
            }
            const keyChanged = keyToSave !== (draft.saved ? keyOf(record) : '');
            status(formStatus, 'Saving…');
            const revision = edits;
            let id = draft.saved ? record.id : null;
            const writeRecord = !draft.saved || Object.keys(changed).length > 0;
            let writingKey = false;
            let uncertainRecord = false;
            let confirmed = false;
            let message = '';
            try {
                if (writeRecord) {
                    const reply = await api.json(id ? base + '/' + id : base,
                        {method: id ? 'PATCH' : 'POST', body: changed, purpose: api.EDIT, signal});
                    const savedId = reply.item?.id;
                    if (reply.ok !== true || !Number.isSafeInteger(savedId) || savedId < 1
                        || (id ? savedId !== id : records.some(item => item.id === savedId))) throw new Error('Invalid connector response.');
                    id = savedId;
                    setRecordParam(id);
                    message = 'Connector saved. ';
                }
                if (keyChanged) {
                    writingKey = true;
                    const reply = await api.json(base + '/' + id + '/key',
                        {method: 'PUT', body: {key: keyToSave || null}, purpose: api.EDIT, signal});
                    if (reply.ok !== true || reply.id !== id || reply.key !== (keyToSave || null)) throw new Error('Invalid key response.');
                    message += 'Key selection saved.';
                }
                confirmed = true;
            } catch (error) {
                if (signal.aborted) return;
                if (writingKey) message += error.unknown === false ? 'Key change refused.' : 'Key change unconfirmed.';
                else if (error.unknown === false) { status(formStatus, error.message, 'error'); return; }
                else {
                    uncertainRecord = true;
                    message = id ? 'Connector change unconfirmed.' : 'Creation unconfirmed. Do not create a duplicate.';
                }
            }
            recovery = {id, message, revision, key: keyToSave, uncertainRecord, values};
            await checkSave(confirmed);
        };
        exportButton?.addEventListener('click', () => {
            const names = ['id', ...schema.fields.filter(field => field.writable_on_create && !field.generated && !field.write_only && !field.server_set).map(field => field.name)];
            const cell = value => '"' + String(typeof value === 'object' && value !== null ? JSON.stringify(value) : (value ?? '')).replaceAll('"', '""') + '"';
            const text = names.map(cell).join(',') + '\r\n' + names.map(name => cell(record[name])).join(',') + '\r\n';
            const link = h('a', {href: URL.createObjectURL(new Blob([text], {type: 'text/csv'})), download: (record.label || kind + '-connector').replace(/[^\w.-]+/g, '_') + '.csv'});
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        });
        testButton?.addEventListener('click', () => {
            if (dirty && !window.confirm('The test uses the saved connector, not the unsaved changes. Test anyway?')) return;
            const [path, byId] = TEST_PAGES[data.tab];
            testFrame.src = url.ui(path, byId ? {connector_id: record.id} : {});
            testDialog.showModal();
        });
        cloneButton?.addEventListener('click', () => {
            const copy = {...record, label: (record.label || kind + ' connector') + ' (copy)'};
            delete copy.id;
            startDraft(copy, true);
        });
        remove?.addEventListener('click', async () => {
            if (busy || !window.confirm('Delete the ' + kind + ' connector ' + (record.label || record.id) + '? Profiles that use it lose it.')) return;
            busy = true;
            try {
                await api.json(base + '/' + record.id, {method: 'DELETE', purpose: api.EDIT, signal});
                dirty = false;
                toast((record.label || 'Connector') + ' deleted.');
                await reload(null);
            } catch (error) {
                if (error?.name !== 'AbortError') status(formStatus, failText(error), 'error');
            } finally {
                busy = false;
            }
        });

        const title = draft.saved ? record.label || kind + ' connector ' + record.id : 'New ' + kind + ' connector';
        picker.querySelector('strong').textContent = title;
        picker.setAttribute('aria-expanded', 'false');
        const heading = h('h2', {text: title, tabindex: '-1'});
        const actions = h('div', {class: 'cw-actions'}, exportButton, cloneButton, remove);
        const setupPanel = h('div', {id: 'cw-setup', role: 'tabpanel', 'aria-labelledby': 'cw-setup-tab'});
        const testPanel = h('div', {id: 'cw-test-panel', tabindex: '0', role: 'tabpanel', 'aria-labelledby': 'cw-test-tab'},
            h('p', {text: draft.saved ? testButton.title + '.' : 'Create this connector before testing it.'}), testButton, browserStt);
        const tabs = h('div', {class: 'cw-tabs', role: 'tablist', 'aria-label': 'Connector sections'});
        const panels = [setupPanel, testPanel];
        // Switch panels in place so edits survive keyboard and pointer navigation.
        const activate = index => panels.forEach((panel, j) => {
            panel.hidden = j !== index;
            tabs.children[j].tabIndex = j === index ? 0 : -1;
            tabs.children[j].setAttribute('aria-selected', String(j === index));
        });
        panels.forEach((panel, j) => {
            const tab = h('button', {type: 'button', role: 'tab', id: panel.getAttribute('aria-labelledby'),
                'aria-controls': panel.id, text: j ? 'Test' : 'Setup'});
            tab.addEventListener('click', () => activate(j));
            tab.addEventListener('keydown', event => {
                const next = {Home: 0, End: 1, ArrowLeft: 1 - j, ArrowRight: 1 - j}[event.key];
                if (next === undefined) return;
                event.preventDefault();
                activate(next);
                tabs.children[next].focus();
            });
            tabs.append(tab);
        });
        activate(0);


        if (llm) {
            // Keep the schema controls authoritative, including blank and out-of-slider values.
            const controls = new Map(advanced.map(entry => [entry.field.name, entry.wrap]));
            const ranges = {temperature: [0, 2, 1], presence_penalty: [-2, 2, 0], frequency_penalty: [-2, 2, 0],
                repetition_penalty: [0, 2, 1], top_p: [0, 1, 0], top_k: [0, 100, 0], min_p: [0, 1, 0], top_a: [0, 1, 0]};
            for (const {field, wrap, input} of advanced) {
                const caption = field.name.replaceAll('_', ' ').replace(/\b\w/g, letter => letter.toUpperCase()).replaceAll('Json', 'JSON');
                wrap.firstChild.textContent = caption;
                if (!Object.hasOwn(ranges, field.name) || input.type !== 'number') continue;
                const [min, max, fallback] = ranges[field.name];
                const slider = h('input', {type: 'range', min, max, step: field.name === 'top_k' ? 1 : 0.01,
                    value: input.value || fallback, 'aria-label': caption + ' slider'});
                slider.addEventListener('input', () => {
                    input.value = slider.value;
                    input.dispatchEvent(new Event('input', {bubbles: true}));
                });
                input.addEventListener('input', () => { slider.value = input.value || fallback; });
                controls.set(field.name, h('div', {class: 'cw-range'}, h('label', {for: input.id, text: caption}), slider, input));
            }
            const grid = h('div', {class: 'cw-grid'}, model.wrap, controls.get('max_tokens'), controls.get('temperature'),
                urlField.wrap, h('label', {for: 'cw-driver'}, 'Driver', driverSelect), keyBox);
            controls.delete('max_tokens');
            controls.delete('temperature');
            label.wrap.classList.add('cw-name');
            model.wrap.classList.add('cw-model');
            setupPanel.append(label.wrap, grid, providerSet, readinessBox(draft.saved ? record.id : null));
            if (controls.size) {
                const flags = ['reasoning_model', 'enforce_json', 'json_schema', 'prefill_json'].filter(name => controls.has(name));
                const response = h('div', {class: 'cw-flags', role: 'group', 'aria-label': 'Response handling'}, flags.map(name => controls.get(name)));
                flags.forEach(name => controls.delete(name));
                const count = h('span');
                const details = h('details', {class: 'cw-advanced'}, h('summary', {}, 'Advanced', count),
                    flags.length ? response : null, controls.size ? h('div', {class: 'cw-grid'}, [...controls.values()]) : null);
                const updateCount = () => {
                    const total = advanced.filter(({field, input}) => controls.has(field.name)
                        && Object.hasOwn(ranges, field.name) && input.value !== '').length;
                    count.textContent = total ? total + ' sampling override' + (total === 1 ? '' : 's') + ' set' : '';
                };
                details.addEventListener('input', updateCount);
                updateCount();
                setupPanel.append(details);
            }
        } else {
            label.wrap.classList.add('cw-name');
            setupPanel.append(label.wrap, h('label', {class: 'cw-service', for: 'cw-driver'}, 'Service', driverSelect),
                h('div', {class: 'cw-grid'}, urlField.wrap, keyBox), providerSet, readinessBox(draft.saved ? record.id : null));
            if (advanced.length) setupPanel.append(h('details', {class: 'cw-advanced'}, h('summary', {text: 'Advanced'}),
                h('div', {class: 'cw-grid'}, advanced.map(entry => entry.wrap))));
            setupPanel.append(actions);
        }
        // New exposes the existing preset picker without replacing the draft on a tab change.
        const preset = presetSelect.closest('label');
        const restoreFocus = root.contains(document.activeElement);
        const state = h('span', {class: 'synth-muted', text: dirty ? 'Unsaved changes.' : 'No unsaved changes.'});
        const markChanged = () => { edits++; if (dirty) state.textContent = 'Unsaved changes.'; };
        setupPanel.addEventListener('input', markChanged);
        setupPanel.addEventListener('change', markChanged);
        if (!draft.saved) setupPanel.prepend(preset);
        else preset.remove();
        editor.replaceChildren(h('div', {class: 'cw-editor-head'}, heading, llm ? actions : null), tabs, setupPanel, testPanel,
            h('div', {class: 'cw-foot'}, formStatus, state, save));
        if (restoreFocus) heading.focus();
        renderList();
    };

    const select = record => {
        if (busy || (dirty && !window.confirm('Discard the unsaved changes?'))) return;
        setRecordParam(record.id);
        draw({record, saved: true});
    };
    const startDraft = (record, marked = false) => {
        if (busy || (dirty && !window.confirm('Discard the unsaved changes?'))) return;
        setRecordParam(null);
        draw({record, saved: false, dirty: marked});
    };

    const reload = async id => {
        await loadRecords();
        const record = records.find(candidate => candidate.id === id);
        setRecordParam(record ? record.id : null);
        if (record) draw({record, saved: true}); else showEmpty();
    };
    const showEmpty = (unavailable = false) => {
        current = null;
        picker.querySelector('strong').textContent = 'Choose a connector';
        picker.setAttribute('aria-expanded', 'true');
        editor.replaceChildren(h('div', {class: 'cw-placeholder'},
            h('strong', {text: unavailable ? 'Requested connector unavailable' : records.length ? 'No connector selected' : 'No ' + kind + ' connectors yet'}),
            h('div', {text: 'Select a connector to edit its settings, choose New or start from a service.'})),
            presetSelect.closest('label'));
        dirty = false;
        renderList();
    };

    // ---- Presets and import

    presetSelect.addEventListener('change', () => {
        const driver = driverOf(presetSelect.value);
        presetSelect.value = '';
        if (driver) startDraft({label: driver.label, driver: driver.name, url: null, metadata: {}}, true);
    });
    root.querySelector('[data-cw-new]').addEventListener('click', () => startDraft({label: '', driver: '', url: null, metadata: {}}));
    root.querySelector('[data-cw-import]').addEventListener('click', () => importFile.click());

    // The legacy export: a header and one connector row per file; quoted cells, doubled quotes. Ids and key columns are
    // never imported, so a file from another machine cannot point at a key here.
    const parseCsv = text => {
        const rows = [];
        let row = [], value = '', quoted = false;
        text = text.replace(/^﻿/, '');
        for (let i = 0; i <= text.length; i++) {
            const c = i === text.length ? '\n' : text[i];
            if (quoted) {
                if (i === text.length) throw new Error('a quoted value is not closed');
                if (c === '"' && text[i + 1] === '"') { value += '"'; i++; } else if (c === '"') quoted = false; else value += c;
            } else if (c === ',' || c === '\n' || c === '\r') {
                row.push(value); value = '';
                if (c !== ',') { if (row.some(cell => cell.trim() !== '')) rows.push(row); row = []; if (c === '\r' && text[i + 1] === '\n') i++; }
            } else if (c === '"' && value === '') quoted = true;
            else value += c;
        }
        return rows;
    };
    const decodeCsv = text => {
        const rows = parseCsv(text);
        if (rows.length !== 2 || rows[0].length !== rows[1].length) throw new Error('expected a header and one connector row');
        const writable = new Map(schema.fields.filter(field => field.writable_on_create && !field.generated && !field.write_only && !field.server_set).map(field => [field.name, field]));
        const values = {};
        rows[0].forEach((header, index) => {
            const name = header.trim().toLowerCase();
            if (['id', 'api_key_id', 'local_api_key_id'].includes(name)) return;
            const field = writable.get(name);
            if (!field) throw new Error('unsupported column ' + name);
            const raw = rows[1][index];
            const type = typeOf(field);
            if (raw.trim() === '') { if (field.nullable) values[name] = null; return; }
            if (field.db_type === 'json') { try { values[name] = JSON.parse(raw); } catch { throw new Error('invalid JSON in ' + name); } return; }
            if (type === 'integer') {
                const word = {true: 1, false: 0, yes: 1, no: 0, on: 1, off: 0}[raw.trim().toLowerCase()];
                values[name] = word ?? Number(raw);
                if (!Number.isSafeInteger(values[name])) throw new Error('invalid whole number in ' + name);
                return;
            }
            if (type === 'number' && !Number.isFinite(Number(raw))) throw new Error('invalid number in ' + name);
            values[name] = type === 'boolean' ? ['true', '1', 'yes'].includes(raw.trim().toLowerCase()) : raw;
        });
        if (!values.label) values.label = 'Imported ' + kind + ' connector';
        return values;
    };
    importFile.addEventListener('change', async () => {
        const files = [...importFile.files];
        importFile.value = '';
        if (!files.length || busy || (dirty && !window.confirm('Discard the unsaved changes?'))) return;
        busy = true;
        const created = [];
        const failed = [];
        try {
            for (const file of files) {
                try {
                    if (file.size > 262144) throw new Error('the file is larger than 256 KB');
                    const item = (await api.json(base, {method: 'POST', body: decodeCsv(await file.text()), purpose: api.EDIT, signal})).item;
                    created.push(item.id);
                } catch (error) {
                    if (error?.name === 'AbortError') return;
                    failed.push(file.name + ': ' + (error.message || 'refused'));
                }
            }
        } finally {
            busy = false;
        }
        if (created.length) await reload(created[0]);
        status(sideStatus, 'Imported ' + created.length + ' of ' + files.length + ' file(s).' + (failed.length ? ' Not imported: ' + failed.join('; ') + '.' : '')
            + (created.length ? ' Choose an API key for each imported connector.' : ''), failed.length ? 'error' : 'status');
    });

    filter.addEventListener('input', renderList);

    // ---- Start

    (async () => {
        try {
            [schema, setup] = await Promise.all([
                api.json(base + '/_schema', {signal}).then(answer => answer.entity),
                api.json(base + '/_setup', {signal}),
            ]);
            presetSelect.replaceChildren(h('option', {value: '', text: 'Choose a service…'}),
                ...setup.drivers.filter(driver => !driver.disables).map(driver => h('option', {value: driver.name, text: driver.label})));
            presetSelect.disabled = false;
            await loadRecords();
            const ids = new URLSearchParams(window.location.search).getAll('record');
            if (!ids.length) return showEmpty();
            const wanted = Number(ids[0]);
            const matches = ids.length === 1 && /^[1-9]\d*$/.test(ids[0]) && Number.isSafeInteger(wanted)
                ? records.filter(candidate => candidate.id === wanted) : [];
            if (matches.length === 1) draw({record: matches[0], saved: true}); else showEmpty(true);
        } catch (error) {
            if (error?.name === 'AbortError') return;
            editor.replaceChildren(h('p', {class: 'synth-callout is-error', role: 'alert', text: 'The connectors could not be loaded: ' + error.message}));
            list.removeAttribute('aria-busy');
        }
    })();

    return () => unguard();
});
