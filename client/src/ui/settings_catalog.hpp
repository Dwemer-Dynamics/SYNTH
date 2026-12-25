#pragma once

// Engine-free description of SYNTH's in-game settings pages.
//
// This table is the single description of the SYNTH pages that the F4SE Menu
// Framework adapter renders. It carries no state: every value is read from the
// authoritative `synth::config::Config` and every edit is written back to the
// authoritative INI override, so the catalog can never become a second settings
// store. Row order and labels are presentation only: INI sections, keys, ranges
// and framework hotkey identifiers are the stable contract and never change.

#include "core/config.hpp"

#include <array>
#include <cstdint>
#include <span>
#include <string>
#include <string_view>

namespace synth::ui {

enum class SettingKind : unsigned char {
    section,   // non-interactive heading
    note,      // non-interactive informational row
    toggle,    // bool
    integer,   // std::uint32_t within [minimum, maximum]
    decimal,   // double within [minimum, maximum]
    keybind,   // DirectInput scan code within [minimum, maximum]
    action,    // momentary control that sets a bool the runtime re-arms
    microphone,  // Windows recording-device endpoint ID, chosen from a list of connected devices
    choice,    // std::uint32_t index into `options`, within [minimum, maximum]
};

struct Setting final {
    // Literal pointers, not views: every one of these is handed straight to a
    // C UI API that needs a NUL terminator.
    const char* label;
    const char* help;
    std::string_view section;  // INI section; empty for section/note rows
    std::string_view key;      // INI key; empty for section/note rows
    SettingKind kind{SettingKind::section};
    double minimum{};
    double maximum{};
    double step{};
    std::span<const char* const> options{};  // choice labels, in index order

    [[nodiscard]] constexpr bool interactive() const noexcept {
        return kind != SettingKind::section && kind != SettingKind::note;
    }
};

struct Page final {
    const char* title;
    std::span<const Setting> settings;
    std::string_view right_heading{};  // First section in the second column when space permits.
};

// ------------------------------------------------------------ control menu ---
//
// The in-game Control menu's vocabulary, kept here for the same reason the
// settings pages are: one engine-free description that both the renderer and any
// consumer read, so a label and the value that travels to the game thread can
// never drift apart. These rows are deliberately not `Setting`s - none of them is
// a persisted INI override, and the Control menu is a separate surface from the
// settings pages. See `ui/control_menu.hpp`.
struct ControlOption final {
    // Literal pointers, not views: both are handed straight to a C UI API that
    // needs a NUL terminator, and `value` is compared against strings the game
    // thread published.
    const char* label;  // what the player reads
    const char* value;  // what travels to the game thread, verbatim
    const char* help;
    const char* group{};  // optional presentation heading; never sent to the server
};

inline constexpr std::array<ControlOption, 10> chat_modes{{
    {"Standard", "STANDARD", "Normal conversational replies.", "Conversation"},
    {"Whisper", "WHISPER", "Only the selected listener hears you, within 200 game units.", "Conversation"},
    {"Close", "CLOSE", "Nearby NPCs within 200 game units may overhear you.", "Conversation"},
    {"Shout", "SHOUT", "Raised replies that carry further than normal speech.", "Conversation"},
    {"Auto Chat", "AUTOCHAT", "Rewrite your instruction as a line for your character, then send it to the selected NPC immediately.", "Conversation"},
    {"Narrator", "NARRATOR", "Route the exchange through The Narrator.", "Narration"},
    {"Director", "DIRECTOR", "Direct the selected NPC using supported dialogue and actions. Multi-NPC scene orchestration is not available yet.", "Direction"},
    {"Cheat Mode", "CHEATMODE", "Give direct instructions using SYNTH's supported actions; unsupported commands remain blocked.", "Direction"},
    {"Injection Log", "INJECTION_LOG", "Record injected context without producing a reply.", "Context Injection"},
    {"Injection Chat", "INJECTION_CHAT", "Inject context and continue the conversation.", "Context Injection"},
}};

inline constexpr std::array<ControlOption, 4> llm_models{{
    {"Standard", "standard", "The server-configured Standard model slot."},
    {"Fast", "fast", "The server-configured Fast model slot."},
    {"Powerful", "powerful", "The server-configured Powerful model slot."},
    {"Experimental", "experimental", "The server-configured Experimental model slot."},
}};

// Who player speech and typed text address. Everyone needs server support and Standard or Shout chat mode.
inline constexpr std::array<ControlOption, 2> audiences{{
    {"Normal", "normal", "Existing automatic and targeted conversation behavior."},
    {"Everyone", "everyone", "Address eligible NPCs within Standard or Shout hearing range; one NPC replies."},
}};

// Who a dynamic profile refresh is asked for. The Control menu maps each of
// these onto its own action, so the consumer never has to parse a scope string.
inline constexpr std::array<ControlOption, 3> profile_scopes{{
    {"Refresh This NPC", "target", "Rebuild the dynamic profile for the NPC you are talking to."},
    {"Refresh Nearby NPCs", "nearby", "Rebuild dynamic profiles for managed NPCs around you."},
    {"Refresh The Narrator", "narrator", "Rebuild The Narrator's dynamic profile."},
}};

// Stable identifiers for the hotkeys SYNTH publishes to the F4SE Menu Framework
// hotkey registry. The framework namespaces bindings by this string, so the
// prefix must stay unique across mods and stable across releases.
struct HotkeyBinding final {
    const char* framework_id;
    std::string_view key;  // INI key inside [Hotkeys]
    const char* label;
};

// `SYNTH.VoiceChat` keeps its original identifier although the control is now
// labelled Push-To-Talk, so saved framework bindings still resolve.
inline constexpr std::array<HotkeyBinding, 12> hotkey_bindings{{
    {"SYNTH.Chatbox", "TalkToNPC", "Chat"},
    {"SYNTH.VoiceChat", "ToggleVoice", "Push-To-Talk"},
    {"SYNTH.HaltActions", "StopTalking", "Halt AI Actions"},
    {"SYNTH.Control", "SYNTHControl", "SYNTH Control"},
    {"SYNTH.OpenMicMute", "OpenMicMute", "Open Mic Mute"},
    {"SYNTH.ManualActivate", "ManualActivate", "Activate NPC"},
    {"SYNTH.PipVision", "PipVision", "Use PipVision"},
    {"SYNTH.WriteDiary", "WriteDiary", "Write NPC Diary"},
    {"SYNTH.CancelConversation", "CancelConversation", "Cancel Conversation"},
    {"SYNTH.ContinueSpeaking", "ContinueSpeaking", "Continue Speaking"},
    {"SYNTH.ChatStatus", "ChatStatus", "Status HUD"},
    {"SYNTH.ItemNpc", "ItemNpc", "Item NPC"},
}};

namespace detail {

// All twelve keyboard bindings live on this page, each exactly once. Target text
// follows the flat conversation policy: the crosshair NPC first, otherwise the
// nearest eligible NPC within hearing range for the current chat mode. The
// visible notes say where a rebind takes effect: the framework registry only
// mirrors SYNTH's INI for conflict checks and is never read back.
// Theme Colour presets, in INI order. ui/theme_colour.hpp holds their colours.
inline constexpr const char* theme_colours[] = {"Pip-Boy Green", "Amber", "Blue", "White", "Match Game HUD Colour"};
inline constexpr const char* child_activation_modes[] = {"Auto", "Manual", "Off"};
inline constexpr const char* actor_activation_modes[] = {"Auto", "Manual", "Off"};

inline constexpr Setting hotkeys_page[] = {
    {"Chat & Tools", "", "", "", SettingKind::section},
    {"Start here: bind Chat or Push-To-Talk, plus SYNTH Control.",
     "Open SYNTH > Controls to assign keys. All twelve start unbound. Chat opens text dialogue; "
     "Push-To-Talk records while held. SYNTH Control opens the SYNTH PrismaUI menu (falling back "
     "to the legacy F4SE Menu Framework control menu if PrismaUI is not installed).",
     "", "", SettingKind::note},
    {"Change SYNTH keys here or in SYNTH_custom.ini.",
     "SYNTH reads its keys from SYNTH_custom.ini, and a change on this page is saved there. "
     "Editing a SYNTH entry on the menu framework's own Hotkeys page does not change the key "
     "SYNTH uses. 0 leaves a key unbound.",
     "", "", SettingKind::note},
    {"Conflict checks cover menu framework hotkeys only.",
     "A key chosen here is refused if another menu framework hotkey already uses it. Duplicate "
     "keys typed into SYNTH_custom.ini, and keys used by the game or other mods, may not be "
     "detected.",
     "", "", SettingKind::note},
    {"Chat",
     "Open text dialogue. The NPC in your crosshair is preselected, otherwise the nearest "
     "eligible NPC within hearing range; pick another nearby NPC from the To: list before "
     "sending. Narrator and Injection Log chat modes select no NPC. Unbound by default.",
     "Hotkeys", "TalkToNPC", SettingKind::keybind, 0, 255, 1},
    {"Push-To-Talk",
     "Hold to talk to the selected NPC. Unbound by default. Recording starts on press and is "
     "sent on release. The NPC is chosen when recording starts (your crosshair NPC, otherwise "
     "the nearest eligible NPC within hearing range) and does not change while you speak. "
     "Narrator and Injection Log chat modes choose no NPC. Needs Enable Push-To-Talk on the "
     "Voice & Audio page.",
     "Hotkeys", "ToggleVoice", SettingKind::keybind, 0, 255, 1},
    {"Halt AI Actions",
     "Hard stop dialogue, requests, media, playback, rechat, and active actions. Unbound by default.",
     "Hotkeys", "StopTalking", SettingKind::keybind, 0, 255, 1},
    {"SYNTH Control",
     "Open the SYNTH PrismaUI menu (NPC wheel, chat, settings, diaries, Background Life, plugins, "
     "and server pages). Falls back to the legacy F4SE Menu Framework control menu if PrismaUI is "
     "not installed. Unbound by default.",
     "Hotkeys", "SYNTHControl", SettingKind::keybind, 0, 255, 1},
    {"Open Mic Mute",
     "Toggle open mic mute for this session without saving it. Mute Open Mic on the Voice & Audio "
     "page is the saved setting. Unbound by default.",
     "Hotkeys", "OpenMicMute", SettingKind::keybind, 0, 255, 1},
    {"NPC Controls", "", "", "", SettingKind::section},
    {"Activate NPC", "Activate the targeted NPC as a SYNTH AI agent. Unbound by default.",
     "Hotkeys", "ManualActivate", SettingKind::keybind, 0, 255, 1},
    {"Use PipVision",
     "Tap to capture the scene, double-tap to set the targeted NPC portrait, or hold to ask the "
     "nearest NPC to describe the scene. Unbound by default.",
     "Hotkeys", "PipVision", SettingKind::keybind, 0, 255, 1},
    {"Write NPC Diary", "Point at an NPC and press once to request a diary entry. Unbound by default.",
     "Hotkeys", "WriteDiary", SettingKind::keybind, 0, 255, 1},
    {"Cancel Conversation",
     "Stop the current conversation: pending replies are dropped, a line being spoken is cut off, and the "
     "next thing you say starts a new conversation. Unlike Halt AI Actions it keeps SYNTH running. Unbound by default.",
     "Hotkeys", "CancelConversation", SettingKind::keybind, 0, 255, 1},
    {"Continue Speaking",
     "Ask the NPC you are talking to (the one in your crosshair) to keep talking. Works once the current reply has "
     "finished. The chatbox has the same button. Unbound by default.",
     "Hotkeys", "ContinueSpeaking", SettingKind::keybind, 0, 255, 1},
    {"Status HUD",
     "Show or hide the SYNTH status card with connection, speaker, pending replies and requests "
     "waiting. Visible by default. In VR the key shows a one-time message. Unbound by default.",
     "Hotkeys", "ChatStatus", SettingKind::keybind, 0, 255, 1},
    {"Item NPC",
     "Open the Item NPC panel directly to turn the object you are looking at into an AI NPC. "
     "Flat only. Unbound by default.",
     "Hotkeys", "ItemNpc", SettingKind::keybind, 0, 255, 1},
};

inline constexpr Setting sound_page[] = {
    {"Playback", "", "", "", SettingKind::section},
    {"AI Voice Volume", "Set AI NPC speech volume.",
     "Audio", "VoiceVolume", SettingKind::integer, 0, 100, 5},
    {"Narrator & Player Volume",
     "Adjust narrator and player TTS relative to AI voice volume. 100 keeps the current level.",
     "Audio", "HeadVoiceVolume", SettingKind::integer, 0, 200, 5},
    {"Directional Audio", "Control player-heard spatial voice playback.",
     "Audio", "Enable3DPlayback", SettingKind::toggle},
    {"Lower Music During Speech", "Lower music during audible speech without changing the music slider.",
     "Audio", "DuckMusic", SettingKind::toggle},
    {"Muffle Obstructed Voices", "Soften 3D NPC voices behind obstacles and underwater.",
     "Audio", "Muffle", SettingKind::toggle},
    {"Pause In Menus",
     "Pause active AI dialogue audio while menus or the Pip-Boy are open.",
     "Behavior", "PauseDialogueOnMenu", SettingKind::toggle},
    {"Distance & Timing", "", "", "", SettingKind::section},
    {"AI Voice Distance Scale", "Adjust AI NPC voice volume at distance.",
     "Audio", "DistanceScale", SettingKind::decimal, 0.1, 20.0, 0.1},
    {"Interior Playback Dropoff",
     "Indoor playback dropoff aggressiveness (requires Directional Audio). Lower values are less aggressive.",
     "Audio", "PlaybackDropoffInteriorPercent", SettingKind::integer, 25, 200, 1},
    {"Exterior Playback Dropoff",
     "Outdoor playback dropoff aggressiveness (requires Directional Audio). Lower values are less aggressive.",
     "Audio", "PlaybackDropoffExteriorPercent", SettingKind::integer, 25, 200, 1},
    {"3D Sound Invert Heading", "Try this if 3D audio left and right are reversed.",
     "Audio", "InvertHeading", SettingKind::toggle},
    {"Camera Heading",
     "Base 3D audio direction on the camera instead of the character body. Useful in third-person view.",
     "Audio", "CameraBasedAudio", SettingKind::toggle},
    {"Skip Milliseconds at Beginning", "Skip silence at the beginning of generated voice clips.",
     "Audio", "PreClipMs", SettingKind::integer, 0, 1000, 25},
    {"Skip Milliseconds at End", "Skip silence at the end of generated voice clips.",
     "Audio", "PostClipMs", SettingKind::integer, 0, 1000, 25},
    {"Voice & Face", "", "", "", SettingKind::section},
    {"Resolution of Lip Animations", "Lower values update more often and use more CPU.",
     "Audio", "AnimationResolution", SettingKind::integer, 50, 1500, 50},
    {"Lip-Sync Intensity", "Lower this if mouths open too much.",
     "Audio", "AnimationIntensity", SettingKind::decimal, 0.0, 3.0, 0.1},
    {"Expression Hold Seconds",
     "Flat only. Seconds a line's facial expression stays after the line ends before releasing. 0 releases at once.",
     "Audio", "ExpressionHoldSeconds", SettingKind::integer, 0, 60, 1},
    {"Hold Head Tracking",
     "Flat only. Keep the speaking NPC and the NPC it addresses looking at each other for the whole "
     "exchange, not just the first line.",
     "Audio", "HeadTracking", SettingKind::toggle},
    {"Head Tracking Release",
     "Flat only. Seconds an NPC keeps looking after its last line. 0 releases at once.",
     "Audio", "HeadTrackingReleaseSeconds", SettingKind::integer, 0, 60, 1},
    {"Microphone", "", "", "", SettingKind::section},
    {"Microphone",
     "The recording device for Push-To-Talk and Open Mic. Windows Default follows the default input "
     "device in Windows sound settings. A chosen device that is unplugged is not replaced by another.",
     "OpenMic", "MicrophoneDevice", SettingKind::microphone},
    {"Enable Push-To-Talk",
     "Allow the Push-To-Talk hotkey to record voice input. Set the key on the Controls page.",
     "Input", "PushToTalkEnabled", SettingKind::toggle},
    {"Enable Open Mic",
     "Listen for speech during normal gameplay. The NPC is chosen when speech starts: your "
     "crosshair NPC, otherwise the nearest eligible NPC within hearing range. Narrator and "
     "Injection Log chat modes choose no NPC.",
     "OpenMic", "Enabled", SettingKind::toggle},
    {"Mute Open Mic",
     "Saved preference: mute open mic detection without disabling it. The Open Mic Mute "
     "hotkey on the Controls page only toggles mute for the current session; reloading "
     "restores this saved value.",
     "OpenMic", "Muted", SettingKind::toggle},
    {"Open Mic Sensitivity",
     "RMS threshold for starting a recording. Higher values require louder speech.",
     "OpenMic", "Sensitivity", SettingKind::integer, 100, 10000, 100},
    {"Open Mic End Delay", "Seconds of silence before open mic recording is submitted.",
     "OpenMic", "EndDelaySeconds", SettingKind::decimal, 0.1, 5.0, 0.1},
    {"Calibrate Microphone",
     "Measure your room and voice, then save a matching Open Mic Sensitivity. After the settings "
     "reload, stay quiet for 3 seconds, then speak normally for 4 seconds. Needs Open Mic on and unmuted.",
     "OpenMic", "Calibrate", SettingKind::action},
    {"Open Mic Barge-In Delay",
     "Milliseconds your speech must last over an NPC line before it interrupts the NPC. "
     "0 interrupts at once.",
     "OpenMic", "BargeInConfirmMs", SettingKind::integer, 0, 1000, 50},
    {"Open Mic Barge-In Duck",
     "NPC voice volume, in percent, while speech over it is being confirmed. Needs a barge-in delay. "
     "100 leaves the voice unchanged.",
     "OpenMic", "BargeInDuckPercent", SettingKind::integer, 0, 100, 5},
};

inline constexpr Setting behavior_page[] = {
    {"Scenes", "", "", "", SettingKind::section},
    {"Scene Safety", "Avoid actors currently controlled by active scene or dialogue packages.",
     "Behavior", "SceneSafety", SettingKind::toggle},
    {"AI response timeout", "Maximum time to wait for an AI response, in seconds.",
     "Behavior", "AIResponseTimeout", SettingKind::integer, 5, 180, 5},
    {"Vanilla Voice Hold",
     "Flat only. Seconds an NPC's own game voice stays silent after its SYNTH line, so it does not "
     "bark between lines. 0 gives the voice back at once.",
     "Audio", "VanillaVoiceRestoreSeconds", SettingKind::integer, 0, 30, 1},
    {"Mute Listener's Vanilla Voice",
     "Flat only. Also silence the game voice of the NPC a SYNTH line is addressed to.",
     "Audio", "MuteListenerVoice", SettingKind::toggle},
    {"End Conversation Cooldown",
     "Seconds before an actor who ended a SYNTH conversation can be activated again.",
     "Rechat", "EndConversationCooldown", SettingKind::integer, 0, 300, 5},
    {"Combat", "", "", "", SettingKind::section},
    {"Allow Combat Dialogue", "Allow regular AI dialogue requests while the player is in combat.",
     "Behavior", "EnableCombatDialogue", SettingKind::toggle},
    {"Clear Dialogue Entering Combat",
     "Cancel active AI dialogue and queued responses when combat begins.",
     "Behavior", "CancelDialogueOnCombat", SettingKind::toggle},
    {"Enable Combat Barks", "Allow nearby AI agents to make combat bark comments.",
     "RpgEvents", "CombatBarksEnabled", SettingKind::toggle},
    {"Combat Bark Cooldown", "Seconds between combat bark attempts during combat.",
     "RpgEvents", "CombatBarkPeriodSeconds", SettingKind::integer, 5, 120, 5},
    {"Companion Combat Comments", "After combat, let one following companion who fought nearby comment (flat).",
     "RpgEvents", "CompanionCombatComments", SettingKind::toggle},
    {"Companion Orders", "Flat + VR. Let an NPC follow you, stop following, change pace, take a seat, or enter/exit power armor when it agrees in conversation.",
     "Actions", "CompanionOrders", SettingKind::toggle},
    {"NPC Uses PipVision", "Flat only. Let an NPC you ask what it sees take one PipVision picture and answer about it. "
     "Each look is one extra vision model call.",
     "Actions", "UsePipVision", SettingKind::toggle},
    {"HUD", "", "", "", SettingKind::section},
    {"Show AI Subtitles", "Display passive Fallout-style subtitles while AI audio plays.",
     "Behavior", "ShowAISubtitles", SettingKind::toggle},
    {"Menu Scale (%)", "Enlarge the optional flat menu, wheel and chat where space allows. "
     "Set 100 to restore normal size.",
     "Menu", "UiScale", SettingKind::integer, 100, 200, 10},
    {"Recent Context", "Flat only. Show the latest conversation lines in a corner while you play. "
     "The SYNTH menu switches it too.",
     "Menu", "RecentContext", SettingKind::toggle},
    {"Show Info HUD", "Flat only. Show the compact Info HUD in a corner when you start playing. "
     "The SYNTH menu and Status HUD hotkey switch it too.",
     "Menu", "ShowInfoHud", SettingKind::toggle},
    {"Theme Colour", "Flat only. Colour of the SYNTH menus, chat, prompts and status HUD. Match Game HUD Colour "
     "reads your HUD colour from Fallout4Prefs.ini when a menu opens. A theme pack's override.css wins over this.",
     "Menu", "ThemeColour", SettingKind::choice, 0, 4, 1, theme_colours},
    {"Automatic NPC Portraits", "Flat only. Upload a game view to SYNTH for a missing portrait when aiming at an NPC. "
     "Waits 15 seconds after registration and between portraits. Manual refresh still works.",
     "PipVision", "AutoPortraits", SettingKind::toggle},
    {"Server Connection Notice",
     "Show a notice when the SYNTH server stops answering and another when it answers again.",
     "Server", "ConnectionNotice", SettingKind::toggle},
};

inline constexpr Setting auto_activate_page[] = {
    {"Activation", "", "", "", SettingKind::section},
    {"Enable Auto Activate", "Automatically activate nearby eligible NPCs as SYNTH AI agents.",
     "AutoActivate", "Enabled", SettingKind::toggle},
    {"Interior Auto Activate Distance",
     "AI actors within this distance in interiors are auto activated.",
     "Distance", "ActivatingNpcInterior", SettingKind::integer, 200, 4000, 100},
    {"Exterior Auto Activate Distance", "AI actors within this distance outside are auto activated.",
     "Distance", "ActivatingNpcExterior", SettingKind::integer, 200, 6000, 100},
    {"NPC Types", "", "", "", SettingKind::section},
    {"Add Hostile NPCs", "Allow hostile NPCs to be auto activated.",
     "AutoActivate", "AutoAddHostile", SettingKind::toggle},
    {"Include creatures in auto-activation", "Allow creatures as well as humanoid NPCs to be auto activated.",
     "AutoActivate", "AutoAddCreatures", SettingKind::toggle},
    {"Children",
     "How child NPCs are activated. Manual (default) skips auto-activation but allows manual activation; Off skips them completely.",
     "AutoActivate", "ChildrenMode", SettingKind::choice, 0, 2, 1, child_activation_modes},
};

inline constexpr Setting hearing_page[] = {
    {"Ranges", "", "", "", SettingKind::section},
    {"Interior Spatial Hearing Distance",
     "How far AI actors can hear spoken dialogue in interiors.",
     "SpatialAudio", "InteriorHearingDistance", SettingKind::integer, 100, 4000, 50},
    {"Exterior Spatial Hearing Distance", "How far AI actors can hear spoken dialogue outdoors.",
     "SpatialAudio", "ExteriorHearingDistance", SettingKind::integer, 100, 6000, 50},
    {"Auto Hearing Radius",
     "Default hearing radius used by automatic listener and rechat selection.",
     "SpatialAudio", "AutoHearingDistance", SettingKind::integer, 100, 4000, 50},
    {"Walls Block Hearing",
     "Flat only. Beyond half the hearing distance, walls block bystander NPCs from overhearing.",
     "SpatialAudio", "WallsBlockHearing", SettingKind::toggle},
    {"Dynamic Profiles", "", "", "", SettingKind::section},
    {"Dynamic Profile Timer", "Minutes between automatic dynamic profile refreshes.",
     "DynamicProfile", "TimerMinutes", SettingKind::integer, 5, 240, 5},
    {"Include Narrator", "Include The Narrator in timer-triggered profile refreshes.",
     "DynamicProfile", "IncludeNarrator", SettingKind::toggle},
    {"Bored Events", "", "", "", SettingKind::section},
    {"Bored Event Timer",
     "Seconds of quiet time before SYNTH may ask a nearby managed NPC for an idle comment.",
     "BoredEvents", "TimerSeconds", SettingKind::integer, 5, 600, 5},
    {"Speech Gestures",
     "Flat only. Allow the first line of an NPC reply to play a subtle gesture idle when enabled on the server.",
     "Speech", "Gestures", SettingKind::toggle},
    {"Name Addressing",
     "Route a line that starts with a nearby NPC's name to that NPC instead of the nearest fallback.",
     "Dialogue", "NameAddressing", SettingKind::toggle},
    {"Hide HUD For PipVision",
     "Flat only. Hide the Fallout 4 HUD for the frames captured by PipVision.",
     "PipVision", "HideHUD", SettingKind::toggle},
    {"AI Quest Notices",
     "Flat only. Show HUD notices when an AI Quest starts, advances, or completes.",
     "Quests", "AiQuestNotices", SettingKind::toggle},
};

inline constexpr Setting tools_page[] = {
    {"Initialization", "", "", "", SettingKind::section},
    {"Initialize SYNTH",
     "Reconnect SYNTH and republish the current Fallout runtime context to the SYNTH server.",
     "Tools", "InitializeSYNTH", SettingKind::action},
};

}  // namespace detail

inline constexpr std::array<Page, 6> pages{{
    {"Controls", detail::hotkeys_page, "NPC Controls"},
    {"Voice & Audio", detail::sound_page, "Voice & Face"},
    {"Dialogue & HUD", detail::behavior_page, "HUD"},
    {"NPCs & World", detail::hearing_page, "Dynamic Profiles"},
    {"NPC Activation", detail::auto_activate_page, "NPC Types"},
    {"Status", detail::tools_page},
}};

// Reads the live value of a setting out of the authoritative configuration.
// Booleans come back as 0 or 1 so every widget can share one numeric path.
[[nodiscard]] inline double current_value(const config::Config& configuration,
                                          const Setting& setting) {
    const auto section = setting.section;
    const auto key = setting.key;
    const auto boolean = [](bool value) { return value ? 1.0 : 0.0; };
    if (section == "PipVision" && key == "AutoPortraits") return boolean(configuration.behavior.auto_portraits);
    if (section == "PipVision" && key == "HideHUD") return boolean(configuration.behavior.pip_vision_hide_hud);
    if (section == "Speech" && key == "Gestures") return boolean(configuration.audio.speech_gestures);
    if (section == "Dialogue" && key == "NameAddressing") return boolean(configuration.behavior.name_addressing);
    if (section == "Quests" && key == "AiQuestNotices") return boolean(configuration.behavior.ai_quest_notices);
    if (section == "Menu" && key == "UiScale") return configuration.menu_scale;
    if (section == "Menu" && key == "RecentContext") return boolean(configuration.hud_corners.recent);
    if (section == "Menu" && key == "ShowInfoHud") return boolean(configuration.show_info_hud);
    if (section == "Menu" && key == "ThemeColour") return configuration.theme_colour;
    if (section == "Input") {
        if (key == "PushToTalkEnabled") return boolean(configuration.input.push_to_talk_enabled);
    } else if (section == "Hotkeys") {
        if (key == "TalkToNPC") return configuration.hotkeys.talk_to_npc;
        if (key == "ToggleVoice") return configuration.hotkeys.toggle_voice;
        if (key == "SYNTHControl") return configuration.hotkeys.synth_control;
        if (key == "ManualActivate") return configuration.hotkeys.manual_activate;
        if (key == "StopTalking") return configuration.hotkeys.hard_halt;
        if (key == "PipVision") return configuration.hotkeys.pip_vision;
        if (key == "OpenMicMute") return configuration.hotkeys.open_mic_mute;
        if (key == "WriteDiary") return configuration.hotkeys.write_diary;
        if (key == "CancelConversation") return configuration.hotkeys.cancel_conversation;
        if (key == "ContinueSpeaking") return configuration.hotkeys.continue_speaking;
        if (key == "ChatStatus") return configuration.hotkeys.chat_status;
        if (key == "ItemNpc") return configuration.hotkeys.item_npc;
    } else if (section == "AutoActivate") {
        if (key == "Enabled") return boolean(configuration.activation.enabled);
        if (key == "AutoAddHostile") return boolean(configuration.activation.include_hostile);
        if (key == "AutoAddCreatures") return boolean(configuration.activation.include_creatures);
        if (key == "ChildrenMode") return static_cast<double>(configuration.activation.children_mode);
    } else if (section == "Distance") {
        if (key == "ActivatingNpcInterior") return configuration.activation.interior_distance;
        if (key == "ActivatingNpcExterior") return configuration.activation.exterior_distance;
    } else if (section == "SpatialAudio") {
        if (key == "InteriorHearingDistance")
            return configuration.activation.interior_hearing_distance;
        if (key == "ExteriorHearingDistance")
            return configuration.activation.exterior_hearing_distance;
        if (key == "AutoHearingDistance")
            return configuration.activation.automatic_hearing_distance;
        if (key == "WallsBlockHearing")
            return boolean(configuration.activation.walls_block_hearing);
    } else if (section == "Server") {
        if (key == "ConnectionNotice") return boolean(configuration.server.connection_notice);
    } else if (section == "Behavior") {
        if (key == "AIResponseTimeout") return configuration.behavior.ai_response_timeout_seconds;
        if (key == "PauseDialogueOnMenu")
            return boolean(configuration.behavior.pause_dialogue_in_menus);
        if (key == "ShowAISubtitles") return boolean(configuration.behavior.show_subtitles);
        if (key == "SceneSafety") return boolean(configuration.behavior.scene_safety);
        if (key == "EnableCombatDialogue")
            return boolean(configuration.behavior.enable_combat_dialogue);
        if (key == "CancelDialogueOnCombat")
            return boolean(configuration.behavior.cancel_dialogue_on_combat);
    } else if (section == "RpgEvents") {
        if (key == "CombatBarksEnabled") return boolean(configuration.behavior.combat_barks_enabled);
        if (key == "CombatBarkPeriodSeconds")
            return configuration.behavior.combat_bark_period_seconds;
        if (key == "CompanionCombatComments") return boolean(configuration.behavior.companion_combat_comments);
    } else if (section == "Actions") {
        if (key == "CompanionOrders") return boolean(configuration.behavior.companion_orders);
        if (key == "UsePipVision") return boolean(configuration.behavior.use_pipvision);
    } else if (section == "DynamicProfile") {
        if (key == "TimerMinutes") return configuration.behavior.dynamic_profile_minutes;
        if (key == "IncludeNarrator")
            return boolean(configuration.behavior.dynamic_profile_include_narrator);
    } else if (section == "BoredEvents") {
        if (key == "TimerSeconds") return configuration.behavior.bored_event_seconds;
    } else if (section == "Rechat") {
        if (key == "EndConversationCooldown")
            return configuration.behavior.end_conversation_cooldown_seconds;
    } else if (section == "Audio") {
        if (key == "VoiceVolume") return configuration.audio.voice_volume_percent;
        if (key == "HeadVoiceVolume") return configuration.audio.head_voice_volume_percent;
        if (key == "DuckMusic") return boolean(configuration.audio.duck_music);
        if (key == "Muffle") return boolean(configuration.audio.muffle);
        if (key == "Enable3DPlayback") return boolean(configuration.audio.spatial_playback);
        if (key == "DistanceScale") return configuration.audio.distance_scale;
        if (key == "PlaybackDropoffInteriorPercent")
            return configuration.audio.interior_dropoff_percent;
        if (key == "PlaybackDropoffExteriorPercent")
            return configuration.audio.exterior_dropoff_percent;
        if (key == "InvertHeading") return boolean(configuration.audio.invert_heading);
        if (key == "CameraBasedAudio") return boolean(configuration.audio.camera_listener);
        if (key == "PreClipMs") return configuration.audio.pre_clip_ms;
        if (key == "PostClipMs") return configuration.audio.post_clip_ms;
        if (key == "AnimationResolution") return configuration.audio.lip_animation_resolution;
        if (key == "AnimationIntensity") return configuration.audio.lip_animation_intensity;
        if (key == "ExpressionHoldSeconds") return configuration.audio.expression_hold_seconds;
        if (key == "HeadTracking") return boolean(configuration.audio.head_tracking);
        if (key == "HeadTrackingReleaseSeconds") return configuration.audio.head_tracking_release_seconds;
        if (key == "VanillaVoiceRestoreSeconds") return configuration.audio.vanilla_voice_restore_seconds;
        if (key == "MuteListenerVoice") return boolean(configuration.audio.mute_listener_voice);
    } else if (section == "OpenMic") {
        if (key == "Enabled") return boolean(configuration.input.open_microphone);
        if (key == "Muted") return boolean(configuration.audio.open_mic_muted);
        if (key == "Sensitivity") return configuration.audio.open_mic_sensitivity;
        if (key == "EndDelaySeconds") return configuration.audio.open_mic_end_delay_seconds;
        if (key == "Calibrate") return boolean(configuration.audio.calibrate_requested);
        if (key == "BargeInConfirmMs") return configuration.audio.barge_in_confirm_ms;
        if (key == "BargeInDuckPercent") return configuration.audio.barge_in_duck_percent;
        // The device is text; the picker reads configuration.audio.microphone_device directly.
        if (key == "MicrophoneDevice") return 0.0;
    } else if (section == "Tools") {
        if (key == "InitializeSYNTH") return boolean(configuration.tools.initialize_requested);
    }
    throw config::ConfigError{"setting catalog references an unknown key: " +
                             std::string{section} + "." + std::string{key}};
}

// Renders a value in exactly the syntax `synth::config` accepts, clamped to the
// declared range so a widget can never persist an unparseable override.
[[nodiscard]] inline std::string format_value(const Setting& setting, double value) {
    if (setting.kind == SettingKind::toggle || setting.kind == SettingKind::action) {
        return value != 0.0 ? "true" : "false";
    }
    const auto clamped = value < setting.minimum   ? setting.minimum
                         : value > setting.maximum ? setting.maximum
                                                   : value;
    if (setting.kind == SettingKind::decimal) {
        // Two fraction digits cover every 0.1-step decimal SYNTH exposes and
        // stay inside the parser range checks after truncation.
        auto text = std::to_string(clamped);
        const auto dot = text.find('.');
        if (dot != std::string::npos && text.size() > dot + 3) {
            text.resize(dot + 3);
        }
        return text;
    }
    return std::to_string(static_cast<std::uint32_t>(clamped + 0.5));
}

// Locates the catalog row backing an INI key so the hotkey bridge and the pages
// can never disagree about a range or a label.
[[nodiscard]] inline const Setting* find_setting(std::string_view section, std::string_view key) {
    for (const auto& page : pages) {
        for (const auto& setting : page.settings) {
            if (setting.interactive() && setting.section == section && setting.key == key) {
                return &setting;
            }
        }
    }
    return nullptr;
}

// -------------------------------------------------- extended MCM settings ---
//
// Fallout 4-native MCM preferences persisted in Data/F4SE/Plugins/SYNTH_mcm.ini
// alongside SYNTH_custom.ini so core/config.hpp stays strictly backward-compatible.
struct ExtendedSetting final {
    const char* label;
    const char* help;
    std::string_view section;
    std::string_view key;
    SettingKind kind{SettingKind::toggle};
    double default_value{};
    double minimum{};
    double maximum{};
    double step{};
    std::span<const char* const> options{};
};

inline constexpr std::array<ExtendedSetting, 22> extended_settings{{
    // Granular Fallout 4 NPC Activation categories (0 = Auto, 1 = Manual, 2 = Off)
    {"Humanoids", "How human settlers, residents, and travellers join SYNTH.",
     "AutoActivate", "Humanoids", SettingKind::choice, 0.0, 0.0, 2.0, 1.0, detail::actor_activation_modes},
    {"Followers & Companions", "How active followers and companions join SYNTH.",
     "AutoActivate", "Followers", SettingKind::choice, 0.0, 0.0, 2.0, 1.0, detail::actor_activation_modes},
    {"Ghouls", "How non-feral ghouls join SYNTH.",
     "AutoActivate", "Ghouls", SettingKind::choice, 1.0, 0.0, 2.0, 1.0, detail::actor_activation_modes},
    {"Synths", "How synthetic NPCs join SYNTH.",
     "AutoActivate", "Synths", SettingKind::choice, 1.0, 0.0, 2.0, 1.0, detail::actor_activation_modes},
    {"Super Mutants", "How super mutants join SYNTH.",
     "AutoActivate", "SuperMutants", SettingKind::choice, 1.0, 0.0, 2.0, 1.0, detail::actor_activation_modes},
    {"Robots", "How robots (Mr. Handy, Protectrons, Assaultrons, Synths) join SYNTH.",
     "AutoActivate", "Robots", SettingKind::choice, 1.0, 0.0, 2.0, 1.0, detail::actor_activation_modes},
    {"Creatures", "How wasteland creatures and animals join SYNTH.",
     "AutoActivate", "CreaturesMode", SettingKind::choice, 2.0, 0.0, 2.0, 1.0, detail::actor_activation_modes},
    {"Guards", "Off skips settlement and city guards even when their category is Auto.",
     "AutoActivate", "Guards", SettingKind::choice, 0.0, 0.0, 2.0, 1.0, detail::actor_activation_modes},
    {"Named NPCs Only", "Skip generic unnamed settlers, raiders, and residents during auto-activation.",
     "AutoActivate", "NamedOnly", SettingKind::toggle, 0.0, 0.0, 1.0, 1.0},
    // Perception
    {"Perception", "Let NPCs use what they see around them. Also enable NPC Perception in Global Settings.",
     "Perception", "Enabled", SettingKind::toggle, 1.0, 0.0, 1.0, 1.0},
    // Seat behavior
    {"Seat Search Range", "How far an NPC searches for a nearby chair or bench.",
     "Seat", "SearchRadius", SettingKind::integer, 1400.0, 100.0, 8100.0, 100.0},
    {"Seat Max Height Difference", "Maximum vertical distance when choosing a seat on another floor.",
     "Seat", "MaxHeightDelta", SettingKind::integer, 200.0, 50.0, 1000.0, 50.0},
    {"Seat Duration", "How many game hours a seated NPC remains seated.",
     "Seat", "DurationGameHours", SettingKind::decimal, 2.0, 0.5, 72.0, 0.5},
    {"Allow Owned Seats", "Allow NPCs to use furniture owned by another actor or faction.",
     "Seat", "AllowOwned", SettingKind::toggle, 0.0, 0.0, 1.0, 1.0},
    {"Ground Sit Fallback", "Sit on the ground if no suitable seat is found nearby.",
     "Seat", "GroundFallback", SettingKind::toggle, 1.0, 0.0, 1.0, 1.0},
    // PipVision Gestures
    {"PipVision Gestures", "Tap: remember this view. Double-tap: capture NPC portrait. Hold: nearby NPC comments.",
     "PipVision", "Gestures", SettingKind::toggle, 1.0, 0.0, 1.0, 1.0},
    // Max Recording Time
    {"Max Recording Time", "Maximum duration of a Push-To-Talk recording in seconds; longer clips are discarded.",
     "Voice", "MaxRecordingSeconds", SettingKind::decimal, 10.0, 1.0, 15.0, 0.5},
    // Extended Hotkeys
    {"Recent Context", "Show or hide the Recent Context viewer while playing.",
     "Hotkeys", "RecentContext", SettingKind::keybind, 0.0, 0.0, 255.0, 1.0},
    {"Interact", "Open Interact on the targeted NPC or object.",
     "Hotkeys", "Interact", SettingKind::keybind, 0.0, 0.0, 255.0, 1.0},
    {"Configure NPC", "Open the NPC Editor directly for the targeted NPC.",
     "Hotkeys", "ConfigureNpc", SettingKind::keybind, 0.0, 0.0, 255.0, 1.0},
    {"Release Orders", "Clear active SYNTH companion orders and Background Life tasks on your target.",
     "Hotkeys", "ReleaseOrders", SettingKind::keybind, 0.0, 0.0, 255.0, 1.0},
    {"Utilities", "Open the SYNTH Utilities panel for voice sample imports and tools.",
     "Hotkeys", "Utilities", SettingKind::keybind, 0.0, 0.0, 255.0, 1.0},
}};

[[nodiscard]] inline const ExtendedSetting* find_extended_setting(std::string_view section, std::string_view key) {
    for (const auto& setting : extended_settings) {
        if (setting.section == section && setting.key == key) return &setting;
    }
    return nullptr;
}

[[nodiscard]] inline std::string format_extended_value(const ExtendedSetting& setting, double value) {
    Setting proxy{setting.label, setting.help, setting.section, setting.key,
                  setting.kind, setting.minimum, setting.maximum, setting.step, setting.options};
    return format_value(proxy, value);
}

}  // namespace synth::ui
