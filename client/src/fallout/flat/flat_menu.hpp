#pragma once

#include "client/menu_bridge_codec.hpp"
#include "core/config.hpp"
#include "integration/prompt_target.hpp"

#include <memory>
#include <optional>
#include <vector>

namespace synth::client { class PluginSession; }

namespace synth::adapters { class FlatFalloutRuntime; }
namespace synth::adapters::flat_menu {
using Target = integration::PromptTarget;
using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
using Capture = Snapshot (*)(std::uint32_t);
using Submit = bool (*)(Snapshot, const Target&, std::string, bool);

// Keep the original native choices independent of the optional menu's filtered rows.
struct Fallback {
    Target target;
    std::vector<Target> nearby;
};

// A page action that closed the menu for the game thread: the wheel's Activate or New portrait, or the chat's
// Continue Speaking or Stop. Taken once; target is the menu recipient.
struct MenuRequest {
    enum class Kind { activate, deactivate, portrait, continue_speaking, halt, vision_store, vision_describe, wait_here, release_wait, write_diary, update_npc, follow_player, server_home, plugins, server_narrators, server_narrator_diary, server_player, server_player_diary, server_life, server_life_history, exchange } kind{};
    Target target;
    std::shared_ptr<const void> publication{};
    std::uint64_t lifetime{}, frame{}, opening{};
    core::SnapshotClock::time_point captured{};
    std::uint64_t save{};
};

// Game thread only.
#if defined(SYNTH_PRISMA_F4)
bool available() noexcept;
bool targeted() noexcept;
bool interact_resuming() noexcept;
bool pumpInteract(client::PluginSession&, FlatFalloutRuntime&, bool);
bool open_startup(core::RuntimeGeneration);
void pump_startup(core::RuntimeGeneration, const config::ServerConfig&);
bool startup_active() noexcept;
void collect_startup_probe() noexcept;
void stop_startup_probe() noexcept;
void set_scale(std::uint32_t percent) noexcept;
bool open(const core::RuntimeSnapshot&, const Target&, const std::vector<Target>&, bool companion_orders = false, bool open_chat = false, bool open_master = false);
// Full menu with no NPC, for a hotkey press with nobody in conversation range (or untargeted chat modes).
bool open_untargeted(const core::RuntimeSnapshot&, const core::CancellationToken& session, bool open_chat = false);
// Open directly onto the Utilities panel, Interact picker, or NPC Editor (Settings -> NPCs).
bool open_utilities(const core::RuntimeSnapshot&, const core::CancellationToken& session);
bool open_interact(const core::RuntimeSnapshot&, const Target&, const std::vector<Target>&, bool companion_orders = false);
bool open_configure_npc(client::PluginSession&, const core::RuntimeSnapshot&, const Target&, const std::vector<Target>&);
// Open directly onto the Item NPC creation panel for the aimed/looked-at object.
bool open_item_npc(const core::RuntimeSnapshot&, const core::CancellationToken& session);
std::optional<Fallback> pump(client::PluginSession&, core::RuntimeGeneration, bool blocked, Capture, Submit, Capture, bool move_blocked = false);
bool active() noexcept;
bool is_focused() noexcept;
bool accepts_text_input() noexcept;
bool captures_input() noexcept;
void close() noexcept;
std::optional<MenuRequest> take_request() noexcept;
std::optional<core::CancellationToken> chat_session() noexcept;
// The chat pickers: publish the acknowledged control state; take the page's one pending change.
void publish_controls(client::MenuBridgeCodec::Controls state);
std::optional<client::MenuBridgeCodec::ControlChange> take_control() noexcept;
// The passive Recent Context viewer: shown in corner (0-3) while show is true, never focused; close destroys it.
namespace recent {
void pump(bool show, std::uint64_t generation, unsigned corner) noexcept;
void close() noexcept;
}
// The passive Info HUD card (SYNTH/status_hud.html): shown in corner (0-3) while show is true, never focused; close destroys it.
namespace info_hud {
struct State {
    bool speaking{};
    std::optional<std::string> target_name;
    std::string target_registration{"none"};
    std::optional<std::string> mode;
    std::optional<std::string> profile;
    std::optional<std::string> waiting_for;
    unsigned corner{1};
    bool stacked{};
};
void pump(bool show, std::uint64_t generation, const State& state) noexcept;
void hide() noexcept;
void close() noexcept;
}
#else
inline bool available() noexcept { return false; }
inline bool targeted() noexcept { return false; }
inline bool interact_resuming() noexcept { return false; }
inline bool pumpInteract(client::PluginSession&, FlatFalloutRuntime&, bool) { return false; }
inline void set_scale(std::uint32_t) noexcept {}
inline bool open(const core::RuntimeSnapshot&, const Target&, const std::vector<Target>&, bool = false, bool = false, bool = false) { return false; }
inline bool open_untargeted(const core::RuntimeSnapshot&, const core::CancellationToken&, bool = false) { return false; }
inline bool open_utilities(const core::RuntimeSnapshot&, const core::CancellationToken&) { return false; }
inline bool open_interact(const core::RuntimeSnapshot&, const Target&, const std::vector<Target>&, bool = false) { return false; }
inline bool open_configure_npc(client::PluginSession&, const core::RuntimeSnapshot&, const Target&, const std::vector<Target>&) { return false; }
inline bool open_item_npc(const core::RuntimeSnapshot&, const core::CancellationToken&) { return false; }
inline std::optional<Fallback> pump(client::PluginSession&, core::RuntimeGeneration, bool, Capture, Submit, Capture, bool = false) { return {}; }
inline bool active() noexcept { return false; }
inline bool is_focused() noexcept { return false; }
inline bool accepts_text_input() noexcept { return false; }
inline bool captures_input() noexcept { return false; }
inline void close() noexcept {}
inline std::optional<MenuRequest> take_request() noexcept { return {}; }
inline std::optional<core::CancellationToken> chat_session() noexcept { return {}; }
inline void publish_controls(client::MenuBridgeCodec::Controls) {}
inline std::optional<client::MenuBridgeCodec::ControlChange> take_control() noexcept { return {}; }
namespace recent {
inline void pump(bool, std::uint64_t, unsigned) noexcept {}
inline void close() noexcept {}
}
namespace info_hud {
struct State {
    bool speaking{};
    std::optional<std::string> target_name;
    std::string target_registration{"none"};
    std::optional<std::string> mode;
    std::optional<std::string> profile;
    std::optional<std::string> waiting_for;
    unsigned corner{1};
    bool stacked{};
};
inline void pump(bool, std::uint64_t, const State&) noexcept {}
inline void hide() noexcept {}
inline void close() noexcept {}
}
#endif
}
