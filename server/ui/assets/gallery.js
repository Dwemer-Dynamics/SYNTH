/**
 * Image Gallery (templates/control-gallery.twig, R13d): the gallery's files from GET /api/v1/gallery/files as a grid; a card
 * opens the viewer. Upload (multipart POST /api/v1/gallery/upload), Delete (POST …/delete) and the Reimagine buttons
 * (POST …/reimagine/{gpt|replicate|openrouter}) and, since R13e, Animate (POST …/animate) send the session token and
 * X-Synth-Request: edit-api. A Reimagine or Animate press, after its confirm, is the only way this page reaches a provider.
 */
SynthUi.page('gallery', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const csrf = root.dataset.csrf || '';
    const line = $('[data-status]');
    const grid = $('[data-grid]');
    const viewer = $('[data-viewer]');
    const viewerLine = $('[data-viewer-status]');
    const base = (root.dataset.uiBase || '').replace(/\/ui\/?$/, '');
    const fileUrl = path => base + '/data/pictures/gallery/' + path.split('/').map(encodeURIComponent).join('/');
    const post = (path, body) => api.json(url.root('/gallery/' + path), {method: 'POST', purpose: api.EDIT, body: {...body, csrf_token: csrf}, signal});
    let open = null;

    const load = async () => {
        status(line, 'Reading the gallery…');
        try {
            const {items} = await api.json(url.root('/gallery/files'), {signal});
            status(line, items.length ? items.length + (items.length === 1 ? ' file' : ' files') + ', newest first.' : 'The gallery is empty. Upload a picture to use it as a portrait or to reimagine it.');
            grid.replaceChildren(...items.map(item => {
                const media = item.type === 'mp4' ? h('video', {src: fileUrl(item.path), preload: 'metadata', muted: true})
                    : h('img', {src: fileUrl(item.path), alt: item.name, loading: 'lazy'});
                const card = h('button', {type: 'button', class: 'gallery-card', title: item.path}, media, h('span', {text: item.name}));
                card.addEventListener('click', () => show(item));
                return card;
            }));
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The gallery could not be read.', 'error');
        }
    };

    const show = item => {
        open = item;
        $('[data-viewer-title]').textContent = item.name;
        $('[data-view]').replaceChildren(item.type === 'mp4' ? h('video', {src: fileUrl(item.path), controls: true}) : h('img', {src: fileUrl(item.path), alt: item.name}));
        const download = $('[data-download]');
        download.href = fileUrl(item.path);
        download.setAttribute('download', item.name);
        $('[data-reimagine]').hidden = !['jpg', 'jpeg', 'png'].includes(item.type);
        $('[data-animate]').hidden = $('[data-reimagine]').hidden;
        $('[data-hint]').value = '';
        $('[data-animate-hint]').value = '';
        status(viewerLine, '');
        viewer.showModal();
    };
    $('[data-close]').addEventListener('click', () => viewer.close());
    viewer.addEventListener('close', () => { open = null; });

    $('[data-delete]').addEventListener('click', async () => {
        if (!open || !window.confirm('Delete ' + open.name + ' from the gallery? NPCs that use it as a portrait keep their own copy.')) return;
        try {
            await post('delete', {path: open.path});
            viewer.close();
            toast('Deleted.');
            load();
        } catch (error) {
            if (error?.name !== 'AbortError') status(viewerLine, error.message || 'The file could not be deleted.', 'error');
        }
    });

    const providerButtons = [...root.querySelectorAll('[data-provider], [data-animate-run]')];
    providerButtons.filter(button => button.dataset.provider).forEach(button => button.addEventListener('click', async () => {
        if (!open) return;
        const label = button.textContent;
        if (!window.confirm(label + ' sends this picture to the provider and is billed to your account. Continue?')) return;
        providerButtons.forEach(other => { other.disabled = true; });
        status(viewerLine, label + ': waiting for the provider. This can take a few minutes…');
        try {
            const result = await post('reimagine/' + button.dataset.provider, {path: open.path, hint: $('[data-hint]').value.slice(0, 1000)});
            status(viewerLine, 'Saved as ' + result.path + '.');
            toast('New picture saved.');
            load();
        } catch (error) {
            if (error?.name !== 'AbortError') status(viewerLine, error.message || 'The provider did not return a picture.', 'error');
        } finally {
            providerButtons.forEach(other => { other.disabled = false; });
        }
    }));

    // Animate (R13e): one OpenRouter and one Replicate call per press, after the confirm.
    $('[data-animate-run]').addEventListener('click', async () => {
        if (!open || !window.confirm('Animate sends this picture to OpenRouter and Replicate and is billed to both accounts. It can take several minutes. Continue?')) return;
        providerButtons.forEach(other => { other.disabled = true; });
        status(viewerLine, 'Animate: waiting for the providers. This can take several minutes…');
        try {
            const result = await post('animate', {path: open.path, hint: $('[data-animate-hint]').value.slice(0, 1000)});
            status(viewerLine, 'Saved as ' + result.path + '.');
            toast('New video saved.');
            load();
        } catch (error) {
            if (error?.name !== 'AbortError') status(viewerLine, error.message || 'The providers did not return a video.', 'error');
        } finally {
            providerButtons.forEach(other => { other.disabled = false; });
        }
    });

    $('[data-upload]').addEventListener('change', async event => {
        const file = event.target.files[0];
        event.target.value = '';
        if (!file) return;
        if (!/\.(jpe?g|png)$/i.test(file.name)) { toast('Only JPG and PNG pictures can be uploaded.', {kind: 'error'}); return; }
        if (file.size > 20 * 1024 * 1024) { toast('The picture must be at most 20 MB.', {kind: 'error'}); return; }
        const form = new FormData();
        form.append('csrf_token', csrf);
        form.append('picture', file);
        status(line, 'Uploading ' + file.name + '…');
        try {
            const response = await fetch(url.root('/gallery/upload'), {method: 'POST', body: form, credentials: 'same-origin', cache: 'no-store', signal,
                headers: {Accept: 'application/json', 'X-Synth-Request': api.EDIT}});
            const data = await response.json().catch(() => null);
            if (!response.ok || !data?.ok) throw new Error(data?.error || 'The picture could not be uploaded.');
            toast('Uploaded.');
            load();
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message, 'error');
        }
    });
    $('[data-refresh]').addEventListener('click', load);
    load();
});
