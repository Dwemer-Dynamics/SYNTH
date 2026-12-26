(() => {
    'use strict';

    const byId = id => document.getElementById(id);
    const prefMemory = new Map();
    function readPref(key, fallback = null) {
        try {
            const value = window.localStorage.getItem(key);
            if (value !== null) return value;
        } catch {
            // Fall through to in-memory preference map when file:// storage is unavailable.
        }
        return prefMemory.has(key) ? prefMemory.get(key) : fallback;
    }
    function writePref(key, value) {
        const text = String(value);
        prefMemory.set(key, text);
        try {
            window.localStorage.setItem(key, text);
        } catch {
            // Storage unavailable or denied; in-memory preference still survives open/close.
        }
    }
    const master = byId('master-modal');
    const utilities = byId('utilities');
    let utilitiesClick, utilitiesOpenedAt;
    let voiceRevision = 0;
    // The other Utilities cards' last native revisions, and Stop AI Quests' first press waiting for its second.
    let initRevision = 0, locationsRevision = 0, questsRevision = 0, questsArmedAt = 0;
    // The Custom Location card: its last native revision, the place its fields were filled from, whether the player changed
    // Size since, Remove's first press waiting for its second, and a press waiting for its answer.
    let placeRevision = 0, placeFilledFor = 0, placeSizeChanged = false, placeRemoveArmedAt = 0, placePending = false, placeShownId = 0;
    const wheel = byId('npc-wheel');
    const chat = byId('focus-chatbox-modal');
    const drawer = byId('chat-scene-drawer');
    // Older markup can still send to the opening actor without group controls.
    const groupTools = byId('group-tools');
    const advanced = byId('chat-advanced-drawer');
    const dialog = byId('profile-dialog');
    const settings = byId('settings');
    const select = byId('profile-select');
    const message = byId('chat-input');
    // True while the chat shows the no-target state (showNobodyChat).
    let nobodyChat = false;
    // True in the chat opened with no NPC while the private narrator can answer (showNarratorChat).
    let narratorChat = false;
    // Current chat mode and audience from native control state (used for untargeted NARRATOR / INJECTION_LOG / Everyone chat).
    let currentChatMode = 'STANDARD';
    let currentAudience = 'normal';
    const isUntargetedSendMode = () => currentChatMode === 'NARRATOR' || currentChatMode === 'INJECTION_LOG' || currentAudience === 'everyone';
    // Scene drawer Item NPC choices and currently selected Item NPC (1-based oid, 0 = none).
    let objectChoices = [];
    let selectedObject = 0;
    const note = byId('note');
    const discard = byId('discard-chat');
    let lastEditor = null;
    message.onfocus = note.onfocus = event => { lastEditor = event.target; };
    const page = Array.from(crypto.getRandomValues(new Uint32Array(4))).join('-');
    const serial = value => typeof value === 'string' && /^[1-9][0-9]{0,19}$/.test(value);
    const can = action => session.capabilities.includes(action);
    const life = createLifeReader(byId, (direction, slot, roster) => {
        const ticket = ++request;
        command('bglRead', slot ? {direction, slot, roster} : {direction}, ticket);
        return ticket;
    }, fromWheel => {
        if (fromWheel) {
            wheel.hidden = false;
            layoutWheel(false, 'npcBackgroundLife');
            return;
        }
        master.hidden = false;
        byId('open-life')?.focus();
    }, close, action => {
        if (!session || session.type !== 'masterMenuSetState' || destination || pendingClose || disconnected) return;
        if (!can('backgroundLife') || !can('lifeDashboard')) return;
        destination = action;
        life.clear();
        command(action);
    }, (act, slot, roster) => {
        const ticket = ++request;
        command('bglWrite', act === 'enrol' ? {act} : {act, slot, roster}, ticket);
        return ticket;
    }, () => {
        const ticket = ++request;
        command('bglMap', {}, ticket);
        return ticket;
    }, () => {
        if (!session || session.type !== 'masterMenuSetState' || destination || pendingClose || disconnected) return;
        command('mapTilesStart');
    });
    const diaries = createDiaryReader(byId, (role, diarist, offset) => {
        const ticket = ++request;
        command('diaryRead', {role, diarist, offset, contract: window.synthDiariesVersion}, ticket);
        return ticket;
    }, () => {
        master.hidden = false;
        byId('open-diaries')?.focus();
        command('diaryBack');
    }, entry => {
        const ticket = ++request;
        command('diaryPlay', {entry}, ticket);
        return ticket;
    }, () => {
        command('diaryStop');
    }, () => {
        if (!session || session.type !== 'masterMenuSetState' || destination || pendingClose || disconnected) return;
        destination = 'serverNarratorDiary';
        command('serverNarratorDiary');
    }, () => {
        requestClose();
    });
    // Create Character keeps the launcher frame; Back returns to the shortcuts.
    const creator = createCharacterCreator(byId, (operation, payload) => {
        const ticket = ++request;
        // The codec takes flat commands, so the payload travels as JSON text.
        command('creator', {operation, payload: JSON.stringify(payload)}, ticket);
        return session && !disconnected && !pendingClose ? ticket : 0;
    }, () => {
        byId('open-creator')?.focus();
    });
    // Close, Settings and Player leave Create Character too: ask before discarding a draft, then retire it.
    master.querySelector('.menu-header-actions').addEventListener('click', event => {
        if (!creator.active() || !event.target.closest('button')) return;
        if (!creator.mayLeave()) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        creator.clear();
    }, true);
    let session = null;
    let disconnected = false;
    let pendingClose = null;
    let lastOpening = '';
    let request = 0;
    let destination = '';
    let selected = null;
    let pendingProfile = 0;
    let pendingSend = 0;
    let controlRequest = 0, controlTimer, controlsBusy = false;
    let pendingNote = 0;
    let revision = '';
    let writing = false;
    let savingNote = false;
    // Hypnosis as native last published it ({offered, reason, undo, undoName, busy}, null where it does not exist),
    // whether the Mode picker has Hypnosis or Smart Wait chosen, one-shot Speech delivery, Spectator state, and caption delete.
    let hypnosis = null, hypnosisArmed = false, hypnosisConfirmText = '', smartWaitArmed = false;
    let oneShotSpeech = 'STANDARD';
    let spectatorOn = false, spectatorPending = 0;
    let chatCanFollow = false, chatSpectatorOffered = false, chatAssistantOffered = false;
    let chatBglPending = null, chatBglOn = null, chatPlayerPortrait = '';
    let lineDeleting = 0, lineDeleteTimer, lineDeleteRow = null;
    // The write lock ends at timeout, but the retry read must still reconcile the original intent.
    let noteIntent = null; // null for a read, empty for Clear, otherwise the expected saved text.
    let noteTimer, profileTimer, haltTimer;
    // Allow the native ten-second panel deadline to settle before requesting fresh state.
    const panelTimeout = 12000;

    let menuScale = 100;

    let zoomSupported;

    // Some embedded renderers parse zoom without scaling input regions. Probe once per document.
    function supportsMenuZoom() {
        if (!window.CSS?.supports('zoom', '1.5') || !document.elementFromPoint) return false;
        const probe = document.createElement('div');
        probe.className = 'menu-zoom-probe';
        document.body.append(probe);
        try {
            return probe.getBoundingClientRect().width === 32 && document.elementFromPoint(24, 24) === probe;
        } finally {
            probe.remove();
        }
    }

    let compactDrawers = false;

    // Keep viewport units in physical page coordinates. CSS handles pointer and SVG hit testing.
    function fitMenu() {
        const root = document.documentElement;
        const scale = Math.max(1, Math.min(menuScale / 100, innerWidth / 740, innerHeight / 390));
        // Two drawers and their gaps need 620px. Show both only if the composer gets at least 480px.
        compactDrawers = innerWidth * .96 / scale < 1100;
        if (compactDrawers && !drawer.hidden && !advanced.hidden) {
            if (advanced.contains(document.activeElement)) showScene(false);
            else showAdvanced(false);
        }
        root.classList.toggle('enlarged', scale > 1);
        if (scale === 1) {
            for (const key of ['--scale', '--wheel-scale', '--diameter']) root.style.removeProperty(key);
            return;
        }
        root.style.setProperty('--scale', scale);
        const wheelScale = Math.max(1, Math.min(scale, Math.max(1.09, innerHeight / 800), innerWidth / 730));
        root.style.setProperty('--wheel-scale', wheelScale);
        root.style.setProperty('--diameter', Math.min(innerHeight * .64 * wheelScale,
            innerHeight * .70, innerWidth * .86) + 'px');
    }
    fitMenu();
    // Both zoom packing and a change in column count can move focus below the viewport.
    function refitMenu() {
        fitMenu();
        const focused = document.activeElement;
        if (byId('shortcuts').contains(focused)) focused.scrollIntoView({block: 'nearest'});
    }
    window.addEventListener('resize', refitMenu);

    // Native accepts only one mutation at a time, including an undecided send.
    function syncControls() {
        syncSuggestions();
        const busy = savingNote || !!pendingSend;
        // The no-NPC chat can send when in NARRATOR / INJECTION_LOG / Everyone mode, talking to an Item NPC, or talking to a narrator.
        const silent = selectedObject === 0 && !isUntargetedSendMode() &&
            (nobodyChat || (narratorChat && !narratorTab.answering()));
        message.disabled = busy || silent;
        byId('send').disabled = busy || silent || controlsBusy || (selectedObject === 0 && groupUnavailable());
        chat.querySelectorAll('#chat-controls :is(button,select,input), #advanced-ai :is(button,select)').forEach(node => {
            if (node.closest('#chat-vision-wrap')) {
                node.disabled = !!pendingSend;
                return;
            }
            node.disabled = controlsBusy || !!pendingSend ||
                (node.id === 'chat-model' && !node.querySelector('option:not([disabled])')) ||
                (node.id === 'chat-spectator' && Boolean(spectatorPending));
        });
        const hasNpcTarget = Boolean(session?.name);
        advanced.querySelectorAll('[data-advanced="waitHere"], [data-advanced="releaseWait"]').forEach(button => {
            button.disabled = !!pendingSend || !hasNpcTarget;
        });
        note.disabled = busy || !!pendingNote;
        note.readOnly = !can('standingNoteSave');
        byId('save').disabled = note.disabled || note.readOnly;
        byId('clear').disabled = note.disabled || !can('standingNoteClear') || !note.dataset.saved;
        drawer.querySelectorAll('.scene-profile').forEach(button => { button.disabled = busy; });
        byId('chat-hypnosis-undo').disabled = busy || controlsBusy || groupUnavailable() || !!savedRequest ||
            !hypnosis?.offered || hypnosis.busy;
        byId('lines').querySelectorAll('.line-delete').forEach(button => { button.disabled = !!lineDeleting; });
    }

    // Compare native counters without losing precision above the safe integer range.
    function isNewerOpening(newOpening, current) {
        if (newOpening.length !== current.length) {
            return newOpening.length > current.length;
        }
        return newOpening > current;
    }

    function post(command) {
        try {
            const payload = typeof command === 'string' ? command : JSON.stringify({version: 1, page, ...command});
            if (window.synthCommand(payload) === false) throw new Error();
            return true;
        } catch {
            life.clear();
            diaries.clear();
            retireHud();
            disconnected = true;
            byId('status').textContent = 'Connection lost. Press Escape to close.';
            byId('status').hidden = false;
        }
    }

    function command(action, fields = {}, number = ++request) {
        if (!session || disconnected || pendingClose) return;
        const {opening, token, generation} = session;
        post({action, opening, token, generation, request: number, ...fields});
    }

    const PERSISTED_DETAILS = [
        {id: 'advanced-model-details', defaultOpen: true},
        {id: 'audience-section', defaultOpen: true},
        {id: 'vanilla-section', defaultOpen: true},
        {id: 'advanced-actions-details', defaultOpen: true}
    ];
    const programmaticDetails = new WeakMap();
    function setDetailsOpen(el, open) {
        if (!el) return;
        const target = Boolean(open);
        if (el.open === target) return;
        programmaticDetails.set(el, target);
        el.open = target;
    }
    function restoreDetailsState(ids) {
        for (const entry of PERSISTED_DETAILS) {
            if (ids && !ids.includes(entry.id)) continue;
            const el = byId(entry.id);
            if (!el) continue;
            const saved = readPref('synth_details_' + entry.id);
            setDetailsOpen(el, saved === null ? entry.defaultOpen : saved === '1');
        }
    }
    for (const entry of PERSISTED_DETAILS) {
        const el = byId(entry.id);
        if (!el) continue;
        el.addEventListener('toggle', () => {
            if (programmaticDetails.has(el) && programmaticDetails.get(el) === el.open) {
                programmaticDetails.delete(el);
                return;
            }
            programmaticDetails.delete(el);
            if (el.hidden || el.closest('[hidden]')) return;
            writePref('synth_details_' + entry.id, el.open ? '1' : '0');
        });
    }
    restoreDetailsState();

    const hudLayout = byId('hud-layout'), hudError = byId('hud-layout-error');
    const corners = [byId('contextCorner'), byId('infoHudCorner')];
    const hasLayout = hudLayout && hudError && corners.every(select => hudLayout.contains(select));
    const validCorner = value => Number.isInteger(value) && value >= 0 && value <= 3;
    let hudPair, hudPending, hudTimer;

    // The launcher's Recent Context switch shows the saved state with an On/Off badge.
    // It rides the HUD positions read and save, so a stale pair refuses it like a corner change.
    function showRecentToggle() {
        const button = byId('context-window-button');
        if (!button) return;
        const on = hudPair?.recentContext === true;
        button.disabled = !hudPair || Boolean(hudPending);
        button.setAttribute('aria-pressed', String(on));
        byId('context-window-state').textContent = on ? 'On' : 'Off';
        button.dataset.help = (on ? 'Hide' : 'Show') + ' Recent Context';
    }

    function retireHud() {
        clearTimeout(hudTimer);
        hudPending = hudPair = null;
        showRecentToggle();
        if (!hasLayout) return;
        setDetailsOpen(hudLayout, false);
        hudLayout.hidden = hudError.hidden = true;
        for (const select of corners) select.disabled = true;
    }

    // Keep the confirmed pair until the host reconciles both positions.
    function requestHud(action = 'hudCorners', fields = {}, recovery = false, focus = document.activeElement) {
        const ticket = ++request;
        const toggle = byId('context-window-button');
        hudPending = {ticket, action, recovery, focus: (corners.includes(focus) || (toggle && focus === toggle)) && focus};
        for (const select of corners) select.disabled = true;
        showRecentToggle();
        hudTimer = setTimeout(() => {
            if (hudPending?.ticket !== ticket) return;
            hudPending = hudPair = null;
            showRecentToggle();
            hudError.textContent = 'HUD positions unconfirmed. Reopen the menu to check.';
            hudError.hidden = false;
            if (!recovery) requestHud('hudCorners', {}, true, focus);
        }, panelTimeout);
        command(action, fields, ticket);
    }

    // The Info HUD tile shows On or Off, and its help offers the opposite.
    let infoHudPending = 0;
    function showInfoHud(button, visible) {
        button.setAttribute('aria-pressed', String(visible));
        button.querySelector('.panel-state').textContent = visible ? 'On' : 'Off';
        button.dataset.help = (visible ? 'Hide' : 'Show') + ' the Info HUD';
    }

    function receiveInfoHud(data) {
        const button = byId('info-hud-button');
        if (!infoHudPending || data.request !== infoHudPending || typeof data.visible !== 'boolean' || !button) return;
        infoHudPending = 0;
        button.removeAttribute('aria-busy');
        showInfoHud(button, data.visible);
        if (document.activeElement === button || button.matches(':hover')) showHelp(button);
    }

    function receiveHud(data) {
        if (!hudPending || data.request !== hudPending.ticket) return;
        const {action, recovery, focus} = hudPending;
        const {status, contextCorner, infoHudCorner, recentContext} = data;
        if (status === 'unavailable') {
            retireHud();
            hudError.textContent = 'HUD positions unavailable. Reopen the menu to retry.';
            hudError.hidden = false;
            return;
        }
        const read = action === 'hudCorners';
        const success = status === (read ? 'ready' : 'saved');
        if ((!success && (read || !['stale', 'write_failed', 'unconfirmed'].includes(status))) ||
            !validCorner(contextCorner) || !validCorner(infoHudCorner) || typeof recentContext !== 'boolean') return;
        clearTimeout(hudTimer);
        hudPending = null;
        hudPair = {contextCorner, infoHudCorner, recentContext};
        showRecentToggle();
        for (const select of corners) {
            select.value = String(hudPair[select.id]);
            select.disabled = false;
        }
        hudLayout.hidden = false;
        hudError.hidden = success && !recovery;
        hudError.textContent = recovery ? 'Request timed out. Showing reloaded positions.' :
            'Could not confirm the change. Showing current positions.';
        // A menu redraw replaces the switch; return focus to the new one.
        const target = focus?.isConnected ? focus : focus?.id && byId(focus.id);
        if (target && document.activeElement === document.body && !master.hidden) target.focus();
    }

    if (hasLayout) for (const select of corners) {
        ['Top Left', 'Top Right', 'Bottom Left', 'Bottom Right'].forEach((label, i) =>
            select.add(new Option(label, String(i))));
        select.onchange = () => {
            if (!hudPair) return;
            const value = select.value;
            select.value = String(hudPair[select.id]);
            if (hudPending || master.hidden || destination || disconnected || pendingClose ||
                !/^[0-3]$/.test(value) || value === select.value) return;
            requestHud(select.id, {value, ...hudPair});
        };
    }

    function showScene(open, persist = false) {
        if (!open) window.synthDropdown?.close(false);
        if (persist) writePref('synth_chat_drawer_scene', open ? '1' : '0');
        if (open && compactDrawers) showAdvanced(false, false);
        setDrawer(drawer, 'chat-scene-toggle', open);
    }

    const roleplaySection = byId('roleplay-section');
    const roleplayFields = Array.from(roleplaySection.querySelectorAll('[data-roleplay]'));
    const discardRoleplay = document.createElement('button');
    discardRoleplay.hidden = true;
    byId('profile-close').before(discardRoleplay);

    // Match the server's blank-field rule without stripping surrounding whitespace from real text.
    function roleplayValue(text) {
        return /[^ \t\n\r\v]/.test(text) ? text : '';
    }

    function roleplayChanged(field) {
        return roleplayValue(field.value) !== roleplayValue(field.dataset.saved);
    }

    function roleplayDirty() {
        return roleplayFields.some(roleplayChanged);
    }

    // The × keeps its place; its name says whether it goes back or, mid-save, closes the chat.
    function profileCloseLabel(label) {
        byId('profile-close').textContent = label === 'Back' ? '×' : label;
        byId('profile-close').classList.toggle('is-text', label !== 'Back');
        byId('profile-close').setAttribute('aria-label', label);
        byId('profile-close').title = label + ' (Esc)';
    }

    function closeProfile() {
        // The editor belongs only to the selected row in this frozen opening.
        discardRoleplay.hidden = true;
        for (const field of roleplayFields) field.value = field.dataset.saved = '';
        byId('roleplay-status').textContent = '';
        clearTimeout(profileTimer);
        dialog.hidden = true;
        byId('profile-refresh').hidden = true;
        profileCloseLabel('Back');
        chat.removeAttribute('aria-hidden');
        pendingProfile = 0;
        revision = '';
        settings.disabled = true;
        if (selected) selected.button.focus();
        selected = null;
    }

    const portraits = new Map();
    let retired = false;

    function clearPortraits() {
        retired = true;
        for (const img of portraits.values()) {
            img.onload = img.onerror = null;
            img.removeAttribute('src');
            img.remove();
        }
        portraits.clear();
    }

    // Native issues one read per published row. Keep its silhouette until local decode succeeds.
    function showPortrait({rid, request, jpeg_base64: bytes}) {
        if (retired || !session || !Number.isInteger(rid) || rid < 1 || rid > 16 || request !== rid ||
            portraits.has(rid) || typeof bytes !== 'string' || !bytes.length || bytes.length > 32768 ||
            bytes.length % 4 || !/^[A-Za-z0-9+/]+={0,2}$/.test(bytes)) return;
        const owner = session;
        const isWheel = owner.type === 'masterMenuSetState';
        const slot = isWheel
            ? rid === 1 && !byId('target').hidden && wheel.querySelector('.npc-wheel-portrait')
            : byId('chat-target-list').querySelector('[data-rid="' + rid + '"] .scene-avatar');
        if (!slot) return;
        const img = new Image();
        portraits.set(rid, img);
        img.alt = '';
        if (isWheel) img.id = 'npc-wheel-portrait';
        img.onload = img.onerror = event => {
            img.onload = img.onerror = null;
            if (owner !== session || portraits.get(rid) !== img || !slot.isConnected ||
                event.type !== 'load' || !img.naturalWidth || !img.naturalHeight ||
                img.naturalWidth > 128 || img.naturalHeight > 192) {
                img.removeAttribute('src');
                if (portraits.get(rid) === img) portraits.delete(rid);
                return;
            }
            slot.querySelector('.portrait-fallback')?.remove();
            if (isWheel) slot.querySelector('#npc-wheel-portrait')?.remove();
            slot.append(img);
        };
        img.src = 'data:image/jpeg;base64,' + bytes;
    }

    // Interact chooser (CHIM 4 interact.js 1:1 parity): Describe What You Do with an optional item and amount,
    // plus Compare/Give only when native exchange offers a transferable item. Never renders invented default actions.
    const picker = byId('interact-dialog');
    const itemChip = byId('interact-item'), quantity = byId('interact-amount'), compare = byId('interact-compare');
    const fields = byId('interact-fields'), progress = byId('interact-status'), leave = byId('interact-close');
    const give = byId('interact-give'), describe = byId('interact-send'), intent = byId('interact-intent');
    const amountWrap = byId('interact-amount-wrap'), bytes = byId('interact-bytes');
    const itemBox = byId('interact-picker'), itemSearch = byId('interact-picker-search'), itemList = byId('interact-picker-list');
    const actionsList = byId('interact-actions'), interactHint = byId('interact-hint');
    const interactTarget = byId('interact-target') || picker?.querySelector('.interact-target');
    const canPick = picker && itemChip && quantity && compare && fields && progress && leave && describe &&
        intent && amountWrap && bytes && itemBox && itemSearch && itemList && typeof picker.showModal === 'function';
    const ITEM_KINDS = [['weapon', 'Weapons'], ['apparel', 'Apparel'], ['aid', 'Aid'], ['ammo', 'Ammo'], ['misc', 'Misc']];
    const MAX_INTENT_BYTES = 1000;
    const SELECT_ARM_DELAY_MS = 350;
    let interactAvailable = false;
    let interactArmedAt = 0;
    // The rows of this opening, the chosen row (-1 for none), an unsent description and one in flight.
    let offered = [], chosen = -1, keptDraft = '', sentDraft = '';
    const utf8Bytes = text => new TextEncoder().encode(text).length;
    const validItem = item => item && typeof item.name === 'string' && item.name.trim() && item.name.length <= 255 &&
        Number.isSafeInteger(item.count) && item.count >= 1 && ITEM_KINDS.some(([kind]) => kind === item.kind) &&
        typeof item.transfer === 'boolean' && Number.isSafeInteger(item.value);
    function syncInteractAvailability() {
        const masterInteract = byId('interact-button');
        if (masterInteract) {
            const npcReady = Boolean(wheelNpc && wheelNpc.managed === true && !wheelNpc.dead && wheelNpc.active === true);
            masterInteract.disabled = !npcReady || !interactAvailable;
            if (!wheelNpc) masterInteract.dataset.help = 'Look at an active NPC to interact.';
            else if (wheelNpc.dead) masterInteract.dataset.help = 'Not available for dead characters.';
            else if (!wheelNpc.active) masterInteract.dataset.help = 'Activate ' + wheelNpc.name + ' first.';
            else if (!interactAvailable) masterInteract.dataset.help = 'Interact is not ready for ' + wheelNpc.name + ' yet.';
            else masterInteract.dataset.help = 'Choose an interaction with ' + wheelNpc.name;
        }
        const slot = wheel.querySelector('[data-slot=interact]');
        if (slot && !slot.hidden) {
            slot.setAttribute('aria-disabled', String(slotDisabled(slot)));
            const idx = choices.indexOf(slot);
            if (idx >= 0) byId('npc-wheel-sectors').children[idx]?.classList.toggle('is-disabled', slotDisabled(slot));
            if (slot.classList.contains('is-selected')) selectWheelSlot(slot);
        }
    }
    function clearInteractActions() {
        if (actionsList) {
            actionsList.replaceChildren();
            actionsList.hidden = true;
        }
    }
    function retirePicker() {
        interactAvailable = false;
        syncInteractAvailability();
        if (!canPick) return;
        clearInteractActions();
        closeItems();
        picker.dataset.busy = 'false';
        if (picker.open) picker.close();
    }
    function closeItems() {
        itemBox.hidden = true;
        itemChip.setAttribute('aria-expanded', 'false');
        itemList.replaceChildren();
        itemSearch.value = '';
    }
    // The chip names the choice; Compare and Give appear only for an item the game can move.
    function updateChoice() {
        const item = offered[chosen];
        itemChip.textContent = item ? 'Item: ' + item.name : 'No Item';
        amountWrap.hidden = !item || item.count <= 1;
        const canTransfer = !fields.hidden && item?.transfer === true;
        compare.hidden = !canTransfer;
        if (give) give.hidden = !canTransfer;
        quantity.max = String(Math.min(1000000, item?.count || 1));
        quantity.value = '1';
    }
    function updateBytes() {
        const used = utf8Bytes(intent.value);
        bytes.textContent = used > MAX_INTENT_BYTES * 0.8 ? used + ' of ' + MAX_INTENT_BYTES : '';
        bytes.dataset.over = String(used > MAX_INTENT_BYTES);
    }
    // Draws the rows matching the search under Fallout's inventory headings, with None first. Text nodes only.
    function renderItems() {
        const filter = itemSearch.value.trim().toLowerCase();
        const row = (index, name, detail) => {
            const li = document.createElement('li');
            li.className = 'interact-picker-row';
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', String(index === chosen));
            li.dataset.row = String(index);
            li.tabIndex = -1;
            const label = document.createElement('span');
            label.className = 'interact-picker-name';
            label.textContent = name;
            li.append(label);
            if (detail) {
                const note = document.createElement('span');
                note.className = 'interact-picker-detail';
                note.textContent = detail;
                li.append(note);
            }
            return li;
        };
        const rows = [row(-1, 'None')];
        for (const [kind, heading] of ITEM_KINDS) {
            const matches = offered.map((item, index) => [item, index])
                .filter(([item]) => item.kind === kind && (!filter || item.name.toLowerCase().includes(filter)));
            if (!matches.length) continue;
            const title = document.createElement('li');
            title.className = 'interact-picker-heading';
            title.setAttribute('role', 'presentation');
            title.textContent = heading;
            rows.push(title, ...matches.map(([item, index]) => row(index, item.count > 1 ? item.name + ' (' + item.count + ')' : item.name,
                [item.value > 0 ? item.value + ' caps' : '', item.transfer ? '' : 'Describe only'].filter(Boolean).join(' · '))));
        }
        itemList.replaceChildren(...rows);
    }
    function openItems() {
        if (!picker.open || fields.hidden) return;
        if (!itemBox.hidden) {
            closeItems();
            itemChip.focus();
            return;
        }
        itemBox.hidden = false;
        itemChip.setAttribute('aria-expanded', 'true');
        renderItems();
        itemSearch.focus();
    }
    function pickItem(index) {
        chosen = index >= 0 && index < offered.length ? index : -1;
        closeItems();
        updateChoice();
        intent.focus();
    }
    // Ends the choosing state; keeps an unsent description for the next opening.
    const outcome = byId('interact-outcome');
    function busy(text) {
        if (outcome) outcome.hidden = true;
        if (!fields.hidden && intent.value.trim()) keptDraft = intent.value;
        clearInteractActions();
        closeItems();
        fields.hidden = true;
        compare.hidden = true;
        if (give) give.hidden = true;
        describe.hidden = true;
        if (interactHint) interactHint.hidden = true;
        picker.dataset.busy = 'true';
        leave.textContent = 'Cancel';
        leave.focus();
        progress.textContent = text;
    }
    function showPicker(data) {
        if (!canPick || destination || session.type !== 'masterMenuSetState' || wheelNpc?.active !== true || wheelNpc.dead) return;
        if (data.state === 'available') {
            interactAvailable = true;
            syncInteractAvailability();
            return;
        }
        if (!picker.open) return;
        const name = byId('npc-wheel-name').textContent;
        // An empty list still opens the chooser: the player can describe an action with no item (CHIM 4 view 4).
        const rawItems = data.items === undefined ? [] : data.items;
        if (data.state === 'choose' && Array.isArray(rawItems) && rawItems.length <= 512 && rawItems.every(validItem)) {
            if (!fields.hidden) return;
            picker.dataset.busy = 'false';
            offered = rawItems;
            chosen = -1;
            // CHIM 4 interact.js view 4 parity: Interact is Describe What You Do alone; never show default action lists.
            clearInteractActions();
            progress.textContent = typeof data.message === 'string' && data.message.trim() ? data.message.trim() : '';
            intent.value = keptDraft;
            keptDraft = '';
            updateBytes();
            fields.hidden = false;
            updateChoice();
            describe.hidden = false;
            if (interactHint) interactHint.hidden = false;
            leave.textContent = 'Cancel';
            interactArmedAt = Date.now() + SELECT_ARM_DELAY_MS;
            intent.focus();
            return;
        }
        if (data.state === 'refused' && sentDraft) keptDraft = sentDraft;
        sentDraft = '';
        picker.dataset.busy = 'false';
        clearInteractActions();
        closeItems();
        fields.hidden = true;
        compare.hidden = true;
        if (give) give.hidden = true;
        describe.hidden = true;
        if (interactHint) interactHint.hidden = true;
        const item = offered[chosen];
        const state = data.state === 'compared' && !item ? 'unavailable' : data.state;
        const label = {
            compared: 'Done', given: 'Done', done: 'Done', succeeded: 'Done',
            sent: 'Sent',
            uncertain: 'Transfer Unconfirmed',
            refused: 'Not Sent',
            empty: 'Nothing Happened', skipped: 'Nothing Happened'
        }[state] || 'Could Not Complete';
        const nativeMsg = typeof data.message === 'string' && data.message.trim() ? data.message.trim().slice(0, 600) : '';
        const text = nativeMsg || (state === 'compared' ?
            item.name + '. ' + name + ' carries ' + data.count + ' of this base item, ' +
            (data.count >= quantity.valueAsNumber ? 'enough for ' : 'short of ') + 'the selected ' + quantity.value + '.' :
            state === 'given' ? 'Both inventories verified. Gave ' + quantity.value + ' to ' + name + '.' :
            state === 'sent' ? 'Your action went to ' + name + '. Closing so you can watch their reaction.' :
            state === 'done' || state === 'succeeded' ? 'Completed.' :
            state === 'uncertain' ? 'Check both inventories before trying again.' :
            state === 'refused' ? 'Use a spoken chat mode, wait for the current reply, then reopen the wheel.' :
            state === 'empty' || state === 'skipped' ? 'No eligible items to compare.' : 'Action unavailable. Reopen the wheel to try again.');
        if (outcome) {
            progress.textContent = '';
            outcome.dataset.outcome = state;
            byId('interact-outcome-label').textContent = label;
            byId('interact-outcome-message').textContent = text;
            outcome.hidden = false;
        } else progress.textContent = label + '. ' + text;
        leave.textContent = 'Close';
        interactArmedAt = Date.now() + SELECT_ARM_DELAY_MS;
        leave.focus();
    }
    // Both transfer choices need an item the game can move and a whole amount within its count.
    function amountReady() {
        return picker.open && !fields.hidden && offered[chosen]?.transfer === true && quantity.reportValidity() &&
            Number.isSafeInteger(quantity.valueAsNumber) && quantity.valueAsNumber <= offered[chosen].count;
    }
    function openInteract() {
        if (!canPick || !interactAvailable || destination || picker.open || disconnected || pendingClose) return;
        offered = [];
        chosen = -1;
        clearInteractActions();
        closeItems();
        fields.hidden = true;
        compare.hidden = true;
        if (give) give.hidden = true;
        describe.hidden = true;
        if (interactHint) interactHint.hidden = true;
        if (interactTarget) interactTarget.textContent = byId('npc-wheel-name').textContent;
        if (outcome) outcome.hidden = true;
        picker.dataset.busy = 'true';
        progress.textContent = 'Finding what you can do...';
        leave.textContent = 'Cancel';
        picker.showModal();
        interactArmedAt = Date.now() + SELECT_ARM_DELAY_MS;
        leave.focus();
        command('interact');
    }
    if (canPick) {
        if (give) give.onclick = () => {
            if (Date.now() < interactArmedAt || !amountReady()) return;
            busy('Resuming and checking permission to give...');
            command('give', {row: chosen + 1, amount: quantity.valueAsNumber});
        };
        compare.onclick = () => {
            if (Date.now() < interactArmedAt || !amountReady()) return;
            busy('Resuming and checking inventories...');
            command('compare', {row: chosen + 1, amount: quantity.valueAsNumber});
        };
        // The description goes to the NPC as an action, not speech, with the chosen item and amount when there is one.
        describe.onclick = () => {
            if (Date.now() < interactArmedAt || !picker.open || fields.hidden) return;
            const text = intent.value.replace(/\r/g, '').trim();
            if (!text) {
                progress.textContent = 'Describe what you do first.';
                intent.focus();
                return;
            }
            if (utf8Bytes(text) > MAX_INTENT_BYTES || text.includes('\0')) {
                progress.textContent = 'Too long. Shorten your description.';
                intent.focus();
                return;
            }
            const item = offered[chosen];
            if (item && (!quantity.reportValidity() || !Number.isSafeInteger(quantity.valueAsNumber) ||
                quantity.valueAsNumber > item.count)) return;
            sentDraft = intent.value;
            intent.value = '';
            busy('Resuming and sending...');
            command('describe', {text, row: item ? chosen + 1 : 0, amount: item ? quantity.valueAsNumber : 1});
        };
        leave.onclick = () => {
            // A description that was not sent is offered again at the next opening.
            if (!fields.hidden && intent.value.trim()) keptDraft = intent.value;
            command('close');
        };
        picker.oncancel = event => {
            event.preventDefault();
            if (!itemBox.hidden) {
                closeItems();
                itemChip.focus();
                return;
            }
            leave.onclick();
        };
        itemChip.onclick = openItems;
        intent.addEventListener('input', updateBytes);
        itemSearch.addEventListener('input', renderItems);
        itemList.addEventListener('click', event => {
            const row = event.target.closest?.('.interact-picker-row');
            if (row) pickItem(Number(row.dataset.row));
        });
        // The pointer moves focus, so only one row is ever highlighted.
        itemList.addEventListener('mousemove', event => {
            const row = event.target.closest?.('.interact-picker-row');
            if (row && document.activeElement !== row) row.focus();
        });
        // Enter sends from the description and Shift+Enter adds a line; arrows and Enter work the item list.
        picker.addEventListener('keydown', event => {
            if (event.isComposing) return;
            const active = document.activeElement;
            if (active === intent && event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                if (!event.repeat && Date.now() >= interactArmedAt) describe.onclick();
                return;
            }
            if (!itemBox.hidden && (active === itemSearch || itemList.contains(active))) {
                const rows = [...itemList.querySelectorAll('.interact-picker-row')];
                const at = rows.indexOf(active);
                if (event.key === 'ArrowDown' || event.key === 'Home' || event.key === 'End') {
                    event.preventDefault();
                    rows[event.key === 'Home' ? 0 : event.key === 'End' ? rows.length - 1 : Math.min(rows.length - 1, at + 1)]?.focus();
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    (at > 0 ? rows[at - 1] : itemSearch).focus();
                } else if ((event.key === 'Enter' || (event.key === ' ' && active !== itemSearch)) && at >= 0) {
                    event.preventDefault();
                    if (!event.repeat) pickItem(Number(rows[at].dataset.row));
                }
                return;
            }
            if ((event.key === 'Enter' || event.key === ' ') && outcome && !outcome.hidden &&
                active !== itemChip && active !== quantity) {
                event.preventDefault();
                if (!event.repeat && Date.now() >= interactArmedAt) leave.onclick();
            }
        });
        window.addEventListener('blur', () => { if (picker.open) leave.onclick(); });
        document.addEventListener('visibilitychange', () => { if (picker.open && document.hidden) leave.onclick(); });
    }

    // Only a host offer for this opening exposes the exchange. Fallout controls item selection.
    const exchangeDialog = byId('exchange-dialog');
    const exchangeConfirm = byId('exchange-confirm');
    const exchangeReady = exchangeDialog && exchangeConfirm && byId('exchange-cancel') &&
        byId('exchange-title') && byId('exchange-detail') && typeof exchangeDialog.showModal === 'function';
    let exchangeAvailable = false;
    function syncExchangeAvailability() {
        const otherSlot = wheel.querySelector('[data-slot=other]');
        if (otherSlot && wheelNpc?.managed === true) {
            otherSlot.setAttribute('aria-disabled', String(slotDisabled(otherSlot)));
            const idx = choices.indexOf(otherSlot);
            if (idx >= 0) byId('npc-wheel-sectors').children[idx]?.classList.toggle('is-disabled', slotDisabled(otherSlot));
        }
        const exchSlot = wheel.querySelector('[data-slot=exchange]');
        if (exchSlot && inOther) {
            layoutWheel(true, document.activeElement?.dataset?.slot || 'back');
        }
    }
    function retireExchange() {
        retirePicker();
        exchangeAvailable = false;
        if (!exchangeReady) return;
        if (exchangeDialog.open) exchangeDialog.close();
    }
    function openExchange() {
        if (!exchangeReady || !exchangeAvailable || destination || exchangeDialog.open || disconnected || pendingClose) return;
        byId('exchange-title').textContent = 'Exchange Items?';
        byId('exchange-detail').textContent = 'Open the trade screen with ' + byId('npc-wheel-name').textContent + '. The game keeps running until it opens.';
        exchangeConfirm.disabled = false;
        exchangeDialog.showModal();
        byId('exchange-cancel').focus();
    }
    if (exchangeReady) exchangeConfirm.onclick = () => {
        if (!exchangeDialog.open || exchangeConfirm.disabled) return;
        exchangeConfirm.disabled = true;
        byId('exchange-detail').textContent = 'Checking the recipient...';
        command('exchangeConfirm');
    };
    function cancelExchange() {
        if (!exchangeDialog.open) return;
        retireExchange();
        command('exchangeCancel');
    }
    if (exchangeReady) byId('exchange-cancel').onclick = cancelExchange;
    if (exchangeReady && byId('exchange-close')) byId('exchange-close').onclick = cancelExchange;
    if (exchangeReady) exchangeDialog.oncancel = event => { event.preventDefault(); cancelExchange(); };

    function reset() {
        window.synthDropdown?.close(false);
        retireExchange();
        retireHud();
        infoHudPending = 0;
        dismissDiscard();
        lastEditor = null;
        voiceRevision = 0;
        utilitiesHelpTip?.hide();
        byId('voice-status').textContent = VOICES_IDLE;
        byId('voice-counts').textContent = '';
        if (byId('voice-bar')) byId('voice-bar').style.width = '0%';
        byId('voice-card')?.classList.remove('running');
        byId('voice-send').disabled = false;
        byId('voice-stop').disabled = true;
        initRevision = locationsRevision = questsRevision = 0;
        disarmQuests();
        for (const card of ['init', 'locations', 'quests']) {
            byId(`${card}-card`).hidden = true;
            byId(`${card}-card`).classList.remove('running');
        }
        byId('init-status').textContent = INIT_IDLE;
        byId('locations-status').textContent = LOCATIONS_IDLE;
        byId('quests-status').textContent = QUESTS_IDLE;
        byId('map-tiles-status').textContent = MAP_TILES_IDLE;
        byId('map-tiles-card').hidden = false;
        byId('map-tiles-card').classList.remove('running');
        for (const card of ['init', 'locations', 'map-tiles']) {
            byId(`${card}-counts`).textContent = '';
            if (byId(`${card}-bar`)) byId(`${card}-bar`).style.width = '0%';
            byId(`${card}-start`).disabled = false;
            byId(`${card}-stop`).disabled = true;
        }
        byId('quests-stop').disabled = false;
        clearPlace();
        hideItemNpc();
        itemNpc.pending = 0;
        life.clear();
        diaries.clear();
        creator.clear();
        endSaved('', false);
        savedToggle.disabled = false;
        byId('saved-tools').hidden = true;
        clearTimeout(controlTimer);
        clearMood();
        clearTimeout(lineDeleteTimer);
        lineDeleting = 0;
        lineDeleteRow = hypnosis = null;
        hypnosisArmed = false;
        hypnosisConfirmText = '';
        chatBglPending = null;
        chatBglOn = null;
        chatPlayerPortrait = '';
        if (byId('chat-bgl')) byId('chat-bgl').hidden = true;
        if (byId('chat-director-chip')) byId('chat-director-chip').hidden = true;
        if (byId('lines')) byId('lines').classList.remove('hide-vanilla');
        smartWaitArmed = false;
        oneShotSpeech = 'STANDARD';
        spectatorOn = false;
        spectatorPending = 0;
        chatCanFollow = chatSpectatorOffered = chatAssistantOffered = false;
        setVisionMenuOpen(false, false);
        if (byId('chat-vision-wrap')) byId('chat-vision-wrap').hidden = true;
        if (typeof resetWheelSwitches === 'function') resetWheelSwitches();
        message.placeholder = 'Say something...';
        byId('chat-hypnosis-undo').hidden = true;
        controlRequest = 0;
        clearSuggestions(false);
        replyMode = false;
        controlsBusy = false;
        clearTimeout(noteTimer);
        clearPortraits();
        closeProfile();
        narratorTab.clear();
        session = null;
        disconnected = false;
        pendingClose = null;
        destination = '';
        pendingSend = pendingNote = 0;
        byId('context-bar').hidden = true;
        byId('context-status').textContent = '';
        following = true;
        unread.clear();
        newContext.hidden = true;
        showContext(true);
        savingNote = false;
        noteIntent = null;
        note.dataset.saved = '';
        byId('description').classList.remove('has-note');
        writing = false;
        byId('npc-wheel-chips').replaceChildren();
        resetWheelRing();
        for (const slot of slots) {
            slot.hidden = slot.hasAttribute('data-other');
            slot.removeAttribute('aria-disabled');
            delete slot.dataset.available;
        }
        utilities.hidden = master.hidden = wheel.hidden = chat.hidden = byId('status').hidden = true;
        document.body.classList.remove('open');
        showScene(false);
        byId('lines').textContent = byId('chat-target-list').textContent = '';
        const objectList = byId('chat-object-list');
        if (objectList) {
            objectList.replaceChildren();
            objectList.hidden = true;
        }
        objectChoices = [];
        selectedObject = 0;
        byId('recipient').classList.remove('is-nobody');
        nobodyChat = narratorChat = false;
        currentChatMode = 'STANDARD';
        currentAudience = 'normal';
        message.value = note.value = '';
        byId('send-status').textContent = byId('note-status').textContent = '';
        message.disabled = byId('send').disabled = byId('send').hidden = false;
        byId('query').hidden = true;
        disarmHalt();
        byId('chat-controls').hidden = byId('chat-ai').hidden = true;
        byId('controls-status').textContent = '';
        byId('chat-vanilla-dialogue').hidden = true;
        byId('chat-vanilla-dialogue').onclick = null;
        if (byId('audience-section')) byId('audience-section').hidden = true;
        showAdvanced(false);
    }

    function showAdvanced(open, persist = false) {
        if (persist) writePref('synth_chat_drawer_advanced', open ? '1' : '0');
        if (!open) {
            window.synthDropdown?.close(false);
            disarmHalt();
            if (advanced.contains(options)) {
                // Keep the outcome of a delete cut short by closing the drawer readable.
                if (savedRequest) {
                    endSaved();
                    if (byId('saved-result').textContent) byId('controls-status').textContent = byId('saved-result').textContent;
                }
            }
        }
        if (open && compactDrawers) showScene(false, false);
        setDrawer(advanced, 'chat-advanced-toggle', open);
    }

    const haltPrompt = 'Press Confirm to stop all AI replies and orders.';
    // The status Halt's prompt covers, kept current by showControls until the prompt goes.
    let haltCovered = '';

    function disarmHalt() {
        clearTimeout(haltTimer);
        if (byId('controls-status').textContent === haltPrompt) byId('controls-status').textContent = haltCovered;
        byId('chat-halt').classList.remove('armed');
        byId('chat-halt').textContent = 'Halt AI Actions';
    }

    // Delivery and note reconciliation continue while the user decides.
    function hasDraft() {
        return message.value !== '' || note.value !== note.dataset.saved || noteIntent !== null || narratorTab.dirty();
    }

    function dismissDiscard() {
        if (!discard) return;
        byId('discard-close').onclick = null;
        if (discard.open) discard.close();
    }

    function keepEditing() {
        dismissDiscard();
        if (!dialog.hidden) return byId('profile-close').focus();
        if (pendingSend) return byId('query').focus();
        if (lastEditor === note && !note.disabled) {
            showScene(true);
            showDescription(true);
            note.focus();
        } else if (!message.disabled && can('send')) message.focus();
        else byId('chat-scene-toggle').focus();
    }

    function refreshDiscard() {
        if (!discard?.open) return;
        if (!hasDraft()) return keepEditing();
        byId('discard-warning').textContent = pendingSend ?
            'Delivery is unconfirmed. Keep editing to check delivery. Closing cannot cancel a send.' :
            noteIntent !== null ? 'The Scene update may still finish. Local drafts will be lost.' :
            'Unsent text and unsaved Scene changes will be lost.';
    }

    if (discard) {
        byId('keep-chat').onclick = keepEditing;
        discard.oncancel = event => {
            event.preventDefault();
            keepEditing();
        };
    }

    // Keep any host action local to this prompt and forget it on cancellation or retirement.
    function requestClose(action = close, label = 'Close') {
        if (!discard?.showModal || chat.hidden || disconnected || pendingClose || !hasDraft()) return action();
        byId('discard-close').textContent = 'Discard And ' + label;
        byId('discard-close').onclick = () => {
            dismissDiscard();
            action();
        };
        discard.showModal();
        refreshDiscard();
    }

    function close() {
        if (!session) return;
        const {opening, token, generation} = session;
        // The wheel allows only one outstanding chat transition. Its reply may still be queued.
        retireHud();
        const awaitingChat = destination && !['browserHome', 'serverPlayer', 'serverNarrators', 'serverNarratorDiary', 'plugins', 'serverLife', 'serverLifeHistory', 'voiceImport', 'voiceCancel', 'initializeStart', 'initializeStop', 'locationsExport', 'locationsStop', 'mapTilesStart', 'mapTilesStop', 'questsStopAll', 'npcActivate', 'npcDeactivate', 'npcPortrait', 'npcDiary', 'npcUpdate', 'npcWait', 'npcFollow'].includes(destination);
        const transition = awaitingChat && session.type === 'masterMenuSetState' ? {chatRequest: request} : {};
        // A retry must retain the original parent request even if chat has since opened.
        pendingClose ??= {action: 'close', opening, token, generation, request: ++request, ...transition};
        if (post(pendingClose)) reset();
    }

    // Item NPC: the panel replaces the menu's buttons until Back. The plugin sends the item list at
    // opening; Create NPC sends the chosen position, a queued NPC closes the menu, and a refusal comes back as itemNpcState.
    const itemNpc = {
        panel: byId('object-npc-panel'), item: byId('object-npc-item'), itemField: byId('object-npc-item-field'),
        missing: byId('object-npc-missing'), name: byId('object-npc-name'), bio: byId('object-npc-bio'),
        voice: byId('object-npc-voice'), private: byId('object-npc-private'), create: byId('object-npc-create'),
        status: byId('object-npc-status'), items: [], pending: 0
    };
    const MAX_ITEM_NPC_ITEMS = 24;

    function itemNpcStatus(text) {
        itemNpc.status.textContent = text;
        itemNpc.status.hidden = !text;
    }

    function hideItemNpc() {
        master.classList.remove('item-npc-open');
        itemNpc.panel.hidden = true;
    }

    function showItemNpc() {
        window.synthDropdown?.close(false);
        master.classList.add('item-npc-open');
        itemNpc.panel.hidden = false;
        showHelp();
        const any = itemNpc.items.length > 0;
        itemNpc.itemField.hidden = !any;
        itemNpc.missing.hidden = any;
        itemNpc.create.disabled = !any || itemNpc.pending !== 0;
        (any ? itemNpc.name : byId('object-npc-back')).focus();
    }

    function fillItemNpc(state) {
        const items = state?.items;
        itemNpc.items = Array.isArray(items) && items.length <= MAX_ITEM_NPC_ITEMS && items.every(name => typeof name === 'string')
            ? items.map(name => name.slice(0, 160)) : [];
        itemNpc.item.replaceChildren(...itemNpc.items.map((name, index) => {
            const option = document.createElement('option');
            option.value = String(index);
            option.textContent = name;
            return option;
        }));
        itemNpc.name.value = itemNpc.bio.value = itemNpc.voice.value = '';
        itemNpc.private.checked = false;
        itemNpc.pending = 0;
        itemNpcStatus('');
    }

    function itemNpcState(data) {
        if (!itemNpc.pending || data.request !== itemNpc.pending || typeof data.message !== 'string') return;
        itemNpc.pending = 0;
        itemNpc.create.disabled = itemNpc.items.length === 0;
        itemNpcStatus(data.message.slice(0, 300));
        if (!itemNpc.panel.hidden) (itemNpc.create.disabled ? itemNpc.name : itemNpc.create).focus();
    }

    byId('object-npc-back').onclick = () => {
        hideItemNpc();
        byId('object-npc-button')?.focus();
    };
    itemNpc.name.oninput = () => itemNpcStatus('');
    itemNpc.create.onclick = () => {
        if (!session || session.type !== 'masterMenuSetState' || itemNpc.panel.hidden || destination || disconnected ||
            pendingClose || itemNpc.pending || !can('itemNpc')) return;
        const index = Number(itemNpc.item.value);
        if (!Number.isInteger(index) || index < 0 || index >= itemNpc.items.length) return;
        const name = itemNpc.name.value.trim();
        if (!name) {
            itemNpcStatus('Type a name first.');
            itemNpc.name.focus();
            return;
        }
        const ticket = ++request;
        itemNpc.pending = ticket;
        itemNpc.create.disabled = true;
        itemNpcStatus('');
        command('itemNpcCreate', {item: index, name, bio: itemNpc.bio.value.trim(), voice: itemNpc.voice.value,
            private: itemNpc.private.checked}, ticket);
    };

    // No-target chat: opened with nobody in range. The plugin already falls back to the nearest NPC who can
    // hear the player, so there is nobody to pick and nothing can be sent; Close or Esc closes the menu.
    function showNobodyChat() {
        nobodyChat = true;
        master.hidden = true;
        chat.hidden = false;
        byId('recipient').textContent = byId('recipient').title = 'Nobody';
        byId('recipient').classList.add('is-nobody');
        byId('chat-continue').hidden = byId('chat-advanced-toggle').hidden = true;
        if (groupTools) groupTools.hidden = true;
        byId('composer').hidden = false;
        message.disabled = byId('send').disabled = true;
        message.placeholder = 'Nobody nearby can hear you. Look at an NPC and open the chat again.';
        const empty = document.createElement('li');
        empty.className = 'scene-empty';
        empty.textContent = 'No NPCs nearby.';
        byId('chat-target-list').replaceChildren(empty);
        const quiet = document.createElement('p');
        quiet.className = 'chat-empty';
        quiet.textContent = 'Nothing said yet.';
        byId('lines').replaceChildren(quiet);
        showScene(true);
        showDescription(false);
        chat.querySelector('.thread [data-close]').focus();
    }

    // The chat opened with no NPC while the private narrator can answer. Sets up the empty
    // NPC list and narrator state without overriding an explicit or saved Scene Note tab.
    function showNarratorChat(activateTab = true) {
        narratorChat = true;
        const empty = document.createElement('li');
        empty.className = 'scene-empty';
        empty.textContent = 'No NPCs nearby.';
        byId('chat-target-list').replaceChildren(empty);
        const quiet = document.createElement('p');
        quiet.className = 'chat-empty';
        quiet.textContent = 'Nothing said yet.';
        if (!byId('lines').childElementCount) byId('lines').replaceChildren(quiet);
        if (activateTab) {
            showDescription(false);
            showNarratorTab();
        }
        syncNarratorChat();
    }

    // Update recipient pill and placeholder when no NPC is targeted (untargeted modes or narrator).
    function syncUntargetedChat() {
        if (sceneRows.length || selectedObject > 0) return;
        const recipient = byId('recipient');
        if (currentChatMode === 'NARRATOR') {
            recipient.textContent = recipient.title = 'The Narrator';
            recipient.classList.remove('is-nobody');
            message.placeholder = 'Say something to The Narrator...';
        } else if (currentChatMode === 'INJECTION_LOG') {
            recipient.textContent = recipient.title = 'Context Log';
            recipient.classList.remove('is-nobody');
            message.placeholder = 'Log a context note...';
        } else if (currentAudience === 'everyone') {
            recipient.textContent = recipient.title = 'Everyone';
            recipient.classList.remove('is-nobody');
            message.placeholder = 'Say something to everyone nearby...';
        } else if (narratorChat) {
            return syncNarratorChat();
        } else {
            recipient.textContent = recipient.title = 'Nobody';
            recipient.classList.add('is-nobody');
            message.placeholder = 'Nobody nearby can hear you. Look at an NPC and open the chat again.';
        }
        syncControls();
    }

    // Who the no-NPC chat's line goes to, kept in step with the Narrator tab's Talking row.
    function syncNarratorChat() {
        if (!narratorChat) return;
        if (isUntargetedSendMode()) return syncUntargetedChat();
        const answering = narratorTab.answering();
        const recipient = byId('recipient');
        recipient.textContent = recipient.title = answering || 'Nobody';
        recipient.classList.toggle('is-nobody', !answering);
        const available = narratorTab.available();
        message.placeholder = answering ? 'Say something to ' + answering + '...' : available === false ?
            'Nobody nearby can hear you. Look at an NPC and open the chat again.' : narratorTab.empty() ?
            'Nobody nearby can hear you. Create a narrator under Edit Narrators, then Make Active.' :
            'Nobody nearby can hear you. Press Talk on a narrator to speak to it.';
        // A server without the narrator keeps the plain no-target state.
        if (available === false && byId('show-npcs').getAttribute('aria-pressed') !== 'true') showDescription(false);
        syncControls();
    }

    function showMenu(data) {
        if (hasLayout && data.hudCorners && Number.isInteger(data.hudCorners.contextCorner) &&
            Number.isInteger(data.hudCorners.infoHudCorner) && typeof data.hudCorners.recentContext === 'boolean') {
            hudPair = {
                contextCorner: data.hudCorners.contextCorner,
                infoHudCorner: data.hudCorners.infoHudCorner,
                recentContext: data.hudCorners.recentContext
            };
            hudLayout.hidden = false;
            setDetailsOpen(hudLayout, false);
            hudError.hidden = true;
            for (const select of corners) {
                select.value = String(hudPair[select.id]);
                select.disabled = false;
            }
        } else if (hasLayout && corners.every(select => can(select.id))) {
            setDetailsOpen(hudLayout, false);
            requestHud();
        }
        hideItemNpc();
        fillItemNpc(can('itemNpc') ? data.itemNpc : null);
        const npc = data.npc;
        wheelNpc = npc || null;
        const wheelReady = Boolean(npc && typeof npc.name === 'string' && npc.name);
        const available = wheelReady && npc.managed === true && !npc.dead && npc.active === true && can('chat');
        primarySlot = npc?.active || npc?.dead ? 'talk' : 'npcActivate';
        byId('master-menu-server').textContent = data.server ? 'Connected' : 'Not connected';
        byId('master-menu-server').classList.toggle('offline', !data.server);
        // Shown as plain text (e.g. 1.0.0); a missing or over-long version leaves the footer line blank.
        const rawVersion = typeof data.modVersion === 'string' && data.modVersion.length <= 64 ? data.modVersion.trim() : '';
        const modVersion = rawVersion.replace(/^Mod\s+/i, '').replace(/^(\d+\.\d+\.\d+)\.0$/, '$1');
        byId('plugin-version').textContent = modVersion;
        byId('target').hidden = !wheelReady;
        byId('target-name').textContent = byId('npc-wheel-name').textContent = npc?.name || '';
        // Detail line: race · location, each shown only when the host sends it.
        const race = typeof npc?.race === 'string' && npc.race.length <= 64 ? npc.race : '';
        byId('npc-wheel-detail').textContent = [race, npc?.location || ''].filter(Boolean).join(' · ');
        const chips = byId('npc-wheel-chips');
        chips.replaceChildren();
        if (npc) {
            for (const [show, label, cls] of [
                [npc.dead === true, 'Dead', ''],
                [npc.active === true && !npc.dead, 'SYNTH On', 'is-good'],
                [npc.managed === true && !npc.active && !npc.dead, 'SYNTH Off', ''],
                [npc.managed !== true && !npc.dead, 'Not in SYNTH', ''],
                [npc.follower === true, 'Companion', 'is-gold']
            ]) {
                if (!show) continue;
                const chip = document.createElement('span');
                if (cls) chip.className = cls;
                chip.textContent = label;
                chips.append(chip);
            }
        }
        // Fallback portrait URL from server until a local base64 headshot arrives.
        const wheelPortraitBox = wheel.querySelector('.npc-wheel-portrait');
        if (wheelPortraitBox) {
            wheelPortraitBox.querySelector('.portrait-fallback')?.remove();
            if (wheelReady && typeof npc.portraitUrl === 'string' && /^https?:\/\/[^\s"'<>]+$/.test(npc.portraitUrl)) {
                const fallbackImg = new Image();
                fallbackImg.alt = '';
                fallbackImg.className = 'portrait-fallback';
                fallbackImg.onerror = () => fallbackImg.remove();
                fallbackImg.src = npc.portraitUrl;
                wheelPortraitBox.append(fallbackImg);
            }
        }
        resetWheelRing();
        setupWheelSwitches(npc);
        for (const slot of slots) {
            if (slot.hasAttribute('data-other')) slot.hidden = true;
        }
        const activateSlot = wheel.querySelector('[data-slot=npcActivate]');
        if (activateSlot) activateSlot.hidden = !wheelReady || primarySlot !== 'npcActivate';
        wheel.querySelector('[data-slot=talk]').hidden = !wheelReady || primarySlot !== 'talk';
        // Keep all 6 core main-ring slots visible (disabled with aria-disabled="true" when unavailable) so the ring never collapses.
        const interactSlot = wheel.querySelector('[data-slot=interact]');
        if (interactSlot) interactSlot.hidden = !wheelReady;
        wheel.querySelector('[data-slot=profile]').hidden = !wheelReady;
        wheel.querySelector('[data-slot=npcBackgroundLife]').hidden = !wheelReady;
        const diarySlot = wheel.querySelector('[data-slot=npcDiary]');
        if (diarySlot) diarySlot.hidden = !wheelReady;
        const otherSlot = wheel.querySelector('[data-slot=other]');
        if (otherSlot) otherSlot.hidden = !wheelReady;
        byId('shortcuts').replaceChildren();
        const headerActions = master.querySelector('.menu-header-actions');
        headerActions.querySelectorAll('.menu-gear').forEach(node => node.remove());
        const headerButtons = {};
        const makeTile = (id, label, helpText, pathD, onClick) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.id = id;
            button.className = 'setting-btn';
            const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            icon.setAttribute('viewBox', '0 0 24 24');
            icon.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(icon.namespaceURI, 'path');
            path.setAttribute('d', pathD);
            icon.append(path);
            button.append(icon, label);
            button.dataset.help = helpText;
            button.onclick = onClick;
            return button;
        };
        // Fixed 12-tile Master Menu grid (CHIM 4 parity): always render Chat and Interact (disabled when unavailable).
        const canChatTile = (available && can('chat')) || (!npc);
        const chatHelp = available
            ? 'Open the chat to talk with ' + (npc?.name || 'this NPC')
            : !npc
                ? (can('chat') ? 'Open SYNTH Chat to type a line' : 'Open SYNTH Chat')
                : npc.dead
                    ? 'Not available for dead characters.'
                    : 'Activate ' + (npc.name || 'this NPC') + ' first.';
        const chatBtn = makeTile(
            'synth-chat-button', 'Chat', chatHelp,
            'M3 4h18v13H9l-6 4z M7 9h10 M7 12h6',
            () => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose) return;
                if (available && can('chat')) enterWheelSlot('talk');
                else if (!npc) {
                    if (can('chat')) enterWheelSlot('talk');
                    else showNobodyChat();
                }
            }
        );
        chatBtn.disabled = !canChatTile;
        byId('shortcuts').append(chatBtn);

        const interactHelp = !npc
            ? 'Look at an active NPC to interact.'
            : npc.dead
                ? 'Not available for dead characters.'
                : !npc.active
                    ? 'Activate ' + npc.name + ' first.'
                    : !interactAvailable
                        ? 'Interact is not ready for ' + npc.name + ' yet.'
                        : 'Choose an interaction with ' + npc.name;
        const interactBtn = makeTile(
            'interact-button', 'Interact', interactHelp,
            'M7 12V5a1.5 1.5 0 0 1 3 0v6-8a1.5 1.5 0 0 1 3 0v8-6a1.5 1.5 0 0 1 3 0v7-4a1.5 1.5 0 0 1 3 0v7q0 6-6 6h-2q-3 0-5-4l-3-5q0-3 4 0z',
            () => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose || !available) return;
                openInteract();
            }
        );
        interactBtn.disabled = !available || !interactAvailable;
        byId('shortcuts').append(interactBtn);
        if (can('settings')) {
            const settingsBtn = document.createElement('button');
            settingsBtn.type = 'button';
            settingsBtn.id = 'master-settings-button';
            settingsBtn.className = 'menu-gear';
            settingsBtn.setAttribute('aria-label', 'Settings');
            settingsBtn.dataset.help = 'Open SYNTH Settings';
            settingsBtn.textContent = 'Settings';
            settingsBtn.onclick = () => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose || !can('settings')) return;
                enterWheelSlot('settings');
            };
            headerButtons.settings = settingsBtn;
        }
        if (can('characterCreator')) {
            const button = document.createElement('button');
            button.id = 'open-creator';
            button.className = 'setting-btn';
            const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            icon.setAttribute('viewBox', '0 0 24 24');
            icon.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(icon.namespaceURI, 'path');
            path.setAttribute('d', 'M14 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M2 21a8 7 0 0 1 14-4 M19 13v8 M15 17h8');
            icon.append(path);
            button.append(icon, 'Create Character');
            button.dataset.help = 'Create or import a character for your game';
            button.onclick = () => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose || !can('characterCreator')) return;
                creator.start();
            };
            byId('shortcuts').append(button);
        }
        if (can('itemNpc')) {
            const button = document.createElement('button');
            button.id = 'object-npc-button';
            button.className = 'setting-btn';
            const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            icon.setAttribute('viewBox', '0 0 24 24');
            icon.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(icon.namespaceURI, 'path');
            path.setAttribute('d', 'M12 2 2 7v10l10 5 10-5V7z M2 7l10 5 10-5 M12 12v10 M7 4.5l10 5');
            icon.append(path);
            button.append(icon, 'Item NPC');
            button.dataset.help = 'Turn a nearby item or object into an NPC you can talk to';
            button.onclick = () => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose) return;
                showItemNpc();
            };
            byId('shortcuts').append(button);
        }
        const books = {player: can('diary.player'), narrator: can('diary.narrator'), npc: can('diary.npc'),
            narratorWeb: can('browserHome') && (can('diary.narrator') || can('serverNarrators'))};
        if (books.player || books.narrator || books.npc) {
            const button = document.createElement('button');
            button.id = 'open-diaries';
            button.className = 'setting-btn';
            const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            icon.setAttribute('viewBox', '0 0 24 24');
            icon.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(icon.namespaceURI, 'path');
            path.setAttribute('d', 'M12 6Q8 3 2 4v15q6-1 10 2 4-3 10-2V4q-6-1-10 2v15');
            icon.append(path);
            button.append(icon, 'Diaries');
            button.dataset.help = 'Read saved diary entries';
            button.onclick = () => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose) return;
                master.hidden = true;
                diaries.open(books);
            };
            byId('shortcuts').append(button);
        }
        if (can('backgroundLife')) {
            const button = document.createElement('button');
            button.id = 'open-life';
            button.className = 'setting-btn';
            const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            icon.setAttribute('viewBox', '0 0 24 24');
            icon.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(icon.namespaceURI, 'path');
            path.setAttribute('d', 'M2 12h5l3-8 4 16 3-8h5');
            icon.append(path);
            button.append(icon, 'Background Life');
            button.dataset.help = 'See Background Life NPCs, where they are and what they are doing.';
            button.onclick = () => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose) return;
                master.hidden = true;
                life.open(can('lifeDashboard'), false, undefined, wheelNpc?.name);
            };
            byId('shortcuts').append(button);
        }
        for (const [action, id, label, help, icon] of [
            ['placeUtilities', 'custom-location-button', 'Custom Location', "Name, rename or clear the place you're standing in.",
                'M12 22s-7-7-7-12a7 7 0 0 1 14 0c0 5-7 12-7 12z M12 7.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 1 0 0-5z'],
            ['voiceUtilities', 'utilities-button', 'Utilities', 'Initialize SYNTH, send locations, build map tiles, and export voices.',
                'M20 4l-4 4-2-2 4-4a6 6 0 0 0-8 7L2 17l4 4 8-8a6 6 0 0 0 6-9z'],
            ['browserHome', 'browser-home-button', 'Server Home', 'Open the SYNTH server home page.',
                'M2 11 12 2l10 9 M5 9v12h5v-7h4v7h5V9'],
            ['serverPlayer', 'player-button', 'Player', 'Open your character, voice, dialogue and diary on the server page.',
                'M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M4 21a8 7 0 0 1 16 0'],
            ['plugins', 'plugins-button', 'Plugins', 'Turn plugins on or off and change their settings.',
                'M9 2v6 M15 2v6 M6 8h12v4a6 6 0 0 1-12 0z M12 18v4']
        ]) {
            if (!can(action)) continue;
            const button = document.createElement('button');
            button.id = id;
            button.dataset.help = help;
            // Player is a header text button beside Settings and Close.
            const header = action === 'serverPlayer';
            button.className = header ? 'menu-gear' : 'setting-btn';
            if (header) button.append(label);
            else {
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('viewBox', '0 0 24 24');
                svg.setAttribute('aria-hidden', 'true');
                const path = document.createElementNS(svg.namespaceURI, 'path');
                path.setAttribute('d', icon);
                svg.append(path);
                button.append(svg, label);
            }
            button.onclick = event => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose || !can(action)) return;
                if (action === 'voiceUtilities' || action === 'placeUtilities') {
                    if (!can('voiceUtilities')) return;
                    utilitiesClick = event.detail ? { x: event.clientX, y: event.clientY, time: event.timeStamp } : null;
                    master.hidden = true;
                    showUtilities(action === 'placeUtilities');
                    return;
                }
                destination = action;
                command(action);
            };
            if (header) headerButtons[action] = button;
            else byId('shortcuts').append(button);
        }
        // End the grid with the display switches: Recent Context, then Info HUD.
        if (hasLayout && corners.every(select => can(select.id))) {
            const button = document.createElement('button');
            button.id = 'context-window-button';
            button.className = 'setting-btn';
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(svg.namespaceURI, 'path');
            path.setAttribute('d', 'M3 4h18v16H3z M3 9h18 M7 13h10 M7 16h7');
            svg.append(path);
            const label = document.createElement('span');
            label.textContent = 'Recent Context';
            const state = document.createElement('span');
            state.id = 'context-window-state';
            state.className = 'panel-state';
            button.append(svg, label, state);
            button.onclick = () => {
                if (session !== data || !hudPair || hudPending || master.hidden || destination || disconnected || pendingClose) return;
                requestHud('recentContext', {value: hudPair.recentContext ? '0' : '1', ...hudPair}, false, button);
            };
            byId('shortcuts').append(button);
            showRecentToggle();
        }
        if (can('infoHud')) {
            const button = document.createElement('button');
            button.id = 'info-hud-button';
            button.className = 'setting-btn';
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(svg.namespaceURI, 'path');
            path.setAttribute('d', 'M2 12Q12-3 22 12 12 27 2 12z M15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0');
            svg.append(path);
            const label = document.createElement('span');
            label.textContent = 'Info HUD';
            const state = document.createElement('span');
            state.className = 'panel-state';
            button.append(svg, label, state);
            showInfoHud(button, data.infoHudVisible === true);
            // The switch waits for the plugin's answer before it shows the new state; the menu stays open.
            button.onclick = () => {
                if (session !== data || master.hidden || destination || disconnected || pendingClose || infoHudPending || !can('infoHud')) return;
                infoHudPending = ++request;
                button.setAttribute('aria-busy', 'true');
                const ticket = infoHudPending;
                setTimeout(() => {
                    if (infoHudPending !== ticket) return;
                    infoHudPending = 0;
                    button.removeAttribute('aria-busy');
                }, panelTimeout);
                command('infoHud', {}, ticket);
            };
            byId('shortcuts').append(button);
        }
        // Header order: Player, Settings, then Close.
        for (const key of ['serverPlayer', 'settings']) {
            if (headerButtons[key]) headerActions.insertBefore(headerButtons[key], master.querySelector('[data-close]'));
        }
        byId('shortcuts').hidden = byId('shortcuts').childElementCount === 0;
        byId('fallback').hidden = wheelReady || !byId('shortcuts').hidden;
        for (const slot of slots) {
            slot.dataset.available = slot.hasAttribute('data-other') ? 'true' : String(!slot.hidden);
        }
        utilitiesOpenedAt = null;
        byId('init-card').hidden = !can('initializeUtilities');
        byId('locations-card').hidden = !can('locationUtilities');
        byId('map-tiles-card').hidden = !(can('mapTiles') || can('voiceUtilities'));
        byId('quests-card').hidden = !can('questStopUtilities');
        byId('place-card').hidden = !can('placeUtilities');
        if (can('initialUtilities') && can('voiceUtilities')) {
            // A new DOM cannot compare click coordinates with the Settings launcher.
            utilitiesOpenedAt = performance.now();
            byId('voice-send').disabled = byId('voice-stop').disabled = true;
            byId('init-start').disabled = byId('locations-start').disabled = byId('quests-stop').disabled = true;
            showUtilities(false);
        } else if (can('initialItemNpc') && can('itemNpc')) {
            master.hidden = false;
            showItemNpc();
        } else if (can('initialChat') && can('chat')) {
            enterWheelSlot('talk');
        } else if (wheelReady && data.openMaster !== true) byId('target').click();
        else {
            master.hidden = false;
            (byId('shortcuts').firstElementChild ||
                master.querySelector('.menu-header-actions button:not([data-close])') ||
                master.querySelector('[data-close]'))?.focus();
        }
    }

    const INIT_IDLE = 'Runs Locations, Voices, and Map Tiles. Run again after adding mods.';
    const LOCATIONS_IDLE = 'Run again after adding location mods.';
    const MAP_TILES_IDLE = 'Run once in each worldspace, or after adding terrain mods.';
    const VOICES_IDLE = 'Run again after adding voice mods.';
    const QUESTS_IDLE = 'Press twice to stop every AI quest.';
    const utilitiesHelpTip = typeof window.SynthHelpTip === 'function' ? new window.SynthHelpTip(utilities) : null;

    // Native Progress::Phase order. No server or worker text crosses the bridge.
    const voicePhases = ['Unavailable', 'Ready', 'Queued', 'Finding samples', 'Importing',
        'Stopping all voice jobs', 'Cancelled', 'Complete', 'No supported samples', 'Failed', 'Time limit reached'];
    function voiceProgress({revision, phase, bulk, bulkPending, ready, failed, total}) {
        if (!can('voiceUtilities') || destination || session.type !== 'masterMenuSetState' ||
            !Number.isSafeInteger(revision) || revision <= voiceRevision ||
            !Number.isInteger(phase) || phase < 0 || phase >= voicePhases.length ||
            typeof bulk !== 'boolean' || typeof bulkPending !== 'boolean' ||
            ![ready, failed, total].every(n => Number.isSafeInteger(n) && n >= 0) || ready + failed > total) return;
        voiceRevision = revision;
        const busy = phase >= 2 && phase <= 4;
        const send = byId('voice-send'), stop = byId('voice-stop');
        const focused = document.activeElement;
        send.disabled = !phase || bulkPending || (busy && bulk);
        stop.disabled = !busy;
        byId('voice-card')?.classList.toggle('running', busy);
        const usable = button => !button.disabled && !button.hidden;
        if (!utilities.hidden && ((focused === send && !usable(send)) || (focused === stop && !usable(stop))))
            ([stop, send].find(usable) || byId('utilities-back')).focus();
        const scope = phase < 2 || phase === 5 || phase === 6 ? '' : bulk ? 'Export Voices · ' : 'Automatic sample · ';
        const counts = phase === 9 && !failed && total ? `${ready} of ${total} ready`
            : total ? `${ready + failed} of ${total} processed · ${ready} ready · ${failed} failed` : '';
        const queued = !bulk && bulkPending ? ' · Bulk export queued' : '';
        const label = phase === 9 && !failed ? 'Stopped' : voicePhases[phase];
        byId('voice-status').textContent = phase === 1 && !queued ? VOICES_IDLE : scope + label + queued;
        byId('voice-counts').textContent = counts;
        const barFill = byId('voice-bar');
        if (barFill) {
            const pct = total > 0 ? Math.min(100, Math.round((ready + failed) * 100 / total)) : 0;
            barFill.style.width = pct + '%';
        }
    }

    // Shared by the Utilities cards with Start and Stop (CHIM 4 layout: Start disabled while busy, Stop right-aligned in readback).
    function toolButtons(card, busy, usable, stopping) {
        const start = byId(`${card}-start`), stop = byId(`${card}-stop`);
        const focused = document.activeElement;
        start.disabled = !usable || busy;
        stop.disabled = !busy || stopping;
        byId(`${card}-card`)?.classList.toggle('running', busy);
        if (!utilities.hidden && ((focused === start && start.disabled) || (focused === stop && stop.disabled))) {
            (!stop.disabled ? stop : !start.disabled ? start : byId('utilities-back')).focus();
        }
    }
    const fresh = (revision, last) => Number.isSafeInteger(revision) && revision > last && can('voiceUtilities') &&
        !destination && session.type === 'masterMenuSetState';
    const counted = (...values) => values.every(n => Number.isSafeInteger(n) && n >= 0);
    const duration = seconds => `Took ${Math.floor(seconds / 60)} min ${seconds % 60} s.`;

    // Native InitializeSynth readback: Step N of M while running, the bar filled by finished steps.
    const initSteps = ['', 'Locations', 'Voices', 'Map Tiles'];
    function initializeProgress({revision, available, running, stopping, current, step, steps, outcome, seconds}) {
        if (!can('initializeUtilities') || !fresh(revision, initRevision) || ![available, running, stopping].every(v => typeof v === 'boolean') ||
            !Number.isInteger(current) || current < 0 || current >= initSteps.length || !Number.isInteger(outcome) || outcome < 0 || outcome > 2 ||
            !counted(step, steps, seconds) || step > steps) return;
        initRevision = revision;
        toolButtons('init', running, available, stopping);
        byId('init-status').textContent = stopping ? 'Stopping after the current step...'
            : running ? (current ? `${initSteps[current]}...` : 'Starting...')
            : outcome ? `${outcome === 1 ? 'Done.' : 'Stopped.'} ${duration(seconds)}` : INIT_IDLE;
        byId('init-counts').textContent = running && step ? `Step ${step} of ${steps}` : '';
        const barFill = byId('init-bar');
        if (barFill) {
            const finished = running ? Math.max(0, step - 1) : (outcome === 1 ? steps : 0);
            barFill.style.width = (steps > 0 ? Math.min(100, Math.round(finished * 100 / steps)) : 0) + '%';
        }
    }

    // Native LocationCatalogSync readback, in LocationReadback::Phase order. No server text crosses the bridge.
    function locationProgress({revision, phase, total, sent, stored, refused}) {
        if (!can('locationUtilities') || !fresh(revision, locationsRevision) || !Number.isInteger(phase) || phase < 0 || phase > 9 ||
            !counted(total, sent, stored, refused) || sent > total || stored + refused > total) return;
        locationsRevision = revision;
        const busy = phase >= 2 && phase <= 4;
        toolButtons('locations', busy, phase !== 0, phase === 4);
        const saved = stored + refused < total ? `${stored} of ${total} locations saved`
            : `${stored} ${stored === 1 ? 'location' : 'locations'} saved`;
        const result = `${saved}${refused ? ` (${refused} skipped)` : ''}.`;
        byId('locations-status').textContent = [
            'Unavailable', LOCATIONS_IDLE, 'Queued', `Sending locations (${sent} of ${total})...`, 'Stopping after the current batch...',
            `Done. ${result}`, `Incomplete. ${result}`, `Stopped. ${result}`,
            'The server is not storing locations yet. Try again later.', 'No named locations were found to send.'][phase];
        byId('locations-counts').textContent = busy && total ? `${sent} of ${total} sent` : '';
        const barFill = byId('locations-bar');
        if (barFill) {
            const done = busy ? sent : (stored + refused);
            barFill.style.width = (total > 0 ? Math.min(100, Math.round(done * 100 / total)) : 0) + '%';
        }
    }

    // Native mapTilesState readback: {running, done, total, ready, uploaded, message} (+ optional missing, refused).
    function mapTilesProgress(data) {
        if (!data || typeof data.running !== 'boolean' || destination || session?.type !== 'masterMenuSetState') return;
        const safeCount = value => typeof value === 'number' && Number.isFinite(value) && value >= 0 ? Math.floor(value) : 0;
        const running = data.running;
        const done = safeCount(data.done);
        const total = safeCount(data.total);
        const ready = safeCount(data.ready);
        const uploaded = safeCount(data.uploaded);
        const missing = safeCount(data.missing);
        const refused = safeCount(data.refused);
        const msg = typeof data.message === 'string' ? data.message.trim() : '';
        toolButtons('map-tiles', running, true, false);
        const barFill = byId('map-tiles-bar');
        if (barFill) {
            barFill.style.width = (total > 0 ? Math.min(100, Math.round(Math.min(done, total) * 100 / total)) : 0) + '%';
        }
        const parts = [];
        if (total > 0 || done > 0) parts.push(`${done} of ${total} tiles`);
        if (ready > 0) parts.push(`${ready} ready`);
        if (uploaded > 0) parts.push(`${uploaded} uploaded`);
        if (missing > 0) parts.push(`${missing} without terrain`);
        if (refused > 0) parts.push(`${refused} skipped`);
        byId('map-tiles-counts').textContent = parts.join(' · ');
        byId('map-tiles-status').textContent = msg || (running ? 'Building map tiles...' : MAP_TILES_IDLE);
    }

    // Native Stop AI Quests readback: unavailable, idle, busy, stopped (with the count) or failed.
    const QUESTS_LABEL = 'Stop All', QUESTS_CONFIRM = 'Confirm Stop';
    function disarmQuests(restore = true) {
        if (!questsArmedAt) return;
        questsArmedAt = 0;
        byId('quests-stop').textContent = QUESTS_LABEL;
        if (restore) byId('quests-status').textContent = byId('quests-status').dataset.before || QUESTS_IDLE;
    }
    function questStopState({revision, phase, stopped}) {
        if (!can('questStopUtilities') || !fresh(revision, questsRevision) || !Number.isInteger(phase) || phase < 0 || phase > 4 ||
            !counted(stopped)) return;
        questsRevision = revision;
        disarmQuests(false);
        byId('quests-stop').disabled = phase === 0 || phase === 2;
        byId('quests-status').textContent = ['Unavailable', QUESTS_IDLE, 'Stopping AI quests...',
            stopped ? `${stopped} AI ${stopped === 1 ? 'quest' : 'quests'} stopped.` : 'No AI quests were running.',
            'Could not stop AI quests. Load your game and try again.'][phase];
    }

    // Utilities shows every card, or only Custom Location when its menu launcher opened it.
    // Either way the card asks where the player stands, so it shows the place there.
    const UTILITIES_FOOTER = byId('utilities-footer').textContent;
    let utilitiesDefaultFooter = UTILITIES_FOOTER;
    function showUtilitiesHelp(node) {
        const anchor = node?.closest?.('[data-help]') ||
            (utilities.contains(document.activeElement) ? document.activeElement.closest?.('[data-help]') : null);
        const text = anchor?.dataset?.help || '';
        const tipText = anchor?.dataset?.tip || text;
        const footer = byId('utilities-footer');
        footer.textContent = text || utilitiesDefaultFooter;
        footer.classList.toggle('is-help-active', Boolean(text));
        if (utilitiesHelpTip) {
            if (!utilities.hidden && anchor && tipText) {
                const control = anchor.matches?.('button, input, select, textarea, label') ? anchor : anchor;
                utilitiesHelpTip.show(control, tipText);
            } else {
                utilitiesHelpTip.hide();
            }
        }
    }
    utilities.addEventListener('mouseover', event => {
        if (!byId('utilities-footer').contains(event.target)) showUtilitiesHelp(event.target);
    });
    utilities.addEventListener('mouseleave', () => showUtilitiesHelp(null));
    utilities.addEventListener('focusin', event => {
        if (!byId('utilities-footer').contains(event.target)) showUtilitiesHelp(event.target);
    });
    utilities.addEventListener('focusout', () => showUtilitiesHelp(null));

    byId('utilities-footer')?.addEventListener('keydown', event => {
        if (event.key !== 'PageDown' && event.key !== 'PageUp') return;
        event.preventDefault();
        const footer = byId('utilities-footer');
        footer.scrollTop += (event.key === 'PageDown' ? 1 : -1) * Math.max(20, footer.clientHeight - 10);
    });

    function showUtilities(placeOnly) {
        utilities.classList.toggle('place-only', placeOnly);
        byId('utilities-title').textContent = placeOnly ? 'Custom Location' : 'Utilities';
        utilitiesDefaultFooter = placeOnly
            ? 'Locations belong to this character and are known in every save.'
            : UTILITIES_FOOTER;
        byId('utilities-footer').textContent = utilitiesDefaultFooter;
        byId('utilities-footer').classList.remove('is-help-active');
        utilities.hidden = false;
        byId('utilities-back').focus();
        if (!can('placeUtilities')) return;
        placePending = true;
        placeButtons();
        command('placeLook');
    }

    const PLACE_TYPES = ['home', 'camp', 'settlement', 'city', 'bar', 'shop', 'farm', 'landmark'];
    const PLACE_REMOVE = 'Remove', PLACE_CONFIRM = 'Confirm Remove';
    const placeTypeBoxes = () => Array.from(byId('place-types').querySelectorAll('input[name="place-type"]'));
    function paintPlaceTypes() {
        for (const box of placeTypeBoxes()) {
            box.parentElement?.classList.toggle('is-checked', box.checked);
        }
    }
    for (const box of placeTypeBoxes()) {
        box.addEventListener('change', paintPlaceTypes);
    }
    byId('place-name').addEventListener('keydown', event => {
        if (!event.isComposing && event.key === 'Enter' && !byId('place-create').disabled) {
            event.preventDefault();
            byId('place-create').click();
        }
    });
    // Native PlaceReadback::Refusal order: what the server or the card refused, in the card's words.
    const placeRefusals = ['The server refused the request.', 'Custom locations can only be saved outdoors.',
        'SYNTH could not read your position here. Send Locations once, then try again.',
        'The server cannot reach the game to read your position.', 'Another place already has that name.',
        'No more places can be saved; remove one first.', 'That place no longer exists.',
        'The server is not ready for this save yet. Try again in a moment.',
        'Check the name (up to 80 characters) and the description (up to 1000).',
        'The place shown here changed, so nothing was changed or removed. Check it and try again.'];
    function disarmPlaceRemove() {
        placeRemoveArmedAt = 0;
        byId('place-remove').textContent = PLACE_REMOVE;
    }
    // While a press waits for its answer every place button waits too; Save Changes and Remove need a place shown.
    function placeButtons(busy = placePending) {
        byId('place-create').disabled = busy;
        byId('place-rename').disabled = byId('place-remove').disabled = busy || !placeShownId;
    }
    function clearPlace() {
        placeRevision = placeFilledFor = placeShownId = 0;
        placeSizeChanged = placePending = false;
        disarmPlaceRemove();
        utilities.classList.remove('place-only');
        byId('utilities-title').textContent = 'Utilities';
        byId('utilities-footer').textContent = UTILITIES_FOOTER;
        byId('place-card').hidden = true;
        byId('place-card').classList.remove('has-place');
        byId('place-name').value = byId('place-description').value = '';
        byId('place-size').value = '1024';
        for (const box of placeTypeBoxes()) box.checked = false;
        paintPlaceTypes();
        byId('place-status').textContent = byId('place-usage').textContent = byId('place-detail').textContent = '';
        byId('place-here').textContent = 'Looking for a custom location here...';
        byId('place-create').textContent = 'Save Location';
        placeButtons(false);
    }
    // Native Custom Location readback: the place whose radius holds the player's spot, and the last answer.
    // The place's name, types and description are the player's own text, shown as plain text only.
    function placeState({revision, phase, refusal, busy, hasPlace, placeId, name, description, tags, radius, count, limit}) {
        if (!can('placeUtilities') || !fresh(revision, placeRevision) || !Number.isInteger(phase) || phase < 0 || phase > 8 ||
            !Number.isInteger(refusal) || refusal < 0 || refusal >= placeRefusals.length || typeof busy !== 'boolean' ||
            typeof hasPlace !== 'boolean' || !counted(placeId, radius, count, limit) || typeof name !== 'string' ||
            typeof description !== 'string' || !Array.isArray(tags) || !tags.every(tag => PLACE_TYPES.includes(tag)) ||
            (hasPlace && (!placeId || !name))) return;
        placeRevision = revision;
        // Any new state may be another place or another answer: a removal waiting for its second press is dropped.
        disarmPlaceRemove();
        placePending = busy;
        placeShownId = hasPlace ? placeId : 0;
        if (hasPlace) {
            byId('place-here').textContent = name;
            const types = tags.map(tag => tag.charAt(0).toUpperCase() + tag.slice(1)).join(', ');
            byId('place-detail').textContent = types || 'No type';
            // Standing in another place fills the fields with its values, so Save Changes edits it.
            if (placeFilledFor !== placeId) {
                placeFilledFor = placeId;
                byId('place-name').value = name;
                byId('place-description').value = description;
                for (const box of placeTypeBoxes()) box.checked = tags.includes(box.value);
                paintPlaceTypes();
                // A size set on the Locations page shows as the nearest card size; Save Changes keeps it unless Size changes.
                const sizes = Array.from(byId('place-size').options);
                byId('place-size').value = sizes.reduce((best, option) =>
                    Math.abs(Number(option.value) - radius) < Math.abs(Number(best.value) - radius) ? option : best).value;
                placeSizeChanged = false;
            }
        } else {
            // Leaving a place whose values filled the fields clears them, so a new save starts empty, not as a copy of it.
            if (placeFilledFor) {
                byId('place-name').value = byId('place-description').value = '';
                for (const box of placeTypeBoxes()) box.checked = false;
                paintPlaceTypes();
                placeSizeChanged = false;
            }
            placeFilledFor = 0;
            byId('place-here').textContent = phase === 7 && refusal === 1 ? 'Go outdoors to save a location.'
                : phase <= 1 && !busy ? 'Looking for a custom location here...' : 'No custom location here.';
            byId('place-detail').textContent = '';
        }
        byId('place-usage').textContent = limit ? `${count} of ${limit} used by this character` : '';
        byId('place-status').textContent = busy ? 'Asking the server...'
            : ['', '', '', '', 'Saved this custom location.', 'Saved the changes.', 'Removed.', placeRefusals[refusal],
                'The server could not be reached.'][phase];
        // Standing in a saved location, Save Changes leads and a new location is a separate action.
        byId('place-card').classList.toggle('has-place', hasPlace);
        byId('place-create').textContent = hasPlace ? 'Add As New Location' : 'Save Location';
        placeButtons();
    }
    // The ticked types as the comma-joined list the plugin reads, and the description with Windows line breaks made one.
    const placeFields = () => ({name: byId('place-name').value, description: byId('place-description').value.replace(/\r\n?/g, '\n'),
        types: placeTypeBoxes().filter(box => box.checked).map(box => box.value).join(',')});
    byId('place-size').addEventListener('change', () => { placeSizeChanged = true; });
    for (const [id, action] of [['place-create', 'placeCreate'], ['place-rename', 'placeUpdate'], ['place-remove', 'placeRemove']]) {
        byId(id).onclick = event => {
            if (!event.isTrusted || !document.hasFocus() || utilities.hidden || !session || destination || disconnected ||
                pendingClose || !can('voiceUtilities') || !can('placeUtilities') || placePending || byId(id).disabled) return;
            if (event.detail && utilitiesOpenedAt !== null && performance.now() - utilitiesOpenedAt < 800) return;
            if (event.detail && utilitiesClick && event.timeStamp - utilitiesClick.time < 800 &&
                Math.hypot(event.clientX - utilitiesClick.x, event.clientY - utilitiesClick.y) < 12) return;
            if (action === 'placeCreate' && !byId('place-name').value.trim()) {
                disarmPlaceRemove();
                byId('place-status').textContent = 'Type a name of at most 80 characters first.';
                byId('place-name').focus();
                return;
            }
            // Forgetting a place cannot be undone in game: the first press only asks, and the second click of a double
            // click is not the answer.
            if (action === 'placeRemove') {
                if (!placeRemoveArmedAt) {
                    placeRemoveArmedAt = performance.now();
                    byId(id).textContent = PLACE_CONFIRM;
                    byId('place-status').textContent = `Press ${PLACE_CONFIRM} to forget ${byId('place-here').textContent}.`;
                    return;
                }
                if (performance.now() - placeRemoveArmedAt < 400) return;
            }
            disarmPlaceRemove();
            const fields = action === 'placeRemove' ? {placeId: placeShownId}
                : {...placeFields(), radius: action === 'placeUpdate' && !placeSizeChanged ? 0 : Number(byId('place-size').value),
                    ...(action === 'placeUpdate' ? {placeId: placeShownId} : {})};
            placePending = true;
            placeButtons();
            byId('place-status').textContent = 'Asking the server...';
            command(action, fields);
        };
    }
    byId('place-remove').onblur = () => {
        if (!placeRemoveArmedAt) return;
        disarmPlaceRemove();
        byId('place-status').textContent = '';
    };

    byId('utilities-back').onclick = () => {
        if (utilities.hidden || destination || disconnected || pendingClose) return;
        const wasPlaceOnly = utilities.classList.contains('place-only');
        disarmQuests();
        disarmPlaceRemove();
        utilitiesHelpTip?.hide();
        utilities.classList.remove('place-only');
        utilities.hidden = true;
        master.hidden = false;
        (wasPlaceOnly ? (byId('custom-location-button') || byId('utilities-button')) : byId('utilities-button'))?.focus();
    };
    for (const [id, action] of [['map-tiles-start', 'mapTilesStart'], ['map-tiles-stop', 'mapTilesStop']]) {
        byId(id).onclick = event => {
            if (!event.isTrusted || !document.hasFocus() || utilities.hidden || !session || destination ||
                disconnected || pendingClose || (!can('mapTiles') && !can('voiceUtilities')) || byId(id).disabled) return;
            if (event.detail && utilitiesOpenedAt !== null && performance.now() - utilitiesOpenedAt < 800) return;
            if (event.detail && utilitiesClick && event.timeStamp - utilitiesClick.time < 800 &&
                Math.hypot(event.clientX - utilitiesClick.x, event.clientY - utilitiesClick.y) < 12) return;
            if (action === 'mapTilesStart') {
                toolButtons('map-tiles', true, true, false);
                byId('map-tiles-status').textContent = 'Starting map tile build...';
            } else {
                byId('map-tiles-stop').disabled = true;
                byId('map-tiles-status').textContent = 'Stopping map tile build...';
            }
            command(action);
        };
    }
    for (const [id, action, grant] of [['voice-send', 'voiceImport'], ['voice-stop', 'voiceCancel'],
        ['init-start', 'initializeStart', 'initializeUtilities'], ['init-stop', 'initializeStop', 'initializeUtilities'],
        ['locations-start', 'locationsExport', 'locationUtilities'], ['locations-stop', 'locationsStop', 'locationUtilities'],
        ['quests-stop', 'questsStopAll', 'questStopUtilities']]) {
        byId(id).onclick = event => {
            if (!event.isTrusted || !document.hasFocus() || utilities.hidden || !session || destination ||
                disconnected || pendingClose || !can('voiceUtilities') || (grant && !can(grant)) || byId(id).disabled) return;
            // A double-click can land on a different button after the launcher disappears.
            if (event.detail && utilitiesOpenedAt !== null && performance.now() - utilitiesOpenedAt < 800) return;
            if (event.detail && utilitiesClick && event.timeStamp - utilitiesClick.time < 800 &&
                Math.hypot(event.clientX - utilitiesClick.x, event.clientY - utilitiesClick.y) < 12) return;
            // Stopping every AI quest cannot be undone in game: the first press only asks, and the
            // second click of a double click is not the answer.
            if (action === 'questsStopAll') {
                const status = byId('quests-status');
                if (!questsArmedAt) {
                    questsArmedAt = performance.now();
                    status.dataset.before = status.textContent;
                    byId(id).textContent = QUESTS_CONFIRM;
                    status.textContent = `Press ${QUESTS_CONFIRM} to stop every AI quest.`;
                    return;
                }
                if (performance.now() - questsArmedAt < 400) return;
                disarmQuests(false);
            }
            if (action === 'voiceImport') {
                byId('voice-send').disabled = true;
                byId('voice-stop').disabled = false;
                byId('voice-card')?.classList.add('running');
                byId('voice-status').textContent = 'Starting voice export...';
            } else if (action === 'voiceCancel') {
                byId('voice-stop').disabled = true;
                byId('voice-status').textContent = 'Stopping voice export...';
            } else if (action === 'initializeStart') {
                toolButtons('init', true, true, false);
                byId('init-status').textContent = 'Starting Initialize SYNTH...';
            } else if (action === 'initializeStop') {
                byId('init-stop').disabled = true;
                byId('init-status').textContent = 'Stopping Initialize SYNTH...';
            } else if (action === 'locationsExport') {
                toolButtons('locations', true, true, false);
                byId('locations-status').textContent = 'Starting location export...';
            } else if (action === 'locationsStop') {
                byId('locations-stop').disabled = true;
                byId('locations-status').textContent = 'Stopping location export...';
            } else if (action === 'questsStopAll') {
                byId('quests-status').textContent = 'Stopping AI quests...';
            }
            command(action);
        };
    }

    // Keep pointer help in the footer only (matching CHIM 4; no floating hover overlay on master menu options).
    function showHelp(node) {
        const anchor = node?.closest?.('[data-help]') || (document.activeElement?.dataset?.help ? document.activeElement : null);
        const text = anchor?.dataset?.help || '';
        byId('hover-description').textContent = text ||
            (master.classList.contains('item-npc-open') ? '' : 'Choose a menu or toggle a display.');
    }
    master.onmouseover = event => showHelp(event.target);
    master.onmouseleave = () => showHelp();
    master.addEventListener('focusin', event => showHelp(event.target));
    master.addEventListener('focusout', () => showHelp());

    const slots = Array.from(wheel.querySelectorAll('.npc-slot'));
    const wheelRing = wheel.querySelector('.npc-wheel-ring');
    let choices = [];
    let inOther = false;
    let wheelPointerReady = true;
    let primarySlot = 'talk';
    let wheelNpc = null;

    // Bottom 8-toggle strip (#npc-switches) for managed living NPCs on the wheel.
    const switchStrip = byId('npc-switches');
    const switchButtons = switchStrip ? Array.from(switchStrip.querySelectorAll('button[data-key]')) : [];
    const switchNotice = switchStrip ? switchStrip.querySelector('small') : null;
    let switchSaved = null, switchPending = null, switchRequest = 0, switchTimer;

    function paintWheelSwitches(message = '') {
        if (!switchStrip) return;
        if (switchNotice) switchNotice.textContent = message;
        for (const button of switchButtons) {
            const key = button.dataset.key;
            const field = switchSaved && switchSaved[key];
            const saving = switchPending === key;
            const on = Boolean(field && (saving ? !field.on : field.on));
            button.disabled = !field || Boolean(field.reason);
            button.setAttribute('aria-disabled', String(button.disabled || (Boolean(switchPending) && !saving)));
            button.setAttribute('aria-checked', String(on));
            let label = '\u2014';
            if (field) {
                label = (field.inherited && !saving && !field.reason ? 'Inherited: ' : '') + (on ? 'On' : 'Off');
                if (saving) label += '...';
                else if (field.reason) label += ' \u00b7 ' + field.reason;
            }
            const span = button.querySelector('span');
            if (span) span.textContent = label;
        }
    }

    function resetWheelSwitches() {
        clearTimeout(switchTimer);
        switchSaved = null;
        switchPending = null;
        switchRequest = 0;
        if (switchStrip) switchStrip.hidden = true;
        wheel.classList.remove('has-switches');
        if (switchNotice) switchNotice.textContent = '';
    }

    function failWheelSwitches() {
        clearTimeout(switchTimer);
        switchPending = null;
        switchRequest = 0;
        paintWheelSwitches(switchSaved ? 'Save unconfirmed. Reopen to check.' : 'Settings unavailable. Reopen to retry.');
        for (const button of switchButtons) {
            button.disabled = true;
            button.setAttribute('aria-disabled', 'true');
        }
    }

    function requestWheelSwitches(key = '') {
        if (!switchStrip || switchPending !== null || destination || !wheelNpc || disconnected || pendingClose) return;
        switchPending = key;
        switchRequest = ++request;
        const fields = {key};
        if (key) {
            if (!switchSaved || !switchSaved[key]) { switchPending = null; return; }
            fields.on = !switchSaved[key].on;
            fields.expected = switchSaved[key].expected;
        }
        paintWheelSwitches(key ? '' : 'Loading settings...');
        clearTimeout(switchTimer);
        switchTimer = setTimeout(failWheelSwitches, 15000);
        command('wheelSettings', fields, switchRequest);
    }

    function receiveWheelSwitches(data) {
        if (!switchStrip || !wheelNpc || switchPending === null || data.request !== switchRequest || data.key !== switchPending) return;
        clearTimeout(switchTimer);
        if (!data.ok) return failWheelSwitches();
        const w = data.wheel;
        if (w === null) {
            resetWheelSwitches();
            return;
        }
        const valid = w && typeof w === 'object' && switchButtons.every(button => {
            const key = button.dataset.key;
            const field = w[key];
            return field && typeof field.on === 'boolean' && typeof field.inherited === 'boolean' &&
                typeof field.reason === 'string';
        });
        if (!valid || (switchPending && switchSaved && w[switchPending].on === switchSaved[switchPending].on)) {
            return failWheelSwitches();
        }
        switchSaved = w;
        switchPending = null;
        switchRequest = 0;
        paintWheelSwitches('');
    }

    function setupWheelSwitches(npc) {
        resetWheelSwitches();
        if (!switchStrip || !npc || npc.wheelSwitches !== true) return;
        switchStrip.hidden = false;
        wheel.classList.add('has-switches');
        requestWheelSwitches('');
    }

    for (const button of switchButtons) {
        button.addEventListener('click', () => requestWheelSwitches(button.dataset.key));
    }

    function slotDisabled(slot) {
        const name = slot.dataset.slot;
        if (name === 'back') return false;
        if (!wheelNpc || wheelNpc.dead) return true;
        if (name === 'npcActivate') return primarySlot !== 'npcActivate' || !session || !can('npcActivate');
        if (!wheelNpc.active) return true;
        if (name === 'talk') return !session || !can('chat');
        if (name === 'interact') return !interactAvailable;
        if (name === 'exchange') return !exchangeAvailable;
        if (name === 'profile') return !session || (!can('profileRefresh') && !can('settings'));
        if (name === 'npcBackgroundLife') return !session || !can('backgroundLife');
        if (name === 'other') {
            return !session || !(can('npcUpdate') || can('npcWait') || can('npcFollow') || can('npcDeactivate') || exchangeAvailable);
        }
        if (name === 'npcDeactivate') return !session || !can('npcDeactivate');
        if (name === 'npcDiary' || name === 'npcUpdate' || name === 'npcWait' || name === 'npcFollow') {
            return !session || !can(name);
        }
        return false;
    }

    function resetWheelRing(restoreAvailability = false) {
        inOther = false;
        wheelPointerReady = true;
        wheel.classList.remove('is-other');
        if (restoreAvailability) {
            for (const slot of slots) {
                slot.hidden = slot.hasAttribute('data-other') || slot.dataset.available !== 'true';
            }
        }
        const wheelEscape = byId('wheel-escape');
        if (wheelEscape) wheelEscape.textContent = 'Close';
    }

    // Switch rings in-place without reopening the menu or losing the captured NPC and opening serial.
    function layoutWheel(other, selectedSlot) {
        inOther = Boolean(other);
        wheelPointerReady = false;
        wheel.classList.toggle('is-other', inOther);
        const wheelEscape = byId('wheel-escape');
        if (wheelEscape) wheelEscape.textContent = inOther ? 'Back' : 'Close';
        choices = slots.filter(slot => {
            const name = slot.dataset.slot;
            const isPrimary = name === 'talk' || name === 'npcActivate';
            let show;
            if (slot.hasAttribute('data-other')) {
                show = inOther &&
                    (name !== 'npcDeactivate' || (wheelNpc?.active === true && !wheelNpc.dead && can('npcDeactivate'))) &&
                    (name !== 'exchange' || exchangeAvailable);
            } else {
                show = !inOther && slot.dataset.available === 'true' && (!isPrimary || name === primarySlot);
            }
            slot.hidden = !show;
            if (show) slot.setAttribute('aria-disabled', String(slotDisabled(slot)));
            return show;
        });
        const sectors = byId('npc-wheel-sectors');
        const ticks = byId('npc-wheel-ticks');
        ticks.replaceChildren();
        sectors.replaceChildren();
        if (!choices.length) return;
        const angle = 2 * Math.PI / choices.length;
        const point = (r, i) => [r * Math.sin(i * angle), -r * Math.cos(i * angle)];
        const svg = tag => document.createElementNS(sectors.namespaceURI, tag);
        const wedge = (start, end) => 'M' + point(183, start) + ' A183 183 0 0 1 ' + point(183, end) +
            ' L' + point(117, end) + ' A117 117 0 0 0 ' + point(117, start) + 'Z';
        choices.forEach((slot, i) => {
            const [x, y] = point(150, i);
            slot.style.left = (50 + x / 4) + '%';
            slot.style.top = (50 + y / 4) + '%';
            const tick = svg('path');
            tick.setAttribute('d', 'M' + point(117, i - 0.5) + ' L' + point(183, i - 0.5));
            ticks.append(tick);

            // Leave a gap around each divider in the artwork only.
            const group = svg('g');
            if (slotDisabled(slot)) group.classList.add('is-disabled');
            const path = svg('path');
            path.setAttribute('d', wedge(i - 0.5, i + 0.5));
            const highlight = svg('path');
            highlight.setAttribute('class', 'npc-wheel-highlight');
            highlight.setAttribute('d', wedge(i - 0.47, i + 0.47));
            path.onpointerenter = () => { if (wheelPointerReady) slot.focus(); };
            path.onpointermove = () => {
                wheelPointerReady = true;
                if (document.activeElement !== slot) slot.focus();
            };
            path.onclick = () => slot.click();
            group.append(path, highlight);
            sectors.append(group);
        });
        const focusTarget = choices.find(slot => slot.dataset.slot === selectedSlot) || choices[0];
        selectWheelSlot(focusTarget);
        if (document.activeElement !== focusTarget) focusTarget.focus();
    }

    function selectWheelSlot(button) {
        choices.forEach((slot, i) => {
            slot.classList.toggle('is-selected', slot === button);
            byId('npc-wheel-sectors').children[i]?.classList.toggle('is-selected', slot === button);
        });
        const name = byId('npc-wheel-name').textContent;
        const slot = button.dataset.slot;
        const disabled = slotDisabled(button);
        const dead = wheelNpc?.dead === true;
        const inactive = !wheelNpc || !wheelNpc.active;
        const activateFirst = 'Activate ' + name + ' first.';
        const help = {
            npcActivate: 'Turn SYNTH on for ' + name + '.',
            npcDeactivate: 'Turn SYNTH off for ' + name + '.',
            talk: 'Open the chat to talk with ' + name + '.',
            interact: 'Pause and describe what you do with ' + name + ', or compare and give items.',
            exchange: 'Open the trade screen with ' + name + '.',
            npcDiary: 'Have ' + name + ' write a diary entry now.',
            other: 'More actions for ' + name + '.',
            npcUpdate: "Update " + name + "'s profile from recent events now.",
            npcFollow: 'Tell ' + name + ' to follow you.',
            npcWait: 'Tell ' + name + ' to wait here.',
            back: 'Return to the main wheel.',
            npcBackgroundLife: 'Browse Background Life and find ' + name + '.',
            profile: 'View roleplay and profile settings for ' + name + '.'
        };
        const unavailable = {
            npcActivate: 'Activate is unavailable for ' + name + '.',
            npcDeactivate: 'Deactivate is unavailable for ' + name + '.',
            talk: 'Chat is unavailable for ' + name + '.',
            interact: 'Interact is not ready for ' + name + ' yet.',
            exchange: 'Exchange is unavailable for ' + name + '.',
            npcDiary: 'Write Diary is unavailable for ' + name + '.',
            other: 'No additional actions are available for ' + name + '.',
            npcBackgroundLife: 'Background Life is unavailable for ' + name + '.',
            profile: 'Profile is unavailable for ' + name + '.',
            npcUpdate: 'Update NPC is unavailable for ' + name + '.',
            npcFollow: 'Follow Me is unavailable. Turn on Companion Orders in SYNTH Settings.',
            npcWait: 'Wait Here is unavailable for ' + name + '.'
        };
        let text = help[slot] || '';
        if (disabled) {
            if (dead) text = 'Not available for dead characters.';
            else if (slot === 'npcActivate') text = unavailable.npcActivate;
            else if (inactive) text = activateFirst;
            else text = unavailable[slot] || 'Not ready yet. Reopen the wheel.';
        }
        byId('npc-wheel-title').textContent = button.textContent.trim();
        byId('npc-wheel-help').textContent = text;
    }

    // Pointing anywhere on the wheel's open ground picks the slot in that radial direction (atan2).
    wheel.addEventListener('mousemove', event => {
        wheelPointerReady = true;
        if (wheel.hidden || !choices.length || !wheelRing) return;
        const hovered = event.target.closest?.('.npc-slot');
        if (hovered) {
            if (document.activeElement !== hovered) hovered.focus();
            return;
        }
        if (event.target.closest?.('button, #npc-switches')) return;
        const box = wheelRing.getBoundingClientRect();
        const x = event.clientX - (box.left + box.width / 2);
        const y = event.clientY - (box.top + box.height / 2);
        if (x * x + y * y < Math.pow(box.width * 0.27, 2)) return;
        const slotAngle = 2 * Math.PI / choices.length;
        const idx = ((Math.round((Math.atan2(y, x) + Math.PI / 2) / slotAngle) % choices.length) + choices.length) % choices.length;
        if (choices[idx] && document.activeElement !== choices[idx]) choices[idx].focus();
    });
    wheel.addEventListener('click', event => {
        if (wheel.hidden || !choices.length || !wheelRing) return;
        if (event.target.closest?.('button, #npc-switches')) return;
        const box = wheelRing.getBoundingClientRect();
        const x = event.clientX - (box.left + box.width / 2);
        const y = event.clientY - (box.top + box.height / 2);
        if (x * x + y * y < Math.pow(box.width * 0.27, 2)) return;
        const active = choices.find(slot => slot.classList.contains('is-selected'));
        if (active) active.click();
    });

    // Draw only available actions. Each full annular sector shares its button's handler.
    byId('target').onclick = event => {
        event?.preventDefault();
        event?.stopPropagation();
        if (byId('target').hidden || destination || disconnected || pendingClose) return;
        master.hidden = true;
        wheel.hidden = false;
        layoutWheel(false, primarySlot);
    };

    const wheelEscapeButton = byId('wheel-escape-button');
    if (wheelEscapeButton) {
        wheelEscapeButton.onclick = event => {
            event?.preventDefault();
            event?.stopPropagation();
            if (disconnected || pendingClose) return close();
            if (!wheel.hidden && inOther) return layoutWheel(false, 'other');
            requestClose();
        };
    }

    // Both routes stay in the current opening. Only the native bridge can change targets.
    byId('npc-wheel-menu').onclick = event => {
        event?.preventDefault();
        event?.stopPropagation();
        if (wheel.hidden || destination || disconnected || pendingClose) return;
        resetWheelRing(true);
        wheel.hidden = true;
        master.hidden = false;
        (byId('shortcuts').firstElementChild ||
            master.querySelector('.menu-header-actions button:not([data-close])') ||
            master.querySelector('[data-close]'))?.focus();
    };

    // Profile is a child of the wheel chat. Native revalidates its frozen recipient before opening.
    function enterWheelSlot(slot) {
        retireHud();
        destination = slot;
        command(destination === 'settings' ? 'settings' : 'chat');
    }

    slots.forEach(button => {
        button.onpointerenter = () => { if (wheelPointerReady) button.focus(); };
        button.onpointermove = () => {
            wheelPointerReady = true;
            if (document.activeElement !== button) button.focus();
        };
        button.onfocus = () => selectWheelSlot(button);
        button.onclick = () => {
            if (!session || wheel.hidden || destination || disconnected || pendingClose ||
                button.hidden || slotDisabled(button)) return;
            const action = button.dataset.slot;
            if (action === 'other') {
                layoutWheel(true, 'back');
                return;
            }
            if (action === 'back') {
                layoutWheel(false, 'other');
                return;
            }
            if (action === 'npcActivate' || action === 'npcDeactivate' ||
                action === 'npcDiary' || action === 'npcUpdate' || action === 'npcWait' || action === 'npcFollow') {
                retireHud();
                destination = action;
                command(action);
                return;
            }
            if (action === 'npcBackgroundLife') {
                if (!can('backgroundLife')) return;
                wheel.hidden = true;
                const owner = session;
                const profile = wheel.querySelector('[data-slot=profile]');
                life.open(can('lifeDashboard'), true, !profile || profile.hidden || !can('chat') ? undefined : () => {
                    if (session !== owner || wheel.hidden || profile.hidden || destination || disconnected ||
                        pendingClose || !can('chat') || !can('profileRefresh')) return;
                    enterWheelSlot('lifeProfile');
                }, wheelNpc?.name);
                return;
            }
            if (action === 'interact') {
                openInteract();
                return;
            }
            if (action === 'exchange') {
                openExchange();
                return;
            }
            if (action === 'profile') {
                // Profile opens this NPC in the Settings NPC editor. Without Settings, fall back to the chat profile.
                if (can('settings')) {
                    retireHud();
                    destination = 'settings';
                    command('settings', { npc: true });
                    return;
                }
                if (!can('chat') || !can('profileRefresh')) return;
                enterWheelSlot('profile');
                return;
            }
            if (action === 'talk') {
                if (!can('chat')) return;
                enterWheelSlot(action);
            }
        };
    });

    // Caption help for the wheel's non-slot buttons.
    for (const [id, help] of [['npc-wheel-menu', 'Return to the SYNTH menu.'],
        ['wheel-escape-button', 'Close the wheel.']]) {
        const button = byId(id);
        if (!button) continue;
        button.addEventListener('focus', () => {
            choices.forEach((slot, i) => {
                slot.classList.remove('is-selected');
                byId('npc-wheel-sectors').children[i]?.classList.remove('is-selected');
            });
            byId('npc-wheel-title').textContent = (button.querySelector('span') || button).textContent;
            byId('npc-wheel-help').textContent = help.replace('{name}', byId('npc-wheel-name').textContent);
        });
    }

    // One-shot Speech delivery modes: Whisper, Close, Normal, Shout. Resets to Normal after one line.
    const speech = {WHISPER: 'Whisper', CLOSE: 'Close', STANDARD: 'Normal', SHOUT: 'Shout'};

    // Query once after the host's 15-second deadline. Never replay a change or infer success from silence.
    function awaitControls() {
        controlsBusy = true;
        syncControls();
        clearTimeout(controlTimer);
        controlTimer = setTimeout(() => {
            byId('controls-status').textContent = 'Settings unconfirmed. Reopen chat if this persists.';
            controlRequest = ++request;
            command('controlQuery', {}, controlRequest);
        }, 17000);
    }

    function setControl(setting, value) {
        if (controlsBusy || disconnected || pendingSend) return;
        controlRequest = ++request;
        awaitControls();
        byId('controls-status').textContent = 'Saving...';
        command('controlSet', {setting, value}, controlRequest);
    }

    const mood = byId('chat-mood'), editor = byId('mood-editor'), draft = byId('mood-draft');
    const moodStatus = byId('mood-status');
    const moods = ['neutral', 'happy', 'sad', 'angry', 'fearful', 'surprised', 'disgusted', 'calm',
        'amused', 'proud', 'grateful', 'hopeful', 'worried', 'ashamed', 'affectionate', 'curious'];
    let pendingMood = null;

    function cancelMood() {
        editor.hidden = true;
        draft.value = moodStatus.textContent = '';
    }

    function clearMood() {
        cancelMood();
        pendingMood = null;
        byId('mood-picker').hidden = true;
        mood.title = '';
        mood.replaceChildren();
        mood.onchange = null;
    }

    function showMood(data) {
        const custom = data.mood === 'custom' && typeof data.customMood === 'string' && data.customMood;
        if (!custom && !moods.includes(data.mood)) return clearMood();
        byId('mood-picker').hidden = false;
        mood.replaceChildren(...moods.map(key => new Option(key[0].toUpperCase() + key.slice(1), key)));
        if (custom) mood.append(new Option('Custom: ' + custom, 'custom'));
        mood.append(new Option(custom ? 'Edit custom...' : 'Custom...', 'edit'));
        mood.value = data.mood;
        mood.title = custom || '';
        if (pendingMood && !data.pending) {
            if (pendingMood.key === data.mood && (!custom || pendingMood.text === custom)) cancelMood();
            else moodStatus.textContent = 'Mood unchanged. Try again.';
            pendingMood = null;
        }
        mood.onchange = () => {
            const key = mood.value;
            mood.value = data.mood;
            if (controlsBusy || disconnected || pendingSend || key === data.mood) return;
            if (key === 'edit') {
                if (editor.hidden) draft.value = custom || '';
                editor.hidden = false;
                draft.focus();
            } else if (moods.includes(key)) {
                pendingMood = {key};
                setControl('mood', key);
            }
        };
    }

    byId('mood-cancel').onclick = () => { cancelMood(); mood.focus(); };
    byId('mood-use').onclick = () => {
        if (editor.hidden || controlsBusy || disconnected || pendingSend) return;
        const raw = draft.value, text = raw.length > 640 ? '' : raw.replace(/^ +| +$/g, '');
        if (!text || [...raw].length > 320 || [...text].length > 80 ||
            !/\S/u.test(text) || /[\p{Cc}\p{Cs}\p{Zl}\p{Zp}]/u.test(raw)) {
            moodStatus.textContent = 'Describe the mood in 1–80 characters on one line.';
            return;
        }
        moodStatus.textContent = '';
        pendingMood = {key: 'custom', text};
        setControl('customMood', raw);
    };
    draft.onkeydown = event => {
        if (!event.isComposing && event.key === 'Enter') {
            event.preventDefault();
            if (!event.repeat) byId('mood-use').click();
        }
    };

    // A picker chip's tooltip names its choice; a choice other than the default is marked.
    function markChip(chip) {
        const value = chip.selectedOptions[0]?.textContent;
        chip.title = chip.getAttribute('aria-label') + (value ? ' · ' + value : '');
        chip.classList.toggle('changed', !!chip.value && chip.value !== 'STANDARD' && chip.value !== 'neutral');
    }

    // Hypnosis & Smart Wait chat modes: send plain text via native bridge actions (zero slash strings in JS).
    const HYPNOSIS_MAX = 500;
    const SMART_WAIT_MAX = 500;
    // Who the next line addresses: the Talk NPC, the NPC the chat opened on, or in Auto whoever native picks.
    const hypnosisName = () => directRow === 0 ? 'the NPC' : (directRow && sceneRows[directRow - 1]?.name) || session.name;

    function updateChatPlaceholder() {
        const directorChip = byId('chat-director-chip');
        if (directorChip) directorChip.hidden = hypnosisArmed || smartWaitArmed || currentChatMode !== 'DIRECTOR';
        if (hypnosisArmed) {
            message.placeholder = 'Describe who ' + hypnosisName() + ' becomes.';
        } else if (smartWaitArmed) {
            message.placeholder = 'Describe what you do while waiting...';
        } else if (currentChatMode === 'DIRECTOR') {
            message.placeholder = 'Direct the scene for nearby NPCs...';
        } else if (currentChatMode === 'CHEATMODE') {
            message.placeholder = 'Send a Cheat Mode instruction...';
        } else if (oneShotSpeech === 'WHISPER') {
            message.placeholder = 'Whisper quietly...';
        } else if (oneShotSpeech === 'CLOSE') {
            message.placeholder = 'Speak to those nearby...';
        } else if (oneShotSpeech === 'SHOUT') {
            message.placeholder = 'Shout across the area...';
        } else {
            message.placeholder = 'Say something...';
        }
    }

    function setHypnosisArmed(armed) {
        const status = byId('send-status');
        if (hypnosisArmed && (status.textContent.startsWith('Hypnosis: ') || status.textContent.startsWith('Press Enter again to rewrite '))) {
            status.textContent = '';
        }
        hypnosisConfirmText = '';
        hypnosisArmed = armed && Boolean(hypnosis?.offered) && Boolean(session);
        if (hypnosisArmed) smartWaitArmed = false;
        updateChatPlaceholder();
        if (hypnosisArmed) status.textContent = 'Hypnosis: describe who ' + hypnosisName() + ' becomes.';
    }

    function setSmartWaitArmed(armed) {
        const status = byId('send-status');
        if (smartWaitArmed && status.textContent.startsWith('Smart Wait: ')) status.textContent = '';
        hypnosisConfirmText = '';
        smartWaitArmed = Boolean(armed) && Boolean(session);
        if (smartWaitArmed) hypnosisArmed = false;
        updateChatPlaceholder();
        if (smartWaitArmed) status.textContent = 'Smart Wait: describe what you do while waiting, then wait in game.';
    }

    function showHypnosis(value) {
        hypnosis = value && typeof value === 'object' && typeof value.offered === 'boolean' ? {
            offered: value.offered, reason: typeof value.reason === 'string' ? value.reason : '',
            undo: value.undo === true, undoName: typeof value.undoName === 'string' ? value.undoName : '',
            busy: value.busy === true} : null;
        if (hypnosisArmed && !hypnosis?.offered) setHypnosisArmed(false);
        const undo = byId('chat-hypnosis-undo');
        undo.hidden = !hypnosis?.undo || !can('send');
        // Status line says who is hypnotised while Undo is offered, unless it says something else.
        const status = byId('send-status');
        const said = status.textContent.endsWith(' is hypnotised.');
        if (!undo.hidden && (!status.textContent || said)) status.textContent = hypnosis.undoName + ' is hypnotised.';
        else if (undo.hidden && said) status.textContent = '';
        undo.title = hypnosis?.undo ? 'Put back ' + hypnosis.undoName +
            "'s core, backstory, occupation, personality, speech style and goals from before the Hypnosis" : '';
    }

    // Cleans a Hypnosis instruction into plain text (no slash prefix); native handles the protocol command.
    function cleanHypnosisInstruction(text) {
        const instruction = text.replace(/[\x00-\x1f\x7f\p{White_Space}]+/gu, ' ').trim();
        if (hypnosis?.busy) return {problem: 'Hypnosis is still waiting for the server.'};
        if (!instruction) return {problem: 'Describe who ' + hypnosisName() + ' becomes.'};
        if ([...instruction].length > HYPNOSIS_MAX) return {problem: 'Keep the instruction under ' + HYPNOSIS_MAX + ' characters.'};
        if (instruction.toLowerCase() === 'undo') return {problem: 'Use Undo Hypnosis to put the old profile back.'};
        return {text: instruction};
    }

    byId('chat-hypnosis-undo').onclick = () => {
        if (!hypnosis?.undo || !hypnosis.offered || hypnosis.busy || pendingSend || disconnected) return;
        message.disabled = true;
        byId('send').hidden = true;
        byId('query').hidden = false;
        byId('send-status').textContent = 'Sending...';
        clearSuggestions(true);
        pendingSend = ++request;
        syncControls();
        command('hypnosisUndo', {rid: directRow || 1}, pendingSend);
    };

    // Reads one-line symbol shortcuts (%, %%, !!, @, ?, >, #, **, ((text)), (text)). Zero slash commands.
    function readShortcut(text) {
        const trimmed = text.trim();
        if (trimmed === '**') return {kind: 'autoChat', text: '...'};
        const auto = /^\*\*\s*(\S[\s\S]*)$/.exec(trimmed);
        if (auto && !auto[1].includes('**')) return {kind: 'autoChat', text: auto[1].trim()};
        const noteMatch = /^\(\((.*)\)\)$/.exec(trimmed);
        if (noteMatch && noteMatch[1].trim() !== '') return {kind: 'sceneNote', text: noteMatch[1].trim()};
        const injectMatch = /^\((?!\()(.*)\)$/.exec(trimmed);
        if (injectMatch && injectMatch[1].trim() !== '') return {kind: 'injectChat', text: injectMatch[1].trim()};
        const loud = /^!!\s*(\S[\s\S]*)$/.exec(trimmed);
        if (loud) return {kind: 'speech', speech: 'SHOUT', text: loud[1].trim()};
        const closeSpeech = /^%%\s*(\S[\s\S]*)$/.exec(trimmed);
        if (closeSpeech) return {kind: 'speech', speech: 'CLOSE', text: closeSpeech[1].trim()};
        const quiet = /^%(?!%)\s*(\S[\s\S]*)$/.exec(trimmed);
        if (quiet) return {kind: 'speech', speech: 'WHISPER', text: quiet[1].trim()};
        const rest = trimmed.slice(1).trim();
        if (!rest) return null;
        if (trimmed[0] === '@') return {kind: 'narrator', text: rest};
        if (trimmed[0] === '>') return {kind: 'direct', text: rest};
        if (trimmed[0] === '#') return {kind: 'cheat', text: rest};
        if (trimmed[0] === '?' && Boolean(session?.assistantOffered || chatAssistantOffered)) return {kind: 'assistant', text: rest};
        return null;
    }

    function routeShortcut(shortcut) {
        if (shortcut.kind === 'assistant') {
            byId('send-status').textContent = 'Assistant is not available in-game on this server.';
            return true;
        }
        if (shortcut.kind === 'sceneNote') {
            if (!can('standingNoteSave')) return false;
            note.value = shortcut.text;
            message.value = '';
            showScene(true);
            showDescription(true);
            byId('note-status').textContent = 'Check the note, then press Save.';
            note.focus();
            return true;
        }
        if (shortcut.kind === 'narrator') {
            if (narratorChat && narratorTab.answering()) return false;
            if (!can('narrator')) {
                byId('send-status').textContent = 'Private narrator is not available on this server.';
                return true;
            }
            message.value = shortcut.text;
            showScene(true);
            byId('show-narrator')?.click();
            byId('send-status').textContent = 'Pick a narrator under Narrator, then press Enter to send.';
            return true;
        }
        return false;
    }

    function renderSpectatorButton() {
        const btn = byId('chat-spectator');
        if (!btn) return;
        const offered = Boolean(session?.spectatorOffered || chatSpectatorOffered);
        btn.hidden = !offered;
        const helpTip = byId('chat-spectator-help');
        if (helpTip) helpTip.hidden = !offered;
        if (!offered) return;
        byId('vanilla-section').hidden = false;
        btn.setAttribute('aria-checked', String(spectatorOn));
        const chip = document.createElement('span');
        chip.className = 'chat-state-chip ' + (spectatorOn ? 'is-on' : 'is-off');
        chip.textContent = spectatorOn ? 'On' : 'Off';
        btn.replaceChildren('Spectator ', chip);
        btn.disabled = Boolean(spectatorPending) || Boolean(pendingSend) || controlsBusy;
        btn.onclick = () => {
            if (spectatorPending || pendingSend || controlsBusy || disconnected) return;
            spectatorPending = ++request;
            btn.disabled = true;
            command('spectatorSet', {on: !spectatorOn}, spectatorPending);
        };
    }

    function receiveSpectator(data) {
        if (spectatorPending && data.request !== spectatorPending) return;
        spectatorPending = 0;
        if (data.ok && typeof data.on === 'boolean') spectatorOn = data.on;
        renderSpectatorButton();
    }

    function showControls(data) {
        const valid = list => Array.isArray(list) && list.length <= 32 &&
            list.every(row => typeof row?.value === 'string' && typeof row.label === 'string');
        if (!can('controlSet') || !valid(data.modes) || !valid(data.models) || typeof data.mode !== 'string') return;
        if (data.controlRequest !== controlRequest || typeof data.pending !== 'boolean') return;
        const busy = data.pending;
        clearTimeout(controlTimer);
        currentChatMode = data.mode;
        currentAudience = data.audience === 'everyone' ? 'everyone' : 'normal';
        replyMode = data.mode === 'AUTOCHAT';
        controlsBusy = busy;
        const audienceSection = byId('audience-section');
        if (audienceSection) {
            const hasAudience = data.audience === 'normal' || data.audience === 'everyone';
            audienceSection.hidden = !hasAudience;
            const normBtn = byId('chat-audience-normal');
            const everyoneBtn = byId('chat-audience-everyone');
            if (normBtn && everyoneBtn && hasAudience) {
                normBtn.setAttribute('aria-pressed', String(currentAudience === 'normal'));
                everyoneBtn.setAttribute('aria-pressed', String(currentAudience === 'everyone'));
                normBtn.onclick = () => { if (currentAudience !== 'normal') setControl('audience', 'normal'); };
                everyoneBtn.onclick = () => { if (currentAudience !== 'everyone') setControl('audience', 'everyone'); };
            }
        }
        showMood(data);
        if (busy) awaitControls();
        // Speech Mode selector: all 4 one-shot audio delivery levels (Whisper, Close, Normal, Shout).
        // Never mutates persistent server mode; auto-resets to Normal after one line.
        const delivery = byId('chat-speech');
        delivery.replaceChildren();
        for (const [value, label] of Object.entries(speech)) {
            delivery.append(new Option(label, value));
        }
        delivery.parentElement.hidden = false;
        delivery.value = oneShotSpeech in speech ? oneShotSpeech : 'STANDARD';
        delivery.onchange = () => {
            oneShotSpeech = delivery.value in speech ? delivery.value : 'STANDARD';
            markChip(delivery);
            updateChatPlaceholder();
        };
        // Flat Mode dropdown (no <optgroup>): Talk, Narrator, Director, Event Inject, Inject & Chat,
        // Cheat Mode, Auto Chat, Hypnosis, Smart Wait.
        const mode = byId('chat-mode');
        mode.parentElement.hidden = false;
        mode.replaceChildren();
        const availableModes = new Map(data.modes.map(row => [row.value, row.label]));
        mode.append(new Option('Talk', 'STANDARD'));
        if (availableModes.has('NARRATOR')) mode.append(new Option('Narrator', 'NARRATOR'));
        if (availableModes.has('DIRECTOR')) mode.append(new Option('Director', 'DIRECTOR'));
        if (can('standingNoteRead')) {
            mode.append(Object.assign(new Option('Event Inject', 'event-inject'), {title: 'Open the Scene Note all NPCs see'}));
        }
        if (availableModes.has('INJECTION_CHAT')) mode.append(new Option('Inject & Chat', 'INJECTION_CHAT'));
        if (availableModes.has('CHEATMODE')) mode.append(new Option('Cheat Mode', 'CHEATMODE'));
        if (availableModes.has('AUTOCHAT')) mode.append(new Option('Auto Chat', 'AUTOCHAT'));
        showHypnosis(data.hypnosis);
        if (hypnosis) {
            const option = new Option('Hypnosis', 'hypnosis');
            option.disabled = !hypnosis.offered;
            option.title = hypnosis.offered
                ? "Rewrite the NPC's core, backstory, occupation, personality, speech style and goals from one instruction"
                : hypnosis.reason;
            mode.append(option);
        }
        mode.append(Object.assign(new Option('Smart Wait', 'smart-wait'), {
            title: 'Describe what you do while waiting, then wait in game'
        }));
        const current = data.mode in speech ? 'STANDARD' : (availableModes.has(data.mode) ? data.mode : 'STANDARD');
        mode.value = smartWaitArmed ? 'smart-wait' : hypnosisArmed ? 'hypnosis' : current;
        mode.onchange = () => {
            if (mode.value === 'event-inject') {
                mode.value = smartWaitArmed ? 'smart-wait' : hypnosisArmed ? 'hypnosis' : current;
                showScene(true);
                showDescription(true);
                note.focus();
                return;
            }
            if (mode.value === 'hypnosis') {
                setHypnosisArmed(true);
                if (!hypnosisArmed) mode.value = current;
                markChip(mode);
                if (hypnosisArmed) message.focus();
                return;
            }
            if (mode.value === 'smart-wait') {
                setSmartWaitArmed(true);
                markChip(mode);
                message.focus();
                return;
            }
            const leavingSpecial = hypnosisArmed || smartWaitArmed;
            setHypnosisArmed(false);
            setSmartWaitArmed(false);
            if (leavingSpecial && mode.value === current) return markChip(mode);
            setControl('mode', mode.value || 'STANDARD');
        };
        const model = byId('chat-model');
        model.replaceChildren(...data.models.map(row => new Option(row.label, row.value)));
        if (data.model === '') model.prepend(Object.assign(new Option('Model Slot', ''), {disabled: true}));
        model.value = data.model;
        model.onchange = () => setControl('model', model.value);
        const vanilla = byId('chat-vanilla-dialogue');
        const showVanilla = typeof data.vanillaDialogue === 'boolean';
        vanilla.hidden = !showVanilla;
        const vanillaHelp = byId('chat-vanilla-help');
        if (vanillaHelp) vanillaHelp.hidden = !showVanilla;
        byId('vanilla-section').hidden = !showVanilla && !(session?.spectatorOffered || chatSpectatorOffered);
        vanilla.onclick = null;
        if (showVanilla) captions.classList.toggle('hide-vanilla', !data.vanillaDialogue);
        if (!vanilla.hidden) {
            vanilla.setAttribute('aria-checked', String(data.vanillaDialogue));
            const chip = document.createElement('span');
            chip.className = 'chat-state-chip ' + (data.vanillaDialogue ? 'is-on' : 'is-off');
            chip.textContent = data.vanillaDialogue ? 'On' : 'Off';
            vanilla.replaceChildren('Vanilla Dialogue ', chip);
            vanilla.onclick = () => {
                const nextVal = !data.vanillaDialogue;
                captions.classList.toggle('hide-vanilla', !nextVal);
                setControl('vanillaDialogue', nextVal);
            };
        }
        renderSpectatorButton();
        updateChatPlaceholder();
        const status = busy ? 'Saving...' : typeof data.status === 'string' ? data.status : '';
        if (byId('chat-halt').classList.contains('armed')) haltCovered = status;
        else byId('controls-status').textContent = status;
        for (const chip of [delivery, mode, mood]) markChip(chip);
        // Keep model and context controls available on hosts without an Advanced drawer.
        const host = byId(can('chatAdvanced') ? 'advanced-ai' : 'chat-controls');
        if (byId('chat-ai').parentElement !== host) host.append(byId('chat-ai'));
        byId('chat-controls').hidden = byId('chat-ai').hidden = false;
        syncUntargetedChat();
        syncControls();
    }

    let directRow, sceneRows, groupRows, memberCount, pendingGroup, groupFocus;
    // Auto needs both the frozen Scene rows and the native membership acknowledgement.
    function groupUnavailable() {
        return groupTools && can('manualGroup') &&
            (!!pendingGroup || directRow === undefined || (!directRow && memberCount !== groupRows.length));
    }
    function showChat(data, intent) {
        pendingGroup = 0;
        directRow = undefined;
        sceneRows = [];
        groupRows = [];
        memberCount = 0;
        objectChoices = [];
        selectedObject = 0;
        const objectList = byId('chat-object-list');
        if (objectList) {
            objectList.replaceChildren();
            objectList.hidden = true;
        }
        if (groupTools) {
            groupTools.hidden = !can('manualGroup');
            byId('group-auto').disabled = byId('group-end').disabled = true;
            byId('group-hint').textContent = 'Talk selects one NPC for text and voice until Auto.';
        }
        chat.hidden = false;
        applyChatPosition(readPref('synth_chat_position', 'center'), false);
        restoreDetailsState(['advanced-model-details', 'audience-section', 'vanilla-section', 'advanced-actions-details']);
        setVisionMenuOpen(false, false);
        chatPlayerPortrait = typeof data.playerPortrait === 'string' &&
            (/^(data:image\/|https?:\/\/)/.test(data.playerPortrait)) ? data.playerPortrait : '';
        if (byId('chat-shortcut-assistant')) {
            byId('chat-shortcut-assistant').hidden = !(session?.assistantOffered || chatAssistantOffered);
        }
        if (can('controlSet')) awaitControls();
        if (session?.spectatorOffered || chatSpectatorOffered) {
            spectatorPending = ++request;
            command('spectatorGet', {}, spectatorPending);
        }
        renderSpectatorButton();
        const hasNpcTarget = Boolean(data.name);
        const followBtn = byId('chat-follow');
        if (followBtn) followBtn.hidden = !(can('npcFollow') || chatCanFollow) || !hasNpcTarget;
        const bglBtn = byId('chat-bgl');
        if (bglBtn) {
            chatBglOn = typeof data.bgl === 'boolean' ? data.bgl : null;
            bglBtn.hidden = !hasNpcTarget || !(can('bgl') || can('profileRefresh') || can('backgroundLife'));
            bglBtn.disabled = false;
            bglBtn.textContent = chatBglOn === true ? 'Leave Background Life' : 'Join Background Life';
        }
        const targetOnlyHint = 'Look at an AI-enabled NPC, then open chat.';
        const waitBtn = advanced.querySelector('[data-advanced="waitHere"]');
        if (waitBtn) waitBtn.title = hasNpcTarget ? 'Close chat. The NPC waits here until released or the wait expires.' : targetOnlyHint;
        const releaseWaitBtn = advanced.querySelector('[data-advanced="releaseWait"]');
        if (releaseWaitBtn) releaseWaitBtn.title = hasNpcTarget ? "Close chat. End this NPC's SYNTH wait." : targetOnlyHint;
        byId('recipient').textContent = byId('recipient').title = data.name;
        byId('composer').hidden = !can('send');
        byId('chat-continue').hidden = !can('chatContinue');
        byId('chat-halt').hidden = !can('chatHalt') || !can('chatAdvanced');
        byId('chat-advanced-toggle').hidden = !can('chatAdvanced');
        note.disabled = byId('save').disabled = byId('clear').disabled = true;
        // Snapshot dot: filled when this place has a stored look, a ring when it has none, dim when unknown.
        const vision = ['stored', 'missing'].includes(data.vision) ? data.vision : 'unknown';
        const visionText = vision === 'stored' ? 'Snapshot stored for this location. Capture again to refresh it.'
            : vision === 'missing' ? 'No snapshot stored for this location.' : 'Snapshot status unknown for this location.';
        const storeLabel = vision === 'stored' ? 'Refresh Snapshot' : 'Capture Snapshot';
        if (byId('chat-vision-dot')) byId('chat-vision-dot').className = 'vision-dot is-' + vision;
        if (byId('chat-vision-store-label')) byId('chat-vision-store-label').textContent = storeLabel;
        if (byId('chat-vision-toggle')) byId('chat-vision-toggle').title = 'PipVision · ' + visionText;
        if (byId('chat-vision-wrap')) byId('chat-vision-wrap').hidden = !can('chatAdvanced');
        byId('chat-speech').parentElement.hidden = byId('chat-mode').parentElement.hidden = !can('controlSet');
        if (can('chatAdvanced')) byId('chat-controls').hidden = false;
        const savedSceneDrawer = readPref('synth_chat_drawer_scene');
        const wantScene = intent === 'scene' || (intent !== 'talk' && Boolean(intent)) || !can('send') ||
            savedSceneDrawer === '1' || (!hasNpcTarget && can('narrator') && savedSceneDrawer === null);
        const wantAdvanced = can('chatAdvanced') && readPref('synth_chat_drawer_advanced') === '1';
        showScene(wantScene, false);
        showAdvanced(wantAdvanced && !(compactDrawers && wantScene), false);
        const savedSceneTab = readPref('synth_chat_scene_tab', '');
        const wantDescriptionTab = intent === 'scene' ||
            ((intent === 'talk' || !intent) && savedSceneTab === 'description' && can('standingNoteRead'));
        const wantNarratorTab = !wantDescriptionTab && (intent === 'talk' || !intent) && can('narrator') &&
            (savedSceneTab === 'narrator' || (!hasNpcTarget && savedSceneTab !== 'npcs'));
        if (!hasNpcTarget && can('narrator')) {
            showNarratorChat(wantNarratorTab);
            if (!wantNarratorTab) showDescription(wantDescriptionTab);
        } else if (wantNarratorTab) {
            showDescription(false);
            showNarratorTab();
        } else {
            showDescription(wantDescriptionTab);
        }
        (can('send') && intent === 'talk' && hasNpcTarget ? message : byId('chat-scene-toggle')).focus();
        if (can('standingNoteRead')) readNote();
        byId('context-bar').hidden = false;
        if (!hasNpcTarget && !narratorChat) syncUntargetedChat();
        syncControls();
    }

    const captions = byId('lines');
    const newContext = document.createElement('button');
    newContext.type = 'button';
    newContext.textContent = 'Jump To Latest';
    newContext.hidden = true;
    newContext.setAttribute('aria-controls', 'lines');
    byId('context-toggle').before(newContext);
    const unread = new Set();
    let following = true;

    // Capture the scroll intent before drawer reflow. A snapshot may arrive before ResizeObserver.
    function setDrawer(panel, toggle, open) {
        const follow = !chat.hidden && nearEnd();
        panel.hidden = !open;
        byId(toggle).setAttribute('aria-expanded', String(open));
        if (follow) followCaptions();
        else if (!chat.hidden) following = nearEnd();
    }

    function nearEnd() {
        return captions.scrollHeight - captions.scrollTop - captions.clientHeight < 24;
    }

    function followCaptions() {
        unread.clear();
        newContext.hidden = true;
        captions.scrollTop = captions.scrollHeight;
        following = true;
    }

    newContext.onclick = () => {
        followCaptions();
        if (!message.disabled && !message.hidden) message.focus({preventScroll: true});
        else byId('context-toggle').focus({preventScroll: true});
    };
    captions.addEventListener('scroll', () => {
        following = nearEnd();
        if (following) {
            unread.clear();
            newContext.hidden = true;
        }
    });
    if (window.ResizeObserver) new ResizeObserver(() => {
        if (!chat.hidden && (following || nearEnd())) followCaptions();
    }).observe(captions);

    // Keep the first surviving visible row stable across eviction or snapshot replacement.
    function updateCaptions(earlier, live) {
        // The no-NPC chat's "Nothing said yet." gives way to the first caption.
        if (live || earlier.length) captions.querySelector('.chat-empty')?.remove();
        const follow = nearEnd();
        const rows = Array.from(captions.children);
        const top = captions.scrollTop;
        const offset = row => row.offsetTop - captions.offsetTop;
        const visible = follow ? [] : rows.filter(row => row.offsetHeight &&
            offset(row) + row.offsetHeight > top && offset(row) < top + captions.clientHeight);
        const anchors = visible.map(row => [row, offset(row) - top]);
        const retained = new Map();
        if (live) {
            captions.append(live);
            if (!follow) unread.add(live);
            if (captions.children.length > 100) captions.firstChild.remove();
        } else {
            // Snapshots have no IDs. Match in order so a withdrawal alone is not an arrival.
            const previous = rows.filter(row => row.classList.contains('earlier'));
            let next = 0;
            for (const item of earlier) {
                const index = previous.findIndex((row, i) => i >= next && row.isEqualNode(item));
                if (index < 0) {
                    if (!follow && !captions.classList.contains('collapsed')) unread.add(item);
                } else {
                    if (unread.has(previous[index])) unread.add(item);
                    retained.set(previous[index], item);
                    next = index + 1;
                }
            }
            previous.forEach(row => row.remove());
            captions.prepend(...earlier);
        }
        if (follow) return followCaptions();
        let position = top;
        for (const [row, distance] of anchors) {
            const match = row.isConnected ? row : retained.get(row);
            if (!match) continue;
            position = offset(match) - distance;
            break;
        }
        captions.scrollTop = position;
        if (nearEnd()) return followCaptions();
        following = false;
        // Withdrawals and eviction can remove the last unseen line.
        for (const row of unread) if (!row.isConnected) unread.delete(row);
        newContext.hidden = unread.size === 0;
    }

    function showContext(open) {
        const resume = open && captions.classList.contains('collapsed') && nearEnd();
        captions.classList.toggle('collapsed', !open);
        if (resume) followCaptions();
        const toggle = byId('context-toggle');
        toggle.textContent = open ? '\u2212' : '+';
        const label = open ? 'Minimize captions' : 'Expand captions';
        toggle.title = label;
        toggle.setAttribute('aria-label', label);
        toggle.setAttribute('aria-expanded', String(open));
    }

    function chatLine(speaker, text, kind, vanilla = false, portraitSrc = '') {
        const line = document.createElement('p');
        const name = document.createElement('strong');
        name.textContent = speaker;
        if (kind === 'player') line.classList.add('player');
        if (vanilla) line.classList.add('vanilla');
        if (typeof portraitSrc === 'string' && /^(data:image\/|https?:\/\/)/.test(portraitSrc)) {
            const img = new Image();
            img.alt = '';
            img.className = 'chat-line-portrait';
            img.onerror = () => img.remove();
            img.src = portraitSrc;
            line.append(img);
        }
        line.append(name, text);
        return line;
    }

    const savedToggle = byId('saved-toggle'), options = byId('saved-options'), cancel = byId('saved-cancel');
    const offer = byId('saved-offer'), remove = byId('saved-delete'), warning = byId('saved-warning');
    const counts = [5, 10, 20, 50, 100];
    let savedRequest = 0, savedTimer, phase = '', selectedCount, until = 0;
    const uncertain = 'Deletion uncertain. Check History before taking further action.';

    let offerBounds;

    // CSS zoom, drawer changes and wrapping can move the buttons between native replies.
    function confirmationVisible() {
        if (document.hidden || !offerBounds || !warning.textContent) return false;
        const confirm = remove.getBoundingClientRect();
        if (confirm.left < offerBounds.right && confirm.right > offerBounds.left &&
            confirm.top < offerBounds.bottom && confirm.bottom > offerBounds.top) return false;

        return [warning, cancel, remove].every(node => {
            const box = node.getBoundingClientRect();
            if (box.width < 6 || box.height < 6 || box.left < 0 || box.top < 0 ||
                box.right > innerWidth || box.bottom > innerHeight ||
                node.scrollHeight > node.clientHeight || node.scrollWidth > node.clientWidth ||
                !node.checkVisibility?.({checkOpacity: true, checkVisibilityCSS: true})) return false;
            // Hit-test across the surface to catch clipped ancestors and obscuring panels.
            return [box.left + 2, box.left + box.width / 2, box.right - 2].every(x =>
                [box.top + 2, box.top + box.height / 2, box.bottom - 2].every(y =>
                    document.elementFromPoint(x, y) === node));
        });
    }

    function endSaved(result = '', notify = true) {
        if (notify && savedRequest) command('savedCancel');
        if (notify && phase === 'submitting') result = uncertain;
        clearTimeout(savedTimer);
        offerBounds = null;
        phase = '';
        savedRequest = until = 0;
        if (result === uncertain) savedToggle.disabled = true;
        options.hidden = remove.hidden = offer.disabled = remove.disabled = true;
        savedToggle.setAttribute('aria-expanded', 'false');
        warning.textContent = '';
        syncSuggestions();
        byId('saved-result').textContent = result;
        if (result && advanced.hidden && advanced.contains(options)) byId('controls-status').textContent = result;
    }

    function savedCommand(action, next, fields = {previous: savedRequest}) {
        clearTimeout(savedTimer);
        phase = next;
        offer.disabled = remove.disabled = true;
        clearSuggestions();
        const n = savedRequest = ++request;
        savedTimer = setTimeout(() => {
            if (savedRequest === n) endSaved('Events unavailable.');
        }, next === 'submitting' ? 28000 : 19000);
        command(action, fields, n);
    }

    function selectCount(count) {
        if (phase === 'submitting') return;
        // One history delete at a time.
        if (lineDeleting) {
            byId('saved-result').textContent = lineOutcomes.busy;
            return;
        }
        if (disconnected || pendingSend || controlsBusy) return endSaved();
        // Give the warning and both confirmation buttons the full compact workspace.
        if (compactDrawers && options.hidden) {
            showScene(false);
            if (!advanced.contains(options)) showAdvanced(false);
        }
        selectedCount = count;
        for (const n of counts) byId('last-' + n).setAttribute('aria-pressed', String(count === n));
        byId('saved-result').textContent = '';
        warning.textContent = 'Checking events...';
        options.hidden = offer.hidden = false;
        remove.hidden = true;
        savedToggle.setAttribute('aria-expanded', 'true');
        savedCommand('savedSelect', 'selecting', {count});
    }
    for (const n of counts) byId('last-' + n).onclick = () => selectCount(n);
    savedToggle.onclick = () => options.hidden ? selectCount(5) : endSaved();
    cancel.onclick = () => { endSaved(); savedToggle.focus(); };
    window.addEventListener('resize', () => { if (savedRequest && phase !== 'submitting') endSaved(); });
    window.addEventListener('blur', () => { if (savedRequest) endSaved(); });
    byId('saved-tools').addEventListener('focusout', event => {
        if (savedRequest && !event.currentTarget.contains(event.relatedTarget)) endSaved();
    });

    // Separate buttons prevent a repeated key or a delayed double click from crossing the warning.
    function deliberate(button, expected, run) {
        let down = 0, bounds;
        button.onpointerdown = e => {
            down = e.isTrusted && e.button === 0 ? savedRequest : 0;
            bounds = button.getBoundingClientRect();
        };
        button.onpointercancel = () => { down = 0; };
        button.onclick = e => {
            const pressed = down;
            down = 0;
            if (e.isTrusted && e.detail === 1 && pressed === savedRequest && phase === expected) run(bounds);
        };
        button.onkeydown = e => {
            if (e.key !== 'Enter' && e.key !== ' ') return;
            e.preventDefault();
            if (e.isTrusted && !e.repeat && !e.isComposing && phase === expected) run();
        };
    }
    deliberate(offer, 'selected', (bounds = offer.getBoundingClientRect()) => {
        offerBounds = bounds;
        warning.textContent = 'Checking events...';
        cancel.focus();
        savedCommand('savedOffer', 'offering');
    });
    deliberate(remove, 'armed', () => {
        if (!confirmationVisible() || performance.now() >= until || pendingSend || controlsBusy || disconnected) return endSaved();
        warning.textContent = 'Deleting events...';
        cancel.focus();
        savedCommand('savedDelete', 'submitting');
    });

    function showSaved(data) {
        if (!savedRequest || data.request !== savedRequest || disconnected || pendingClose) return;
        if (data.status === 'unavailable') return endSaved('Events unavailable.');
        if (phase === 'submitting') {
            if (data.status === 'deleted') return endSaved('Events deleted. Local captions are unchanged.', false);
            if (data.status === 'refreshFailed') return endSaved('Events deleted. Reopen History to refresh.', false);
            return endSaved(uncertain);
        }
        if (phase === 'selecting' && data.status === 'selected') {
            clearTimeout(savedTimer);
            phase = 'selected';
            warning.textContent = 'Last ' + selectedCount + ' events with ' + session.name + '. Local captions are separate.';
            offer.disabled = false;
        } else if (phase === 'offering' && data.status === 'preview') {
            const n = data.found;
            if (!Number.isInteger(n) || n < 1 || n > selectedCount) return endSaved();
            warning.textContent = 'Press Confirm to delete the last ' + (n === 1 ? 'event.' : n + ' events.');
            offer.hidden = true;
            remove.hidden = false;
            cancel.focus();
            options.scrollIntoView({block: 'nearest'});
            if (!confirmationVisible()) return endSaved();
            until = performance.now() + 4000;
            savedCommand('savedShown', 'showing');
            clearTimeout(savedTimer);
            const nShown = savedRequest;
            savedTimer = setTimeout(() => { if (savedRequest === nShown) endSaved('Confirmation expired.'); }, 4000);
        } else if (phase === 'showing' && data.status === 'armed' && performance.now() < until) {
            remove.disabled = false;
            if (!confirmationVisible()) return endSaved();
            phase = 'armed';
        }
    }

    // Puts every caption's delete back to its first press; nothing is sent.
    function disarmLineDeletes() {
        const status = byId('send-status');
        if (status.textContent === 'Press × again to delete this line.') status.textContent = '';
        byId('lines').querySelectorAll('.line-delete.armed').forEach(button => {
            clearTimeout(button.armTimer);
            button.classList.remove('armed');
            button.title = 'Delete this line';
        });
    }

    // Per-line delete. The first press arms the line's ×; a second press within four seconds asks native to
    // delete that line from this game's saved history. Identical newer captions are counted, so native picks this one.
    function lineDeleteButton(row) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'line-delete';
        button.textContent = '×';
        button.title = 'Delete this line';
        button.setAttribute('aria-label', 'Delete this line');
        button.disabled = !!lineDeleting;
        button.onclick = event => {
            event.stopPropagation();
            if (button.disabled || lineDeleting) return;
            if (savedRequest || pendingSend || controlsBusy || disconnected) {
                byId('send-status').textContent = 'Wait for the current request to finish.';
                return;
            }
            if (!button.classList.contains('armed')) {
                disarmLineDeletes();
                button.classList.add('armed');
                button.title = 'Press × again to delete this line';
                button.armTimer = setTimeout(disarmLineDeletes, 4000);
                byId('send-status').textContent = 'Press × again to delete this line.';
                return;
            }
            disarmLineDeletes();
            let occurrence = 0;
            for (let next = row.nextElementSibling; next; next = next.nextElementSibling) {
                if (next.dataset.speaker === row.dataset.speaker && next.dataset.text === row.dataset.text) occurrence++;
            }
            lineDeleting = ++request;
            lineDeleteRow = row;
            byId('send-status').textContent = 'Deleting line...';
            syncControls();
            const asked = lineDeleting;
            lineDeleteTimer = setTimeout(() => {
                if (lineDeleting !== asked) return;
                lineDeleting = 0;
                byId('send-status').textContent = lineOutcomes.unconfirmed;
                syncControls();
            }, 50000);
            command('lineDelete', {speaker: row.dataset.speaker, text: row.dataset.text, occurrence}, asked);
        };
        return button;
    }

    const lineOutcomes = {
        deleted: 'Line deleted.',
        missing: 'That line is not in the saved history.',
        earlier_load: 'That line belongs to the loaded save, so it stays.',
        referenced: 'That line could not be deleted: other records use it.',
        busy: 'The last delete is still waiting for the server.',
        unconfirmed: 'Delete unconfirmed. Reopen chat to check before trying again.',
        unavailable: 'Deleting needs the server. Try again.'
    };

    // Native's one answer to a caption delete; a deleted line leaves the captions.
    function showLineDeleted(data) {
        if (!lineDeleting || data.request !== lineDeleting) return;
        clearTimeout(lineDeleteTimer);
        lineDeleting = 0;
        const key = data.outcome === 'kept' ? data.reason : data.outcome;
        if (data.outcome === 'deleted' && lineDeleteRow?.isConnected) lineDeleteRow.remove();
        lineDeleteRow = null;
        byId('send-status').textContent = lineOutcomes[key] || lineOutcomes.unavailable;
        syncControls();
    }

    // Replace only the local preview. Live lines retain their arrival order and identity.
    function showRecent(data) {
        // New rows replace the old ones, so an armed × cannot carry over.
        disarmLineDeletes();
        const list = byId('lines');
        const liveCount = list.querySelectorAll('p:not(.earlier)').length;
        const lines = data.lines;
        if (!Array.isArray(lines) || lines.length > 12 ||
            lines.some(row => typeof row?.speaker !== 'string' || typeof row.text !== 'string' ||
                typeof row.vanilla !== 'boolean')) {
            updateCaptions([]);
            byId('context-status').textContent = 'Recent context unavailable.';
            return;
        }
        const room = Math.max(0, 100 - liveCount);
        const earlier = (room ? lines.slice(-room) : []).map(row => {
            const line = chatLine((row.vanilla ? '[Vanilla] ' : '') + row.speaker, row.text,
                row.kind === 'player' ? 'player' : 'npc', row.vanilla === true,
                row.portrait || (row.kind === 'player' ? chatPlayerPortrait : ''));
            line.classList.add('earlier');
            // Spoken lines can be deleted from the saved history; vanilla dialogue cannot.
            if (!row.vanilla && can('lineDelete')) {
                line.dataset.speaker = row.speaker;
                line.dataset.text = row.text;
                line.append(lineDeleteButton(line));
            }
            return line;
        });
        updateCaptions(earlier);
        byId('context-status').textContent = list.children.length ? '' : 'Nothing yet.';
    }

    function readNote(retrying = false) {
        pendingNote = ++request;
        syncControls();
        watchNote(pendingNote, retrying);
        command('standingNoteRead', {rid: 1}, pendingNote);
    }

    function lockNote() {
        pendingNote = 0;
        session.capabilities = session.capabilities.filter(key => typeof key === 'string' && !key.startsWith('standingNote'));
        syncControls();
        // Keep an unconfirmed draft available for review without allowing another write.
        if (!note.value && !note.dataset.saved) {
            if (document.activeElement === byId('description')) byId('show-npcs').focus();
            showDescription(false);
        } else if (!drawer.hidden && !byId('notes').hidden && document.activeElement === document.body) {
            byId('description').focus();
        }
        byId('note-status').textContent = noteIntent === '' ?
            'Clear unconfirmed. Reopen to refresh.' : noteIntent ?
            'Save unconfirmed. Copy your draft before reopening.' : 'Note unconfirmed. Reopen to refresh.';
        noteIntent = null;
        refreshDiscard();
    }

    function watchNote(number, retrying = false) {
        noteTimer = setTimeout(() => {
            if (number !== pendingNote || disconnected || pendingClose) return;
            savingNote = false;
            if (retrying) return lockNote();
            byId('note-status').textContent = 'Note unconfirmed. Reading again...';
            readNote(true);
        }, panelTimeout);
    }

    // Keep the draft editable, but never send it to the previous audience while a change is in flight.
    function changeGroup(action, fields) {
        if (pendingGroup || directRow === undefined || disconnected || pendingClose) return;
        pendingGroup = ++request;
        groupFocus = document.activeElement;
        drawMembership();
        byId('group-hint').textContent = 'Confirming recipients...';
        command(action, fields, pendingGroup);
    }

    // A direct selection never changes membership. Only native acknowledgements change the checkboxes.
    function drawMembership() {
        if (!sceneRows.length) return;
        const names = groupRows.map(id => sceneRows[id - 1].name);
        const activeObj = selectedObject > 0 ? objectChoices.find(item => item.oid === selectedObject) : null;
        // The pill names who answers: selected Item NPC, one NPC, or Auto with the group in its tooltip.
        byId('recipient').textContent = activeObj ? activeObj.name : directRow ? sceneRows[directRow - 1].name : 'Auto';
        if (hypnosisArmed) setHypnosisArmed(true);
        byId('recipient').title = activeObj ? activeObj.name : directRow ? sceneRows[directRow - 1].name :
            memberCount !== names.length ? 'Group members: ' + memberCount + ' (some unavailable)' :
            names.length ? 'Group: ' + names.join(', ') : 'Nearest NPC';
        groupTools.querySelector('.group-count')?.replaceChildren('Group · ' + memberCount + ' of 6');
        byId('group-auto').setAttribute('aria-pressed', String(!directRow && !activeObj));
        byId('group-auto').disabled = !!pendingGroup || memberCount !== names.length;
        byId('group-end').disabled = !!pendingGroup || !memberCount;
        // End Group disables while pending and hides at zero, so return its focus to Auto after the ack.
        const endFocus = document.activeElement === byId('group-end') ||
            (groupFocus === byId('group-end') && document.activeElement === document.body);
        if (!memberCount && !pendingGroup && endFocus) byId('group-auto').focus();
        if (!pendingGroup) groupFocus = null;
        byId('group-end').hidden = !memberCount;
        if (memberCount !== names.length) byId('group-hint').textContent = 'Some members are unavailable. End group or choose Talk.';
        syncControls();
        byId('chat-target-list').querySelectorAll('.scene-row').forEach(row => {
            const id = Number(row.dataset.rid);
            const box = row.querySelector('input');
            box.checked = groupRows.includes(id);
            row.querySelector('.scene-tag').hidden = !box.checked;
            box.disabled = !!pendingGroup || (!box.checked && memberCount >= 6);
            row.querySelector('.scene-direct').disabled = !!pendingGroup;
            row.querySelector('.scene-direct').setAttribute('aria-pressed', String(selectedObject === 0 && id === directRow));
        });
    }

    if (groupTools) {
        byId('group-auto').onclick = () => changeGroup('groupAuto');
        byId('group-end').onclick = () => changeGroup('groupEnd');
    }

    // The host freezes and filters the scene before publishing its single ordered snapshot.
    function showGroup(targets) {
        const list = byId('chat-target-list');
        if (list.children.length || !Array.isArray(targets) || !targets.length || targets.length > 16 ||
            targets.some((row, i) => row?.rid !== i + 1 || typeof row.name !== 'string')) return;
        byId('saved-tools').hidden = targets[0].name !== session.name || targets.slice(1).some(row => row.name === session.name) || !can('controlSet') || !can('send');
        sceneRows = targets;
        for (const {rid, name, role, profile, distance} of targets) {
            // Internal ids stay hidden unless two NPCs share this name.
            const tag = targets.filter(row => row.name === name).length > 1 ? ' · #' + rid : '';
            const row = document.createElement('li');
            row.className = 'scene-row';
            row.dataset.rid = rid;
            const label = document.createElement('span');
            const shown = document.createElement('span');
            shown.className = 'scene-name';
            shown.textContent = name;
            shown.title = name + tag;
            label.append(shown);
            const detail = document.createElement('small');
            // In group mode the Group tag says how the row takes part; only a duplicate name adds its number.
            const relation = groupTools && can('manualGroup') ? tag.slice(3) : (rid === 1 ? 'Talking to' : 'Nearby · Inspect only') + tag;
            detail.textContent = [relation, role].filter(Boolean).join(' · ');
            const member = document.createElement('span');
            member.className = 'scene-tag';
            member.textContent = 'Group';
            member.hidden = true;
            detail.append(member);
            label.append(detail);
            // Show each row's distance in metres (70 game units each); the host sends 0 when unknown.
            const metres = document.createElement('small');
            metres.className = 'scene-distance';
            if (Number.isInteger(distance) && distance > 0) metres.textContent = Math.max(1, Math.round(distance / 70)) + ' m';
            metres.hidden = !metres.textContent;
            const button = document.createElement('button');
            button.className = 'scene-profile';
            button.textContent = '⋯';
            button.title = 'Profile for ' + name;
            button.setAttribute('aria-label', ['Profile', name, relation, role].filter(Boolean).join(' · '));
            button.hidden = !can('profileRefresh') || profile === false;
            button.onclick = () => {
                if (writing || !dialog.hidden || !row.isConnected) return;
                selected = {rid, button, name: name + tag, focusRoleplay: destination === 'profile' && rid === 1,
                    focusLife: destination === 'lifeProfile' && rid === 1};
                // Keep keyboard order aligned with the entry point, including after Back.
                if (selected.focusRoleplay) settings.prepend(roleplaySection);
                else settings.append(roleplaySection);
                byId('profile-panel-target').textContent = name + tag;
                dialog.hidden = false;
                chat.setAttribute('aria-hidden', 'true');
                byId('profile-close').focus();
                readProfile();
            };
            const avatar = document.createElement('span');
            avatar.className = 'scene-avatar';
            if (groupTools && can('manualGroup')) {
                const box = document.createElement('input');
                box.type = 'checkbox';
                box.setAttribute('aria-label', 'Group member · ' + name + tag);
                box.onchange = () => {
                    box.checked = groupRows.includes(rid);
                    changeGroup('groupToggle', {rid});
                };
                const direct = document.createElement('button');
                direct.className = 'scene-direct';
                direct.textContent = 'Talk';
                direct.setAttribute('aria-label', 'Talk directly to ' + name + tag);
                direct.onclick = () => changeGroup('groupTalk', {rid});
                // Row order: who, then the row's actions, then the group tick.
                row.append(avatar, label, metres, direct, button, box);
            } else row.append(avatar, label, metres, button);
            list.append(row);
        }
        syncControls();
        if (['profile', 'lifeProfile'].includes(destination) && can('profileRefresh')) {
            list.querySelector('[data-rid="1"] .scene-profile').click();
        }
        destination = '';
    }

    // Renders present Item NPCs in the Scene drawer (DOM-safe textContent only; never joins manual Groups).
    function renderObjectChoices() {
        const list = byId('chat-object-list');
        if (!list) return;
        list.replaceChildren();
        const activeObj = selectedObject > 0 ? objectChoices.find(item => item.oid === selectedObject) : null;
        if (activeObj) {
            nobodyChat = false;
            const recipient = byId('recipient');
            recipient.textContent = recipient.title = activeObj.name;
            recipient.classList.remove('is-nobody');
            message.placeholder = 'Say something to ' + activeObj.name + '...';
            byId('composer').hidden = false;
        } else if (!sceneRows.length && !chat.hidden) {
            if (session?.type === 'chatSetTarget') syncUntargetedChat();
            else if (!narratorChat) showNobodyChat();
        }
        if (!objectChoices.length) {
            list.hidden = true;
            syncControls();
            return;
        }
        const heading = document.createElement('li');
        heading.className = 'scene-object-heading';
        heading.textContent = 'Item NPCs';
        list.append(heading);
        for (const item of objectChoices) {
            const row = document.createElement('li');
            row.className = 'scene-object-row' + (item.oid === selectedObject ? ' is-selected' : '');
            row.dataset.oid = String(item.oid);

            const label = document.createElement('span');
            label.className = 'scene-object-label';
            const nameEl = document.createElement('span');
            nameEl.className = 'scene-object-name';
            nameEl.textContent = item.name;
            nameEl.title = item.name;
            label.append(nameEl);

            const meta = document.createElement('span');
            meta.className = 'scene-object-meta';
            const kindBadge = document.createElement('span');
            kindBadge.className = 'scene-object-badge';
            kindBadge.textContent = 'Item';
            meta.append(kindBadge);
            if (item.held) {
                const heldBadge = document.createElement('span');
                heldBadge.className = 'scene-object-badge';
                heldBadge.textContent = 'Held';
                meta.append(heldBadge);
            }
            if (item.isPrivate) {
                const privBadge = document.createElement('span');
                privBadge.className = 'scene-object-badge';
                privBadge.textContent = 'Private';
                meta.append(privBadge);
            }
            label.append(meta);

            const metres = document.createElement('small');
            metres.className = 'scene-object-distance';
            if (!item.held && Number.isInteger(item.distance) && item.distance > 0) {
                metres.textContent = Math.max(1, Math.round(item.distance / 70)) + ' m';
            }
            metres.hidden = !metres.textContent;

            const talk = document.createElement('button');
            talk.type = 'button';
            talk.className = 'scene-object-talk';
            talk.textContent = 'Talk';
            talk.setAttribute('aria-pressed', String(item.oid === selectedObject));
            talk.setAttribute('aria-label', 'Talk to ' + item.name);
            talk.onclick = () => {
                if (disconnected || pendingClose || pendingSend) return;
                const next = item.oid === selectedObject ? 0 : item.oid;
                command('objectTalk', {object: next});
            };
            row.append(label, metres, talk);
            list.append(row);
        }
        if (activeObj && !sceneRows.length && byId('show-npcs')?.getAttribute('aria-pressed') === 'false') {
            showDescription(false);
        }
        const onNpcsTab = byId('show-npcs')?.getAttribute('aria-pressed') !== 'false' && byId('notes')?.hidden !== false;
        list.hidden = !onNpcsTab;
        if (sceneRows.length) drawMembership();
        else syncControls();
    }

    function showObjectChoices(data) {
        if (!Array.isArray(data.objects) || data.objects.length > MAX_ITEM_NPC_ITEMS) return;
        const clean = [];
        for (let i = 0; i < data.objects.length; ++i) {
            const entry = data.objects[i];
            if (!entry || !Number.isInteger(entry.oid) || entry.oid !== i + 1 ||
                typeof entry.name !== 'string' || !entry.name.trim()) return;
            clean.push({
                oid: entry.oid,
                name: entry.name.slice(0, 120),
                distance: Number.isInteger(entry.distance) && entry.distance >= 0 ? entry.distance : 0,
                held: entry.held === true,
                isPrivate: entry.isPrivate === true
            });
        }
        objectChoices = clean;
        selectedObject = Number.isInteger(data.selected) && data.selected >= 0 && data.selected <= clean.length
            ? data.selected : 0;
        renderObjectChoices();
    }

    function watchProfile(number, retrying = false) {
        profileTimer = setTimeout(() => {
            if (number !== pendingProfile || disconnected || pendingClose) return;
            writing = false;
            discardRoleplay.hidden = true;
            profileCloseLabel('Back');
            if (!retrying) return readProfile(true);
            pendingProfile = 0;
            byId('profile-refresh').disabled = byId('profile-refresh').hidden = false;
            byId('profile-problem').textContent = 'Profile unconfirmed. Press Read Again.';
        }, panelTimeout);
    }

    function readProfile(retrying = false) {
        if (!selected || writing) return;
        // Read Again hides once the reply lands, so give focus a stable home first.
        if (document.activeElement === byId('profile-refresh')) byId('profile-close').focus();
        discardRoleplay.hidden = true;
        revision = '';
        settings.hidden = settings.disabled = true;
        byId('profile-refresh').disabled = true;
        byId('profile-access').textContent = '';
        byId('profile-problem').textContent = 'Reading profile...';
        pendingProfile = ++request;
        watchProfile(pendingProfile, retrying);
        command('profileRefresh', {rid: selected.rid}, pendingProfile);
    }

    function editProfile(action, fields) {
        if (!selected || settings.disabled || writing || !revision) return;
        if (action !== 'profileRoleplay' && roleplayDirty()) {
            byId('profile-problem').textContent = 'Save or undo your roleplay edits first.';
            return;
        }
        discardRoleplay.hidden = true;
        writing = true;
        profileCloseLabel('Close Chat');
        settings.disabled = byId('profile-refresh').disabled = true;
        byId('profile-problem').textContent = 'Saving...';
        pendingProfile = ++request;
        watchProfile(pendingProfile);
        command(action, {rid: selected.rid, revision, ...fields}, pendingProfile);
    }

    // Each field is limited to 4,000 bytes, as the server checks.
    byId('roleplay-save').onclick = () => {
        const fields = {};
        if (byId('roleplay-section').hidden || byId('roleplay-save').disabled) return;
        for (const field of roleplayFields) {
            if (new TextEncoder().encode(field.value).length > 4000) {
                byId('roleplay-status').textContent = field.previousElementSibling.textContent + ' is too long.';
                return field.focus();
            }
            fields[field.dataset.roleplay] = roleplayValue(field.value);
        }
        // Reserve 1,536 bytes for the native IDs, escaped plugin, revision and JSON envelope.
        if (new TextEncoder().encode(JSON.stringify(fields)).length + 1536 > 20480) {
            byId('roleplay-status').textContent = 'Roleplay is too large to send. Shorten the text and try again.';
            return;
        }
        if (can('profileRoleplay')) editProfile('profileRoleplay', fields);
    };

    select.onchange = () => {
        const profile = Number(select.value);
        select.value = select.dataset.saved;
        if (can('profileAssign')) editProfile('profileAssign', {profile});
    };

    function showProfile(reply) {
        if (!selected || reply.rid !== selected.rid || reply.request !== pendingProfile ||
            !pendingProfile || reply.writing) return;
        clearTimeout(profileTimer);
        discardRoleplay.hidden = true;
        const saved = writing;
        writing = false;
        profileCloseLabel('Back');
        pendingProfile = 0;
        byId('profile-refresh').disabled = false;
        const data = reply.data;
        const listed = Array.isArray(data?.profiles) ? data.profiles : Array.isArray(data?.slots) ? data.slots : null;
        if (reply.state !== 'ready' || reply.problem || typeof data?.revision !== 'string' ||
            !data.revision.trim() || new TextEncoder().encode(data.revision).length > 256 || (saved && data.revision === revision) ||
            !listed || listed.length > 256 || !data.profile) {
            byId('profile-problem').textContent = reply.problem || 'Could not confirm the profile. Press Read Again.';
            byId('profile-refresh').hidden = false;
            return;
        }
        revision = data.revision;
        byId('profile-problem').textContent = saved ? 'Saved' : '';
        byId('profile-refresh').hidden = true;
        // List every profile by name. An ID is added only to a blank name or one that two profiles share.
        const labels = new Map([data.profile, ...listed].filter(entry => Number.isSafeInteger(entry?.id) &&
            (entry.id > 0 || entry === data.profile) && typeof entry.label === 'string')
            .map(entry => [entry.id, entry.label.trim()]));
        const profileName = item => {
            const label = item.label.trim();
            const base = item.default === true || item.id === 0 ? (label ? label + ' (server default)' : '(server default)') : label;
            const shared = Array.from(labels).some(([id, other]) => id !== item.id && other === label);
            return !base ? 'Profile ' + item.id : shared ? base + ' · #' + item.id : base;
        };
        select.textContent = '';
        for (const entry of listed) {
            if (Number.isSafeInteger(entry?.id) && entry.id > 0) select.add(new Option(profileName(entry), entry.id));
        }
        const offered = select.options.length;
        const hint = byId('profile-select-hint');
        if (hint) hint.textContent = (data.locked ? 'This profile is read-only.' :
            !offered ? 'No profiles are available to choose from.' :
            !can('profileAssign') ? 'Profile selection is read-only in this menu.' :
            'Only affects ' + selected.name + '.');
        if (!Array.from(select.options).some(option => option.value === String(data.profile.id))) {
            const current = new Option(profileName(data.profile), String(data.profile.id));
            current.disabled = true;
            select.add(current, 0);
        }
        select.value = String(data.profile.id);
        select.dataset.saved = select.value;
        select.disabled = !can('profileAssign') || !offered;
        for (const [key, id] of [['middleTerm', 'profile-middle-term'], ['random', 'profile-random'], ['bgl', 'profile-bgl']]) {
            const button = byId(id);
            const on = data[key]?.on;
            button.parentElement.hidden = typeof on !== 'boolean';
            button.setAttribute('aria-checked', String(on === true));
            button.textContent = '';
            button.disabled = !can(key);
            button.onclick = () => editProfile('profileSetting', {setting: key, enabled: !on});
        }
        const randomHint = byId('profile-random-hint');
        if (randomHint) {
            if (data.rotateMode === false) {
                randomHint.textContent = 'Random Model is off on the server.';
                randomHint.hidden = false;
            } else if (!can('random') || data.locked) {
                randomHint.textContent = 'Read-only in this menu.';
                randomHint.hidden = false;
            } else {
                randomHint.hidden = true;
            }
        }
        if (typeof data.bgl?.on === 'boolean' && selected.rid === (directRow || 1)) {
            chatBglOn = data.bgl.on;
            const bglBtn = byId('chat-bgl');
            if (bglBtn && !bglBtn.hidden) bglBtn.textContent = chatBglOn ? 'Leave Background Life' : 'Join Background Life';
        }
        const connectors = byId('profile-connectors');
        connectors.replaceChildren();
        for (const item of Array.isArray(data.connectors) ? data.connectors : []) {
            if (!item?.label) continue;
            const row = document.createElement('div');
            row.className = 'row connector';
            const role = document.createElement('span');
            role.textContent = item.role || '';
            row.append(role, String(item.label));
            connectors.append(row);
        }
        byId('connector-section').hidden = !connectors.childElementCount;
        // Null text is longer than the in-game editor takes; it stays a dashboard edit.
        const roleplay = data.roleplay;
        const available = roleplayFields.every(field =>
            typeof roleplay?.[field.dataset.roleplay] === 'string');
        roleplaySection.hidden = !can('profileRoleplay') || (!available && roleplay !== null);
        byId('profile-access').textContent = !can('profileRoleplay') ? 'Roleplay unavailable in this menu.' :
            roleplaySection.hidden ? '' :
            roleplay === null ? 'Roleplay is too long to edit in game. Use the server dashboard.' :
            data.locked ? 'This profile is read-only.' : '';
        for (const field of roleplayFields) {
            field.readOnly = !available;
            if (!available) {
                if (!roleplayChanged(field)) field.value = field.dataset.saved = '';
                continue;
            }
            // A read rebases untouched fields. Only a confirmed write replaces the whole draft.
            const keep = !saved && roleplayChanged(field);
            field.dataset.saved = roleplay[field.dataset.roleplay].replace(/\r\n?/g, '\n');
            if (!keep) field.value = field.dataset.saved;
        }
        byId('roleplay-save').disabled = !available;
        byId('roleplay-status').textContent = '';
        if (roleplayDirty()) {
            byId('profile-refresh').hidden = available && !data.locked;
            byId('profile-problem').textContent = available && !data.locked ?
                'Unsaved roleplay edits kept. Review before saving.' : 'Unsaved roleplay edits kept. Press Read Again to retry.';
        }
        settings.hidden = false;
        settings.disabled = data.locked === true;
        if (selected.focusLife) {
            selected.focusLife = false;
            const toggle = byId('profile-bgl');
            if (!toggle.parentElement.hidden && document.activeElement === byId('profile-close')) toggle.focus();
        }
        if (selected.focusRoleplay && !saved && available && !roleplaySection.hidden && !settings.disabled) {
            selected.focusRoleplay = false;
            roleplayFields[0].focus({preventScroll: true});
            byId('profile-panel').scrollTop = 0;
        }
    }

    // Auto Chat suggestions: auto-populate 2 quick replies with 350ms debounce when Auto Chat mode is active.
    const replyPanel = byId('chat-suggestions'), replyOptions = byId('reply-options');
    const refresh = byId('reply-refresh'), replyStatus = byId('reply-status');
    let replyMode = false, pair = 0, replyTimer, replyDeadline, replyAutoLoaded = false;

    function eligibleReplies() {
        return session && !chat.hidden && !disconnected && !pendingClose && !pendingSend && !savedRequest &&
            !savingNote && !controlsBusy && replyMode && !smartWaitArmed && !hypnosisArmed && !spectatorOn &&
            can('chatSuggest') && can('send') && !groupUnavailable() && (!can('manualGroup') || directRow === 1);
    }

    function clearSuggestions(cancel = true) {
        clearTimeout(replyTimer);
        clearTimeout(replyDeadline);
        if (cancel && pair) command('chatDismiss');
        pair = 0;
        replyAutoLoaded = false;
        replyOptions.replaceChildren();
        refresh.disabled = false;
        refresh.textContent = 'Suggest Replies';
        replyStatus.textContent = '';
        replyPanel.hidden = true;
    }

    function requestReplies() {
        if (!eligibleReplies() || message.value || refresh.disabled) return;
        refresh.disabled = true;
        replyAutoLoaded = true;
        replyOptions.replaceChildren();
        replyStatus.textContent = 'Thinking...';
        pair = 0;
        clearTimeout(replyTimer);
        replyTimer = setTimeout(() => {
            if (!eligibleReplies() || message.value) {
                clearSuggestions();
                return syncSuggestions();
            }
            pair = ++request;
            replyDeadline = setTimeout(() => {
                clearSuggestions();
                syncSuggestions();
                replyStatus.textContent = 'No replies available.';
            }, 11000);
            command('chatSuggest', {rid: 1}, pair);
        }, 350);
    }

    function syncSuggestions() {
        if (!eligibleReplies()) return clearSuggestions();
        replyPanel.hidden = Boolean(message.value);
        if (!replyPanel.hidden && !replyAutoLoaded && !pair && !replyOptions.childElementCount) {
            requestReplies();
        }
    }

    message.oninput = syncSuggestions;
    refresh.onclick = () => requestReplies();

    function showSuggestions(data) {
        if (!pair || data.request !== pair || !eligibleReplies()) return;
        clearTimeout(replyDeadline);
        replyOptions.replaceChildren();
        refresh.disabled = false;
        refresh.textContent = 'Refresh Replies';
        const lines = data.replies;
        if (!Array.isArray(lines) || lines.length !== 2 || lines[0] === lines[1] ||
            lines.some(line => typeof line !== 'string' || !line.trim() || line.length > 512)) {
            pair = 0;
            replyStatus.textContent = 'No replies available.';
            return;
        }
        replyStatus.textContent = '';
        for (const text of lines) {
            const button = document.createElement('button');
            button.textContent = text;
            button.onclick = () => {
                if (pair === data.request && eligibleReplies() && !message.value) send(pair, text);
            };
            replyOptions.append(button);
        }
    }

    function resetOneShotSpeech() {
        oneShotSpeech = 'STANDARD';
        const delivery = byId('chat-speech');
        if (delivery) {
            delivery.value = 'STANDARD';
            markChip(delivery);
        }
    }

    function send(selected = 0, suggestionText = '') {
        if (savedRequest) return;
        if (!session || disconnected || controlsBusy || savingNote || pendingSend || !can('send') ||
            (selectedObject === 0 && groupUnavailable())) return;
        const rawInput = selected ? suggestionText : message.value;
        if (!rawInput.trim()) return;

        // Native Smart Wait mode (plain text -> native bridge action 'smartWait', zero slash strings).
        if (smartWaitArmed && !selected) {
            const waitText = rawInput.replace(/[\r\n]+/g, ' ').trim();
            if ([...waitText].length > SMART_WAIT_MAX) {
                byId('send-status').textContent = 'Keep the Smart Wait description under ' + SMART_WAIT_MAX + ' characters.';
                return;
            }
            message.disabled = true;
            byId('send').hidden = true;
            byId('query').hidden = false;
            byId('send-status').textContent = 'Sending...';
            clearSuggestions(true);
            pendingSend = ++request;
            syncControls();
            return command('smartWait', {text: waitText}, pendingSend);
        }

        // Native Hypnosis mode (plain instruction -> native bridge action 'hypnosis', zero slash strings).
        // CHIM 4 double-Enter safety guard: first Enter asks to confirm rewriting the NPC's profile.
        if (hypnosisArmed && !selected) {
            const line = cleanHypnosisInstruction(rawInput);
            if (line.problem) {
                hypnosisConfirmText = '';
                byId('send-status').textContent = line.problem;
                return;
            }
            if (hypnosisConfirmText !== line.text) {
                hypnosisConfirmText = line.text;
                byId('send-status').textContent = 'Press Enter again to rewrite ' + hypnosisName() + "'s profile.";
                return;
            }
            hypnosisConfirmText = '';
            message.disabled = true;
            byId('send').hidden = true;
            byId('query').hidden = false;
            byId('send-status').textContent = 'Sending...';
            clearSuggestions(true);
            pendingSend = ++request;
            syncControls();
            return command('hypnosis', {rid: directRow || 1, text: line.text}, pendingSend);
        }

        let text = rawInput;
        let speechOverride = oneShotSpeech !== 'STANDARD' ? oneShotSpeech : '';
        let modeOverride = '';
        if (!selected) {
            const shortcut = readShortcut(rawInput);
            if (shortcut) {
                if (routeShortcut(shortcut)) return;
                if (shortcut.kind === 'speech') {
                    speechOverride = shortcut.speech;
                    text = shortcut.text;
                } else if (shortcut.kind === 'direct') {
                    modeOverride = 'DIRECTOR';
                    text = shortcut.text;
                } else if (shortcut.kind === 'cheat') {
                    modeOverride = 'CHEATMODE';
                    text = shortcut.text;
                } else if (shortcut.kind === 'autoChat') {
                    modeOverride = 'AUTOCHAT';
                    text = shortcut.text;
                } else if (shortcut.kind === 'injectChat') {
                    modeOverride = 'INJECTION_CHAT';
                    text = shortcut.text;
                } else if (shortcut.kind === 'narrator') {
                    text = shortcut.text;
                }
            }
        }
        if (spectatorOn && selectedObject === 0 && !narratorChat && modeOverride !== 'CHEATMODE' &&
            currentChatMode !== 'CHEATMODE' && currentChatMode !== 'NARRATOR' && currentChatMode !== 'INJECTION_LOG') {
            byId('send-status').textContent = "Spectator is on. NPCs can't hear you.";
            return;
        }
        if (new TextEncoder().encode(text).length > 4096) {
            byId('send-status').textContent = 'Message too long. Shorten it and try again.';
            return;
        }
        message.disabled = true;
        byId('send').hidden = true;
        byId('query').hidden = false;
        byId('send-status').textContent = 'Sending...';
        clearSuggestions(!selected);
        pendingSend = ++request;
        syncControls();
        // Auto-reset one-shot Speech Mode back to Normal after this line.
        resetOneShotSpeech();
        if (selectedObject > 0) return command('objectSend', {object: selectedObject, text}, pendingSend);
        if (!sceneRows.length) {
            if (narratorChat && narratorTab.answering() && !isUntargetedSendMode()) {
                return command('narratorSend', {text}, pendingSend);
            }
            const extra = {};
            if (speechOverride) extra.speech = speechOverride;
            if (modeOverride) extra.modeOverride = modeOverride;
            return command('untargetedSend', {text, ...extra}, pendingSend);
        }
        if (selected) return command('sendSuggestion', {rid: 1, pair: selected, text: suggestionText}, pendingSend);
        const action = directRow === undefined ? 'send' : directRow ? 'sendDirect' : 'sendAuto';
        const payload = {rid: directRow || 1, text};
        if (speechOverride) payload.speech = speechOverride;
        if (modeOverride) payload.modeOverride = modeOverride;
        command(action, payload, pendingSend);
    }

    function changeNote(clear) {
        if (pendingNote || note.disabled) return;
        if (!clear && (note.readOnly || !can('standingNoteSave'))) return;
        if (clear && !can('standingNoteClear')) return;
        if (!clear && (!note.value.trim() || Array.from(note.value).length > 500)) {
            byId('note-status').textContent = 'Enter 1–500 characters.';
            return;
        }
        // Match SceneNote::clean without changing the draft or the submitted text.
        const expected = clear ? '' : note.value.replace(/[<>]/g, '').replace(/[\x00-\x1f\x7f\p{White_Space}]+/gu, ' ').replace(/^ | $/g, '');
        if (!clear && !expected) {
            byId('note-status').textContent = 'Enter a note without angle brackets.';
            return;
        }
        noteIntent = expected;
        byId('note-status').textContent = clear ? 'Clearing...' : 'Saving...';
        // Move before disabling the button, even when the bridge replies synchronously.
        if (byId('notes').contains(document.activeElement)) byId('description').focus();
        savingNote = true;
        pendingNote = ++request;
        syncControls();
        watchNote(pendingNote);
        command(clear ? 'standingNoteClear' : 'standingNoteSave',
            clear ? {rid: 1} : {rid: 1, text: note.value}, pendingNote);
    }

    // Only an explicit new opening may replace the page's current generation and load token.
    window.synthReceive = json => {
        if (typeof json !== 'string' || json.length > 1114112) return;
        let data;
        try { data = JSON.parse(json); } catch { return; }
        if (data?.version !== 1) return;
        if (data.type === 'probe' && serial(data.nonce)) return post({action: 'ready', nonce: data.nonce});
        // Echo only a live opening. Silence lets the game thread release a stranded view.
        if (data.type === 'focusProbe') {
            if (session && !disconnected && !pendingClose && data.token === session.token &&
                data.opening === session.opening && serial(data.nonce)) post(json);
            return;
        }
        if (data.page !== page) return;
        if ((disconnected || pendingClose) && data.type !== 'masterMenuSetState' && data.type !== 'close') return;
        if (data.type === 'masterMenuSetState' || data.type === 'chatSetTarget') {
            if (!serial(data.opening) || !isNewerOpening(data.opening, lastOpening) ||
                !serial(data.generation) || typeof data.token !== 'string' || !data.token ||
                !Array.isArray(data.capabilities) || data.capabilities.some(key => typeof key !== 'string')) return;
            const fromParent = session && session.generation === data.generation && session.token === data.token &&
                data.parent === session.opening;
            const intent = fromParent ? destination : '';
            const parentFollow = Boolean(fromParent && session.type === 'masterMenuSetState' && can('npcFollow'));
            const parentSpectator = Boolean(fromParent && session.spectatorOffered);
            const parentAssistant = Boolean(fromParent && session.assistantOffered);
            if (data.type === 'chatSetTarget' && !intent) return;
            reset();
            lastOpening = data.opening;
            session = data;
            retired = false;
            document.body.classList.add('open');
            if (data.type === 'masterMenuSetState') return showMenu(data);
            chatCanFollow = parentFollow;
            chatSpectatorOffered = parentSpectator;
            chatAssistantOffered = parentAssistant;
            destination = intent;
            return showChat(data, intent);
        }
        if (!session || data.opening !== session.opening || data.token !== session.token ||
            data.generation !== session.generation) return;
        if (data.type === 'close') return reset();
        if (data.type === 'interactState') return showPicker(data);
        if (data.type === 'exchangeState') {
            if (data.available === true && session.type === 'masterMenuSetState' && !destination &&
                wheelNpc?.active === true && !wheelNpc.dead && exchangeReady) {
                exchangeAvailable = true;
                syncExchangeAvailability();
            } else {
                retireExchange();
                syncExchangeAvailability();
            }
            return;
        }
        if (data.type === 'wheelSettings') return receiveWheelSwitches(data);
        if (data.type === 'spectatorState') return receiveSpectator(data);
        if (data.type === 'hudCorners') return receiveHud(data);
        if (data.type === 'infoHud') return receiveInfoHud(data);
        if (data.type === 'voiceProgress') return voiceProgress(data);
        if (data.type === 'initializeProgress') return initializeProgress(data);
        if (data.type === 'locationProgress') return locationProgress(data);
        if (data.type === 'mapTilesState') {
            mapTilesProgress(data);
            life.receiveMapTiles(data);
            return;
        }
        if (data.type === 'questStopState') return questStopState(data);
        if (data.type === 'placeState') return placeState(data);
        if (data.type === 'itemNpcState') return itemNpcState(data);
        if (data.type === 'bglPage') return life.receive(data);
        if (data.type === 'bglWrite') return life.receiveWrite(data);
        if (data.type === 'bglMap') return life.receiveMap(data);
        if (data.type === 'diaryPage') return diaries.receive(data);
        if (data.type === 'diaryAudioState') return diaries.audioState(data);
        if (data.type === 'creatorReply') return creator.receive(data);
        if (data.type === 'diaryPortrait') return diaries.portrait(data);
        if (data.type === 'menuScale') {
            if (Number.isInteger(data.percent) && data.percent >= 100 && data.percent <= 200 &&
                data.percent % 10 === 0) {
                if (data.percent !== 100) {
                    if (zoomSupported === undefined) zoomSupported = supportsMenuZoom();
                    if (!zoomSupported) return;
                }
                if (menuScale !== data.percent && savedRequest && phase !== 'submitting') endSaved();
                menuScale = data.percent;
                refitMenu();
            }
            return;
        }
        if (data.type === 'menuPortraitClear') return clearPortraits();
        if (data.type === 'menuPortrait') return showPortrait(data);
        if (chat.hidden) return;
        switch (data.type) {
        case 'chatObjectState':
            return showObjectChoices(data);
        case 'chatSetControls':
            return showControls(data);
        case 'narratorState':
            return can('narrator') && narratorTab.state(data);
        case 'narratorLibrary':
            return can('narrator') && narratorTab.library(data);
        case 'chatMembership':
            if (!groupTools || !can('manualGroup') || !sceneRows.length || !Array.isArray(data.members) ||
                data.members.some(id => !Number.isInteger(id) || !sceneRows[id - 1])) return;
            const total = data.memberCount ?? data.members.length;
            if (!Number.isInteger(total) || total < data.members.length || total > 6 ||
                new Set(data.members).size !== data.members.length) return;
            if (pendingGroup ? data.request !== pendingGroup : directRow !== undefined) return;
            if (typeof data.accepted !== 'boolean') return;
            pendingGroup = 0;
            memberCount = total;
            groupRows = data.members;
            if (data.accepted && Number.isInteger(data.listener) && (data.listener === 0 || sceneRows[data.listener - 1])) {
                directRow = data.listener;
            } else if (directRow === undefined) directRow = data.automatic ? 0 : 1;
            byId('group-hint').textContent = data.accepted ? 'Talk selects one NPC for text and voice until Auto.' : 'That choice is unavailable.';
            return drawMembership();
        case 'chatSetGroup':
            return showGroup(data.targets);
        case 'chatSetProfile':
            if (chatBglPending && data.request === chatBglPending.request) return handleChatBglProfile(data);
            return showProfile(data);
        case 'chatSetBgl': {
            const bglBtn = byId('chat-bgl');
            if (!bglBtn) return;
            if (data.state === 'none') {
                bglBtn.hidden = true;
                return;
            }
            chatBglOn = data.enrolled === true;
            bglBtn.hidden = false;
            bglBtn.disabled = data.state === 'busy' || data.state === 'unregistered' || data.state === 'unsupported';
            bglBtn.textContent = data.state === 'busy'
                ? (chatBglOn ? 'Leaving...' : 'Joining...')
                : (chatBglOn ? 'Leave Background Life' : 'Join Background Life');
            if (typeof data.message === 'string' && data.message) byId('send-status').textContent = data.message;
            return;
        }
        case 'savedState':
            return showSaved(data);
        case 'chatLineDeleted':
            return showLineDeleted(data);
        case 'chatSuggestions':
            return showSuggestions(data);
        case 'chatSetRecent':
            clearSuggestions();
            syncSuggestions();
            return showRecent(data);
        case 'chatAddLine': {
            if (data.context !== session.token || typeof data.text !== 'string') return;
            byId('context-status').textContent = '';
            clearSuggestions();
            syncSuggestions();
            const isVanilla = data.vanilla === true;
            const speakerLabel = (isVanilla ? '[Vanilla] ' : '') + data.speaker;
            const line = chatLine(speakerLabel, data.text, data.kind, isVanilla,
                data.portrait || (data.kind === 'player' ? chatPlayerPortrait : ''));
            if (!isVanilla && can('lineDelete') && data.kind !== 'system') {
                line.dataset.speaker = data.speaker;
                line.dataset.text = data.text;
                line.append(lineDeleteButton(line));
            }
            updateCaptions([], line);
            break;
        }
        case 'chatSendResult':
            if (!pendingSend || data.request !== pendingSend) return;
            if (data.outcome !== 'accepted' && data.outcome !== 'refused' && data.outcome !== 'not_received') {
                byId('send-status').textContent = 'Delivery uncertain. Check delivery before sending again.';
                return;
            }
            if (data.outcome === 'accepted') message.value = '';
            byId('send-status').textContent = data.outcome === 'accepted' ? '' : 'Message not accepted.';
            pendingSend = 0;
            byId('send').hidden = false;
            syncControls();
            byId('query').hidden = true;
            if (discard?.open) refreshDiscard();
            else if (dialog.hidden) message.focus();
            break;
        case 'chatSetStandingNote': {
            if (!pendingNote || data.request !== pendingNote) return;
            clearTimeout(noteTimer);
            savingNote = false;
            pendingNote = 0;
            if (data.status !== 'ready' || !(data.text === null || typeof data.text === 'string')) {
                return lockNote();
            }
            const saved = data.text || '';
            note.dataset.saved = saved;
            byId('description').classList.toggle('has-note', !!saved);
            const status = byId('note-status');
            if (noteIntent === null || saved === noteIntent) {
                note.value = saved;
                status.textContent = noteIntent === null ? '' : saved ? 'Saved' : 'Cleared';
            } else {
                status.textContent = noteIntent === '' ? 'Clear unconfirmed. Press Clear to retry.' :
                    'Save unconfirmed. Draft kept. Press Save to retry.';
            }
            noteIntent = null;
            syncControls();
            refreshDiscard();
            break;
        }
        }
    };

    document.querySelectorAll('[data-close]').forEach(button => { button.onclick = () => requestClose(); });

    // Narrator tab. The list shows the narrators this save uses; Talk sends typed chat and
    // voice to one privately and the row then reads Talking. Edit Narrators edits the private narrator library through the
    // server's Narrators page code. The host fills the revision a save must still match, so a change made elsewhere comes
    // back as a conflict and the player chooses Keep My Edits or Discard My Edits.
    const narratorTab = (() => {
        const tab = byId('narrator-tab'), button = byId('show-narrator'), list = byId('narrator-list');
        const panel = byId('narrator-panel'), pick = byId('narrator-definition'), profile = byId('narrator-profile');
        const status = byId('narrator-status'), review = byId('narrator-review');
        const fields = Array.from(panel.querySelectorAll('[data-narrator-field]'));
        const limits = {name: 64, personality: 4000, background: 4000, style: 2000, voice: 128};
        let state = null, rows = [], shown = '', revision = 0, pending = 0, pendingAct = '', timer, loaded = false;
        let pressTimer, keepFocus = null, wasTalking = null, goal = null, goalLocks = false, goalMissed = '', unconfirmedNew = false;
        // The host waits up to 18 s for the server; the page waits a little longer.
        const libraryTimeout = 22000;

        const controls = () => [...fields, profile, pick, byId('narrator-new'), byId('narrator-save'), byId('narrator-discard'),
            byId('narrator-select'), byId('narrator-update-profile'), byId('narrator-retire')];
        const dirty = () => loaded && (fields.some(field => field.value !== field.dataset.saved) || profile.value !== profile.dataset.saved);
        const say = text => { status.textContent = text; };
        const name = id => state?.roster.find(row => row.id === id)?.name || rows.find(row => row.id === id)?.name || '';

        function hideReview() {
            byId('narrator-review-keep').hidden = false;
            review.hidden = true;
            review.dataset.mode = '';
        }

        // One inline question at a time: an unsaved-edit review, a conflict review or a retire confirmation.
        function ask(mode, text, keep, drop) {
            review.dataset.mode = mode;
            byId('narrator-review-text').textContent = text;
            byId('narrator-review-keep').textContent = keep;
            byId('narrator-review-drop').textContent = drop;
            review.hidden = false;
            byId('narrator-review-keep').focus();
        }

        function sync() {
            const busy = !!pending;
            for (const node of controls()) node.disabled = busy || !loaded;
            byId('narrator-new').disabled = busy || !loaded || rows.length >= (Number(panel.dataset.max) || 16);
            const entry = state?.roster.find(row => row.id === shown);
            // Make Active applies the library's newest version to this save, so it stays offered while the save is behind.
            const reviewing = review.dataset.mode === 'conflict';
            // The library's newest revision: the state's, or this panel's read when that is newer.
            const latest = Math.max(entry?.latest || 0, shown && entry ? revision : 0);
            // A Make Active, Retire or save-and-apply still waiting for the narrator keeps both locked.
            byId('narrator-select').disabled = busy || !loaded || !shown || dirty() || reviewing || goalLocks ||
                (state?.selected === shown && !!entry && entry.revision >= latest);
            const updateBtn = byId('narrator-update-profile');
            if (updateBtn) {
                const isSelected = !!entry && shown === state?.selected;
                updateBtn.hidden = !isSelected;
                updateBtn.disabled = busy || !isSelected || dirty() || reviewing || goalLocks;
            }
            const dynamicBox = byId('narrator-dynamic-values');
            if (dynamicBox) {
                dynamicBox.replaceChildren();
                const dyn = !!entry && shown === state?.selected && state?.dynamicProfile && typeof state.dynamicProfile === 'object'
                    ? state.dynamicProfile : null;
                const keys = dyn ? ['personality', 'style', 'goals'].filter(k => typeof dyn[k] === 'string' && dyn[k].trim()) : [];
                dynamicBox.hidden = keys.length === 0;
                if (keys.length > 0) {
                    const intro = document.createElement('p');
                    intro.textContent = 'Last dynamic update in this save. Only enabled fields are used.';
                    dynamicBox.append(intro);
                    for (const key of keys) {
                        const line = document.createElement('div');
                        line.textContent = key.charAt(0).toUpperCase() + key.slice(1) + ': ' + dyn[key];
                        dynamicBox.append(line);
                    }
                }
            }
            byId('narrator-retire').hidden = !state?.retire || !entry;
            byId('narrator-retire').disabled = busy || !entry || goalLocks;
            byId('narrator-discard').disabled = busy || !dirty();
            byId('narrator-save').disabled = busy || !loaded || !dirty() || reviewing;
            byId('narrator-comment').disabled = busy || !state?.selected || !can('send');
        }

        // Fill the form from one narrator's text (null: an empty New Narrator form). Edits are kept only when asked.
        function fill(text, keepEdits = false) {
            shown = text?.id || '';
            revision = text?.revision || 0;
            for (const field of fields) {
                const value = typeof text?.[field.dataset.narratorField] === 'string' ? text[field.dataset.narratorField] : '';
                const edited = keepEdits && field.value !== field.dataset.saved;
                field.dataset.saved = value;
                if (!edited) field.value = value;
            }
            const chosen = text?.profile ? String(text.profile) : '';
            if (chosen && !Array.from(profile.options).some(option => option.value === chosen)) profile.add(new Option('Profile ' + chosen, chosen));
            const editedProfile = keepEdits && profile.value !== profile.dataset.saved;
            profile.dataset.saved = chosen;
            if (!editedProfile) profile.value = chosen;
            pick.value = shown;
            panel.dataset.revision = String(revision);
            drawHistory();
            sync();
        }

        function drawPick() {
            pick.replaceChildren(new Option('New Narrator', ''), ...rows.map(row => new Option(row.name, row.id)));
            pick.value = shown;
        }

        function drawProfiles(choices) {
            const keep = profile.value;
            profile.replaceChildren(new Option('Server Default', ''), ...choices.map(item =>
                new Option(item.label.trim() || 'Profile ' + item.id, String(item.id))));
            profile.value = keep;
        }

        // The selected narrator's recent transcript, or the addressed one's while talking to it.
        function drawHistory() {
            const box = byId('narrator-history');
            box.replaceChildren();
            for (const line of state?.history || []) {
                const row = document.createElement('p');
                const speaker = document.createElement('strong');
                speaker.textContent = (line.speaker || 'You') + ': ';
                row.append(speaker, line.text);
                box.append(row);
            }
            byId('narrator-history-label').hidden = box.hidden = !box.childElementCount;
        }

        function drawList() {
            list.replaceChildren();
            const talkingTo = state?.talking && !state.chorus && !state.object ? state.addressed || state.selected : '';
            // The whole chorus comes first once the save has a second narrator.
            const chorus = can('narratorChorus') && !!state?.selected && state.roster.length >= 2;
            const rows = chorus ? [{id: 'chorus', name: 'Everyone in the chorus'}, ...state.roster] : state?.roster || [];
            for (const entry of rows) {
                const everyone = entry.id === 'chorus';
                const talking = everyone ? !!state.talking && !!state.chorus : talkingTo === entry.id;
                const row = document.createElement('li');
                row.className = 'scene-row narrator-row';
                row.dataset.id = entry.id;
                row.classList.toggle('is-talking', talking);
                const label = document.createElement('span');
                label.className = 'scene-name';
                label.textContent = entry.name;
                label.title = entry.name + (entry.id === state.selected ? ' · Active' : '');
                const talk = document.createElement('button');
                talk.className = 'scene-direct';
                talk.textContent = talking ? '✓ Talking' : 'Talk';
                talk.setAttribute('aria-pressed', String(talking));
                talk.title = talking ? (narratorChat ? 'Stop talking to ' + entry.name : 'Talk to the NPCs again') :
                    everyone ? 'Talk to every narrator in the chorus. Start a line with a name to choose who answers.' : 'Talk to ' + entry.name;
                // Talking to a narrator that is not the active one needs a newer server.
                talk.disabled = !state.available || (!talking && !everyone && entry.id !== state.selected && !can('narratorAddress'));
                if (talk.disabled && state.available) talk.title = 'Make ' + entry.name + ' active to talk to it.';
                talk.onclick = () => press(talking ? 'narratorNpcs' : everyone ? 'narratorChorus' : 'narratorTalk',
                    talking || everyone ? {} : {narrator: entry.id}, talk);
                row.append(label, talk);
                list.append(row);
            }
            const note = byId('narrator-note');
            note.textContent = !state?.available ? 'The narrator is unavailable on this server.' :
                !state.loaded ? 'Reading narrators...' :
                !state.roster.length ? 'No narrator in this save yet. Create one under Edit Narrators, then Make Active.' :
                state.chorus && !chorus ? 'Talking to the narrator chorus.' : state.object ? 'Talking to an object.' : '';
            note.hidden = !note.textContent;
        }

        // The editor's header line says who answers, or what is missing.
        function drawSlot() {
            const selected = name(state?.selected);
            const answering = state?.talking ? (state.chorus ? 'Talking to the chorus' : state.object ? 'Talking to an object' :
                state.addressed && state.addressed !== state.selected ? 'Talking to ' + name(state.addressed) : 'Answering now') : '';
            byId('narrator-slot').textContent = !state?.loaded ? 'Reading narrators...' :
                !selected ? 'No narrator active' + (answering ? '. ' + answering : '') : 'Active: ' + selected + (answering ? '. ' + answering : '');
        }

        // A routing press (Talk, Talk to NPCs, Make Active, Retire, Comment) is answered by the next state. until says what
        // the state must show; locks keeps Make Active and Retire off meanwhile; missed replaces the status if it never does.
        // False when nothing was sent.
        function press(action, fields = {}, focus = null, until = null, {locks = false, missed = 'No answer from the narrator. Try again.'} = {}) {
            if (!session || disconnected || pendingClose) return false;
            clearTimeout(pressTimer);
            // A newer press replaces a waiting one, and its status with it.
            if (goal) say('');
            if (focus && document.activeElement === focus) keepFocus = focus.closest('li')?.dataset.id || action;
            list.querySelectorAll('button').forEach(node => { node.disabled = true; });
            goal = until;
            goalLocks = !!until && locks;
            goalMissed = missed;
            sync();
            pressTimer = setTimeout(() => {
                if (goal) say(goalMissed);
                goal = null;
                goalLocks = false;
                if (state) receiveState(state, true);
            }, 8000);
            command(action, fields);
            return true;
        }

        function read(id) {
            if (pending || !session) return;
            if (panel.contains(document.activeElement)) byId('narrator-close').focus();
            hideReview();
            pending = ++request;
            pendingAct = 'library';
            say('Reading narrators...');
            sync();
            watch();
            command('narratorLibrary', {narrator: id}, pending);
        }

        function watch() {
            clearTimeout(timer);
            const asked = pending;
            timer = setTimeout(() => {
                if (asked !== pending) return;
                receiveLibrary({request: asked, act: pendingAct, outcome: pendingAct === 'save' ? 'unknown' : 'failed',
                    message: '', narrators: [], profiles: [], shown: null, max: 0});
            }, libraryTimeout);
        }

        function save() {
            if (pending || !loaded || !dirty()) return;
            const values = {};
            for (const field of fields) {
                const key = field.dataset.narratorField;
                values[key] = field.value.replace(/\r\n?/g, '\n');
                if (Array.from(values[key]).length > limits[key]) {
                    say(field.previousElementSibling.textContent + ' is too long.');
                    return field.focus();
                }
            }
            if (!values.name.trim()) {
                say('A narrator needs a name.');
                return byId('narrator-name').focus();
            }
            const body = {narrator: shown, ...values, profile: Number(profile.value) || 0};
            // The game takes at most 32 KiB per command, with room for the envelope.
            if (new TextEncoder().encode(JSON.stringify(body)).length + 512 > 32768) {
                say('Too long to save here. Shorten the text or use the server\'s Narrators page.');
                return;
            }
            hideReview();
            pending = ++request;
            pendingAct = 'save';
            say('Saving...');
            if (panel.contains(document.activeElement)) byId('narrator-close').focus();
            sync();
            watch();
            command('narratorSave', body, pending);
        }

        function receiveState(data, settle = false) {
            if (!data || typeof data.available !== 'boolean' || !Array.isArray(data.roster) || !Array.isArray(data.history) ||
                data.roster.some(row => typeof row?.id !== 'string' || typeof row.name !== 'string' ||
                    !Number.isSafeInteger(row.revision) || !Number.isSafeInteger(row.latest))) return;
            state = data;
            button.hidden = !state.available;
            // Three tabs share the drawer's width once the Narrator tab shows.
            button.parentElement.classList.toggle('with-narrator', !button.hidden);
            drawList();
            drawSlot();
            drawHistory();
            sync();
            // A press's status stays until the state shows what it asked for.
            if (goal && goal(state)) {
                goal = null;
                goalLocks = false;
                say('');
                sync();
            }
            if (!goal) clearTimeout(pressTimer);
            // A list press disabled its button; give focus back to the same row once it is drawn again.
            if (keepFocus && !settle) (list.querySelector(`[data-id="${keepFocus}"] .scene-direct:not(:disabled)`) ||
                list.querySelector('.scene-direct:not(:disabled)'))?.focus();
            keepFocus = null;
            // If narrator is unavailable on this server while Narrator tab was restored, return to NPCs.
            if (!state.available && !tab.hidden) showDescription(false);
            // A switch to or from a narrator brings its tab along, but never away from the Scene Note or
            // from unsaved narrator edits.
            if (wasTalking !== null && wasTalking !== state.talking && !chat.hidden && byId('notes').hidden && !dirty()) {
                const inside = tab.contains(document.activeElement);
                if (state.talking) showNarratorTab();
                else if (!narratorChat) {
                    showDescription(false);
                    if (inside) byId('show-npcs').focus();
                }
            }
            wasTalking = state.talking;
            syncNarratorChat();
        }

        function receiveLibrary(data) {
            if (!pending || data.request !== pending) return;
            clearTimeout(timer);
            pending = 0;
            const outcome = data.outcome;
            const answered = ['read', 'saved', 'created', 'conflict', 'refused'].includes(outcome) && Array.isArray(data.narrators) &&
                Array.isArray(data.profiles) && data.max > 0;
            if (answered) {
                rows = data.narrators.filter(row => typeof row?.id === 'string' && typeof row.name === 'string');
                panel.dataset.max = String(data.max || 16);
                drawProfiles(data.profiles.filter(item => Number.isSafeInteger(item?.id) && typeof item.label === 'string'));
                loaded = true;
                drawPick();
            }
            if (outcome === 'read' && unconfirmedNew) {
                // A new narrator whose save went unanswered: keep the draft and let the list show whether it landed.
                unconfirmedNew = false;
                const name = byId('narrator-name').value.trim();
                say(rows.some(row => row.name === name) ? name + ' is in the Narrator list, so it was saved. Choose it there.' :
                    'Save unconfirmed. Your new narrator is kept; save it again.');
            } else if (outcome === 'read') {
                // A read after an unconfirmed save keeps the draft; it is clean again if the save had landed.
                const keep = review.dataset.mode === '' && dirty() && (data.shown?.id || '') === shown;
                fill(data.shown, keep);
                say(keep && dirty() ? 'Save unconfirmed. Your edits are kept; check them and save again.' : '');
            } else if (outcome === 'saved' || outcome === 'created') {
                fill(data.shown);
                const id = shown, saved = revision;
                const entry = state?.roster.find(row => row.id === id);
                // Saving the active narrator puts the new version into this save at once.
                const behind = 'Saved. Make Active to use the new version in this save.';
                if (outcome === 'saved' && id && state?.selected === id &&
                    press('narratorSelect', {narrator: id}, null, next => next.selected === id &&
                        (next.roster.find(row => row.id === id)?.revision || 0) >= saved,
                        {locks: true, missed: 'Saved, but not applied to this save. Make Active to apply it.'})) {
                    say('Saved. Applying it to this save...');
                } else if (outcome === 'saved' && id && state?.selected === id) {
                    say(behind);
                } else {
                    say(outcome === 'created' ? 'Created. Make Active to use it in this save.' :
                        entry ? behind : 'Saved.');
                }
            } else if (outcome === 'conflict') {
                review.dataset.server = JSON.stringify(data.shown || null);
                ask('conflict', data.shown ? 'This narrator changed on the server since you opened it. Keep your edits to save over it, or discard them.' :
                    'This narrator was retired on the server. Discard your edits to continue.',
                    'Keep My Edits', 'Discard My Edits');
                // Nothing is left to save over once the server retired it.
                byId('narrator-review-keep').hidden = !data.shown;
                if (!data.shown) byId('narrator-review-drop').focus();
                say('Not saved.');
            } else if (outcome === 'refused') {
                say(typeof data.message === 'string' && data.message ? data.message : 'The server refused the change.');
            } else if (outcome === 'unknown') {
                // The save may have landed: read again before another save, keeping the draft.
                say('Save unconfirmed. Reading again...');
                unconfirmedNew = !shown;
                sync();
                return read(shown);
            } else if (outcome === 'not_sent') {
                say('Not sent. Try again.');
            } else {
                // A library already read stays usable; only the first read leaves the form locked.
                say('Could not read narrators. Close Edit Narrators and open it again.');
            }
            sync();
        }

        function setPanel(open) {
            panel.hidden = !open;
            byId('narrator-edit').setAttribute('aria-expanded', String(open));
            hideReview();
            if (open) {
                read(shown || state?.selected || '');
                byId('narrator-close').focus();
            } else byId('narrator-edit').focus();
        }

        function closePanel() {
            if (dirty()) return ask('close', 'Unsaved narrator edits will be lost.', 'Keep Editing', 'Discard Edits');
            setPanel(false);
        }

        byId('narrator-edit').onclick = () => panel.hidden ? setPanel(true) : closePanel();
        byId('narrator-close').onclick = closePanel;
        byId('narrator-comment').onclick = () => {
            say('Asking ' + name(state?.selected) + ' to comment...');
            press('narratorComment', {}, null, next => next.busy);
        };
        byId('narrator-form').onsubmit = event => {
            event.preventDefault();
            save();
        };
        byId('narrator-form').oninput = () => {
            if (review.dataset.mode === 'close' || review.dataset.mode === 'switch') hideReview();
            if (status.textContent && !pending) say(dirty() ? 'Unsaved edits.' : '');
            sync();
        };
        profile.onchange = () => {
            say(dirty() ? 'Unsaved edits.' : '');
            sync();
        };
        // Switching narrators or starting a new one would drop unsaved edits, so ask first.
        pick.onchange = () => {
            const wanted = pick.value;
            pick.value = shown;
            if (!dirty()) return wanted ? read(wanted) : byId('narrator-new').click();
            review.dataset.target = wanted;
            ask('switch', 'Unsaved narrator edits will be lost.', 'Keep Editing', 'Discard Edits');
        };
        byId('narrator-new').onclick = () => {
            if (rows.length >= (Number(panel.dataset.max) || 16)) return say('The library is full. Retire a narrator on the server first.');
            if (!dirty()) {
                fill(null);
                say('New narrator. Enter a name and save.');
                return byId('narrator-name').focus();
            }
            review.dataset.target = '';
            ask('switch', 'Unsaved narrator edits will be lost.', 'Keep Editing', 'Discard Edits');
        };
        byId('narrator-discard').onclick = () => {
            fill({id: shown, revision, ...Object.fromEntries(fields.map(field => [field.dataset.narratorField, field.dataset.saved])),
                profile: Number(profile.dataset.saved) || 0});
            say('');
        };
        byId('narrator-select').onclick = () => {
            if (!shown || dirty()) return;
            const id = shown;
            say('Making ' + name(id) + ' active...');
            if (document.activeElement === byId('narrator-select')) byId('narrator-close').focus();
            press('narratorSelect', {narrator: id}, null, next => next.selected === id &&
                (next.roster.find(row => row.id === id)?.revision || 0) >= revision, {locks: true});
        };
        if (byId('narrator-update-profile')) {
            byId('narrator-update-profile').onclick = () => {
                if (!shown || shown !== state?.selected || dirty()) return;
                const prevProfile = JSON.stringify(state?.dynamicProfile || null);
                let sawBusy = false;
                say('Updating dynamic profile for ' + name(shown) + '...');
                press('narratorUpdateProfile', {}, null, next => {
                    if (next.busy) sawBusy = true;
                    return !next.busy && (sawBusy || JSON.stringify(next.dynamicProfile || null) !== prevProfile);
                });
            };
        }
        byId('narrator-retire').onclick = () => ask('retire', 'Retire ' + name(shown) + ' from this save? The server keeps it, ' +
            'and an older save still has it.', 'Keep Narrator', 'Retire Narrator');
        byId('narrator-review-keep').onclick = () => {
            const mode = review.dataset.mode;
            if (mode === 'conflict') {
                // Rebase on the server's version: the next save names its revision and writes the draft over it.
                const server = JSON.parse(review.dataset.server || 'null');
                hideReview();
                if (server) fill(server, true);
                say(server ? 'Edits kept. Save to write them over the server\'s version.' : 'The narrator was removed on the server.');
            } else hideReview();
            byId('narrator-save').disabled ? byId('narrator-close').focus() : byId('narrator-save').focus();
        };
        byId('narrator-review-drop').onclick = () => {
            const mode = review.dataset.mode;
            const target = review.dataset.target || '';
            const server = mode === 'conflict' ? JSON.parse(review.dataset.server || 'null') : null;
            hideReview();
            if (mode === 'retire') {
                const id = shown;
                say('Retiring ' + name(id) + '...');
                byId('narrator-close').focus();
                return press('narratorRetire', {narrator: id}, null, next => !next.roster.some(row => row.id === id), {locks: true});
            }
            for (const field of fields) field.value = field.dataset.saved;
            profile.value = profile.dataset.saved;
            if (mode === 'close') return setPanel(false);
            if (mode === 'conflict') return server ? (fill(server), say('Showing the server\'s version.')) : read('');
            say('');
            if (target) read(target);
            else fill(null);
        };

        return {
            dirty,
            // Who a line goes to while a narrator is Talking, else ''.
            answering: () => !state?.talking ? '' : state.chorus ? 'Narrator Chorus' : state.object ? 'Object' :
                name(state.addressed || state.selected) || 'Narrator',
            // False once the host says the narrator is unavailable; null until it says.
            available: () => state ? state.available : null,
            // True once the host says this save has no narrator yet.
            empty: () => !!state?.loaded && !state.roster.length,
            state: receiveState,
            library: data => receiveLibrary(data),
            // Show the tab; the list and Talking rows stay as the host last said.
            show(open) {
                tab.hidden = !open;
                button.setAttribute('aria-pressed', String(open));
                if (open) drawList();
            },
            clear() {
                clearTimeout(timer);
                clearTimeout(pressTimer);
                goal = null;
                goalLocks = false;
                unconfirmedNew = false;
                pendingAct = '';
                review.dataset.server = review.dataset.target = '';
                button.parentElement.classList.remove('with-narrator');
                state = null;
                rows = [];
                shown = '';
                revision = pending = 0;
                loaded = false;
                keepFocus = wasTalking = null;
                for (const field of fields) field.value = field.dataset.saved = '';
                profile.replaceChildren(new Option('Server Default', ''));
                profile.dataset.saved = '';
                pick.replaceChildren();
                list.replaceChildren();
                byId('narrator-history').replaceChildren();
                say('');
                hideReview();
                panel.hidden = tab.hidden = button.hidden = true;
                byId('narrator-edit').setAttribute('aria-expanded', 'false');
                button.setAttribute('aria-pressed', 'false');
            },
        };
    })();

    // The Narrator tab replaces the NPC list and the Scene Note in the Scene drawer.
    function showNarratorTab() {
        byId('chat-target-list').hidden = byId('notes').hidden = true;
        const objectList = byId('chat-object-list');
        if (objectList) objectList.hidden = true;
        if (groupTools) groupTools.hidden = true;
        byId('description').setAttribute('aria-expanded', 'false');
        byId('show-npcs').setAttribute('aria-pressed', 'false');
        narratorTab.show(true);
        drawer.querySelector('.scene-body').scrollTop = 0;
    }
    // Switch the Scene drawer between the NPC list and the Scene Note, starting each at the top.
    function showDescription(open) {
        narratorTab.show(false);
        const available = can('standingNoteRead') || !!note.value || !!note.dataset.saved;
        byId('description').hidden = !available;
        const fallback = byId('description-unavailable');
        if (fallback) fallback.hidden = available || nobodyChat || narratorChat;
        const expanded = open && available;
        byId('chat-target-list').hidden = expanded;
        const objectList = byId('chat-object-list');
        if (objectList) objectList.hidden = expanded || !objectChoices.length;
        if (groupTools) groupTools.hidden = expanded || !can('manualGroup');
        byId('notes').hidden = !expanded;
        byId('description').setAttribute('aria-expanded', String(expanded));
        byId('show-npcs').setAttribute('aria-pressed', String(!expanded));
        if (expanded) byId('notes').scrollIntoView({block: 'nearest'});
        else drawer.querySelector('.scene-body').scrollTop = 0;
    }

    byId('context-toggle').onclick = () => showContext(byId('lines').classList.contains('collapsed'));
    const chatMenuBtn = byId('chat-menu');
    if (chatMenuBtn) {
        chatMenuBtn.onclick = () => {
            if (disconnected || pendingClose || pendingSend || savingNote) return;
            if (nobodyChat) {
                nobodyChat = false;
                chat.hidden = true;
                master.hidden = false;
                (byId('shortcuts').firstElementChild ||
                    master.querySelector('.menu-header-actions button:not([data-close])') ||
                    master.querySelector('[data-close]'))?.focus();
                return;
            }
            command('masterMenu');
        };
    }
    const visionWrap = byId('chat-vision-wrap');
    const visionToggle = byId('chat-vision-toggle');
    const visionMenu = byId('chat-vision-menu');
    function setVisionMenuOpen(open, returnFocus = false) {
        if (!visionMenu || !visionToggle) return;
        const show = Boolean(open) && !visionToggle.disabled && !visionWrap?.hidden;
        visionMenu.hidden = !show;
        visionToggle.setAttribute('aria-expanded', String(show));
        if (show) {
            window.synthDropdown?.close(false);
            cancelMood();
            visionMenu.querySelector('.chat-vision-item:not(:disabled)')?.focus();
        } else if (returnFocus && !visionToggle.disabled && !visionWrap?.hidden) {
            visionToggle.focus();
        }
    }
    if (visionToggle && visionMenu) {
        visionToggle.onclick = event => {
            event.stopPropagation();
            setVisionMenuOpen(visionMenu.hidden, false);
        };
        visionToggle.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (visionMenu.hidden) setVisionMenuOpen(true, false);
            }
        });
        visionMenu.querySelectorAll('[data-vision-kind]').forEach(button => {
            button.onclick = () => {
                if (button.disabled || pendingSend || !dialog.hidden) return;
                const kind = button.dataset.visionKind;
                const label = button.querySelector('strong')?.textContent || button.textContent.trim();
                setVisionMenuOpen(false, false);
                requestClose(() => command('chatAdvanced', {kind}), label);
            };
        });
        visionMenu.addEventListener('keydown', event => {
            if (visionMenu.hidden) return;
            const items = Array.from(visionMenu.querySelectorAll('.chat-vision-item:not(:disabled)'));
            if (!items.length) return;
            const at = items.indexOf(document.activeElement);
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Home' || event.key === 'End') {
                event.preventDefault();
                const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1
                    : (at + items.length + (event.key === 'ArrowDown' ? 1 : -1)) % items.length;
                items[next].focus();
            } else if (event.key === 'Tab') {
                setVisionMenuOpen(false, false);
            }
        });
        document.addEventListener('click', event => {
            if (!visionMenu.hidden && visionWrap && !visionWrap.contains(event.target)) {
                setVisionMenuOpen(false, false);
            }
        });
    }

    byId('hide-scene').onclick = () => {
        showScene(false, true);
        byId('chat-scene-toggle').focus();
    };
    byId('show-npcs').onclick = () => {
        writePref('synth_chat_scene_tab', 'npcs');
        showDescription(false);
    };
    byId('show-narrator').onclick = () => {
        writePref('synth_chat_scene_tab', 'narrator');
        showNarratorTab();
    };
    byId('description').onclick = () => {
        writePref('synth_chat_scene_tab', 'description');
        showDescription(true);
    };
    byId('chat-scene-toggle').onclick = () => showScene(drawer.hidden, true);
    discardRoleplay.onclick = () => writing ? requestClose() : closeProfile();
    roleplaySection.oninput = () => {
        discardRoleplay.hidden = true;
        byId('profile-problem').textContent = roleplayDirty() ? 'Unsaved roleplay edits.' : '';
    };
    dialog.addEventListener('click', event => {
        if (event.target === dialog) byId('profile-close').click();
    });
    byId('profile-close').onclick = () => {
        if (!roleplayDirty()) return writing ? requestClose() : closeProfile();
        discardRoleplay.textContent = writing ? 'Discard Draft And Close Chat' : 'Discard Draft And Go Back';
        discardRoleplay.hidden = false;
        byId('profile-problem').textContent = writing ?
            'The save may still finish.' : 'Keep editing or discard your unsaved roleplay edits.';
        byId('profile-close').focus();
    };
    byId('profile-refresh').onclick = () => readProfile();
    note.oninput = () => { byId('note-status').textContent = ''; };
    note.addEventListener('keydown', event => {
        if ((event.key === 'Enter' || event.keyCode === 13) && event.ctrlKey &&
            !event.altKey && !event.shiftKey && !event.metaKey && !event.isComposing) {
            event.preventDefault();
            if (!event.repeat && !note.readOnly && can('standingNoteSave')) changeNote(false);
        }
    });
    byId('save').onclick = () => changeNote(false);
    byId('clear').onclick = () => changeNote(true);
    byId('send').onclick = () => send();
    byId('chat-advanced-toggle').onclick = () => showAdvanced(advanced.hidden, true);
    byId('hide-advanced').onclick = () => {
        showAdvanced(false, true);
        byId('chat-advanced-toggle').focus();
    };
    // Advanced -> Actions: Join/Leave Background Life toggle for the active chat NPC (CHIM 4 parity).
    function handleChatBglProfile(reply) {
        const job = chatBglPending;
        const bglBtn = byId('chat-bgl');
        if (!job) return;
        clearTimeout(job.timer);
        if (reply.state !== 'ready' || reply.problem || !reply.data || typeof reply.data.bgl?.on !== 'boolean') {
            chatBglPending = null;
            if (bglBtn) {
                bglBtn.disabled = false;
                bglBtn.textContent = chatBglOn === true ? 'Leave Background Life' : 'Join Background Life';
            }
            byId('send-status').textContent = reply.problem || 'Background Life toggle unavailable for this NPC.';
            return;
        }
        if (job.step === 'read') {
            if (!can('bgl') || reply.data.locked) {
                chatBglPending = null;
                chatBglOn = reply.data.bgl.on;
                if (bglBtn) {
                    bglBtn.disabled = false;
                    bglBtn.textContent = chatBglOn ? 'Leave Background Life' : 'Join Background Life';
                }
                byId('send-status').textContent = 'Background Life is read-only for this NPC.';
                return;
            }
            const nextOn = !reply.data.bgl.on;
            const req = ++request;
            chatBglPending = {
                step: 'write',
                request: req,
                rid: job.rid,
                timer: setTimeout(() => {
                    if (chatBglPending?.request !== req) return;
                    chatBglPending = null;
                    if (bglBtn) {
                        bglBtn.disabled = false;
                        bglBtn.textContent = chatBglOn === true ? 'Leave Background Life' : 'Join Background Life';
                    }
                    byId('send-status').textContent = 'Background Life change unconfirmed.';
                }, panelTimeout)
            };
            if (bglBtn) bglBtn.textContent = nextOn ? 'Joining...' : 'Leaving...';
            command('profileSetting', {rid: job.rid, revision: reply.data.revision, setting: 'bgl', enabled: nextOn}, req);
            return;
        }
        chatBglPending = null;
        chatBglOn = reply.data.bgl.on;
        if (bglBtn) {
            bglBtn.disabled = false;
            bglBtn.textContent = chatBglOn ? 'Leave Background Life' : 'Join Background Life';
        }
        byId('send-status').textContent = chatBglOn ? 'Added to Background Life.' : 'Removed from Background Life.';
    }
    const chatBglBtn = byId('chat-bgl');
    if (chatBglBtn) {
        chatBglBtn.onclick = () => {
            if (chatBglBtn.disabled || chatBglPending || pendingSend || !dialog.hidden || disconnected) return;
            const rid = directRow || 1;
            const req = ++request;
            chatBglBtn.disabled = true;
            chatBglBtn.textContent = chatBglOn === true ? 'Leaving...' : 'Joining...';
            chatBglPending = {
                step: 'read',
                request: req,
                rid,
                timer: setTimeout(() => {
                    if (chatBglPending?.request !== req) return;
                    chatBglPending = null;
                    chatBglBtn.disabled = false;
                    chatBglBtn.textContent = chatBglOn === true ? 'Leave Background Life' : 'Join Background Life';
                    byId('send-status').textContent = 'Background Life toggle timed out.';
                }, panelTimeout)
            };
            command('profileRefresh', {rid}, req);
        };
    }
    advanced.querySelectorAll('[data-advanced]').forEach(button => {
        button.onclick = () => {
            if (button.disabled) return;
            if (!pendingSend && dialog.hidden) {
                if (button.dataset.advanced === 'followPlayer') {
                    requestClose(() => command('chatFollow', {rid: directRow || 1}), button.textContent);
                    return;
                }
                requestClose(() => command('chatAdvanced', {kind: button.dataset.advanced}), button.textContent);
            }
        };
    });
    // Placement moves the page's chat and persists across openings (CHIM 4 parity).
    function applyChatPosition(position, persist = false) {
        const chosen = ['top', 'center', 'bottom'].includes(position) ? position : 'center';
        chat.classList.remove('pos-top', 'pos-bottom');
        if (chosen !== 'center') chat.classList.add('pos-' + chosen);
        advanced.querySelectorAll('[data-position]').forEach(other => {
            other.setAttribute('aria-pressed', String(other.dataset.position === chosen));
        });
        if (persist) writePref('synth_chat_position', chosen);
    }
    advanced.querySelectorAll('[data-position]').forEach(button => {
        button.onclick = () => applyChatPosition(button.dataset.position, true);
    });
    applyChatPosition(readPref('synth_chat_position', 'center'), false);
    const visionOptions = advanced.querySelector('.vision-options');
    const advancedBody = advanced.querySelector('.advanced-body');
    if (visionOptions && advancedBody) {
        visionOptions.addEventListener('toggle', () => {
            if (!visionOptions.open) return;
            const bodyBox = advancedBody.getBoundingClientRect();
            const detailsBox = visionOptions.getBoundingClientRect();
            const hiddenBelow = detailsBox.bottom + 8 - bodyBox.bottom;
            if (hiddenBelow > 0) advancedBody.scrollTop += hiddenBelow;
        });
    }
    // Both close the chat. Native acts once the game has input again.
    byId('chat-continue').onclick = () => {
        if (!pendingSend && dialog.hidden) requestClose(() => command('chatContinue'), 'Continue Speaking');
    };
    // Stop also ends NPC orders, so it needs a second press within four seconds.
    byId('chat-halt').onclick = () => {
        const button = byId('chat-halt');
        if (!button.classList.contains('armed')) {
            button.classList.add('armed');
            button.textContent = 'Confirm';
            haltCovered = byId('controls-status').textContent;
            byId('controls-status').textContent = haltPrompt;
            haltTimer = setTimeout(disarmHalt, 4000);
            return;
        }
        disarmHalt();
        command('chatHalt');
    };
    byId('chat-halt').onblur = disarmHalt;
    byId('query').onclick = () => {
        if (pendingSend) command('query', {}, pendingSend);
    };
    message.addEventListener('input', () => {
        if (hypnosisConfirmText) {
            hypnosisConfirmText = '';
            if (byId('send-status').textContent.startsWith('Press Enter again to rewrite ')) {
                byId('send-status').textContent = '';
            }
        }
    });
    message.onkeydown = event => {
        if (!event.isComposing && event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            if (!event.repeat) send();
        }
    };

    document.addEventListener('keydown', event => {
        if (!session || event.isComposing || event.defaultPrevented) return;
        if (canPick && picker.open) {
            const typing = event.target === intent || event.target === itemSearch;
            if (event.repeat && (typing ? event.key === 'Escape' : ['Enter', ' ', 'Escape'].includes(event.key))) event.preventDefault();
            return;
        }
        if (exchangeReady && exchangeDialog.open) {
            if (event.key === 'Escape') {
                event.preventDefault();
                if (!event.repeat) cancelExchange();
            } else if (event.repeat && ['Enter', ' '].includes(event.key)) event.preventDefault();
            return;
        }
        if (discard?.open) {
            if (event.repeat && ['Enter', ' '].includes(event.key)) event.preventDefault();
            if (event.key === 'Escape' || event.key === 'Tab') {
                event.preventDefault();
                if (event.key === 'Tab') {
                    (document.activeElement === byId('keep-chat') ? byId('discard-close') : byId('keep-chat')).focus();
                } else if (!event.repeat) {
                    if (disconnected || pendingClose) close();
                    else keepEditing();
                }
            }
            return;
        }
        // Back keeps focus when the enrollment switch is missing or locked.
        if (event.repeat && ['Enter', ' '].includes(event.key) &&
            (selected?.focusLife || event.target === byId('profile-bgl') || event.target === byId('profile-close'))) {
            event.preventDefault();
            return;
        }
        if (life.active()) return life.key(event);
        if (diaries.active()) return diaries.key(event);
        // Escape leaves Create Character the way Back does; arrows stay with its fields.
        if (creator.active()) {
            const zoomOpen = byId('creator-zoom') && !byId('creator-zoom').hidden;
            if (event.key === 'Escape' || event.keyCode === 27) {
                event.preventDefault();
                if (event.repeat) return;
                if (disconnected || pendingClose) close();
                else byId('creator-back').click();
                return;
            }
            if (zoomOpen || event.key !== 'Tab') return;
        }
        if ((!utilities.hidden || !wheel.hidden || !master.hidden) && event.repeat &&
            ['Enter', ' '].includes(event.key) && !event.target.matches?.('input, textarea')) {
            event.preventDefault();
            return;
        }
        const isSceneShortcut = event.key === '[' || event.code === 'BracketLeft' || event.keyCode === 219;
        const isAdvancedShortcut = event.key === ']' || event.code === 'BracketRight' || event.keyCode === 221;
        if (!chat.hidden && dialog.hidden && !savedRequest && !pendingClose && !disconnected &&
            event.ctrlKey && !event.altKey && !event.shiftKey && !event.metaKey && (isSceneShortcut || isAdvancedShortcut)) {
            const toggle = byId(isSceneShortcut ? 'chat-scene-toggle' : 'chat-advanced-toggle');
            if (!toggle.hidden) {
                event.preventDefault();
                if (!event.repeat) {
                    toggle.focus();
                    toggle.click();
                }
            }
            return;
        }
        if (!master.hidden && master.contains(event.target) &&
            ['Home', 'End', 'ArrowUp', 'ArrowDown'].includes(event.key)) {
            const buttons = Array.from(master.querySelectorAll('button:enabled')).filter(node => node.offsetWidth);
            const index = buttons.indexOf(event.target);
            if (index < 0) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 :
                index + (event.key === 'ArrowDown' ? 1 : -1);
            buttons[Math.max(0, Math.min(next, buttons.length - 1))].focus();
        } else if (!wheel.hidden && event.target?.classList?.contains('npc-slot') &&
            ['ArrowLeft', 'ArrowUp', 'ArrowRight', 'ArrowDown'].includes(event.key)) {
            event.preventDefault();
            if (!choices.length) return;
            const step = event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 1;
            const current = choices.findIndex(slot => slot.classList.contains('is-selected'));
            const next = current < 0 ? (step > 0 ? 0 : choices.length - 1)
                : (current + step + choices.length) % choices.length;
            selectWheelSlot(choices[next]);
            choices[next].focus();
        } else if (!wheel.hidden && event.target?.closest?.('#npc-switches') &&
            ['ArrowLeft', 'ArrowUp', 'ArrowRight', 'ArrowDown'].includes(event.key)) {
            const at = switchButtons.indexOf(event.target);
            if (at >= 0) {
                event.preventDefault();
                const delta = event.key === 'ArrowLeft' ? -1 : event.key === 'ArrowRight' ? 1
                    : event.key === 'ArrowUp' ? -4 : 4;
                const next = at + delta;
                if (next >= 0 && next < switchButtons.length && !switchButtons[next].disabled) {
                    switchButtons[next].focus();
                }
            }
        } else if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            if (event.repeat) return;
            if (disconnected || pendingClose) close();
            else if (!chat.hidden && savedRequest) cancel.click();
            else if (!chat.hidden && !dialog.hidden) byId('profile-close').click();
            else if (!chat.hidden && visionMenu && !visionMenu.hidden) setVisionMenuOpen(false, true);
            else if (!chat.hidden && !editor.hidden && !controlsBusy) byId('mood-cancel').click();
            else if (!chat.hidden && !drawer.hidden && !byId('narrator-tab').hidden && !byId('narrator-panel').hidden) byId('narrator-close').click();
            else if (!wheel.hidden && inOther) {
                layoutWheel(false, 'other');
            } else requestClose();
        } else if (event.key === 'Tab') {
            const root = [dialog, chat, wheel, utilities, master].find(node => !node.hidden);
            if (!root) return;
            const controls = Array.from(root.querySelectorAll('button,input,textarea,select,.workspace summary,#creator-panel summary,#hud-layout summary,#lines'))
                .filter(node => node.offsetWidth && !node.matches(':disabled'));
            const first = controls[0];
            const last = controls[controls.length - 1];
            if (!controls.includes(document.activeElement) || document.activeElement === (event.shiftKey ? first : last)) {
                event.preventDefault();
                (event.shiftKey ? last : first)?.focus();
            }
        }
    });
})();
