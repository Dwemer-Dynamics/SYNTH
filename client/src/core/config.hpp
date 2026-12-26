#pragma once

#include <algorithm>
#include <array>
#include <cctype>
#include <charconv>
#include <cmath>
#include <compare>
#include <cstdint>
#include <filesystem>
#include <fstream>
#include <iterator>
#include <map>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <system_error>
#include <unordered_set>

namespace synth::config {

enum class LogLevel : unsigned char { trace, debug, info, warning, error };

struct ServerConfig {
    bool operator==(const ServerConfig&) const = default;
    std::string base_url{"http://127.0.0.1:8110/synth/"};
    std::uint32_t connect_timeout_ms{2'000};
    std::uint32_t request_timeout_ms{120'000};
    bool allow_remote{false};
    bool connection_notice{true}; // Tell the player when the server stops answering and when it returns.
    bool wake_channel{true};      // Use the server's wake-up channel when it runs; polling stays the fallback without it.
    bool game_rpc{true};          // Answer the server's read-only calls to the game over that channel (needs WakeChannel).
    bool message_queue{true};     // Ask the server for queued speech results fetched by message id (capability message.queue).
};

struct RuntimeConfig {
    bool operator==(const RuntimeConfig&) const = default;
    bool enabled{true};
    LogLevel log_level{LogLevel::info};
    bool diagnostics_include_payloads{false};
};

struct LimitsConfig {
    bool operator==(const LimitsConfig&) const = default;
    std::uint32_t max_response_bytes{1'048'576};
    std::uint32_t max_pending_requests{8};
};

struct InputConfig {
    bool operator==(const InputConfig&) const = default;
    bool push_to_talk_enabled{true};
    bool open_microphone{false};
    std::uint32_t vr_dashboard_button{};
};

// [VRInput] VoiceTarget: which pointer picks the listener first on Fallout 4 VR.
enum class VrVoiceTarget : unsigned char { automatic, headset, right, left };

// [VRInput] Fallout 4 VR controller bindings. The flat client accepts and ignores the section.
// Buttons are encoded by detail::parse_vr_button: 0 is unbound.
struct VrInputConfig {
    bool operator==(const VrInputConfig&) const = default;
    static constexpr std::uint32_t chord_bit = 0x10000;  // Grip+: the same hand's grip must be held.
    std::uint32_t push_to_talk{};
    std::uint32_t cancel{};
    std::uint32_t halt{};
    std::uint32_t continue_speaking{};
    std::uint32_t confirm{};
    std::uint32_t decline{};
    VrVoiceTarget voice_target{VrVoiceTarget::automatic};
    bool show_target{true};
    // Only acts with [Input] OpenMicrophone=true.
    bool pause_open_mic_when_headset_off{true};
};

struct HotkeysConfig {
    bool operator==(const HotkeysConfig&) const = default;
    std::uint32_t talk_to_npc{};
    std::uint32_t toggle_voice{};
    std::uint32_t synth_control{};
    std::uint32_t manual_activate{};
    std::uint32_t hard_halt{};
    std::uint32_t pip_vision{};
    std::uint32_t open_mic_mute{};
    std::uint32_t write_diary{};
    // Explicit player cancel of the live conversation (dialogue.conversation); unbound by default.
    std::uint32_t cancel_conversation{};
    // In-game chat panel (P48): ask the addressed NPC to keep talking; show the status line. Unbound by default.
    std::uint32_t continue_speaking{};
    std::uint32_t chat_status{};
    std::uint32_t item_npc{};
    // Extended CHIM 4 parity hotkeys (bindable via SYNTH_mcm.ini or SYNTH_custom.ini). Unbound by default.
    std::uint32_t recent_context{};
    std::uint32_t interact{};
    std::uint32_t configure_npc{};
    std::uint32_t release_orders{};
    std::uint32_t utilities{};
};

// DirectInput scan codes that never produce typed text characters inside an input/textarea.
// Used so pressing a function/navigation hotkey toggles Chat/Settings closed without interfering with typing.
[[nodiscard]] inline bool is_non_text_dik_key(std::uint32_t code) noexcept {
    return (code >= 0x3BU && code <= 0x44U) || code == 0x57U || code == 0x58U ||
           (code >= 0x64U && code <= 0x66U) || code == 0x3AU || code == 0x45U || code == 0x46U ||
           code == 0x1DU || code == 0x38U || code == 0x9DU || code == 0xB7U || code == 0xB8U ||
           code == 0xC5U || code == 0xC7U || code == 0xC8U || code == 0xC9U || code == 0xCBU ||
           code == 0xCDU || code == 0xCFU || code == 0xD0U || code == 0xD1U || code == 0xD2U ||
           code == 0xD3U;
}

// Runtime preferences persisted in Data/F4SE/Plugins/SYNTH_mcm.ini (matches settings_catalog.hpp extended_settings).
struct ExtendedMcmConfig {
    bool operator==(const ExtendedMcmConfig&) const = default;
    // True once any [AutoActivate] granular key is loaded from SYNTH_mcm.ini so default Config{} keeps legacy behavior.
    bool activation_overrides_present{};
    std::uint8_t activate_humanoids{0};       // 0 = Auto, 1 = Manual, 2 = Off
    std::uint8_t activate_followers{0};
    std::uint8_t activate_ghouls{1};
    std::uint8_t activate_synths{1};
    std::uint8_t activate_super_mutants{1};
    std::uint8_t activate_robots{1};
    std::uint8_t activate_creatures_mode{2};
    std::uint8_t activate_guards{0};
    bool activate_named_only{false};
    bool perception_enabled{true};
    std::uint32_t seat_search_radius{1400};
    std::uint32_t seat_max_height_delta{200};
    double seat_duration_game_hours{2.0};
    bool seat_allow_owned{false};
    bool seat_ground_fallback{true};
    bool pip_vision_gestures{true};
    double voice_max_recording_seconds{10.0};
};

// [AutoActivate] ChildrenMode: 0 = Auto, 1 = Manual (default), 2 = Off.
enum class ChildActivationMode : std::uint8_t { automatic = 0, manual = 1, off = 2 };

struct ActivationConfig {
    bool operator==(const ActivationConfig&) const = default;
    bool enabled{true};
    std::uint32_t interior_distance{1200};
    std::uint32_t exterior_distance{2400};
    std::uint32_t interior_hearing_distance{1050};
    std::uint32_t exterior_hearing_distance{1750};
    std::uint32_t automatic_hearing_distance{784};
    // [SpatialAudio] WallsBlockHearing: flat only; beyond half the hearing distance a wall stops a bystander hearing.
    bool walls_block_hearing{};
    bool include_hostile{};
    bool include_creatures{};
    ChildActivationMode children_mode{ChildActivationMode::manual};
};

struct BehaviorConfig {
    bool operator==(const BehaviorConfig&) const = default;
    std::uint32_t ai_response_timeout_seconds{120};
    bool pause_dialogue_in_menus{true};
    bool show_subtitles{true};
    bool scene_safety{true};
    bool enable_combat_dialogue{};
    bool cancel_dialogue_on_combat{true};
    bool combat_barks_enabled{true};
    std::uint32_t combat_bark_period_seconds{30};
    bool companion_combat_comments{};
    // Flat world events: report witnessed crimes. Off by default; the crime hooks are not checked in game yet.
    bool crime_events{};
    // Flat world events: record lock picked, terminal hacked, items crafted, location cleared, settlement building,
    // harvesting, the player getting addicted, activator use (switches, buttons, levers), perks taken, survival illnesses
    // perk magazines read, speech challenges passed or failed and places discovered in history. No model call.
    bool detail_events{true};
    // Flat world events: a pickup is reported only when the stack's base value x count reaches this; 0 reports every pickup.
    // The server's pickup_min_caps works the same way; the higher of the two applies.
    std::uint32_t pickup_min_value{};
    // Flat PipVision: hide the HUD while a picture is taken. Off by default; not checked in game yet.
    bool pip_vision_hide_hud{};
    // Flat PipVision: field of view in degrees for an NPC portrait capture; 0 keeps the current view. Not checked in game yet.
    std::uint32_t pip_vision_portrait_fov{};
    // Flat [PipVision] BackgroundPlaces: offer vision.place_background.v1, so a new location gets one HUD-free picture the
    // server describes as its look. Off by default (one vision model call per place without a look); not checked in game yet.
    bool background_places{};
    // Flat [PipVision] BackgroundNpcs: offer vision.npc_background.v1, so an NPC in view gets one HUD-free picture the
    // server describes as its look. The server's VISION_BACKGROUND_NPCS decides and is off by default; not checked in game yet.
    bool background_npcs{true};
    // Flat [PipVision] NpcViews: offer vision.npc_view.v1, so an NPC you stand beside and that looks the same way gets one
    // HUD-free picture of its view. The server's NPC_VIEW_PICTURE_MODE decides and is off by default; not checked in game yet.
    bool npc_views{true};
    bool auto_portraits{};
    std::uint32_t dynamic_profile_minutes{30};
    bool dynamic_profile_include_narrator{true};
    std::uint32_t bored_event_seconds{60};
    std::uint32_t end_conversation_cooldown_seconds{60};
    // Flat companion orders (Follow, Stop Following, Take a Seat). Off by default; not checked in game yet.
    bool companion_orders{};
    // Flat [Actions] UsePipVision: offer action.use_pipvision so an NPC may look through PipVision when asked. Off by
    // default (each look is one extra vision model call); not checked in game yet.
    bool use_pipvision{};
    // [Dialogue] NameAddressing: a line that opens with a nearby NPC's name goes to that NPC instead of the nearest
    // one. Only replaces the nearest-NPC fallback; off by default because it changes the never-retarget rule.
    bool name_addressing{};
    // Flat [Quests] AiQuestNotices: show the server's authored AI quest notices (started, updated, completed) in the HUD.
    bool ai_quest_notices{true};
};

struct AudioConfig {
    bool operator==(const AudioConfig&) const = default;
    std::uint32_t voice_volume_percent{75};
    std::uint32_t head_voice_volume_percent{100};
    bool spatial_playback{true};
    bool duck_music{true};
    bool muffle{true};
    bool camera_listener{};
    double distance_scale{2.0};
    std::uint32_t interior_dropoff_percent{70};
    std::uint32_t exterior_dropoff_percent{70};
    bool invert_heading{};
    bool open_mic_muted{};
    std::uint32_t open_mic_sensitivity{1000};
    double open_mic_end_delay_seconds{1.0};
    // Windows endpoint ID of the recording device; empty uses the Windows default.
    std::string microphone_device;
    // Speech over an NPC line must last this long before it interrupts; 0 interrupts at once.
    std::uint32_t barge_in_confirm_ms{};
    // NPC voice volume while speech over it is being confirmed; 100 leaves it unchanged.
    std::uint32_t barge_in_duck_percent{100};
    // Momentary control: measure the room and voice once and save a sensitivity.
    bool calibrate_requested{};
    // Flat: seconds an NPC's vanilla voice stays silent after its SYNTH line; 0 gives it back at once.
    std::uint32_t vanilla_voice_restore_seconds{};
    // Flat: also silence the vanilla voice of the NPC a SYNTH line is addressed to.
    bool mute_listener_voice{};
    bool authored_dubs{};
    // Flat: keep speaker and listener heads on each other for the whole exchange.
    bool head_tracking{};
    std::uint32_t head_tracking_release_seconds{10};
    // Flat [Speech] Gestures: offer speech.gesture.v1 so a reply's first line may carry a gesture idle. VR never does.
    bool speech_gestures{};
    bool gesture_expressions{};  // Optional lower-face accents for reviewed gesture cues only.
    bool drunk_stumbles{};
    std::uint32_t pre_clip_ms{100};
    std::uint32_t post_clip_ms{100};
    // Age in seconds after which a mouth busy mark skips the marked NPC's lines instead of holding playback; 0 skips at once.
    std::uint32_t mouth_busy_wait_seconds{20};
    std::uint32_t lip_animation_resolution{500};
    double lip_animation_intensity{1.0};
    // Flat: seconds a server-resolved facial expression stays after an NPC line ends before releasing (0 = immediate).
    std::uint32_t expression_hold_seconds{5};
};

struct ToolsConfig {
    bool operator==(const ToolsConfig&) const = default;
    bool initialize_requested{};
};

// Fallout 4 VR controller pulses for talk, mute, prompt and handover cues. The flat client ignores it.
struct VrHapticsConfig {
    bool operator==(const VrHapticsConfig&) const = default;
    enum class Hand : unsigned char { dominant, left, right, both };
    bool enabled{true};
    std::uint32_t strength{50};
    Hand hand{Hand::dominant};
    bool left_handed{};  // Also picks the wrist display's non-dominant hand.
};

// Fallout 4 VR controller status panel. Glance shows it only while you look at a turned wrist.
struct VrWristConfig {
    bool operator==(const VrWristConfig&) const = default;
    enum class Mode : unsigned char { off, glance, always };
    enum class Hand : unsigned char { non_dominant, left, right };
    Mode mode{Mode::off};
    Hand hand{Hand::non_dominant};
};

// Fallout 4 VR HUD subtitles: speaker name and a left, right or behind marker from the headset.
struct VrSubtitlesConfig {
    bool operator==(const VrSubtitlesConfig&) const = default;
    bool directional{};
    bool names{true};
    bool arrows{true};
    std::uint32_t max_characters{};  // 0 keeps the whole line.
};

// Fallout 4 VR only. Experimental gestures ship off; FRIK is read only when it is installed.
struct VrGesturesConfig {
    bool operator==(const VrGesturesConfig&) const = default;
    bool head_nod_shake{false};
    bool wave{false};
};

struct VrFrikConfig {
    bool operator==(const VrFrikConfig&) const = default;
    bool enabled{true};
};

// Fallout 4 VR context from native addresses that are verified but never run in a headset: off until opted in.
struct VrContextConfig {
    bool operator==(const VrContextConfig&) const = default;
    bool reading_text{};      // Book, magazine, terminal and holotape text read from verified VR forms/menus.
    bool save_rollback{};     // The Keep or Delete question in the game's message box after loading an older save.
    bool combat_awareness{};  // Combat contacts, enemy awareness and Attack from mapped native IDs.
    bool detail_events{};     // Lock, terminal hack, crafting, settlement building, perks, illness, addiction and pickups.
    bool perception_scan{};   // NPC perception scan (actor.perception RPC) from verified VR IDs.
    bool location_catalog{};  // Location catalog export plus location_discovered / location_cleared diffing.
    bool drunk_stumble{};     // Standing drunk stumble idle (npc.drunk_stumble.v1) from verified VR IDs.
    bool quest_reactions{};   // VR quest_updated reactions backed by vr_journal.v2 stage transitions.
    bool hypnosis{};          // VR NPC hypnosis (npc.hypnosis.v1) through VrApproval confirmation.
};

// Flat passive overlays. Invalid display preferences fall back independently.
struct HudCorners {
    bool operator==(const HudCorners&) const = default;
    unsigned context{1};
    unsigned status{1};
    bool recent{};  // [Menu] RecentContext: the passive Prisma Recent Context viewer while playing.
};

struct Config {
    bool operator==(const Config&) const = default;
    ServerConfig server{};
    RuntimeConfig runtime{};
    LimitsConfig limits{};
    InputConfig input{};
    HotkeysConfig hotkeys{};
    VrInputConfig vr_input{};
    ActivationConfig activation{};
    BehaviorConfig behavior{};
    AudioConfig audio{};
    ToolsConfig tools{};
    std::uint32_t menu_scale{100};
    // Theme Colour preset: 0 Pip-Boy Green, 1 Amber, 2 Blue, 3 White, 4 match the game HUD colour.
    std::uint32_t theme_colour{0};
    bool show_info_hud{false};
    HudCorners hud_corners{};
    VrHapticsConfig vr_haptics{};
    VrWristConfig vr_wrist{};
    VrSubtitlesConfig vr_subtitles{};
    VrGesturesConfig vr_gestures{};
    VrFrikConfig vr_frik{};
    VrContextConfig vr_context{};
    ExtendedMcmConfig extended{};
};

struct FileRevision {
    bool exists{};
    std::filesystem::file_time_type written{};
    std::uintmax_t size{};

    auto operator<=>(const FileRevision&) const = default;
};

class ConfigError : public std::runtime_error {
  public:
    using std::runtime_error::runtime_error;
};

namespace detail {

inline std::string trim(std::string_view value) {
    const auto space = [](unsigned char character) { return std::isspace(character) != 0; };
    while (!value.empty() && space(static_cast<unsigned char>(value.front()))) {
        value.remove_prefix(1);
    }
    while (!value.empty() && space(static_cast<unsigned char>(value.back()))) {
        value.remove_suffix(1);
    }
    return std::string{value};
}

inline std::string lower(std::string_view value) {
    std::string result{value};
    std::ranges::transform(result, result.begin(), [](unsigned char character) {
        return static_cast<char>(std::tolower(character));
    });
    return result;
}

inline bool parse_bool(std::string_view value, std::string_view key) {
    const auto normalized = lower(trim(value));
    if (normalized == "true") {
        return true;
    }
    if (normalized == "false") {
        return false;
    }
    throw ConfigError{"invalid boolean for " + std::string{key}};
}

inline std::uint32_t parse_range(std::string_view value,
                                 std::uint32_t minimum,
                                 std::uint32_t maximum,
                                 std::string_view key) {
    const auto text = trim(value);
    std::uint32_t result{};
    const auto [end, error] = std::from_chars(text.data(), text.data() + text.size(), result);
    if (error != std::errc{} || end != text.data() + text.size() || result < minimum ||
        result > maximum) {
        throw ConfigError{"value out of range for " + std::string{key}};
    }
    return result;
}

// "None", or [Grip+]{Left|Right}{A|B|Grip|Trigger|Stick}, case-insensitive: hand << 8 | button (1-5).
inline std::uint32_t parse_vr_button(std::string_view value, std::string_view key) {
    auto text = lower(trim(value));
    if (text.empty() || text == "none" || text == "0") return 0;
    std::uint32_t chord{};
    if (text.starts_with("grip+")) {
        chord = VrInputConfig::chord_bit;
        text.erase(0, 5);
    }
    std::uint32_t hand{};
    if (text.starts_with("left")) {
        hand = 1;
        text.erase(0, 4);
    } else if (text.starts_with("right")) {
        hand = 2;
        text.erase(0, 5);
    }
    constexpr std::array<std::string_view, 5> buttons{"a", "b", "grip", "trigger", "stick"};
    const auto found = std::ranges::find(buttons, text);
    if (!hand || found == buttons.end() || (chord && *found == "grip")) {
        throw ConfigError{"invalid VR button for " + std::string{key}};
    }
    return chord | hand << 8 | static_cast<std::uint32_t>(found - buttons.begin() + 1);
}

inline double parse_decimal(std::string_view value,
                            double minimum,
                            double maximum,
                            std::string_view key) {
    const auto text = trim(value);
    std::size_t consumed{};
    double result{};
    try {
        result = std::stod(text, &consumed);
    } catch (...) {
        throw ConfigError{"invalid decimal for " + std::string{key}};
    }
    if (consumed != text.size() || !std::isfinite(result) || result < minimum || result > maximum) {
        throw ConfigError{"value out of range for " + std::string{key}};
    }
    return result;
}

inline LogLevel parse_log_level(std::string_view value) {
    const auto normalized = lower(trim(value));
    if (normalized == "trace") return LogLevel::trace;
    if (normalized == "debug") return LogLevel::debug;
    if (normalized == "info") return LogLevel::info;
    if (normalized == "warning" || normalized == "warn") return LogLevel::warning;
    if (normalized == "error") return LogLevel::error;
    throw ConfigError{"invalid enum value for Runtime.LogLevel"};
}

struct UrlParts {
    std::string scheme;
    std::string host;
    std::string path;
};

inline UrlParts parse_url(std::string_view input) {
    const auto scheme_end = input.find("://");
    if (scheme_end == std::string_view::npos) {
        throw ConfigError{"Server.BaseUrl must be an absolute HTTP URL"};
    }
    UrlParts result{lower(input.substr(0, scheme_end)), {}, {}};
    if (result.scheme != "http" && result.scheme != "https") {
        throw ConfigError{"Server.BaseUrl must use HTTP or HTTPS"};
    }
    auto remainder = input.substr(scheme_end + 3);
    const auto authority_end = remainder.find_first_of("/?#");
    const auto authority = remainder.substr(0, authority_end);
    if (authority.empty() || authority.find('@') != std::string_view::npos) {
        throw ConfigError{"Server.BaseUrl must not contain credentials"};
    }
    if (remainder.find_first_of("?#") != std::string_view::npos) {
        throw ConfigError{"Server.BaseUrl must not contain a query or fragment"};
    }
    auto validate_port = [](std::string_view port) {
        unsigned value{};
        const auto [end, error] = std::from_chars(port.data(), port.data() + port.size(), value);
        if (port.empty() || error != std::errc{} || end != port.data() + port.size() ||
            value == 0 || value > 65535) {
            throw ConfigError{"invalid Server.BaseUrl port"};
        }
    };
    auto host_port = authority;
    if (host_port.front() == '[') {
        const auto closing = host_port.find(']');
        if (closing == std::string_view::npos) throw ConfigError{"invalid Server.BaseUrl host"};
        result.host = lower(host_port.substr(1, closing - 1));
        const auto suffix = host_port.substr(closing + 1);
        if (!suffix.empty()) {
            if (suffix.front() != ':') throw ConfigError{"invalid Server.BaseUrl port"};
            validate_port(suffix.substr(1));
        }
    } else {
        const auto colon = host_port.rfind(':');
        const auto host_text = colon == std::string_view::npos ? host_port : host_port.substr(0, colon);
        if (host_text.find(':') != std::string_view::npos) {
            throw ConfigError{"IPv6 Server.BaseUrl hosts must use brackets"};
        }
        result.host = lower(host_text);
        if (colon != std::string_view::npos) validate_port(host_port.substr(colon + 1));
    }
    if (result.host.empty()) throw ConfigError{"invalid Server.BaseUrl host"};
    result.path = authority_end == std::string_view::npos ? "/" : std::string{remainder.substr(authority_end)};
    return result;
}

inline bool parse_ipv4_octets(std::string_view host, std::array<unsigned, 4>& octets) noexcept {
    unsigned parts = 0;
    while (!host.empty() && parts < 4) {
        const auto dot = host.find('.');
        const auto part = host.substr(0, dot);
        unsigned value{};
        const auto [end, error] = std::from_chars(part.data(), part.data() + part.size(), value);
        if (part.empty() || error != std::errc{} || end != part.data() + part.size() || value > 255) return false;
        octets[parts++] = value;
        if (dot == std::string_view::npos) return parts == 4;
        host.remove_prefix(dot + 1);
    }
    return false;
}

inline bool is_loopback_host(std::string_view host) {
    if (host == "localhost" || host == "::1") return true;
    std::array<unsigned, 4> octets{};
    return parse_ipv4_octets(host, octets) && octets[0] == 127;
}

// True for loopback, RFC1918/link-local/CGNAT private IPv4, ULA/link-local IPv6,
// single-label LAN hostnames (e.g. "server-host"), and local LAN DNS suffixes.
// Public internet domains (e.g. "example.com") still require HTTPS.
inline bool is_lan_host(std::string_view host) {
    if (is_loopback_host(host)) return true;
    if (host.empty()) return false;
    std::array<unsigned, 4> octets{};
    if (parse_ipv4_octets(host, octets)) {
        if (octets[0] == 10) return true;                                       // 10.0.0.0/8
        if (octets[0] == 172 && octets[1] >= 16 && octets[1] <= 31) return true; // 172.16.0.0/12
        if (octets[0] == 192 && octets[1] == 168) return true;                  // 192.168.0.0/16
        if (octets[0] == 169 && octets[1] == 254) return true;                  // 169.254.0.0/16
        if (octets[0] == 100 && octets[1] >= 64 && octets[1] <= 127) return true; // 100.64.0.0/10 (CGNAT/Tailscale)
        return false;
    }
    if (host.find(':') != std::string_view::npos) {
        // IPv6 Unique Local Address (fc00::/7) or link-local (fe80::/10)
        return host.starts_with("fc") || host.starts_with("fd") || host.starts_with("fe80:");
    }
    if (host.find('.') == std::string_view::npos) return true; // Single-label LAN hostname (e.g. "server-host")
    return host.ends_with(".local") || host.ends_with(".lan") ||
           host.ends_with(".home.arpa") || host.ends_with(".internal") || host.ends_with(".localdomain");
}

inline void validate(Config& config) {
    const auto url = parse_url(config.server.base_url);
    const bool loopback = is_loopback_host(url.host);
    const bool lan = is_lan_host(url.host);
    if (!loopback && !config.server.allow_remote) {
        throw ConfigError{"remote Server.BaseUrl requires Server.AllowRemote=true"};
    }
    if (!lan && url.scheme != "https") {
        throw ConfigError{"remote Server.BaseUrl requires HTTPS"};
    }
    if (config.server.base_url.back() != '/') config.server.base_url.push_back('/');
}

inline bool apply_vr(Config& config,
                     std::string_view section,
                     std::string_view key,
                     std::string_view value,
                     const std::string& qualified) {
    if (section == "VRHaptics" && key == "Enabled")
        config.vr_haptics.enabled = parse_bool(value, qualified);
    else if (section == "VRHaptics" && key == "Strength")
        config.vr_haptics.strength = parse_range(value, 0, 100, qualified);
    else if (section == "VRHaptics" && key == "Hand") {
        using Hand = VrHapticsConfig::Hand;
        const auto hand = lower(trim(value));
        if (hand == "dominant") config.vr_haptics.hand = Hand::dominant;
        else if (hand == "left") config.vr_haptics.hand = Hand::left;
        else if (hand == "right") config.vr_haptics.hand = Hand::right;
        else if (hand == "both") config.vr_haptics.hand = Hand::both;
        else throw ConfigError{"invalid enum value for " + qualified};
    }
    else if (section == "VRHaptics" && key == "LeftHanded")
        config.vr_haptics.left_handed = parse_bool(value, qualified);
    else if (section == "VRWrist" && key == "Mode") {
        using Mode = VrWristConfig::Mode;
        const auto mode = lower(trim(value));
        if (mode == "off") config.vr_wrist.mode = Mode::off;
        else if (mode == "glance") config.vr_wrist.mode = Mode::glance;
        else if (mode == "always") config.vr_wrist.mode = Mode::always;
        else throw ConfigError{"invalid enum value for " + qualified};
    }
    else if (section == "VRWrist" && key == "Hand") {
        using Hand = VrWristConfig::Hand;
        const auto hand = lower(trim(value));
        if (hand == "nondominant") config.vr_wrist.hand = Hand::non_dominant;
        else if (hand == "left") config.vr_wrist.hand = Hand::left;
        else if (hand == "right") config.vr_wrist.hand = Hand::right;
        else throw ConfigError{"invalid enum value for " + qualified};
    }
    else if (section == "VRSubtitles" && key == "Directional")
        config.vr_subtitles.directional = parse_bool(value, qualified);
    else if (section == "VRSubtitles" && key == "Names")
        config.vr_subtitles.names = parse_bool(value, qualified);
    else if (section == "VRSubtitles" && key == "Arrows")
        config.vr_subtitles.arrows = parse_bool(value, qualified);
    else if (section == "VRSubtitles" && key == "MaxCharacters")
        config.vr_subtitles.max_characters = parse_range(value, 0, 4096, qualified);
    else if (section == "VRGestures" && key == "HeadNodShake")
        config.vr_gestures.head_nod_shake = parse_bool(value, qualified);
    else if (section == "VRGestures" && key == "Wave")
        config.vr_gestures.wave = parse_bool(value, qualified);
    else if (section == "VRFrik" && key == "Enabled")
        config.vr_frik.enabled = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "CombatAwareness")
        config.vr_context.combat_awareness = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "DetailEvents")
        config.vr_context.detail_events = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "DrunkStumble")
        config.vr_context.drunk_stumble = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "Hypnosis")
        config.vr_context.hypnosis = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "LocationCatalog")
        config.vr_context.location_catalog = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "PerceptionScan")
        config.vr_context.perception_scan = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "QuestReactions")
        config.vr_context.quest_reactions = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "ReadingText")
        config.vr_context.reading_text = parse_bool(value, qualified);
    else if (section == "VRContext" && key == "SaveRollback")
        config.vr_context.save_rollback = parse_bool(value, qualified);
    else
        return false;
    return true;
}

inline void apply(Config& config,
                  std::string_view section,
                  std::string_view key,
                  std::string_view value) {
    const auto qualified = std::string{section} + "." + std::string{key};
    if (apply_vr(config, section, key, value, qualified)) return;
    if (section == "Server" && key == "BaseUrl") config.server.base_url = trim(value);
    else if (section == "Server" && key == "ConnectTimeoutMs")
        config.server.connect_timeout_ms = parse_range(value, 1, 60'000, qualified);
    else if (section == "Server" && key == "RequestTimeoutMs")
        config.server.request_timeout_ms = parse_range(value, 1, 300'000, qualified);
    else if (section == "Server" && key == "AllowRemote")
        config.server.allow_remote = parse_bool(value, qualified);
    else if (section == "Server" && key == "ConnectionNotice")
        config.server.connection_notice = parse_bool(value, qualified);
    else if (section == "Server" && key == "WakeChannel")
        config.server.wake_channel = parse_bool(value, qualified);
    else if (section == "Server" && key == "GameRpc")
        config.server.game_rpc = parse_bool(value, qualified);
    else if (section == "Server" && key == "MessageQueue")
        config.server.message_queue = parse_bool(value, qualified);
    else if (section == "Runtime" && key == "Enabled")
        config.runtime.enabled = parse_bool(value, qualified);
    else if (section == "Runtime" && key == "LogLevel")
        config.runtime.log_level = parse_log_level(value);
    else if (section == "Runtime" && key == "DiagnosticsIncludePayloads")
        config.runtime.diagnostics_include_payloads = parse_bool(value, qualified);
    else if (section == "Limits" && key == "MaxResponseBytes")
        config.limits.max_response_bytes = parse_range(value, 1, 16'777'216, qualified);
    else if (section == "Limits" && key == "MaxPendingRequests")
        config.limits.max_pending_requests = parse_range(value, 1, 256, qualified);
    else if (section == "Input" && key == "PushToTalkEnabled")
        config.input.push_to_talk_enabled = parse_bool(value, qualified);
    else if (section == "Input" && key == "OpenMicrophone")
        config.input.open_microphone = parse_bool(value, qualified);
    else if (section == "Input" && key == "VRDashboardButton")
        config.input.vr_dashboard_button = parse_range(value, 0, 4, qualified);
    else if (section == "Hotkeys" && key == "TalkToNPC")
        config.hotkeys.talk_to_npc = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "ToggleVoice")
        config.hotkeys.toggle_voice = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "SYNTHControl")
        config.hotkeys.synth_control = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "ManualActivate")
        config.hotkeys.manual_activate = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "StopTalking")
        config.hotkeys.hard_halt = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "PipVision")
        config.hotkeys.pip_vision = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "OpenMicMute")
        config.hotkeys.open_mic_mute = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "WriteDiary")
        config.hotkeys.write_diary = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "CancelConversation")
        config.hotkeys.cancel_conversation = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "ContinueSpeaking")
        config.hotkeys.continue_speaking = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "ChatStatus")
        config.hotkeys.chat_status = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "ItemNpc")
        config.hotkeys.item_npc = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "RecentContext")
        config.hotkeys.recent_context = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "Interact")
        config.hotkeys.interact = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "ConfigureNpc")
        config.hotkeys.configure_npc = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "ReleaseOrders")
        config.hotkeys.release_orders = parse_range(value, 0, 255, qualified);
    else if (section == "Hotkeys" && key == "Utilities")
        config.hotkeys.utilities = parse_range(value, 0, 255, qualified);
    else if (section == "VRInput" && key == "PushToTalk")
        config.vr_input.push_to_talk = parse_vr_button(value, qualified);
    else if (section == "VRInput" && key == "Cancel")
        config.vr_input.cancel = parse_vr_button(value, qualified);
    else if (section == "VRInput" && key == "Halt")
        config.vr_input.halt = parse_vr_button(value, qualified);
    else if (section == "VRInput" && key == "ContinueSpeaking")
        config.vr_input.continue_speaking = parse_vr_button(value, qualified);
    else if (section == "VRInput" && key == "Confirm")
        config.vr_input.confirm = parse_vr_button(value, qualified);
    else if (section == "VRInput" && key == "Decline")
        config.vr_input.decline = parse_vr_button(value, qualified);
    else if (section == "VRInput" && key == "VoiceTarget") {
        const auto target = lower(trim(value));
        if (target == "automatic") config.vr_input.voice_target = VrVoiceTarget::automatic;
        else if (target == "headset") config.vr_input.voice_target = VrVoiceTarget::headset;
        else if (target == "right") config.vr_input.voice_target = VrVoiceTarget::right;
        else if (target == "left") config.vr_input.voice_target = VrVoiceTarget::left;
        else throw ConfigError{"invalid value for " + qualified};
    }
    else if (section == "VRInput" && key == "ShowTarget")
        config.vr_input.show_target = parse_bool(value, qualified);
    else if (section == "VRInput" && key == "PauseOpenMicWhenHeadsetOff")
        config.vr_input.pause_open_mic_when_headset_off = parse_bool(value, qualified);
    else if (section == "AutoActivate" && key == "Enabled")
        config.activation.enabled = parse_bool(value, qualified);
    else if (section == "AutoActivate" && key == "AutoAddHostile")
        config.activation.include_hostile = parse_bool(value, qualified);
    else if (section == "AutoActivate" && key == "AutoAddCreatures")
        config.activation.include_creatures = parse_bool(value, qualified);
    else if (section == "AutoActivate" && key == "ChildrenMode")
        config.activation.children_mode = static_cast<ChildActivationMode>(parse_range(value, 0, 2, qualified));
    else if (section == "Distance" && key == "ActivatingNpcInterior")
        config.activation.interior_distance = parse_range(value, 200, 4000, qualified);
    else if (section == "Distance" && key == "ActivatingNpcExterior")
        config.activation.exterior_distance = parse_range(value, 200, 6000, qualified);
    else if (section == "SpatialAudio" && key == "InteriorHearingDistance")
        config.activation.interior_hearing_distance = parse_range(value, 100, 4000, qualified);
    else if (section == "SpatialAudio" && key == "ExteriorHearingDistance")
        config.activation.exterior_hearing_distance = parse_range(value, 100, 6000, qualified);
    else if (section == "SpatialAudio" && key == "AutoHearingDistance")
        config.activation.automatic_hearing_distance = parse_range(value, 100, 4000, qualified);
    else if (section == "SpatialAudio" && key == "WallsBlockHearing")
        config.activation.walls_block_hearing = parse_bool(value, qualified);
    else if (section == "Behavior" && key == "AIResponseTimeout")
        config.behavior.ai_response_timeout_seconds = parse_range(value, 5, 180, qualified);
    else if (section == "Behavior" && key == "PauseDialogueOnMenu")
        config.behavior.pause_dialogue_in_menus = parse_bool(value, qualified);
    else if (section == "Behavior" && key == "ShowAISubtitles")
        config.behavior.show_subtitles = parse_bool(value, qualified);
    else if (section == "Behavior" && key == "SceneSafety")
        config.behavior.scene_safety = parse_bool(value, qualified);
    else if (section == "Behavior" && key == "EnableCombatDialogue")
        config.behavior.enable_combat_dialogue = parse_bool(value, qualified);
    else if (section == "Behavior" && key == "CancelDialogueOnCombat")
        config.behavior.cancel_dialogue_on_combat = parse_bool(value, qualified);
    else if (section == "RpgEvents" && key == "CombatBarksEnabled")
        config.behavior.combat_barks_enabled = parse_bool(value, qualified);
    else if (section == "RpgEvents" && key == "CombatBarkPeriodSeconds")
        config.behavior.combat_bark_period_seconds = parse_range(value, 5, 120, qualified);
    else if (section == "RpgEvents" && key == "CompanionCombatComments")
        config.behavior.companion_combat_comments = parse_bool(value, qualified);
    else if (section == "RpgEvents" && key == "CrimeEvents")
        config.behavior.crime_events = parse_bool(value, qualified);
    else if (section == "RpgEvents" && key == "DetailEvents")
        config.behavior.detail_events = parse_bool(value, qualified);
    else if (section == "RpgEvents" && key == "PickupMinValue")
        config.behavior.pickup_min_value = parse_range(value, 0, 100000, qualified);
    else if (section == "Actions" && key == "CompanionOrders")
        config.behavior.companion_orders = parse_bool(value, qualified);
    else if (section == "Actions" && key == "UsePipVision")
        config.behavior.use_pipvision = parse_bool(value, qualified);
    else if (section == "Dialogue" && key == "NameAddressing")
        config.behavior.name_addressing = parse_bool(value, qualified);
    else if (section == "Quests" && key == "AiQuestNotices")
        config.behavior.ai_quest_notices = parse_bool(value, qualified);
    else if (section == "PipVision" && key == "HideHUD")
        config.behavior.pip_vision_hide_hud = parse_bool(value, qualified);
    else if (section == "PipVision" && key == "AutoPortraits")
        config.behavior.auto_portraits = parse_bool(value, qualified);
    else if (section == "PipVision" && key == "BackgroundPlaces")
        config.behavior.background_places = parse_bool(value, qualified);
    else if (section == "PipVision" && key == "BackgroundNpcs")
        config.behavior.background_npcs = parse_bool(value, qualified);
    else if (section == "PipVision" && key == "NpcViews")
        config.behavior.npc_views = parse_bool(value, qualified);
    else if (section == "PipVision" && key == "PortraitFOV") {
        config.behavior.pip_vision_portrait_fov = parse_range(value, 0, 90, qualified);
        if (config.behavior.pip_vision_portrait_fov != 0 && config.behavior.pip_vision_portrait_fov < 20)
            throw ConfigError{"value out of range for " + std::string{qualified}};
    }
    else if (section == "DynamicProfile" && key == "TimerMinutes")
        config.behavior.dynamic_profile_minutes = parse_range(value, 5, 240, qualified);
    else if (section == "DynamicProfile" && key == "IncludeNarrator")
        config.behavior.dynamic_profile_include_narrator = parse_bool(value, qualified);
    else if (section == "BoredEvents" && key == "TimerSeconds")
        config.behavior.bored_event_seconds = parse_range(value, 5, 600, qualified);
    else if (section == "Rechat" && key == "EndConversationCooldown")
        config.behavior.end_conversation_cooldown_seconds = parse_range(value, 0, 300, qualified);
    else if (section == "Audio" && key == "AuthoredDubs")
        config.audio.authored_dubs = parse_bool(value, qualified);
    else if (section == "Audio" && key == "VoiceVolume")
        config.audio.voice_volume_percent = parse_range(value, 0, 100, qualified);
    else if (section == "Audio" && key == "HeadVoiceVolume")
        config.audio.head_voice_volume_percent = parse_range(value, 0, 200, qualified);
    else if (section == "Audio" && key == "DuckMusic")
        config.audio.duck_music = parse_bool(value, qualified);
    else if (section == "Audio" && key == "Muffle")
        config.audio.muffle = parse_bool(value, qualified);
    else if (section == "Audio" && key == "Enable3DPlayback")
        config.audio.spatial_playback = parse_bool(value, qualified);
    else if (section == "Audio" && key == "CameraBasedAudio")
        config.audio.camera_listener = parse_bool(value, qualified);
    else if (section == "Audio" && key == "DistanceScale")
        config.audio.distance_scale = parse_decimal(value, 0.1, 20.0, qualified);
    else if (section == "Audio" && key == "PlaybackDropoffInteriorPercent")
        config.audio.interior_dropoff_percent = parse_range(value, 25, 200, qualified);
    else if (section == "Audio" && key == "PlaybackDropoffExteriorPercent")
        config.audio.exterior_dropoff_percent = parse_range(value, 25, 200, qualified);
    else if (section == "Audio" && key == "InvertHeading")
        config.audio.invert_heading = parse_bool(value, qualified);
    else if (section == "Audio" && key == "PreClipMs")
        config.audio.pre_clip_ms = parse_range(value, 0, 1000, qualified);
    else if (section == "Audio" && key == "PostClipMs")
        config.audio.post_clip_ms = parse_range(value, 0, 1000, qualified);
    else if (section == "Audio" && key == "MouthBusyWaitSeconds")
        config.audio.mouth_busy_wait_seconds = parse_range(value, 0, 120, qualified);
    else if (section == "Audio" && key == "AnimationResolution")
        config.audio.lip_animation_resolution = parse_range(value, 50, 1500, qualified);
    else if (section == "Audio" && key == "AnimationIntensity")
        config.audio.lip_animation_intensity = parse_decimal(value, 0.0, 3.0, qualified);
    else if (section == "Audio" && key == "ExpressionHoldSeconds")
        config.audio.expression_hold_seconds = parse_range(value, 0, 60, qualified);
    else if (section == "OpenMic" && key == "Enabled")
        config.input.open_microphone = parse_bool(value, qualified);
    else if (section == "OpenMic" && key == "Muted")
        config.audio.open_mic_muted = parse_bool(value, qualified);
    else if (section == "OpenMic" && key == "Sensitivity")
        config.audio.open_mic_sensitivity = parse_range(value, 100, 10000, qualified);
    else if (section == "OpenMic" && key == "EndDelaySeconds")
        config.audio.open_mic_end_delay_seconds = parse_decimal(value, 0.1, 5.0, qualified);
    else if (section == "OpenMic" && key == "MicrophoneDevice") {
        auto device = trim(value);
        if (device.size() > 256 || std::ranges::any_of(device, [](unsigned char ch) {
                return ch < 0x20 || ch > 0x7E || ch == '"' || ch == ';'; }))
            throw ConfigError{"invalid " + qualified};
        config.audio.microphone_device = std::move(device);
    }
    else if (section == "OpenMic" && key == "BargeInConfirmMs")
        config.audio.barge_in_confirm_ms = parse_range(value, 0, 1000, qualified);
    else if (section == "OpenMic" && key == "BargeInDuckPercent")
        config.audio.barge_in_duck_percent = parse_range(value, 0, 100, qualified);
    else if (section == "OpenMic" && key == "Calibrate")
        config.audio.calibrate_requested = parse_bool(value, qualified);
    else if (section == "Audio" && key == "VanillaVoiceRestoreSeconds")
        config.audio.vanilla_voice_restore_seconds = parse_range(value, 0, 30, qualified);
    else if (section == "Audio" && key == "MuteListenerVoice")
        config.audio.mute_listener_voice = parse_bool(value, qualified);
    else if (section == "Audio" && key == "HeadTracking")
        config.audio.head_tracking = parse_bool(value, qualified);
    else if (section == "Audio" && key == "HeadTrackingReleaseSeconds")
        config.audio.head_tracking_release_seconds = parse_range(value, 0, 60, qualified);
    else if (section == "Speech" && key == "Gestures")
        config.audio.speech_gestures = parse_bool(value, qualified);
    else if (section == "Speech" && key == "GestureExpressions")
        config.audio.gesture_expressions = parse_bool(value, qualified);
    else if (section == "Speech" && key == "Stumbles")
        config.audio.drunk_stumbles = parse_bool(value, qualified);
    else if (section == "Menu" && (key == "ContextCorner" || key == "InfoHudCorner")) {
        auto& corner = key == "ContextCorner" ? config.hud_corners.context : config.hud_corners.status;
        corner = value.size() == 1 && value.front() >= '0' && value.front() <= '3'
                     ? static_cast<unsigned>(value.front() - '0') : 1u;
    }
    else if (section == "Menu" && key == "RecentContext")
        config.hud_corners.recent = lower(trim(value)) == "true";  // a display preference never fails loading
    else if (section == "Menu" && key == "ShowInfoHud")
        config.show_info_hud = lower(trim(value)) == "true";  // a display preference never fails loading
    else if (section == "Menu" && key == "UiScale") {
        // A malformed display preference must not prevent startup or disable native chat.
        std::uint32_t percent{};
        const auto [end, error] = std::from_chars(value.data(), value.data() + value.size(), percent);
        config.menu_scale = error == std::errc{} && end == value.data() + value.size() &&
            percent >= 100 && percent <= 200 && percent % 10 == 0 ? percent : 100;
    }
    else if (section == "Menu" && key == "ThemeColour") {
        // A malformed display preference falls back to Pip-Boy Green.
        config.theme_colour = value.size() == 1 && value.front() >= '0' && value.front() <= '4'
                                  ? static_cast<std::uint32_t>(value.front() - '0') : 0u;
    }
    else if (section == "Tools" && key == "InitializeSYNTH")
        config.tools.initialize_requested = parse_bool(value, qualified);
    else
        throw ConfigError{"unknown configuration key: " + qualified};
}

inline void merge_text(Config& config, std::string_view text, std::string_view source) {
    std::string section;
    std::unordered_set<std::string> seen;
    std::size_t line_number = 0;
    while (!text.empty()) {
        ++line_number;
        const auto newline = text.find('\n');
        auto line = text.substr(0, newline);
        if (!line.empty() && line.back() == '\r') line.remove_suffix(1);
        if (newline == std::string_view::npos) text = {};
        else text.remove_prefix(newline + 1);
        const auto cleaned = trim(line);
        if (cleaned.empty() || cleaned.front() == ';' || cleaned.front() == '#') continue;
        if (cleaned.front() == '[' && cleaned.back() == ']') {
            section = trim(std::string_view{cleaned}.substr(1, cleaned.size() - 2));
            if (section != "Server" && section != "Runtime" && section != "Limits" &&
                section != "Input" && section != "Hotkeys" && section != "VRInput" && section != "AutoActivate" &&
                section != "Distance" && section != "SpatialAudio" && section != "Behavior" &&
                section != "PipVision" && section != "Quests" &&
                section != "RpgEvents" && section != "DynamicProfile" && section != "BoredEvents" &&
                section != "Rechat" && section != "Menu" &&
                section != "VRGestures" && section != "VRFrik" && section != "VRContext" &&
                section != "Audio" && section != "Speech" && section != "OpenMic" && section != "Tools" &&
                section != "VRHaptics" && section != "VRWrist" && section != "VRSubtitles" &&
                section != "Actions" && section != "Dialogue") {
                throw ConfigError{"unknown configuration section at " + std::string{source} + ":" +
                                  std::to_string(line_number)};
            }
            continue;
        }
        const auto equals = cleaned.find('=');
        if (equals == std::string::npos || section.empty()) {
            throw ConfigError{"malformed configuration at " + std::string{source} + ":" +
                              std::to_string(line_number)};
        }
        const auto key = trim(std::string_view{cleaned}.substr(0, equals));
        const auto value = trim(std::string_view{cleaned}.substr(equals + 1));
        const auto qualified = section + "." + key;
        if (!seen.insert(qualified).second) {
            throw ConfigError{"duplicate configuration key: " + qualified};
        }
        apply(config, section, key, value);
    }
}

inline std::string read_file(const std::filesystem::path& path) {
    std::ifstream stream{path, std::ios::binary};
    if (!stream) throw ConfigError{"cannot read configuration file: " + path.string()};
    return {std::istreambuf_iterator<char>{stream}, std::istreambuf_iterator<char>{}};
}

}  // namespace detail

[[nodiscard]] inline std::filesystem::path normalize_safe_relative_path(std::string_view value) {
    if (value.empty()) throw ConfigError{"path must not be empty"};
    std::filesystem::path path{value};
    if (path.is_absolute() || path.has_root_name() || path.has_root_directory()) {
        throw ConfigError{"path must be relative"};
    }
    path = path.lexically_normal();
    for (const auto& component : path) {
        if (component == "..") throw ConfigError{"path traversal is not allowed"};
    }
    if (path.empty() || path == ".") throw ConfigError{"path must name a file"};
    return path;
}

// Captures enough file state to detect a settings reload without opening a partially written file.
[[nodiscard]] inline FileRevision inspect_file_revision(const std::filesystem::path& path) {
    std::error_code error;
    const auto status = std::filesystem::status(path, error);
    if (error || !std::filesystem::is_regular_file(status)) return {};
    const auto written = std::filesystem::last_write_time(path, error);
    if (error) return {};
    const auto size = std::filesystem::file_size(path, error);
    if (error) return {};
    return FileRevision{true, written, size};
}

[[nodiscard]] inline Config parse(std::string_view shipped_defaults,
                                  std::optional<std::string_view> custom_override = std::nullopt) {
    Config result;
    detail::merge_text(result, shipped_defaults, "shipped defaults");
    if (custom_override) detail::merge_text(result, *custom_override, "custom override");
    detail::validate(result);
    return result;
}

// The shipped defaults plus one user override are the whole persisted settings
// chain. The in-game pages, hand edits, and external tools may edit that
// override, so no other file can hold SYNTH settings state. Fallout 4 VR adds
// one more layer between them, MCM VR's saved pages (features/settings/McmSettings.h).
[[nodiscard]] inline Config load(const std::filesystem::path& shipped_defaults,
                                 const std::optional<std::filesystem::path>& custom_override =
                                     std::nullopt) {
    Config result;
    detail::merge_text(result, detail::read_file(shipped_defaults), shipped_defaults.string());
    if (custom_override && std::filesystem::exists(*custom_override)) {
        detail::merge_text(result, detail::read_file(*custom_override), custom_override->string());
    }
    detail::validate(result);
    return result;
}

// Applies a single key-value entry from Data/F4SE/Plugins/SYNTH_mcm.ini into live Config.
// Unknown or out-of-range values are ignored so an extended MCM file never blocks startup.
inline void apply_extended_setting(Config& config, std::string_view section, std::string_view key,
                                   std::string_view raw_value) noexcept {
    const auto trimmed = detail::lower(detail::trim(raw_value));
    if (trimmed.empty()) return;
    const auto as_bool = [&]() -> std::optional<bool> {
        if (trimmed == "true" || trimmed == "1") return true;
        if (trimmed == "false" || trimmed == "0") return false;
        return std::nullopt;
    };
    const auto as_u32 = [&](std::uint32_t lo, std::uint32_t hi) -> std::optional<std::uint32_t> {
        std::uint32_t out{};
        const auto [end, ec] = std::from_chars(trimmed.data(), trimmed.data() + trimmed.size(), out);
        if (ec != std::errc{} || end != trimmed.data() + trimmed.size() || out < lo || out > hi) return std::nullopt;
        return out;
    };
    const auto as_double = [&](double lo, double hi) -> std::optional<double> {
        try {
            std::size_t consumed{};
            const double out = std::stod(trimmed, &consumed);
            if (consumed != trimmed.size() || !std::isfinite(out) || out < lo || out > hi) return std::nullopt;
            return out;
        } catch (...) {
            return std::nullopt;
        }
    };
    const auto apply_mode = [&](std::uint8_t& field) {
        if (const auto v = as_u32(0, 2)) {
            field = static_cast<std::uint8_t>(*v);
            config.extended.activation_overrides_present = true;
        }
    };
    if (section == "AutoActivate") {
        if (key == "Humanoids") apply_mode(config.extended.activate_humanoids);
        else if (key == "Followers") apply_mode(config.extended.activate_followers);
        else if (key == "Ghouls") apply_mode(config.extended.activate_ghouls);
        else if (key == "Synths") apply_mode(config.extended.activate_synths);
        else if (key == "SuperMutants") apply_mode(config.extended.activate_super_mutants);
        else if (key == "Robots") apply_mode(config.extended.activate_robots);
        else if (key == "CreaturesMode") apply_mode(config.extended.activate_creatures_mode);
        else if (key == "Guards") apply_mode(config.extended.activate_guards);
        else if (key == "NamedOnly") {
            if (const auto v = as_bool()) {
                config.extended.activate_named_only = *v;
                config.extended.activation_overrides_present = true;
            }
        }
    } else if (section == "Perception" && key == "Enabled") {
        if (const auto v = as_bool()) config.extended.perception_enabled = *v;
    } else if (section == "Seat") {
        if (key == "SearchRadius") {
            if (const auto v = as_u32(100, 8100)) config.extended.seat_search_radius = *v;
        } else if (key == "MaxHeightDelta") {
            if (const auto v = as_u32(50, 1000)) config.extended.seat_max_height_delta = *v;
        } else if (key == "DurationGameHours") {
            if (const auto v = as_double(0.5, 72.0)) config.extended.seat_duration_game_hours = *v;
        } else if (key == "AllowOwned") {
            if (const auto v = as_bool()) config.extended.seat_allow_owned = *v;
        } else if (key == "GroundFallback") {
            if (const auto v = as_bool()) config.extended.seat_ground_fallback = *v;
        }
    } else if (section == "PipVision" && key == "Gestures") {
        if (const auto v = as_bool()) config.extended.pip_vision_gestures = *v;
    } else if (section == "Voice" && key == "MaxRecordingSeconds") {
        if (const auto v = as_double(1.0, 15.0)) config.extended.voice_max_recording_seconds = *v;
    } else if (section == "Hotkeys") {
        const auto bind = [&](std::uint32_t& field) {
            if (const auto v = as_u32(0, 255)) {
                if (*v != 0 || field == 0) field = *v;
            }
        };
        if (key == "RecentContext") bind(config.hotkeys.recent_context);
        else if (key == "Interact") bind(config.hotkeys.interact);
        else if (key == "ConfigureNpc") bind(config.hotkeys.configure_npc);
        else if (key == "ReleaseOrders") bind(config.hotkeys.release_orders);
        else if (key == "Utilities") bind(config.hotkeys.utilities);
    }
}

// Parses SYNTH_mcm.ini text and merges all recognized extended settings into `config`.
inline void merge_extended_text(Config& config, std::string_view text) noexcept {
    std::string section;
    while (!text.empty()) {
        const auto newline = text.find('\n');
        auto line = text.substr(0, newline);
        if (!line.empty() && line.back() == '\r') line.remove_suffix(1);
        if (newline == std::string_view::npos) text = {};
        else text.remove_prefix(newline + 1);
        const auto cleaned = detail::trim(line);
        if (cleaned.empty() || cleaned.front() == ';' || cleaned.front() == '#') continue;
        if (cleaned.front() == '[' && cleaned.back() == ']') {
            section = detail::trim(std::string_view{cleaned}.substr(1, cleaned.size() - 2));
            continue;
        }
        const auto equals = cleaned.find('=');
        if (equals == std::string::npos || section.empty()) continue;
        const auto key = detail::trim(std::string_view{cleaned}.substr(0, equals));
        const auto value = detail::trim(std::string_view{cleaned}.substr(equals + 1));
        apply_extended_setting(config, section, key, value);
    }
}

// Loads Data/F4SE/Plugins/SYNTH_mcm.ini if present and merges it into `config`.
inline void merge_extended_file(Config& config, const std::filesystem::path& path) noexcept {
    std::error_code error;
    if (!std::filesystem::is_regular_file(path, error) || error) return;
    try {
        merge_extended_text(config, detail::read_file(path));
    } catch (...) {}
}

// Applies a pre-parsed map (from ui::read_extended_settings()) into `config`.
inline void apply_extended_map(Config& config, const std::map<std::string, double>& values) noexcept {
    for (const auto& [full_key, val] : values) {
        const auto dot = full_key.find('.');
        if (dot == std::string::npos || !std::isfinite(val)) continue;
        const auto section = std::string_view{full_key}.substr(0, dot);
        const auto key = std::string_view{full_key}.substr(dot + 1);
        std::string text;
        if (std::floor(val) == val) {
            text = std::to_string(static_cast<long long>(val));
        } else {
            text = std::to_string(val);
        }
        apply_extended_setting(config, section, key, text);
    }
}

}  // namespace synth::config
