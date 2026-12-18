/**
 * Server Plugins (templates/server-plugins.twig): the installed bundled packages from
 * GET ui/api/plugin_packages.php?action=packages. Read-only; Refresh reads them again.
 */
SynthUi.page('server-plugins', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const rows = root.querySelector('[data-rows]');
    const refresh = root.querySelector('[data-refresh]');

    // Match the package manager's ASCII names before folding case.
    const packageKey = name => typeof name === 'string' && /^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/.test(name)
        && !/[ .]$/.test(name) ? name.toLowerCase() : null;

    const load = async () => {
        const targets = new URLSearchParams(location.search).getAll('package');
        const key = targets.length === 1 ? packageKey(targets[0]) : null;
        let destination = line;
        refresh.disabled = true;
        status(line, 'Loading installed packages…');
        try {
            const {ok, packages} = await api.json(url.ui('/api/plugin_packages.php', {action: 'packages'}), {signal});
            if (ok === false || !Array.isArray(packages)) throw new Error('The package list could not be read.');
            const matches = [];
            rows.replaceChildren(...packages.map((item, index) => {
                if (key && packageKey(item.name) === key) matches.push(index);
                const name = String(item.name ?? '');
                const installed = item.installed_at ? new Date(item.installed_at) : null;
                return h('li', {class: 'plugin-card'},
                    h('div', {class: 'plugin-picture', 'aria-hidden': 'true'},
                        h('span', {text: ([...name.trim()][0] || '?').toUpperCase()})),
                    h('div', {class: 'plugin-text'},
                        h('div', {class: 'plugin-name', text: name}),
                        h('div', {class: 'plugin-meta', text: item.version ? 'v' + item.version : ''}),
                        h('div', {class: 'plugin-installed', text: installed && !isNaN(installed.getTime())
                            ? 'Installed ' + installed.toLocaleString() : 'Installed'})));
            }));
            rows.hidden = packages.length === 0;
            const empty = packages.length ? '' : 'No bundled server plugins are installed.';
            if (targets.length && matches.length !== 1) {
                status(line, ['The requested package is unavailable.', empty].filter(Boolean).join(' '), 'error');
            } else {
                status(line, empty);
                if (matches.length) destination = rows.children[matches[0]];
            }
        } catch (error) {
            if (error?.name === 'AbortError') return;
            rows.replaceChildren();
            rows.hidden = true;
            status(line, targets.length ? 'The requested package is unavailable. The package list could not be read.'
                : error.message || 'The package list could not be read.', 'error');
        } finally {
            refresh.disabled = false;
        }
        // Leave focus alone if the user moved elsewhere while the list loaded.
        if (targets.length && !signal.aborted && document.activeElement === document.body) {
            destination.tabIndex = -1;
            destination.focus({preventScroll: true});
            destination.scrollIntoView({block: 'center'});
        }
    };
    refresh.addEventListener('click', load);
    load();
});
