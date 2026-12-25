/**
 * Server Plugins (templates/server-plugins.twig). The Installed card lists server extensions
 * (GET /api/v1/extensions?fields=summary; Enable and Disable send POST /api/v1/extensions/{id}/enable|disable and
 * Scan Server Folder sends POST /api/v1/extensions/scan, all with X-Synth-Request: plugins) and the recorded package
 * installations (GET ui/api/plugin_packages.php?action=inventory). Any extension with settings mounts the shared
 * SynthPluginSettings form lazily inside <details class="plugin-settings"> when first opened. The Plugin Browser
 * lists GitHub repositories tagged dwemer-synth-plugin (?action=browser).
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
    const PLUGINS_MARKER = 'plugins';
    let sequence = 0, reading = false;

    // ---- Cards: picture area with the initial, name, muted version line, description, optional Settings panel, buttons.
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

    const settingsPanelFor = (item, label) => {
        if (item.status === 'invalid' || (!item.has_settings && !item.has_web_settings)) return '';
        const host = h('div', {
            'data-synth-settings-inline': '',
            'data-extension-id': item.id,
            'data-settings-url': url.root('/extensions/' + encodeURIComponent(item.id) + '/settings?for=web'),
        });
        const details = h('details', {class: 'plugin-settings'},
            h('summary', {}, 'Settings', h('span', {class: 'visually-hidden', text: ' for ' + label})),
            host);
        let mounted = false;
        details.addEventListener('toggle', () => {
            if (!details.open || mounted) return;
            mounted = true;
            if (window.SynthPluginSettings) window.SynthPluginSettings.mount(host);
        });
        return details;
    };

    const extensionCard = item => {
        const label = item.name || item.id;
        const notes = [];
        const state = item.status || item.state || 'disabled';
        if (state !== 'enabled') {
            notes.push(h('span', {class: 'plugin-state-label', 'data-state': state, text: STATES[state] || 'Unknown'}));
        }
        const toggle = h('button', {
            type: 'button',
            class: 'btn-base btn-secondary',
            'data-kind': 'toggle',
            'aria-label': (item.enabled ? 'Disable ' : 'Enable ') + label,
            text: item.enabled ? 'Disable' : 'Enable',
            disabled: state === 'invalid',
        });
        toggle.addEventListener('click', async () => {
            toggle.disabled = true;
            try {
                await api.json(
                    url.root('/extensions/' + encodeURIComponent(item.id) + '/' + (item.enabled ? 'disable' : 'enable')),
                    {method: 'POST', body: {}, purpose: PLUGINS_MARKER, signal}
                );
                toast(label + (item.enabled ? ' disabled.' : ' enabled.'));
                await load();
            } catch (error) {
                if (error?.name === 'AbortError') return;
                toggle.disabled = false;
                toast(error.message || 'That change could not be applied.', {kind: 'error'});
            }
        });
        return card(
            label,
            'Installed ' + (item.version || '—') + ' · Bundled',
            item.description || '',
            [notes.length ? h('div', {class: 'plugin-notes'}, ...notes) : '', settingsPanelFor(item, label)],
            [toggle]
        );
    };

    // Reads both installed lists, then draws one grid. Scan posts /extensions/scan first.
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
            const extensionRequest = scanning
                ? api.json(url.root('/extensions/scan'), {method: 'POST', body: {}, purpose: PLUGINS_MARKER, signal})
                : api.json(url.root('/extensions?fields=summary'), {signal});
            const [extensionReply, packageReply] = await Promise.allSettled([
                extensionRequest,
                api.json(url.ui('/api/plugin_packages.php', {action: 'inventory'}), {signal}),
            ]);
            if (signal.aborted || turn !== sequence) return;
            if (extensionReply.status === 'fulfilled' && extensionReply.value?.ok === true) {
                extensions = extensionReply.value.plugins ?? extensionReply.value.extensions ?? [];
            } else {
                problems.push('The plugin list could not be read.');
            }
            if (packageReply.status === 'fulfilled') {
                try { ({records, incomplete} = inventory(packageReply.value)); }
                catch { problems.push('The package records could not be read.'); }
            } else problems.push('The package records could not be read.');
            const cards = extensions.map(extensionCard);
            for (const [name, record] of records) {
                if (!record) continue;
                const node = card(record.name, 'Installed ' + (record.version || '—') + ' · Game mod',
                    record.installed ? 'Recorded ' + record.installed.toLocaleString() : 'Date not recorded', [], []);
                if (name === wanted) destination = node;
                cards.push(node);
            }
            list.replaceChildren(cards.length ? grid('Installed plugins', cards)
                : h('p', {class: 'plugin-discovery-status', text: 'No plugins are installed yet. Launch Fallout 4 with a plugin\'s mod enabled and it installs automatically.'}));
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
});
