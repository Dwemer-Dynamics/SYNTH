/**
 * API Keys (templates/keys.twig): the edit API entity api-badge (/api/v1/edit/api-badge, ApiBadgeEditor) as one row per
 * provider of the shared dwemer store, any other global key, and the SYNTH-only keys.
 *
 * Write-only keys: the API never returns a key, only `configured` and a global key's masked `preview` (eight stars and its
 * last four characters), and this page never puts one in an input value, an attribute or a script. A key field is always empty; a blank field keeps the saved key; only Clear (SYNTH-only keys,
 * confirmed) empties one. Global changes carry the revision the row was read at, so a key changed by another mod is
 * refused (409) instead of overwritten. Every write is followed by a fresh read of the list.
 */
SynthUi.page('keys', ctx => {
    'use strict';
    const {root, h, api, toast, signal, url, guard} = ctx;
    const endpoint = url.edit('/api-badge');
    const statusLine = root.querySelector('[data-keys-status]');
    // Keep errors and action feedback visible even after a successful list refresh.
    const showStatus = (text, kind) => {
        statusLine.classList.remove('visually-hidden');
        ctx.status(statusLine, text, kind);
    };
    const retry = h('button', {type: 'button', text: 'Retry loading keys', 'data-keys-retry': 'true', hidden: true});
    const writeError = h('p', {class: 'synth-status is-error', role: 'alert', 'data-keys-write-error': 'true', hidden: true});
    statusLine.after(retry, writeError);
    const storeNote = root.querySelector('[data-keys-store]');
    const presetRows = [...root.querySelectorAll('[data-keys-global] [data-provider]')];
    const otherBox = root.querySelector('[data-keys-other]');
    const localBox = root.querySelector('[data-keys-local]');
    const addForm = root.querySelector('[data-keys-add]');
    let busy = false;
    let storeUp = false;

    // Test (OpenRouter and OpenAI only, the providers ui/core/tests/apikey_test.php knows): posts the typed key, or the
    // saved key's id, with the page's session token into the test dialog. Only a press reaches the provider.
    const TESTABLE = ['openrouter', 'openai'];
    // The Ploofy row holds the global key of provider ploofy (saved by another Dwemer mod), else the custom key named Ploofy
    // that this page creates.
    const PLOOFY_ORIGIN = 'https://ploofy.ai:443';
    const rowOf = (items, provider) => items.find(item => item.provider === provider) || (provider === 'ploofy'
        ? items.find(item => item.provider === 'custom_openai' && item.label.trim().toLowerCase() === 'ploofy') : undefined);
    const testForm = root.querySelector('[data-key-test-form]');
    const testDialog = root.querySelector('#key-test');
    testDialog.querySelector('.synth-modal-head, .modal-header')?.classList.add('synth-dialog-head');
    if (!testDialog.querySelector('.synth-dialog-foot')) {
        const footClose = h('button', {type: 'button', text: 'Close'});
        footClose.addEventListener('click', () => testDialog.close());
        testDialog.append(h('div', {class: 'synth-dialog-foot'}, footClose));
    }
    testDialog.querySelector('[data-close]').addEventListener('click', () => testDialog.close());
    testDialog.addEventListener('close', () => { testDialog.querySelector('iframe').src = 'about:blank'; });
    const testButton = (provider, secret, item) => {
        const button = h('button', {type: 'button', class: 'btn-sm', text: 'Test', title: 'Send a one-word request to the provider with this key'});
        button.addEventListener('click', () => {
            const typedKey = secret.value.trim();
            if (!typedKey && !item?.configured) { showStatus('Paste a key or save one first.', 'error'); return; }
            testForm.elements.provider.value = provider;
            testForm.elements.api_key.value = typedKey;
            testForm.elements.badge_id.value = typedKey ? '' : item.store + ':' + item.key_id;
            testForm.elements.csrf_token.value = root.dataset.keyTestToken || '';
            testDialog.showModal();
            testForm.submit();
            testForm.elements.api_key.value = '';
        });
        return button;
    };

    // Retain the original controls only while their store identity and revision still match.
    const drafts = new Map();
    const dirty = node => [...node.querySelectorAll('input')].some(input =>
        input.type === 'password' ? input.value !== '' : input.value !== input.defaultValue);
    const typed = () => dirty(addForm) || [...drafts.values()].some(dirty);
    const unguard = guard(typed);

    const keyPath = item => endpoint + '/' + encodeURIComponent(item.store) + '/' + encodeURIComponent(item.key_id);
    // A global key shows its masked preview; a SYNTH-only key whether one is saved.
    const keyState = item => item.store === 'shared'
        ? h('code', {class: 'keys-preview', text: item.preview || '—'})
        : h('span', {class: 'keys-status' + (item.configured ? '' : ' keys-none'), text: item.configured ? 'Key saved' : 'No key saved'});
    const secretInput = (label, placeholder) => h('input', {type: 'password', 'aria-label': label, placeholder, maxlength: 4096,
        autocomplete: 'new-password', spellcheck: 'false', class: 'keys-secret'});

    // One write, then a fresh list. Errors keep the API's own message (fixed text, never a key). addTo names the provider
    // row a new global key is for: the list is read again first, so a key saved elsewhere since is shown, not duplicated.
    const write = async (target, options, done, addTo = null) => {
        if (busy) return;
        busy = true;
        root.setAttribute('aria-busy', 'true');
        retry.disabled = true;
        writeError.hidden = true;
        let refusal = null;
        try {
            if (addTo && rowOf((await readKeys()).items.filter(item => item.store === 'shared'), addTo)) {
                throw new Error('A key for this provider was already saved elsewhere, so nothing was added. Use Edit to replace it.');
            }
            await api.json(target, {...options, purpose: api.EDIT, signal});
            toast(done);
        } catch (error) {
            if (error?.name === 'AbortError') return;
            refusal = error;
            const failure = error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message;
            // A later overview read cannot confirm an uncertain change.
            writeError.textContent = failure;
            writeError.hidden = false;
            toast(failure, {kind: 'error'});
        } finally {
            if (!signal.aborted) await load();
            retry.disabled = false;
            busy = false;
            root.removeAttribute('aria-busy');
        }
        return refusal;
    };

    // Reveal shared writes only on request. Cancelling clears the draft and returns keyboard focus.
    const providerPanel = (name, summary, secret, ...buttons) => {
        const action = summary ? 'Edit' : 'Add';
        const edit = h('button', {type: 'button', text: action, disabled: !storeUp, hidden: !storeUp && !summary,
            'aria-label': action + ' ' + name + ' key', 'aria-expanded': 'false'});
        const cancel = h('button', {type: 'button', text: 'Cancel'});
        const controls = h('div', {class: 'keys-controls', hidden: true}, secret, ...buttons, cancel);
        edit.addEventListener('click', () => {
            controls.hidden = false;
            edit.hidden = true;
            edit.setAttribute('aria-expanded', 'true');
            secret.focus();
        });
        cancel.addEventListener('click', () => {
            secret.value = '';
            controls.hidden = true;
            edit.hidden = false;
            edit.setAttribute('aria-expanded', 'false');
            edit.focus();
        });
        controls.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !event.isComposing) {
                event.preventDefault();
                cancel.click();
            }
        });
        return h('div', {class: summary ? 'keys-panel' : 'keys-panel keys-empty'},
            h('div', {class: 'keys-summary'}, summary || h('span', {class: 'keys-status keys-none', text: 'No key saved'}), edit), controls);
    };

    // Match the local store's exact label comparison. The server still checks concurrent changes.
    function invalidName(input, duplicate = false) {
        const taken = duplicate || [...localBox.querySelectorAll('.keys-label')].some(other =>
            other !== input && other.defaultValue === input.value.trim());
        if (taken || !input.value.trim()) {
            clearNameError(input);
            const warning = h('span', {class: 'synth-status is-error', role: 'alert', 'data-name-error': 'true',
                text: taken ? 'A SYNTH-only key already has this name.' : 'Enter a key name.'});
            input.setAttribute('aria-invalid', 'true');
            input.after(warning);
            input.focus();
            warning.scrollIntoView({block: 'nearest'});
        }
        return taken || !input.value.trim();
    }

    function clearNameError(input) {
        if (!input.nextElementSibling?.hasAttribute('data-name-error')) return;
        input.nextElementSibling.remove();
        input.removeAttribute('aria-invalid');
    }
    root.addEventListener('input', event => clearNameError(event.target));

    function discardCustomField(event) {
        const field = event.target;
        if (event.key !== 'Escape' || event.isComposing || !field.matches('input')) return;
        event.preventDefault();
        event.stopPropagation();
        field.value = field.defaultValue;
        clearNameError(field);
    }

    function submitOnEnter(event) {
        if (event.key !== 'Enter' || event.isComposing) return;
        event.preventDefault();
        if (!event.repeat) event.target.closest('.keys-row').querySelector('.btn-save').click();
    }

    // The controls of one saved key: a write-only field, Save, Clear (SYNTH-only) and Delete.
    const savedControls = (item, name, label = null) => {
        const secret = secretInput('New key for ' + name, item.configured ? 'Saved · paste to replace' : 'Paste a key');
        const shared = item.store === 'shared';
        const locked = shared && !storeUp;
        const save = h('button', {type: 'button', class: 'btn-save btn-sm', text: 'Save', disabled: locked});
        secret.addEventListener('keydown', submitOnEnter);
        save.addEventListener('click', async () => {
            if (busy || (label && invalidName(label))) return;
            const body = {};
            if (secret.value.trim() !== '') body.api_key = secret.value.trim();
            if (label && label.value.trim() !== item.label) body.label = label.value.trim();
            if (!Object.keys(body).length) { showStatus('Nothing to save: the field is blank, so the saved key is kept.'); return; }
            if (shared) body.expected_revision = item.revision;
            const submitted = secret.value;
            if (shared) secret.value = '';
            const error = await write(keyPath(item), {method: 'PATCH', body}, name + ' saved.');
            if (!label || signal.aborted || !label.isConnected) return;
            if (!error && secret.value === submitted) secret.value = '';
            if (error?.code === 'duplicate' && label.value.trim() === body.label) invalidName(label, true);
        });
        const buttons = [save];
        if (!shared && item.configured) {
            const clear = h('button', {type: 'button', class: 'btn-sm', text: 'Clear'});
            clear.addEventListener('click', () => {
                if (window.confirm('Empty the saved key of ' + name + '? Connectors that use it stop working until a new key is saved.')) {
                    write(keyPath(item), {method: 'PATCH', body: {clear: true}}, name + ' cleared.');
                }
            });
            buttons.push(clear);
        }
        const remove = h('button', {type: 'button', class: 'danger btn-sm', text: 'Delete', disabled: locked});
        remove.addEventListener('click', () => {
            const warning = shared ? 'Delete the global key ' + name + '? It is removed for every Dwemer mod on this machine.' : 'Delete the SYNTH-only key ' + name + '?';
            if (window.confirm(warning)) {
                write(keyPath(item) + (shared ? '?expected_revision=' + encodeURIComponent(item.revision) : ''), {method: 'DELETE'}, name + ' deleted.');
            }
        });
        buttons.push(remove);
        if (shared && TESTABLE.includes(item.provider)) buttons.splice(1, 0, testButton(item.provider, secret, item));
        if (shared) return providerPanel(name, keyState(item), secret, ...buttons);
        return h('div', {class: 'keys-controls'}, secret, keyState(item), h('div', {class: 'keys-actions'}, ...buttons));
    };

    // A provider with no global key yet: a field and Save, which creates it in the shared store.
    const newGlobalControls = (provider, name) => {
        const secret = secretInput('Key for ' + name, storeUp ? 'Paste a key' : 'The global key store is not available');
        secret.disabled = !storeUp;
        const save = h('button', {type: 'button', class: 'btn-save btn-sm', text: 'Save', disabled: !storeUp});
        secret.addEventListener('keydown', submitOnEnter);
        save.addEventListener('click', () => {
            if (busy) return;
            const key = secret.value.trim();
            if (key === '') { showStatus('Paste a key for ' + name + ' first.', 'error'); return; }
            secret.value = '';
            const body = provider === 'ploofy' ? {store: 'shared', label: name, provider: 'custom_openai', origin: PLOOFY_ORIGIN, api_key: key}
                : {store: 'shared', label: name, provider, api_key: key};
            write(endpoint, {method: 'POST', body}, name + ' saved.', provider);
        });
        return providerPanel(name, null, secret, save,
            TESTABLE.includes(provider) ? testButton(provider, secret, null) : null);
    };

    const savedRow = item => {
        const label = item.store === 'local' ? h('input', {type: 'text', 'aria-label': 'Name of ' + item.label,
            value: item.label, maxlength: 200, class: 'keys-label', autocomplete: 'off'}) : null;
        if (label) {
            label.defaultValue = item.label;
            label.addEventListener('keydown', submitOnEnter);
        }
        const heading = label
            ? [h('span', {'aria-hidden': 'true', text: '🧩'}), label]
            : [h('h3', {text: item.label}), h('span', {class: 'synth-muted keys-uses', text: item.origin || item.provider || 'Global'})];
        const rowAttrs = {class: 'keys-row', role: 'group', 'aria-label': item.label, tabindex: '-1',
            'data-key-ref': item.id};
        if (item.store === 'local') rowAttrs.id = 'key-record-' + item.key_id;
        const row = h('div', rowAttrs,
            h('div', {class: 'keys-row-name'}, heading),
            h('div', {class: 'keys-row-body'}, savedControls(item, item.label, label)));
        if (label) row.addEventListener('keydown', discardCustomField);
        return row;
    };

    // Return link: ?from=<tab>[&from_record=<id>], or same-origin referrer from a connector tab.
    const TAB_KINDS = {llm: 'LLM', ttscfg: 'TTS', sttcfg: 'STT', ittcfg: 'ITT', musiccfg: 'Music'};
    const bindReturn = () => {
        const link = root.querySelector('#keys-return');
        if (!link) return;
        const params = new URLSearchParams(window.location.search);
        let tab = params.get('from');
        let id = params.get('from_record');
        if (!Object.hasOwn(TAB_KINDS, tab || '')) {
            tab = null;
            try {
                const referrer = new URL(document.referrer);
                const back = new URLSearchParams(referrer.search);
                if (referrer.origin === window.location.origin
                    && referrer.pathname === url.ui('/configuration')
                    && Object.hasOwn(TAB_KINDS, back.get('tab') || '')) {
                    tab = back.get('tab');
                    id = back.get('record');
                }
            } catch { /* no usable referrer */ }
        }
        if (!tab) return;
        const record = /^[1-9][0-9]{0,9}$/.test(id || '') ? id : null;
        link.href = url.ui('/configuration', record ? {tab, record} : {tab});
        link.textContent = '← Back to ' + TAB_KINDS[tab];
        link.hidden = false;
    };

    // Deep-link focus for #key-record-<id> (local badge ID) or #provider-<slug>.
    const focusHash = () => {
        const hash = window.location.hash;
        if (!hash) return;
        let target = null;
        const localMatch = /^#key-record-([1-9][0-9]*)$/.exec(hash);
        if (localMatch) {
            target = root.querySelector('#key-record-' + localMatch[1]);
        } else {
            const provMatch = /^#provider-([a-z0-9_-]+)$/.exec(hash);
            if (provMatch) {
                target = root.querySelector('[data-provider="' + provMatch[1] + '"]');
            }
        }
        if (!target) return;
        root.querySelectorAll('.keys-row.is-focused').forEach(el => el.classList.remove('is-focused'));
        target.classList.add('is-focused');
        target.scrollIntoView({block: 'center'});
        target.focus({preventScroll: true});
    };
    window.addEventListener('hashchange', focusHash, {signal});
    bindReturn();

    const render = (items, store) => {
        storeUp = Boolean(store?.available);
        storeNote.classList.toggle('is-warning', !storeUp);
        storeNote.textContent = storeUp ? 'Changing or deleting provider keys affects all Dwemer mods.'
            : String(store?.message || 'DwemerDistro keys are unavailable here.');
        const shared = items.filter(item => item.store === 'shared');
        const used = new Set();
        const previous = new Map(drafts);
        drafts.clear();
        // Never copy typed secrets into markup or attach them to a refreshed revision.
        const retain = (item, provider, create) => {
            const id = JSON.stringify([provider, item?.store, item?.key_id, item?.revision, item?.label,
                item?.configured, item?.store === 'local' ? null : storeUp]);
            const old = previous.get(id);
            const node = old && dirty(old) ? old : create();
            drafts.set(id, node);
            return node;
        };
        const listed = item => retain(item, null, () => savedRow(item));
        for (const row of presetRows) {
            const item = rowOf(shared, row.dataset.provider);
            const slot = row.querySelector('[data-keys-slot]');
            if (item) used.add(item.id);
            slot.replaceChildren(retain(item, row.dataset.provider, () => item
                ? savedControls(item, row.dataset.providerLabel)
                : newGlobalControls(row.dataset.provider, row.dataset.providerLabel)));
        }
        otherBox.replaceChildren(...shared.filter(item => !used.has(item.id)).map(listed));
        const local = items.filter(item => item.store === 'local');
        localBox.replaceChildren(...local.map(listed));
        const saved = items.filter(item => item.configured).length;
        statusLine.classList.toggle('visually-hidden', document.activeElement !== statusLine);
        ctx.status(statusLine, saved + ' key(s) saved: ' + shared.length + ' global, ' + local.length + ' SYNTH-only.');
        focusHash();
    };

    // Read 200 rows per page and return only a complete list.
    const readKeys = async () => {
        const items = [];
        const seen = new Set();
        let store, total;
        for (let offset = 0; ; offset += 200) {
            const page = await api.json(endpoint + '?limit=200&offset=' + offset, {signal});
            // Only replace drafts once every slice of the same list is accounted for.
            if (!Array.isArray(page?.items) || !Number.isSafeInteger(page.total) || page.total < 0 ||
                page.limit !== 200 || page.offset !== offset || typeof page.store?.available !== 'boolean' ||
                (offset > 0 && (page.total !== total || page.store.available !== store.available)) ||
                page.items.length !== Math.min(200, page.total - offset)) {
                throw new Error('Incomplete key list.');
            }
            total = page.total;
            store = page.store;
            for (const item of page.items) {
                const validId = item?.store === 'local'
                    ? /^[1-9][0-9]{0,9}$/.test(item.key_id) && Number(item.key_id) <= 2147483647
                    : item?.store === 'shared' && /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/.test(item.key_id);
                if (!validId || typeof item.key_id !== 'string' ||
                    item.id !== item.store + ':' + item.key_id || seen.has(item.id) ||
                    typeof item.label !== 'string' || typeof item.configured !== 'boolean' ||
                    typeof item.provider !== 'string' || typeof item.origin !== 'string' ||
                    !Number.isSafeInteger(item.revision) || item.revision < 0) {
                    throw new Error('Invalid key list.');
                }
                seen.add(item.id);
                items.push(item);
            }
            if (items.length === total) break;
        }
        return {items, store};
    };

    // Render only after the last successful read.
    const load = async () => {
        try {
            const {items, store} = await readKeys();
            render(items, store);
            retry.hidden = true;
        } catch (error) {
            if (error?.name === 'AbortError') return;
            retry.hidden = false;
            showStatus('The keys could not be loaded: ' + error.message, 'error');
        }
    };

    const addButton = root.querySelector('[data-keys-new]');
    const toggleDraft = open => {
        addButton.hidden = open;
        addButton.setAttribute('aria-expanded', String(open));
        addForm.hidden = !open;
        if (!open) {
            clearNameError(addForm.elements.label);
            addForm.reset();
        }
        (open ? addForm.elements.label : addButton).focus();
    };
    addButton.addEventListener('click', () => toggleDraft(true));
    addForm.querySelector('[data-keys-cancel]').addEventListener('click', () => toggleDraft(false));
    addForm.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.isComposing) return;
        event.preventDefault();
        toggleDraft(false);
    });
    addForm.addEventListener('submit', event => {
        event.preventDefault();
        const label = addForm.elements.label.value.trim();
        const key = addForm.elements.api_key.value.trim();
        if (busy || invalidName(addForm.elements.label)) return;
        toggleDraft(false);
        write(endpoint, {method: 'POST', body: {store: 'local', label, api_key: key}}, label + ' added.');
    });

    // Serialize standalone reads with edits. A write owns its own refresh.
    const readOverview = async () => {
        if (busy || signal.aborted) return;
        busy = true;
        showStatus('Loading keys…');
        if (document.activeElement === retry) statusLine.focus();
        retry.disabled = true;
        try {
            await load();
        } finally {
            retry.disabled = false;
            busy = false;
        }
    };
    retry.addEventListener('click', readOverview);
    readOverview();
    return () => {
        retry.remove();
        writeError.remove();
        unguard();
    };
});
