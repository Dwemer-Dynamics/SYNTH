(() => {
    'use strict';

    // Page, column and card order are presentation only. Each row contains the
    // native catalog key, caption, kind, help and (for ranges) min, max, step.
    const pages = {
        "Controls": [
            {
                "Chat & Tools": [
                    ["Hotkeys.TalkToNPC", "Chatbox", "keybind", "Open text dialogue. The NPC in your crosshair is preselected, otherwise the nearest eligible NPC within hearing range; pick another nearby NPC from the To: list before sending. Narrator and Injection Log chat modes select no NPC. Unbound by default.", 0.0, 255.0, 1.0],
                    ["Hotkeys.ToggleVoice", "Hold to Talk", "keybind", "Hold to talk to the selected NPC. Unbound by default. Recording starts on press and is sent on release. The NPC is chosen when recording starts (your crosshair NPC, otherwise the nearest eligible NPC within hearing range) and does not change while you speak. Narrator and Injection Log chat modes choose no NPC. Needs Enable Hold to Talk.", 0.0, 255.0, 1.0],
                    ["Hotkeys.StopTalking", "Halt AI Actions", "keybind", "Hard stop dialogue, requests, media, playback, rechat, and active actions. Unbound by default.", 0.0, 255.0, 1.0],
                    ["Hotkeys.SYNTHControl", "SYNTH Control", "keybind", "Open SYNTH's in-game control menu: chat mode, model slot, dynamic profiles, wait here, NPC diary, and the server dashboard. Unbound by default.", 0.0, 255.0, 1.0],
                    ["Hotkeys.OpenMicMute", "Open Mic Mute", "keybind", "Toggle open mic mute for this session without saving it. Mute Open Mic is the saved setting. Unbound by default.", 0.0, 255.0, 1.0]
                ]
            },
            {
                "NPC Controls": [
                    ["Hotkeys.ManualActivate", "Manual AI Activate", "keybind", "Activate the targeted NPC as a SYNTH AI agent. Unbound by default.", 0.0, 255.0, 1.0],
                    ["Hotkeys.PipVision", "Use PipVision", "keybind", "Tap to capture the scene, double-tap to set the targeted NPC portrait, or hold to ask the nearest NPC to describe the scene. Unbound by default.", 0.0, 255.0, 1.0],
                    ["Hotkeys.WriteDiary", "Write NPC Diary", "keybind", "Point at an NPC and press once to request a diary entry. Unbound by default.", 0.0, 255.0, 1.0],
                    ["Hotkeys.CancelConversation", "Cancel Conversation", "keybind", "Stop the current conversation: pending replies are dropped, a line being spoken is cut off, and the next thing you say starts a new conversation. Unlike Halt AI Actions it keeps SYNTH running. Unbound by default.", 0.0, 255.0, 1.0],
                    ["Hotkeys.ContinueSpeaking", "Continue Speaking", "keybind", "Ask the NPC you are talking to (the one in your crosshair) to keep talking. Works once the current reply has finished. The chatbox has the same button. Unbound by default.", 0.0, 255.0, 1.0],
                    ["Hotkeys.ChatStatus", "Status HUD", "keybind", "Show or hide the SYNTH status card with connection, speaker, pending replies and requests waiting. Visible by default. In VR the key shows a one-time message. Unbound by default.", 0.0, 255.0, 1.0]
                ]
            }
        ],
        "Voice & Audio": [
            {
                "Playback": [
                    ["Audio.VoiceVolume", "AI Voice Volume", "integer", "Set AI NPC speech volume.", 0.0, 100.0, 5.0],
                    ["Audio.HeadVoiceVolume", "Narrator / Player TTS Volume", "integer", "Adjust narrator and player TTS relative to AI voice volume. 100 keeps the current level.", 0.0, 200.0, 5.0],
                    ["Audio.Enable3DPlayback", "Enable 3D Audio Playback", "toggle", "Control player-heard spatial voice playback."],
                    ["Behavior.PauseDialogueOnMenu", "Pause Dialogue in Menus", "toggle", "Pause active AI dialogue audio while menus or the Pip-Boy are open."]
                ],
                "Distance & Timing": [
                    ["Audio.DistanceScale", "AI Voice Distance Scale", "decimal", "Adjust AI NPC voice volume at distance.", 0.1, 20.0, 0.1],
                    ["Audio.PlaybackDropoffInteriorPercent", "Interior Playback Dropoff", "integer", "Indoor playback dropoff aggressiveness. Lower values are less aggressive.", 25.0, 200.0, 5.0],
                    ["Audio.PlaybackDropoffExteriorPercent", "Exterior Playback Dropoff", "integer", "Outdoor playback dropoff aggressiveness. Lower values are less aggressive.", 25.0, 200.0, 5.0],
                    ["Audio.InvertHeading", "3D Sound Invert Heading", "toggle", "Try this if 3D audio left and right are reversed."],
                    ["Audio.PreClipMs", "Skip Milliseconds at Beginning", "integer", "Skip silence at the beginning of generated voice clips.", 0.0, 1000.0, 25.0],
                    ["Audio.PostClipMs", "Skip Milliseconds at End", "integer", "Skip silence at the end of generated voice clips.", 0.0, 1000.0, 25.0]
                ]
            },
            {
                "Voice & Face": [
                    ["Audio.AnimationResolution", "Resolution of Lip Animations", "integer", "Lower values update more often and use more CPU.", 50.0, 1500.0, 50.0],
                    ["Audio.AnimationIntensity", "Intensity of Lip Animations", "decimal", "Lower this if mouths open too much.", 0.0, 3.0, 0.1],
                    ["Audio.HeadTracking", "Hold Head Tracking", "toggle", "Flat only. Keep the speaking NPC and the NPC it addresses looking at each other for the whole exchange, not just the first line."],
                    ["Audio.HeadTrackingReleaseSeconds", "Head Tracking Release", "integer", "Flat only. Seconds an NPC keeps looking after its last line. 0 releases at once.", 0.0, 60.0, 1.0]
                ],
                "Microphone": [
                    ["OpenMic.MicrophoneDevice", "Microphone", "microphone", "The recording device for Hold to Talk and Open Mic. Windows Default follows the default input device in Windows sound settings. A chosen device that is unplugged is not replaced by another."],
                    ["Input.PushToTalkEnabled", "Enable Hold to Talk", "toggle", "Allow the Hold to Talk hotkey to record voice input. Set the key on the Controls page."],
                    ["OpenMic.Enabled", "Enable Open Mic", "toggle", "Listen for speech during normal gameplay. The NPC is chosen when speech starts: your crosshair NPC, otherwise the nearest eligible NPC within hearing range. Narrator and Injection Log chat modes choose no NPC."],
                    ["OpenMic.Muted", "Mute Open Mic", "toggle", "Saved preference: mute open mic detection without disabling it. The Open Mic Mute hotkey on the Controls page only toggles mute for the current session; reloading restores this saved value."],
                    ["OpenMic.Sensitivity", "Open Mic Sensitivity", "integer", "RMS threshold for starting a recording. Higher values require louder speech.", 100.0, 10000.0, 100.0],
                    ["OpenMic.EndDelaySeconds", "Open Mic End Delay", "decimal", "Seconds of silence before open mic recording is submitted.", 0.1, 5.0, 0.1],
                    ["OpenMic.Calibrate", "Calibrate Microphone", "action", "Measure your room and voice, then save a matching Open Mic Sensitivity. After the settings reload, stay quiet for 3 seconds, then speak normally for 4 seconds. Needs Open Mic on and unmuted."],
                    ["OpenMic.BargeInConfirmMs", "Open Mic Barge-In Delay", "integer", "Milliseconds your speech must last over an NPC line before it interrupts the NPC. 0 interrupts at once.", 0.0, 1000.0, 50.0],
                    ["OpenMic.BargeInDuckPercent", "Open Mic Barge-In Duck", "integer", "NPC voice volume, in percent, while speech over it is being confirmed. Needs a barge-in delay. 100 leaves the voice unchanged.", 0.0, 100.0, 5.0]
                ]
            }
        ],
        "Dialogue & HUD": [
            {
                "Scenes": [
                    ["Behavior.SceneSafety", "Scene Safety", "toggle", "Avoid actors currently controlled by active scene or dialogue packages."],
                    ["Behavior.AIResponseTimeout", "AI response timeout", "integer", "Maximum time to wait for an AI response, in seconds.", 5.0, 180.0, 5.0],
                    ["Audio.VanillaVoiceRestoreSeconds", "Vanilla Voice Hold", "integer", "Flat only. Seconds an NPC's own game voice stays silent after its SYNTH line, so it does not bark between lines. 0 gives the voice back at once.", 0.0, 30.0, 1.0],
                    ["Audio.MuteListenerVoice", "Mute Listener's Vanilla Voice", "toggle", "Flat only. Also silence the game voice of the NPC a SYNTH line is addressed to."],
                    ["Rechat.EndConversationCooldown", "End Conversation Cooldown", "integer", "Seconds before an actor who ended a SYNTH conversation can be activated again.", 0.0, 300.0, 5.0]
                ],
                "Combat": [
                    ["Behavior.EnableCombatDialogue", "Allow Combat Dialogue", "toggle", "Allow regular AI dialogue requests while the player is in combat."],
                    ["Behavior.CancelDialogueOnCombat", "Clear Dialogue Entering Combat", "toggle", "Cancel active AI dialogue and queued responses when combat begins."],
                    ["RpgEvents.CombatBarksEnabled", "Enable Combat Barks", "toggle", "Allow nearby AI agents to make combat bark comments."],
                    ["RpgEvents.CombatBarkPeriodSeconds", "Combat Bark Cooldown", "integer", "Seconds between combat bark attempts during combat.", 5.0, 120.0, 5.0],
                    ["RpgEvents.CompanionCombatComments", "Companion Combat Comments", "toggle", "After combat, let one following companion who fought nearby comment (flat)."]
                ]
            },
            {
                "HUD": [
                    ["Behavior.ShowAISubtitles", "Show AI Subtitles", "toggle", "Display passive Fallout-style subtitles while AI audio plays."],
                    ["Menu.UiScale", "Menu Scale (%)", "integer", "Enlarge the optional flat menu, wheel and chat where space allows. Applies on settings reload. Set 100 to restore normal size.", 100.0, 200.0, 10.0],
                    ["Server.ConnectionNotice", "Server Connection Notice", "toggle", "Show a notice when the SYNTH server stops answering and another when it answers again."]
                ]
            }
        ],
        "NPC Activation": [
            {
                "Activation": [
                    ["AutoActivate.Enabled", "Enable Auto Activate", "toggle", "Automatically activate nearby eligible NPCs as SYNTH AI agents."],
                    ["Distance.ActivatingNpcInterior", "Interior Auto Activate Distance", "integer", "AI actors within this distance in interiors are auto activated.", 200.0, 4000.0, 100.0],
                    ["Distance.ActivatingNpcExterior", "Exterior Auto Activate Distance", "integer", "AI actors within this distance outside are auto activated.", 200.0, 6000.0, 100.0]
                ]
            },
            {
                "Actor categories": [
                    ["AutoActivate.AutoAddHostile", "Add Hostile NPCs", "toggle", "Allow hostile NPCs to be auto activated."],
                    ["AutoActivate.AutoAddCreatures", "Include creatures in auto-activation", "toggle", "Allow creatures as well as humanoid NPCs to be auto activated."]
                ]
            }
        ],
        "NPCs & World": [
            {
                "Ranges": [
                    ["SpatialAudio.InteriorHearingDistance", "Interior Spatial Hearing Distance", "integer", "How far AI actors can hear spoken dialogue in interiors.", 100.0, 4000.0, 50.0],
                    ["SpatialAudio.ExteriorHearingDistance", "Exterior Spatial Hearing Distance", "integer", "How far AI actors can hear spoken dialogue outdoors.", 100.0, 6000.0, 50.0],
                    ["SpatialAudio.AutoHearingDistance", "Auto Hearing Radius", "integer", "Default hearing radius used by automatic listener and rechat selection.", 100.0, 4000.0, 50.0]
                ]
            },
            {
                "Dynamic Profiles": [
                    ["DynamicProfile.TimerMinutes", "Dynamic Profile Timer", "integer", "Minutes between automatic dynamic profile refreshes.", 5.0, 240.0, 5.0],
                    ["DynamicProfile.IncludeNarrator", "Include Narrator", "toggle", "Include The Narrator in timer-triggered profile refreshes."]
                ],
                "Bored Events": [
                    ["BoredEvents.TimerSeconds", "Bored Event Timer", "integer", "Seconds of quiet time before SYNTH may ask a nearby managed NPC for an idle comment.", 5.0, 600.0, 5.0]
                ]
            }
        ],
        "Status": [
            {
                "Initialization": [
                    ["Tools.InitializeSYNTH", "Initialize SYNTH", "action", "Reconnect SYNTH and republish the current Fallout runtime context to the SYNTH server."]
                ]
            },
            {}
        ]
    };
    const rows = Object.values(pages).flatMap(columns => columns.flatMap(column => Object.values(column).flat()));
    const byId = id => document.getElementById(id);
    const tabs = byId('mcm-tabs');
    const sections = byId('mcm-sections');
    const status = byId('status-line');
    const refresh = byId('reload-button');
    const close = byId('close-button');
    const drafts = new Map();
    let page = 'Controls';
    let confirmed = null;
    let pending = null;
    let restoreFocus = null;
    let capture = '';
    let request = 0;
    let expired = false;
    let timer = setTimeout(timeout, 10000);

    // Physical keyboard positions, never browser keyCode or a virtual key.
    const scan = new Map();
    function positions(first, codes) {
        codes.split(' ').forEach((code, index) => scan.set(code, first + index));
    }
    positions(2, 'Digit1 Digit2 Digit3 Digit4 Digit5 Digit6 Digit7 Digit8 Digit9 Digit0 Minus Equal Backspace Tab');
    positions(16, 'KeyQ KeyW KeyE KeyR KeyT KeyY KeyU KeyI KeyO KeyP BracketLeft BracketRight Enter ControlLeft');
    positions(30, 'KeyA KeyS KeyD KeyF KeyG KeyH KeyJ KeyK KeyL Semicolon Quote Backquote ShiftLeft Backslash');
    positions(44, 'KeyZ KeyX KeyC KeyV KeyB KeyN KeyM Comma Period Slash ShiftRight NumpadMultiply AltLeft Space CapsLock');
    positions(59, 'F1 F2 F3 F4 F5 F6 F7 F8 F9 F10 NumLock ScrollLock Numpad7 Numpad8 Numpad9 NumpadSubtract');
    positions(75, 'Numpad4 Numpad5 Numpad6 NumpadAdd Numpad1 Numpad2 Numpad3 Numpad0 NumpadDecimal');
    positions(86, 'IntlBackslash F11 F12');
    positions(156, 'NumpadEnter ControlRight');
    positions(181, 'NumpadDivide');
    positions(184, 'AltRight');
    positions(199, 'Home ArrowUp PageUp');
    positions(203, 'ArrowLeft');
    positions(205, 'ArrowRight');
    positions(207, 'End ArrowDown PageDown Insert Delete');
    const names = new Map([...scan].map(([code, n]) => [n, code.replace(/^(Key|Digit)/, '')]));
    const keyName = n => n ? names.get(n) || 'Scan ' + n : 'Unbound';

    function message(text, error = false) {
        status.textContent = text;
        status.parentElement.classList.toggle('error', error);
    }

    function timeout() {
        expired = true;
        pending = null;
        message('No confirmation from SYNTH. Close and reopen Settings.', true);
        render();
    }

    // Serialize edits against the last native readback. Never construct a local success.
    function send(op, setting, value) {
        if (!confirmed || pending || (expired && op !== 'close')) return;
        const { opening, generation, revision } = confirmed;
        const current = document.activeElement;
        const row = current.closest('[data-setting]');
        restoreFocus = row && { key: row.dataset.setting, index: [...row.querySelectorAll('button,input,select')].indexOf(current) };
        pending = { schema: 1, opening, generation, request: ++request, revision, op };
        if (setting) pending.setting = setting;
        if (op === 'set') {
            pending.value = value;
            drafts.set(setting, value);
        }
        capture = '';
        message(op === 'read' ? 'Refreshing…' : op === 'close' ? 'Closing…' : 'Waiting for SYNTH…');
        render();
        timer = setTimeout(timeout, 10000);
        try {
            window.synthMcmCommand(JSON.stringify(pending));
        } catch {
            clearTimeout(timer);
            timeout();
        }
    }

    function validSnapshot(data) {
        if (!data.values || Object.keys(data.values).length !== rows.length || !Array.isArray(data.devices) ||
            !data.devices.every(d => d && typeof d.id === 'string' && typeof d.name === 'string')) return false;
        return rows.every(([key, , kind]) => {
            const value = data.values[key];
            if (kind === 'microphone') return typeof value === 'string';
            if (kind === 'toggle' || kind === 'action') return typeof value === 'boolean';
            if (kind === 'keybind') return Number.isInteger(value) && value >= 0 && value <= 255;
            return kind === 'integer' ? Number.isSafeInteger(value) : Number.isFinite(value);
        });
    }

    // Only echo a host challenge after accepting the corresponding native snapshot.
    let retired = false;
    let origin = null;
    window.synthMcmReceive = json => {
        if (retired) return;
        let data;
        try { data = JSON.parse(json); } catch { return; }
        if (data?.type === 'mcmProbe') {
            if (![data.opening, data.generation, data.nonce].every(id => typeof id === 'string' && /^\d+$/.test(id))) return;
            if (!origin && !expired && data.revision === '0') origin = data;
            if (origin && data.opening === origin.opening && data.generation === origin.generation &&
                data.revision === (confirmed?.revision ?? '0')) window.synthMcmCommand(json);
            return;
        }
        if (!data || data.schema !== 1 || !['ok', 'error'].includes(data.outcome) ||
            ![data.opening, data.generation, data.revision].every(id => typeof id === 'string' && /^\d+$/.test(id))) return;
        if (!origin || data.opening !== origin.opening || data.generation !== origin.generation ||
            data.revision !== String(Number(confirmed?.revision ?? 0) + 1)) return;
        if (confirmed) {
            if (!pending || data.request !== pending.request) return;
        } else if (expired || data.request !== 0 || data.outcome !== 'ok') return;
        if (!validSnapshot(data)) return;

        clearTimeout(timer);
        const command = pending;
        pending = null;
        confirmed = data;
        if (data.outcome === 'error') {
            message('SYNTH could not confirm the request (' + data.code + '). Showing native values.', true);
        } else {
            if (command?.setting) drafts.delete(command.setting);
            message(command?.op === 'run' ? 'Request recorded. Completion is not reported here.' :
                'Changes save automatically. Values shown are confirmed by SYNTH.');
        }
        render();
        if (restoreFocus && document.activeElement === document.body) {
            const row = sections.querySelector('[data-setting="' + restoreFocus.key + '"]');
            row?.querySelectorAll('button,input,select')[restoreFocus.index]?.focus({ preventScroll: true });
        }
        restoreFocus = null;
    };

    function element(tag, className, text = '') {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    }

    const helpTip = byId('mcm-help-tip');
    let helpRow = null;

    function hideHelp() {
        helpRow = null;
        helpTip.hidden = true;
    }

    // Keep the popup outside the scrolling grid and prefer space clear of other controls.
    function placeHelp() {
        if (!helpRow) return;
        const box = helpRow.getBoundingClientRect();
        const bounds = byId('mcm-page').getBoundingClientRect();
        helpTip.hidden = !box.width || box.top < bounds.top || box.bottom > bounds.bottom ||
            box.left < bounds.left || box.right > bounds.right;
        if (helpTip.hidden) return;

        const gap = 6;
        const edge = 8;
        const { width, height } = helpTip.getBoundingClientRect();
        const right = document.documentElement.clientWidth - edge - width;
        const bottom = document.documentElement.clientHeight - edge - height;
        const left = Math.max(edge, Math.min(right, box.left + (Math.min(box.width, 240) - width) / 2));
        const below = box.bottom + gap;
        const above = box.top - gap - height;
        const middle = box.top + (box.height - height) / 2;
        const controls = [...byId('settings-shell').querySelectorAll('button,input,select,h1,h2,h3')];
        const positions = [[left, below], [left, above], [box.right + gap, middle], [box.left - gap - width, middle]];
        const [x, y] = positions.find(([x, y]) => x >= edge && x <= right && y >= edge && y <= bottom &&
            !controls.some(control => {
                const area = control.getBoundingClientRect();
                return area.width && area.height && x < area.right && x + width > area.left &&
                    y < area.bottom && y + height > area.top;
            })) || [left, below <= bottom ? below : Math.max(edge, above)];
        helpTip.style.left = Math.round(x) + 'px';
        helpTip.style.top = Math.round(y) + 'px';
    }

    for (const eventName of ['mouseover', 'focusin']) {
        window.addEventListener(eventName, event => {
            const row = event.target.closest('.mcm-row[data-help]');
            if (!row?.dataset.help) return hideHelp();
            if (row === helpRow) return;
            helpRow = row;
            helpTip.textContent = row.dataset.help;
            placeHelp();
        });
    }
    for (const eventName of ['mouseout', 'focusout']) {
        window.addEventListener(eventName, event => {
            if (helpRow?.contains(event.target) && !helpRow.contains(event.relatedTarget)) hideHelp();
        });
    }
    window.addEventListener('scroll', placeHelp, true);
    window.addEventListener('resize', placeHelp);
    window.addEventListener('blur', hideHelp);

    function rowControl([key, label, kind, help, min, max, step]) {
        const value = confirmed.values[key];
        const row = element('div', 'field mcm-row');
        row.dataset.help = help;
        row.dataset.setting = key;
        const caption = element('span', '', label);
        const line = element('div', 'mcm-control');
        row.append(caption, line);
        const locked = expired || !!pending;
        const set = next => send('set', key, next);
        function button(text, click, disabled = false) {
            const node = element('button', 'button secondary compact', text);
            node.type = 'button';
            node.disabled = locked || disabled;
            node.onclick = click;
            node.setAttribute('aria-label', label + ' — ' + text);
            node.setAttribute('aria-description', help);
            line.append(node);
            return node;
        }

        if (kind === 'keybind') {
            const listening = capture === key;
            const bind = button(listening ? 'Press a key… (Esc cancels)' : keyName(value), () => {
                capture = listening ? '' : key;
                render();
            });
            bind.classList.add('mcm-key');
            bind.classList.toggle('capturing', listening);
            button('Unbind', () => set(0), !value);
        } else if (kind === 'action') {
            button(value ? 'Requested' : label, () => send('run', key), value);
        } else {
            const control = element(kind === 'microphone' ? 'select' : 'input', '');
            control.disabled = locked;
            control.setAttribute('aria-label', label);
            control.setAttribute('aria-description', help);
            if (kind === 'toggle') {
                const toggle = element('label', 'toggle-field mcm-toggle');
                control.type = 'checkbox';
                control.checked = value;
                control.onchange = () => set(control.checked);
                toggle.append(control, element('span', '', value ? 'On' : 'Off'));
                line.append(toggle);
            } else if (kind === 'microphone') {
                for (const device of confirmed.devices) control.add(new Option(device.name, device.id));
                if (!confirmed.devices.some(d => d.id === value)) {
                    const saved = new Option(value ? 'Disconnected device' : 'Windows Default', value);
                    saved.disabled = true;
                    control.add(saved);
                }
                control.value = value;
                control.onchange = () => {
                    if (confirmed.devices.some(d => d.id === control.value)) set(control.value);
                };
                line.append(control);
            } else {
                const output = element('output', 'mcm-value', String(value));
                Object.assign(control, { type: 'range', className: 'mcm-slider', min, max, step, value });
                // Some shipped values sit between slider ticks. Preserve the exact
                // readback until the user moves the thumb, then use catalog steps.
                if (control.valueAsNumber !== value) {
                    control.step = 'any';
                    control.value = value;
                    control.onkeydown = event => {
                        if (control.step !== 'any') return;
                        const delta = { ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1 }[event.key];
                        if (!delta) return;
                        event.preventDefault();
                        const position = (value - min) / step;
                        const tick = delta > 0 ? Math.floor(position) + 1 : Math.ceil(position) - 1;
                        control.step = step;
                        control.value = min + step * tick;
                        set(control.valueAsNumber);
                    };
                }
                control.oninput = () => {
                    control.step = step;
                    output.textContent = control.value;
                };
                control.onchange = () => set(control.valueAsNumber);
                line.append(control, output);
            }
        }
        if (kind !== 'action') button('Default', () => send('default', key));
        if (drafts.has(key)) {
            const draft = drafts.get(key);
            const text = kind === 'keybind' ? keyName(draft) : kind === 'microphone' ?
                confirmed.devices.find(d => d.id === draft)?.name || 'Disconnected device' : String(draft);
            row.append(element('small', '', 'Unconfirmed change: ' + text));
        }
        return row;
    }

    function render() {
        hideHelp();
        const focus = document.activeElement;
        const previous = focus.closest('[data-setting]');
        const index = previous ? [...previous.querySelectorAll('button,input,select')].indexOf(focus) : -1;
        refresh.disabled = !confirmed || expired || !!pending;
        close.disabled = !confirmed || !!pending;
        for (const tab of tabs.children) {
            const active = tab.textContent === page;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-selected', String(active));
        }
        sections.replaceChildren();
        if (!confirmed) return;
        for (const column of pages[page]) {
            if (!Object.keys(column).length) continue;
            const holder = element('div', 'mcm-column');
            for (const [title, items] of Object.entries(column)) {
                const card = element('section', 'settings-section');
                card.append(element('h2', '', title), ...items.map(rowControl));
                holder.append(card);
            }
            sections.append(holder);
        }
        if (index >= 0) {
            const row = sections.querySelector('[data-setting="' + previous.dataset.setting + '"]');
            row?.querySelectorAll('button,input,select')[index]?.focus({ preventScroll: true });
        }
    }

    for (const name of Object.keys(pages)) {
        const tab = element('button', 'sub-tab', name);
        tab.type = 'button';
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', 'mcm-sections');
        tab.onclick = () => {
            if (name === page) return;
            page = name;
            capture = '';
            byId('mcm-page').scrollTop = 0;
            render();
        };
        tab.onkeydown = event => {
            if (capture || (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight')) return;
            event.preventDefault();
            const next = event.key === 'ArrowRight'
                ? tab.nextElementSibling || tabs.firstElementChild
                : tab.previousElementSibling || tabs.lastElementChild;
            next.click();
            next.focus();
        };
        tabs.append(tab);
    }
    refresh.onclick = () => send('read');
    close.onclick = () => send('close');
    window.addEventListener('pagehide', () => {
        hideHelp();
        retired = true;
        clearTimeout(timer);
        pending = null;
        expired = true;
        capture = '';
        confirmed = null;
    });
    window.addEventListener('keydown', event => {
        if (!capture && event.key !== 'Escape') return;
        event.preventDefault();
        event.stopPropagation();
        if (event.repeat) return;
        if (!capture) return send('close');
        if (event.key === 'Escape') {
            capture = '';
            message('Key capture cancelled.');
            render();
        } else if (scan.has(event.code)) {
            send('set', capture, scan.get(event.code));
        } else {
            message('Unsupported key. Choose another key or press Esc to cancel.', true);
        }
    });
    render();
})();
