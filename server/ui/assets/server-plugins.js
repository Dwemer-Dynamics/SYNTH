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

    const load = async () => {
        refresh.disabled = true;
        status(line, 'Loading installed packages…');
        try {
            const packages = (await api.json(url.ui('/api/plugin_packages.php', {action: 'packages'}), {signal})).packages ?? [];
            rows.replaceChildren(...packages.map(item => {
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
            status(line, packages.length ? '' : 'No bundled server plugins are installed.');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            rows.replaceChildren();
            rows.hidden = true;
            status(line, error.message || 'The package list could not be read.', 'error');
        } finally {
            refresh.disabled = false;
        }
    };
    refresh.addEventListener('click', load);
    load();
});
