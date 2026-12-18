/**
 * Extensions (templates/extensions.twig): GET /api/v1/extensions lists them; Enable and Disable send
 * POST /api/v1/extensions/{id}/enable|disable and read the list again. The settings editor never switches an extension.
 */
SynthUi.page('extensions', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const LABELS = {enabled: ['Enabled', 'is-ok'], disabled: ['Disabled', ''], invalid: ['Invalid manifest', 'is-error'],
        load_failed: ['Failed to load', 'is-error'], auto_disabled: ['Switched off after failures', 'is-warning']};

    const id = 'talk-awareness';
    const key = 'mention_first_meeting';
    const section = root.querySelector('[data-talk-settings]')?.content.querySelector('details').cloneNode(true);
    const form = section?.querySelector('form');
    const input = form?.querySelector('input');
    const state = form?.querySelector('#meeting-state');
    const save = form?.querySelector('[type=submit]');
    const reset = form?.querySelector('[data-reset]');
    const discard = form?.querySelector('[data-discard]');
    const reload = section?.querySelector('[data-reload]');
    const message = section?.querySelector('[role=status]');
    let saved = null, draft = null, busy = false, stale = false, switching = false;
    let owner = null, ownerButton = null, sequence = 0;
    // A checked override and an inherited true look identical but have different reset semantics.
    const dirty = () => draft && (draft.value !== saved.value || draft.overridden !== saved.overridden);
    const release = ctx.guard(() => dirty() || (busy && saved !== null));
    const invalidate = () => {
        stale = true;
        status(message, 'Extension state changed. Reload settings before saving.', 'error');
    };
    const render = () => {
        if (!section) return;
        if (ownerButton) ownerButton.disabled = busy || switching;
        form.hidden = !saved;
        reload.hidden = !stale;
        reload.disabled = busy || switching || !owner;
        if (!saved) return;
        input.checked = draft.value;
        input.disabled = busy || stale || switching;
        reset.disabled = input.disabled || !draft.overridden;
        save.disabled = input.disabled || !dirty();
        discard.hidden = !dirty();
        discard.disabled = busy;
        state.textContent = (draft.overridden ? (draft.value ? 'On' : 'Off') + ' (override)' : 'Default (on)') + (dirty() ? ' · Unsaved' : '');
    };

    // Accept only the reviewed public projection, including the exact override that was submitted.
    const projection = (data, submitted) => {
        const row = data?.extension;
        const field = row?.settings?.[key];
        if (data?.ok !== true || Object.keys(data).length !== 2 || row?.id !== id || Object.keys(row).length !== 4
            || row.enabled !== owner?.enabled || typeof row.enabled !== 'boolean'
            || typeof row.revision !== 'string' || !/^[a-f0-9]{64}$/.test(row.revision)
            || field?.type !== 'boolean' || Object.keys(row.settings).length !== 1 || Object.keys(field).length !== 5
            || field.label !== input.labels[0].textContent || field.default !== true || typeof field.value !== 'boolean'
            || typeof field.overridden !== 'boolean' || (!field.overridden && !field.value)
            || (submitted && (row.revision === saved.revision || field.value !== submitted.value
                || field.overridden !== submitted.overridden))) throw new Error();
        return {revision: row.revision, value: field.value, overridden: field.overridden};
    };

    // Serialize reads and writes. A failed or uncertain save requires an explicit read before another write.
    const request = async (write = false) => {
        if (signal.aborted || !owner || busy || switching || (write && (stale || !dirty()))) return;
        const submitted = write ? draft : null;
        const keep = dirty();
        busy = true;
        render();
        status(message, write ? 'Saving…' : 'Loading settings…');
        try {
            const options = {signal};
            if (write) {
                options.method = 'POST';
                options.purpose = api.EDIT;
                options.body = {expected_revision: saved.revision, changes: submitted.overridden ? {[key]: submitted.value} : {},
                    reset: submitted.overridden ? [] : [key]};
            }
            const data = await api.json(url.root('/extensions/' + id + '/settings'), options);
            if (signal.aborted) return;
            saved = projection(data, submitted);
            if (write || !keep) draft = saved;
            stale = false;
            status(message, write ? 'Settings saved.' : dirty()
                ? 'Draft kept. Saved setting is ' + (saved.value ? 'on' : 'off') + (saved.overridden ? ' (override).' : ' (default).')
                : keep ? 'Your draft matches the saved setting.' : '');
        } catch (error) {
            if (signal.aborted) return;
            stale = true;
            status(message, error.status === 409 ? 'Settings changed elsewhere. Reload to compare your draft.'
                : error.status === 404 ? 'Settings are unavailable.'
                : error.status === 403 ? 'Access to settings was denied.'
                : write ? 'Save could not be confirmed. Reload to compare your draft.'
                : 'Settings could not be verified. If the extension changed, refresh the page.', 'error');
        } finally {
            busy = false;
            if (!signal.aborted) {
                render();
                if (section.open && document.activeElement === document.body) (stale ? reload : input).focus();
            }
        }
    };
    section?.addEventListener('toggle', () => {
        if (section.open && !saved && !stale) request();
    });
    reload?.addEventListener('click', () => request());
    input?.addEventListener('change', () => {
        draft = {value: input.checked, overridden: true};
        status(message, '');
        render();
    });
    reset?.addEventListener('click', () => {
        draft = {value: true, overridden: false};
        status(message, dirty() ? 'Save settings to remove the override.' : '');
        render();
        input.focus();
    });
    discard?.addEventListener('click', () => {
        draft = saved;
        if (!stale) status(message, '');
        render();
        (stale ? reload : input).focus();
    });
    form?.addEventListener('submit', event => {
        event.preventDefault();
        request(true);
    });

    const load = async () => {
        const turn = ++sequence;
        try {
            const result = await api.json(url.root('/extensions'), {signal});
            const items = result.extensions ?? [];
            if (signal.aborted || turn !== sequence) return;
            const matches = items.filter(item => item.id === id);
            const candidate = section && matches.length === 1 ? matches[0] : null;
            const next = result.ok === true && !('error' in result) && typeof candidate?.enabled === 'boolean'
                && ['enabled', 'disabled', 'auto_disabled', 'load_failed'].includes(candidate.status) ? candidate : null;
            if (saved && (!next || owner?.enabled !== next.enabled)) invalidate();
            owner = next;
            ownerButton = null;
            const content = items.flatMap(item => {
                const [label, kind] = LABELS[item.status] ?? ['Unknown', ''];
                const button = h('button', {type: 'button', class: 'btn-sm' + (item.enabled ? '' : ' btn-primary'), text: item.enabled ? 'Disable' : 'Enable',
                    disabled: item.status === 'invalid'});
                if (item === owner) ownerButton = button;
                button.addEventListener('click', async () => {
                    if (item === owner) {
                        if (busy || switching) return;
                        switching = true;
                        render();
                    }
                    button.disabled = true;
                    try {
                        await api.json(url.root('/extensions/' + encodeURIComponent(item.id) + '/' + (item.enabled ? 'disable' : 'enable')),
                            {method: 'POST', purpose: api.EDIT, signal});
                        if (item === owner && saved) invalidate();
                        toast((item.name || item.id) + (item.enabled ? ' disabled.' : ' enabled.'));
                        await load();
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        button.disabled = false;
                        toast(error.message || 'That change could not be applied.', {kind: 'error'});
                    } finally {
                        if (item.id === id) {
                            switching = false;
                            render();
                            if (section?.open && !saved && !stale) request();
                        }
                    }
                });
                const row = h('tr', {},
                    h('td', {}, h('strong', {text: item.name || item.id}), item.description ? h('div', {class: 'synth-muted', text: item.description}) : ''),
                    h('td', {class: 'synth-mono', text: item.version ? 'v' + item.version : ''}),
                    h('td', {}, h('span', {class: 'synth-pill ' + kind, text: label})),
                    h('td', {class: 'control-nowrap'}, button));
                return item === owner ? [row, h('tr', {}, h('td', {colspan: 4}, section))] : [row];
            });
            // Keep an orphaned draft visible for inspection and discard, never for writing.
            if (!owner && (dirty() || busy)) content.push(h('tr', {}, h('td', {colspan: 4}, section)));
            rows.replaceChildren(...content);
            render();
            region.hidden = content.length === 0;
            status(line, items.length ? '' : 'No extensions are installed.');
        } catch (error) {
            if (turn === sequence && error?.name !== 'AbortError') status(line, error.message || 'The extension list could not be read.', 'error');
        }
    };
    load();
    return release;
});
