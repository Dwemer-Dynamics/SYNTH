/**
 * PipVision (templates/roleplay-pipvision.twig): the Gallery and Descriptions views of CHIM's Soulgaze page.
 *
 * Gallery: one grid of PipVision captures (GET /api/v1/roleplay/pipvision), the player's portrait captures
 * (GET /api/v1/player/portrait) and the image gallery's files (GET /api/v1/gallery/files), newest first, filtered in the
 * page by source and text. A capture's description and flags go through PATCH /api/v1/edit/pipvision/{id} (a native
 * capture's description is never sent), its actions through POST …/{id}/portrait|appearance|place-look and Delete through
 * DELETE. Use as player portrait sends PATCH /api/v1/player/portrait {selected, revision}. A gallery file's NPC portrait is
 * POST /api/v1/npcs/{id}/picture; upload, delete, Reimagine and Animate are POST /api/v1/gallery/*, which take the session
 * token. The NPC is picked by name from GET /api/v1/edit/npc. ?portrait_for=<npc id>&npc=<name> opens the portrait picker.
 *
 * Descriptions (?view=looks): GET /api/v1/roleplay/looks, and What NPCs See from GET
 * /api/v1/roleplay/perception. Edit and Lock send PATCH /api/v1/edit/looks/{id} {authored, locked, expected}, Forget
 * POST …/{id}/forget and Delete DELETE …/{id}.
 */
SynthUi.page('roleplay-pipvision', ctx => {
    'use strict';
    const {root, h, api, signal, url, toast} = ctx;
    const csrf = root.dataset.csrf || '';
    // Pictures are served below the application root (media.php/… or data/pictures/gallery/…), one level above /ui.
    const appBase = String(root.dataset.uiBase ?? '').replace(/\/ui\/?$/, '');
    const GALLERY_PREFIX = 'data/pictures/gallery/';
    const PAGE = 60;
    const UPLOAD_MAX = 20 * 1024 * 1024;
    const params = new URLSearchParams(window.location.search);
    const when = value => SynthUi.formatLocalTime(value);
    const report = (node, text) => {
        node.textContent = text || '';
        node.hidden = !text;
    };
    const failed = error => error?.name !== 'AbortError';

    // Gallery / Descriptions switch; the choice is kept in the address so a reload stays on it.
    let looksLoaded = false;
    const showView = (view, push) => {
        root.querySelectorAll('[data-pv-view]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.pvView === view)));
        root.querySelectorAll('[data-pv-panel]').forEach(panel => { panel.hidden = panel.dataset.pvPanel !== view; });
        if (push) history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'pipvision', view: view === 'looks' ? 'looks' : ''}));
        if (view === 'looks' && !looksLoaded) {
            looksLoaded = true;
            loadLooks();
            loadPerception();
        }
    };
    root.querySelectorAll('[data-pv-view]').forEach(button => button.addEventListener('click', () => showView(button.dataset.pvView, true)));

    // ---- Gallery ----
    const gallery = root.querySelector('[data-pv-gallery]');
    const grid = gallery.querySelector('[data-pv-grid]');
    const empty = gallery.querySelector('[data-pv-empty]');
    const loading = gallery.querySelector('[data-pv-loading]');
    const more = gallery.querySelector('[data-pv-more]');
    const alertBox = gallery.querySelector('[data-pv-alert]');
    const viewer = gallery.querySelector('[data-pv-viewer]');
    const viewerStatus = viewer.querySelector('[data-pv-viewer-status]');
    const description = viewer.querySelector('[data-pv-description]');
    const npcInput = viewer.querySelector('[data-pv-npc]');
    const npcList = viewer.querySelector('[data-pv-npc-list]');
    const toolSelect = viewer.querySelector('[data-pv-tool]');
    const LABELS = {player: 'Player portrait', actor: 'Portrait', location: 'Place', scene: 'Scene', upload: 'Upload', tools: 'Reimagined', video: 'Animated', other: 'Picture'};
    const TOOLS = {gpt: 'GPT Reimagine', replicate: 'Replicate Reimagine', openrouter: 'OpenRouter Reimagine', comfyui: 'Local ComfyUI', animate: 'Animate'};
    const traitsBox = viewer.querySelector('[data-pv-traits]');
    const TRAITS_KEY = 'synth.pipvision.readTraits';
    if (traitsBox) {
        try { traitsBox.checked = window.localStorage.getItem(TRAITS_KEY) === '1'; } catch {}
        traitsBox.addEventListener('change', () => {
            try { window.localStorage.setItem(TRAITS_KEY, traitsBox.checked ? '1' : '0'); } catch {}
        });
    }

    let entries = [];
    let shown = [];
    let limit = PAGE;
    let source = '';
    let query = '';
    let current = -1;
    let player = null;
    let pickFor = /^[1-9][0-9]{0,9}$/.test(params.get('portrait_for') || '') ? params.get('portrait_for') : null;
    const pickName = (params.get('npc') || '').slice(0, 128);

    const megabytes = bytes => bytes >= 1073741824 ? Number((bytes / 1073741824).toFixed(1)) + ' GB'
        : !bytes ? '0 MB' : (bytes / 1048576).toFixed(bytes < 10485760 ? 1 : 0) + ' MB';
    const fileUrl = path => appBase + '/' + GALLERY_PREFIX + path.split('/').map(encodeURIComponent).join('/');

    // One shape for captures and gallery files: what the grid, the filters and the viewer need.
    const fromCapture = capture => {
        const legacy = capture.image?.startsWith(GALLERY_PREFIX) ? capture.image.slice(GALLERY_PREFIX.length) : null;
        return {
            key: 'c' + capture.id, capture, path: legacy, video: false,
            src: capture.image ? appBase + '/' + capture.image : '',
            kind: capture.subject_type === 'actor' || capture.subject_type === 'location' ? capture.subject_type : 'scene',
            title: capture.subject_name || capture.location_name || 'Scene',
            time: Date.parse(String(capture.captured_at).replace(' ', 'T')) || 0,
            text: [capture.subject_name, capture.location_name, capture.worldspace_name, capture.description].join('\n').toLowerCase(),
        };
    };
    const fromFile = file => {
        const kind = file.path.startsWith('uploads/') ? 'upload' : file.type === 'mp4' ? 'video'
            : /^image_[a-z]+_/.test(file.name) ? 'tools' : 'other';
        return {key: 'f' + file.path, file, path: file.path, video: file.type === 'mp4', src: fileUrl(file.path), kind,
            title: file.name, time: file.modified * 1000, text: file.path.toLowerCase()};
    };
    const isPlayer = entry => !!entry.capture && !!player?.items?.some(row => String(row.id) === String(entry.capture.id));
    const matchesSource = entry => source === '' ? true
        : source === 'captures' ? !!entry.capture
        : source === 'player' ? isPlayer(entry)
        : source === 'tools' ? entry.kind === 'tools' || (entry.video && !entry.path.startsWith('uploads/'))
        : source === 'video' ? entry.video : entry.kind === source;

    const renderCard = (entry, index) => {
        const label = isPlayer(entry) ? LABELS.player : LABELS[entry.kind];
        const media = !entry.src ? h('span', {class: 'pv-missing', text: entry.capture ? 'Picture not saved' : 'Picture unavailable'})
            : entry.video ? h('video', {src: entry.src, muted: true, loop: true, preload: 'metadata', playsinline: true})
            : h('img', {src: entry.src, alt: '', loading: 'lazy', decoding: 'async'});
        const button = h('button', {type: 'button', class: 'pv-thumb', 'aria-label': 'Open ' + entry.title}, media);
        if (entry.video) {
            button.addEventListener('mouseenter', () => media.play().catch(() => {}));
            button.addEventListener('mouseleave', () => { media.pause(); media.currentTime = 0; });
        }
        button.addEventListener('click', () => (pickFor ? choosePortrait(entry) : openViewer(index)));
        return h('li', {class: 'pv-card' + (entry.kind === 'actor' || isPlayer(entry) ? ' pv-portrait' : '') + (entry.capture?.locked ? ' is-locked' : '')},
            button,
            h('div', {class: 'pv-caption'},
                h('span', {class: 'pv-kind', text: label}),
                h('b', {class: 'pv-name', text: entry.title}),
                entry.capture?.locked ? h('span', {class: 'pv-badge', text: 'Locked'}) : null,
                entry.capture && !entry.capture.active ? h('span', {class: 'pv-badge pv-badge-plain', text: 'Not in prompts'}) : null,
                player?.selected && entry.capture && String(entry.capture.id) === String(player.selected) ? h('span', {class: 'pv-badge', text: 'Player portrait'}) : null));
    };

    const render = () => {
        shown = entries.filter(entry => matchesSource(entry) && (!query || entry.text.includes(query) || entry.title.toLowerCase().includes(query)));
        grid.replaceChildren(...shown.slice(0, limit).map(renderCard));
        grid.hidden = shown.length === 0;
        empty.hidden = shown.length !== 0;
        empty.textContent = source || query ? 'Nothing matches.' : 'The gallery is empty. Use PipVision in game, or upload a picture.';
        more.hidden = shown.length <= limit;
    };

    const load = async () => {
        report(alertBox, '');
        const [captures, files, portrait] = await Promise.allSettled([
            api.json(url.root('/roleplay/pipvision'), {signal}),
            api.json(url.root('/gallery/files'), {signal}),
            api.json(url.root('/player/portrait'), {signal}),
        ]);
        if (signal.aborted) return;
        const errors = [captures, files].filter(result => result.status === 'rejected' && failed(result.reason)).map(result => result.reason.message);
        player = portrait.status === 'fulfilled' ? portrait.value.portrait : null;
        const captureList = captures.status === 'fulfilled' ? captures.value.items ?? [] : [];
        const fileList = files.status === 'fulfilled' ? files.value.items ?? [] : [];
        const capturePaths = new Set();
        const next = captureList.map(capture => {
            const entry = fromCapture(capture);
            if (entry.path) capturePaths.add(entry.path);
            return entry;
        });
        // A legacy capture's picture is a gallery file too; it shows once, as the capture.
        next.push(...fileList.filter(file => !capturePaths.has(file.path)).map(fromFile));
        entries = next.sort((a, b) => b.time - a.time);
        const bytes = fileList.reduce((sum, file) => sum + (file.size || 0), 0);
        const usage = gallery.querySelector('[data-pv-usage]');
        // The server's total also counts the captures' pictures and is the one the size limit is checked against.
        const space = (captures.status === 'fulfilled' && captures.value.usage) || {used_bytes: bytes, limit_bytes: 0, keep: true};
        const full = space.limit_bytes > 0 && space.used_bytes >= space.limit_bytes;
        usage.textContent = fileList.length + (fileList.length === 1 ? ' file · ' : ' files · ')
            + (captureList.length ? captureList.length + (captureList.length === 1 ? ' capture · ' : ' captures · ') : '')
            + megabytes(space.used_bytes) + (space.limit_bytes ? ' of ' + megabytes(space.limit_bytes) : '') + ' used'
            + (space.keep ? '' : ' · new captures are not saved');
        const fullNote = gallery.querySelector('[data-pv-full]');
        fullNote.hidden = !full;
        if (full) {
            fullNote.replaceChildren('The gallery is full. New captures are described but their pictures are not saved, and uploads and tools are off. '
                + 'Nothing already here is deleted. Delete pictures, or raise Gallery Size Limit in ',
            h('a', {href: url.ui('/configuration', {tab: 'settings', settings_tab: 'world'}), text: 'Settings → World & Lore'}), '.');
        }
        loading.hidden = true;
        if (errors.length) report(alertBox, errors.join(' '));
        render();
    };
    const reload = async keepKey => {
        await load();
        if (!viewer.open) return;
        const index = shown.findIndex(entry => entry.key === keepKey);
        if (index >= 0) openViewer(index);
        else viewer.close();
    };

    const entry = () => shown[current];
    const say = text => { viewerStatus.textContent = text || ''; };

    const setBusy = on => {
        viewer.querySelectorAll('button, select, textarea, input').forEach(control => { control.disabled = on; });
        viewer.querySelector('[data-pv-close]').disabled = false;
        const it = entry();
        if (on || !it) return;
        const picture = !!it.src && !it.video;
        description.readOnly = !!it.capture?.native;
        viewer.querySelector('[data-pv-save]').disabled = !!it.capture?.native;
        viewer.querySelector('[data-pv-player]').disabled = !picture || !player?.playthrough;
        const copyBtn = viewer.querySelector('[data-pv-copy-player]');
        if (copyBtn) {
            copyBtn.hidden = !it.capture || !picture;
            copyBtn.disabled = !it.capture || !picture;
        }
        viewer.querySelector('[data-pv-portrait]').disabled = !picture;
        viewer.querySelector('[data-pv-appearance]').disabled = !picture;
        viewer.querySelector('[data-pv-place]').disabled = !it.capture;
        // Reimagine and Animate work on BOTH gallery files and saved PipVision captures.
        const toolable = picture && ((!!it.path && /\.(jpe?g|png|webp)$/i.test(it.path)) || !!it.capture);
        toolSelect.disabled = !toolable;
        viewer.querySelector('[data-pv-run]').disabled = !toolable;
        toolSelect.title = toolable ? '' : 'Only JPEG, PNG and WebP pictures can go to the tools.';
        if (traitsBox) traitsBox.disabled = !toolable || toolSelect.value === 'animate';
        viewer.querySelector('[data-pv-prev]').disabled = current <= 0;
        viewer.querySelector('[data-pv-next]').disabled = current >= shown.length - 1;
    };
    toolSelect.addEventListener('change', () => {
        if (traitsBox) traitsBox.disabled = toolSelect.disabled || toolSelect.value === 'animate';
    });

    const openViewer = index => {
        current = index;
        const it = entry();
        const media = viewer.querySelector('[data-pv-media]');
        media.replaceChildren(!it.src ? h('span', {class: 'pv-missing', text: it.capture ? 'Picture not saved' : 'Picture unavailable'})
            : it.video ? h('video', {src: it.src, controls: true, autoplay: true, loop: true})
            : h('img', {src: it.src, alt: it.capture?.description || it.title}));
        viewer.querySelector('[data-pv-title]').textContent = it.title;
        const capture = it.capture;
        const meta = [isPlayer(it) ? LABELS.player : LABELS[it.kind], when(capture ? capture.captured_at : it.file.modified)];
        if (capture) {
            const where = [capture.worldspace_name, capture.location_name].filter(Boolean).join(' / ');
            if (where && where !== it.title) meta.push(where);
            const service = [capture.provider, capture.model].filter(Boolean).join(' / ');
            if (service) meta.push(service);
        } else {
            meta.push(megabytes(it.file.size));
        }
        viewer.querySelector('[data-pv-meta]').textContent = meta.filter(Boolean).join(' · ');
        viewer.querySelector('[data-pv-capture-only]').hidden = !capture;
        if (capture) {
            description.value = capture.description;
            viewer.querySelector('[data-pv-native]').hidden = !capture.native;
            viewer.querySelector('[data-pv-locked]').checked = capture.locked;
            viewer.querySelector('[data-pv-active]').checked = capture.active;
            if (capture.subject_type === 'actor' && !npcInput.value) npcInput.value = capture.subject_name;
        }
        viewer.querySelector('[data-pv-saved]').textContent = '';
        const labels = [];
        const isCurrentPlayer = (capture && ((player?.selected && String(capture.id) === String(player.selected))
            || (!player?.pinned && player?.auto_capture_row && String(capture.id) === String(player.auto_capture_row))))
            || (!capture && player?.selected_file && it.path === player.selected_file);
        if (isCurrentPlayer) labels.push('Player portrait of this playthrough');
        if (Array.isArray(capture?.portrait_of) && capture.portrait_of.length) {
            labels.push('Portrait of ' + capture.portrait_of.map(npc => npc.name).join(', '));
        }
        viewer.querySelector('[data-pv-portraits]').textContent = labels.join(' · ');
        const open = viewer.querySelector('[data-pv-open]');
        const download = viewer.querySelector('[data-pv-download]');
        open.hidden = download.hidden = !it.src;
        open.href = download.href = it.src || '#';
        say('');
        setBusy(false);
        if (!viewer.open) viewer.showModal();
    };

    viewer.querySelector('[data-pv-close]').addEventListener('click', () => viewer.close());
    viewer.querySelector('[data-pv-prev]').addEventListener('click', () => { if (current > 0) openViewer(current - 1); });
    viewer.querySelector('[data-pv-next]').addEventListener('click', () => { if (current < shown.length - 1) openViewer(current + 1); });
    viewer.addEventListener('keydown', event => {
        if (event.target.matches('textarea, input, select')) return;
        if (event.key === 'ArrowLeft' && current > 0) openViewer(current - 1);
        if (event.key === 'ArrowRight' && current < shown.length - 1) openViewer(current + 1);
    });
    viewer.querySelector('[data-pv-media]').addEventListener('click', () => { if (entry()?.src) window.open(entry().src, '_blank', 'noopener'); });

    // A capture write: PATCH the changes and keep them on the entry.
    const patchCapture = async (it, changes, done) => {
        setBusy(true);
        try {
            await api.json(url.edit('/pipvision/' + it.capture.id), {method: 'PATCH', body: changes, purpose: api.EDIT, signal});
            Object.assign(it.capture, changes);
            render();
            if (entry() === it) done();
        } catch (error) {
            if (failed(error)) say(error.message || 'The capture could not be saved.');
        } finally {
            if (entry() === it) {
                viewer.querySelector('[data-pv-locked]').checked = it.capture.locked;
                viewer.querySelector('[data-pv-active]').checked = it.capture.active;
                setBusy(false);
            }
        }
    };
    viewer.querySelector('[data-pv-save]').addEventListener('click', () => {
        const it = entry();
        if (!it?.capture || it.capture.native) return;
        patchCapture(it, {description: description.value}, () => { viewer.querySelector('[data-pv-saved]').textContent = 'Saved.'; });
    });
    for (const flag of ['locked', 'active']) {
        const box = viewer.querySelector('[data-pv-' + flag + ']');
        box.addEventListener('change', () => {
            const it = entry();
            if (it?.capture) patchCapture(it, {[flag]: box.checked}, () => say(flag === 'locked'
                ? (box.checked ? 'Kept as this place\'s description.' : 'No longer kept as this place\'s description.')
                : (box.checked ? 'Used in prompts.' : 'Left out of prompts.')));
        });
    }

    viewer.querySelector('[data-pv-player]').addEventListener('click', async () => {
        const it = entry();
        if (!it || !it.src || it.video || !player?.playthrough) return;
        if (!window.confirm('Use this picture as the player\'s portrait in the loaded playthrough?')) return;
        setBusy(true);
        try {
            const body = it.capture
                ? {action: 'choose', capture_id: String(it.capture.id), playthrough_id: player.playthrough}
                : {action: 'choose', file_path: it.path, playthrough_id: player.playthrough};
            const answer = await api.json(url.root('/player/portrait'), {method: 'POST', purpose: api.EDIT, signal, body});
            player = answer.portrait;
            render();
            if (entry() === it) openViewer(current);
            say('Player portrait selected.');
        } catch (error) {
            if (failed(error)) say(error.message || 'The player portrait could not be changed.');
            setBusy(false);
        }
    });

    viewer.querySelector('[data-pv-copy-player]')?.addEventListener('click', async () => {
        const it = entry();
        if (!it?.capture) return;
        setBusy(true);
        say('Saving a copy to the gallery…');
        try {
            const result = await galleryPost('copy-capture', {capture_id: String(it.capture.id)});
            await reload('f' + result.path);
            say('Saved a permanent copy in the gallery.');
        } catch (error) {
            if (failed(error)) say(error.message || 'The copy could not be saved.');
            setBusy(false);
        }
    });

    // NPC suggestions for Use as NPC portrait and Describe appearance, from the NPC list.
    const npcIds = new Map();
    let npcTimer = null;
    const findNpcs = async text => {
        const query2 = new URLSearchParams({limit: '20', offset: '0', order: 'npc_name'});
        if (text) query2.set('q', text);
        const found = (await api.json(url.edit('/npc') + '?' + query2.toString(), {signal})).items ?? [];
        for (const npc of found) npcIds.set(String(npc.npc_name).toLowerCase(), Number(npc.id));
        npcList.replaceChildren(...found.map(npc => h('option', {value: npc.npc_name})));
    };
    npcInput.addEventListener('input', () => {
        clearTimeout(npcTimer);
        const text = npcInput.value.trim().slice(0, 128);
        if (text.length < 2) return;
        npcTimer = setTimeout(() => findNpcs(text).catch(() => {}), 200);
    });
    const chosenNpc = async () => {
        const name = npcInput.value.trim();
        if (name && !npcIds.has(name.toLowerCase())) await findNpcs(name).catch(() => {});
        const id = npcIds.get(name.toLowerCase());
        if (!id) {
            say('Pick an NPC from the suggestions first.');
            return null;
        }
        return {id, name};
    };

    // Use as NPC portrait: a capture is cropped by the PipVision action; a gallery file is copied by the NPCs page's route.
    const setPortrait = (it, npcId) => it.capture
        ? api.json(url.edit('/pipvision/' + it.capture.id + '/portrait'), {method: 'POST', body: {npc_id: npcId}, purpose: api.EDIT, signal})
        : api.json(url.root('/npcs/' + npcId + '/picture'), {method: 'POST', body: {csrf_token: csrf, source: it.path}, purpose: api.EDIT, signal});
    viewer.querySelector('[data-pv-portrait]').addEventListener('click', async () => {
        const it = entry();
        const npc = it && await chosenNpc();
        if (!npc || entry() !== it) return;
        setBusy(true);
        say('Making the portrait…');
        try {
            await setPortrait(it, npc.id);
            say('This is now ' + npc.name + '’s portrait.');
        } catch (error) {
            if (failed(error)) say(error.message || 'The portrait could not be set.');
        } finally {
            if (entry() === it) setBusy(false);
        }
    });

    viewer.querySelector('[data-pv-appearance]').addEventListener('click', async () => {
        const it = entry();
        const npc = it && it.src && !it.video && await chosenNpc();
        if (!npc || entry() !== it) return;
        if (!window.confirm('Send this picture to your vision connector once to describe ' + npc.name + '’s appearance? This may be a paid call.')) return;
        setBusy(true);
        say('Asking the vision connector…');
        try {
            const answer = it.capture
                ? await api.json(url.edit('/pipvision/' + it.capture.id + '/appearance'), {method: 'POST', body: {npc_id: npc.id}, purpose: api.EDIT, signal})
                : await galleryPost('appearance', {path: it.path, npc_id: npc.id});
            looksLoaded = false;
            if (entry() === it) say((answer.stored ? 'Saved ' + npc.name + '’s description: ' : npc.name + '’s description is locked. The new text was not saved: ') + (answer.description ?? ''));
        } catch (error) {
            if (failed(error)) say(error.message || 'The appearance could not be described.');
        } finally {
            if (entry() === it) setBusy(false);
        }
    });

    viewer.querySelector('[data-pv-place]').addEventListener('click', async () => {
        const it = entry();
        if (!it?.capture || !window.confirm('Store this as the description of ' + (it.capture.location_name || 'this place') + ' and lock it across saves?')) return;
        setBusy(true);
        try {
            await api.json(url.edit('/pipvision/' + it.capture.id + '/place-look'), {method: 'POST', body: {}, purpose: api.EDIT, signal});
            it.capture.locked = true;
            looksLoaded = false;
            render();
            if (entry() === it) {
                viewer.querySelector('[data-pv-locked]').checked = true;
                say('Stored and locked as the description of ' + (it.capture.location_name || 'this place') + '. See Descriptions.');
            }
        } catch (error) {
            if (failed(error)) say(error.message || 'The description could not be stored.');
        } finally {
            if (entry() === it) setBusy(false);
        }
    });

    const galleryPost = (path, body) => api.json(url.root('/gallery/' + path), {method: 'POST', purpose: api.EDIT, body: {...body, csrf_token: csrf}, signal});

    viewer.querySelector('[data-pv-run]').addEventListener('click', async () => {
        const it = entry();
        const tool = toolSelect.value;
        if (!it || (!it.path && !it.capture)) return;
        if (!TOOLS[tool]) { say('Choose a tool first.'); return; }
        const readTraits = tool !== 'animate' && !!traitsBox?.checked && !traitsBox.disabled;
        const notice = tool === 'animate'
            ? 'Animate sends this picture to OpenRouter and Replicate and is billed to both keys. It can take several minutes.'
            : tool === 'comfyui'
                ? 'Local ComfyUI runs on http://127.0.0.1:8188 on this server.'
                : TOOLS[tool] + ' sends this picture to ' + toolSelect.selectedOptions[0].textContent.replace(/ Reimagine.*$/, '') + ' and is billed to your key.';
        const traitsNotice = readTraits ? ' Its distinctive traits are read first with your vision connector (one more call).' : '';
        if (!window.confirm(notice + traitsNotice + ' The result is added to the gallery. Continue?')) return;
        const hint = window.prompt('Anything to add for the tool? (optional)', '');
        if (hint === null) return;
        setBusy(true);
        say((readTraits ? 'Reading traits, then running ' : 'Running ') + TOOLS[tool] + '… this can take a few minutes.');
        try {
            const payload = {hint: hint.slice(0, 1000)};
            if (it.path) payload.path = it.path;
            else payload.capture_id = String(it.capture.id);
            if (tool !== 'animate') payload.traits = readTraits;
            const result = await galleryPost(tool === 'animate' ? 'animate' : 'reimagine/' + tool, payload);
            source = '';
            gallery.querySelectorAll('[data-pv-source]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.pvSource === '')));
            await reload('f' + result.path);
            say('Done: the result was added to the gallery.'
                + (readTraits ? (result.traits ? ' Traits kept: ' + result.traits : ' No distinctive traits were found.') : ''));
        } catch (error) {
            if (failed(error)) say(error.message || 'The tool did not return a result.');
            setBusy(false);
        }
    });

    viewer.querySelector('[data-pv-delete]').addEventListener('click', async () => {
        const it = entry();
        if (!it || !window.confirm(it.capture ? 'Delete this capture across saves? NPCs stop seeing it. This cannot be undone.'
            : 'Delete this ' + (it.video ? 'video' : 'picture') + ' for good? There is no recycle bin. NPCs that use it as a portrait keep their own copy.')) return;
        setBusy(true);
        try {
            if (it.capture) await api.json(url.edit('/pipvision/' + it.capture.id), {method: 'DELETE', purpose: api.EDIT, signal});
            else await galleryPost('delete', {path: it.path});
            viewer.close();
            toast('Deleted.');
            await load();
        } catch (error) {
            if (failed(error)) say(error.message || 'It could not be deleted.');
            setBusy(false);
        }
    });

    // The portrait picker opened for an NPC: one click makes the picture that NPC's portrait.
    const picker = gallery.querySelector('[data-pv-picker]');
    const choosePortrait = async it => {
        if (!it.src || it.video) { report(alertBox, 'A video cannot be a portrait.'); return; }
        try {
            await setPortrait(it, Number(pickFor));
            picker.textContent = 'Portrait set for ' + (pickName || 'the NPC') + '.';
            pickFor = null;
        } catch (error) {
            if (failed(error)) report(alertBox, error.message || 'The portrait could not be set.');
        }
    };
    if (pickFor) {
        picker.hidden = false;
        picker.textContent = 'Choose a picture to be the portrait of ' + (pickName || 'this NPC') + '.';
    }

    // Uploads: JPEG or PNG, at most 20 MB each, one multipart POST per file with the session token.
    gallery.querySelector('[data-pv-upload]').addEventListener('change', async event => {
        const files = [...(event.target.files || [])];
        event.target.value = '';
        try {
            for (const file of files) {
                if (!/\.(jpe?g|png)$/i.test(file.name)) throw new Error(file.name + ': only JPG and PNG pictures can be uploaded.');
                if (file.size > UPLOAD_MAX) throw new Error(file.name + ': the picture must be at most 20 MB.');
                report(alertBox, 'Uploading ' + file.name + '…');
                const form = new FormData();
                form.append('csrf_token', csrf);
                form.append('picture', file);
                const response = await fetch(url.root('/gallery/upload'), {method: 'POST', body: form, credentials: 'same-origin', cache: 'no-store', signal,
                    headers: {Accept: 'application/json', 'X-Synth-Request': api.EDIT}});
                const data = await response.json().catch(() => null);
                if (!response.ok || !data?.ok) throw new Error(data?.error || file.name + ' could not be uploaded.');
            }
            report(alertBox, '');
        } catch (error) {
            if (failed(error)) report(alertBox, error.message);
        }
        if (!signal.aborted) load();
    });

    gallery.querySelectorAll('[data-pv-source]').forEach(button => button.addEventListener('click', () => {
        source = button.dataset.pvSource;
        gallery.querySelectorAll('[data-pv-source]').forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        limit = PAGE;
        render();
    }));
    gallery.querySelector('[data-pv-search]').addEventListener('input', event => {
        query = event.target.value.trim().toLowerCase();
        limit = PAGE;
        render();
    });
    more.addEventListener('click', () => {
        limit += PAGE;
        render();
    });

    // ---- Descriptions: the stored looks of NPCs (one playthrough) and places (every playthrough) ----
    const looksRoot = root.querySelector('[data-pv-looks]');
    const list = looksRoot.querySelector('[data-pv-list]');
    const looksEmpty = looksRoot.querySelector('[data-pv-empty]');
    const looksLoading = looksRoot.querySelector('[data-pv-loading]');
    const looksAlert = looksRoot.querySelector('[data-pv-alert]');
    let looks = [];
    let kind = 'all';
    let looksQuery = '';

    const renderLooks = () => {
        const visible = looks.filter(item => (kind === 'all' || item.kind === kind) && (!looksQuery
            || [item.name, item.worldspace, item.description, item.authored].some(text => String(text ?? '').toLowerCase().includes(looksQuery))));
        list.replaceChildren(...visible.map(renderLook));
        list.hidden = visible.length === 0;
        looksEmpty.hidden = visible.length !== 0;
        looksEmpty.textContent = looks.length === 0
            ? 'No descriptions are stored yet. Use PipVision in game, or Describe appearance on a capture.'
            : 'No descriptions match.';
    };
    const loadLooks = async () => {
        try {
            const data = await api.json(url.root('/roleplay/looks'), {signal});
            looks = data.items ?? [];
            const badge = looksRoot.querySelector('[data-pv-vision]');
            if (badge && data.vision) {
                const on = [];
                if (data.vision.places_enabled) on.push('Places');
                if (data.vision.npcs_enabled) on.push('NPCs');
                badge.textContent = on.length ? 'Background Vision: ' + on.join(' & ') + ' on' : 'Background Vision: off';
            }
            looksLoading.hidden = true;
            renderLooks();
        } catch (error) {
            looksLoading.hidden = true;
            if (failed(error)) report(looksAlert, error.message || 'Descriptions could not be read.');
        }
    };
    // What each NPC last had in front of its eyes: the stored scans, read-only.
    const loadPerception = async () => {
        const scans = looksRoot.querySelector('[data-pv-perception]');
        const none = looksRoot.querySelector('[data-pv-perception-empty]');
        try {
            const data = await api.json(url.root('/roleplay/perception'), {signal});
            scans.replaceChildren(...data.items.map(item => h('li', {class: 'pv-item'},
                h('div', {class: 'pv-item-head'},
                    h('span', {class: 'pv-kind', text: 'NPC'}),
                    h('b', {class: 'pv-name', text: item.name}),
                    h('span', {class: 'pv-meta', text: when(item.scanned_at)})),
                h('p', {class: 'pv-text' + (item.lines.length ? '' : ' is-empty'), text: item.lines.join('\n') || 'Nothing in sight.'}),
                item.partial ? h('p', {class: 'pv-meta', text: 'Not everything in sight was listed.'}) : null)));
            scans.hidden = data.items.length === 0;
            none.hidden = data.enabled && data.items.length !== 0;
            none.textContent = data.enabled ? 'No scans yet.' : 'NPC Sight is turned off in Settings → Context & Memory.';
        } catch (error) {
            if (failed(error)) none.textContent = 'Scans could not be read.';
        }
    };
    const busy = (buttons, on) => buttons.forEach(button => { button.disabled = on; });
    const lookWrite = async (path, options, buttons) => {
        report(looksAlert, '');
        busy(buttons, true);
        try {
            await api.json(url.edit('/looks/' + path), {...options, purpose: api.EDIT, signal});
            await loadLooks();
            return true;
        } catch (error) {
            if (failed(error)) {
                report(looksAlert, error.status === 409 ? 'This description changed in the meantime; the list was reloaded. Check it and try again.' : error.message);
                if (error.status === 409) loadLooks();
            }
            busy(buttons, false);
            return false;
        }
    };
    const saveLook = (item, authored, locked, buttons) => lookWrite(String(item.id),
        {method: 'PATCH', body: {authored: authored || null, locked, expected: item.updated_at}}, buttons);

    function renderLook(item) {
        const shownText = item.authored?.trim() ? item.authored : item.description;
        const edit = h('button', {type: 'button', text: 'Edit'});
        const lock = h('button', {type: 'button', text: item.locked ? 'Unlock' : 'Lock',
            title: item.locked ? 'Let new captures change this description again' : 'Keep this description: new captures will not change it'});
        const forget = h('button', {type: 'button', text: 'Forget description', disabled: item.locked || !item.description,
            title: 'Drop the text described from a capture, so the next capture describes it again'});
        const remove = h('button', {type: 'button', class: 'btn-danger', text: 'Delete', title: 'Delete this description, including your text'});
        const buttons = [edit, lock, forget, remove];
        const meta = item.kind === 'npc' ? (item.worn ? 'Seen wearing ' + item.worn : '') : item.worldspace;
        const li = h('li', {class: 'pv-item' + (item.locked ? ' is-locked' : '')},
            h('div', {class: 'pv-item-head'},
                h('span', {class: 'pv-kind', text: item.kind === 'npc' ? 'NPC' : 'Place'}),
                h('b', {class: 'pv-name', text: item.name || (item.kind === 'npc' ? 'NPC #' : 'Place #') + item.id}),
                item.locked ? h('span', {class: 'pv-badge', text: 'Locked'}) : null,
                item.authored ? h('span', {class: 'pv-badge pv-badge-plain', text: 'Authored'}) : null),
            h('p', {class: 'pv-text' + (shownText ? '' : ' is-empty'), text: shownText || 'No text yet.'}),
            item.authored && item.description
                ? h('details', {class: 'pv-described'}, h('summary', {text: 'Described from a capture' + (item.described_at ? ' · ' + when(item.described_at) : '')}), h('p', {class: 'pv-text', text: item.description}))
                : item.described_at ? h('p', {class: 'pv-meta', text: 'Described ' + when(item.described_at)}) : null,
            meta ? h('p', {class: 'pv-meta', text: meta}) : null,
            h('div', {class: 'pv-actions'}, ...buttons));
        lock.addEventListener('click', () => saveLook(item, item.authored, !item.locked, buttons));
        forget.addEventListener('click', () => {
            if (window.confirm('Forget the description of ' + (item.name || 'this subject') + '? The next capture describes it again.')) {
                lookWrite(item.id + '/forget', {method: 'POST', body: {}}, buttons);
            }
        });
        remove.addEventListener('click', () => {
            if (window.confirm('Delete this description, including your text? This cannot be undone.')) lookWrite(String(item.id), {method: 'DELETE'}, buttons);
        });
        edit.addEventListener('click', () => openEditor(li, item));
        return li;
    }

    const openEditor = (li, item) => {
        if (li.querySelector('.pv-editor')) return;
        const area = h('textarea', {rows: 4, maxlength: 12000});
        area.value = item.authored || item.description || '';
        const check = h('input', {type: 'checkbox'});
        check.checked = item.locked || !item.authored;
        const submit = h('button', {type: 'submit', class: 'btn-primary', text: 'Save'});
        const cancel = h('button', {type: 'button', text: 'Cancel'});
        const form = h('form', {class: 'pv-editor'},
            h('label', {}, 'Authored description (shown in prompts instead of the described text; empty uses the described text)', area),
            h('label', {class: 'pv-check'}, check, ' Lock, so captures do not change it'),
            h('div', {class: 'pv-actions'}, submit, cancel));
        li.append(form);
        area.focus();
        cancel.addEventListener('click', () => form.remove());
        form.addEventListener('submit', event => {
            event.preventDefault();
            saveLook(item, area.value.trim(), check.checked, [submit, cancel]);
        });
    };

    looksRoot.querySelectorAll('[data-pv-kind]').forEach(button => button.addEventListener('click', () => {
        kind = button.dataset.pvKind;
        looksRoot.querySelectorAll('[data-pv-kind]').forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        renderLooks();
    }));
    looksRoot.querySelector('[data-pv-search]').addEventListener('input', event => {
        looksQuery = event.target.value.trim().toLowerCase();
        renderLooks();
    });

    showView(params.get('view') === 'looks' ? 'looks' : 'gallery', false);
    load();
});
