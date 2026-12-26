(() => {
    'use strict';

    // Page, column and card order are presentation only. Each row contains the
    // native catalog key, caption, kind, help and (for ranges) min, max, step.
    const pages = {
        "Controls": [
            {
                "Chat & Tools": [
                    ["Hotkeys.TalkToNPC", "Chat & Menu", "keybind", "Opens the NPC wheel when aiming at an NPC, or the SYNTH menu.", 0.0, 255.0, 1.0],
                    ["Hotkeys.ToggleVoice", "Push-To-Talk", "keybind", "Hold and speak to talk to the NPC you look at, or the nearest one.", 0.0, 255.0, 1.0],
                    ["Hotkeys.StopTalking", "Halt AI Actions", "keybind", "Stops active AI speech, replies, and companion orders at once.", 0.0, 255.0, 1.0],
                    ["Hotkeys.SYNTHControl", "SYNTH Control", "keybind", "Opens the SYNTH PrismaUI menu (falls back to F4SE Menu Framework if PrismaUI is not installed).", 0.0, 255.0, 1.0],
                    ["Hotkeys.OpenMicMute", "Open Mic Mute", "keybind", "Mutes or unmutes Open Mic until you quit.", 0.0, 255.0, 1.0],
                    ["Hotkeys.RecentContext", "Recent Context", "keybind", "Shows or hides the Recent Context viewer while playing.", 0.0, 255.0, 1.0, null, true],
                    ["PipVision.Gestures", "PipVision Gestures", "toggle", "Tap: remember this view. Double-tap: capture NPC portrait. Hold: nearby NPC comments.", 0.0, 1.0, 1.0, null, true],
                    ["Hotkeys.Utilities", "Utilities", "keybind", "Opens the SYNTH Utilities panel for voice sample imports and tools.", 0.0, 255.0, 1.0, null, true]
                ]
            },
            {
                "NPC Controls": [
                    ["Hotkeys.ManualActivate", "Activate NPC", "keybind", "Turns AI on or off for the NPC you look at.", 0.0, 255.0, 1.0],
                    ["Hotkeys.PipVision", "Use PipVision", "keybind", "Tap to remember this place. Double-tap to take the NPC's portrait. Hold so a nearby NPC comments on what you see.", 0.0, 255.0, 1.0],
                    ["Hotkeys.WriteDiary", "Write NPC Diary", "keybind", "Has the NPC you look at write a diary entry.", 0.0, 255.0, 1.0],
                    ["Hotkeys.CancelConversation", "Cancel Conversation", "keybind", "Ends the current reply and clears queued lines while keeping SYNTH running.", 0.0, 255.0, 1.0],
                    ["Hotkeys.ContinueSpeaking", "Continue Speaking", "keybind", "Asks the NPC you look at to keep talking.", 0.0, 255.0, 1.0],
                    ["Hotkeys.ChatStatus", "Status HUD", "keybind", "Shows or hides the SYNTH status card.", 0.0, 255.0, 1.0],
                    ["Hotkeys.ItemNpc", "Item NPC", "keybind", "Turns the item or object you look at into an AI NPC. Flatscreen only.", 0.0, 255.0, 1.0],
                    ["Hotkeys.ConfigureNpc", "Configure NPC", "keybind", "Opens the NPC Editor directly for the targeted NPC.", 0.0, 255.0, 1.0, null, true],
                    ["Hotkeys.ReleaseOrders", "Release Orders", "keybind", "Ends active SYNTH companion orders and Background Life tasks on your target.", 0.0, 255.0, 1.0, null, true]
                ]
            }
        ],
        "Voice & Audio": [
            {
                "Playback": [
                    ["Audio.VoiceVolume", "AI Voice Volume", "integer", "Volume of all AI voices.", 0.0, 100.0, 5.0],
                    ["Audio.HeadVoiceVolume", "Narrator & Player Volume", "integer", "Volume of the narrator and your own voice, on top of AI Voice Volume.", 0.0, 200.0, 5.0],
                    ["Audio.Enable3DPlayback", "Directional Audio", "toggle", "Plays each voice from where the speaker stands. Off plays every voice centred."],
                    ["Audio.DuckMusic", "Lower Music During Speech", "toggle", "Turns the music down while an AI voice plays."],
                    ["Audio.Muffle", "Muffle Obstructed Voices", "toggle", "Muffles NPC voices behind walls or underwater. Needs Directional Audio."],
                    ["Behavior.PauseDialogueOnMenu", "Pause In Menus", "toggle", "Pauses NPC speech while a menu or the Pip-Boy pauses the game."]
                ],
                "Distance & Timing": [
                    ["Audio.DistanceScale", "Voice Distance Scale", "decimal", "How loud AI voices stay as you move away. Raise if distant voices fade too fast.", 0.1, 20.0, 0.1],
                    ["Audio.PlaybackDropoffInteriorPercent", "Interior Playback Dropoff", "integer", "How fast NPC voices get quieter with distance indoors. Higher fades faster. Needs Directional Audio.", 25.0, 200.0, 1.0],
                    ["Audio.PlaybackDropoffExteriorPercent", "Exterior Playback Dropoff", "integer", "How fast NPC voices get quieter with distance outdoors. Higher fades faster. Needs Directional Audio.", 25.0, 200.0, 1.0],
                    ["Audio.InvertHeading", "Invert 3D Audio Heading", "toggle", "Swaps left and right 3D audio. Turn on only if directions sound reversed."],
                    ["Audio.CameraBasedAudio", "Camera Heading", "toggle", "Bases 3D audio direction on the camera instead of the character body. Helpful in third-person view."],
                    ["Audio.PreClipMs", "Trim Silence At Start", "integer", "Cuts quiet padding at the start of each voice clip. Raise if lines feel delayed.", 0.0, 1000.0, 25.0],
                    ["Audio.PostClipMs", "Trim Silence At End", "integer", "Cuts quiet padding at the end of each voice clip. Raise if pauses between lines feel long.", 0.0, 1000.0, 25.0]
                ]
            },
            {
                "Voice & Face": [
                    ["Voice.MaxRecordingSeconds", "Max Recording Time", "decimal", "Maximum Push-To-Talk recording length in seconds; longer clips are discarded.", 1.0, 15.0, 0.5, null, true],
                    ["Audio.AnimationResolution", "Lip-Sync Update Interval", "integer", "How often mouth shapes update. Lower is smoother; raise if frame rate drops during speech.", 50.0, 1500.0, 50.0],
                    ["Audio.AnimationIntensity", "Lip-Sync Intensity", "decimal", "How much NPC mouths move while they speak. Lower if mouths open too wide.", 0.0, 3.0, 0.1],
                    ["Audio.ExpressionHoldSeconds", "Expression Hold Time", "integer", "How many seconds an NPC holds their facial expression after a line ends. 0 clears it at once. Flatscreen only.", 0.0, 60.0, 1.0],
                    ["Audio.HeadTracking", "Hold Head Tracking", "toggle", "Keeps speaking NPCs looking at each other for the whole exchange. Flatscreen only."],
                    ["Audio.HeadTrackingReleaseSeconds", "Head Tracking Release", "integer", "How many seconds an NPC keeps looking after their last line. 0 releases at once. Flatscreen only.", 0.0, 60.0, 1.0]
                ],
                "Microphone": [
                    ["OpenMic.MicrophoneDevice", "Microphone", "microphone", "The microphone for Push-To-Talk and Open Mic. Press Refresh after plugging one in."],
                    ["Input.PushToTalkEnabled", "Enable Push-To-Talk", "toggle", "Lets the Push-To-Talk key record your voice."],
                    ["OpenMic.Enabled", "Enable Open Mic", "toggle", "Listens for your voice automatically while you play."],
                    ["OpenMic.Muted", "Mute Open Mic", "toggle", "Keeps Open Mic muted when you start the game."],
                    ["OpenMic.Sensitivity", "Open Mic Sensitivity", "integer", "How loud you must speak to trigger Open Mic. Raise if background noise triggers it.", 100.0, 10000.0, 100.0],
                    ["OpenMic.EndDelaySeconds", "Open Mic End Delay", "decimal", "Seconds of silence before sending what you said. Raise if sentences get cut off.", 0.1, 5.0, 0.1],
                    ["OpenMic.Calibrate", "Calibrate Microphone", "action", "Sets Open Mic Sensitivity for your room. Stay quiet 3 s, then speak 4 s. Needs Open Mic on and unmuted."],
                    ["OpenMic.BargeInConfirmMs", "Barge-In Delay", "integer", "How long you must speak over an NPC before interrupting them. 0 interrupts at once.", 0.0, 1000.0, 50.0],
                    ["OpenMic.BargeInDuckPercent", "Barge-In Voice Duck", "integer", "How loud NPC voices stay while checking if you are interrupting. 100% keeps full volume.", 0.0, 100.0, 5.0]
                ]
            }
        ],
        "Dialogue & HUD": [
            {
                "Scenes": [
                    ["Behavior.SceneSafety", "Scene Safety", "toggle", "Waits while an NPC is in a game scene or normal dialogue, so SYNTH never cuts them off. Leave on unless NPCs stay silent too long."],
                    ["Behavior.AIResponseTimeout", "AI Response Timeout", "integer", "How many seconds to wait for a reply before giving up. Raise if your server or model is slow.", 5.0, 180.0, 5.0],
                    ["Audio.VanillaVoiceRestoreSeconds", "Vanilla Voice Hold", "integer", "Seconds an NPC's normal game voice stays quiet after a SYNTH line. 0 restores it at once. Flatscreen only.", 0.0, 30.0, 1.0],
                    ["Audio.MuteListenerVoice", "Mute Listener Game Voice", "toggle", "Keeps the listening NPC's normal game voice quiet during a SYNTH exchange. Flatscreen only."],
                    ["Rechat.EndConversationCooldown", "End Conversation Cooldown", "integer", "Seconds before an NPC who ended a conversation can start another.", 0.0, 300.0, 5.0],
                    ["Speech.Gestures", "Speech Gestures", "toggle", "Lets the first line of an NPC reply play a subtle gesture idle when enabled on the server. Flatscreen only."],
                    ["Dialogue.NameAddressing", "Name Addressing", "toggle", "Routes a line starting with a nearby NPC's name to that NPC instead of the nearest fallback."]
                ]
            },
            {
                "HUD": [
                    ["Behavior.ShowAISubtitles", "Show AI Subtitles", "toggle", "Shows Fallout-style subtitles while AI voices play."],
                    ["Menu.UiScale", "Menu Scale", "integer", "Makes every SYNTH menu bigger. Raise if text looks too small. Flatscreen only.", 100.0, 200.0, 10.0],
                    ["Menu.RecentContext", "Recent Context At Startup", "toggle", "Shows the Recent Context window when you start playing. Flatscreen only."],
                    ["Menu.ShowInfoHud", "Info HUD At Startup", "toggle", "Shows the compact Info HUD when you start playing. Flatscreen only."],
                    ["Menu.ThemeColour", "Theme Colour", "choice", "Colour of SYNTH menus, chat, and HUD. Match Game HUD Colour follows your Pip-Boy HUD colour. A theme pack overrides this. Flatscreen only.", 0.0, 4.0, 1.0, ["Pip-Boy Green", "Amber", "Blue", "White", "Match Game HUD Colour"]],
                    ["PipVision.AutoPortraits", "Automatic NPC Portraits", "toggle", "Takes portraits of NPCs who have none, at most one every 15 seconds. Turn off if crowds stutter. Flatscreen only."],
                    ["PipVision.HideHUD", "Hide HUD For PipVision", "toggle", "Hides the Fallout 4 HUD for the frames captured by PipVision. Flatscreen only."],
                    ["Quests.AiQuestNotices", "AI Quest Notices", "toggle", "Shows HUD notices when an AI Quest starts, advances, or completes. Flatscreen only."],
                    ["Server.ConnectionNotice", "Server Connection Notice", "toggle", "Shows a HUD notice if the SYNTH server disconnects or reconnects."]
                ],
                "Combat": [
                    ["Behavior.EnableCombatDialogue", "Allow Combat Dialogue", "toggle", "Lets you talk to NPCs while in combat."],
                    ["Behavior.CancelDialogueOnCombat", "Stop Dialogue In Combat", "toggle", "Stops active speech and queued replies when combat begins."],
                    ["RpgEvents.CombatBarksEnabled", "Enable Combat Barks", "toggle", "Lets nearby AI NPCs call out during combat."],
                    ["RpgEvents.CombatBarkPeriodSeconds", "Combat Bark Cooldown", "integer", "Minimum seconds between combat callouts. Raise for quieter fights.", 5.0, 120.0, 5.0],
                    ["RpgEvents.CompanionCombatComments", "Companion Combat Comments", "toggle", "Lets a following companion remark after a fight ends. Flatscreen only."],
                    ["Actions.CompanionOrders", "Companion Orders", "toggle", "Flat + VR. Lets NPCs follow you, stop following, change pace, take a seat, or enter/exit power armor when they agree in conversation."],
                    ["Actions.UsePipVision", "NPC Uses PipVision", "toggle", "Lets an NPC look at your screen when you ask what they see. Uses a vision model call. Flatscreen only."]
                ]
            }
        ],
        "NPCs & World": [
            {
                "Ranges": [
                    ["SpatialAudio.InteriorHearingDistance", "Interior Hearing Range", "integer", "How far NPCs hear you and others indoors. Chatter farther away is ignored.", 100.0, 4000.0, 50.0],
                    ["SpatialAudio.ExteriorHearingDistance", "Exterior Hearing Range", "integer", "How far NPCs hear you and others outdoors. Chatter farther away is ignored.", 100.0, 6000.0, 50.0],
                    ["SpatialAudio.AutoHearingDistance", "Default Listener Range", "integer", "How far away nearby NPCs can answer when you speak without aiming at one.", 100.0, 4000.0, 50.0],
                    ["SpatialAudio.WallsBlockHearing", "Walls Block Hearing", "toggle", "Beyond half the hearing range, walls prevent bystander NPCs from overhearing. Flatscreen only."],
                    ["Perception.Enabled", "Perception", "toggle", "Lets NPCs use what they see around them. Also enable NPC Perception in Global Settings.", 0.0, 1.0, 1.0, null, true]
                ],
                "Seats": [
                    ["Seat.SearchRadius", "Seat Search Range", "integer", "How far an NPC searches for a nearby chair or bench.", 100.0, 8100.0, 100.0, null, true],
                    ["Seat.MaxHeightDelta", "Seat Max Height", "integer", "Maximum vertical distance when choosing a seat on another floor.", 50.0, 1000.0, 50.0, null, true],
                    ["Seat.DurationGameHours", "Seat Duration", "decimal", "How many game hours a seated NPC stays seated.", 0.5, 72.0, 0.5, null, true],
                    ["Seat.AllowOwned", "Allow Owned Seats", "toggle", "Lets NPCs use furniture owned by another actor or faction.", 0.0, 1.0, 1.0, null, true]
                ]
            },
            {
                "Dynamic Profiles": [
                    ["DynamicProfile.TimerMinutes", "Dynamic Profile Interval", "integer", "Minutes between automatic NPC profile updates.", 5.0, 240.0, 5.0],
                    ["DynamicProfile.IncludeNarrator", "Include Narrator", "toggle", "Also refreshes the narrator's dynamic profile on that timer."]
                ],
                "Bored Events": [
                    ["BoredEvents.TimerSeconds", "Idle Comment Timer", "integer", "Seconds of quiet before a nearby NPC may start an idle remark.", 5.0, 600.0, 5.0]
                ]
            }
        ],
        "NPC Activation": [
            {
                "Activation": [
                    ["AutoActivate.Enabled", "Enable Auto-Activate", "toggle", "Turns AI on automatically for nearby eligible NPCs."],
                    ["Distance.ActivatingNpcInterior", "Interior Discovery Range", "integer", "How close an NPC must be indoors to join SYNTH automatically.", 200.0, 4000.0, 100.0],
                    ["Distance.ActivatingNpcExterior", "Exterior Discovery Range", "integer", "How close an NPC must be outdoors to join SYNTH automatically.", 200.0, 6000.0, 100.0]
                ],
                "Restrictions": [
                    ["AutoActivate.Guards", "Guards", "choice", "Off skips settlement and city guards even when their category is Auto.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"], true],
                    ["AutoActivate.NamedOnly", "Named NPCs Only", "toggle", "Skips generic unnamed settlers, raiders, and residents during auto-activation.", 0.0, 1.0, 1.0, null, true],
                    ["AutoActivate.AutoAddHostile", "Include Hostile NPCs", "toggle", "Lets hostile NPCs join SYNTH automatically."],
                    ["AutoActivate.AutoAddCreatures", "Include Creatures (Legacy)", "toggle", "Global creature toggle for runtime compatibility with older saves."]
                ]
            },
            {
                "NPC Types": [
                    ["AutoActivate.Humanoids", "Humanoids", "choice", "Auto turns AI on. Manual leaves AI off until Activate NPC. Off ignores them.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"], true],
                    ["AutoActivate.Followers", "Followers & Companions", "choice", "Auto turns AI on for active companions. Manual waits for Activate NPC. Off ignores them.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"], true],
                    ["AutoActivate.Ghouls", "Ghouls", "choice", "Auto turns AI on for non-feral ghouls. Manual waits for Activate NPC. Off ignores them.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"], true],
                    ["AutoActivate.Synths", "Synths", "choice", "Auto turns AI on for synthetic NPCs. Manual waits for Activate NPC. Off ignores them.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"], true],
                    ["AutoActivate.SuperMutants", "Super Mutants", "choice", "Auto turns AI on for super mutants. Manual waits for Activate NPC. Off ignores them.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"], true],
                    ["AutoActivate.Robots", "Robots", "choice", "Auto turns AI on for robots (Mr. Handy, Protectrons, Assaultrons). Manual waits for Activate NPC. Off ignores them.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"], true],
                    ["AutoActivate.CreaturesMode", "Creatures", "choice", "Auto turns AI on for wasteland creatures and animals. Manual waits for Activate NPC. Off ignores them.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"], true],
                    ["AutoActivate.ChildrenMode", "Children", "choice", "Auto turns AI on. Manual and Off skip auto-activation while still allowing the Activate NPC key.", 0.0, 2.0, 1.0, ["Auto", "Manual", "Off"]]
                ]
            }
        ],
        "Status": [
            {
                "Initialization": [
                    ["Tools.InitializeSYNTH", "Initialize SYNTH", "action", "Reconnects to the server and resends your current game world data."]
                ]
            }
        ]
    };
    const allMcmRows = Object.values(pages).flatMap(columns => columns.flatMap(column => Object.values(column).flat()));
    const rows = allMcmRows.filter(row => !row[8]);
    const extendedRows = allMcmRows.filter(row => row[8] === true);
    const isExtendedRow = key => extendedRows.some(row => row[0] === key);
    const mcmValueOf = key => isExtendedRow(key) ? confirmed.extended?.[key] : confirmed.values[key];
    // Keep rows in native order for duplicate ownership. Only rearrange the displayed groups.
    const [tools, npc] = pages.Controls;
    const [chat, talk, halt, control, mute, ...extraTools] = tools['Chat & Tools'];
    const [activate, pipVision, ...remaining] = npc['NPC Controls'];
    tools['Chat & Tools'] = [control, chat, talk, mute, pipVision, halt, ...extraTools];
    npc['NPC Controls'] = [activate, ...remaining];

    const byId = id => document.getElementById(id);
    function readPref(key, fallback = null) {
        try {
            const value = window.localStorage.getItem(key);
            return value === null ? fallback : value;
        } catch {
            return fallback;
        }
    }
    function writePref(key, value) {
        try {
            window.localStorage.setItem(key, String(value));
        } catch {
            // Storage unavailable or denied; preference is not persisted.
        }
    }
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
    let keyConflict = null;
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
    // Show keys by their printed names. Escape is display-only; it is never captured.
    const printed = {ShiftLeft: 'Left Shift', ShiftRight: 'Right Shift', ControlLeft: 'Left Ctrl', ControlRight: 'Right Ctrl',
        AltLeft: 'Left Alt', AltRight: 'Right Alt', ArrowUp: 'Up', ArrowDown: 'Down', ArrowLeft: 'Left', ArrowRight: 'Right',
        PageUp: 'Page Up', PageDown: 'Page Down', CapsLock: 'Caps Lock', NumLock: 'Num Lock', ScrollLock: 'Scroll Lock',
        BracketLeft: '[', BracketRight: ']', Semicolon: ';', Quote: "'", Backquote: '`', Backslash: '\\', IntlBackslash: '\\',
        Comma: ',', Period: '.', Slash: '/', Minus: '-', Equal: '=', NumpadEnter: 'Num Enter', NumpadMultiply: 'Num *',
        NumpadSubtract: 'Num -', NumpadAdd: 'Num +', NumpadDivide: 'Num /', NumpadDecimal: 'Num .'};
    const names = new Map([[1, 'Esc'], ...[...scan].map(([code, n]) =>
        [n, printed[code] || code.replace(/^(Key|Digit)/, '').replace(/^Numpad/, 'Num ')])]);
    const keyName = n => n ? names.get(n) || 'Scan ' + n : 'Unbound';

    // All framework bindings and extended hotkeys share conflict checks. Consult only the latest native values.
    function requestKey(key, code) {
        capture = '';
        const ext = isExtendedRow(key);
        if (!code || !key.startsWith('Hotkeys.')) return send(ext ? 'setExt' : 'set', key, code);
        if (mcmValueOf(key) === code) {
            message('Binding unchanged.');
            render();
            return;
        }
        const owner = allMcmRows.find(([id, , kind]) => kind === 'keybind' && id.startsWith('Hotkeys.') &&
            id !== key && mcmValueOf(id) === code);
        if (!owner) return send(ext ? 'setExt' : 'set', key, code);

        showKeyConflict(key, owner, code);
    }

    function showKeyConflict(key, owner, code, fromDefault = false) {
        const target = allMcmRows.find(row => row[0] === key);
        keyConflict = { target, owner, code, fromDefault, visiting: false };
        message('No bindings changed. Press Esc to cancel.');
        render();
        const box = element('div', 'mcm-confirm');
        box.setAttribute('role', 'alertdialog');
        box.setAttribute('aria-labelledby', 'mcm-title');
        box.setAttribute('aria-describedby', 'mcm-question');
        const title = element('h2', '', 'Key Already In Use');
        title.id = 'mcm-title';
        const question = element('span', '', keyName(code) + ' is used by ' + owner[1] +
            '. Go to that binding before assigning it to ' + target[1] + '?');
        question.id = 'mcm-question';
        const actions = element('div', 'mcm-control');
        const visit = element('button', 'button compact', 'Go To Binding');
        const cancel = element('button', 'button secondary compact', 'Cancel');
        visit.onclick = () => {
            keyConflict.visiting = true;
            message('Choose Unbind to clear ' + owner[1] + ', or press Esc to go back.');
            focusBinding(owner);
        };
        cancel.onclick = cancelConflict;
        actions.append(cancel, visit);
        box.append(title, question, actions);
        sections.before(box);
        hideHelp();
        cancel.focus();
    }

    function focusBinding(binding) {
        page = Object.keys(pages).find(name => pages[name].some(column =>
            Object.values(column).some(items => items.includes(binding))));
        render();
        const button = sections.querySelector('[data-setting="' + binding[0] + '"] .mcm-key');
        button.focus();
        button.closest('.mcm-row').scrollIntoView({ block: 'center' });
        hideHelp();
    }

    function cancelConflict() {
        const { target } = keyConflict;
        keyConflict = null;
        message('Key change cancelled.');
        focusBinding(target);
    }

    function message(text, error = false) {
        status.textContent = text;
        status.parentElement.classList.toggle('error', error);
    }

    function timeout() {
        keyConflict = null;
        expired = true;
        pending = null;
        message('No confirmation from SYNTH. Close and reopen Settings.', true);
        render();
    }

    // Serialize edits against the last native readback. Never construct a local success.
    function send(op, setting, value) {
        if (!confirmed || pending || (expired && op !== 'close')) return;
        if (op === 'close' && (profileDirty || catalogDirty())) {
            if (profileSaving || profileUncertain || catalogSaving) return;
            if (catalogDirty() && review?.showModal) return reviewCatalogGlobals();
            if (editorSnapshot && editorDraft.size && !editorConflict && review?.showModal) return reviewProfile();
            message('Save or discard your changes before closing.', true);
            return;
        }
        // A typed number commits on change. Commit it before the close check so Escape cannot drop it.
        const typing = document.activeElement;
        if (op === 'close' && !globalPanel.hidden && typing?.dataset?.control && globalRows.contains(typing)) typing.onchange?.();
        if (op === 'close' && !globalPanel.hidden && (starWork || saving || dirtyGlobals())) {
            if (uncertain) return globalActions();
            if (!starWork && !saving && !waiting && !expired && !recovery && !conflict &&
                snapshot.editable === true && review?.showModal && getComputedStyle(review).getPropertyValue('--review-ready')) {
                return reviewGlobals();
            }
            message(saving ? 'Saving global settings...' : 'Save or discard your changes before closing.', true);
            return;
        }
        if (!keyConflict?.visiting || setting !== keyConflict.owner[0] || (op !== 'set' && op !== 'setExt') || value !== 0) keyConflict = null;
        const { opening, generation, revision } = confirmed;
        const current = document.activeElement;
        const row = current?.closest ? current.closest('[data-setting]') : null;
        restoreFocus = row && { key: row.dataset.setting, index: [...row.querySelectorAll('button,input,select')].indexOf(current) };
        pending = { schema: 1, opening, generation, request: ++request, revision, op };
        if (op === 'close') {
            clearNpcs();
            clearProfiles();
            clearTimeout(globalTimer);
            waiting = 0;
            restoreRefresh = false;
            resetCommon();
            snapshot = null;
            catalogGlobals = null;
            catalogDraft.clear();
            showGlobals();
        }
        if (setting) pending.setting = setting;
        if (op === 'address') pending.value = value;
        if (op === 'server') pending.payload = value;
        if (op === 'set' || op === 'setExt') {
            pending.value = value;
            drafts.set(setting, value);
        }
        capture = '';
        if (op !== 'server') {
            message(op === 'read' ? 'Refreshing...' : op === 'close' ? 'Closing...' : 'Waiting for SYNTH...');
            render();
        }
        timer = setTimeout(timeout, 10000);
        try {
            window.synthMcmCommand(JSON.stringify(pending));
        } catch {
            clearTimeout(timer);
            timeout();
        }
    }

    // Serialized FIFO queue for server catalog proxy requests over the schema:1 bridge.
    const serverQueue = [];
    let serverInFlight = null;
    function pumpServerQueue() {
        if (serverInFlight || !serverQueue.length || !confirmed || pending || expired || retired) return;
        const next = serverQueue.shift();
        serverInFlight = next;
        send('server', '', next.payload);
    }
    function serverRequest(payload) {
        return new Promise((resolve, reject) => {
            if (!confirmed || expired || retired) return reject(new Error('Settings session unavailable.'));
            serverQueue.push({ payload, resolve, reject });
            pumpServerQueue();
        });
    }

    function validSnapshot(data) {
        if (!data.values || Object.keys(data.values).length !== rows.length || !Array.isArray(data.devices) ||
            !data.devices.every(d => d && typeof d.id === 'string' && typeof d.name === 'string')) return false;
        return rows.every(row => {
            const [key, , kind] = row;
            const value = data.values[key];
            if (kind === 'microphone') return typeof value === 'string';
            if (kind === 'toggle' || kind === 'action') return typeof value === 'boolean';
            if (kind === 'keybind') return Number.isInteger(value) && value >= 0 && value <= 255;
            if (kind === 'choice') return Number.isInteger(value) && value >= 0 && value < row[7].length;
            return kind === 'integer' ? Number.isSafeInteger(value) : Number.isFinite(value);
        });
    }

    // Only echo a host challenge after accepting the corresponding native snapshot.
    let retired = false;
    let origin = null;
    window.synthMcmReceive = json => {
        if (retired || pending?.op === 'close') return;
        let data;
        try { data = JSON.parse(json); } catch { return; }
        if (data?.type === 'settings.known.v1') return receiveKnown(data);
        if (data?.type === 'settings.npcs.v1') return receiveNpcs(data);
        if (data?.type === 'settings.npc.v1') return receiveNpcEditor(data);
        if (data?.type === 'settings.profiles.v1') return receiveProfiles(data);
        if (data?.type === 'settings.draft.result.v1') return receiveDraft(data);
        if (data?.type === 'settings.common.result.v1') return receiveCommon(data);
        if (data?.type === 'settings.globals.v1') return receiveGlobals(data);
        if (data?.type === 'mcmProbe') {
            if (![data.opening, data.generation, data.nonce].every(id => typeof id === 'string' && /^\d+$/.test(id))) return;
            if (!origin && !expired && data.revision === '0') origin = data;
            if (origin && data.opening === origin.opening && data.generation === origin.generation &&
                data.revision === (confirmed?.revision ?? '0')) window.synthMcmCommand(json);
            return;
        }
        if (pending?.type === 'settings.utilities.v1') return;
        if (!data || data.schema !== 1 || !['ok', 'error'].includes(data.outcome) ||
            ![data.opening, data.generation, data.revision].every(id => typeof id === 'string' && /^\d+$/.test(id))) return;
        if (!origin || data.opening !== origin.opening || data.generation !== origin.generation ||
            data.revision !== String(Number(confirmed?.revision ?? 0) + 1)) return;
        if (confirmed) {
            if (!pending || data.request !== pending.request) return;
        } else if (expired || data.request !== 0 || data.outcome !== 'ok') return;
        if (data.op === 'server' && pending?.op === 'server') {
            clearTimeout(timer);
            confirmed.revision = data.revision;
            pending = null;
            const job = serverInFlight;
            serverInFlight = null;
            if (job) {
                if (data.outcome === 'ok' && data.serverData && typeof data.serverData === 'object') job.resolve(data.serverData);
                else job.reject(new Error(data.serverData?.error || 'Server catalog unavailable (' + (data.code || 'error') + ').'));
            }
            pumpServerQueue();
            return;
        }
        if (!validSnapshot(data)) return;

        clearTimeout(timer);
        const command = pending;
        pending = null;
        if (!confirmed) {
            if (byId('web-links')) byId('web-links').hidden = data.web !== true;
            scope.hidden = data.knownNpcs !== true;
            npcEditorReady = data.npcEditor === true;
            npcOpenPending = npcEditorReady && data.openNpc === true;
            knownProfiles = !scope.hidden && data.knownProfiles === true && !!profileField?.contains(profileFilter) &&
                getComputedStyle(profileFilter).getPropertyValue('--known-profiles-ready').trim() === '1';
            knownCards = knownProfiles && data.knownCards === true &&
                getComputedStyle(npcGrid).getPropertyValue('--known-cards-ready').trim() === '1';
        }
        confirmed = data;
        // Only an acknowledged explicit Unbind returns to the target. Never replay the captured key.
        if (keyConflict && data.outcome === 'ok' && mcmValueOf(keyConflict.owner[0]) === 0) {
            const { target, owner, fromDefault } = keyConflict;
            drafts.delete(owner[0]);
            keyConflict = restoreFocus = null;
            message(owner[1] + (fromDefault ? ' cleared. Try Default again for ' + target[1] + '.' :
                ' cleared. Select ' + target[1] + ' and press a key.'));
            focusBinding(target);
            return;
        }
        if (keyConflict && mcmValueOf(keyConflict.owner[0]) !== keyConflict.code) {
            // A stale readback can disable Unbind. Keep the changed owner in focus for review.
            restoreFocus = { key: keyConflict.owner[0], index: 0 };
            keyConflict = null;
        }
        if (command?.op === 'address') {
            // The Server Address card shows the native answer under its field and keeps the typing on failure.
            const notice = typeof data.addressNotice === 'string' && data.addressNotice.length <= 200 ? data.addressNotice : '';
            const saved = data.outcome === 'ok';
            if (saved) addressDraft = null;
            // Save disables once the field matches, so focus returns to the field.
            restoreFocus = { key: 'Server.BaseUrl', index: 0 };
            addressNote = { text: notice || (saved ? 'Server address saved.' : 'SYNTH could not save the address (' + data.code + ').'), error: !saved };
            message(saved ? 'Changes save automatically.' : 'Server address not saved.', !saved);
        } else if (data.outcome === 'error') {
            if ((command?.op === 'default' || command?.op === 'defaultExt') && command.setting?.startsWith('Hotkeys.') && data.code === 'conflict') {
                const hint = data.defaultConflict;
                if (page === 'Controls' && Number.isInteger(hint?.scan) && hint.scan > 0 && mcmValueOf(command.setting) !== hint.scan) {
                    const owners = allMcmRows.filter(([id, , kind]) => kind === 'keybind' && id.startsWith('Hotkeys.') &&
                        mcmValueOf(id) === hint.scan);
                    if (owners.length === 1 && owners[0][0] === hint.owner) {
                        restoreFocus = null;
                        return showKeyConflict(command.setting, owners[0], hint.scan, true);
                    }
                }
                message('The default key is already in use. Free it in Controls or your hotkey manager, then try Default again. You can also choose another key.', true);
            } else {
                message('SYNTH could not confirm the request (' + data.code + '). Showing native values.', true);
            }
        } else {
            if (command?.setting) drafts.delete(command.setting);
            message(command?.op === 'run' ? 'Request recorded. Completion is not reported here.' :
                'Changes save automatically.');
        }
        render();
        pumpServerQueue();
        // Opened from the wheel Profile slot: show the menu target in the NPC editor without overwriting saved tab.
        // Otherwise default to Global Settings when connected (falling back to SYNTH MCM when offline).
        if (!command && npcOpenPending) selectPanel(npcTab, false);
        else if (!command) {
            const savedPage = readPref('synth_settings_tab', '');
            const savedTab = savedPage ? panelTabs.find(tab => tab.dataset.page === savedPage && !tab.disabled) : null;
            const desiredTab = savedTab && (savedTab === localTab || data.connected === true)
                ? savedTab
                : (data.connected === true && !globalsTab.disabled ? globalsTab : localTab);
            if (byId(desiredTab.getAttribute('aria-controls')).hidden) {
                selectPanel(desiredTab, false);
            } else if (desiredTab === globalsTab) {
                requestGlobals();
            }
        }
        if (document.activeElement === document.body) {
            if (!command) (panelTabs.find(tab => tab.classList.contains('active')) || localTab).focus();
            else if (command.op === 'read') refresh.focus({ preventScroll: true });
        }
        if (restoreFocus && document.activeElement === document.body) {
            const row = sections.querySelector('[data-setting="' + restoreFocus.key + '"]');
            row?.querySelectorAll('button,input,select')[restoreFocus.index]?.focus({ preventScroll: true });
        }
        if (keyConflict) hideHelp();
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

    // True when an open dialog or confirmation that does not hold the control covers the page.
    function coveredByDialog(control) {
        const dialogs = document.querySelectorAll('[role="dialog"], [role="alertdialog"], dialog[open], .mcm-confirm');
        return Array.prototype.some.call(dialogs, dialog =>
            !dialog.contains(control) && !dialog.hidden && dialog.getClientRects().length > 0);
    }

    // Keep the popup outside the scrolling grid and prefer space clear of other controls.
    function placeHelp() {
        if (!helpRow) return;
        if (!helpRow.isConnected || coveredByDialog(helpRow)) return hideHelp();
        const box = helpRow.getBoundingClientRect();
        const container = helpRow.closest('.page') || byId('settings-shell');
        const bounds = container.getBoundingClientRect();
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
            const row = event.target?.closest?.('.mcm-row[data-help], .global-setting-row[data-help], .override-field[data-help]');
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
    // Hide the tip without waiting for a pointer move if a dialog opens or its row unmounts.
    if (typeof MutationObserver === 'function' && document.body) {
        new MutationObserver(records => {
            if (!helpRow) return;
            if (records.some(record => !helpTip.contains(record.target))) placeHelp();
        }).observe(document.body, {
            subtree: true,
            childList: true,
            attributes: true,
            attributeFilter: ['hidden', 'class', 'open']
        });
    }

    // Game units per metre for distance sliders; stored values stay in game units.
    const UNITS_PER_METRE = 70;

    // Keep native precision for off-grid values, including fractional readbacks.
    function numberText(key, kind, value) {
        if (key.startsWith('Distance.') || key.endsWith('HearingDistance') || key === 'Seat.SearchRadius') return Math.round(value / UNITS_PER_METRE) + ' m';
        const text = kind === 'decimal' && Number.isInteger(value) ? value.toFixed(1) : String(value);
        if (key === 'Seat.DurationGameHours') return text + ' h';
        if (key === 'Menu.UiScale' || key.endsWith('Percent') || key.endsWith('VoiceVolume')) return text + '%';
        if (key.endsWith('Ms')) return text + ' ms';
        if (key.endsWith('Minutes')) return text + ' min';
        if (key.endsWith('Seconds') || key === 'Behavior.AIResponseTimeout' ||
            key === 'Rechat.EndConversationCooldown') return text + ' s';
        return text;
    }

    function rowControl([key, label, kind, help, min, max, step, choices, isExt]) {
        const value = isExt ? (confirmed.extended?.[key] ?? (kind === 'toggle' ? false : (min ?? 0))) : confirmed.values[key];
        const row = element('div', 'field mcm-row');
        row.dataset.help = help;
        row.dataset.setting = key;
        const caption = element('span', '', label);
        const line = element('div', 'mcm-control');
        row.append(caption, line);
        const locked = expired || !!pending;
        const set = next => send(isExt ? 'setExt' : 'set', key, next);
        const resetDefault = () => send(isExt ? 'defaultExt' : 'default', key);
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
            const bind = button(listening ? 'Press a key. Esc to cancel.' : keyName(value), () => {
                if (keyConflict) message('Key change cancelled.');
                keyConflict = null;
                capture = listening ? '' : key;
                render();
            });
            bind.classList.add('mcm-key');
            bind.classList.toggle('capturing', listening);
            button('Unbind', () => set(0), !value).classList.add('mcm-unbind');
        } else if (kind === 'action') {
            button(value ? 'Requested' : label, () => send('run', key), value);
        } else {
            const control = element(kind === 'microphone' || kind === 'choice' ? 'select' : 'input', '');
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
            } else if (kind === 'choice') {
                choices.forEach((name, index) => control.add(new Option(name, String(index))));
                control.value = String(value);
                control.onchange = () => set(Number(control.value));
                line.append(control);
            } else {
                const output = element('output', 'mcm-value', numberText(key, kind, value));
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
                    output.textContent = numberText(key, kind, control.valueAsNumber);
                };
                control.onchange = () => set(control.valueAsNumber);
                line.append(control, output);
            }
        }
        if (kind !== 'action') button('Default', resetDefault).classList.add('mcm-default');
        if (keyConflict?.visiting && keyConflict.owner[0] === key) button('Back', cancelConflict);
        if (drafts.has(key)) {
            const draft = drafts.get(key);
            const text = kind === 'keybind' ? keyName(draft) : kind === 'microphone' ?
                confirmed.devices.find(d => d.id === draft)?.name || 'Disconnected device' : kind === 'choice' ? choices[draft] :
                typeof draft === 'number' ? numberText(key, kind, draft) : typeof draft === 'boolean' ? (draft ? 'On' : 'Off') : String(draft);
            row.append(element('small', '', 'Unconfirmed change: ' + text));
        }
        return row;
    }

    // Status metadata is optional and never participates in the editable settings catalog.
    function sessionStatusCard() {
        const sample = confirmed.status;
        const refreshed = sample?.asOf === 'refresh';
        const valid = refreshed || sample?.asOf === 'opening';
        const rawBuild = valid && typeof sample.build === 'string' && /^[!-~]{1,96}$/.test(sample.build) &&
            sample.build !== 'unknown' ? sample.build.replace(/^Mod\s+/i, '').replace(/^(\d+\.\d+\.\d+)\.0$/, '$1') : 'Unknown';
        const session = valid ? sample.session : null;
        const readiness = session === 'ready' ? 'Ready' : session === 'not_ready' ? 'Not Ready' : 'Unknown';
        const card = element('section', 'settings-section');
        card.append(element('h2', '', 'Plugin & Server'));
        for (const [label, value, help, note] of [
            ['SYNTH Plugin', rawBuild, 'The SYNTH plugin version you are running.'],
            ['SYNTH Session', readiness, 'Whether SYNTH is ready in this game session.']
        ]) {
            const row = element('div', 'field mcm-row');
            row.dataset.help = help;
            const statusClass = 'mcm-status-value' + (/^(Not |Unknown$)/.test(value) ? ' off' : '');
            row.append(element('span', '', label), element('strong', statusClass, value));
            if (note) row.append(element('small', '', note));
            card.append(row);
        }
        return card;
    }

    // Server Address card: the title page's address check and write, with Save and Default buttons.
    const DEFAULT_SERVER_ADDRESS = 'http://127.0.0.1:8110/synth/';
    let addressDraft = null, addressNote = null;
    function serverAddressCard() {
        const stored = typeof confirmed.status?.server === 'string' ? confirmed.status.server : '';
        const card = element('section', 'settings-section');
        const row = element('div', 'field mcm-row');
        row.dataset.setting = 'Server.BaseUrl';
        row.dataset.help = 'Address of your SYNTH server. Default is ' + DEFAULT_SERVER_ADDRESS + '. Press Save after typing.';
        const line = element('div', 'mcm-control');
        const input = element('input', 'mcm-address');
        input.type = 'text';
        input.maxLength = 512;
        input.spellcheck = false;
        input.placeholder = DEFAULT_SERVER_ADDRESS;
        input.setAttribute('aria-label', 'Server Address');
        input.value = addressDraft ?? stored;
        // Typing is held while a save is pending, so nothing typed during the round trip is lost.
        input.readOnly = !!pending;
        const save = element('button', 'button secondary compact', 'Save');
        const resetDefault = element('button', 'button secondary compact', 'Default');
        const ready = () => !expired && !pending && input.value.trim() !== '' && input.value.trim() !== stored;
        const canReset = () => !expired && !pending && (stored !== DEFAULT_SERVER_ADDRESS || input.value.trim() !== DEFAULT_SERVER_ADDRESS);
        save.disabled = !ready();
        resetDefault.disabled = !canReset();
        input.oninput = () => {
            addressDraft = input.value;
            addressNote = null;
            save.disabled = !ready();
            resetDefault.disabled = !canReset();
        };
        const submit = () => { if (ready()) send('address', '', input.value.trim()); };
        input.onkeydown = event => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            submit();
        };
        save.onclick = submit;
        resetDefault.onclick = () => {
            if (!canReset() || review.open) return;
            const titleEl = byId('review-title');
            const summaryEl = byId('review-summary');
            const listEl = review.querySelector('.review-list');
            const moreEl = byId('review-more');
            const keepBtn = byId('review-keep');
            const discardBtn = byId('review-discard');
            const prevTitle = titleEl.textContent;
            const prevKeep = keepBtn.textContent;
            const prevDiscard = discardBtn.textContent;
            const restore = () => {
                titleEl.textContent = prevTitle;
                keepBtn.textContent = prevKeep;
                discardBtn.textContent = prevDiscard;
                if (listEl) listEl.hidden = false;
            };
            titleEl.textContent = 'Reset Address?';
            summaryEl.textContent = 'Set Server back to ' + DEFAULT_SERVER_ADDRESS + '?';
            if (listEl) listEl.hidden = true;
            if (moreEl) moreEl.hidden = true;
            keepBtn.textContent = 'Cancel';
            discardBtn.textContent = 'Use Default';
            keepBtn.onclick = () => {
                review.close();
                restore();
            };
            discardBtn.onclick = () => {
                if (!review.open) return;
                review.close();
                restore();
                if (!canReset()) return;
                addressDraft = DEFAULT_SERVER_ADDRESS;
                input.value = DEFAULT_SERVER_ADDRESS;
                addressNote = null;
                if (stored !== DEFAULT_SERVER_ADDRESS) send('address', '', DEFAULT_SERVER_ADDRESS);
                else {
                    save.disabled = !ready();
                    resetDefault.disabled = !canReset();
                }
            };
            review.addEventListener('close', restore, { once: true });
            hideHelp();
            review.showModal();
            keepBtn.focus();
        };
        line.append(input, save, resetDefault);
        row.append(element('span', '', 'Server'), line);
        if (addressNote) row.append(element('small', addressNote.error ? 'mcm-address-note error' : 'mcm-address-note', addressNote.text));
        card.append(element('h2', '', 'Server Address'), row);
        return card;
    }

    // Navigation retires the editor. Leave unconfirmed values intact until the player agrees.
    function catalogCard() {
        const card = element('section', 'settings-section');
        const row = element('div', 'field mcm-row');
        const open = element('button', 'button secondary compact', 'Open Utilities');
        open.id = 'open-utilities';
        row.dataset.help = 'Sends game voice samples to your server or stops a running import.';
        row.append(element('span', '', 'Game Voices'), open);
        card.append(element('h2', '', 'Send Game Data'), row);
        open.disabled = expired || !!pending;
        function leave(event) {
            if (!event.isTrusted || !event.currentTarget.isConnected || !document.hasFocus() ||
                retired || expired || pending || capture || keyConflict || page !== 'Status' ||
                byId('mcm-page').hidden || profileDirty || profileSaving || saving || dirtyGlobals() ||
                starWork || waiting || npcPending || awaitingProfile || origin?.utilities !== true) return;
            if (drafts.size && event.currentTarget === open) {
                const box = element('div', 'mcm-confirm');
                box.setAttribute('role', 'alertdialog');
                box.setAttribute('aria-labelledby', 'utilities-title');
                box.setAttribute('aria-describedby', 'utilities-question');
                const title = element('h2', '', 'Discard Unconfirmed Changes?');
                title.id = 'utilities-title';
                const actions = element('div', 'mcm-control');
                const discard = element('button', 'button compact', 'Discard And Open');
                const cancel = element('button', 'button secondary compact', 'Keep Editing');
                discard.onclick = leave;
                cancel.id = 'cancel-utilities';
                cancel.onclick = () => {
                    box.remove();
                    open.disabled = false;
                    open.focus();
                };
                actions.append(cancel, discard);
                const question = element('span', '', 'Discard unconfirmed local changes and open Utilities?');
                question.id = 'utilities-question';
                box.append(title, question, actions);
                open.disabled = true;
                card.append(box);
                hideHelp();
                cancel.focus();
                return;
            }
            const { opening, generation, revision } = confirmed;
            pending = { type: 'settings.utilities.v1', opening, generation, revision };
            message('Opening Utilities...');
            render();
            timer = setTimeout(timeout, 10000);
            try {
                window.synthMcmCommand(JSON.stringify(pending));
            } catch {
                clearTimeout(timer);
                timeout();
            }
        }
        open.onclick = leave;
        return card;
    }

    // Send All Factions card on the MCM Status sub-tab with confirmation and progress feedback.
    const factionSync = { waiting: false, label: '', note: '', kind: '' };
    function factionsCard() {
        const card = element('section', 'settings-section');
        card.append(element('h2', '', 'Factions'));
        const row = element('div', 'field mcm-row');
        row.dataset.help = 'Synchronizes Fallout 4 factions with the SYNTH server. Use after installing mods that add factions.';
        const line = element('div', 'mcm-control');
        const sendBtn = element('button', 'button secondary compact', factionSync.label || 'Send');
        sendBtn.id = 'mcm-send-factions';
        sendBtn.type = 'button';
        sendBtn.disabled = expired || !!pending || factionSync.waiting;
        sendBtn.onclick = () => {
            if (factionSync.waiting || expired || !!pending) return;
            document.querySelector('.mcm-confirm')?.remove();
            const box = element('div', 'mcm-confirm');
            box.setAttribute('role', 'alertdialog');
            box.setAttribute('aria-labelledby', 'factions-confirm-title');
            box.setAttribute('aria-describedby', 'factions-confirm-text');
            const title = element('h2', '', 'Send All Factions?');
            title.id = 'factions-confirm-title';
            const text = element('span', '', 'Send all Fallout 4 factions to the SYNTH server? Stay on this page until it finishes.');
            text.id = 'factions-confirm-text';
            const actions = element('div', 'mcm-control');
            const cancel = element('button', 'button secondary compact', 'Cancel');
            cancel.id = 'cancel-utilities';
            cancel.type = 'button';
            cancel.onclick = () => { box.remove(); sendBtn.focus(); };
            const confirmBtn = element('button', 'button compact', 'Send');
            confirmBtn.type = 'button';
            confirmBtn.onclick = () => {
                box.remove();
                factionSync.waiting = true;
                factionSync.label = 'Syncing...';
                factionSync.note = 'Checking Fallout 4 faction catalog...';
                factionSync.kind = '';
                render();
                serverRequest({ op: 'factions.sync' }).then(result => {
                    factionSync.waiting = false;
                    factionSync.label = result.done ? 'Done' : 'Failed';
                    factionSync.note = result.message || (result.done ? 'Factions synced.' : 'Faction sync failed.');
                    factionSync.kind = result.done ? 'ok' : 'error';
                    render();
                }).catch(err => {
                    factionSync.waiting = false;
                    factionSync.label = 'Failed';
                    factionSync.note = err?.message || 'Factions could not be synced. Check the SYNTH server and try again.';
                    factionSync.kind = 'error';
                    render();
                });
            };
            actions.append(cancel, confirmBtn);
            box.append(title, text, actions);
            sections.before(box);
            hideHelp();
            cancel.focus();
        };
        line.append(sendBtn);
        row.append(element('span', '', 'Send All Factions'), line);
        if (factionSync.note) {
            row.append(element('p', 'mcm-field-note' + (factionSync.kind ? ' ' + factionSync.kind : ''), factionSync.note));
        }
        card.append(row);
        return card;
    }

    function render() {
        document.querySelector('.mcm-confirm')?.remove();
        hideHelp();
        const focus = document.activeElement;
        const previous = focus?.closest ? focus.closest('[data-setting]') : null;
        const index = previous ? [...previous.querySelectorAll('button,input,select')].indexOf(focus) : -1;
        npcTab.disabled = profilesTab.disabled = globalsTab.disabled = !confirmed || expired || !!pending || !!capture;
        refresh.disabled = !confirmed || expired || !!pending;
        close.disabled = !confirmed || !!pending;
        for (const tab of tabs.children) {
            tab.disabled = !!pending && !!keyConflict;
            const active = tab.textContent === page;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-selected', String(active));
        }
        sections.replaceChildren();
        if (!confirmed) return;
        if (page === 'Status') {
            const opening = element('div', 'mcm-column');
            opening.append(sessionStatusCard(), factionsCard());
            if (origin?.utilities === true) opening.append(catalogCard());
            sections.append(opening);
            // Keep the Server Address card in its own column beside Status.
            if (typeof confirmed.status?.server === 'string') {
                const address = element('div', 'mcm-column');
                address.append(serverAddressCard());
                sections.append(address);
            }
        }
        for (const column of pages[page]) {
            const holder = element('div', 'mcm-column');
            if (page === 'Voice & Audio') holder.classList.add('mcm-voice');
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
            if (keyConflict) message('Key change cancelled.');
            keyConflict = null;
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
    // Keep the local controls mounted, including unconfirmed drafts and the selected subpage.
    const globalsTab = byId('tab-globals'), localTab = byId('tab-mcm');
    const globalPanel = byId('globals-page'), globalRows = byId('global-rows');
    const globalTabsHost = byId('global-tabs'), globalsSaveNote = byId('globals-save-note');
    const search = byId('global-search'), lifeTab = byId('global-life');
    const commonTab = byId('global-common'), chatTab = byId('global-chat'), contextTab = byId('global-context');
    // The fallback group tabs when offline. Common holds starred settings.
    const groupTabs = [chatTab, contextTab, lifeTab];
    let common = false, groupTab = chatTab;

    // Dynamic server catalog state (used whenever POST /api/v1/settings/catalog is reachable).
    const GROUP_ORDER = ['common', 'chat', 'context', 'background_life', 'speech_audio', 'vision', 'narrator', 'gameplay', 'connectors', 'general'];
    const GROUP_LABELS = {
        common: 'Common', chat: 'Chat', context: 'Context', background_life: 'Background Life',
        speech_audio: 'Speech & Audio', vision: 'PipVision', narrator: 'Narrator',
        gameplay: 'Gameplay', connectors: 'Connectors', general: 'General'
    };
    let catalogGlobals = null; // { settings, connectors, favorites, editable }
    let catalogGroup = 'common';
    let catalogSaving = false;
    let catalogLoading = false;
    const catalogDraft = new Map(); // key -> value | { clear: true }
    const catalogDirty = () => !!catalogGlobals && catalogDraft.size > 0;
    const sameSettingVal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
    const defaultText = val => val === true ? 'On' : val === false ? 'Off' : (val === null || val === undefined || val === '') ? 'Default' : String(val);
    const switches = {
        BGL_ENABLED: 'Background Life', BGL_AUTO_ENROLL: 'Automatic Roster',
        BGL_ENCOUNTERS: 'Encounters', BGL_LIFE_ENABLED: 'Inner Life',
        BGL_LIFE_LETTERS: 'Companion Letters', BGL_CONVERSATIONS: 'Conversations',
        BGL_DRIVE: 'Drive Mode', BGL_ECONOMY: 'Caps Economy'
    };
    // Chat and Context settings after the switches, in the host's fixed order (NativeGlobals.h globalSettings).
    // Same keys and ranges as the web Settings page. Cards keep the order of their first setting.
    const flagSetting = (key, tab, card, label) => ({ key, tab, card, label, kind: 'flag' });
    const numberSetting = (key, tab, card, label, min, max) => ({ key, tab, card, label, kind: 'number', min, max });
    const globalSettings = [
        { key: 'RECHAT_MODE', tab: chatTab, card: 'Rechat', label: 'Rechat Mode', kind: 'choice',
            options: [['tight', 'Tight'], ['conversational', 'Conversational'], ['group', 'Group'], ['random', 'Random']] },
        flagSetting('ENFORCE_STRICT_RECHAT_RESPONSE', chatTab, 'Rechat', 'Strict Rechat Targeting'),
        flagSetting('COMPACT_NPC_CONTEXT_HISTORY', chatTab, 'Prompt', 'Compact NPC Context History'),
        flagSetting('SHORT_TERM_MEMORY_IN_COMPACT_CHAT', chatTab, 'Prompt', 'Short-Term Memory (Compact)'),
        flagSetting('PROMPT_HEAD_MARKDOWN_ENABLED', chatTab, 'Prompt', 'Markdown Prompt Headings'),
        numberSetting('RPG_COMMENTS_PARTY_CHANCE', chatTab, 'Unprompted Speech', 'Party Comment Chance (%)', 0, 100),
        flagSetting('GROUND_ITEMS_DESCRIPTIONS_ONLY', contextTab, 'Surroundings', 'Ground Items With Descriptions Only'),
        flagSetting('INVENTORY_ITEMS_DESCRIPTIONS_ONLY', contextTab, 'Surroundings', 'Inventory Items With Descriptions Only'),
        flagSetting('ITEM_AUTO_DESCRIPTIONS_ENABLED', contextTab, 'Surroundings', 'Automatic Item Descriptions'),
        numberSetting('ITEM_AUTO_DESCRIPTIONS_PER_HOUR', contextTab, 'Surroundings', 'Item Descriptions Per Hour', 1, 120),
        flagSetting('HIDE_AMBIENT_COMBAT', contextTab, 'Surroundings', 'Hide Ambient Combat'),
        flagSetting('POWER_AWARENESS_ENABLED', contextTab, 'Awareness', 'Power Awareness'),
        flagSetting('CONDITION_CONTEXT_ENABLED', contextTab, 'Awareness', 'Condition Awareness'),
        flagSetting('NPC_PERCEPTION_ENABLED', contextTab, 'Awareness', 'NPC Perception'),
        flagSetting('PROMPT_TIMESTAMP', contextTab, 'Awareness', 'Rough Timestamps'),
        flagSetting('NPC_DRUNK_ENABLED', contextTab, 'Drunk NPCs', 'Drunk NPCs'),
        numberSetting('NPC_DRUNK_DRINKS', contextTab, 'Drunk NPCs', 'Drinks To Get Drunk', 1, 20),
        numberSetting('NPC_DRUNK_WINDOW_HOURS', contextTab, 'Drunk NPCs', 'Drinking Window (Game Hours)', 1, 24),
        numberSetting('NPC_DRUNK_DURATION_HOURS', contextTab, 'Drunk NPCs', 'Drunk Duration (Game Hours)', 1, 24),
        flagSetting('NPC_DRUNK_VOICE', contextTab, 'Drunk NPCs', 'Drunk Voice'),
        flagSetting('NPC_DRUNK_STUMBLE', contextTab, 'Drunk NPCs', 'Drunk Stumble'),
        flagSetting('SHORTER_NEARBY_ITEM_LIST', contextTab, 'Surroundings', 'Shorter Nearby Item List'),
        { key: 'REPLY_LANGUAGE', tab: chatTab, card: 'Conversations', label: 'Reply Language', kind: 'choice',
            options: [['auto', 'Automatic'], ['en', 'English'], ['de', 'German'], ['es', 'Spanish'],
                ['fr', 'French'], ['ja', 'Japanese'], ['it', 'Italian'], ['pt', 'Portuguese'],
                ['pl', 'Polish'], ['ru', 'Russian'], ['zh', 'Chinese (Mandarin)'], ['ko', 'Korean']] },
        numberSetting('RECHAT_P', chatTab, 'Rechat', 'Follow-Up Chance (%)', 0, 100),
        numberSetting('RECHAT_H', chatTab, 'Rechat', 'Follow-Up Rounds', 0, 10),
        flagSetting('CONVERSATIONS_BACKGROUND', chatTab, 'Conversations', 'Background Conversations'),
        numberSetting('RPG_COMMENTS_MAX_PER_10_MINUTES', chatTab, 'Unprompted Speech', 'Unprompted Line Limit', 0, 60),
        numberSetting('RPG_COMMENTS_COMPANION_CHANCE', chatTab, 'Unprompted Speech', 'After-Fight Comments (%)', 0, 100),
        numberSetting('BORED_EVENT', chatTab, 'Conversations', 'Bored Chatter Chance (%)', 0, 100),
        { key: 'SPEECH_OPEN_MIC', tab: chatTab, card: 'Open Mic', label: 'Open Mic', kind: 'choice',
            options: [['game', 'Game Setting'], ['on', 'On'], ['off', 'Off']] },
        { key: 'SPEECH_OPEN_MIC_NPC_POLICY', tab: chatTab, card: 'Open Mic', label: 'While NPCs Speak', kind: 'choice',
            options: [['interrupt', 'Interrupt NPCs When I Speak'], ['ignore', 'Ignore My Voice While NPCs Speak']] },
        flagSetting('SPEECH_OPEN_MIC_COMBAT_PAUSE', chatTab, 'Open Mic', 'Pause In Combat'),
        flagSetting('VISION_BACKGROUND_PLACES', contextTab, 'PipVision', 'Background Place Pictures'),
        flagSetting('VISION_BACKGROUND_NPCS', contextTab, 'PipVision', 'Background NPC Pictures')
    ];
    const labels = { ...switches, ...Object.fromEntries(globalSettings.map(setting => [setting.key, setting.label])) };
    const webSettingLabels = {
        CHAT_MODE: 'Chat Mode',
        PLAYER_TTS: 'Speak My Lines',
        PLAYER_VOICE_ID: 'Player Voice ID',
        PLAYER_RESPEECH: 'Respeech',
        PLAYER_MENU_VOICE: 'Voice My Dialogue Choices',
        NARRATOR_INLINE_NARRATION_MODE: 'Inline Narration Mode',
        NARRATOR_REMOVE_ASTERISKS_FROM_NPC_OUTPUT: 'Remove Asterisks From NPC Output',
        NARRATOR_PRESERVE_ASTERISKS_IN_CONTEXT: 'Preserve Asterisks In Context',
        NARRATOR_REMOVE_ASTERISKS_FROM_PLAYER_INPUT: 'Remove Asterisks From Player Input',
        NARRATOR_REMOVE_PLAYER_AUTOCHAT_ASTERISKS: 'Remove Player Autochat Asterisks',
        DEFAULT_PROFILE_VOICE: 'Default Profile Voice',
        BGL_LIFE_CONNECTOR: 'Background Life Model',
        CORE_CONNECTOR_MEDIUMTERM: 'Recollections Model',
        BGL_ENCOUNTER_PARTICIPATE: 'Combat Participation',
        BGL_ENCOUNTER_INITIATE: 'Initiate Combat',
        BGL_ENCOUNTER_LETHAL: 'Lethal Outcomes',
        BGL_ENCOUNTER_LOOT: 'Loot Encounters'
    };
    const validFavoriteKey = key => typeof key === 'string' && key.length > 0 && key.length <= 64 &&
        /^[A-Z][A-Z0-9_]*(?:@[A-Z][A-Z0-9_]*)*$/.test(key);
    const validFavoriteKeys = list => Array.isArray(list) && list.length <= 60 &&
        list.every(validFavoriteKey) && new Set(list).size === list.length;
    function webSettingLabel(key) {
        if (webSettingLabels[key]) return webSettingLabels[key];
        return key.replace(/@/g, ' ').replace(/_/g, ' ').toLowerCase()
            .replace(/(^|\s)[a-z]/g, match => match.toUpperCase())
            .replace(/\bNpc(s?)\b/g, 'NPC$1').replace(/\bTts\b/g, 'TTS')
            .replace(/\bStt\b/g, 'STT').replace(/\bItt\b/g, 'ITT')
            .replace(/\bRpg\b/g, 'RPG').replace(/\bBgl\b/g, 'Background Life')
            .replace(/\bAi\b/g, 'AI').replace(/\bLlm\b/g, 'LLM')
            .replace(/\bId\b/g, 'ID').replace(/\bMs\b/g, 'ms');
    }
    function webSettingDestination(key) {
        if (key === 'CHAT_MODE') return 'models';
        if (key.startsWith('NARRATOR_')) return 'narrators';
        if (key === 'DEFAULT_PROFILE_VOICE') return 'profiles';
        return 'settings';
    }
    let restoreRefresh = false;
    let snapshot, globalTimer, localMessage, waiting = 0, globalRequest = 0;

    const saveGlobals = byId('globals-save'), discardGlobals = byId('globals-discard');
    const keys = Object.keys(switches);
    const allKeys = keys.concat(globalSettings.map(setting => setting.key));
    let draft, saving = false, uncertain = false;

    // Use the existing Settings listener only after the host acknowledges draft support.
    let port, unconfirmedBits, starWork, starTimer, starFocus, ticket, display = 0, lastDisplay = 0;
    let commonMode = 'positions-v1';
    let recovery = false, conflict = false, discardOnRead = false;
    // The host draft code: eight switch digits, then ":" and one token per setting (0 or 1, the number or the option index).
    const bits = values => keys.map(key => values[key] ? '1' : '0').join('') + globalSettings.map(setting => ':' +
        (setting.kind === 'flag' ? (values[setting.key] ? 1 : 0) : setting.kind === 'number' ? values[setting.key]
            : setting.options.findIndex(([value]) => value === values[setting.key]))).join('');
    const validValue = (setting, value) => setting.kind === 'flag' ? typeof value === 'boolean'
        : setting.kind === 'number' ? Number.isSafeInteger(value) && value >= setting.min && value <= setting.max
            : setting.options.some(([option]) => option === value);
    const shownValue = (key, value) => typeof value === 'boolean' ? (value ? 'On' : 'Off')
        : globalSettings.find(setting => setting.key === key).options?.find(([option]) => option === value)?.[1] ?? String(value);

    // The values of a host draft code, or null when it is malformed or out of range.
    function fromCode(code) {
        const parts = typeof code === 'string' ? code.split(':') : [];
        if (parts.length !== globalSettings.length + 1 || !/^[01]{8}$/.test(parts[0])) return null;
        const values = Object.fromEntries(keys.map((key, index) => [key, parts[0][index] === '1']));
        for (const [index, setting] of globalSettings.entries()) {
            if (!/^(0|[1-9][0-9]{0,2})$/.test(parts[index + 1])) return null;
            const token = Number(parts[index + 1]);
            const value = setting.kind === 'flag' ? (token < 2 ? token === 1 : null)
                : setting.kind === 'number' ? token : setting.options[token]?.[0];
            if (!validValue(setting, value)) return null;
            values[setting.key] = value;
        }
        return values;
    }
    const positive = value => Number.isSafeInteger(value) && value > 0;

    function resetCommon() {
        clearTimeout(starTimer);
        port = unconfirmedBits = starWork = starFocus = null;
        ticket = display = 0;
        commonMode = 'positions-v1';
        recovery = conflict = discardOnRead = false;
    }

    // Share one pending slot with Common. The listener only queues bytes.
    function queueDraft(values, action, focusKey) {
        if (!port || waiting || starWork || recovery || uncertain || retired || expired || globalPanel.hidden) return;
        const { opening, generation, request: base, draftSequence } = snapshot;
        const command = { type: 'settings.draft.v1', opening, generation, base,
            sequence: draftSequence + 1, bits: bits(values), action };
        starWork = { ...command, values, focusKey, deadline: performance.now() + 10000 };
        showGlobals();
        starTimer = setTimeout(() => receiveDraft(command), 10000);
        try { window.synthMcmCommand(JSON.stringify(command)); }
        catch { receiveDraft(command); }
    }

    function receiveDraft(data) {
        const work = starWork;
        if (work?.type !== 'settings.draft.v1' || globalPanel.hidden || retired || expired ||
            !['opening', 'generation', 'base', 'sequence'].every(id => data[id] === work[id])) return;
        clearTimeout(starTimer);
        starWork = null;
        conflict = false;
        const closing = closeAfterDiscard && work.action === 'discard';
        closeAfterDiscard = false;
        if (performance.now() >= work.deadline || data.ok !== true || data.bits !== work.bits || Object.keys(data).length !== 7) {
            // A recovery read can confirm either the old draft or this exact edit.
            unconfirmedBits = work.bits;
            recovery = true;
            display = 0;
            showGlobals();
            refresh.focus();
            return;
        }
        snapshot.draftSequence = work.sequence;
        draft = work.values;
        if (closing && !dirtyGlobals()) return send('close');
        if (ticket && !display) {
            globalsTab.focus();
            return requestCommon();
        }
        showGlobals();
        if (document.activeElement === document.body) {
            const target = [...globalRows.querySelectorAll('[data-control]')].find(control =>
                control.getClientRects().length && (!work.focusKey || control.dataset.control === work.focusKey));
            (target || search).focus({ preventScroll: true });
        }
    }

    function requestCommon(target, favorite) {
        const isChange = target !== undefined && target !== null && target !== 0;
        if (!port || waiting || starWork || retired || expired || globalPanel.hidden || recovery || (conflict && !snapshot.reconcile) ||
            (isChange && !display) || !positive(ticket)) return;
        const { opening, generation, request: base } = snapshot;
        const isV2 = commonMode === 'keys-v2';
        const command = {
            type: isChange ? (isV2 ? 'settings.common.set.v2' : 'settings.common.set.v1') : 'settings.common.read.v1',
            opening, generation, base, ticket: ticket++
        };
        if (isChange) {
            if (isV2) Object.assign(command, { display, key: target, favorite });
            else Object.assign(command, { display, position: target, favorite });
        }
        display = 0;
        starWork = command;
        showGlobals();
        starTimer = setTimeout(() => receiveCommon(command), 10000);
        try { window.synthMcmCommand(JSON.stringify(command)); }
        catch { receiveCommon(command); }
    }

    function receiveCommon(data) {
        const work = starWork;
        if (!work || work.type === 'settings.draft.v1' || globalPanel.hidden || retired || expired ||
            !['opening', 'generation', 'base', 'ticket'].every(id => data[id] === work[id])) return;
        clearTimeout(starTimer);
        starWork = null;
        const isChange = Boolean(work.key || work.position);
        const isV2 = commonMode === 'keys-v2';
        const validV2 = isV2 && data.ok === true && Object.keys(data).length === 8 && validFavoriteKeys(data.keys) &&
            (isChange ? data.display === 0 : positive(data.display) && data.display > lastDisplay);
        const order = data.positions;
        const validV1 = !isV2 && data.ok === true && Object.keys(data).length === 8 && typeof order === 'string' &&
            /^[1-8]{0,8}$/.test(order) && new Set(order).size === order.length &&
            (isChange ? data.display === 0 : positive(data.display) && data.display > lastDisplay);
        if (validV2 || validV1) {
            snapshot.favorites = validV2 ? [...data.keys] : [...order].map(n => keys[n - 1]);
            if (isChange) return requestCommon();
            display = lastDisplay = data.display;
            if (discardOnRead) {
                discardOnRead = false;
                return queueDraft(snapshot.values, 'discard');
            }
        } else if (!isChange && data.ok === false && data.switchesOnly === true && Object.keys(data).length === 7) {
            // The host retired a failed read. Local draft acknowledgements still work.
            ticket = 0;
        } else {
            recovery = true;
        }
        showGlobals();
        if (isChange && data.ok === false && data.capacity === true)
            message('Common is full. Refresh, then remove a favorite here or on the dashboard.', true);
        if (!starFocus && document.activeElement === document.body && (recovery || restoreRefresh)) {
            refresh.focus({ preventScroll: true });
        }
        restoreRefresh = false;
        if (starFocus && document.activeElement === document.body) {
            const visible = [...globalRows.querySelectorAll('[data-star]:enabled')].filter(e => e.getClientRects().length);
            (visible.find(e => e.dataset.star === starFocus.key) || visible[Math.min(starFocus.index, visible.length - 1)] ||
                (recovery ? refresh : commonTab)).focus();
        }
        starFocus = null;
    }

    function dirtyGlobals() {
        return snapshot && allKeys.some(key => draft[key] !== snapshot.values[key]);
    }

    const review = byId('global-review');
    // Set by the review's Discard And Close until the discarded draft is confirmed.
    let closeAfterDiscard = false;

    // Include switches hidden by search. The modal restores focus without rebuilding the draft.
    function reviewGlobals() {
        if (review.open) return;
        const changes = allKeys.filter(key => draft[key] !== snapshot.values[key]);
        const first = byId('review-first'), rest = byId('review-rest'), more = byId('review-more');
        byId('review-summary').textContent = (changes.length === 1 ? '1 unsaved change' : changes.length + ' unsaved changes') +
            ' will be lost.';
        first.replaceChildren();
        rest.replaceChildren();
        changes.forEach((key, index) => {
            const item = element('li', '', labels[key]);
            item.append(element('span', '', ' · Global Settings'));
            (index < 3 ? first : rest).append(item);
        });
        more.hidden = !rest.childElementCount;
        const expand = expanded => {
            rest.hidden = !expanded;
            more.setAttribute('aria-expanded', String(expanded));
            more.textContent = expanded ? 'Show Fewer' : 'Show ' + rest.childElementCount + ' More';
        };
        expand(false);
        more.onclick = () => expand(rest.hidden);
        byId('review-keep').onclick = () => review.close();
        byId('review-discard').onclick = () => {
            if (!review.open) return;
            review.close();
            closeAfterDiscard = true;
            discardGlobals.click();
            // A local discard finishes at once; a native draft closes once receiveDraft confirms it.
            if (starWork) return;
            closeAfterDiscard = false;
            if (!dirtyGlobals()) send('close');
        };
        hideHelp();
        review.showModal();
        first.parentElement.scrollTop = 0;
    }

    function globalActions() {
        const dirty = dirtyGlobals();
        const busy = !!starWork || !!waiting;
        const canEdit = snapshot?.editable === true;
        saveGlobals.hidden = !canEdit;
        discardGlobals.hidden = !canEdit && !dirty;
        if (saveGlobals.parentElement) saveGlobals.parentElement.hidden = saveGlobals.hidden && discardGlobals.hidden;
        saveGlobals.disabled = !dirty || busy || uncertain || recovery || conflict || !canEdit;
        discardGlobals.disabled = !dirty || busy;
        refresh.disabled = busy || (!!dirty && !port) || expired || (conflict && !recovery) || uncertain;
        npcTab.disabled = profilesTab.disabled = localTab.disabled = !!dirty || saving || recovery || uncertain || !!starWork || (!!port && busy);
        close.disabled = saving || !!starWork;
        if (waiting && !saving && port) message('Reading global settings...');
        else if (starWork?.type === 'settings.draft.v1') message('Confirming draft...');
        else if (starWork) message((starWork.key || starWork.position) ? 'Saving favorite...' : 'Reading favorites...');
        else if (conflict) message('Stored settings changed. Review your draft or discard it.', true);
        else if (recovery) message('Settings unconfirmed. Refresh before editing.', true);
        else if (uncertain) message('Save unconfirmed. Discard to reload server settings.', true);
        else if (saving) message('Saving global settings...');
        else if (dirty) message('Unsaved changes · Save or discard before leaving.');
        else if (snapshot) message(snapshot.editable === true ? '' : 'Read-only.');
    }

    // Filtering changes only the visible cards. Saves always use the full ordered draft.
    function filterGlobals() {
        const query = search.value.trim().toLowerCase();
        let count = 0, total = 0;
        for (const card of globalRows.children) {
            if (card.classList.contains('draft-review')) continue;
            let matches = 0;
            for (const row of card.querySelectorAll('[data-label]')) {
                row.hidden = !row.dataset.label.toLowerCase().includes(query);
                if (row.parentElement.classList.contains('starred-line')) row.parentElement.hidden = row.hidden;
                total++;
                if (!row.hidden) matches++;
            }
            card.hidden = !matches;
            count += matches;
        }
        byId('global-count').textContent = !snapshot ? '' : count ? count + ' of ' + total : 'No matching settings';
    }

    // Search the entire draft, including switches outside Common.
    search.oninput = () => {
        if (catalogGlobals) return renderCatalogGlobals();
        if (common && !search.value.trim()) return;
        common = false;
        showGlobals();
    };
    for (const tab of [commonTab, ...groupTabs]) {
        tab.onclick = () => {
            search.value = '';
            common = tab === commonTab;
            if (!common) groupTab = tab;
            showGlobals();
        };
        tab.onkeydown = event => {
            if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
            event.preventDefault();
            const shown = [commonTab, ...groupTabs].filter(item => !item.hidden);
            const next = shown[(shown.indexOf(tab) + (event.key === 'ArrowRight' ? 1 : shown.length - 1)) % shown.length];
            next.click();
            next.focus();
        };
    }

    // A number or choice row. Like a switch press, a change is one draft edit.
    function fieldRow(setting, locked) {
        const row = element('label', 'field');
        const control = element(setting.kind === 'number' ? 'input' : 'select', '');
        if (setting.kind === 'number') Object.assign(control, { type: 'number', min: setting.min, max: setting.max, step: 1 });
        else for (const [value, text] of setting.options) control.append(new Option(text, value));
        control.value = String(draft[setting.key]);
        control.disabled = locked;
        control.dataset.control = setting.key;
        row.dataset.label = setting.label;
        row.classList.toggle('edited', draft[setting.key] !== snapshot.values[setting.key]);
        row.append(element('span', '', setting.label), control);
        control.onchange = () => {
            if (!control.isConnected || control.disabled) return;
            const value = setting.kind === 'number' ? (/^[0-9]{1,3}$/.test(control.value) ? Number(control.value) : NaN) : control.value;
            if (!validValue(setting, value)) {
                control.value = String(draft[setting.key]);
                return message(setting.label + ' must be a whole number from ' + setting.min + ' to ' + setting.max + '.', true);
            }
            if (value === draft[setting.key]) return;
            const next = { ...draft, [setting.key]: value };
            if (port) return queueDraft(next, 'edit', setting.key);
            draft = next;
            row.classList.toggle('edited', value !== snapshot.values[setting.key]);
            globalActions();
        };
        return row;
    }

    function showGlobals() {
        globalRows.replaceChildren();
        commonTab.hidden = !Array.isArray(snapshot?.favorites);
        search.disabled = !snapshot || saving || !!starWork || !!waiting;
        for (const tab of [commonTab, ...groupTabs]) tab.disabled = search.disabled;
        const selected = common && !commonTab.hidden ? commonTab : groupTab;
        for (const tab of [commonTab, ...groupTabs]) {
            // A search shows every group, so no group tab is marked.
            const active = tab === selected && !search.value.trim();
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-selected', String(active));
        }
        globalRows.setAttribute('aria-labelledby', selected.id);
        globalRows.tabIndex = snapshot && snapshot.editable !== true ? 0 : -1;
        globalActions();
        if (snapshot) {
            if (conflict) {
                const review = element('section', 'settings-section draft-review');
                review.append(element('h2', '', 'Review Settings'));
                for (const key of allKeys) {
                    if (draft[key] === snapshot.values[key]) continue;
                    review.append(element('div', '', labels[key] + ' · Stored ' + shownValue(key, snapshot.values[key]) +
                        ' · Draft ' + shownValue(key, draft[key])));
                }
                const keep = element('button', 'button', 'Keep Draft For Review');
                keep.type = 'button';
                keep.disabled = !!starWork;
                keep.onclick = () => {
                    if (keep.isConnected) queueDraft(draft, 'keep');
                };
                review.append(keep);
                globalRows.append(review);
            }
            const cardsOf = tab => tab === lifeTab ? [['Life And Roster', keys.slice(0, 4)], ['Activities', keys.slice(4)]]
                : [...new Set(globalSettings.filter(setting => setting.tab === tab).map(setting => setting.card))].map(card =>
                    [card, globalSettings.filter(setting => setting.tab === tab && setting.card === card).map(setting => setting.key)]);
            let groups = search.value.trim() ? groupTabs.flatMap(cardsOf) : cardsOf(groupTab);
            const locked = snapshot.editable !== true || !!waiting || !!starWork || recovery || conflict || uncertain;
            const canStarKey = key => Boolean(ticket) && (commonMode === 'keys-v2' || keys.includes(key));
            const wrapWithStar = (control, key, labelText) => {
                if (!canStarKey(key)) return control;
                const active = snapshot.favorites.includes(key);
                const star = element('button', 'star-button' + (active ? ' active' : ''), active ? '★' : '☆');
                star.type = 'button';
                star.disabled = !display || locked;
                star.title = active ? 'Remove from Common' : 'Add to Common';
                star.setAttribute('aria-label', star.title + ': ' + labelText);
                star.setAttribute('aria-pressed', String(active));
                star.dataset.star = key;
                star.onclick = () => {
                    if (!star.isConnected || star.disabled || !star.getClientRects().length) return;
                    starFocus = { key, index: snapshot.favorites.indexOf(key) };
                    requestCommon(commonMode === 'keys-v2' ? key : keys.indexOf(key) + 1, !active);
                };
                const line = element('div', 'starred-line');
                line.append(star, control);
                return line;
            };
            const groupNameOf = key => {
                if (keys.includes(key)) return 'Background Life';
                const item = globalSettings.find(entry => entry.key === key);
                if (!item) return null;
                return item.tab === chatTab ? 'Chat' : 'Context';
            };
            let webOnlyFavorites = [];
            if (selected === commonTab) {
                const intro = element('div', 'settings-section common-intro');
                const v2 = commonMode === 'keys-v2';
                intro.append(element('span', '', 'Starred Settings'), element('small', '', ticket
                    ? (snapshot.favorites.length
                        ? 'The settings you star here and on the web Settings page. Press a star to add or remove one immediately.'
                        : v2
                        ? 'No starred settings yet. Press the star beside any setting on the other tabs to add it immediately.'
                        : 'No Background Life setting is starred. Press a star there to add one immediately. Your other starred settings are on the web Settings page.')
                    : snapshot.favorites.length
                    ? 'These are the settings you starred on the web Settings page. Manage your favorites there.'
                    : 'No starred settings yet. Star settings on the web Settings page to show them here.'));
                globalRows.append(intro);
                const grouped = new Map();
                for (const key of snapshot.favorites) {
                    const groupName = groupNameOf(key);
                    if (!groupName) {
                        webOnlyFavorites.push(key);
                        continue;
                    }
                    if (!grouped.has(groupName)) grouped.set(groupName, []);
                    grouped.get(groupName).push(key);
                }
                groups = [...grouped.entries()];
            }
            for (const [title, group] of groups) {
                const card = element('section', 'settings-section');
                if (ticket) card.classList.add('starred-card');
                card.append(element('h2', '', title));
                for (const key of group) {
                    const setting = globalSettings.find(item => item.key === key);
                    if (setting && setting.kind !== 'flag') {
                        card.append(wrapWithStar(fieldRow(setting, locked), key, setting.label));
                        continue;
                    }
                    const toggle = element('button', 'toggle-field');
                    const state = element('strong', '');
                    toggle.type = 'button';
                    toggle.disabled = locked;
                    toggle.setAttribute('role', 'switch');
                    toggle.setAttribute('aria-label', labels[key]);
                    toggle.dataset.control = key;
                    toggle.dataset.label = labels[key];
                    toggle.append(state, element('span', '', labels[key]));
                    const update = () => {
                        state.textContent = draft[key] ? 'On' : 'Off';
                        toggle.setAttribute('aria-checked', String(draft[key]));
                        toggle.classList.toggle('edited', draft[key] !== snapshot.values[key]);
                    };
                    update();
                    toggle.onclick = () => {
                        if (!toggle.isConnected || toggle.disabled || !toggle.getClientRects().length) return;
                        // A replacement document can recover only edits acknowledged by this opening.
                        const next = { ...draft, [key]: !draft[key] };
                        if (port) return queueDraft(next, 'edit', key);
                        draft = next;
                        update();
                        globalActions();
                    };
                    card.append(wrapWithStar(toggle, key, labels[key]));
                }
                globalRows.append(card);
            }
            if (selected === commonTab && webOnlyFavorites.length) {
                const card = element('section', 'settings-section web-settings-card');
                if (ticket) card.classList.add('starred-card');
                card.append(element('h2', '', 'Web Settings'));
                for (const key of webOnlyFavorites) {
                    const labelText = webSettingLabel(key);
                    const row = element('div', 'web-setting-row');
                    row.dataset.label = labelText;
                    row.dataset.webKey = key;
                    const info = element('div', 'web-setting-info');
                    info.append(element('span', 'web-setting-title', labelText),
                        element('small', 'web-setting-badge', 'Configured on Web'));
                    row.append(info);
                    if (confirmed?.web === true) {
                        const open = element('button', 'button secondary compact', 'Open On Web');
                        open.type = 'button';
                        open.dataset.webOpen = key;
                        open.onclick = event => openWeb(event, webSettingDestination(key));
                        row.append(open);
                    }
                    card.append(wrapWithStar(row, key, labelText));
                }
                globalRows.append(card);
            }
        }
        if (selected === commonTab) {
            const count = snapshot.favorites.length;
            byId('global-count').textContent = count + (count === 1 ? ' starred setting' : ' starred settings');
        } else filterGlobals();
    }

    function restoreReadFocus() {
        refresh.disabled = false;
        if (restoreRefresh && document.activeElement === document.body) refresh.focus({ preventScroll: true });
        restoreRefresh = false;
    }

    function receiveGlobals(data) {
        if (!waiting || globalPanel.hidden || data.request !== waiting ||
            data.opening !== confirmed.opening || data.generation !== confirmed.generation) return;
        clearTimeout(globalTimer);
        waiting = 0;
        restoreReadFocus();
        const saved = saving;
        const focusAfterSave = saved && (document.activeElement === document.body || document.activeElement === saveGlobals);
        saving = false;
        if (data.ok !== true || typeof data.revision !== 'string' || !/^[a-f0-9]{64}$/.test(data.revision) ||
            !data.values || Object.keys(data.values).length !== allKeys.length ||
            !keys.every(key => typeof data.values[key] === 'boolean') ||
            !globalSettings.every(setting => validValue(setting, data.values[setting.key])) ||
            (saved && (data.editable !== true || allKeys.some(key => draft[key] !== data.values[key])))) {
            uncertain = saved;
            recovery = !saved && !!port;
            showGlobals();
            if (focusAfterSave) discardGlobals.focus();
            if (!saved) message(recovery ? 'Global settings unavailable. Refresh to reconcile changes.' :
                'Global settings unavailable. Refresh or return to SYNTH MCM.', true);
            return;
        }
        // Only an accepted read supplies favorites. A save acknowledges the same draft owner.
        const positions = data.favorites;
        let favorites;
        let nextMode = saved ? commonMode : 'positions-v1';
        if (saved) favorites = snapshot.favorites;
        else if (validFavoriteKeys(data.favorites_keys)) {
            favorites = [...data.favorites_keys];
            nextMode = 'keys-v2';
        } else if (typeof positions === 'string' && /^[1-8]{0,8}$/.test(positions) && new Set(positions).size === positions.length) {
            favorites = [...positions].map(position => keys[Number(position) - 1]);
            nextMode = 'positions-v1';
        }
        // Refresh keeps the original draft until the stored values have been compared.
        const renew = saved && !!ticket;
        const retained = !saved && port && dirtyGlobals();
        const negotiated = !saved && data.editable === true && data.draftSequence === 0 &&
            typeof window.synthMcmCommand === 'function' &&
            [data.opening, data.generation].every(id => /^[1-9][0-9]{0,19}$/.test(id));
        // A reopened view has no DOM baseline. Check the session before any automatic edit.
        const discard = discardOnRead;
        const sessionDirty = !saved && typeof data.draft === 'string' && data.draft !== bits(data.values);
        // A lost local edit can also resolve to the prior clean draft on an older peer.
        const confirmedClean = (retained || unconfirmedBits) && !sessionDirty && data.draft === bits(data.values) && data.conflict === false &&
            (data.draft === bits(draft) || data.draft === unconfirmedBits);
        if (((sessionDirty || data.reconcile || ((retained || unconfirmedBits) && !confirmedClean)) && !negotiated) ||
            (data.reconcile && (!favorites || !positive(data.commonTicket))) || (negotiated && (data.draftSequence !== 0 ||
            !fromCode(data.draft) ||
            typeof data.conflict !== 'boolean' || (data.conflict && data.draft === bits(data.values)) ||
            (!discard && (retained || unconfirmedBits) && data.draft !== bits(draft) &&
                data.draft !== unconfirmedBits)))) {
            recovery = true;
            showGlobals();
            return;
        }
        if (!saved && !port) common = Array.isArray(favorites) && favorites.length > 0 && !search.value.trim();
        resetCommon();
        commonMode = nextMode;
        if (negotiated) {
            port = true;
            ticket = favorites && positive(data.commonTicket) ? data.commonTicket : 0;
            if (data.commonMode === 'keys-v2') commonMode = 'keys-v2';
            conflict = data.conflict;
        }
        snapshot = { ...data, favorites };
        if (port) {
            draft = fromCode(data.draft);
            if (discard && dirtyGlobals()) {
                if (!data.reconcile) return queueDraft(snapshot.values, 'discard');
                discardOnRead = true;
            }
        } else draft = { ...data.values };
        if (ticket && (!conflict || data.reconcile)) {
            restoreRefresh = document.activeElement === refresh;
            return requestCommon();
        }
        showGlobals();
        if (conflict) globalRows.querySelector('.draft-review button').focus();
        if (saved) {
            if (renew) return requestGlobals();
            message('Global settings saved.');
            if (focusAfterSave) (globalRows.querySelector('button:not([hidden])') || search).focus();
        }
    }

    // Dynamic server catalog Global Settings renderer (search, Custom badges, Default reset, help tips, stars, inline connectors).
    function catalogShownValue(setting) {
        if (!catalogDraft.has(setting.key)) return setting.value;
        const next = catalogDraft.get(setting.key);
        return next && typeof next === 'object' && next.clear ? setting.default : next;
    }

    function updateCatalogActions() {
        const dirty = catalogDirty();
        const busy = catalogSaving || catalogLoading;
        const canEdit = catalogGlobals?.editable === true;
        saveGlobals.hidden = !canEdit;
        discardGlobals.hidden = !canEdit && !dirty;
        if (saveGlobals.parentElement) saveGlobals.parentElement.hidden = saveGlobals.hidden && discardGlobals.hidden;
        saveGlobals.disabled = !dirty || busy || !canEdit;
        discardGlobals.disabled = !dirty || busy;
        refresh.disabled = busy || expired;
        npcTab.disabled = profilesTab.disabled = localTab.disabled = dirty || busy;
        close.disabled = catalogSaving;
        if (globalsSaveNote) {
            if (catalogSaving) { globalsSaveNote.textContent = 'Saving...'; globalsSaveNote.className = 'save-note'; }
            else if (dirty) { globalsSaveNote.textContent = catalogDraft.size + (catalogDraft.size === 1 ? ' unsaved change' : ' unsaved changes'); globalsSaveNote.className = 'save-note'; }
            else if (globalsSaveNote.dataset.sticky !== '1') { globalsSaveNote.textContent = ''; globalsSaveNote.className = 'save-note'; }
        }
        if (catalogLoading) message('Loading global settings catalog...');
        else if (catalogSaving) message('Saving global settings...');
        else if (dirty) message('Unsaved changes · Save or discard before leaving.');
        else if (catalogGlobals) message(canEdit ? '' : 'Read-only.');
    }

    function reviewCatalogGlobals() {
        if (review.open || !catalogGlobals) return;
        const keysChanged = [...catalogDraft.keys()];
        const first = byId('review-first'), rest = byId('review-rest'), more = byId('review-more');
        byId('review-summary').textContent = (keysChanged.length === 1 ? '1 unsaved change' : keysChanged.length + ' unsaved changes') + ' will be lost.';
        first.replaceChildren();
        rest.replaceChildren();
        keysChanged.forEach((key, index) => {
            const setting = catalogGlobals.settings.find(item => item.key === key);
            const item = element('li', '', setting ? setting.label : key);
            item.append(element('span', '', ' · Global Settings'));
            (index < 3 ? first : rest).append(item);
        });
        more.hidden = !rest.childElementCount;
        const expand = expanded => {
            rest.hidden = !expanded;
            more.setAttribute('aria-expanded', String(expanded));
            more.textContent = expanded ? 'Show Fewer' : 'Show ' + rest.childElementCount + ' More';
        };
        expand(false);
        more.onclick = () => expand(rest.hidden);
        byId('review-keep').onclick = () => review.close();
        byId('review-discard').onclick = () => {
            if (!review.open) return;
            review.close();
            catalogDraft.clear();
            updateCatalogActions();
            send('close');
        };
        hideHelp();
        review.showModal();
        first.parentElement.scrollTop = 0;
    }

    function setCatalogEdit(setting, nextValue) {
        if (globalsSaveNote) globalsSaveNote.dataset.sticky = '';
        const isClear = nextValue && typeof nextValue === 'object' && nextValue.clear === true;
        if (isClear) {
            if (!setting.present) catalogDraft.delete(setting.key);
            else catalogDraft.set(setting.key, { clear: true });
        } else if (sameSettingVal(nextValue, setting.value)) {
            catalogDraft.delete(setting.key);
        } else {
            catalogDraft.set(setting.key, nextValue);
        }
        renderCatalogGlobals();
    }

    function renderCatalogGlobals() {
        if (!catalogGlobals) return;
        const data = catalogGlobals;
        const query = search.value.trim().toLowerCase();
        const starred = Array.isArray(data.favorites) ? data.favorites : [];
        const groupsPresent = new Set(data.settings.map(s => s.group));
        const groups = ['common', ...GROUP_ORDER.filter(g => g !== 'common' && groupsPresent.has(g))];
        for (const g of groupsPresent) if (!groups.includes(g)) groups.push(g);
        if (!groups.includes(catalogGroup)) catalogGroup = starred.length ? 'common' : (groups[1] || 'common');

        // Render dynamic group sub-tabs.
        globalTabsHost.replaceChildren();
        groups.forEach(group => {
            const tab = element('button', 'sub-tab' + (!query && group === catalogGroup ? ' active' : ''), GROUP_LABELS[group] || group.replace(/_/g, ' '));
            tab.type = 'button';
            tab.id = 'global-tab-' + group;
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-selected', String(!query && group === catalogGroup));
            tab.disabled = catalogSaving || catalogLoading;
            tab.onclick = () => {
                search.value = '';
                catalogGroup = group;
                renderCatalogGlobals();
            };
            tab.onkeydown = event => {
                if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
                event.preventDefault();
                const allTabs = [...globalTabsHost.children];
                const next = allTabs[(allTabs.indexOf(tab) + (event.key === 'ArrowRight' ? 1 : allTabs.length - 1)) % allTabs.length];
                next.click();
                next.focus();
            };
            globalTabsHost.append(tab);
        });

        search.disabled = catalogSaving || catalogLoading;
        globalRows.replaceChildren();
        const locked = data.editable !== true || catalogSaving || catalogLoading;
        const isCommon = !query && catalogGroup === 'common';

        let visible;
        if (query) {
            visible = data.settings.filter(s =>
                (s.label + ' ' + s.key + ' ' + (s.description || '') + ' ' + (s.card || '')).toLowerCase().includes(query)
            );
        } else if (isCommon) {
            const byKey = new Map(data.settings.map(s => [s.key, s]));
            visible = starred.map(k => byKey.get(k)).filter(Boolean);
        } else {
            visible = data.settings.filter(s => s.group === catalogGroup);
        }

        if (isCommon) {
            const intro = element('div', 'settings-section common-intro');
            intro.append(element('span', '', 'Starred Settings'), element('small', '',
                visible.length
                    ? 'The settings you star here and on the web Settings page. Press a star to add or remove one immediately.'
                    : 'No starred settings yet. Press the star beside any setting on the other tabs to add it to Common.'));
            globalRows.append(intro);
        }

        const cards = new Map();
        for (const setting of visible) {
            const cardName = isCommon ? (GROUP_LABELS[setting.group] || setting.group) : (setting.card || 'General');
            if (!cards.has(cardName)) cards.set(cardName, []);
            cards.get(cardName).push(setting);
        }

        for (const [cardTitle, items] of cards) {
            const card = element('section', 'settings-section starred-card');
            card.append(element('h2', '', cardTitle));
            for (const setting of items) {
                const current = catalogShownValue(setting);
                const edited = catalogDraft.has(setting.key);
                const isCustom = !edited
                    ? (setting.present && setting.default !== null && setting.default !== undefined && !sameSettingVal(setting.value, setting.default))
                    : !(catalogDraft.get(setting.key)?.clear) && setting.default !== null && setting.default !== undefined && !sameSettingVal(current, setting.default);

                const row = element('div', 'global-setting-row' + (edited ? ' edited' : ''));
                row.dataset.settingKey = setting.key;
                if (setting.description) row.dataset.help = setting.description;

                const main = element('div', 'global-setting-main');
                const labelEl = element('span', 'global-setting-label', setting.label);
                labelEl.title = setting.key;
                if (isCustom) {
                    const badge = element('span', 'changed-mark', 'Custom');
                    badge.title = 'Default: ' + defaultText(setting.default);
                    labelEl.append(badge);
                }

                const controls = element('div', 'global-setting-controls');
                const disabled = locked || setting.readonly;
                if (setting.control === 'boolean') {
                    const toggle = element('button', 'toggle-field');
                    const state = element('strong', '', current ? 'On' : 'Off');
                    toggle.type = 'button';
                    toggle.disabled = disabled;
                    toggle.setAttribute('role', 'switch');
                    toggle.setAttribute('aria-checked', String(!!current));
                    toggle.setAttribute('aria-label', setting.label);
                    toggle.append(state, element('span', '', current ? 'Enabled' : 'Disabled'));
                    toggle.onclick = () => setCatalogEdit(setting, !current);
                    controls.append(toggle);
                } else if (setting.control === 'connector') {
                    const select = element('select', '');
                    select.disabled = disabled;
                    select.setAttribute('aria-label', setting.label);
                    select.add(new Option('Use Default', '0'));
                    const list = data.connectors?.[setting.connector_kind] || [];
                    for (const conn of list) select.add(new Option(conn.label + ' · #' + conn.id, String(conn.id)));
                    const curStr = String(current || 0);
                    if (![...select.options].some(o => o.value === curStr)) select.add(new Option('Connector #' + curStr, curStr));
                    select.value = curStr;
                    select.onchange = () => {
                        const num = Number(select.value);
                        setCatalogEdit(setting, num === 0 ? { clear: true } : num);
                    };
                    controls.append(select);
                } else if (setting.control === 'select') {
                    const select = element('select', '');
                    select.disabled = disabled;
                    select.setAttribute('aria-label', setting.label);
                    for (const opt of setting.options || []) select.add(new Option(opt, opt));
                    const curStr = String(current ?? '');
                    if (curStr && ![...select.options].some(o => o.value === curStr)) select.add(new Option(curStr, curStr));
                    select.value = curStr;
                    select.onchange = () => setCatalogEdit(setting, select.value);
                    controls.append(select);
                } else if (setting.control === 'integer' || setting.control === 'number') {
                    const input = element('input', '');
                    input.type = 'number';
                    input.step = setting.control === 'integer' ? '1' : 'any';
                    if (typeof setting.min === 'number') input.min = String(setting.min);
                    if (typeof setting.max === 'number') input.max = String(setting.max);
                    input.value = current === null || current === undefined ? '' : String(current);
                    input.disabled = disabled;
                    input.setAttribute('aria-label', setting.label);
                    input.onchange = () => {
                        const num = Number(input.value.trim());
                        if (input.value.trim() === '' || !Number.isFinite(num) || (setting.control === 'integer' && !Number.isInteger(num))) {
                            input.value = current === null || current === undefined ? '' : String(current);
                            return message('Enter a valid number for ' + setting.label + '.', true);
                        }
                        if ((typeof setting.min === 'number' && num < setting.min) || (typeof setting.max === 'number' && num > setting.max)) {
                            input.value = current === null || current === undefined ? '' : String(current);
                            return message(setting.label + ' must be between ' + setting.min + ' and ' + setting.max + '.', true);
                        }
                        setCatalogEdit(setting, num);
                    };
                    controls.append(input);
                } else {
                    const input = element('input', '');
                    input.type = 'text';
                    input.maxLength = 512;
                    input.value = current === null || current === undefined ? '' : String(current);
                    input.disabled = disabled;
                    input.setAttribute('aria-label', setting.label);
                    input.onchange = () => setCatalogEdit(setting, input.value);
                    controls.append(input);
                }

                // Per-setting Reset to Default button.
                if (!setting.readonly) {
                    const resetBtn = element('button', 'button secondary compact global-reset-btn', 'Default');
                    resetBtn.type = 'button';
                    const alreadyDefault = (!setting.present && !edited) || (edited && catalogDraft.get(setting.key)?.clear === true) ||
                        (setting.default !== null && setting.default !== undefined && sameSettingVal(current, setting.default));
                    resetBtn.disabled = disabled || alreadyDefault;
                    resetBtn.title = 'Reset ' + setting.label + ' to default (' + defaultText(setting.default) + ')';
                    resetBtn.onclick = () => {
                        setCatalogEdit(setting, { clear: true });
                    };
                    controls.append(resetBtn);
                }

                main.append(labelEl, controls);
                row.append(main);

                const isStarred = starred.includes(setting.key);
                const star = element('button', 'star-button' + (isStarred ? ' active' : ''), isStarred ? '★' : '☆');
                star.type = 'button';
                star.disabled = locked;
                star.title = isStarred ? 'Remove from Common' : 'Add to Common';
                star.setAttribute('aria-label', star.title + ': ' + setting.label);
                star.setAttribute('aria-pressed', String(isStarred));
                star.onclick = () => {
                    if (locked) return;
                    catalogLoading = true;
                    updateCatalogActions();
                    serverRequest({ op: 'globals.save', changes: {}, revisions: {}, favorite: { key: setting.key, favorite: !isStarred } })
                        .then(res => {
                            catalogLoading = false;
                            if (res && Array.isArray(res.settings)) catalogGlobals = res;
                            renderCatalogGlobals();
                        })
                        .catch(err => {
                            catalogLoading = false;
                            message(err?.message || 'Could not update Common favorite.', true);
                            renderCatalogGlobals();
                        });
                };
                const line = element('div', 'starred-line');
                line.append(star, row);
                card.append(line);
            }
            globalRows.append(card);
        }

        if (!visible.length && !isCommon) {
            globalRows.append(element('p', 'npc-editor-note', query ? 'No settings match "' + search.value.trim() + '".' : 'No settings in this group.'));
        }
        byId('global-count').textContent = query
            ? (visible.length ? visible.length + ' of ' + data.settings.length : 'No matching settings')
            : isCommon
                ? (visible.length + (visible.length === 1 ? ' starred setting' : ' starred settings'))
                : (visible.length + (visible.length === 1 ? ' setting' : ' settings'));
        updateCatalogActions();
    }

    function loadCatalogGlobals() {
        catalogLoading = true;
        catalogGlobals = null;
        catalogDraft.clear();
        message('Loading global settings...');
        serverRequest({ op: 'globals.catalog' }).then(data => {
            catalogLoading = false;
            if (globalPanel.hidden || expired || retired) return;
            if (data && data.ok === true && Array.isArray(data.settings) && data.settings.length > 0) {
                catalogGlobals = data;
                const starred = Array.isArray(data.favorites) ? data.favorites : [];
                if (!search.value.trim()) catalogGroup = starred.length ? 'common' : 'chat';
                renderCatalogGlobals();
                return;
            }
            // Fallback to legacy 42-setting bridge if catalog is empty/unavailable.
            restoreFallbackGlobalTabs();
            requestGlobalsLegacy(false);
        }).catch(() => {
            catalogLoading = false;
            if (globalPanel.hidden || expired || retired) return;
            restoreFallbackGlobalTabs();
            requestGlobalsLegacy(false);
        });
    }

    function restoreFallbackGlobalTabs() {
        catalogGlobals = null;
        catalogDraft.clear();
        globalTabsHost.replaceChildren(commonTab, chatTab, contextTab, lifeTab);
    }

    function saveCatalogGlobals() {
        if (!catalogGlobals || !catalogDirty() || catalogSaving || catalogLoading) return;
        const changes = {};
        const revisions = {};
        for (const [key, val] of catalogDraft) {
            const item = catalogGlobals.settings.find(s => s.key === key);
            if (!item) continue;
            changes[key] = val;
            revisions[key] = item.revision;
        }
        catalogSaving = true;
        updateCatalogActions();
        serverRequest({ op: 'globals.save', changes, revisions }).then(res => {
            catalogSaving = false;
            if (res && Array.isArray(res.settings)) catalogGlobals = res;
            if (res?.outcome === 'saved') {
                const count = res.saved ?? Object.keys(changes).length;
                catalogDraft.clear();
                if (globalsSaveNote) {
                    globalsSaveNote.dataset.sticky = '1';
                    globalsSaveNote.textContent = count === 1 ? 'Saved 1 setting.' : 'Saved ' + count + ' settings.';
                    globalsSaveNote.className = 'save-note ok';
                }
                message('Global settings saved.');
            } else {
                if (globalsSaveNote) {
                    globalsSaveNote.dataset.sticky = '1';
                    globalsSaveNote.textContent = res?.message || 'Could not save global settings.';
                    globalsSaveNote.className = 'save-note error';
                }
                message(res?.message || 'Settings changed on server. Review and save again.', true);
            }
            renderCatalogGlobals();
        }).catch(err => {
            catalogSaving = false;
            message(err?.message || 'Could not save global settings.', true);
            renderCatalogGlobals();
        });
    }

    function requestGlobals(save = false) {
        if (catalogGlobals) {
            if (save) return saveCatalogGlobals();
            return loadCatalogGlobals();
        }
        if (!save && confirmed && !expired) {
            return loadCatalogGlobals();
        }
        return requestGlobalsLegacy(save);
    }

    function requestGlobalsLegacy(save = false) {
        if (waiting || starWork || !confirmed || pending || expired || uncertain || (conflict && !recovery) ||
            (save ? !dirtyGlobals() || recovery : dirtyGlobals() && !port)) return;
        display = 0;
        const command = { type: 'settings.globals.v1', opening: confirmed.opening,
            generation: confirmed.generation, request: ++globalRequest };
        restoreRefresh = !save && document.activeElement === refresh;
        if (save) {
            saving = true;
            command.base = snapshot.request;
            command.switches = bits(draft);
        } else {
            if (!port) snapshot = null;
            message('Reading global settings...');
        }
        waiting = command.request;
        showGlobals();
        globalTimer = setTimeout(() => receiveGlobals(command), 10000);
        try { window.synthMcmCommand(JSON.stringify(command)); }
        catch { receiveGlobals(command); }
    }

    saveGlobals.onclick = () => requestGlobals(true);
    discardGlobals.onclick = () => {
        if (catalogGlobals) {
            catalogDraft.clear();
            if (globalsSaveNote) globalsSaveNote.dataset.sticky = '';
            renderCatalogGlobals();
            message('Global setting changes discarded.');
            return;
        }
        if (port && !recovery && !uncertain) return queueDraft(snapshot.values, 'discard');
        draft = { ...snapshot.values };
        if (uncertain || recovery) {
            uncertain = false;
            // A fenced writer must reread before the session can acknowledge discard.
            recovery = discardOnRead = !!port;
            globalsTab.focus();
            requestGlobals();
        } else {
            showGlobals();
            ([...globalRows.querySelectorAll('[data-control]:enabled')].find(control => control.getClientRects().length) || search).focus();
        }
    };

    const profilesTab = byId('tab-profiles'), profilesPanel = byId('profiles-page');
    const list = byId('profile-list'), detail = byId('profile-detail');
    const back = byId('profile-back'), forward = byId('profile-next');
    const npcTab = byId('tab-npcs'), npcPanel = byId('npcs-page'), npcSearch = byId('npc-search');
    const npcGrid = byId('npc-grid'), npcDetail = byId('npc-detail');
    const npcBack = byId('npc-back'), npcNext = byId('npc-next');
    let npcRequest = 0, npcPending = false, npcTimer, npcRows = [], npcStart = 0;

    const scope = byId('npc-scope'), wheel = byId('wheel'), known = byId('known');
    const summary = npcPanel.querySelector('.npc-summary span'), groupSummary = summary.textContent;
    const knownDialog = byId('known-dialog'), identity = byId('known-identity');
    let returnIndex = 0, detailIndex = null;

    // A result position can guide focus, but only a new page can supply usable handles.
    function returnToResults() {
        if (detailIndex !== null) lookup(knownOffset, 0, true, detailIndex);
    }

    if (knownDialog) {
        byId('known-close').onclick = byId('known-return').onclick = returnToResults;
        knownDialog.oncancel = event => {
            event.preventDefault();
            returnToResults();
        };
    }
    let knownActive = false, knownRequest = 0, knownOffset = 0, knownTimer, knownWork;

    const profileField = byId('known-profile-field'), profileFilter = byId('known-profile');
    let knownProfiles = false, assignedProfile = null;
    // Known NPC cards (settings.known.page.v3): sixteen per page with portrait, role, profile and flags.
    let knownCards = false, knownChoices = [];
    const knownPage = () => knownCards ? 16 : 6;

    // One card row from the host: role text, assignment, flags and an optional base64 JPEG.
    function validCard(row) {
        return typeof row.role === 'string' && row.role.length <= 128 && !/[\x00-\x1f\x7f-\x9f]/u.test(row.role) &&
            (row.profile === null || (Number.isInteger(row.profile) && row.profile > 0 && row.profile <= 2147483647)) &&
            typeof row.favourite === 'boolean' && typeof row.locked === 'boolean' &&
            (row.portrait === null || (typeof row.portrait === 'string' && row.portrait.length <= 32768 &&
                /^(?:[A-Za-z0-9+/]{4})*(?:[A-Za-z0-9+/]{4}|[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)$/.test(row.portrait)));
    }

    // The profile line of a card: no assignment uses Global Settings.
    function cardProfile(id) {
        if (id === null) return 'Global Settings';
        const choice = knownChoices.find(item => item.id === id);
        return choice?.label.trim() || 'Profile #' + id;
    }

    // Only offer assignments from a complete, ordered response for this exact page request.
    function validAssignments({ profile, choices, overflow }, requested) {
        return profile === requested && typeof overflow === 'boolean' && Array.isArray(choices) &&
            choices.length <= 64 && (!overflow || !choices.length) &&
            choices.every((choice, index) => Number.isInteger(choice?.id) && choice.id <= 2147483647 &&
                choice.id > (index ? choices[index - 1].id : 0) && typeof choice.label === 'string' &&
                choice.label.length <= 256 && !/[\ud800-\udfff]/u.test(choice.label) && [...choice.label].length <= 128) &&
            (profile === null || choices.some(choice => choice.id === profile));
    }

    // Keep the failed selection visible so only an explicit All can broaden the search.
    function showAssignments(choices, overflow = false) {
        const all = overflow ? 'All Profiles (too many to list)' :
            choices?.length === 0 ? 'All Profiles (none assigned)' : 'All Profiles';
        profileFilter.replaceChildren(new Option(all, ''));
        if (!choices && assignedProfile !== null) {
            profileFilter.add(new Option('Unavailable (#' + assignedProfile + ')', String(assignedProfile)));
        }
        for (const { id, label } of choices || []) {
            profileFilter.add(new Option((label.trim() || 'Profile') + ' (#' + id + ')', String(id)));
        }
        profileFilter.value = assignedProfile === null ? '' : String(assignedProfile);
        profileFilter.disabled = profileFilter.length === 1;
        profileFilter.title = profileFilter.selectedOptions[0].text;
    }

    if (profileFilter) profileFilter.onchange = () => {
        if (!knownProfiles || !knownActive || profileFilter.disabled || profileFilter.selectedIndex < 0 ||
            expired || retired || pending || npcPanel.hidden || detailIndex !== null) return;
        assignedProfile = profileFilter.value === '' ? null : Number(profileFilter.value);
        profileFilter.title = profileFilter.selectedOptions[0].text;
        lookup(0);
    };

    function setScope(active) {
        knownActive = active;
        if (knownProfiles) {
            profileField.hidden = !active;
            assignedProfile = null;
            showAssignments(null);
        }
        known.setAttribute('aria-pressed', String(active));
        wheel.setAttribute('aria-pressed', String(!active));
        summary.textContent = active ? 'Known in this playthrough · Read-only' : groupSummary;
        if (active) npcSearch.removeAttribute('maxlength');
        else npcSearch.maxLength = 64;
    }

    // The host can revoke a displayed page or detail until the next request.
    function requestKnown(action, fields = {}, moveFocus = false) {
        clearTimeout(knownTimer);
        const command = { type: 'settings.known.v1', opening: confirmed.opening,
            generation: confirmed.generation, request: ++knownRequest, action, ...fields };
        knownWork = action === 'discard' ? null : { command, moveFocus, done: false };
        if (knownWork) knownTimer = setTimeout(() => receiveKnown({ ...command, state: 'unavailable' }), 10000);
        try { window.synthMcmCommand(JSON.stringify(command)); }
        catch { receiveKnown({ ...command, state: 'unavailable' }); }
    }

    function clearKnown() {
        clearTimeout(knownTimer);
        if (knownWork) requestKnown('discard');
        if (knownProfiles && detailIndex !== null) profileFilter.disabled = profileFilter.length === 1;
        detailIndex = null;
        if (knownDialog?.open) knownDialog.close();
        if (identity) identity.textContent = '';
        npcGrid.replaceChildren();
        npcDetail.textContent = byId('npc-count').textContent = byId('npc-position').textContent = '';
        npcBack.disabled = npcNext.disabled = true;
    }

    function lookup(offset, pause = 0, moveFocus = false, focusIndex = 0) {
        if (!knownActive || expired || retired || pending || npcPanel.hidden) return;
        clearKnown();
        if (moveFocus) npcSearch.focus();
        knownOffset = offset;
        returnIndex = focusIndex;
        const query = npcSearch.value;
        if (/[\x00-\x1f\x7f-\x9f]/u.test(query) || new TextEncoder().encode(query).length > 64) {
            message('Search is too long. Shorten it.', true);
            return;
        }
        message('Searching known NPCs...');
        const fields = { query, offset };
        if (knownProfiles) fields.profile = assignedProfile;
        if (knownCards) fields.cards = true;
        const read = () => requestKnown('page', fields, moveFocus);
        if (pause) knownTimer = setTimeout(read, pause);
        else read();
    }

    function receiveKnown(data) {
        if (!knownActive || !knownWork || npcPanel.hidden || expired || retired || pending ||
            data.request !== knownRequest || data.opening !== confirmed.opening ||
            data.generation !== confirmed.generation || (knownWork.done && data.state !== 'unavailable')) return;
        clearTimeout(knownTimer);
        const { command, moveFocus } = knownWork;
        knownWork.done = true;
        const label = value => typeof value === 'string' && value.trim().length > 0;
        const { rows, total } = data;
        if (data.state === 'detail' && command.action === 'detail' && label(data.label)) {
            // The editor replaces the read-only dialog. Closing it returns to the results.
            if (knownDialog?.open && npcEditorAvailable()) {
                knownDialog.close();
                if (openNpcEditor('known:' + knownRequest, 'known:' + knownRequest, returnToResults)) return;
                knownDialog.showModal();
            }
            if (knownDialog?.open) {
                identity.textContent = data.label;
                addEditor(identity, 'known:' + knownRequest);
                identity.scrollTop = 0;
            } else {
                npcDetail.textContent = data.label;
                addEditor(npcDetail, 'known:' + knownRequest);
            }
            if (npcGrid.contains(document.activeElement)) npcDetail.scrollIntoView({ block: 'nearest' });
            message('Read-only · Back to results to choose another NPC.');
            return;
        }
        if (data.state !== 'page' || command.action !== 'page' || !Number.isSafeInteger(total) || total < 0 ||
            (knownProfiles && !validAssignments(data, command.profile)) ||
            (knownCards && data.cards !== true) ||
            !Array.isArray(rows) || rows.length !== Math.min(knownPage(), Math.max(0, total - knownOffset)) ||
            !rows.every(row => label(row?.label) && typeof row.handle === 'string' && /^[a-f0-9]{32}$/.test(row.handle) &&
                (!knownCards || validCard(row))) ||
            new Set(rows.map(row => row.handle)).size !== rows.length) {
            const refocus = knownDialog?.open || npcGrid.contains(document.activeElement) || [npcBack, npcNext].includes(document.activeElement);
            clearKnown();
            if (knownProfiles) showAssignments(null);
            message(assignedProfile === null ? 'Known NPCs unavailable.' :
                'Filtered results unavailable. Retry or choose All Profiles.', true);
            const retry = element('button', 'button secondary compact', 'Retry');
            retry.type = 'button';
            retry.onclick = () => { if (retry.parentNode === npcGrid) lookup(knownOffset, 0, true); };
            npcGrid.append(retry);
            if (refocus || (moveFocus && document.activeElement === npcSearch)) retry.focus();
            return;
        }
        if (knownProfiles) showAssignments(data.choices, data.overflow);
        knownChoices = knownCards ? data.choices : [];
        message('Read-only · Select a result to see its full name and origin.');
        const size = knownPage();
        byId('npc-count').textContent = total ? total + (total === 1 ? ' NPC' : ' NPCs') : 'No NPCs match.';
        byId('npc-position').textContent = total ? 'Page ' + (1 + Math.floor(knownOffset / size)) + ' of ' + Math.ceil(total / size) : '';
        npcBack.disabled = !knownOffset;
        npcNext.disabled = knownOffset + size >= total || knownOffset + size > 100000;
        npcGrid.scrollTop = 0;
        if (!rows.length) {
            npcGrid.append(element('span', 'empty-state', total ? 'No results on this page. Go back.' : 'No NPCs match.'));
        }
        rows.forEach((row, index) => {
            const { label, handle } = row;
            const card = element('button', 'button secondary');
            card.type = 'button';
            card.setAttribute('aria-pressed', 'false');
            const initial = element('span', 'npc-initial', String.fromCodePoint(label.codePointAt(0)).toUpperCase());
            initial.setAttribute('aria-hidden', 'true');
            const copy = element('span', 'npc-copy');
            copy.append(element('strong', '', label));
            if (knownCards) {
                card.classList.add('npc-card');
                if (row.portrait) {
                    // Keep the initial if the thumbnail cannot be decoded.
                    const picture = document.createElement('img');
                    picture.alt = '';
                    picture.onerror = () => picture.remove();
                    picture.src = 'data:image/jpeg;base64,' + row.portrait;
                    initial.append(picture);
                }
                copy.append(element('small', '', row.role || 'No role set'),
                    element('span', 'npc-card-profile', cardProfile(row.profile)));
                if (row.favourite || row.locked) {
                    const flags = element('span', 'npc-card-flags');
                    if (row.favourite) flags.append(element('span', 'npc-card-flag good', 'Favourite'));
                    if (row.locked) flags.append(element('span', 'npc-card-flag', 'Locked'));
                    copy.append(flags);
                }
            } else {
                copy.append(element('small', '', 'Result ' + (knownOffset + index + 1)));
            }
            card.append(initial, copy);
            card.onclick = () => {
                if (card.parentNode !== npcGrid || !knownActive || expired || retired || pending || npcPanel.hidden) return;
                detailIndex = index;
                npcBack.disabled = npcNext.disabled = true;
                if (knownDialog?.showModal && getComputedStyle(knownDialog).getPropertyValue('--known-ready')) {
                    // Keep the grid visible behind the dialog without retaining the consumed click handlers.
                    for (const result of npcGrid.children) result.onclick = null;
                    byId('known-title').textContent = 'Known NPC · Result ' + (knownOffset + index + 1);
                    identity.textContent = 'Checking known NPC...';
                    hideHelp();
                    knownDialog.showModal();
                } else {
                    // Inline detail leaves the filter reachable while the selection is fixed.
                    if (knownProfiles) profileFilter.disabled = true;
                    const back = element('button', 'button secondary compact', 'Back To Results');
                    back.type = 'button';
                    back.onclick = () => { if (back.parentNode === npcGrid) returnToResults(); };
                    npcGrid.replaceChildren(back);
                    byId('npc-count').textContent = byId('npc-position').textContent = '';
                    back.focus();
                }
                message('Checking known NPC...');
                requestKnown('detail', { handle });
            };
            npcGrid.append(card);
        });
        if (moveFocus && document.activeElement === npcSearch) npcGrid.children[returnIndex]?.focus();
    }

    wheel.onclick = () => { if (knownActive) readNpcs(); };
    known.onclick = () => {
        if (scope.hidden || knownActive || expired || retired || pending || npcPanel.hidden) return;
        clearNpcs();
        setScope(true);
        restoreRefresh = false;
        refresh.disabled = npcSearch.disabled = false;
        lookup(0);
    };

    function clearNpcs() {
        resetNpcEditor();
        if (knownActive) {
            clearKnown();
            setScope(false);
        }
        clearTimeout(npcTimer);
        npcPending = false;
        npcRows = [];
        npcStart = 0;
        npcSearch.value = '';
        npcSearch.disabled = npcBack.disabled = npcNext.disabled = true;
        npcGrid.replaceChildren();
        byId('npc-count').textContent = byId('npc-position').textContent = npcDetail.textContent = '';
    }

    // Keep duplicate names distinct by wheel position. Selection never leaves the page.
    function drawNpcs() {
        npcGrid.scrollTop = 0;
        const query = npcSearch.value.trim().toLowerCase();
        const matches = npcRows.filter(row => row.name.toLowerCase().includes(query));
        npcGrid.replaceChildren();
        npcDetail.textContent = '';
        byId('npc-count').textContent = matches.length ? matches.length + ' of ' + npcRows.length + ' NPCs' : 'No NPCs match.';
        npcBack.disabled = !npcStart;
        npcNext.disabled = npcStart + 6 >= matches.length;
        byId('npc-position').textContent = matches.length ? 'Page ' + (1 + npcStart / 6) + ' of ' + Math.ceil(matches.length / 6) : '';
        for (const row of matches.slice(npcStart, npcStart + 6)) {
            const card = document.createElement('button');
            card.type = 'button';
            card.className = 'button secondary';
            const initial = element('span', 'npc-initial', String.fromCodePoint(row.name.codePointAt(0)).toUpperCase());
            initial.setAttribute('aria-hidden', 'true');
            const copy = element('span', 'npc-copy');
            const role = document.createElement('small');
            role.textContent = row.index ? 'Group Member ' + (row.index + 1) : 'Menu Target';
            copy.append(element('strong', '', row.name), role);
            card.append(initial, copy);
            card.setAttribute('aria-pressed', 'false');
            card.onclick = () => {
                if (card.parentNode !== npcGrid) return;
                for (const item of npcGrid.children) item.setAttribute('aria-pressed', String(item === card));
                npcDetail.textContent = row.name + ' · ' + role.textContent + ' · Read-only';
                addEditor(npcDetail, 'group:' + npcRequest + ':' + row.index);
                const target = 'group:' + npcRequest + ':' + row.index;
                openNpcEditor(target, target, () => { if (card.isConnected) card.focus(); });
            };
            npcGrid.append(card);
        }
    }
    npcSearch.oninput = () => {
        if (knownActive) return lookup(0, 350);
        npcStart = 0;
        drawNpcs();
    };
    for (const button of [npcBack, npcNext]) button.onclick = () => {
        if (knownActive) return lookup(knownOffset + (button === npcNext ? knownPage() : -knownPage()), 0, true);
        npcStart += button === npcNext ? 6 : -6;
        drawNpcs();
        npcGrid.firstElementChild?.focus();
    };

    function receiveNpcs(data) {
        if (npcPanel.hidden || expired || !confirmed || data.request !== npcRequest ||
            data.opening !== confirmed.opening || data.generation !== confirmed.generation ||
            (!npcPending && !(data.ok === false && npcRows.length))) return;
        // Revocation can remove the focused card or disable the search and pager.
        if (npcPanel.contains(document.activeElement)) restoreRefresh = true;
        const openFirst = npcOpenPending;
        npcOpenPending = false;
        clearNpcs();
        restoreReadFocus();
        if (data.ok !== true || !Array.isArray(data.names) || !data.names.length || data.names.length > 16 ||
            !data.names.every(name => typeof name === 'string' && name.length && name.length <= 4096)) {
            message('NPCs unavailable. Reopen Settings from a current NPC group.', true);
            return;
        }
        npcRows = data.names.map((name, index) => ({ name, index }));
        npcSearch.disabled = false;
        drawNpcs();
        message('Read-only · Select an NPC to inspect its place in the group.');
        // The wheel's own NPC is row 0. Closing an editor opened from the wheel closes Settings.
        if (openFirst) openNpcEditor('group:' + npcRequest + ':0', 'group:' + npcRequest + ':0', () => send('close'));
    }

    function readNpcs() {
        if (npcPending || !confirmed || pending || expired) return;
        restoreRefresh = document.activeElement === refresh;
        clearNpcs();
        message('Checking available NPCs...');
        refresh.disabled = npcPending = true;
        const command = { type: 'settings.npcs.v1', opening: confirmed.opening,
            generation: confirmed.generation, request: ++npcRequest };
        npcTimer = setTimeout(() => receiveNpcs(command), 10000);
        try { window.synthMcmCommand(JSON.stringify(command)); }
        catch { receiveNpcs(command); }
    }

    // NPC editor: in-game NPC tabs. Roleplay and Details saves go through the web NPC editor's save path.
    // The view never sends a revision or placement. The host binds a save to its last read of the listed NPC.
    const npcEditor = byId('npc-editor'), npcEditorSave = byId('npc-editor-save');
    const NPC_TEXT_LIMIT = 8000, NPC_COMMAND_LIMIT = 31000;
    const NPC_FIELDS = [
        ['core', 'Identity', 4, 'roleplay'], ['npc_static_bio', 'Biography', 5, 'roleplay'],
        ['appearance', 'Appearance', 4, 'roleplay'], ['personality', 'Personality', 4, 'roleplay'],
        ['occupation', 'Occupation', 3, 'roleplay'], ['speechstyle', 'Speech Style', 4, 'roleplay'],
        ['voiceid', 'Voice Type', 0, 'info'], ['tags', 'Tags', 2, 'info'],
        ['worldknowledge_tags', 'World Knowledge Tags', 3, 'info'], ['emote_moods', 'Emote Moods', 3, 'info'],
    ];
    const NPC_SHOWN = [['gender', 'Gender'], ['race', 'Race'], ['base', 'Base ID'], ['refid', 'Reference ID']];
    const NPC_WEB_NOTE = 'Too long or not text: not editable here. Edit it in the SYNTH web settings.';
    const DEFAULT_VOICE_FILTERS = [
        { value: '', label: 'None (Natural)' },
        { value: 'power_armor', label: 'Power Armor Helmet' },
        { value: 'robot', label: 'Robot / Synth Vocoder' },
        { value: 'radio', label: 'Pip-Boy Radio' },
        { value: 'ghoul', label: 'Raspy / Ghoul' },
        { value: 'helmet', label: 'Gas Mask / Respirator' },
        { value: 'intercom', label: 'Vault Intercom / PA' },
        { value: 'holotape', label: 'Holotape Playback' },
        { value: 'stealth', label: 'Low Whisper / Stealth' }
    ];
    let npcEditorReady = false, npcOpenPending = false, npcEditRequest = 0, npcEditTimer;
    // target: the listed NPC; work: the unanswered command; blocked: a save outcome that needs a fresh read.
    const npcEdit = { target: '', web: '', snapshot: null, work: null, blocked: '', tab: 'roleplay', onClose: null,
        draft: new Map(), inputs: new Map(), extended: null, voiceFilterDraft: null, voiceFilterSaving: false,
        extendedLoading: false, sessionEpoch: 0, extendedToken: 0, voiceFilterToken: 0,
        moveBusy: false, moveNote: '', moveKind: '' };

    // Build the field controls once. Text inputs keep their caret; renders only change values and states.
    if (npcEditor) {
        for (const [column, label, rows, tab] of NPC_FIELDS) {
            const field = element('label', 'npc-field');
            const control = rows ? document.createElement('textarea') : document.createElement('input');
            if (rows) control.rows = rows;
            else control.type = 'text';
            control.dataset.column = column;
            const note = element('small', 'npc-field-note');
            field.append(element('span', '', label), control, note);
            byId(tab === 'roleplay' ? 'npc-roleplay-fields' : 'npc-info-fields').append(field);
            npcEdit.inputs.set(column, { field, control, note, label });
            control.oninput = () => {
                const stored = npcEdit.snapshot?.texts[column];
                if (typeof stored !== 'string') return;
                if (control.value === stored) npcEdit.draft.delete(column);
                else npcEdit.draft.set(column, control.value);
                markNpcField(column);
                updateNpcActions();
            };
        }
        const shown = byId('npc-info-shown');
        for (const [key, label] of NPC_SHOWN) {
            const field = element('label', 'npc-field');
            const control = document.createElement('input');
            control.type = 'text';
            control.readOnly = true;
            control.dataset.shown = key;
            field.append(element('span', '', label), control);
            shown.append(field);
        }
        npcEditor.querySelectorAll('.npc-editor-tab').forEach(tab => {
            tab.onclick = () => showNpcTab(tab.dataset.tab);
            tab.onkeydown = event => {
                if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
                const tabs = [...npcEditor.querySelectorAll('.npc-editor-tab')];
                const next = tabs[(tabs.indexOf(tab) + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
                showNpcTab(next.dataset.tab);
                next.focus();
            };
        });
        byId('npc-editor-close').onclick = byId('npc-editor-cancel').onclick = () => requestCloseNpcEditor();
        npcEditor.oncancel = event => {
            event.preventDefault();
            requestCloseNpcEditor();
        };
        byId('npc-editor-refresh').onclick = () => refreshNpcTab();
        npcEditorSave.onclick = () => saveNpcEditor();
        byId('npc-editor-web').onclick = event => openWeb(event, npcEdit.web);
    }

    // The editor needs a host that answers settings.npc.v1 and a dialog the page can show.
    function npcEditorAvailable() {
        return npcEditorReady && !!npcEditor?.showModal &&
            getComputedStyle(npcEditor).getPropertyValue('--npc-editor-ready').trim() === '1';
    }

    function npcStatus(text, error = false) {
        const status = byId('npc-editor-status');
        status.textContent = text;
        status.classList.toggle('error', error);
    }

    function utf8Bytes(text) {
        return new TextEncoder().encode(text).length;
    }

    // A value the host and server accept: at most 8000 bytes; the voice type is one line of 256 characters.
    function npcFieldProblem(column, value) {
        if (value.includes('\0')) return 'Remove the NUL character.';
        if (column === 'voiceid') {
            if ([...value].length > 256) return 'At most 256 characters.';
            if (/[\x00-\x1f\x7f]/u.test(value)) return 'One line, without control characters.';
            return '';
        }
        return utf8Bytes(value) > NPC_TEXT_LIMIT ? 'Too long. Shorten it to save here, or edit it on the web.' : '';
    }

    function markNpcField(column) {
        const { field, note, control } = npcEdit.inputs.get(column);
        const stored = npcEdit.snapshot?.texts[column];
        const problem = npcEdit.draft.has(column) ? npcFieldProblem(column, control.value) : '';
        field.classList.toggle('is-dirty', npcEdit.draft.has(column));
        field.classList.toggle('has-error', !!problem);
        note.textContent = problem || (npcEdit.snapshot && stored === null ? NPC_WEB_NOTE : '');
    }

    function npcHasVoiceFilterEdit() {
        const stored = npcEdit.extended?.voiceFilter?.value ?? '';
        return npcEdit.voiceFilterDraft !== null && npcEdit.voiceFilterDraft !== stored;
    }

    function npcHasAnyDraft() {
        return npcEdit.draft.size > 0 || npcHasVoiceFilterEdit();
    }

    function updateNpcActions() {
        const invalid = [...npcEdit.draft.keys()].some(column => npcFieldProblem(column, npcEdit.draft.get(column)));
        const hasChanges = npcHasAnyDraft();
        npcEditorSave.disabled = !npcEdit.snapshot || !hasChanges || invalid || !!npcEdit.work || !!npcEdit.blocked || npcEdit.voiceFilterSaving || npcEdit.extendedLoading;
        // Save belongs to Roleplay and Details only.
        npcEditorSave.hidden = !['roleplay', 'info'].includes(npcEdit.tab);
        const travel = npcEdit.extended?.travel;
        const present = travel ? travel.present === true : true;
        const canReturn = travel ? travel.canReturn === true : false;
        const busyMove = !npcCanAsk() || npcEdit.moveBusy;
        const visitBtn = byId('npc-visit'), teleportBtn = byId('npc-teleport'), returnBtn = byId('npc-return');
        if (visitBtn) visitBtn.disabled = busyMove || !present;
        if (teleportBtn) teleportBtn.disabled = busyMove || !present;
        if (returnBtn) returnBtn.disabled = busyMove || !present || !canReturn;
        const moveStatus = byId('npc-move-status');
        if (moveStatus) {
            moveStatus.textContent = npcEdit.moveNote || (!present && travel ? 'This NPC is not currently loaded in the game world.' : '');
            moveStatus.className = 'npc-editor-note' + (npcEdit.moveKind ? ' ' + npcEdit.moveKind : '');
        }
        const vfSelect = byId('npc-voicefilter');
        if (vfSelect) {
            const vfEditable = (npcEdit.extended?.voiceFilter?.editable ?? true) !== false;
            vfSelect.disabled = !npcEdit.snapshot || !vfEditable || !!npcEdit.work || npcEdit.voiceFilterSaving || npcEdit.extendedLoading;
        }
        byId('npc-editor-refresh').disabled = !!npcEdit.work || npcEdit.moveBusy || npcEdit.voiceFilterSaving || npcEdit.extendedLoading;
        byId('npc-editor-web').hidden = !webLinks || webLinks.hidden || !npcEdit.snapshot || hasChanges || !!npcEdit.work || npcEdit.voiceFilterSaving || npcEdit.extendedLoading;
        const delWeb = byId('history-delete-web');
        if (delWeb) delWeb.hidden = !webLinks || webLinks.hidden || !npcEdit.snapshot || hasChanges || !!npcEdit.work || npcEdit.voiceFilterSaving || npcEdit.extendedLoading;
    }

    function renderNpcPortrait(npc) {
        const holder = byId('editor-portrait');
        const initialSpan = byId('npc-editor-initial');
        if (!holder || !initialSpan) return;
        const letter = npc ? String.fromCodePoint((npc.name.trim() || '?').codePointAt(0)).toUpperCase() : '';
        initialSpan.textContent = letter;
        holder.querySelector('img.npc-portrait-image')?.remove();
        const b64 = npcEdit.extended?.portrait;
        if (typeof b64 === 'string' && b64.length > 0) {
            const img = document.createElement('img');
            img.alt = '';
            img.className = 'npc-portrait-image';
            img.onerror = () => img.remove();
            img.src = 'data:image/jpeg;base64,' + b64;
            holder.append(img);
        }
    }

    function renderVoiceFilterField() {
        const host = byId('npc-voicefilter-field');
        if (!host) return;
        host.replaceChildren();
        const vf = npcEdit.extended?.voiceFilter || { value: '', editable: true, options: DEFAULT_VOICE_FILTERS };
        const currentVal = npcEdit.voiceFilterDraft !== null ? npcEdit.voiceFilterDraft : (vf.value || '');
        const dirty = npcHasVoiceFilterEdit();
        host.className = 'npc-field' + (dirty ? ' is-dirty' : '');
        const label = element('span', '', 'Voice Filter');
        const select = document.createElement('select');
        select.id = 'npc-voicefilter';
        select.dataset.column = 'c:voicefilter';
        select.setAttribute('aria-label', 'Voice Filter');
        select.disabled = !npcEdit.snapshot || !vf.editable || !!npcEdit.work || npcEdit.voiceFilterSaving || npcEdit.extendedLoading;
        const opts = Array.isArray(vf.options) && vf.options.length ? vf.options : DEFAULT_VOICE_FILTERS;
        for (const opt of opts) select.add(new Option(opt.label, opt.value));
        if (currentVal && ![...select.options].some(o => o.value === currentVal)) {
            select.add(new Option(currentVal + ' (Stored)', currentVal));
        }
        select.value = currentVal;
        select.onchange = () => {
            npcEdit.voiceFilterDraft = select.value;
            host.classList.toggle('is-dirty', npcHasVoiceFilterEdit());
            updateNpcActions();
        };
        host.append(label, select);
    }

    function loadNpcExtended(npcId, historyOffset = 0) {
        if (!npcId || !npcEditor.open) return;
        const epoch = npcEdit.sessionEpoch;
        const token = ++npcEdit.extendedToken;
        npcEdit.extendedLoading = true;
        updateNpcActions();
        serverRequest({ op: 'npc.detail', npc_id: npcId, history_offset: historyOffset }).then(data => {
            if (epoch !== npcEdit.sessionEpoch || token !== npcEdit.extendedToken) return;
            if (!npcEditor.open || npcEdit.snapshot?.id !== npcId || !data || data.ok !== true) return;
            npcEdit.extended = data;
            if (data.schedules) {
                npcSchedules = data.schedules;
                npcSchedulesState = 'ready';
            }
            if (data.history) {
                Object.assign(npcHist, {
                    loaded: true, state: 'ready', available: data.history.available !== false,
                    events: Array.isArray(data.history.events) ? data.history.events : [],
                    total: Number(data.history.total) || 0,
                    offset: Number(data.history.offset) || 0
                });
            }
            renderNpcEditor();
        }).catch(() => {
            // Extended details are optional; native readback remains fully functional.
        }).finally(() => {
            if (epoch !== npcEdit.sessionEpoch || token !== npcEdit.extendedToken) return;
            npcEdit.extendedLoading = false;
            updateNpcActions();
        });
    }

    function showNpcTab(tab) {
        if (npcEdit.tab !== tab) npcEditor.querySelector('.npc-editor-content').scrollTop = 0;
        npcEdit.tab = tab;
        npcEditor.querySelectorAll('.npc-editor-tab').forEach(button => {
            const active = button.dataset.tab === tab;
            button.classList.toggle('active', active);
            button.setAttribute('aria-selected', String(active));
            button.tabIndex = active ? 0 : -1;
        });
        for (const name of ['roleplay', 'info', 'actions', 'schedules', 'history'])
            byId('npc-tab-' + name).hidden = !npcEdit.snapshot || tab !== name;
        startNpcTab();
        updateNpcActions();
    }

    // Show the last snapshot with any kept edits over it.
    function renderNpcEditor() {
        const npc = npcEdit.snapshot;
        const loading = byId('npc-editor-loading');
        loading.hidden = !!npc;
        if (npc) {
            byId('npc-editor-title').textContent = npc.name.trim() || 'NPC Profile';
            renderNpcPortrait(npc);
            byId('npc-editor-subtitle').textContent = [npc.race.trim(), npc.profile].filter(Boolean).join(' · ');
            for (const [column, { control }] of npcEdit.inputs) {
                const stored = npc.texts[column];
                control.disabled = stored === null;
                control.value = npcEdit.draft.has(column) ? npcEdit.draft.get(column) : stored ?? '';
                markNpcField(column);
            }
            renderVoiceFilterField();
            byId('npc-goals').value = npc.goals ?? '';
            byId('npc-goals').nextElementSibling.textContent = npc.goals === null ? NPC_WEB_NOTE : 'Goals are read-only here.';
            npcEditor.querySelectorAll('[data-shown]').forEach(control => { control.value = npc[control.dataset.shown]; });
        }
        showNpcTab(npcEdit.tab);
        renderSchedules();
        renderHistory();
        updateNpcActions();
    }

    function validNpcSnapshot(npc) {
        const text = (value, limit) => typeof value === 'string' && value.length <= limit;
        return !!npc && Number.isSafeInteger(npc.id) && npc.id > 0 && /^[a-f0-9]{64}$/.test(npc.revision) &&
            ['name', 'gender', 'race', 'base', 'refid'].every(key => text(npc[key], 512)) &&
            (npc.profile === null || text(npc.profile, 512)) && (npc.goals === null || text(npc.goals, NPC_TEXT_LIMIT)) &&
            !!npc.texts && NPC_FIELDS.every(([column]) => npc.texts[column] === null || text(npc.texts[column], NPC_TEXT_LIMIT));
    }

    function sendNpcEditor(op, fields) {
        if (!confirmed || npcEdit.work) return false;
        const command = { type: 'settings.npc.v1', opening: confirmed.opening, generation: confirmed.generation,
            request: npcEditRequest + 1, editor: op, ...fields };
        let text;
        try { text = JSON.stringify(command); } catch { return false; }
        if (op === 'save' && utf8Bytes(text) > NPC_COMMAND_LIMIT) {
            npcStatus('This batch is too large. Shorten or undo some edits, then save again.', true);
            return false;
        }
        npcEditRequest = command.request;
        npcEdit.work = command;
        npcEditTimer = setTimeout(() => receiveNpcEditor({ ...command, ok: false }), 10000);
        try {
            if (window.synthMcmCommand(text) === false) receiveNpcEditor({ ...command, ok: false });
        } catch { receiveNpcEditor({ ...command, ok: false }); }
        return npcEdit.work === command;
    }

    function readNpcEditor() {
        if (!npcEditor.open || npcEdit.work) return;
        npcStatus(npcEdit.snapshot ? 'Refreshing...' : '');
        if (!npcEdit.snapshot) byId('npc-editor-loading').textContent = 'Loading NPC...';
        sendNpcEditor('read', { target: npcEdit.target });
        updateNpcActions();
    }

    function persistNpcVoiceFilter() {
        if (!npcHasVoiceFilterEdit() || !npcEdit.snapshot) return Promise.resolve({ stale: false, saved: false });
        const nextFilter = npcEdit.voiceFilterDraft;
        const epoch = npcEdit.sessionEpoch;
        const token = ++npcEdit.voiceFilterToken;
        npcEdit.voiceFilterSaving = true;
        updateNpcActions();
        return serverRequest({ op: 'npc.save_extended', npc_id: npcEdit.snapshot.id, voicefilter: nextFilter }).then(res => {
            if (epoch !== npcEdit.sessionEpoch || token !== npcEdit.voiceFilterToken) {
                return { stale: true, saved: false };
            }
            if (res && res.ok === true) {
                if (npcEdit.extended?.voiceFilter) npcEdit.extended.voiceFilter.value = nextFilter;
                npcEdit.voiceFilterDraft = null;
                return { stale: false, saved: true };
            }
            throw new Error(res?.error || res?.message || 'Voice filter could not be saved.');
        }).catch(err => {
            if (epoch !== npcEdit.sessionEpoch || token !== npcEdit.voiceFilterToken) {
                return { stale: true, saved: false };
            }
            throw err;
        }).finally(() => {
            if (epoch !== npcEdit.sessionEpoch || token !== npcEdit.voiceFilterToken) return;
            npcEdit.voiceFilterSaving = false;
            updateNpcActions();
        });
    }

    function saveNpcEditor() {
        if (npcEditorSave.disabled || npcEdit.voiceFilterSaving || npcEdit.extendedLoading) return;
        if (!npcEdit.draft.size && npcHasVoiceFilterEdit()) {
            const epoch = npcEdit.sessionEpoch;
            npcStatus('Saving voice filter...');
            persistNpcVoiceFilter().then(result => {
                if (result?.stale || epoch !== npcEdit.sessionEpoch) return;
                npcStatus('Saved voice filter.');
                renderNpcEditor();
            }).catch(err => {
                if (epoch !== npcEdit.sessionEpoch) return;
                npcStatus('Not saved. ' + (err?.message || 'Try again.'), true);
                renderNpcEditor();
            });
            return;
        }
        const columns = Object.fromEntries(npcEdit.draft);
        const alsoVoiceFilter = npcHasVoiceFilterEdit();
        if (!sendNpcEditor('save', { base: npcEditRequest, columns })) return;
        npcEdit.pendingVoiceFilter = alsoVoiceFilter;
        npcStatus('Saving...');
        updateNpcActions();
    }

    function receiveNpcEditor(data) {
        const work = npcEdit.work;
        if (!work || !npcEditor.open || data.request !== work.request || data.opening !== work.opening ||
            data.generation !== work.generation || data.editor !== work.editor) return;
        clearTimeout(npcEditTimer);
        npcEdit.work = null;
        if (work.editor === 'history' || work.editor === 'historyAdd') return receiveNpcHistory(work, data);
        if (work.editor !== 'read' && work.editor !== 'save') return receiveNpcTab(work, data);
        const npc = data.values?.npc;
        const outcomes = work.editor === 'read' ? ['read'] : ['saved', 'conflict', 'refused'];
        if (data.ok !== true || !outcomes.includes(data.outcome) || !validNpcSnapshot(npc) ||
            (npcEdit.snapshot && npc.id !== npcEdit.snapshot.id)) {
            if (work.editor === 'save') {
                // The host forgets its read after a lost reply. Only a fresh read can show what was stored.
                npcEdit.blocked = 'unknown';
                npcStatus('Not sure the save worked. Press Refresh to check.', true);
            } else if (!npcEdit.snapshot) {
                byId('npc-editor-loading').textContent = 'This NPC is unavailable. Press Refresh to try again.';
                npcStatus('');
            } else {
                // The host forgets its read on a failed or late reply, so a save must wait for a good read.
                npcEdit.blocked = 'read';
                npcStatus('This NPC is unavailable. Press Refresh to try again.', true);
            }
            renderNpcEditor();
            return;
        }
        npcEdit.snapshot = npc;
        if (data.outcome === 'read') {
            npcEdit.blocked = '';
            // Kept edits that now match the stored value are no longer changes.
            let dropped = 0;
            for (const [column, value] of npcEdit.draft) {
                if (npc.texts[column] === null) dropped++;
                if (npc.texts[column] === value || npc.texts[column] === null) npcEdit.draft.delete(column);
            }
            npcStatus(dropped ? (dropped === 1 ? '1 edit' : dropped + ' edits') + ' dropped: now too long to edit here. Edit it on the web.' :
                npcEdit.draft.size ? 'Refreshed. Your edits are kept.' : '', dropped > 0);
            loadNpcExtended(npc.id, npcHist.offset);
        } else if (data.outcome === 'saved') {
            const saved = Object.keys(work.columns).length;
            for (const [column, value] of Object.entries(work.columns)) if (npcEdit.draft.get(column) === value) npcEdit.draft.delete(column);
            const followUpVoiceFilter = !!npcEdit.pendingVoiceFilter && npcHasVoiceFilterEdit();
            npcEdit.pendingVoiceFilter = false;
            if (followUpVoiceFilter) {
                const epoch = npcEdit.sessionEpoch;
                npcStatus('Saving voice filter...');
                renderNpcEditor();
                persistNpcVoiceFilter().then(result => {
                    if (result?.stale || epoch !== npcEdit.sessionEpoch) return;
                    const total = saved + 1;
                    npcStatus(total === 1 ? 'Saved 1 change.' : 'Saved ' + total + ' changes.');
                    renderNpcEditor();
                }).catch(err => {
                    if (epoch !== npcEdit.sessionEpoch) return;
                    npcStatus('Saved text, but voice filter failed: ' + (err?.message || 'Try again.'), true);
                    renderNpcEditor();
                });
                return;
            }
            npcStatus(saved === 1 ? 'Saved 1 change.' : 'Saved ' + saved + ' changes.');
        } else if (data.outcome === 'conflict') {
            npcEdit.pendingVoiceFilter = false;
            npcEdit.blocked = 'conflict';
            npcStatus('Not saved. It changed on the server meanwhile. Press Refresh, check the value and save again.', true);
        } else {
            npcEdit.pendingVoiceFilter = false;
            npcStatus('Not saved. ' + data.message, true);
        }
        renderNpcEditor();
    }

    // Open the editor over the NPC list. onClose returns focus or re-reads the list behind it.
    function openNpcEditor(target, web, onClose) {
        if (!npcEditorAvailable() || npcEditor.open || !confirmed || expired || retired || pending) return false;
        clearTimeout(npcEditTimer);
        npcEdit.sessionEpoch += 1;
        npcEdit.extendedToken += 1;
        npcEdit.voiceFilterToken += 1;
        Object.assign(npcEdit, { target, web, snapshot: null, work: null, blocked: '', tab: 'roleplay', onClose,
            extended: null, voiceFilterDraft: null, voiceFilterSaving: false, extendedLoading: false,
            moveBusy: false, moveNote: '', moveKind: '' });
        npcEdit.draft.clear();
        resetNpcTabs();
        resetNpcHistory();
        byId('npc-editor-title').textContent = 'NPC Profile';
        byId('npc-editor-subtitle').textContent = byId('npc-editor-initial').textContent = '';
        byId('editor-portrait')?.querySelector('img.npc-portrait-image')?.remove();
        hideHelp();
        npcEditor.showModal();
        npcEditor.querySelector('.npc-editor-content').scrollTop = 0;
        readNpcEditor();
        renderNpcEditor();
        npcEditor.querySelector('.npc-editor-tab.active')?.focus();
        return true;
    }

    // Close without a callback when the list itself is being cleared.
    function resetNpcEditor() {
        clearTimeout(npcEditTimer);
        npcEdit.sessionEpoch += 1;
        npcEdit.extendedToken += 1;
        npcEdit.voiceFilterToken += 1;
        npcEdit.work = npcEdit.snapshot = npcEdit.onClose = null;
        npcEdit.draft.clear();
        npcEdit.voiceFilterDraft = null;
        npcEdit.voiceFilterSaving = false;
        npcEdit.extendedLoading = false;
        if (review?.open && npcEditor?.open) review.close();
        if (npcEditor?.open) npcEditor.close();
    }

    function closeNpcEditor() {
        const onClose = npcEdit.onClose;
        resetNpcEditor();
        onClose?.();
    }

    // What the NPC unsaved-changes confirmation leads to when Discard is pressed: '' to close, or 'visit' for Go To NPC.
    let npcUnsavedThen = '';
    let focusBeforeNpcReview = null;

    function openNpcUnsaved(then) {
        if (!npcEditor.open || review.open) return;
        npcUnsavedThen = then || '';
        focusBeforeNpcReview = document.activeElement;
        const titleEl = byId('review-title');
        const first = byId('review-first'), rest = byId('review-rest'), more = byId('review-more');
        const keepBtn = byId('review-keep'), discardBtn = byId('review-discard');
        const name = npcEdit.snapshot?.name.trim() || 'NPC';
        const changedLabels = [...npcEdit.draft.keys()].map(col => npcEdit.inputs.get(col).label);
        if (npcHasVoiceFilterEdit()) changedLabels.push('Voice Filter');
        titleEl.textContent = 'Discard Unsaved Changes?';
        byId('review-summary').textContent = (changedLabels.length === 1 ? '1 unsaved change' : changedLabels.length + ' unsaved changes') +
            ' will be lost.';
        first.replaceChildren();
        rest.replaceChildren();
        changedLabels.forEach((label, index) => {
            const item = element('li', '', label);
            item.append(element('span', '', ' · ' + name));
            (index < 3 ? first : rest).append(item);
        });
        more.hidden = !rest.childElementCount;
        const expand = expanded => {
            rest.hidden = !expanded;
            more.setAttribute('aria-expanded', String(expanded));
            more.textContent = expanded ? 'Show Fewer' : 'Show ' + rest.childElementCount + ' More';
        };
        expand(false);
        more.onclick = () => expand(rest.hidden);
        keepBtn.textContent = 'Keep Editing';
        discardBtn.textContent = npcUnsavedThen === 'visit'
            ? (changedLabels.length ? 'Discard And Go To NPC' : 'Go To NPC')
            : 'Discard And Close';
        let restoreFocusOnClose = true;
        let cleaned = false;
        const cleanup = () => {
            if (cleaned) return;
            cleaned = true;
            npcUnsavedThen = '';
            titleEl.textContent = 'Discard Unsaved Changes?';
            keepBtn.textContent = 'Keep Editing';
            discardBtn.textContent = 'Discard And Close';
            const target = focusBeforeNpcReview;
            focusBeforeNpcReview = null;
            if (restoreFocusOnClose && target && typeof target.focus === 'function' && document.contains(target) && !target.disabled) {
                target.focus();
            }
        };
        review.addEventListener('close', cleanup, { once: true });
        keepBtn.onclick = () => {
            review.close();
            cleanup();
        };
        discardBtn.onclick = () => {
            if (!review.open) return;
            const action = npcUnsavedThen;
            restoreFocusOnClose = false;
            review.close();
            cleanup();
            if (action === 'visit') {
                // Keep local edits intact until the host confirms the move or closes the window.
                sendNpcVisit();
                return;
            }
            closeNpcEditor();
        };
        review.showModal();
        first.parentElement.scrollTop = 0;
        keepBtn.focus();
    }

    function requestCloseNpcEditor() {
        if (!npcEditor.open) return;
        if (['save', 'historyAdd'].includes(npcEdit.work?.editor)) return npcStatus('A save is still running.', true);
        if (byId('history-text')?.value.trim()) return npcStatus('Add or clear the History note before closing the NPC.', true);
        if (!npcHasAnyDraft()) return closeNpcEditor();
        openNpcUnsaved('');
    }

    // NPC editor tabs: Actions, Schedules and History. Every request follows the last answered one; the host
    // keeps the placement. A failed reply makes the host forget it until an NPC read.
    let npcSchedules = null, npcSchedulesState = '';

    function resetNpcTabs() {
        npcSchedules = null;
        npcSchedulesState = '';
    }

    // A tab request may start only after a good NPC read and while nothing else is running.
    function npcCanAsk() {
        return npcEditor.open && !!npcEdit.snapshot && !npcEdit.work && !npcEdit.blocked &&
            !npcEdit.voiceFilterSaving && !npcEdit.extendedLoading;
    }

    // Load the shown tab's data the first time it is shown, or after a failure was cleared by a read.
    function startNpcTab() {
        if (!npcCanAsk()) return;
        if (npcEdit.tab === 'schedules' && (!npcSchedules || npcSchedulesState === 'error')) {
            readSchedules();
        } else if (npcEdit.tab === 'history' && (!npcHist.loaded || npcHist.state === 'error')) {
            readHistory(npcHist.offset);
        }
    }

    function refreshNpcTab() {
        if (npcEdit.work) return;
        if (!npcEdit.snapshot || npcEdit.blocked || !['schedules', 'history'].includes(npcEdit.tab)) return readNpcEditor();
        if (npcEdit.tab === 'schedules') return readSchedules();
        return readHistory(npcHist.offset);
    }

    function readSchedules() {
        if (!npcCanAsk() || !sendNpcEditor('schedules', { base: npcEditRequest })) return;
        npcSchedulesState = 'loading';
        renderSchedules();
    }

    const ACTIVITY = { sleep: 'Sleep', work: 'Work', meet: 'Meet' };
    const clockOf = minute => String(Math.floor(((minute % 1440) + 1440) % 1440 / 60)).padStart(2, '0') + ':' + String(((minute % 60) + 60) % 60).padStart(2, '0');
    const lengthOf = mins => {
        const h = Math.floor(mins / 60), r = mins % 60;
        return h ? h + ' h' + (r ? ' ' + r + ' min' : '') : r + ' min';
    };
    function renderSchedules() {
        const list = byId('schedules-list');
        list.replaceChildren();
        const entries = npcSchedules?.entries ?? [];
        const vanilla = Array.isArray(npcSchedules?.vanilla) ? npcSchedules.vanilla : [];
        const maxQuota = typeof npcSchedules?.max === 'number' ? npcSchedules.max : 6;
        byId('schedules-count').textContent = npcSchedules?.available
            ? entries.length + ' of ' + maxQuota + ' SYNTH schedules used'
            : 'Schedules';
        byId('schedules-web').hidden = !webLinks || webLinks.hidden || !npcSchedules || npcHasAnyDraft();
        if (npcSchedulesState !== 'ready') {
            list.append(element('p', 'npc-editor-note' + (npcSchedulesState === 'error' ? ' error' : ''), npcSchedulesState === 'loading' ?
                'Loading schedules...' : 'The schedules could not be read. Press Refresh to try again.'));
            return;
        }
        if (!npcSchedules.available && !vanilla.length) {
            list.append(element('p', 'npc-editor-note', 'Schedules are not available for this NPC.'));
            return;
        }
        if (!entries.length && !vanilla.length) {
            list.append(element('p', 'npc-editor-note', 'This NPC has no schedules in this playthrough.'));
            return;
        }
        const hour = value => String(value).padStart(2, '0') + ':00';
        for (const entry of entries) {
            const card = element('article', 'npc-schedule');
            const pills = element('div', 'npc-schedule-pills');
            pills.append(element('span', 'npc-pill', 'SYNTH'), element('span', 'npc-pill good', ACTIVITY[entry.activity] || entry.activity));
            if (entry.once) pills.append(element('span', 'npc-pill', 'Once'));
            if (entry.activity === 'meet' && !npcSchedules.meetings) pills.append(element('span', 'npc-pill', 'Meetings Off'));
            if (entry.conflict) pills.append(element('span', 'npc-pill warn', 'Conflict'));
            card.append(pills, element('strong', '', 'From ' + hour(entry.from) + ' to ' + hour(entry.to) +
                (entry.place ? ' at ' + entry.place : '') + '.'));
            if (typeof entry.travel === 'number' && entry.travel > 0 && typeof entry.arrive === 'number') {
                const setsOut = (entry.arrive - entry.travel + 1440) % 1440;
                const leaves = (entry.arrive + (entry.duration || 60)) % 1440;
                card.append(element('p', 'npc-schedule-detail',
                    'Sets out at ' + clockOf(setsOut) + ' (' + lengthOf(entry.travel) + ' of travel), arrives at ' +
                    clockOf(entry.arrive) + (entry.place ? ' at ' + entry.place : '') + ', leaves by ' + clockOf(leaves) + '.'));
            }
            if (entry.conflict) {
                card.append(element('p', 'npc-schedule-conflict', entry.conflict));
            }
            list.append(card);
        }
        for (const pkg of vanilla) {
            const card = element('article', 'npc-schedule');
            const pills = element('div', 'npc-schedule-pills');
            pills.append(element('span', 'npc-pill', 'Fallout 4'));
            card.append(pills, element('strong', '', pkg.label || 'Vanilla AI Package'));
            if (pkg.detail) card.append(element('p', 'npc-schedule-detail', pkg.detail));
            list.append(card);
        }
    }

    // One tab answer. Any failed one leaves the host without its read: Refresh must read the NPC again.
    function receiveNpcTab(work, data) {
        if (work.editor === 'move') {
            if (data.ok === true) {
                if (work.op === 'visit') {
                    npcEdit.draft.clear();
                    npcEdit.voiceFilterDraft = null;
                    npcEdit.moveNote = 'You travelled to this NPC.';
                    npcEdit.moveKind = 'ok';
                    closeNpcEditor();
                    return;
                }
                npcEdit.moveNote = work.op === 'teleport' ? 'This NPC was brought to you.' : 'This NPC was sent back.';
                npcEdit.moveKind = 'ok';
                renderNpcEditor();
                return;
            }
            // Refused or failed move keeps the host's base read and preserves unsaved edits.
            if (typeof work.base === 'number') npcEditRequest = work.base;
            const moveReasons = {
                absent: 'This NPC is not in the world right now.',
                blocked: 'This NPC cannot be moved right now.',
                no_return: 'Nothing to send back. This NPC was not brought here.',
                full: 'Too many NPCs are away from home. Send some of them back first.',
                busy: 'A save is still running. Try again in a moment.'
            };
            const detail = (typeof data.message === 'string' && data.message.trim())
                || (typeof data.outcome === 'string' && moveReasons[data.outcome])
                || 'Press Refresh and try again.';
            npcEdit.moveNote = 'Not moved. ' + detail;
            npcEdit.moveKind = 'error';
            npcStatus(npcEdit.moveNote, true);
            renderNpcEditor();
            return;
        }
        const values = data.values;
        const valid = data.ok === true && !!values && work.editor === 'schedules' &&
            typeof values.available === 'boolean' && Array.isArray(values.entries) &&
            values.entries.every(entry => ACTIVITY[entry?.activity] && Number.isInteger(entry.from) && Number.isInteger(entry.to));
        if (!valid) {
            npcEdit.blocked = 'read';
            if (work.editor === 'schedules') npcSchedulesState = 'error';
            npcStatus('Could not show this. Press Refresh to try again.', true);
        } else {
            npcSchedules = values;
            npcSchedulesState = 'ready';
        }
        renderNpcEditor();
    }

    function sendNpcVisit() {
        if (!npcCanAsk() || npcEdit.moveBusy) return;
        npcEdit.moveNote = 'Working...';
        npcEdit.moveKind = '';
        if (sendNpcEditor('move', { base: npcEditRequest, op: 'visit' })) npcStatus('Closing Settings...');
        updateNpcActions();
    }

    // Bring Here (teleport) and Send Back (return) execute inline without closing Settings; Go To NPC (visit) closes Settings.
    function npcMove(op) {
        if (!npcCanAsk() || npcEdit.moveBusy) return;
        if (op === 'visit') {
            if (npcHasAnyDraft()) return openNpcUnsaved('visit');
            return sendNpcVisit();
        }
        if (!npcEdit.snapshot) return;
        npcEdit.moveBusy = true;
        npcEdit.moveNote = op === 'teleport' ? 'Bringing NPC here...' : 'Sending NPC back...';
        npcEdit.moveKind = '';
        updateNpcActions();
        serverRequest({ op: 'npc.move', npc_id: npcEdit.snapshot.id, action: op }).then(res => {
            npcEdit.moveBusy = false;
            const outcome = res?.outcome || 'unavailable';
            if (npcEdit.extended?.travel && typeof res?.canReturn === 'boolean') {
                npcEdit.extended.travel.canReturn = res.canReturn;
            }
            if (outcome === 'done') {
                npcEdit.moveNote = op === 'teleport' ? 'This NPC was brought to you.' : 'This NPC was sent back.';
                npcEdit.moveKind = 'ok';
            } else if (outcome === 'paused') {
                // Fallback to closing Settings if the game refuses inline travel while paused.
                if (npcHasAnyDraft()) {
                    npcEdit.moveNote = 'Save or undo your edits first. Settings closes to move this NPC.';
                    npcEdit.moveKind = 'error';
                } else if (sendNpcEditor('move', { base: npcEditRequest, op })) {
                    npcStatus('Closing Settings...');
                } else {
                    npcEdit.moveNote = 'The game is paused. Close Settings and try again.';
                    npcEdit.moveKind = 'error';
                }
            } else {
                const reasons = {
                    blocked: 'No clear space was available for the move.',
                    no_return: 'No previous location was saved for this NPC.',
                    full: 'Too many NPCs are waiting to return.',
                    no_actor: 'This NPC is not loaded in this playthrough.',
                    inactive: 'No active game connection for this session.'
                };
                npcEdit.moveNote = 'Not moved. ' + (reasons[outcome] || 'Press Refresh and try again.');
                npcEdit.moveKind = 'error';
            }
            updateNpcActions();
        }).catch(() => {
            npcEdit.moveBusy = false;
            // Fallback to native close-and-move if server inline route is unreachable.
            if (!npcHasAnyDraft() && sendNpcEditor('move', { base: npcEditRequest, op })) {
                npcStatus('Closing Settings...');
            } else {
                npcEdit.moveNote = 'Not moved. Press Refresh and try again.';
                npcEdit.moveKind = 'error';
            }
            updateNpcActions();
        });
    }

    if (npcEditor) {
        npcEditor.querySelectorAll('[data-move]').forEach(button => { button.onclick = () => npcMove(button.dataset.move); });
        byId('schedules-web').onclick = event => openWeb(event, npcEdit.web);
        if (byId('history-delete-web')) byId('history-delete-web').onclick = event => openWeb(event, npcEdit.web || 'npcs');
    }

    // History: page of the NPC's events (all 10 event types) and Add Event. A note is private to this NPC, which remembers it.
    const npcHist = { loaded: false, offset: 0, total: 0, events: [], available: true, state: '' };
    const HISTORY_TYPES = {
        dialogue: 'Dialogue', ambient_dialogue: 'Ambient Dialogue', menu_dialogue: 'Menu Dialogue',
        location: 'Location', 'npc.action': 'NPC Action', 'player.action': 'Player Action',
        'book.read': 'Book Read', 'time.skip': 'Time Skip', 'editor.event': 'Editor Note', other: 'Other'
    };

    function resetNpcHistory() {
        Object.assign(npcHist, { loaded: false, offset: 0, total: 0, events: [], available: true, state: '' });
        if (byId('history-text')) {
            byId('history-text').value = '';
            byId('history-note').textContent = '';
            byId('history-type').value = '';
        }
    }

    function readHistory(offset) {
        if (!npcCanAsk()) return;
        if (npcEdit.snapshot && npcEdit.extended) {
            Object.assign(npcHist, { loaded: true, offset, state: 'loading' });
            historyNote('');
            renderHistory();
            loadNpcExtended(npcEdit.snapshot.id, offset);
            return;
        }
        if (!sendNpcEditor('history', { base: npcEditRequest, offset })) return;
        Object.assign(npcHist, { loaded: true, offset, state: 'loading' });
        historyNote('');
        renderHistory();
    }

    function historyNote(text, error = false) {
        byId('history-note').textContent = text;
        byId('history-note').classList.toggle('error', error);
    }

    function addHistoryEvent() {
        const note = byId('history-text').value.trim();
        if (!note || [...note].length > 4000 || note.includes('\0')) return historyNote('Write between 1 and 4000 characters.', true);
        if (!npcCanAsk() || !sendNpcEditor('historyAdd', { base: npcEditRequest, text: note })) return;
        historyNote('Adding...');
        renderHistory();
    }

    // The loaded page; the type filter filters the shown page across all 10 event types.
    function renderHistory() {
        const list = byId('history-list');
        if (!list) return;
        list.replaceChildren();
        const ask = npcCanAsk();
        byId('history-add').disabled = !ask || npcHist.state !== 'ready' || !npcHist.available;
        byId('history-type').disabled = npcHist.state !== 'ready';
        const pages = Math.max(1, Math.ceil(npcHist.total / 25));
        byId('history-paging').hidden = npcHist.state !== 'ready' || !npcHist.available || !npcHist.total;
        byId('history-page').textContent = 'Page ' + Math.min(npcHist.offset / 25 + 1, pages) + ' of ' + pages + ' (' +
            npcHist.total + (npcHist.total === 1 ? ' event)' : ' events)');
        byId('history-newer').disabled = !ask || !npcHist.offset;
        byId('history-older').disabled = !ask || npcHist.offset + 25 >= Math.min(npcHist.total, 100025);
        const note = text => list.append(element('p', 'npc-editor-note', text));
        if (npcHist.state === 'loading') return note('Loading history...');
        if (npcHist.state === 'error') return note('The history could not be read. Press Refresh to try again.');
        if (npcHist.state !== 'ready') return;
        if (!npcHist.available) return note('Missing: the SYNTH server does not have the playthrough of this game or this NPC.');
        if (!npcHist.events.length) return note('No events are stored for this NPC.');
        const type = byId('history-type').value;
        const shown = npcHist.events.filter(event => !type || event.type === type);
        if (!shown.length) return note('No events of this type on this page.');
        for (const event of shown) {
            const card = element('article', 'npc-schedule');
            const pills = element('div', 'npc-schedule-pills');
            pills.append(element('span', 'npc-pill' + (event.type === 'editor.event' ? ' good' : ''), HISTORY_TYPES[event.type]));
            if (event.time) pills.append(element('span', 'npc-history-time', event.time));
            if (event.recipients > 1) pills.append(element('span', 'npc-history-time', 'Shared with ' + event.recipients + ' NPCs'));
            card.append(pills, element('strong', '', event.text.trim() || '(No text)'));
            list.append(card);
        }
    }

    function receiveNpcHistory(work, data) {
        const values = data.values;
        const valid = data.ok === true && !!values && typeof values.available === 'boolean' && Array.isArray(values.events) &&
            values.events.length <= 25 && Number.isSafeInteger(values.total) &&
            values.events.every(event => HISTORY_TYPES[event?.type] && typeof event.text === 'string') &&
            (work.editor === 'history' ? data.outcome === 'read' && values.offset === work.offset :
                ['saved', 'refused'].includes(data.outcome) && values.offset === 0);
        if (!valid) {
            npcEdit.blocked = 'read';
            npcHist.state = 'error';
            if (work.editor === 'historyAdd') historyNote('Not sure the event was added. Press Refresh to check.', true);
            npcStatus('Could not show this. Press Refresh to try again.', true);
            return renderNpcEditor();
        }
        Object.assign(npcHist, { loaded: true, state: 'ready', available: values.available, events: values.events,
            total: values.total, offset: values.offset });
        if (work.editor === 'historyAdd') {
            if (data.outcome === 'saved') {
                byId('history-text').value = '';
                historyNote('Added. This NPC will remember it.');
            } else {
                historyNote(data.message, true);
            }
        }
        renderNpcEditor();
    }

    if (npcEditor) {
        byId('history-add').onclick = addHistoryEvent;
        byId('history-type').onchange = renderHistory;
        byId('history-newer').onclick = () => readHistory(Math.max(0, npcHist.offset - 25));
        byId('history-older').onclick = () => readHistory(npcHist.offset + 25);
    }

    const panelTabs = [globalsTab, profilesTab, npcTab, localTab];
    let profileRequest = 0, awaitingProfile = 0, profileTimer, inspection;

    const modelButton = byId('profile-models');
    let modelView = false, modelGroup = 0, modelDraft = null;
    if (modelButton) modelButton.onclick = () => {
        if (awaitingProfile || profileDirty || pending || expired) return;
        modelGroup = 0;
        modelView = !modelView;
        readProfiles();
    };

    // Edit a single selection against its displayed owner.
    function showModels(values, saved) {
        const groups = values.groups;
        const group = groups.find(item => item.id === modelGroup) || groups[0];
        modelGroup = group.id;
        const picker = element('select', '');
        picker.setAttribute('aria-label', 'Model settings for');
        for (const item of groups) {
            const option = element('option', '', item.id ? item.label + ' · #' + item.id : 'Global Settings');
            option.value = String(item.id);
            picker.append(option);
        }
        picker.value = String(group.id);
        picker.onchange = () => {
            if (profileDirty || awaitingProfile) return;
            modelGroup = Number(picker.value);
            showModels(values, false);
            list.querySelector('select').focus();
        };
        list.replaceChildren(picker);
        detail.replaceChildren(element('h2', '', group.id ? group.label + ' · #' + group.id : 'Global Models'));
        const save = element('button', 'button', 'Save Selection');
        const discard = element('button', 'button secondary', 'Discard');
        discard.id = 'profile-discard';
        const controls = new Map();
        const labels = { speech: 'Speech To Text', player: 'Player Voice',
            voice: 'NPC Voice', vision: group.id ? 'NPC Vision' : 'Default PipVision', life: 'Background Life Model',
            BGL_LIFE_CONNECTOR: 'Background Life Model', CORE_CONNECTOR_MEDIUMTERM: 'Recollections Model',
            primary: 'Primary Chat', secondary: 'Chat 2', tertiary: 'Chat 3', fourth: 'Chat 4', fallback: 'Dialogue Fallback 1',
            second: 'Dialogue Fallback 2', third: 'Dialogue Fallback 3' };
        const note = element('p', '');
        const actions = element('div', 'global-pages');
        actions.append(save, discard);
        detail.append(note, actions);
        // Keep the original selection visible until the user confirms or discards the proposed replacement.
        const update = () => {
            lockProfile(!!modelDraft);
            picker.disabled = !!modelDraft;
            save.disabled = !modelDraft || profileSaving || profileUncertain;
            discard.disabled = !modelDraft || profileSaving;
            for (const [key, control] of controls) {
                control.disabled = profileSaving || profileUncertain || (!!modelDraft && modelDraft.field !== key);
            }
            note.textContent = modelDraft ? labels[modelDraft.field] + ' · ' + modelDraft.before + ' → ' + modelDraft.after +
                '. Applies across saves and can change the provider for future requests.' :
                'Save one change at a time. These settings apply across saves and can route future requests to a different provider.';
        };
        for (const [key, current] of Object.entries(group.fields)) {
            if (key === 'slot') continue;
            const mode = values.modes.find(item => 'mode' + item[0] === key);
            if (mode) labels[key] = 'NPC Chat · ' + mode[1];
            const row = element('label', 'field');
            const control = element('select', '');
            controls.set(key, control);
            const options = new Map();
            const add = (id, name, disabled = false) => {
                const option = element('option', '', name);
                option.value = String(id);
                option.disabled = disabled;
                options.set(id, name);
                control.append(option);
            };
            const kind = ['voice', 'player'].includes(key) ? 'tts' : key === 'vision' ? 'itt' : key === 'speech' ? 'stt' : 'llm';
            const largeDefault = key === 'life';
            if (key !== 'primary') add(0, group.id && (mode || key === 'vision') ? 'Use global' :
                mode ? (mode[2] ? 'Use primary' : 'Use Standard') :
                largeDefault ? 'Use Large Tasks Model' : 'Not selected');
            for (const [id, label] of values[kind]) add(id, (label || 'Connector') + ' · #' + id);
            if (!options.has(current)) add(current, current ? 'Unavailable · #' + current : (largeDefault ? 'Use Large Tasks Model' : 'Not selected'), true);
            control.value = String(current);
            control.onchange = () => {
                if (profileSaving || profileUncertain || (modelDraft && modelDraft.field !== key)) return;
                const choice = Number(control.value);
                modelDraft = choice === current ? null : { profile: group.id, field: key, choice,
                    before: options.get(current), after: options.get(choice) };
                update();
                message(modelDraft ? 'Review and save your selection or discard it.' : 'No selection changes.');
            };
            row.append(element('span', '', labels[key]), control);
            detail.append(row);
            if (key === 'third') detail.append(element('p', '', 'Fallback chain ' + (group.enabled ? 'on' : 'off') +
                '. Changing a backup leaves the switch unchanged.'));
            if (key === 'life') detail.append(element('p', '', 'Background Life requires a JSON driver. Profile overrides take priority over global choices.'));
        }
        discard.onclick = () => {
            const uncertain = profileUncertain;
            modelDraft = null;
            lockProfile(false);
            if (uncertain) return readProfiles();
            showModels(values, false);
            list.querySelector('select').focus();
        };
        save.onclick = () => {
            if (!modelDraft || profileSaving || profileUncertain) return;
            profileSaving = true;
            update();
            readProfiles(true);
        };
        update();
        picker.focus();
        message(saved ? 'Selection saved.' : 'Choose Global Settings or a profile.');
    }

    let inspectedProfileId = null;
    let profileDirty = false, profileSaving = false, profileUncertain = false, profileEditable = false;

    // Keep navigation and close from dropping an unconfirmed draft.
    function lockProfile(dirty) {
        profileDirty = dirty;
        if (modelButton) modelButton.disabled = dirty || !!awaitingProfile;
        refresh.disabled = globalsTab.disabled = npcTab.disabled = localTab.disabled = dirty;
        list.querySelectorAll('button').forEach(card => card.disabled = dirty);
    }

    // Viewing a card only moves the local selection. It never assigns a profile.
    function showProfile(index, focus = false) {
        if (profileDirty) return;
        const { profiles, assigned, slot, mode } = inspection;
        // Older stylesheets need the four-card pager to keep detail within reach.
        const continuous = getComputedStyle(list).getPropertyValue('--profile-scroll-ready').trim() === '1';
        const start = continuous ? 0 : index - index % 4;
        const reuseCards = continuous && list.classList.contains('continuous') && list.childElementCount;
        list.classList.toggle('continuous', continuous);
        back.parentElement.hidden = continuous;
        const row = profiles[index];
        inspectedProfileId = row.id;
        const current = profiles.find(item => item.current);
        // Names can repeat regardless of which card is selected.
        const profileName = item => item.label.trim() ? item.label + ' (#' + item.id + ')' : '#' + item.id;
        const summary = byId('profile-summary');
        summary.textContent = (assigned ? 'Target assignment: ' : 'Display default · No valid assignment: ') +
            profileName(current);
        addEditor(summary, 'profile:' + profileRequest + ':' + row.id);
        // Reuse the loaded buttons while browsing so focus and scroll stay on the list.
        if (!reuseCards) {
            list.replaceChildren();
            const visible = continuous ? profiles : profiles.slice(start, start + 4);
            visible.forEach((item, i) => {
                const card = element('button', 'button secondary');
                const title = element('span', 'profile-card-title');
                const name = element('strong', '', item.label.trim() ? item.label : '#' + item.id);
                name.title = name.textContent;
                title.append(name);
                const identity = item.label.trim() ? 'Profile ' + item.id : 'Unnamed profile';
                card.append(title, element('small', '', identity +
                    (item.current ? (assigned ? ' · Assigned' : ' · Display default') : '')));
                card.type = 'button';
                card.setAttribute('aria-pressed', 'false');
                card.onclick = () => showProfile(start + i, true);
                if (continuous) card.tabIndex = -1;
                list.append(card);
            });
        }
        const previous = list.querySelector('[aria-pressed=true]');
        if (previous) {
            previous.setAttribute('aria-pressed', 'false');
            previous.tabIndex = -1;
        }
        const selected = list.children[index - start];
        selected.setAttribute('aria-pressed', 'true');
        selected.tabIndex = 0;
        back.disabled = !start;
        forward.disabled = start + 4 >= profiles.length;
        byId('profile-position').textContent = (start / 4 + 1) + ' of ' + Math.ceil(profiles.length / 4);
        back.onclick = () => showProfile(start - 4, true);
        forward.onclick = () => showProfile(start + 4, true);
        detail.replaceChildren(element('h2', '', profileName(row)));
        const line = text => detail.append(element('p', '', text));
        detail.append(element('h3', '', 'Profile Core'));
        line('NPC default ' + (row.default ? 'Yes' : 'No'));
        detail.append(element('h3', '', 'Recollections'));
        line('Profile default ' + (row.memory ? 'on' : 'off') + ' unless overridden for an NPC.');
        line('Summarizes recent conversations for each NPC. The first update needs at least 5 eligible conversation summaries. Later updates need at least 10 new ones.');
        if (profileEditable && row.current && assigned) {
            const toggle = element('button', 'button secondary', 'Recollections');
            const save = element('button', 'button', 'Save Profile');
            const discard = element('button', 'button secondary', 'Discard');
            toggle.id = 'profile-memory';
            save.id = 'profile-save';
            discard.id = 'profile-discard';
            const update = () => {
                toggle.setAttribute('aria-pressed', String(profileDirty ? !row.memory : row.memory));
                toggle.textContent = 'Recollections · ' + ((profileDirty ? !row.memory : row.memory) ? 'On' : 'Off');
                toggle.disabled = profileSaving || profileUncertain;
                save.disabled = !profileDirty || toggle.disabled;
                discard.disabled = !profileDirty || profileSaving;
                back.disabled = profileDirty || !start;
                forward.disabled = profileDirty || start + 4 >= profiles.length;
            };
            toggle.onclick = () => {
                lockProfile(!profileDirty);
                update();
                message(profileDirty ? 'Unsaved profile change.' : 'No profile changes.');
            };
            discard.onclick = () => {
                lockProfile(false);
                if (profileUncertain) {
                    profilesTab.focus();
                    readProfiles();
                } else {
                    update();
                    toggle.focus();
                    message('Profile change discarded.');
                }
            };
            save.onclick = () => {
                if (!profileDirty || profileSaving || profileUncertain) return;
                profileSaving = true;
                update();
                readProfiles(true);
            };
            detail.append(toggle, save, discard);
            update();
        }
        detail.append(element('h3', '', 'Model Slots'));
        line('1 is primary · ' + row.models.map((on, i) => (i + 1) + (on ? ' linked' : ' empty')).join(' · '));
        line('Rotation ' + (row.rotation ? 'enabled' : 'disabled') + ' · Configured backups to primary: ' + row.backups);
        line('Stored control · ' + (mode === 'slots' ? 'Model slot ' + slot :
            mode === 'rotate' ? 'Rotate' : 'Named mode') + '. A turn can carry its own choice.');
        line('Native /talk requires an assigned profile with a primary connector. Without a named mode it uses primary.');
        line('Named modes fall back to Standard, then primary. Rotation is picked per exchange. Profiles outside rotation use Standard.');
        line('Without randomization or a forced override, slot dialogue rejects an empty requested slot. An empty stored slot falls back to the first configured slot.');
        if (focus) selected.focus();
        else if (continuous) {
            // Reveal a restored ID inside the sidebar without scrolling the page away from Refresh.
            const card = selected.getBoundingClientRect(), bounds = list.getBoundingClientRect();
            list.scrollTop += card.top - bounds.top - (bounds.height - card.height) / 2;
        }
    }

    // One Tab stop for the whole list, followed by the detail panel.
    list.onkeydown = event => {
        if (!list.classList.contains('continuous') || profileDirty || event.altKey || event.ctrlKey || event.metaKey) return;
        const index = Array.prototype.indexOf.call(list.children, event.target);
        if (index < 0) return;
        const last = list.childElementCount - 1;
        const next = { ArrowUp: index - 1, ArrowDown: index + 1, Home: 0, End: last }[event.key];
        if (next === undefined) return;
        event.preventDefault();
        // Editor cards read on Enter or click. Arrows only move focus.
        if (editorSnapshot) {
            if (next < 0 || next > last || next === index) return;
            event.target.tabIndex = -1;
            list.children[next].tabIndex = 0;
            list.children[next].focus();
            return;
        }
        if (next >= 0 && next <= last && next !== index) showProfile(next, true);
    };

    function clearProfiles(keepSelection = false) {
        if (!keepSelection) inspectedProfileId = null;
        clearTimeout(profileTimer);
        back.onclick = forward.onclick = null;
        awaitingProfile = 0;
        modelDraft = null;
        if (modelButton) {
            modelButton.disabled = false;
            modelButton.textContent = modelView ? 'Back To Profiles' : 'Models';
        }
        inspection = null;
        editorSnapshot = null;
        editorPending = editorMode = '';
        editorConflict = false;
        editorDraft.clear();
        editorActions.hidden = actionBox.hidden = true;
        actionBox.replaceChildren();
        if (profileDirty) lockProfile(false);
        profileSaving = profileUncertain = profileEditable = false;
        list.replaceChildren();
        detail.replaceChildren();
        byId('profile-summary').textContent = byId('profile-position').textContent = '';
        back.disabled = forward.disabled = true;
    }

    function receiveProfiles(data) {
        if (!awaitingProfile || profilesPanel.hidden || expired || data.request !== awaitingProfile ||
            data.opening !== confirmed.opening || data.generation !== confirmed.generation) return;
        if (editorPending) return receiveEditor(data);
        const wasSaving = profileSaving;
        if (modelView) {
            clearTimeout(profileTimer);
            awaitingProfile = 0;
            const values = data.models;
            const selected = values?.groups?.find(item => item.id === modelDraft?.profile);
            if (data.ok !== true || !values?.groups?.length || (wasSaving &&
                (!modelDraft || selected?.fields?.[modelDraft.field] !== modelDraft.choice))) {
                if (wasSaving) return unconfirmedProfile();
                clearProfiles();
                restoreReadFocus();
                message('Models unavailable. Check the paired server and management access or return to profiles.', true);
                return;
            }
            clearProfiles();
            restoreReadFocus();
            showModels(values, wasSaving);
            return;
        }
        const rows = data.values?.profiles;
        const old = inspection?.profiles.find(row => row.current);
        const current = Array.isArray(rows) && rows.find(row => row?.current);
        clearTimeout(profileTimer);
        awaitingProfile = 0;
        if (data.ok !== true || typeof data.revision !== 'string' || !/^[a-f0-9]{64}$/.test(data.revision) ||
            !Array.isArray(rows) || rows.length > 257 || !rows.every(row => row && typeof row.label === 'string' &&
                Array.isArray(row.models) && row.models.length === 4 && row.models.every(value => typeof value === 'boolean')) ||
            rows.filter(row => row.current === true).length !== 1) {
            if (wasSaving) return unconfirmedProfile();
            clearProfiles();
            restoreReadFocus();
            message('Profiles unavailable. Target a registered NPC and refresh.', true);
            return;
        }
        if (wasSaving && (data.editable !== true || !data.values.assigned || current.id !== old.id ||
            current.memory !== !old.memory)) return unconfirmedProfile();
        // Only carry a unique ID across a clean refresh. Rebuild the page from fresh rows.
        const previous = wasSaving ? null : inspectedProfileId;
        const matches = previous == null ? [] : rows.filter(row => row.id === previous);
        clearProfiles();
        restoreReadFocus();
        profileEditable = inspectionEditable = data.editable === true;
        // The editor read follows at once. Its controls replace the inspection's.
        if (!wasSaving) profileEditable = false;
        inspection = data.values;
        showProfile(matches.length === 1 ? rows.indexOf(matches[0]) : rows.findIndex(row => row.current === true));
        // Then ask for the editor: all profiles and the chosen one. Without it the page stays read-only.
        if (!wasSaving) {
            if (sendEditor('read', { profile: editorSelection || current.id })) return;
            profileEditable = inspectionEditable;
            showProfile(rows.indexOf(rows.find(row => row.id === inspectedProfileId)));
        }
        if (previous != null && matches.length !== 1) {
            message('Previous profile unavailable. Showing the ' +
                (inspection.assigned ? 'target assignment.' : 'display default.'));
            return;
        }
        if (wasSaving) byId('profile-memory')?.focus();
        message(wasSaving ? 'Profile saved.' : profileEditable ? 'Assigned profile editable.' : 'Read-only.');
    }

    // A timeout can follow commit. Keep the attempted value visible and require a fresh read.
    function unconfirmedProfile() {
        profileSaving = false;
        profileUncertain = true;
        const discard = byId('profile-discard');
        discard.disabled = false;
        discard.focus();
        message('Save unconfirmed. Discard and press Refresh before editing.', true);
    }

    function readProfiles(save = false) {
        if (awaitingProfile || !confirmed || pending || expired || (profileDirty && !save)) return;
        restoreRefresh = document.activeElement === refresh;
        if (!save) clearProfiles(!profileUncertain);
        message(save ? 'Saving profile...' : 'Reading profiles...');
        refresh.disabled = true;
        const command = { type: 'settings.profiles.v1', opening: confirmed.opening,
            generation: confirmed.generation, request: ++profileRequest };
        if (modelButton) modelButton.disabled = true;
        if (modelView) command.models = true;
        if (save && modelView) {
            command.base = profileRequest - 1;
            command.profile = modelDraft.profile;
            command.field = modelDraft.field;
            command.choice = modelDraft.choice;
        } else if (save) {
            command.base = profileRequest - 1;
            command.memory = !inspection.profiles.find(row => row.current).memory;
        }
        awaitingProfile = command.request;
        profileTimer = setTimeout(() => receiveProfiles(command), 10000);
        try { window.synthMcmCommand(JSON.stringify(command)); }
        catch { receiveProfiles(command); }
    }

    // ---- Profile editor ----------------------------------------------------------------------
    // The host reads, saves, creates and deletes profiles through the web Profiles editor's entity
    // and revision, so the same rules apply. Edits stay on the page until Save. Only the host's reply
    // confirms a write; a lost reply leaves the draft locked until Discard reads again.
    const editorActions = byId('profile-actions'), actionBox = byId('profile-action-box');
    const newButton = byId('profile-new'), deleteButton = byId('profile-delete');
    // editorSnapshot is the last confirmed read; editorBase its request number. Draft fields are
    // label, prompt, c:COLUMN (inline connectors) and s:KEY ({present, value}) for an override.
    let editorSnapshot = null, editorBase = 0, editorPending = '', editorSelection = 0;
    let editorMode = '', editorConflict = false, editorFilter = '', editorNewName = '', inspectionEditable = false;
    const editorDraft = new Map();
    // Extended profile detail (inline connectors, presets, Copy To All) from POST /api/v1/settings/catalog.
    const profileExt = {
        detail: null, presets: [], presetsStatus: 'idle', busy: false,
        presetMode: '', presetDraftName: '', presetNote: '', presetKind: '',
        selectedPresetId: '', copyPreview: null, copyNote: '', copyKind: ''
    };
    function resetProfileExt() {
        Object.assign(profileExt, {
            detail: null, presetMode: '', presetDraftName: '', presetNote: '', presetKind: '',
            copyPreview: null, copyNote: '', copyKind: '', busy: false
        });
    }
    function loadProfileExtended(profileId) {
        if (!profileId || profilesPanel.hidden || expired || retired) return;
        serverRequest({ op: 'profile.detail', profile_id: profileId }).then(data => {
            if (profilesPanel.hidden || editorSnapshot?.profile?.id !== profileId || !data || data.ok !== true) return;
            profileExt.detail = data.profile;
            showEditor();
        }).catch(() => {});
        if (profileExt.presetsStatus === 'idle' || profileExt.presetsStatus === 'error') {
            profileExt.presetsStatus = 'loading';
            serverRequest({ op: 'profile.presets' }).then(data => {
                if (profilesPanel.hidden) return;
                profileExt.presets = Array.isArray(data?.presets) ? data.presets : [];
                profileExt.presetsStatus = 'ready';
                if (editorSnapshot) showEditor();
            }).catch(() => {
                profileExt.presetsStatus = 'error';
                if (editorSnapshot) showEditor();
            });
        }
    }

    // The game window takes commands up to 4096 bytes of UTF-8.
    function utf8Length(text) {
        let bytes = 0;
        for (const character of text) {
            const code = character.codePointAt(0);
            bytes += code < 0x80 ? 1 : code < 0x800 ? 2 : code < 0x10000 ? 3 : 4;
        }
        return bytes;
    }

    const overrideText = value => value === null || value === undefined ? 'Not set' : value === true ? 'On' :
        value === false ? 'Off' : String(value);
    const profileTitle = row => row.label.trim() ? row.label : 'Profile ' + row.id;

    function storedField(field) {
        const profile = editorSnapshot.profile;
        if (field.startsWith('c:')) {
            const conn = profileExt.detail?.connectors?.find(item => item.column === field.slice(2));
            return conn ? (conn.value ?? null) : undefined;
        }
        if (!field.startsWith('s:')) return profile[field];
        const setting = profile.settings.find(item => item.key === field.slice(2));
        return setting ? { present: setting.present, value: setting.present ? setting.value : null } : undefined;
    }

    function sameField(field, value, stored) {
        if (field === 'label' && typeof value === 'string' && typeof stored === 'string') return value.trim() === stored;
        return JSON.stringify(value) === JSON.stringify(stored);
    }

    // Keep only real differences. Navigation stays locked while any remain.
    function editField(field, value, node) {
        if (sameField(field, value, storedField(field))) editorDraft.delete(field);
        else editorDraft.set(field, value);
        node?.classList.toggle('edited', editorDraft.has(field));
        // An open New or Delete box would replace the shown profile. Editing closes it.
        if (editorMode && editorDraft.size) {
            editorMode = '';
            showActionBox();
        }
        if ((editorDraft.size > 0) !== profileDirty) lockProfile(editorDraft.size > 0);
        updateEditorActions();
        message(editorDraft.size ? 'Unsaved changes · Save or discard before leaving.' : 'No profile changes.');
    }

    // One editor request at a time. Writes follow the read they change, which the host checks again.
    function sendEditor(op, fields) {
        if (awaitingProfile || !confirmed || pending || expired || modelView) return false;
        const write = op !== 'read';
        if (write && (!editorSnapshot || profileRequest !== editorBase)) {
            message('Press Refresh before changing profiles.', true);
            return false;
        }
        const command = { type: 'settings.profiles.v1', opening: confirmed.opening, generation: confirmed.generation,
            request: profileRequest + 1, editor: op };
        if (write) command.base = profileRequest;
        Object.assign(command, fields);
        const text = JSON.stringify(command);
        if (utf8Length(text) > 4000) {
            message('This save is too large for the game window. Save fewer changes, or edit the prompt on the web.', true);
            return false;
        }
        profileRequest = command.request;
        editorPending = op;
        awaitingProfile = command.request;
        if (document.activeElement === refresh) restoreRefresh = true;
        refresh.disabled = true;
        if (modelButton) modelButton.disabled = true;
        if (write) {
            profileSaving = true;
            lockProfile(true);
        }
        updateEditorActions();
        message({ read: 'Reading profile...', save: 'Saving profile...', create: 'Creating profile...',
            delete: 'Deleting profile...' }[op]);
        profileTimer = setTimeout(() => receiveProfiles(command), 10000);
        try { window.synthMcmCommand(text); }
        catch { receiveProfiles(command); }
        return true;
    }

    function validEditorReply(data, op) {
        const values = data.values, profile = values?.profile;
        return data.ok === true && data.editor === op && Array.isArray(values?.profiles) && values.profiles.length > 0 &&
            values.profiles.every(row => row && Number.isInteger(row.id) && typeof row.label === 'string' &&
                (row.slot === undefined || Number.isInteger(row.slot))) &&
            profile && values.profiles.some(row => row.id === profile.id) && Array.isArray(profile.settings) &&
            (profile.label === null || typeof profile.label === 'string') &&
            (profile.prompt === null || typeof profile.prompt === 'string') &&
            ['read', 'saved', 'created', 'deleted', 'conflict', 'refused'].includes(data.outcome);
    }

    function receiveEditor(data) {
        clearTimeout(profileTimer);
        awaitingProfile = 0;
        const listFocus = list.contains(document.activeElement);
        const op = editorPending;
        editorPending = '';
        restoreReadFocus();
        profileSaving = false;
        if (!validEditorReply(data, op)) {
            if (op === 'read') {
                // Older servers and peers without management access keep the read-only inspection.
                editorSnapshot = null;
                editorMode = '';
                editorActions.hidden = actionBox.hidden = true;
                lockProfile(false);
                list.replaceChildren();
                profileEditable = inspectionEditable;
                const current = inspection?.profiles.findIndex(row => row.current) ?? -1;
                if (current >= 0) showProfile(current);
                message('Read-only. Edit profiles on the web.');
                return;
            }
            // A write without a confirmed reply may still have committed.
            profileUncertain = true;
            lockProfile(true);
            showEditor();
            byId('profile-discard')?.focus();
            message('Change unconfirmed. Discard and press Refresh before editing.', true);
            return;
        }
        const previous = editorSnapshot?.profile;
        const outcome = data.outcome;
        editorBase = data.request;
        editorSnapshot = data.values;
        editorSelection = data.values.profile.id;
        let note = '';
        if (outcome === 'conflict' && previous && previous.id === editorSelection && editorDraft.size) {
            // Keep the edits over the fresh values until the player reviews them.
            editorConflict = true;
            note = 'This profile changed since it was read. Review your edits.';
        } else if (outcome === 'refused' && op === 'save') {
            note = data.message || 'The server refused this change.';
        } else {
            if (outcome === 'conflict' && previous && previous.id !== editorSelection)
                note = 'That profile no longer exists. Showing ' + profileTitle(data.values.profiles.find(row => row.id === editorSelection)) + '.';
            else if (outcome !== 'read') note = data.message || '';
            editorDraft.clear();
            editorConflict = false;
        }
        // Drop edits that now match, and overrides the server no longer offers.
        for (const [field, value] of [...editorDraft]) {
            const stored = storedField(field);
            if (stored === undefined || sameField(field, value, stored)) editorDraft.delete(field);
        }
        if (!editorDraft.size) editorConflict = false;
        if (op === 'create' && outcome === 'created') editorNewName = '';
        if (outcome !== 'refused') editorMode = '';
        resetProfileExt();
        lockProfile(editorDraft.size > 0);
        showEditor(op === 'read' ? (listFocus ? 'profile-list-selected' : null) : op === 'create' ?
            (outcome === 'created' ? 'profile-label' : 'profile-new-name') : op === 'delete' ? 'profile-new' : 'profile-save');
        loadProfileExtended(editorSelection);
        const error = outcome === 'conflict' || outcome === 'refused';
        message(error ? note : note || { read: editorDraft.size ? 'Unsaved changes · Save or discard before leaving.' :
            'Edit a profile, then Save.', saved: 'Profile saved. NPCs using it pick up the change from their next request.',
            created: 'Profile created.', deleted: 'Profile deleted.' }[outcome], error);
    }

    function updateEditorActions() {
        if (!editorSnapshot) return;
        const busy = !!awaitingProfile || profileSaving || profileExt.busy;
        const profile = editorSnapshot.profile;
        const fixed = profile.npc || profile.narrator;
        newButton.disabled = busy || profileDirty || profileUncertain;
        deleteButton.disabled = busy || profileDirty || profileUncertain || fixed;
        deleteButton.title = fixed ? 'The default NPC and Narrator profiles cannot be deleted.' : '';
        const save = byId('profile-save'), discard = byId('profile-discard');
        if (save) save.disabled = !editorDraft.size || busy || profileUncertain || editorConflict;
        if (discard) discard.disabled = (!editorDraft.size && !profileUncertain) || busy;
        detail.querySelectorAll('[data-profile-control]').forEach(control => control.disabled = busy || profileUncertain ||
            editorConflict || (control.dataset.profileControl === 'value' && !control.closest('.override-field')
                ?.querySelector('.override-enable input')?.checked));
        actionBox.querySelectorAll('button, input').forEach(control => control.disabled = busy);
    }

    // Inline New and Delete boxes, under the sidebar buttons.
    function showActionBox() {
        actionBox.replaceChildren();
        actionBox.hidden = !editorMode;
        if (!editorMode) return;
        const buttons = element('div', 'profile-action-buttons');
        const cancel = element('button', 'button secondary', 'Cancel');
        cancel.type = 'button';
        const opener = editorMode === 'new' ? newButton : deleteButton;
        cancel.onclick = () => {
            editorMode = editorNewName = '';
            showActionBox();
            opener.focus();
        };
        if (editorMode === 'new') {
            const field = element('label', 'field');
            const input = element('input');
            input.maxLength = 128;
            input.id = 'profile-new-name';
            input.value = editorNewName;
            input.oninput = () => { editorNewName = input.value; };
            field.append(element('span', '', 'New Profile Name'), input);
            const create = element('button', 'button', 'Create');
            create.type = 'button';
            create.onclick = () => {
                const label = input.value.trim();
                if (/[\u0000-\u001f\u007f]/.test(label)) {
                    message('Remove tabs and other control characters from the name.', true);
                    return input.focus();
                }
                if (!label) {
                    message('A profile needs a name.', true);
                    return input.focus();
                }
                sendEditor('create', { label });
            };
            input.onkeydown = event => {
                if (event.key === 'Enter') create.click();
            };
            buttons.append(cancel, create);
            actionBox.append(field, buttons);
            input.focus();
        } else {
            const profile = editorSnapshot.profile;
            const remove = element('button', 'button danger', 'Delete');
            remove.type = 'button';
            remove.onclick = () => sendEditor('delete', { profile: profile.id });
            buttons.append(cancel, remove);
            actionBox.append(element('p', '', 'Delete the profile "' + profileTitle(profile.label === null ?
                editorSnapshot.profiles.find(row => row.id === profile.id) : profile) +
                '"? Move its NPCs to another profile first. This cannot be undone.'), buttons);
            cancel.focus();
        }
        updateEditorActions();
    }
    newButton.onclick = () => {
        if (newButton.disabled) return;
        editorMode = editorMode === 'new' ? '' : 'new';
        showActionBox();
    };
    deleteButton.onclick = () => {
        if (deleteButton.disabled) return;
        editorMode = editorMode === 'delete' ? '' : 'delete';
        showActionBox();
    };

    // An override: a switch that says whether this profile overrides, the value, the global value, and Copy To All.
    function overrideRow(setting) {
        const field = 's:' + setting.key;
        const current = editorDraft.get(field) ?? { present: setting.present, value: setting.present ? setting.value : null };
        const row = element('div', 'override-field' + (current.present ? '' : ' disabled') + (editorDraft.has(field) ? ' edited' : ''));
        row.dataset.key = setting.key;
        const extMeta = profileExt.detail?.settings?.find(item => item.key === setting.key);
        if (extMeta?.description) row.dataset.help = extMeta.description;
        const name = setting.type === 'boolean' ? setting.label.replace(/ Enabled$/, '') : setting.label;
        row.dataset.search = (name + ' ' + setting.key).toLowerCase();
        const enable = element('label', 'override-enable');
        const toggle = element('input');
        toggle.type = 'checkbox';
        toggle.checked = current.present;
        toggle.dataset.profileControl = 'override';
        const caption = element('span', '', name);
        caption.title = setting.key;
        enable.append(toggle, caption, element('em', 'edited-mark', ' (edited)'));
        const box = element('div', 'override-value');
        const start = current.present ? current.value : setting.global;
        let control, read;
        if (setting.type === 'boolean') {
            control = element('input');
            control.type = 'checkbox';
            control.checked = start === true;
            const text = element('span', '', control.checked ? 'On' : 'Off');
            const label = element('label', 'toggle-field');
            label.append(control, text);
            control.addEventListener('change', () => { text.textContent = control.checked ? 'On' : 'Off'; });
            box.append(label);
            read = () => control.checked;
        } else if (setting.type === 'select') {
            control = element('select');
            for (const option of setting.options) {
                const item = element('option', '', option);
                item.value = option;
                control.append(item);
            }
            control.value = setting.options.includes(start) ? start : setting.options[0];
            box.append(control);
            read = () => control.value;
        } else {
            control = element('input');
            control.type = 'number';
            control.step = setting.type === 'integer' ? '1' : 'any';
            if (typeof setting.min === 'number') control.min = String(setting.min);
            if (typeof setting.max === 'number') control.max = String(setting.max);
            control.value = typeof start === 'number' ? String(start) : typeof current.value === 'string' ? current.value : '';
            box.append(control);
            // An invalid number stays in the draft as text, so Save can point at it.
            read = () => {
                const text = control.value.trim();
                const number = Number(text);
                const valid = text !== '' && Number.isFinite(number) && (setting.type !== 'integer' || Number.isInteger(number)) &&
                    (typeof setting.min !== 'number' || number >= setting.min) && (typeof setting.max !== 'number' || number <= setting.max);
                return valid ? number : { invalid: text };
            };
        }
        control.dataset.profileControl = 'value';
        control.setAttribute('aria-label', name + ' Value');
        const inherited = element('small', 'override-inherited', 'Global: ' + overrideText(setting.global));
        inherited.hidden = current.present;
        const metaRow = element('div', 'override-actions-row');
        metaRow.append(inherited);
        if (editorSnapshot?.profiles?.length > 1) {
            const copyBtn = element('button', 'button secondary compact override-copy-btn', 'Copy To All');
            copyBtn.type = 'button';
            copyBtn.disabled = profileDirty || profileExt.busy || profileSaving || !!awaitingProfile;
            copyBtn.title = profileDirty ? 'Save or discard changes before copying to all profiles.' : 'Copy this saved setting to all other profiles.';
            copyBtn.onclick = () => startCopyPreview(setting.key);
            metaRow.append(copyBtn);
        }
        box.append(metaRow);
        const value = () => {
            const result = read();
            return typeof result === 'object' ? { present: true, value: result.invalid, invalid: true } : { present: true, value: result };
        };
        toggle.onchange = () => {
            row.classList.toggle('disabled', !toggle.checked);
            inherited.hidden = toggle.checked;
            editField(field, toggle.checked ? value() : { present: false, value: null }, row);
        };
        // Numbers count as edited while typed, so Close can review them before change fires.
        for (const kind of setting.type === 'integer' || setting.type === 'number' ? ['input', 'change'] : ['change'])
            control.addEventListener(kind, () => {
                if (toggle.checked) editField(field, value(), row);
            });
        row.append(enable, box);
        return row;
    }

    function startCopyPreview(key) {
        if (!editorSnapshot || profileDirty || profileExt.busy || profileSaving) return;
        profileExt.busy = true;
        profileExt.copyPreview = null;
        profileExt.copyNote = '';
        showEditor();
        serverRequest({ op: 'profile.copy.preview', profile_id: editorSnapshot.profile.id, key }).then(res => {
            profileExt.busy = false;
            if (res && res.ok === true) {
                profileExt.copyPreview = res;
            } else {
                profileExt.copyNote = res?.message || 'Could not preview Copy To All.';
                profileExt.copyKind = 'error';
            }
            showEditor();
            byId('profile-copy-box')?.scrollIntoView({ block: 'center' });
            byId('profile-copy-confirm')?.focus();
        }).catch(err => {
            profileExt.busy = false;
            profileExt.copyNote = err?.message || 'Could not preview Copy To All.';
            profileExt.copyKind = 'error';
            showEditor();
        });
    }

    function runCopyToAll(key) {
        if (!editorSnapshot || profileExt.busy) return;
        profileExt.busy = true;
        showEditor();
        serverRequest({ op: 'profile.copy', profile_id: editorSnapshot.profile.id, key }).then(res => {
            profileExt.busy = false;
            profileExt.copyPreview = null;
            if (res && res.ok === true) {
                const dest = res.destinations || 0;
                const chg = res.changed || 0;
                profileExt.copyNote = 'Copied to ' + dest + (dest === 1 ? ' profile' : ' profiles') + ' (' + chg + ' changed).';
                profileExt.copyKind = 'ok';
                message(profileExt.copyNote);
            } else {
                profileExt.copyNote = res?.message || 'Copy To All failed.';
                profileExt.copyKind = 'error';
            }
            showEditor();
        }).catch(err => {
            profileExt.busy = false;
            profileExt.copyPreview = null;
            profileExt.copyNote = err?.message || 'Copy To All failed.';
            profileExt.copyKind = 'error';
            showEditor();
        });
    }

    function runPresetAction(op, extra = {}) {
        if (!editorSnapshot || profileExt.busy || profileDirty) return;
        const pid = editorSnapshot.profile.id;
        profileExt.busy = true;
        profileExt.presetMode = '';
        profileExt.presetNote = 'Working...';
        profileExt.presetKind = '';
        showEditor();
        serverRequest({ op, profile_id: pid, ...extra }).then(res => {
            profileExt.busy = false;
            if (res && res.ok === true) {
                if (Array.isArray(res.presets)) profileExt.presets = res.presets;
                if (op === 'profile.preset.apply') {
                    profileExt.presetNote = 'Preset applied: ' + (res.updated || 0) + ' settings updated.';
                    profileExt.presetKind = 'ok';
                    message(profileExt.presetNote);
                    sendEditor('read', { profile: pid });
                    return;
                }
                profileExt.presetNote = op === 'profile.preset.save' ? 'Preset "' + (res.name || '') + '" saved.' : 'Preset overwritten.';
                profileExt.presetKind = 'ok';
                if (res.id) profileExt.selectedPresetId = String(res.id);
                message(profileExt.presetNote);
            } else {
                profileExt.presetNote = res?.message || 'Preset action failed.';
                profileExt.presetKind = 'error';
            }
            showEditor();
        }).catch(err => {
            profileExt.busy = false;
            profileExt.presetNote = err?.message || 'Preset action failed.';
            profileExt.presetKind = 'error';
            showEditor();
        });
    }

    function buildProfilePresetBar(profile, row) {
        const bar = element('div', 'profile-preset-row');
        bar.id = 'profile-preset-row';
        const label = element('span', 'profile-preset-label', 'Profile Preset');
        label.id = 'profile-preset-label';
        const select = element('select', 'profile-preset-select');
        select.id = 'profile-preset-select';
        select.setAttribute('aria-labelledby', 'profile-preset-label');
        const presets = profileExt.presets || [];
        if (!presets.length) {
            select.add(new Option(profileExt.presetsStatus === 'loading' ? 'Loading presets...' : 'No presets', ''));
        } else {
            for (const preset of presets) select.add(new Option(preset.name, String(preset.id)));
            if (profileExt.selectedPresetId && presets.some(p => String(p.id) === profileExt.selectedPresetId)) {
                select.value = profileExt.selectedPresetId;
            } else {
                profileExt.selectedPresetId = String(presets[0].id);
                select.value = profileExt.selectedPresetId;
            }
        }
        const hasPreset = presets.length > 0;
        const busy = profileExt.busy || profileSaving || !!awaitingProfile;
        const usable = profileExt.detail ? profileExt.detail.presetsUsable !== false : true;
        const unsaved = editorDraft.size > 0;
        select.disabled = !hasPreset || busy;
        select.onchange = () => {
            profileExt.selectedPresetId = select.value;
            profileExt.presetMode = '';
            showEditor();
        };

        const actions = element('div', 'profile-preset-actions');
        const applyBtn = element('button', 'button compact', 'Apply');
        applyBtn.id = 'profile-preset-apply';
        applyBtn.type = 'button';
        applyBtn.disabled = busy || !usable || !hasPreset || unsaved;
        applyBtn.onclick = () => {
            profileExt.presetMode = profileExt.presetMode === 'apply' ? '' : 'apply';
            profileExt.presetNote = '';
            showEditor();
        };
        const saveNewBtn = element('button', 'button secondary compact', 'Save As New...');
        saveNewBtn.id = 'profile-preset-save';
        saveNewBtn.type = 'button';
        saveNewBtn.disabled = busy || !usable || unsaved;
        saveNewBtn.onclick = () => {
            profileExt.presetMode = profileExt.presetMode === 'save' ? '' : 'save';
            profileExt.presetDraftName = '';
            profileExt.presetNote = '';
            showEditor('profile-preset-name-input');
        };
        const overwriteBtn = element('button', 'button secondary compact', 'Overwrite...');
        overwriteBtn.id = 'profile-preset-overwrite';
        overwriteBtn.type = 'button';
        overwriteBtn.disabled = busy || !usable || !hasPreset || unsaved;
        overwriteBtn.onclick = () => {
            profileExt.presetMode = profileExt.presetMode === 'overwrite' ? '' : 'overwrite';
            profileExt.presetNote = '';
            showEditor();
        };
        actions.append(applyBtn, saveNewBtn, overwriteBtn);
        bar.append(label, select, actions);

        const box = element('div', 'profile-action-box');
        box.id = 'profile-preset-box';
        box.hidden = !profileExt.presetMode;
        const chosenPreset = presets.find(p => String(p.id) === select.value);
        if (profileExt.presetMode === 'save') {
            const field = element('label', 'field');
            field.append(element('span', '', 'New Preset Name'));
            const input = element('input', '');
            input.id = 'profile-preset-name-input';
            input.type = 'text';
            input.maxLength = 60;
            input.value = profileExt.presetDraftName;
            const confirmBtn = element('button', 'button compact', 'Save Preset');
            confirmBtn.type = 'button';
            confirmBtn.disabled = !input.value.trim();
            input.oninput = () => {
                profileExt.presetDraftName = input.value;
                confirmBtn.disabled = !input.value.trim();
            };
            input.onkeydown = e => { if (e.key === 'Enter' && input.value.trim()) { e.preventDefault(); confirmBtn.click(); } };
            confirmBtn.onclick = () => runPresetAction('profile.preset.save', { name: input.value.trim() });
            const cancelBtn = element('button', 'button secondary compact', 'Cancel');
            cancelBtn.type = 'button';
            cancelBtn.onclick = () => { profileExt.presetMode = ''; showEditor(); };
            const btns = element('div', 'profile-action-buttons');
            btns.append(cancelBtn, confirmBtn);
            field.append(input);
            box.append(field, btns);
        } else if (profileExt.presetMode === 'apply' && chosenPreset) {
            box.append(element('p', '', 'Apply the preset "' + chosenPreset.name + '" to "' + profileTitle(row) +
                '"? The preset\'s settings replace this profile\'s overrides.'));
            const btns = element('div', 'profile-action-buttons');
            const cancelBtn = element('button', 'button secondary compact', 'Cancel');
            cancelBtn.type = 'button';
            cancelBtn.onclick = () => { profileExt.presetMode = ''; showEditor(); };
            const okBtn = element('button', 'button compact', 'Apply');
            okBtn.type = 'button';
            okBtn.onclick = () => runPresetAction('profile.preset.apply', { preset_id: chosenPreset.id });
            btns.append(cancelBtn, okBtn);
            box.append(btns);
        } else if (profileExt.presetMode === 'overwrite' && chosenPreset) {
            box.append(element('p', '', 'Replace the preset "' + chosenPreset.name + '" with the saved overrides of "' + profileTitle(row) + '"?'));
            const btns = element('div', 'profile-action-buttons');
            const cancelBtn = element('button', 'button secondary compact', 'Cancel');
            cancelBtn.type = 'button';
            cancelBtn.onclick = () => { profileExt.presetMode = ''; showEditor(); };
            const okBtn = element('button', 'button danger compact', 'Overwrite');
            okBtn.type = 'button';
            okBtn.onclick = () => runPresetAction('profile.preset.overwrite', { preset_id: chosenPreset.id });
            btns.append(cancelBtn, okBtn);
            box.append(btns);
        }
        bar.append(box);

        const statusEl = element('p', 'profile-preset-status' + (profileExt.presetKind ? ' ' + profileExt.presetKind : ''),
            profileExt.presetNote || (unsaved ? 'Save or discard this profile\'s edits before using presets.' : ''));
        statusEl.id = 'profile-preset-status';
        bar.append(statusEl);
        return bar;
    }

    function filterOverrides() {
        const term = editorFilter.trim().toLowerCase();
        let shown = 0;
        detail.querySelectorAll('.override-field').forEach(row => {
            row.hidden = !!term && !row.dataset.search.includes(term);
            shown += !row.hidden;
        });
        const empty = byId('profile-override-empty');
        if (empty) empty.hidden = shown > 0;
    }

    // The sidebar list and the editor for the shown profile, from the last confirmed read.
    function showEditor(focusId = null) {
        const { profiles, profile } = editorSnapshot;
        const row = profiles.find(item => item.id === profile.id);
        inspectedProfileId = profile.id;
        editorActions.hidden = false;
        showActionBox();
        back.parentElement.hidden = true;
        list.classList.add('continuous');
        const assigned = inspection?.profiles.find(item => item.current);
        const summary = byId('profile-summary');
        summary.textContent = assigned ? (inspection.assigned ? 'Target assignment: ' : 'Display default · No valid assignment: ') +
            profileTitle(profiles.find(item => item.id === assigned.id) || assigned) : '';
        addEditor(summary, 'profile:' + editorBase + ':' + profile.id);
        list.replaceChildren();
        profiles.forEach(item => {
            const card = element('button', 'button secondary');
            card.type = 'button';
            const title = element('span', 'profile-card-title');
            const name = element('strong', '', profileTitle(item));
            name.title = name.textContent;
            title.append(name);
            const notes = ['Profile ' + item.id];
            if (assigned?.id === item.id) notes.push(inspection.assigned ? 'Assigned' : 'Display default');
            if (item.npc) notes.push('NPC Default');
            if (item.narrator) notes.push('Narrator Default');
            if (item.id === profile.id && editorDraft.size) notes.push('Unsaved');
            card.append(title, element('small', '', notes.join(' · ')));
            card.setAttribute('aria-pressed', String(item.id === profile.id));
            card.tabIndex = item.id === profile.id ? 0 : -1;
            card.disabled = profileDirty;
            card.onclick = () => {
                if (profileDirty || awaitingProfile || item.id === profile.id) return;
                editorMode = '';
                sendEditor('read', { profile: item.id });
            };
            list.append(card);
        });

        const locked = !!awaitingProfile || profileSaving || profileUncertain || editorConflict;
        detail.replaceChildren();
        const toolbar = element('div', 'profile-editor-toolbar');
        toolbar.append(element('h2', '', profileTitle(row)));
        const flags = [profile.npc && 'NPC Default', profile.narrator && 'Narrator Default'].filter(Boolean);
        if (flags.length) toolbar.append(element('span', '', flags.join(' · ')));
        detail.append(toolbar, buildProfilePresetBar(profile, row));

        if (editorConflict) {
            const review = element('div', 'profile-action-box profile-conflict');
            review.setAttribute('role', 'alert');
            review.append(element('strong', '', 'Changed Since You Opened It'));
            const items = element('ul');
            for (const [field, value] of editorDraft) {
                const setting = field.startsWith('s:') && profile.settings.find(item => item.key === field.slice(2));
                const label = setting ? setting.label : { label: 'Name', prompt: 'Prompt' }[field];
                const now = storedField(field);
                const text = field === 'prompt' ? 'edited' : setting ? (value.present ? overrideText(value.value) : 'Use global') : value;
                const saved = field === 'prompt' ? 'changed' : setting ? (now.present ? overrideText(now.value) : 'Use global') : now;
                items.append(element('li', '', label + ' · Yours: ' + text + ' · Saved now: ' + saved));
            }
            const buttons = element('div', 'profile-action-buttons');
            const discard = element('button', 'button secondary', 'Discard My Edits');
            const keep = element('button', 'button', 'Keep My Edits');
            discard.type = keep.type = 'button';
            discard.onclick = () => {
                editorDraft.clear();
                editorConflict = false;
                lockProfile(false);
                showEditor('profile-list-selected');
                message('Your edits were discarded. Showing the saved profile.');
            };
            keep.onclick = () => {
                editorConflict = false;
                showEditor('profile-save');
                message('Your edits are kept over the saved profile. Save to replace it.');
            };
            buttons.append(discard, keep);
            review.append(items, buttons);
            detail.append(review);
        }

        const core = element('section', 'profile-card-section');
        core.append(element('h3', '', 'Profile'));
        const grid = element('div', 'profile-core-grid');
        const nameField = element('label', 'field' + (editorDraft.has('label') ? ' edited' : ''));
        nameField.append(element('span', '', 'Name'));
        if (profile.label === null) {
            nameField.append(element('small', 'override-inherited', 'Too long to edit here. Edit it on the web.'));
        } else {
            const input = element('input');
            input.id = 'profile-label';
            input.maxLength = 128;
            input.value = editorDraft.get('label') ?? profile.label;
            input.dataset.profileControl = 'core';
            input.addEventListener('input', () => editField('label', input.value, nameField));
            nameField.append(input);
        }
        grid.append(nameField);
        const promptField = element('label', 'field profile-prompt' + (editorDraft.has('prompt') ? ' edited' : ''));
        promptField.append(element('span', '', 'Prompt'));
        if (profile.prompt === null) {
            promptField.append(element('small', 'override-inherited', 'Too long to edit here. Edit it on the web.'));
        } else {
            const prompt = element('textarea');
            prompt.id = 'profile-prompt';
            prompt.rows = 7;
            prompt.maxLength = 2000;
            prompt.value = editorDraft.get('prompt') ?? profile.prompt;
            prompt.dataset.profileControl = 'core';
            prompt.addEventListener('input', () => editField('prompt', prompt.value, promptField));
            promptField.append(prompt, element('small', 'override-inherited',
                'Optional instructions added to every request of the NPCs using this profile.'));
        }
        core.append(grid, promptField);
        detail.append(core);

        const connectors = element('section', 'profile-card-section');
        connectors.append(element('h3', '', 'Connectors'));
        const inlineConnectors = profileExt.detail?.connectors;
        if (Array.isArray(inlineConnectors) && inlineConnectors.length) {
            const connGrid = element('div', 'connector-selection-grid');
            connGrid.id = 'profile-connectors';
            for (const conn of inlineConnectors) {
                const fieldKey = 'c:' + conn.column;
                const currentVal = editorDraft.has(fieldKey) ? editorDraft.get(fieldKey) : (conn.value ?? null);
                const field = element('label', 'field' + (editorDraft.has(fieldKey) ? ' edited' : ''));
                field.append(element('span', '', conn.label));
                const select = element('select', '');
                select.dataset.profileControl = 'core';
                select.setAttribute('aria-label', conn.label);
                select.add(new Option('Use Global Settings', ''));
                for (const opt of conn.options || []) select.add(new Option(opt.label + ' · #' + opt.id, String(opt.id)));
                const curStr = currentVal === null ? '' : String(currentVal);
                if (curStr && ![...select.options].some(o => o.value === curStr)) {
                    select.add(new Option('Connector #' + curStr, curStr));
                }
                select.value = curStr;
                select.onchange = () => {
                    const nextVal = select.value === '' ? null : Number(select.value);
                    editField(fieldKey, nextVal, field);
                };
                field.append(select);
                connGrid.append(field);
            }
            connectors.append(connGrid);
        } else {
            connectors.append(element('p', 'profile-note',
                profileExt.detail ? 'No connectors set up yet. Add one on the web.' : 'Loading inline connectors...'));
        }
        detail.append(connectors);

        const overrides = element('details', 'profile-overrides');
        overrides.open = true;
        overrides.append(element('summary', '', 'Overrides'),
            element('p', 'profile-note', 'Select a setting to change it for this profile. Use Copy To All to copy a saved override to all other profiles.'));
        if (profileExt.copyPreview) {
            const cp = profileExt.copyPreview;
            const copyBox = element('div', 'profile-action-box');
            copyBox.id = 'profile-copy-box';
            copyBox.setAttribute('role', 'alertdialog');
            const names = (cp.names || []).join(', ') + (cp.count > (cp.names?.length || 0) ? ' and ' + (cp.count - cp.names.length) + ' more' : '');
            copyBox.append(element('p', '', (cp.present ? 'Copy the saved value of ' : 'Remove the override of ') +
                (cp.label || cp.key) + (cp.present ? ' to ' : ' from ') + cp.count + (cp.count === 1 ? ' profile' : ' profiles') +
                (names ? ': ' + names : '') + '.'));
            const btns = element('div', 'profile-action-buttons');
            const cancelBtn = element('button', 'button secondary compact', 'Cancel');
            cancelBtn.type = 'button';
            cancelBtn.onclick = () => { profileExt.copyPreview = null; showEditor(); };
            const okBtn = element('button', 'button compact', cp.present ? 'Copy To All' : 'Remove From All');
            okBtn.id = 'profile-copy-confirm';
            okBtn.type = 'button';
            okBtn.onclick = () => runCopyToAll(cp.key);
            btns.append(cancelBtn, okBtn);
            copyBox.append(btns);
            overrides.append(copyBox);
        } else if (profileExt.copyNote) {
            overrides.append(element('p', 'profile-preset-status' + (profileExt.copyKind ? ' ' + profileExt.copyKind : ''), profileExt.copyNote));
        }
        const find = element('input');
        find.type = 'search';
        find.placeholder = 'Find a setting';
        find.setAttribute('aria-label', 'Find a setting');
        find.value = editorFilter;
        find.oninput = () => {
            editorFilter = find.value;
            filterOverrides();
        };
        const rows = element('div', 'settings-grid profile-override-grid');
        profile.settings.forEach(setting => rows.append(overrideRow(setting)));
        const empty = element('p', 'profile-note', profile.settings.length ? 'No settings match.' : 'No settings can be overridden here.');
        empty.id = 'profile-override-empty';
        overrides.append(find, rows, empty);
        detail.append(overrides);

        const footer = element('div', 'global-actions profile-editor-actions');
        const discard = element('button', 'button secondary', 'Discard');
        const save = element('button', 'button', 'Save');
        discard.id = 'profile-discard';
        save.id = 'profile-save';
        discard.type = save.type = 'button';
        discard.onclick = discardEditor;
        save.onclick = saveEditor;
        footer.append(discard, save);
        detail.append(footer);
        filterOverrides();
        if (locked) detail.querySelectorAll('[data-profile-control]').forEach(control => control.disabled = true);
        updateEditorActions();
        if (editorConflict) {
            // The review sits at the top. Show it and offer Keep first.
            detail.scrollTop = 0;
            detail.querySelector('.profile-conflict .button:not(.secondary)')?.focus({ preventScroll: true });
        } else if (focusId && byId(focusId) && !byId(focusId).disabled) byId(focusId).focus();
        else if (focusId && (focusId !== 'profile-list-selected' || document.activeElement === document.body))
            list.querySelector('[aria-pressed=true]')?.focus();
    }

    function discardEditor() {
        if (profileSaving || (!editorDraft.size && !profileUncertain)) return;
        const uncertain = profileUncertain;
        editorDraft.clear();
        editorConflict = false;
        profileUncertain = false;
        lockProfile(false);
        if (uncertain) return readProfiles();
        showEditor();
        list.querySelector('[aria-pressed=true]')?.focus();
        message('Profile changes discarded.');
    }

    function saveEditor() {
        if (!editorDraft.size || profileSaving || profileUncertain || editorConflict || awaitingProfile || profileExt.busy) return;
        const profile = editorSnapshot.profile;
        const fields = { profile: profile.id };
        const set = {}, clear = [], connectors = {};
        for (const field of ['label', 'prompt']) {
            if (!editorDraft.has(field)) continue;
            const value = editorDraft.get(field);
            if (field === 'label' && !value.trim()) {
                message('A profile needs a name.', true);
                return byId('profile-label')?.focus();
            }
            if (field === 'label' && /[\u0000-\u001f\u007f]/.test(value)) {
                message('Remove tabs and other control characters from the name.', true);
                return byId('profile-label')?.focus();
            }
            fields[field] = field === 'label' ? value.trim() : value;
        }
        for (const [field, value] of editorDraft) {
            if (field.startsWith('c:')) {
                connectors[field.slice(2)] = value;
                continue;
            }
            if (!field.startsWith('s:')) continue;
            const key = field.slice(2);
            if (value.invalid) {
                const setting = profile.settings.find(item => item.key === key);
                message('Enter a valid value for ' + setting.label + (typeof setting.min === 'number' ?
                    ' (' + setting.min + ' to ' + setting.max + ')' : '') + '.', true);
                editorFilter = '';
                const find = detail.querySelector('.profile-overrides input[type=search]');
                if (find) find.value = '';
                filterOverrides();
                return detail.querySelector('[data-key="' + key + '"] [data-profile-control=value]')?.focus();
            }
            if (value.present) set[key] = value.value;
            else clear.push(key);
        }
        if (Object.keys(set).length) fields.set = set;
        if (clear.length) fields.clear = clear;
        // When inline connectors are edited (or extended detail is active), save the full batch via profile.save.
        if (Object.keys(connectors).length && profileExt.detail?.revision) {
            const payload = { op: 'profile.save', profile_id: profile.id, expected_revision: profileExt.detail.revision };
            if (fields.label !== undefined) payload.label = fields.label;
            if (fields.prompt !== undefined) payload.prompt = fields.prompt;
            if (Object.keys(connectors).length) payload.connectors = connectors;
            if (fields.set) payload.set = fields.set;
            if (fields.clear) payload.clear = fields.clear;
            profileExt.busy = true;
            profileSaving = true;
            lockProfile(true);
            updateEditorActions();
            message('Saving profile...');
            serverRequest(payload).then(res => {
                profileExt.busy = false;
                profileSaving = false;
                if (res && res.outcome === 'saved') {
                    editorDraft.clear();
                    editorConflict = false;
                    lockProfile(false);
                    if (res.profile) profileExt.detail = res.profile;
                    message('Profile saved. NPCs using it pick up the change from their next request.');
                    sendEditor('read', { profile: profile.id });
                } else {
                    if (res?.profile) profileExt.detail = res.profile;
                    lockProfile(editorDraft.size > 0);
                    showEditor();
                    message(res?.message || 'Profile could not be saved. Press Refresh and try again.', true);
                }
            }).catch(err => {
                profileExt.busy = false;
                profileSaving = false;
                lockProfile(editorDraft.size > 0);
                showEditor();
                message(err?.message || 'Profile save failed. Press Refresh and try again.', true);
            });
            return;
        }
        sendEditor('save', fields);
    }

    // The unsaved-changes review on close, as for Global Settings.
    function reviewProfile() {
        if (review.open) return;
        const profile = editorSnapshot.profile;
        const name = profileTitle(editorSnapshot.profiles.find(item => item.id === profile.id));
        const first = byId('review-first'), rest = byId('review-rest'), more = byId('review-more');
        byId('review-summary').textContent = (editorDraft.size === 1 ? '1 unsaved change' : editorDraft.size + ' unsaved changes') +
            ' will be lost.';
        first.replaceChildren();
        rest.replaceChildren();
        [...editorDraft.keys()].forEach((field, index) => {
            const setting = field.startsWith('s:') && profile.settings.find(item => item.key === field.slice(2));
            const conn = field.startsWith('c:') && profileExt.detail?.connectors?.find(item => item.column === field.slice(2));
            const item = element('li', '', setting ? setting.label : conn ? conn.label : { label: 'Name', prompt: 'Prompt' }[field]);
            item.append(element('span', '', ' · ' + name));
            (index < 3 ? first : rest).append(item);
        });
        more.hidden = !rest.childElementCount;
        const expand = expanded => {
            rest.hidden = !expanded;
            more.setAttribute('aria-expanded', String(expanded));
            more.textContent = expanded ? 'Show Fewer' : 'Show ' + rest.childElementCount + ' More';
        };
        expand(false);
        more.onclick = () => expand(rest.hidden);
        byId('review-keep').onclick = () => review.close();
        byId('review-discard').onclick = () => {
            if (!review.open) return;
            review.close();
            editorDraft.clear();
            editorConflict = false;
            lockProfile(false);
            send('close');
        };
        hideHelp();
        review.showModal();
        first.parentElement.scrollTop = 0;
    }

    function selectPanel(target, save = false) {
        if (profileDirty || catalogDirty() || catalogSaving || starWork || recovery || uncertain || (port && waiting) || dirtyGlobals() || saving || !byId(target.getAttribute('aria-controls')).hidden || pending || capture || expired || !confirmed) return;
        if (save && target?.dataset?.page) writePref('synth_settings_tab', target.dataset.page);
        window.synthDropdown?.close(false);
        hideHelp();
        if (keyConflict) {
            keyConflict = null;
            message('Key change cancelled.');
            render();
        }
        if (byId('cancel-utilities')) render();
        if (!byId('mcm-page').hidden) localMessage = [status.textContent, status.parentElement.classList.contains('error')];
        clearTimeout(globalTimer);
        waiting = 0;
        resetCommon();
        snapshot = null;
        catalogGlobals = null;
        catalogDraft.clear();
        restoreRefresh = false;
        search.value = '';
        showGlobals();
        clearNpcs();
        modelView = false;
        clearProfiles();
        resetProfileExt();
        editorSelection = 0;
        editorFilter = '';
        refresh.disabled = false;
        for (const tab of panelTabs) {
            const active = tab === target;
            byId(tab.getAttribute('aria-controls')).hidden = !active;
            tab.classList.toggle('active', active);
            tab.tabIndex = active ? 0 : -1;
            tab.setAttribute('aria-selected', String(active));
        }
        if (target === globalsTab) requestGlobals();
        else if (target === npcTab) {
            // Default directly to Known NPCs when available (unless opened directly for a wheel NPC).
            if (!npcOpenPending && !scope.hidden) known.onclick();
            else readNpcs();
        } else if (target === profilesTab) readProfiles();
        else message(...localMessage);
    }

    for (const tab of panelTabs) {
        tab.onclick = () => selectPanel(tab, true);
        tab.onkeydown = event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key) || capture) return;
            event.preventDefault();
            const step = event.key === 'ArrowLeft' ? -1 : 1;
            const target = event.key === 'Home' ? globalsTab : event.key === 'End' ? localTab :
                panelTabs[(panelTabs.indexOf(tab) + step + panelTabs.length) % panelTabs.length];
            target.click();
            target.focus();
        };
    }
    // The browser takes focus. Keep every draft mounted until the user finishes it here.
    const webLinks = byId('web-links');
    function openWeb(event, destination) {
        if (!event.isTrusted || !event.currentTarget.isConnected || !document.hasFocus() || !webLinks ||
            webLinks.hidden || !confirmed || retired || expired) return;
        if (pending || capture || keyConflict || drafts.size || profileDirty || profileSaving || profileUncertain ||
            saving || dirtyGlobals() || catalogDirty() || catalogSaving || starWork || waiting || uncertain || recovery ||
            npcPending || awaitingProfile || npcHasAnyDraft() || npcEdit.work) {
            message('Finish or discard your changes before opening the browser.', true);
            return;
        }
        const { opening, generation, revision } = confirmed;
        try {
            window.synthMcmCommand(JSON.stringify({ type: 'settings.web.v1', opening, generation, revision, destination }));
        } catch { message('Browser unavailable.', true); }
    }

    // Bind detail links to the displayed snapshot, even when labels repeat.
    function addEditor(parent, destination) {
        if (!webLinks || webLinks.hidden) return;
        const link = element('button', 'button secondary compact', 'Edit On The Web');
        link.type = 'button';
        link.dataset.editor = destination;
        link.onclick = event => openWeb(event, destination);
        parent.append(' ', link);
    }
    webLinks?.querySelectorAll('[data-web]').forEach(button => {
        button.onclick = event => {
            let destination = button.dataset.web;
            if (destination === 'profiles' && !profilesPanel.hidden && inspection && inspectedProfileId)
                destination = 'profile:' + profileRequest + ':' + inspectedProfileId;
            if (destination === 'npcs' && !npcPanel.hidden)
                destination = npcDetail.querySelector('[data-editor]')?.dataset.editor ?? destination;
            openWeb(event, destination);
        };
    });

    refresh.onclick = () => !npcPanel.hidden ? (knownActive ? lookup(knownOffset) : readNpcs()) : !profilesPanel.hidden ? readProfiles() : globalPanel.hidden ? send('read') : requestGlobals();
    close.onclick = () => send('close');
    window.addEventListener('pagehide', () => {
        window.synthDropdown?.close(false);
        hideHelp();
        retired = true;
        if (review?.open) review.close();
        clearNpcs();
        clearProfiles();
        clearTimeout(globalTimer);
        waiting = 0;
        resetCommon();
        snapshot = null;
        catalogGlobals = null;
        catalogDraft.clear();
        serverQueue.length = 0;
        serverInFlight = null;
        showGlobals();
        clearTimeout(timer);
        pending = null;
        expired = true;
        capture = '';
        keyConflict = null;
        confirmed = null;
    });
    window.addEventListener('keydown', event => {
        // Keep Tab inside an open MCM question; the page behind it is inert.
        const question = document.querySelector('.mcm-confirm');
        if (event.key === 'Tab' && question) {
            const stops = [...question.querySelectorAll('button:enabled')];
            const at = stops.indexOf(document.activeElement);
            if (stops.length) {
                event.preventDefault();
                stops[at < 0 ? 0 : (at + (event.shiftKey ? -1 : 1) + stops.length) % stops.length].focus();
            }
            return;
        }
        // Holding Enter through a dialog transition must not activate the next button.
        if (event.repeat && (!globalPanel.hidden || knownActive) && document.activeElement.matches('button') &&
            (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
            return;
        }
        if (event.repeat && (capture || event.key === 'Escape' || (keyConflict && scan.get(event.code) === keyConflict.code) ||
            (event.key === 'Enter' && document.activeElement.closest('.mcm-confirm, [data-setting^="Hotkeys."]')))) {
            event.preventDefault();
            return;
        }
        if (!capture && event.key !== 'Escape') return;
        event.preventDefault();
        event.stopPropagation();
        if (npcEditor?.open) return review?.open ? review.close() : requestCloseNpcEditor();
        if (detailIndex !== null) return returnToResults();
        if (review?.open) return review.close();
        if (byId('cancel-utilities')) return byId('cancel-utilities').click();
        if (keyConflict && !pending && !expired) return cancelConflict();
        if (!capture) return send('close');
        if (event.key === 'Escape') {
            capture = '';
            message('Key capture cancelled.');
            render();
        } else if (scan.has(event.code)) {
            requestKey(capture, scan.get(event.code));
        } else {
            message('Unsupported key. Choose another key or press Esc to cancel.', true);
        }
    });
    render();
})();
