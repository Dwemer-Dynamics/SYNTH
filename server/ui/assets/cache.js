/**
 * Audio & Image Cache (templates/control-cache.twig): the newest 300 cached speech files from GET /api/v1/control/cache,
 * each with a player that loads only when pressed (/soundcache/<path>), and the gallery's item count. Read-only.
 */
SynthUi.page('cache', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    // The app base is the UI base without its trailing /ui; /soundcache is served from there.
    const appBase = (root.dataset.uiBase || '').replace(/\/ui$/, '');
    const size = bytes => (bytes >= 1048576 ? (bytes / 1048576).toFixed(2) + ' MB' : bytes >= 1024 ? (bytes / 1024).toFixed(1) + ' KB' : bytes + ' B');
    const time = seconds => {
        const d = new Date(seconds * 1000);
        const pad = n => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
    };
    const stat = (label, value) => h('div', {class: 'synth-card'}, h('p', {class: 'synth-stat-label', text: label}), h('div', {class: 'synth-stat-value', text: value}));

    const load = async () => {
        try {
            const data = await api.json(url.root('/control/cache'), {signal});
            const files = Array.isArray(data.audio) ? data.audio.filter(file => typeof file?.path === 'string') : [];
            const stats = root.querySelector('[data-stats]');
            stats.replaceChildren(stat('Cached speech files', String(data.audio_count ?? 0)),
                stat('Shown here', String(files.length)), stat('Gallery items', String(data.gallery_count ?? 0)));
            stats.hidden = false;
            root.querySelector('[data-rows]').replaceChildren(...files.map(file => {
                const name = file.path.split('/').pop();
                const src = appBase + '/soundcache/' + file.path.split('/').map(encodeURIComponent).join('/');
                return h('tr', {}, h('td', {class: 'synth-mono', title: file.path, text: name}),
                    h('td', {class: 'control-nowrap', text: name.split('.').pop().toUpperCase() + ' / ' + size(Number(file.size) || 0)}),
                    h('td', {class: 'control-nowrap', text: time(Number(file.modified) || 0)}),
                    h('td', {}, h('audio', {controls: true, preload: 'none', src, 'aria-label': 'Play ' + name})));
            }));
            root.querySelector('[data-region]').hidden = files.length === 0;
            status(line, files.length ? '' : 'No cached speech files were found.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The cache could not be read.', 'error');
        }
    };
    root.querySelector('[data-refresh]').addEventListener('click', load);
    load();
});
