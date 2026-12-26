// Create Character (Fallout 4 in-game character creator). The master menu owns focus, the opening and the
// native bridge: send(operation, payload) posts one creator request and returns its ticket; receive() takes the reply.
function createCharacterCreator(byId, send, back) {
    'use strict';
    const panel = byId('creator-panel'), host = byId('creator-editor'), list = byId('creator-list');
    const message = byId('creator-message'), master = byId('master-modal');
    const requests = new Map();
    let open = false, selected = '', dirtyForm = null, discard = false;

    // Curated Fallout 4 Commonwealth settlements & landmarks fallback if the server omits catalog.locations.
    const FALLBACK_LOCATIONS = {
        sanctuary_hills: 'Sanctuary Hills',
        red_rocket: 'Red Rocket Truck Stop',
        abernathy_farm: 'Abernathy Farm',
        diamond_city: 'Diamond City Market',
        goodneighbor: 'Goodneighbor',
        bunker_hill: 'Bunker Hill',
        vault_81: 'Vault 81',
        covenant: 'Covenant',
        the_castle: 'The Castle',
        starlight_drive_in: 'Starlight Drive-In',
        tenpines_bluff: 'Tenpines Bluff',
        graygarden: 'Graygarden',
        oberland_station: 'Oberland Station',
        hangmans_alley: 'Hangmans Alley',
        the_slog: 'The Slog',
        finch_farm: 'Finch Farm',
        county_crossing: 'County Crossing',
        nordhagen_beach: 'Nordhagen Beach',
        taffington_boathouse: 'Taffington Boathouse',
        greentop_nursery: 'Greentop Nursery',
        sunshine_tidings: 'Sunshine Tidings Co-op',
        egret_tours_marina: 'Egret Tours Marina',
        jamaica_plain: 'Jamaica Plain',
        somerville_place: 'Somerville Place',
        warwick_homestead: 'Warwick Homestead',
        spectacle_island: 'Spectacle Island',
        kingsport_lighthouse: 'Kingsport Lighthouse'
    };

    // Full-screen preview lightbox (#creator-zoom), mounted on document.body so it sits above the scrolling menu.
    let zoomTrigger = null;
    function ensureZoomModal() {
        let viewer = byId('creator-zoom');
        if (!viewer) {
            viewer = document.createElement('div');
            viewer.id = 'creator-zoom';
            viewer.className = 'cc-zoom-backdrop';
            viewer.hidden = true;
            viewer.setAttribute('role', 'dialog');
            viewer.setAttribute('aria-modal', 'true');
            viewer.setAttribute('aria-labelledby', 'creator-zoom-title');
            viewer.innerHTML = '<div class="cc-zoom-panel"><header class="cc-zoom-head"><h3 id="creator-zoom-title">Preview</h3><button type="button" id="creator-zoom-close" aria-label="Close Preview">&times;</button></header><div class="cc-zoom-body"></div></div>';
            document.body.append(viewer);
            const dismiss = viewer.querySelector('#creator-zoom-close');
            dismiss.onclick = closeZoom;
            viewer.onmousedown = event => { if (event.target !== dismiss) event.preventDefault(); };
            viewer.onclick = event => { if (event.target === viewer) closeZoom(); };
            viewer.onkeydown = event => {
                if (event.key === 'Tab') { event.preventDefault(); dismiss.focus(); }
                if (event.key === 'Escape' || event.keyCode === 27) {
                    event.preventDefault();
                    event.stopPropagation();
                    closeZoom();
                }
            };
        }
        return viewer;
    }

    function openZoom(title, contentNode, trigger) {
        const viewer = ensureZoomModal();
        zoomTrigger = trigger || document.activeElement;
        const heading = viewer.querySelector('#creator-zoom-title');
        const body = viewer.querySelector('.cc-zoom-body');
        if (heading) heading.textContent = title || 'Preview';
        replaceContents(body, contentNode);
        viewer.hidden = false;
        viewer.querySelector('#creator-zoom-close')?.focus();
    }

    function closeZoom() {
        const viewer = byId('creator-zoom');
        if (!viewer || viewer.hidden) return;
        viewer.hidden = true;
        const body = viewer.querySelector('.cc-zoom-body');
        if (body) body.textContent = '';
        if (zoomTrigger && zoomTrigger.isConnected && !zoomTrigger.disabled) {
            zoomTrigger.focus({ preventScroll: true });
        }
        zoomTrigger = null;
    }

    // One promise per ticket. A reply for a closed or replaced opening is ignored.
    const request = (operation, payload = {}) => new Promise((resolve, reject) => {
        if (!open) {
            reject(new Error('Open this menu in a loaded game.'));
            return;
        }
        // The native menu refuses (and retires) a creator payload over 30000 bytes (32 KiB total command envelope):
        // count the payload as it travels, JSON text inside JSON, in UTF-8 bytes, with room for the envelope.
        if (new TextEncoder().encode(JSON.stringify(JSON.stringify(payload))).length > 30000) {
            reject(new Error('The character is too large.'));
            return;
        }
        const ticket = send(operation, payload);
        if (!ticket) {
            reject(new Error('SYNTH could not send the request.'));
            return;
        }
        const timeoutMs = operation === 'generate' || operation === 'spawn' ? 35000 : 20000;
        const timer = setTimeout(() => {
            requests.delete(ticket);
            reject(new Error(
                operation === 'generate'
                    ? 'Character generation timed out. Check your LLM connection and try again.'
                    : operation === 'spawn'
                        ? 'Spawn request timed out. Check saved characters or press Retry Spawn.'
                        : 'No reply from SYNTH. Check saved characters before retrying.'
            ));
        }, timeoutMs);
        requests.set(ticket, {resolve, reject, timer});
    });
    function receive(reply) {
        const pending = requests.get(reply.request);
        if (!pending) return;
        clearTimeout(pending.timer);
        requests.delete(reply.request);
        if (reply.status === 200 && reply.body && typeof reply.body === 'object') pending.resolve(reply.body);
        else pending.reject(new Error(typeof reply.body?.error === 'string' ? reply.body.error : 'SYNTH is unavailable. Check your server connection.'));
    }

    const mayLeave = () => {
        const viewer = byId('creator-zoom');
        if (viewer && !viewer.hidden) {
            closeZoom();
            return false;
        }
        if (!dirtyForm?.() || discard) return true;
        discard = true;
        message.textContent = 'Unsaved changes. Press again to discard them.';
        message.scrollIntoView({block: 'nearest'});
        return false;
    };
    function clear() {
        closeZoom();
        open = false;
        for (const pending of requests.values()) {
            clearTimeout(pending.timer);
            pending.reject(new Error('Menu closed.'));
        }
        requests.clear();
        host.textContent = '';
        message.textContent = '';
        dirtyForm = null;
        panel.hidden = true;
        master.classList.remove('creating-character');
    }
    function choose(id, imported = {}, advanced = false) {
        closeZoom();
        message.textContent = '';
        selected = list.value = String(id || '');
        discard = false;
        dirtyForm = mount(host, Number(selected), imported, advanced);
        panel.scrollTop = 0;
    }
    function start() {
        clear();
        open = true;
        master.classList.add('creating-character');
        panel.hidden = false;
        replaceContents(list, new Option('New Character', ''));
        choose(0);
        byId('creator-back').focus();
        request('list').then(({profiles}) => {
            for (const row of Array.isArray(profiles) ? profiles : []) {
                if (Array.from(list.options).some(option => option.value === String(row.character_id))) continue;
                const label = typeof row.name === 'string' && row.name.trim() ? row.name
                    : typeof row.canonical_name === 'string' && row.canonical_name.trim() ? row.canonical_name
                        : 'Character #' + row.character_id;
                const option = new Option(label, row.character_id);
                option.title = '#' + row.character_id;
                list.add(option);
            }
        }).catch(error => { if (open) message.textContent = error.message; });
    }
    list.onchange = () => {
        if (mayLeave()) choose(list.value);
        else list.value = selected;
    };
    byId('creator-back').onclick = () => {
        if (!mayLeave()) return;
        clear();
        back();
    };
    host.addEventListener('input', () => { discard = false; message.textContent = ''; });
    panel.addEventListener('keydown', event => {
        if (event.key === 'Escape' || event.keyCode === 27) {
            const viewer = byId('creator-zoom');
            if (viewer && !viewer.hidden) {
                event.preventDefault();
                event.stopPropagation();
                closeZoom();
            }
        }
    });

    // Occupation words suggest a vanilla Fallout 4 outfit; the first match that the catalog still has wins.
    const suggestions = [
        [/doctor|medic|scientist|chemist/, '0F5D80'], [/mechanic|engineer|repair/, '0B2D9F'], [/farm|settler|laborer/, '0E7475'],
        [/merchant|trader|vendor|shop/, '0DC93A'], [/reporter|journalist|writer/, '09F253'], [/guard|security|watch/, '0BAD65'],
        [/mercenary|gunner|soldier|raider/, '0B29B2'], [/scavenger|drifter|wanderer|explorer/, '02184D'],
        [/hunter|trapper|ranger/, '021842'], [/mayor|boss|noble|mob|gangster/, '0DC93B'], [/preacher|priest|atom/, '0E7474'],
        [/minute ?man|militia/, '04645B'], [/vault/, '06D7BA'], [/beggar|vagrant|prisoner/, '116F32']
    ];
    const pick = values => values[Math.floor(Math.random() * values.length)];
    const button = (label, action) => {
        const node = document.createElement('button');
        node.type = 'button';
        node.textContent = label;
        node.onclick = action;
        return node;
    };
    // Some embedded web views predate Element.replaceChildren.
    function replaceContents(element, ...nodes) {
        element.textContent = '';
        element.append(...nodes);
    }
    // An optional third value is the option's tooltip, such as an ID kept out of the visible label.
    const options = (select, pairs) => replaceContents(select, ...pairs.map(([id, label, tip]) => {
        const option = new Option(label, id);
        if (tip) option.title = tip;
        return option;
    }));
    // Fallout 4 biped slots 30-52 in BOD2 bit order; outfits overlap when they share a bit.
    const slotNames = ['Hair Top', 'Hair Long', 'Head', 'Body', 'Left Hand', 'Right Hand', 'Torso Under', 'Left Arm Under',
        'Right Arm Under', 'Left Leg Under', 'Right Leg Under', 'Torso', 'Left Arm', 'Right Arm', 'Left Leg', 'Right Leg',
        'Headband', 'Eyes', 'Beard', 'Mouth', 'Neck', 'Ring', 'Scalp'];
    const slots = mask => slotNames.filter((_, i) => mask & (1 << i)).join(', ') || 'Other Slot';
    const state = id => request('state', {id});

    // Cached/Afterglow preview image helper: accepts safe data:image/* URIs or safe local cache/images paths.
    function previewImageUri(kind, key) {
        const store = window.synthCreatorPreviews || {};
        const uri = store[kind]?.[key];
        if (typeof uri !== 'string') return '';
        if (/^data:image\/(?:jpeg|png|webp);base64,[A-Za-z0-9+/=]+$/.test(uri)) return uri;
        if (/^(?:cache|images)\/[A-Za-z0-9_./-]{1,200}\.(?:jpg|jpeg|png|webp)$/i.test(uri) && !uri.includes('..')) return uri;
        return '';
    }

    function buildPortraitVisual(faceKey, catalog, large = false) {
        const face = catalog.faces[faceKey];
        const [race, sex, preset] = face || ['Unknown', '', ''];
        const wrap = document.createElement('div');
        wrap.className = 'cc-portrait-visual' + (large ? ' is-large' : '');
        const uri = previewImageUri('faces', faceKey);
        if (uri) {
            const img = document.createElement('img');
            img.src = uri;
            img.alt = [race, sex, preset && 'Face ' + preset].filter(Boolean).join(' · ');
            img.className = 'cc-preview-img';
            wrap.append(img);
        } else {
            const badge = document.createElement('div');
            badge.className = 'cc-preview-fallback';
            const tag = document.createElement('strong');
            tag.textContent = race === 'Ghoul' ? 'GH' : (sex === 'Female' ? 'F' : 'M') + (preset || '');
            const sub = document.createElement('small');
            sub.textContent = [race, sex, preset && 'Face ' + preset].filter(Boolean).join(' · ');
            badge.append(tag, sub);
            wrap.append(badge);
        }
        return wrap;
    }

    function buildOutfitVisual(outfitKey, recipe, catalog, large = false) {
        const wrap = document.createElement('div');
        wrap.className = 'cc-outfit-visual' + (large ? ' is-large' : '');
        const label = outfitKey ? (catalog.outfits[outfitKey]?.[0] || 'Custom Outfit') : 'Custom Pieces';
        const uri = outfitKey ? previewImageUri('outfits', outfitKey) : '';
        if (uri) {
            const img = document.createElement('img');
            img.src = uri;
            img.alt = label;
            img.className = 'cc-preview-img';
            wrap.append(img);
        } else {
            const pieces = outfitKey
                ? (catalog.outfits[outfitKey]?.[1] || []).map(id => catalog.items[id]?.[0] || id)
                : recipe.items.filter(r => r.equip).map(r => catalog.items[r.id]?.[0] || r.id);
            const fallback = document.createElement('div');
            fallback.className = 'cc-preview-fallback cc-outfit-fallback';
            const heading = document.createElement('strong');
            heading.textContent = label;
            const listEl = document.createElement('small');
            listEl.textContent = pieces.length ? pieces.join(' · ') : 'No armor or apparel worn.';
            fallback.append(heading, listEl);
            wrap.append(fallback);
        }
        return wrap;
    }

    function mount(panelHost, id, imported, advanced) {
        panelHost.innerHTML = '<div class="char-create"><p role="status"></p><fieldset hidden></fieldset><div class="cc-actions"></div></div>';
        // The action row follows Placement, the last field, so Save sits after everything it saves.
        const root = panelHost.firstChild, status = root.firstChild, fields = root.children[1], actions = root.lastChild;
        const get = name => fields.querySelector('[data-' + name + ']');
        const identity = document.createElement('div');
        identity.className = 'cc-identity';
        root.insertBefore(identity, status);
        const inputs = {};
        const review = document.createElement('section');
        review.className = 'cc-review';
        review.hidden = true;
        root.insertBefore(review, status);
        const tools = document.createElement('div');
        tools.className = 'cc-generator';
        tools.innerHTML = '<div class="cc-mode"><button type="button" aria-pressed="true">Basic</button><button type="button" aria-pressed="false">Advanced</button></div>' +
            '<div class="cc-idea"><label>Describe Your Character<textarea rows="3" maxlength="1500" placeholder="A retired Diamond City reporter who runs a noodle stand and still chases leads at night..."></textarea></label>' +
            '<small>Leave blank for a random Commonwealth character.</small></div>' +
            '<details class="cc-advanced"><summary>Regenerate With AI</summary>' +
            '<div class="cc-sections"><span>Regenerate</span></div><div class="cc-locks"></div></details>';
        root.insertBefore(tools, identity);
        const idea = tools.querySelector('textarea'), modes = tools.querySelectorAll('.cc-mode button');
        const locks = tools.querySelector('.cc-locks');
        const lockNames = {npc_name: 'Name', occupation: 'Occupation', npc_static_bio: 'Backstory', personality: 'Personality',
            speechstyle: 'Speech Style', goal: 'Current Goal', race: 'Race', sex: 'Sex', face: 'Face And Race/Sex', voiceid: 'Voice',
            outfit: 'Outfit', inventory: 'Carried Items', disposition: 'Disposition', location: 'Starting Location'};
        for (const [key, label] of Object.entries(lockNames)) {
            const wrap = document.createElement('label'), box = document.createElement('input');
            box.type = 'checkbox';
            box.value = key;
            wrap.append(box, ' ' + label);
            locks.append(wrap);
        }
        const edit = button('Edit Character', () => {
            openAdvanced();
            inputs.npc_name.focus();
        });
        const descriptions = Object.create(null);

        function locationsMap() {
            return catalog?.locations && Object.keys(catalog.locations).length ? catalog.locations : FALLBACK_LOCATIONS;
        }

        // Basic presents a prompt and a read-only summary with portrait & outfit preview cards.
        function showReview() {
            review.hidden = !inputs.npc_name?.value.trim();
            if (review.hidden || !catalog || !recipe) return;
            const [race, sex, preset] = catalog.faces[recipe.face] || ['Missing Face', '', ''];
            const outfitKey = get('outfit')?.value || '';
            const locs = locationsMap();
            const portraitCard = document.createElement('div');
            portraitCard.className = 'cc-review-portrait';
            portraitCard.append(buildPortraitVisual(recipe.face, catalog, false));
            const zoomFaceBtn = button('Zoom Portrait', () => {
                openZoom((inputs.npc_name.value || 'Portrait') + ' · ' + [race, sex, preset && 'Face ' + preset].filter(Boolean).join(' '),
                    buildPortraitVisual(recipe.face, catalog, true), zoomFaceBtn);
            });
            zoomFaceBtn.className = 'cc-zoom-btn';
            portraitCard.append(zoomFaceBtn);

            const bio = document.createElement('div');
            const add = (tag, text) => {
                if (!text) return;
                const node = document.createElement(tag);
                node.textContent = text;
                bio.append(node);
            };
            const heading = document.createElement('div');
            heading.className = 'cc-review-heading';
            const name = document.createElement('h3');
            name.textContent = inputs.npc_name.value;
            heading.append(name, edit);
            bio.append(heading);
            add('strong', [race, sex, preset && 'Face ' + preset, inputs.occupation.value].filter(Boolean).join(' · '));
            if (recipe.location || recipe.destination || recipe.background) {
                const locParts = [];
                if (recipe.location) locParts.push('Start: ' + (locs[recipe.location] || recipe.location));
                if (recipe.destination) locParts.push('Travel To: ' + (locs[recipe.destination] || recipe.destination));
                if (recipe.background) locParts.push('Background Life unavailable');
                add('small', locParts.join(' · '));
            }
            add('p', inputs.npc_static_bio.value);
            add('p', inputs.personality.value);
            if (inputs.goal.value) add('p', inputs.goal.value);

            const clothing = document.createElement('div');
            clothing.className = 'cc-current';
            const heading2 = document.createElement('small');
            heading2.textContent = 'Outfit';
            clothing.append(heading2, buildOutfitVisual(outfitKey, recipe, catalog, false));
            const zoomOutfitBtn = button('Enlarge', () => {
                openZoom(catalog.outfits[outfitKey]?.[0] || 'Custom Outfit',
                    buildOutfitVisual(outfitKey, recipe, catalog, true), zoomOutfitBtn);
            });
            zoomOutfitBtn.className = 'cc-zoom-btn';
            clothing.append(zoomOutfitBtn);
            replaceContents(review, portraitCard, bio, clothing);
        }
        const setMode = isAdvanced => {
            root.classList.toggle('cc-basic', !isAdvanced);
            list.hidden = !isAdvanced && !id;
            if (!isAdvanced) showReview();
            if (isAdvanced) review.hidden = true;
            modes[0].setAttribute('aria-pressed', String(!isAdvanced));
            modes[1].setAttribute('aria-pressed', String(isAdvanced));
        };
        modes[0].onclick = () => {
            setMode(false);
            status.textContent = review.hidden ? '' : 'Review your draft or generate another character.';
            update();
        };
        function openAdvanced() {
            setMode(true);
            status.textContent = changed ? 'Unsaved changes. Press Save to keep them.' : '';
            update();
            if (!serial && catalog) search().catch(report);
        }
        modes[1].onclick = openAdvanced;
        setMode(advanced || !!id || !!imported.export_version);
        tools.hidden = !!id;
        const generate = button('Generate Random', () => generateDraft('all'));
        tools.querySelector('.cc-idea').append(generate);
        idea.oninput = () => { generate.textContent = idea.value.trim() ? 'Generate Character' : 'Generate Random'; };
        for (const section of ['biography', 'appearance', 'equipment']) {
            tools.querySelector('.cc-sections').append(button(section, () => generateDraft(section)));
        }
        let applyDraft, goalEdited = false, suggestion = '';
        // No profile is written until Save. Ignore replies belonging to a discarded form.
        function generateDraft(section) {
            run(async () => {
                status.textContent = 'Generating character...';
                const values = {};
                for (const [key, input] of Object.entries(inputs)) values[key] = input.value;
                // The server queues the draft and answers at once; the model's answer is fetched by its job id.
                const {job} = await request('generate', {section, prompt: idea.value.trim(), fields: values, creation: recipe,
                    locks: Array.from(locks.querySelectorAll(':checked'), box => box.value)});
                if (!job) throw new Error('SYNTH did not return a generation job. Try again.');
                let result = null;
                const startedAt = Date.now();
                for (const until = startedAt + 115000; !result && Date.now() < until;) {
                    await new Promise(resolve => setTimeout(resolve, 1500));
                    if (!root.isConnected) return;
                    const elapsedSec = Math.floor((Date.now() - startedAt) / 1000);
                    if (elapsedSec >= 8) status.textContent = 'Generating character (' + elapsedSec + 's)...';
                    const answer = await request('generate_status', {job});
                    if (answer.state === 'done') {
                        if (!answer.draft || typeof answer.draft !== 'object') throw new Error('Generated draft was empty. Try again.');
                        result = answer.draft;
                    } else if (answer.state === 'failed' || answer.state === 'error') {
                        throw new Error(typeof answer.error === 'string' && answer.error.trim() ? answer.error : 'Character generation failed. Try again.');
                    }
                }
                if (!result) throw new Error('No draft arrived. Try again.');
                applyDraft(result);
                if (root.classList.contains('cc-basic')) showReview();
                status.textContent = 'Draft ready. Review before saving.';
            });
        }
        let saved, catalog, recipe, pending = false, changed = false, serial = 0, offset = 0, unknownVoice = '';
        const backgroundNote = () => saved?.locked && saved.recipe?.background
            ? ' Background Life is unavailable for created characters.' : '';
        const report = error => {
            status.textContent = (error.message || 'Could not load the creator.') + backgroundNote();
        };
        const missingItems = () => recipe?.items.filter(row => !catalog?.items[row.id]) || [];
        const warning = document.createElement('div');
        warning.className = 'cc-missing';
        warning.setAttribute('role', 'alert');
        warning.hidden = true;
        root.insertBefore(warning, actions);
        const update = () => {
            const missing = missingItems();
            const missingFace = recipe && catalog && !catalog.faces[recipe.face];
            const blocked = missing.length > 0 || missingFace;
            warning.hidden = !blocked;
            let alert = '';
            if (missing.length) {
                alert = 'Some items are no longer in the catalog.' +
                    (saved?.locked ? ' This placement is locked.' : ' Remove them in Advanced before saving.');
            }
            if (missingFace) {
                alert = saved?.locked ? 'This face is unavailable. This placement is locked.' : 'This face is unavailable. Pick another face in Advanced.';
            }
            if (warning.textContent !== alert) warning.textContent = alert;
            fields.disabled = pending || !!saved?.locked;
            const basic = root.classList.contains('cc-basic');
            actions.hidden = (basic && review.hidden) || !!(saved?.linked && !saved.locked);
            reload.hidden = basic;
            edit.hidden = !!id;
            edit.disabled = pending || !applyDraft;
            for (const control of tools.querySelectorAll('input,textarea,button')) {
                control.disabled = pending || (!control.closest('.cc-mode') && (blocked || !applyDraft));
            }
            saveSpawn.disabled = blocked || pending || !recipe || !!saved?.locked;
            saveSpawn.hidden = !!id;
            for (const input of identity.querySelectorAll('input,textarea,select,button')) input.disabled = pending;
            if (root.isConnected) list.disabled = pending;
            save.hidden = basic && !!id;
            save.disabled = blocked || pending || !recipe || (id > 0 && !changed && !!saved?.recipe) || !!saved?.locked;
            reload.disabled = pending;
            spawn.hidden = !id;
            spawn.disabled = blocked || !id || pending || !saved?.session || changed || !saved?.recipe || saved.confirmed;
            spawn.textContent = saved?.confirmed ? 'In Game' : saved?.locked ? 'Retry Spawn' : 'Spawn Character';
        };
        locks.onchange = () => update();
        const dirty = () => { discard = false; changed = true; status.textContent = 'Unsaved changes. Press Save to keep them.'; update(); };

        const sortedOutfits = () => Object.entries(catalog.outfits).sort((a, b) => a[1][0].localeCompare(b[1][0]));

        function renderCurrentPreview() {
            const holder = get('current');
            if (!holder || !catalog || !recipe) return;
            const outfitKey = get('outfit')?.value || '';
            const label = outfitKey ? (catalog.outfits[outfitKey]?.[0] || 'Custom Outfit') : 'Custom Pieces';
            replaceContents(holder, buildOutfitVisual(outfitKey, recipe, catalog, false));
            const zoomBtn = button('Enlarge Preview', () => {
                openZoom(label, buildOutfitVisual(outfitKey, recipe, catalog, true), zoomBtn);
            });
            zoomBtn.className = 'cc-zoom-btn';
            holder.append(zoomBtn);
        }

        function inventory() {
            const rows = recipe.items.map((row, index) => {
                const item = catalog.items[row.id];
                const line = document.createElement('div');
                const label = document.createElement('span');
                label.textContent = item ? item[0] + ' · ' + (item[2] ? slots(item[2]) : item[1]) : 'Unavailable item · ' + row.id;
                label.title = row.id;
                if (descriptions[row.id]) {
                    const desc = document.createElement('small');
                    desc.className = 'cc-item-desc';
                    desc.textContent = descriptions[row.id];
                    label.append(desc);
                }
                if (!item) line.className = 'cc-unavailable';
                const count = document.createElement('input');
                count.type = 'number';
                count.min = 1;
                count.max = row.id === '00000F' ? 1000000 : 1000;
                count.value = row.count;
                count.setAttribute('aria-label', 'Count of ' + (item?.[0] || row.id));
                count.disabled = row.equip;
                count.oninput = () => { row.count = Number(count.value); dirty(); };
                const remove = button('Remove', () => {
                    recipe.items.splice(index, 1);
                    dirty();
                    inventory();
                });
                const toggle = button(row.equip ? 'Worn' : 'Carried', () => {
                    if (!row.equip && conflict(item[2])) {
                        status.textContent = 'That slot is taken. Remove the worn piece first.';
                        return;
                    }
                    row.equip = !row.equip;
                    if (row.equip) row.count = 1;
                    dirty();
                    inventory();
                });
                toggle.setAttribute('aria-pressed', String(row.equip));
                toggle.hidden = !item?.[2];
                line.append(label, count, toggle, remove);
                return line;
            });
            replaceContents(get('inventory'), ...rows);
            const worn = recipe.items.filter(row => row.equip).map(row => row.id).sort().join();
            get('outfit').value = sortedOutfits().find(([, [, pieces]]) => [...pieces].sort().join() === worn)?.[0] || '';
            get('default').hidden = get('outfit').value === suggestion;
            renderCurrentPreview();
            if (get('results').childElementCount) search(offset).catch(report);
            get('total').textContent = recipe.items.length + (recipe.items.length === 1 ? ' item' : ' items') + ' (max 64)';
            update();
        }
        const conflict = mask => recipe.items.some(row => row.equip && (catalog.items[row.id]?.[2] || 0) & mask);
        // An outfit replaces only the worn pieces; carried items stay.
        function outfit(key) {
            if (!key) {
                get('outfit').value = '';
                inventory();
                return;
            }
            recipe.items = recipe.items.filter(row => !row.equip);
            for (const piece of catalog.outfits[key]?.[1] || []) {
                if (!catalog.items[piece] || recipe.items.length >= 64) continue;
                recipe.items = recipe.items.filter(row => row.id !== piece);
                recipe.items.push({id: piece, count: 1, equip: true});
            }
            get('outfit').value = key || '';
            get('default').hidden = get('outfit').value === suggestion;
            dirty();
            inventory();
        }
        const pageSize = 20;
        // The search runs on the catalog this opening already holds: no request per keystroke.
        async function search(from = 0) {
            const query = get('search').value.trim().toLowerCase(), category = get('category').value, slot = Number(get('slot').value);
            const matches = Object.entries(catalog.items).filter(([key, item]) =>
                (!category || item[1] === category) && (slot < 0 || item[2] & (1 << slot)) &&
                (!query || item[0].toLowerCase().includes(query) || key.toLowerCase().startsWith(query) ||
                    (descriptions[key] && descriptions[key].toLowerCase().includes(query))))
                .sort((a, b) => a[1][0].localeCompare(b[1][0]));
            offset = Math.max(0, Math.min(from, Math.max(0, matches.length - 1)));
            const shown = matches.slice(offset, offset + pageSize);
            get('summary').textContent = matches.length ? (offset + 1) + '–' + (offset + shown.length) + ' of ' + matches.length : 'No items found';
            get('summary').parentElement.hidden = !matches.length;
            get('prev').disabled = offset === 0;
            get('next').disabled = offset + pageSize >= matches.length;
            replaceContents(get('results'), ...shown.map(([key, item]) => {
                const line = document.createElement('div');
                const info = document.createElement('span');
                const summaryText = [item[0], item[2] ? slots(item[2]) : item[1], item[3] > 0 && item[3] + ' wt', item[4] > 0 && item[4] + ' caps']
                    .filter(Boolean).join(' · ');
                info.textContent = summaryText;
                info.title = key;
                const descEl = document.createElement('small');
                descEl.className = 'cc-item-desc';
                if (descriptions[key]) descEl.textContent = descriptions[key];
                else descEl.hidden = true;
                info.append(descEl);

                const infoBtn = button('Info', async () => {
                    if (descriptions[key]) {
                        descEl.hidden = !descEl.hidden;
                        return;
                    }
                    infoBtn.disabled = true;
                    descEl.hidden = false;
                    descEl.textContent = 'Loading item details...';
                    try {
                        const res = await request('catalog', {item: key});
                        descriptions[key] = (typeof res?.description === 'string' && res.description.trim())
                            ? res.description.trim()
                            : summaryText + ' · Form ID: ' + key + ' (Fallout4.esm)';
                    } catch {
                        descriptions[key] = summaryText + ' · Form ID: ' + key + ' (Fallout4.esm)';
                    } finally {
                        infoBtn.disabled = false;
                        descEl.textContent = descriptions[key];
                    }
                });
                infoBtn.setAttribute('aria-label', 'Item info for ' + item[0]);

                const add = equip => {
                    if (recipe.items.length >= 64) {
                        status.textContent = 'A character carries at most 64 different items.';
                        return;
                    }
                    const existing = recipe.items.find(row => row.id === key);
                    if (existing?.equip && !equip) {
                        status.textContent = 'Already worn. One worn piece is kept per item.';
                        return;
                    }
                    if (existing && !equip) existing.count = Math.min(existing.count + 1, key === '00000F' ? 1000000 : 1000);
                    else if (existing) {
                        if (existing.count > 1) status.textContent = 'One ' + item[0] + ' is now worn; the rest are no longer carried.';
                        existing.count = 1;
                        existing.equip = true;
                    } else recipe.items.push({id: key, count: 1, equip});
                    dirty();
                    inventory();
                };
                line.append(info, infoBtn, button('Carry', () => add(false)));
                if (item[2]) {
                    line.append(button(conflict(item[2]) ? 'Use Instead' : 'Wear', () => {
                        // A replaced worn piece stays with the character, carried.
                        for (const row of recipe.items) {
                            if (row.equip && row.id !== key && (catalog.items[row.id]?.[2] || 0) & item[2]) row.equip = false;
                        }
                        add(true);
                    }));
                }
                return line;
            }));
        }
        async function run(action) {
            if (pending) return;
            pending = true; update();
            try { await action(); } catch (error) { report(error); }
            finally { pending = false; update(); }
        }
        async function load() {
            applyDraft = null;
            goalEdited = false;
            saved = id ? await state(id) : {name: '', occupation: imported.occupation || '', revision: 0, recipe: imported.creation || null};
            if (!root.isConnected) return;
            identity.textContent = '';
            if (!catalog) catalog = await request('catalog');
            if (!root.isConnected) return;
            if (!id) {
                // Import only portable biography fields. The server validates the recipe and assigns new IDs.
                for (const [key, label] of [['npc_name', 'Name'], ['occupation', 'Occupation'], ['voiceid', 'Voice'],
                    ['npc_static_bio', 'Backstory'], ['personality', 'Personality'], ['speechstyle', 'Speech Style'], ['goal', 'Current Goal']]) {
                    const field = document.createElement('label');
                    field.textContent = label;
                    if (['voiceid', 'speechstyle', 'goal'].includes(key)) field.className = 'cc-advanced';
                    let input;
                    if (key === 'voiceid') {
                        // Voice types the server has samples for; an imported unknown voice stays selectable as itself.
                        input = document.createElement('select');
                        options(input, [['', 'Automatic'], ...catalog.voices.map(voice => [voice, voice])]);
                        input.value = catalog.voices.includes(imported.voiceid) ? imported.voiceid : '';
                        if (imported.voiceid && !input.value) unknownVoice = imported.voiceid;
                        input.onchange = dirty;
                    } else {
                        input = document.createElement(['npc_static_bio', 'personality', 'speechstyle', 'goal'].includes(key) ? 'textarea' : 'input');
                        input.maxLength = key === 'npc_name' ? 120 : input.tagName === 'INPUT' ? 255 : 4000;
                        input.value = typeof imported[key] === 'string' ? imported[key] : '';
                        input.oninput = dirty;
                    }
                    if (key === 'goal') {
                        input.value = imported.goals?.[0]?.text || '';
                        input.oninput = () => { goalEdited = true; dirty(); };
                    }
                    input.dataset.field = key;
                    inputs[key] = input;
                    field.append(input);
                    identity.append(field);
                }
                const transfer = document.createElement('details');
                transfer.className = 'cc-advanced';
                transfer.innerHTML = '<summary>Import</summary><textarea aria-label="Character Export" placeholder="Paste a SYNTH character export"></textarea>';
                transfer.append(button('Load Into Form', () => {
                    try {
                        // Text that is not JSON gets the same what-to-do message as a wrong export.
                        const doc = (() => { try { return JSON.parse(transfer.querySelector('textarea').value); } catch (_) { return null; } })();
                        if (doc?.export_version !== '1.0' || typeof doc.npc_name !== 'string') throw new Error('Paste a SYNTH character export.');
                        if (doc.creation && (!catalog.faces[doc.creation.face] || !Array.isArray(doc.creation.items)
                            || doc.creation.items.length > 64 || doc.creation.items.some(item => typeof item?.id !== 'string'))) {
                            throw new Error('Check the imported face and inventory.');
                        }
                        choose(0, doc);
                    } catch (error) { report(error); }
                }));
                identity.append(transfer);
            } else identity.textContent = saved.name;
            if (saved.linked && !saved.locked) {
                actions.hidden = fields.hidden = true;
                status.textContent = 'This character is already in your game. Create a new character to place one.';
                return;
            }
            const faces = Object.entries(catalog.faces || {}).sort(([, a], [, b]) => a[0].localeCompare(b[0]) || a[1].localeCompare(b[1]) || a[2] - b[2]);
            if (!faces.length) throw new Error('Character catalog has no face presets available.');
            recipe = JSON.parse(JSON.stringify(saved.recipe)) || {face: faces[0][0], disposition: 'neutral', protection: 'normal', location: null, destination: null, background: false, items: []};
            if (!('location' in recipe)) recipe.location = null;
            if (!('destination' in recipe)) recipe.destination = null;
            if (!('background' in recipe)) recipe.background = false;

            fields.innerHTML = '<legend>Appearance</legend><div class="cc-preview">' +
                '<div class="cc-options"><label>Race<select data-race></select></label><label>Sex<select data-sex></select></label><label>Face<select data-face></select></label><button type="button" data-random>Random Face</button><label>Disposition<select data-disposition></select></label><label>Protection<select data-protection></select></label></div>' +
                '<div class="cc-faces" data-portraits role="group" aria-label="Face presets"></div>' +
                '<div class="cc-current" data-current></div></div>' +
                '<small>Colours and armor fit may vary slightly in Fallout 4.</small>' +
                '<div class="cc-advanced"><h3>Outfit & Inventory</h3><div class="cc-actions"><select aria-label="Outfit" data-outfit></select><button type="button" data-default></button><button type="button" data-shuffle>Random Outfit</button><button type="button" data-clear>Clear Worn</button></div>' +
                '<div class="cc-list" data-inventory></div><small data-total></small>' +
                '<div class="cc-actions"><input data-search type="search" aria-label="Find items" placeholder="Name, Armor, Weapons or Form ID" maxlength="100"><select data-category aria-label="Category"></select><select data-slot aria-label="Wearable slot"></select></div><div class="cc-actions"><button type="button" data-prev>Previous</button><span data-summary></span><button type="button" data-next>Next</button></div><div class="cc-list" data-results></div>' +
                '<h3>Placement</h3><div class="cc-grid"><label>Start Location<select data-location></select></label><label>Travel To<select data-destination></select></label></div>' +
                '<small>Choose a Commonwealth settlement or leave Near Player. Placement is fixed once saved.</small>' +
                '<label class="cc-check"><input type="checkbox" data-background> Start Background Life When Spawned</label></div>';

            const races = [...new Set(faces.map(([, face]) => face[0]))];
            for (const [field, values] of Object.entries({race: races, disposition: ['neutral', 'friendly', 'hostile'], protection: ['normal', 'protected', 'essential']})) {
                options(get(field), values.map(value => [value, value]));
            }
            const sexes = () => [...new Set(faces.filter(([, face]) => face[0] === get('race').value).map(([, face]) => face[1]))];
            const faceList = () => faces.filter(([, face]) => face[0] === get('race').value && face[1] === get('sex').value);
            const selectFace = key => {
                if (!catalog.faces[key]) return;
                recipe.face = get('face').value = key;
                for (const card of get('portraits').querySelectorAll('[data-face-key]')) {
                    card.setAttribute('aria-pressed', String(card.dataset.faceKey === key));
                }
                renderCurrentPreview();
                dirty();
            };
            const refresh = () => {
                const sex = get('sex').value;
                options(get('sex'), sexes().map(value => [value, value]));
                if (sexes().includes(sex)) get('sex').value = sex;
                const choices = faceList();
                options(get('face'), choices.map(([key, face]) => [key, 'Face ' + face[2], key]));
                if (!catalog.faces[recipe.face]) {
                    const option = new Option('Missing Face', recipe.face);
                    option.title = recipe.face;
                    get('face').add(option);
                }
                get('random').disabled = choices.length < 2;
                replaceContents(get('portraits'), ...choices.map(([key, face]) => {
                    const card = document.createElement('div');
                    card.className = 'cc-face-card';
                    const pickBtn = button('Face ' + face[2], () => selectFace(key));
                    pickBtn.className = 'cc-face-pick';
                    pickBtn.dataset.faceKey = key;
                    pickBtn.title = face[0] + ' ' + face[1] + ' · Face ' + face[2] + ' · ' + key;
                    pickBtn.setAttribute('aria-pressed', String(key === recipe.face));
                    pickBtn.prepend(buildPortraitVisual(key, catalog, false));
                    const zoomBtn = button('Zoom', () => {
                        openZoom(face[0] + ' ' + face[1] + ' · Face ' + face[2], buildPortraitVisual(key, catalog, true), zoomBtn);
                    });
                    zoomBtn.className = 'cc-face-zoom';
                    zoomBtn.setAttribute('aria-label', 'Enlarge Face ' + face[2]);
                    card.append(pickBtn, zoomBtn);
                    return card;
                }));
            };
            const current = catalog.faces[recipe.face] || faces[0][1];
            get('race').value = current[0];
            refresh();
            get('sex').value = current[1];
            refresh();
            get('race').onchange = get('sex').onchange = () => {
                refresh();
                selectFace(get('face').value);
            };
            get('random').onclick = () => {
                const choices = faceList().map(([key]) => key).filter(key => key !== recipe.face);
                if (choices.length) selectFace(pick(choices));
                else status.textContent = 'Only one face for this selection.';
            };

            const locs = locationsMap();
            const locEntries = Object.entries(locs).sort((a, b) => a[1].localeCompare(b[1]));
            for (const field of ['location', 'destination']) {
                options(get(field), [['', field === 'location' ? 'Near Player' : 'Stay Here'], ...locEntries.map(([key, name]) => [key, name, key])]);
                if (recipe[field] && !locs[recipe[field]]) {
                    const opt = new Option('Unavailable Settlement', recipe[field]);
                    opt.title = recipe[field];
                    get(field).add(opt);
                }
            }
            for (const field of ['disposition', 'protection', 'location', 'destination']) {
                get(field).value = recipe[field] || '';
                get(field).onchange = () => { recipe[field] = get(field).value || null; dirty(); };
            }
            get('face').value = recipe.face;
            get('face').onchange = () => selectFace(get('face').value);
            get('background').checked = !!recipe.background;
            get('background').onchange = () => { recipe.background = get('background').checked; dirty(); };

            const recommend = () => {
                const role = String(inputs.occupation?.value ?? saved.occupation ?? '').toLowerCase();
                suggestion = suggestions.find(([pattern, key]) => catalog.outfits[key] && pattern.test(role))?.[1]
                    || (catalog.outfits['0E7475'] ? '0E7475' : sortedOutfits()[0]?.[0] || '');
                get('default').textContent = suggestion ? 'Use ' + catalog.outfits[suggestion][0] : '';
                get('default').hidden = !suggestion || get('outfit').value === suggestion;
            };
            if (!id) inputs.occupation.oninput = () => { dirty(); recommend(); };
            options(get('outfit'), [['', 'Custom Pieces'], ...sortedOutfits().map(([key, [label]]) => [key, label, key])]);
            get('outfit').value = recipe.outfit && catalog.outfits[recipe.outfit] ? recipe.outfit : '';
            recommend();
            // Refresh the same controls in place so mode, locks and the player's prompt survive.
            applyDraft = result => {
                for (const [key, value] of Object.entries(result.fields || {})) {
                    if (!inputs[key]) continue;
                    if (inputs[key].tagName === 'SELECT' && value && !Array.from(inputs[key].options).some(option => option.value === value)) {
                        inputs[key].add(new Option(value, value));
                    }
                    inputs[key].value = value;
                    if (key === 'goal') goalEdited = true;
                }
                recipe = result.creation;
                if (!('location' in recipe)) recipe.location = null;
                if (!('destination' in recipe)) recipe.destination = null;
                if (!('background' in recipe)) recipe.background = false;
                const face = catalog.faces[recipe.face] || current;
                get('race').value = face[0];
                refresh();
                get('sex').value = face[1];
                refresh();
                get('face').value = recipe.face;
                get('disposition').value = recipe.disposition;
                get('protection').value = recipe.protection;
                get('location').value = recipe.location || '';
                get('destination').value = recipe.destination || '';
                get('background').checked = !!recipe.background;
                get('outfit').value = recipe.outfit && catalog.outfits[recipe.outfit] ? recipe.outfit : '';
                recommend();
                inventory();
                dirty();
            };
            get('default').onclick = () => outfit(suggestion);
            get('shuffle').onclick = () => outfit(pick(Object.keys(catalog.outfits)));
            get('outfit').onchange = () => outfit(get('outfit').value);
            get('clear').onclick = () => {
                recipe.items = recipe.items.filter(row => !row.equip);
                get('outfit').value = '';
                get('default').hidden = false;
                dirty();
                inventory();
            };
            let timer;
            get('search').oninput = () => { ++serial; clearTimeout(timer); timer = setTimeout(() => search().catch(report), 200); };
            get('search').onkeydown = event => { if (event.key === 'Enter') { event.preventDefault(); clearTimeout(timer); search().catch(report); } };
            options(get('category'), [['', 'All Items'], ...catalog.categories.map(value => [value, value])]);
            options(get('slot'), [[-1, 'All Slots'], ...slotNames.map((value, i) => [i, value])]);
            get('slot').onchange = () => {
                if (get('slot').value !== '-1') get('category').value = 'Apparel';
                search().catch(report);
            };
            get('category').onchange = () => {
                if (get('category').value !== 'Apparel') get('slot').value = '-1';
                search().catch(report);
            };
            get('prev').onclick = () => search(offset - pageSize).catch(report);
            get('next').onclick = () => search(offset + pageSize).catch(report);
            if (!saved.recipe) outfit(suggestion);
            changed = false;
            inventory();
            fields.hidden = false;
            status.textContent = saved.confirmed ? 'Character is in your game.' : saved.locked ? 'Spawn not confirmed. Press Retry Spawn.' :
                saved.recipe ? 'Creation settings saved.' : 'Review the suggested outfit and save creation settings.';
            if (backgroundNote()) {
                status.textContent += backgroundNote();
                status.scrollIntoView({block: 'nearest'});
            }
            if (!id) {
                changed = !!imported.export_version;
                status.textContent = !changed ? '' : unknownVoice ? 'Imported. Voice ' + unknownVoice + ' is not installed, so Automatic is used.' :
                    'Imported into this draft. Review before saving.';
            }
            if (!saved.locked && !root.classList.contains('cc-basic')) await search();
        }
        async function saveDraft() {
            if (missingItems().length) throw new Error('Remove unavailable items before saving.');
            if (recipe.items.some(row => !Number.isInteger(row.count) || row.count < 1 || row.count > (row.id === '00000F' ? 1000000 : 1000))) throw new Error('Check item quantities.');
            recipe.outfit = get('outfit').value || null;
            recipe.location = get('location')?.value || null;
            recipe.destination = get('destination')?.value || null;
            recipe.background = !!get('background')?.checked;
            if (!id) {
                const doc = {export_version: '1.0', creation: recipe};
                if (Array.isArray(imported.goals)) doc.goals = imported.goals.slice(0, 8);
                for (const [key, input] of Object.entries(inputs)) {
                    if (key === 'goal') {
                        if (goalEdited) {
                            const rest = Array.isArray(doc.goals) ? doc.goals.slice(1) : [];
                            doc.goals = input.value.trim() ? [{text: input.value.trim(), status: 'active'}, ...rest] : rest;
                        }
                        continue;
                    }
                    if (input.value.trim()) doc[key] = input.value.trim();
                    else delete doc[key];
                }
                if (!doc.npc_name) throw new Error('Enter a character name.');
                saved = await request('create', {name: doc.npc_name, document: doc});
                if (!root.isConnected) return;
                id = saved.id;
                tools.hidden = true;
                list.hidden = false;
                identity.textContent = saved.name;
                const option = new Option(saved.name, id);
                option.title = '#' + id;
                list.add(option, 1);
                selected = list.value = String(id);
            } else saved = await request('save', {id, recipe, revision: saved.revision});
            changed = false;
            status.textContent = 'Character saved. Spawn when ready.';
        }
        async function spawnSaved() {
            if (!id || changed || !saved.recipe || missingItems().length) return;
            status.textContent = 'Spawning character in Fallout 4...';
            let result;
            try {
                result = await request('spawn', {id, revision: saved.revision, name: saved.name});
            } catch (error) {
                if (root.isConnected) {
                    try { await load(); } catch {}
                    report(error);
                    status.scrollIntoView({block: 'nearest'});
                }
                return;
            }
            saved = result;
            for (let i = 0; i < 4 && !saved.confirmed && root.isConnected; i++) {
                status.textContent = 'Confirming character placement...';
                await new Promise(resolve => setTimeout(resolve, 500));
                if (root.isConnected) saved = await state(id);
            }
            status.textContent = (saved.confirmed ? 'Character is in your game.' : 'Spawn not confirmed. Press Retry Spawn.') +
                (result.complete ? '' : ' Some placement steps could not be verified.') +
                (result.background_unsupported && result.background_note ? ' ' + result.background_note : backgroundNote());
            status.scrollIntoView({block: 'nearest'});
        }
        const save = button('Save', () => run(saveDraft));
        const spawn = button('Spawn Character', () => run(spawnSaved));
        const saveSpawn = button('Save And Spawn', () => run(async () => {
            await saveDraft();
            if (root.isConnected && id && saved.session) await spawnSaved();
        }));
        const reload = button('Reload Saved', () => {
            if (mayLeave()) {
                discard = false;
                choose(id || 0, {}, true);
            }
        });
        save.className = 'cc-primary';
        actions.append(save, saveSpawn, spawn, reload);
        run(load);
        return () => changed || pending || (!id && !!idea.value.trim());
    }
    return {start, clear, receive, mayLeave, active: () => open};
}
