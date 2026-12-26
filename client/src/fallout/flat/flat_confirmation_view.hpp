#pragma once

#include "core/generation.hpp"

#include <functional>
#include <string>

// Flat-only shared PrismaUI Confirmation Dialog (SYNTH/confirmation.html): presents trade purchases
// (Buy / Cancel), caps payments (Give Caps / Cancel), player-confirmed actions (Allow / Cancel),
// save rollback warnings (Decide Later / Delete History / Keep History and Cancel / Delete), and
// startup/connection warnings (OK) directly via PrismaUI without requiring F4SE Menu Framework.
// Strictly excluded from SYNTHVR.dll and non-PrismaUI builds.
namespace synth::adapters::flat_confirmation_view {

enum class Kind : unsigned char {
    trade,
    payment,
    action,
    rollback,
    rollback_delete,
    version,
    incompatible,
    connection,
    plugin_issues
};

enum class RollbackAnswer : unsigned char {
    keep,
    discard,
    dismiss,
    interrupted
};

using RollbackCallback = std::function<void(RollbackAnswer)>;
using WarningCallback = std::function<void()>;

// Warning kinds pause the game until dismissed; gameplay confirmations never pause the game.
[[nodiscard]] constexpr bool pauses_game(Kind kind) noexcept {
    return kind == Kind::version || kind == Kind::incompatible ||
           kind == Kind::connection || kind == Kind::plugin_issues;
}

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
// Game thread. Probes PrismaUI availability and marks trade/action confirmation prompts installed when available.
void init() noexcept;
// Game thread, every frame. Pumps pending trade, action/payment, rollback and warning prompts into SYNTH/confirmation.html.
void pump(core::RuntimeGeneration generation, bool blocked) noexcept;
bool available() noexcept;
bool active() noexcept;
// True when the active confirmation dialog pauses the game (warning kinds only).
bool pauses_game() noexcept;
// Opens a save rollback confirmation (Kind::rollback or Kind::rollback_delete) in PrismaUI.
// Returns false when PrismaUI is unavailable, blocked, or already showing another dialog.
bool open_rollback(Kind kind, std::string title, std::string message,
                   core::RuntimeGeneration generation, RollbackCallback on_answer) noexcept;
// Opens a dismiss-only warning dialog (version, incompatible, connection, plugin_issues) in PrismaUI.
// on_failed runs if the view fails before becoming visible so the caller can fall back to a native box.
bool open_warning(Kind kind, std::string message,
                  core::RuntimeGeneration generation, WarningCallback on_closed = {},
                  WarningCallback on_failed = {}) noexcept;
// True while the active confirmation is a save rollback dialog.
bool rollback_active() noexcept;
// Withdraws an active rollback dialog silently (used on combat/death without spending an opening retry).
void close_rollback() noexcept;
// Retires any open confirmation dialog (cancelling its prompt) and destroys the view.
void close() noexcept;
#else
inline void init() noexcept {}
inline void pump(core::RuntimeGeneration, bool) noexcept {}
inline bool available() noexcept { return false; }
inline bool active() noexcept { return false; }
inline bool pauses_game() noexcept { return false; }
inline bool open_rollback(Kind, std::string, std::string, core::RuntimeGeneration, RollbackCallback) noexcept { return false; }
inline bool open_warning(Kind, std::string, core::RuntimeGeneration, WarningCallback = {}, WarningCallback = {}) noexcept { return false; }
inline bool rollback_active() noexcept { return false; }
inline void close_rollback() noexcept {}
inline void close() noexcept {}
#endif

}  // namespace synth::adapters::flat_confirmation_view
