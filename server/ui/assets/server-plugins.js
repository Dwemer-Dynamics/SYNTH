/** Read-only installation records. A package record cannot identify a running extension. */
SynthUi.page('server-plugin-inventory', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const rows = root.querySelector('[data-rows]');
    const refresh = root.querySelector('[data-refresh]');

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
            const key = packageKey(item?.name);
            if (!key) throw new Error();
            const {version, installed_at: date} = item;
            if (version !== null && (typeof version !== 'string' || !/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/.test(version))) {
                throw new Error();
            }
            const installed = date === null ? null : new Date(date);
            if (date !== null && (typeof date !== 'string' || !date.endsWith('+00:00')
                || installed.toISOString() !== date.slice(0, -6) + '.000Z')) throw new Error();
            if (!version || !installed || records.has(key)) incomplete = true;
            records.set(key, records.has(key) ? null : {name: item.name, version, installed});
        }
        return {records, incomplete};
    };

    const load = async () => {
        if (refresh.getAttribute('aria-disabled') === 'true') return;
        const targets = [...new URLSearchParams(location.search)].filter(([name]) => /^package($|\[)/.test(name));
        const key = targets.length === 1 && targets[0][0] === 'package' ? packageKey(targets[0][1]) : null;
        let destination = line;
        refresh.setAttribute('aria-disabled', 'true');
        rows.hidden = true;
        rows.replaceChildren();
        status(line, 'Loading installation records…');
        try {
            const data = await api.json(url.ui('/api/plugin_packages.php', {action: 'inventory'}), {signal});
            if (signal.aborted) return;
            const {records, incomplete} = inventory(data);
            for (const [id, record] of records) {
                if (!record) continue;
                const {name, version, installed} = record;
                const card = h('li', {class: 'plugin-card'},
                    h('div', {class: 'plugin-picture', 'aria-hidden': 'true'},
                        h('span', {text: name[0].toUpperCase()})),
                    h('div', {class: 'plugin-text'},
                        h('div', {class: 'plugin-name', text: name}),
                        h('div', {class: 'plugin-meta', text: version ? 'Version ' + version : 'Version not recorded'}),
                        h('div', {class: 'plugin-installed', text: installed
                            ? 'Recorded ' + installed.toLocaleString() : 'Date not recorded'})));
                rows.append(card);
                if (id === key) destination = card;
            }
            rows.hidden = !rows.childElementCount;
            const messages = [];
            if (incomplete) messages.push('Inventory incomplete. Some records or details may be missing.');
            else if (rows.hidden) messages.push('No package installations recorded.');
            if (targets.length && destination === line) {
                if (targets.length > 1 || records.get(key) === null) messages.push('The package selection is ambiguous.');
                else if (!key) messages.push('The package selection is invalid.');
                else messages.push(incomplete ? 'The requested package could not be identified.'
                    : 'No record matches the requested package.');
            }
            status(line, messages.join(' '), incomplete || (targets.length && destination === line) ? 'error' : 'status');
        } catch {
            if (signal.aborted) return;
            rows.replaceChildren();
            rows.hidden = true;
            status(line, 'Could not read the package inventory. Refresh to try again.', 'error');
        } finally {
            refresh.removeAttribute('aria-disabled');
        }
        // Leave focus alone if the user moved elsewhere while the list loaded.
        if (targets.length && !signal.aborted && document.activeElement === document.body) {
            destination.tabIndex = -1;
            destination.focus({preventScroll: true});
            destination.scrollIntoView({block: 'center'});
        }
    };
    refresh.disabled = false;
    refresh.addEventListener('click', load);
    load();
});
