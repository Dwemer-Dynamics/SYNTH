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
    const size = bytes => bytes < 1024 ? bytes + ' B' : bytes < 1048576 ? (bytes / 1024).toFixed(1) + ' KiB'
        : bytes < 1073741824 ? (bytes / 1048576).toFixed(1) + ' MiB' : (bytes / 1073741824).toFixed(2) + ' GiB';
    const gallery = root.querySelector('[data-gallery]');
    const region = root.querySelector('[data-region]');
    let sequence = 0;
    const load = async () => {
        const mine = ++sequence;
        try {
            const data = await api.json(url.root('/control/cache'), {signal});
            if (mine !== sequence || signal.aborted) return;
            const files = data.audio;
            if (!Array.isArray(files) || !Number.isSafeInteger(data.audio_count) || data.audio_count < files.length
                || !Number.isSafeInteger(data.gallery_count) || data.gallery_count < 0) throw new Error('Invalid cache listing.');
            const rows = files.map(file => {
                if (typeof file?.path !== 'string' || file.path.split('/').some(part => !part || part === '.' || part === '..')
                    || !Number.isFinite(file.modified) || !Number.isFinite(file.size) || file.size < 0) throw new Error('Invalid cache entry.');
                const modified = new Date(file.modified * 1000).toISOString();
                const src = appBase + '/soundcache/' + file.path.split('/').map(encodeURIComponent).join('/');
                return h('tr', {}, h('td', {}, h('span', {class:'synth-mono', text:file.path}),
                    h('audio', {controls:true, preload:'none', src, 'aria-label':'Play ' + file.path})),
                    h('td', {}, size(file.size), file.size >= 1024 ? h('small', {text:file.size.toLocaleString('en-US') + ' bytes'}) : null),
                    h('td', {}, h('time', {datetime:modified, text:modified.slice(0, 19).replace('T', ' ') + ' UTC'})));
            });
            root.querySelector('[data-rows]').replaceChildren(...rows);
            region.hidden = !files.length;
            gallery.textContent = 'Gallery items: ' + data.gallery_count;
            gallery.hidden = false;
            const count = files.length < data.audio_count ? files.length + ' of ' + data.audio_count + ' files shown'
                : files.length + (files.length === 1 ? ' file' : ' files');
            status(line, files.length ? count + '. Sorted by modification time.' : 'The audio cache is empty.');
        } catch (error) {
            if (error?.name === 'AbortError' || mine !== sequence || signal.aborted) return;
            region.hidden = gallery.hidden = true;
            root.querySelector('[data-rows]').replaceChildren();
            status(line, error.message || 'The cache could not be read.', 'error');
        }
    };
    root.querySelector('[data-refresh]').addEventListener('click', load);
    load();
});
