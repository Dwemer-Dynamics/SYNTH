/**
 * Server Plugins (templates/server-plugins.twig), in chevo's plugins.js layout. The Installed card lists the server
 * extensions (GET /api/v1/extensions; Enable and Disable send POST /api/v1/extensions/{id}/enable|disable and read the
 * list again) and the recorded package installations (GET ui/api/plugin_packages.php?action=inventory, read-only: a
 * record cannot show which plugin is running). Talk Awareness opens its settings inline in its card
 * (GET/POST /api/v1/extensions/talk-awareness/settings); the settings editor never switches a plugin. Scan Server Folder
 * reads the extensions folder again. The Plugin Browser lists GitHub repositories tagged dwemer-synth-plugin (?action=browser).
 */
SynthUi.page('server-plugins', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url} = ctx;
    const list = root.querySelector('#plugin-list');
    const catalogList = root.querySelector('#plugin-catalog');
    const notice = root.querySelector('[data-plugins-notice]');
    const refresh = root.querySelector('[data-plugins-refresh]');
    const scan = root.querySelector('[data-plugins-scan]');
    const STATES = {disabled: 'Disabled', invalid: 'Invalid manifest', load_failed: 'Failed to load', auto_disabled: 'Disabled after errors'};

    // ---- Talk Awareness settings: the one extension with a declared setting (ExtensionSettings).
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
    let owner = null, ownerButton = null, sequence = 0, reading = false;
    // A checked override and an inherited true look identical but have different reset semantics.
    const dirty = () => draft && (draft.value !== saved.value || draft.overridden !== saved.overridden);
    const release = ctx.guard(() => dirty() || (busy && saved !== null));
    const invalidate = () => {
        stale = true;
        status(message, 'Plugin state changed. Reload settings before saving.', 'error');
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
            || field.label !== input.closest('label').textContent.trim() || field.default !== true || typeof field.value !== 'boolean'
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
                : 'Settings could not be verified. If the plugin changed, refresh the page.', 'error');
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

    // ---- Cards (chevo's plugin card: picture area with the initial, name, muted version line, description, buttons).
    const picture = name => h('div', {class: 'plugin-picture', 'aria-hidden': 'true'},
        h('span', {class: 'plugin-initial', text: ([...String(name || '').trim()][0] || '?').toUpperCase()}));
    const card = (name, meta, description, extra, buttons) => h('li', {class: 'plugin-card'}, picture(name),
        h('div', {class: 'plugin-text'}, h('div', {class: 'plugin-name', text: name}),
            meta ? h('div', {class: 'plugin-meta', text: meta}) : '',
            description ? h('div', {class: 'plugin-description', text: description}) : '', ...extra),
        h('div', {class: 'plugin-actions'}, ...buttons));
    const grid = (label, cards) => h('ul', {class: 'plugins-grid', 'aria-label': label}, cards);

    // Match the package manager's ASCII names before folding case.
    const packageKey = name => typeof name === 'string' && /^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/.test(name)
        && !/[ .]$/.test(name) ? name.toLowerCase() : null;
    // Keep duplicate names out of search landings even if a mixed-version response includes them.
    const inventory = data => {
        if (data?.ok !== true || typeof data.incomplete !== 'boolean'
            || !Array.isArray(data.packages) || data.packages.length > 500) throw new Error();
        const records = new Map();
        let incomplete = data.incomplete;
        for (const item of data.packages) {
            const name = packageKey(item?.name);
            if (!name) throw new Error();
            const {version, installed_at: date} = item;
            if (version !== null && (typeof version !== 'string' || !/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/.test(version))) {
                throw new Error();
            }
            const installed = date === null ? null : new Date(date);
            if (date !== null && (typeof date !== 'string' || !date.endsWith('+00:00')
                || installed.toISOString() !== date.slice(0, -6) + '.000Z')) throw new Error();
            if (!version || !installed || records.has(name)) incomplete = true;
            records.set(name, records.has(name) ? null : {name: item.name, version, installed});
        }
        return {records, incomplete};
    };

    const extensionCard = item => {
        const label = item.name || item.id;
        const notes = [];
        if (item.status !== 'enabled') notes.push(h('span', {class: 'plugin-state-label', 'data-state': item.status, text: STATES[item.status] || 'Unknown'}));
        const toggle = h('button', {type: 'button', class: 'btn-base btn-secondary', 'data-kind': 'toggle',
            'aria-label': (item.enabled ? 'Disable ' : 'Enable ') + label, text: item.enabled ? 'Disable' : 'Enable', disabled: item.status === 'invalid'});
        if (item === owner) ownerButton = toggle;
        toggle.addEventListener('click', async () => {
            if (item === owner) {
                if (busy || switching) return;
                switching = true;
                render();
            }
            toggle.disabled = true;
            try {
                await api.json(url.root('/extensions/' + encodeURIComponent(item.id) + '/' + (item.enabled ? 'disable' : 'enable')),
                    {method: 'POST', purpose: api.EDIT, signal});
                if (item === owner && saved) invalidate();
                toast(label + (item.enabled ? ' disabled.' : ' enabled.'));
                await load();
            } catch (error) {
                if (error?.name === 'AbortError') return;
                toggle.disabled = false;
                toast(error.message || 'That change could not be applied.', {kind: 'error'});
            } finally {
                if (item.id === id) {
                    switching = false;
                    render();
                    if (section?.open && !saved && !stale) request();
                }
            }
        });
        return card(label, 'Installed ' + (item.version || '—') + ' · Bundled', item.description || '',
            [notes.length ? h('div', {class: 'plugin-notes'}, ...notes) : '', item === owner ? section : ''], [toggle]);
    };

    // Reads both installed lists, then draws one grid. Scan says what the folder read found.
    const load = async (scanning = false) => {
        if (reading) return;
        reading = true;
        const turn = ++sequence;
        refresh.setAttribute('aria-disabled', 'true');
        scan.disabled = true;
        const targets = [...new URLSearchParams(location.search)].filter(([name]) => /^package($|\[)/.test(name));
        const wanted = targets.length === 1 && targets[0][0] === 'package' ? packageKey(targets[0][1]) : null;
        let destination = null;
        const problems = [];
        let extensions = [], records = new Map(), incomplete = false;
        try {
            const [extensionReply, packageReply] = await Promise.allSettled([
                api.json(url.root('/extensions'), {signal}),
                api.json(url.ui('/api/plugin_packages.php', {action: 'inventory'}), {signal}),
            ]);
            if (signal.aborted || turn !== sequence) return;
            if (extensionReply.status === 'fulfilled' && extensionReply.value?.ok === true) extensions = extensionReply.value.extensions ?? [];
            else problems.push('The plugin list could not be read.');
            if (packageReply.status === 'fulfilled') {
                try { ({records, incomplete} = inventory(packageReply.value)); }
                catch { problems.push('The package records could not be read.'); }
            } else problems.push('The package records could not be read.');
            const matches = extensions.filter(item => item.id === id);
            const candidate = section && matches.length === 1 ? matches[0] : null;
            const next = typeof candidate?.enabled === 'boolean'
                && ['enabled', 'disabled', 'auto_disabled', 'load_failed'].includes(candidate.status) ? candidate : null;
            if (saved && (!next || owner?.enabled !== next.enabled)) invalidate();
            owner = next;
            ownerButton = null;
            const cards = extensions.map(extensionCard);
            for (const [name, record] of records) {
                if (!record) continue;
                const node = card(record.name, 'Installed ' + (record.version || '—') + ' · Game mod',
                    record.installed ? 'Recorded ' + record.installed.toLocaleString() : 'Date not recorded', [], []);
                if (name === wanted) destination = node;
                cards.push(node);
            }
            // Keep an orphaned draft visible for inspection and discard, never for writing.
            if (!owner && section && (dirty() || busy)) cards.push(card('Talk Awareness', '', '', [section], []));
            list.replaceChildren(cards.length ? grid('Installed plugins', cards)
                : h('p', {class: 'plugin-discovery-status', text: 'No plugins are installed yet. Launch Fallout 4 with a plugin\'s mod enabled and it installs automatically.'}));
            render();
            if (incomplete) problems.push('Package records are incomplete. Some details may be missing.');
            if (targets.length && !destination) {
                problems.push(targets.length > 1 || records.get(wanted) === null ? 'The package selection is ambiguous.'
                    : !wanted ? 'The package selection is invalid.' : 'No record matches the requested package.');
            }
            const found = extensions.length + [...records.values()].filter(Boolean).length;
            status(notice, problems.join(' ') || (scanning ? 'Read the server folder again: ' + found + (found === 1 ? ' plugin' : ' plugins') + ' found.' : ''),
                problems.length ? 'error' : 'status');
        } finally {
            reading = false;
            refresh.removeAttribute('aria-disabled');
            scan.disabled = false;
        }
        // Leave focus alone if the user moved elsewhere while the list loaded.
        if (destination && !signal.aborted && document.activeElement === document.body) {
            destination.tabIndex = -1;
            destination.focus({preventScroll: true});
            destination.scrollIntoView({block: 'center'});
        }
    };

    // ---- Plugin Browser: one read per page view; the server caches the GitHub list for six hours.
    const loadCatalog = async () => {
        let data;
        try {
            data = await api.json(url.ui('/api/plugin_packages.php', {action: 'browser'}), {signal});
        } catch {
            if (signal.aborted) return;
            data = {plugins: [], error: 'unavailable'};
        }
        const listed = Array.isArray(data?.plugins) ? data.plugins.filter(plugin => typeof plugin?.repo === 'string'
            && /^[A-Za-z0-9_.-]{1,39}\/[A-Za-z0-9_.-]{1,100}$/.test(plugin.repo)) : [];
        if (!listed.length) {
            catalogList.replaceChildren(h('p', {class: 'plugin-discovery-status',
                text: data?.error ? 'The plugin list could not be loaded from GitHub. Try again later.' : 'No SYNTH plugins published yet.'}));
            return;
        }
        const download = plugin => h('a', {class: 'btn-base btn-secondary plugin-download', href: 'https://github.com/' + plugin.repo + '/releases',
            target: '_blank', rel: 'noopener', 'aria-label': 'Download ' + (plugin.name || plugin.repo) + ' from its GitHub releases page (opens a new tab)', text: 'Download ↗'});
        catalogList.replaceChildren(
            data.error ? h('p', {class: 'plugins-lead', text: 'GitHub could not be reached; showing the last saved list.'}) : '',
            grid('Plugins on GitHub', listed.map(plugin => card(plugin.name || plugin.repo, plugin.repo,
                typeof plugin.description === 'string' ? plugin.description : '', [], [download(plugin)]))));
    };

    refresh.addEventListener('click', () => { if (refresh.getAttribute('aria-disabled') !== 'true') load(); });
    scan.addEventListener('click', () => load(true));
    load();
    loadCatalog();
    return release;
});
