/**
 * Server Plugins (templates/server-plugins.twig): the installed bundled packages from
 * GET ui/api/plugin_packages.php?action=packages. Read-only; Refresh reads them again.
 */
SynthUi.page('server-plugins', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const refresh = root.querySelector('[data-refresh]');

    const load = async () => {
        refresh.disabled = true;
        status(line, 'Loading installed packages…');
        try {
            const packages = (await api.json(url.ui('/api/plugin_packages.php', {action: 'packages'}), {signal})).packages ?? [];
            rows.replaceChildren(...packages.map(item => h('tr', {},
                h('td', {text: item.name ?? ''}),
                h('td', {class: 'synth-mono', text: item.version ? 'v' + item.version : ''}),
                h('td', {class: 'control-nowrap', text: item.installed_at ? new Date(item.installed_at).toLocaleString() : 'Installed'}))));
            region.hidden = packages.length === 0;
            status(line, packages.length ? '' : 'No bundled server plugins are installed.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The package list could not be read.', 'error');
        } finally {
            refresh.disabled = false;
        }
    };
    refresh.addEventListener('click', load);
    load();
});
