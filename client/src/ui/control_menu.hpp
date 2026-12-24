#pragma once

// SYNTH's in-game Control menu.
//
// This is the second - and last - F4SE Menu Framework window SYNTH owns. It
// replaces the old "open the local SYNTH server management UI" meaning of the
// SYNTH Control hotkey with a keyboard-navigable in-game menu: chat mode, LLM
// model slot, dynamic profile refreshes, and the "wait here" / "release wait"
// pair for the NPC the player is talking to.
//
// Threading. Exactly the arrangement `Chatbox` already uses, for the same
// reasons. The framework renders on the present thread, so nothing below
// touches an `RE::*` object, a live session, the network, or the filesystem.
// The game thread asks for the window and consumes selections; the render
// thread owns the menu cursor and never reads game state back.
//
// Deferred creation. The window is created from the framework's first
// `kBeforeRender`, not from F4SE kPostLoad: `AddWindow` mutates the framework's
// window registry and this build can stall if that happens while the renderer
// is still starting. `menu_framework_ui.hpp` owns the single lifecycle listener
// and calls `control_menu_tick()` from it, so both windows are created on the
// thread that owns that registry and SYNTH still registers one listener.
//
// The bridge. `ControlMenu` is plain C++ with no framework, F4SE or `RE::*`
// type in it, so flat and VR share it and it compiles and is testable with
// neither the framework nor the game present. It carries one bounded pending
// request: a second selection is refused while the first is unread rather than
// overwriting it, so a slow consumer can neither lose a selection nor gain a
// duplicate.
//
// Staleness. Every draft carries the runtime generation it was opened in plus a
// SYNTH-owned revision. A renderer still holding an obsolete receipt - because
// the save was reloaded, the session was retired, or the menu was reopened -
// cannot queue a selection against whatever replaced it, and every request the
// game thread takes names the generation it was made in, so the consumer can
// reject it a second time on its own terms.
//
// Confirmation. A selection the render thread submits shows as pending until
// the game thread calls `publish_status`. That call is the confirmation point:
// whatever it publishes becomes what the menu displays, and its status line is
// where a refusal is explained. The menu is therefore never a second store of
// the chat mode or the model slot - it echoes an in-flight write and nothing
// more, the same way the settings pages echo an in-flight INI write.
//
// Closing on submission. The two wait rows are the exception to that echo: the
// consumer applies a targeted action only once this menu is down, so keeping it
// up after an accepted submission would only ask the player to close it
// themselves. They therefore take the ordinary close path, which drops the
// draft and leaves the queued request alone - the generation-tagged selection
// outlives the window it was made in and the game thread still takes it exactly
// once.

#include "ui/settings_catalog.hpp"
#include "ui/theme_colour.hpp"
#include "features/diary/DiaryPage.h"
#include <chrono>

#if defined(SYNTH_WITH_F4SE) && defined(__has_include)
#  if __has_include("F4SEMenuFramework.h")
#    define SYNTH_HAS_MENU_FRAMEWORK 1
#  endif
#endif
#ifndef SYNTH_HAS_MENU_FRAMEWORK
#  define SYNTH_HAS_MENU_FRAMEWORK 0
#endif

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

#if SYNTH_HAS_MENU_FRAMEWORK
// The consumer header declares an input-event callback over `RE::InputEvent`,
// so the CommonLibF4 types must be visible first.
#include <F4SE/F4SE.h>

#if defined(_MSC_VER)
#  pragma warning(push)
#  pragma warning(disable : 4099)  // struct/class mismatch inside the vendor header
#  pragma warning(disable : 5054)  // deprecated enum-to-enum operators in the ImGui shim
#  pragma warning(disable : 4996)  // vendor FontAwesome helper still uses <codecvt>
#endif
#ifndef SYNTH_MENU_FRAMEWORK_API_INCLUDED
#define SYNTH_MENU_FRAMEWORK_API_INCLUDED
#include "F4SEMenuFramework.h"
#endif
#if defined(_MSC_VER)
#  pragma warning(pop)
#endif
#endif

namespace synth::ui {

// What the Control menu has asked the game thread to do. The render thread only
// ever names one of these; every session, network and game step the request
// implies belongs to the thread that takes it.
enum class ControlAction : unsigned char {
    chat_mode,         // value: a `chat_modes` catalog value
    model_slot,        // value: an `llm_models` catalog value
    profile_target,    // value: the target's display name, for the caller's log line
    profile_nearby,    // value: empty
    profile_narrator,  // value: empty
    wait_here,         // value: the target's display name, for the caller's log line
    release_wait,      // value: the target's display name, for the caller's log line
    follow_player,     // value: the target's display name; strictly gated on [Actions] CompanionOrders=true
    open_dashboard,    // value: empty
    configure_npc,     // value: empty; only the game thread holds the editor identity
    read_diary,
    diary_target,      // value: target display name; game thread retains exact identity
    audience,          // value: an `audiences` catalog value
    send_locations,    // value: empty; starts the location catalog export, or stops the running one
    model_mode,        // value: a server-listed named chat mode key, or "rotate"
    narrator_diary,    // value: empty; opens the embedded Narrator Diary page (flat)
    narrator_update_profile, // value: empty; updates the selected private narrator's dynamic profile
};

// One selection, handed over exactly once.
struct ControlRequest final {
    // The runtime generation the menu was opened in. The consumer rejects the
    // request outright when its own generation has moved on, so a selection made
    // before a load can never be applied after one.
    std::uint64_t generation{};
    ControlAction action{};
    std::string value;
    DiaryRead diary{};
    DiaryOpening opening{};
};

namespace detail {

// Why a submitted selection was, or was not, handed to the game thread. The
// render thread turns this into the line it shows the player.
enum class ControlSubmit : unsigned char {
    accepted,
    busy,   // the previous selection has not been read yet
    stale,  // the menu was closed, reopened, or its generation retired
};

// Engine-free hand-off between the framework render thread, which owns the menu
// cursor, and the game thread, which owns everything that can act on a
// selection. It holds no `RE::*` object, no F4SE handle and no session.
class ControlMenuBridge final {
public:
    // A menu row is a caption, not a payload: bound every string the render
    // thread copies each frame so a runaway publisher cannot grow them.
    static constexpr std::size_t label_limit = 128;
    static constexpr std::size_t status_limit = 240;

    // A draft receipt is copied atomically with its generation and target, never
    // read separately.
    // One server-listed named chat mode (control.chat_modes), already copied off the wire.
    struct ModelModeOption final {
        std::string key;
        std::string label;
    };
    static constexpr std::size_t model_mode_limit = 9;  // eight server modes plus Rotate

    struct Draft final {
        std::uint64_t revision{};
        std::uint64_t generation{};
        std::string target_name;
        DiaryOpening opening{};
        std::string editor_name;
    };

    // What the render thread draws. One copy per frame, taken under the lock and
    // read outside it, so no SYNTH lock is held while ImGui draws.
    struct View final {
        std::string mode;           // authoritative chat mode
        std::string model;          // authoritative model slot
        std::string status;         // last line the game thread published
        std::string pending_mode;   // empty unless a mode change is unconfirmed
        std::string pending_model;  // empty unless a slot change is unconfirmed
        std::optional<ControlAction> pending_action;  // unconfirmed one-shot
        std::string audience;          // acknowledged audience
        std::string pending_audience;  // empty unless an audience change is unconfirmed
        std::string locations;         // location export progress, empty before the first export
        bool locations_running{};
        std::string model_mode;          // confirmed named chat mode key; empty keeps the model slot
        std::string pending_model_mode;  // empty unless a named mode change is unconfirmed
        std::vector<ModelModeOption> model_modes;  // empty when the server listed none
    };

    // Game thread: ask for the menu. Refused while a draft is still up or a
    // selection is still unread, so the player cannot open a second menu over an
    // in-flight one.
    bool request_open(std::uint64_t generation, std::string target_name, std::string mode,
                      std::string model, std::string audience = {}, DiaryOpening opening = {},
                      std::string editor_name = {}) {
        auto name = clamp(std::move(target_name), label_limit);
        auto mode_text = clamp(std::move(mode), label_limit);
        auto model_text = clamp(std::move(model), label_limit);
        auto audience_text = clamp(std::move(audience), label_limit);
        std::scoped_lock lock{mutex_};
        if (open_pending_ || draft_ || request_) return false;
        draft_ = Draft{++revision_, generation, std::move(name), std::move(opening),
                       clamp(std::move(editor_name), label_limit)};
        mode_ = std::move(mode_text);
        model_ = std::move(model_text);
        audience_ = std::move(audience_text);
        status_.clear();
        clear_pending_locked();
        open_pending_ = true;
        open_.store(true, std::memory_order_relaxed);
        return true;
    }

    // Render thread: one receipt per accepted open request.
    [[nodiscard]] std::optional<Draft> consume_open_request() {
        std::scoped_lock lock{mutex_};
        if (!open_pending_) return {};
        open_pending_ = false;
        return draft_;
    }

    // Render thread: offer the game thread one selection. Bound to the receipt
    // that drew the row, so a renderer holding an obsolete one cannot act on the
    // draft that replaced it. A second selection is refused while the first is
    // unread rather than overwriting it.
    [[nodiscard]] ControlSubmit submit(ControlAction action, std::string value,
                                       std::uint64_t revision) {
        auto payload = clamp(std::move(value), label_limit);
        std::scoped_lock lock{mutex_};
        if (!draft_ || draft_->revision != revision) return ControlSubmit::stale;
        if (request_) return ControlSubmit::busy;
        request_ = ControlRequest{draft_->generation, action, std::move(payload)};
        // Opening the editor neither changes nor confirms any pending server selection.
        if (action != ControlAction::configure_npc) note_pending_locked(action, request_->value);
        return ControlSubmit::accepted;
    }

    // Game thread: take the pending selection exactly once. Empty on every pump
    // but the one that follows a selection.
    [[nodiscard]] std::optional<ControlRequest> take_request() {
        std::scoped_lock lock{mutex_};
        return std::exchange(request_, std::nullopt);
    }

    // Game thread: publish what is now true. This is the confirmation point for
    // every pending echo - including a refused one, which the status line
    // explains - so a selection the consumer declined cannot stay on screen as
    // though it had been applied.
    // An empty audience leaves the displayed audience as it was.
    void publish_status(std::string mode, std::string model, std::string status, std::string audience = {}) {
        auto mode_text = clamp(std::move(mode), label_limit);
        auto model_text = clamp(std::move(model), label_limit);
        auto status_text = clamp(std::move(status), status_limit);
        auto audience_text = clamp(std::move(audience), label_limit);
        std::scoped_lock lock{mutex_};
        mode_ = std::move(mode_text);
        model_ = std::move(model_text);
        status_ = std::move(status_text);
        if (!audience_text.empty()) audience_ = std::move(audience_text);
        clear_pending_locked();
    }

    // Game thread: the server's named chat modes, published beside each confirmed status. An empty list hides the row.
    void publish_model_modes(std::string selected, std::vector<ModelModeOption> options) {
        if (options.size() > model_mode_limit) options.resize(model_mode_limit);
        for (auto& option : options) {
            option.key = clamp(std::move(option.key), label_limit);
            option.label = clamp(std::move(option.label), label_limit);
        }
        auto key = clamp(std::move(selected), label_limit);
        std::scoped_lock lock{mutex_};
        model_mode_ = std::move(key);
        model_modes_ = std::move(options);
    }

    // Keep private text out of the normal status echo. Only an open draft can issue or retain a read.
    struct Book final {
        std::string role;
        std::shared_ptr<const DiaryPage> page;
        std::uint64_t pending{};
        std::chrono::steady_clock::time_point expires{};
    };

    bool open_page(std::uint64_t revision, std::string role, std::uint64_t cursor = 0, std::uint64_t sequence = 0) {
        std::scoped_lock lock{mutex_};
        if (!draft_ || draft_->revision != revision || request_ || book_.pending || !draft_->opening.receipt ||
            !(role == "player" ? draft_->opening.player : role == "narrator" && draft_->opening.narrator)) return false;
        book_ = Book{role, {}, ++diary_ticket_, std::chrono::steady_clock::now() + std::chrono::seconds{18}};
        request_ = ControlRequest{draft_->generation, ControlAction::read_diary, {},
                                  {draft_->generation, book_.pending, std::move(role), cursor, sequence}, draft_->opening};
        return true;
    }

    // Expired background jobs can be dropped by the network lane without a callback.
    [[nodiscard]] Book book(std::uint64_t revision) {
        std::scoped_lock lock{mutex_};
        if (!draft_ || draft_->revision != revision) return {};
        if (book_.pending && std::chrono::steady_clock::now() >= book_.expires) book_.pending = 0;
        return book_;
    }

    void publish_diary(std::uint64_t ticket, std::optional<DiaryPage> page) {
        std::scoped_lock lock{mutex_};
        if (!draft_ || !ticket || ticket != book_.pending) return;
        book_.pending = 0;
        if (page && page->read.generation == draft_->generation && page->read.ticket == ticket &&
            page->read.role == book_.role && std::chrono::steady_clock::now() < book_.expires)
            book_.page = std::make_shared<const DiaryPage>(std::move(*page));
    }

    [[nodiscard]] DiaryOpening current_opening(std::uint64_t revision) {
        std::scoped_lock lock{mutex_};
        return draft_ && draft_->revision == revision ? draft_->opening : DiaryOpening{};
    }

    void close_book(std::uint64_t revision) {
        std::scoped_lock lock{mutex_};
        if (draft_ && draft_->revision == revision) clear_book_locked();
    }

    // A newer context retires visible text and unread work without closing other controls.
    void check_diary(const DiaryOpening& current) {
        std::scoped_lock lock{mutex_};
        if (draft_ && draft_->opening.receipt && (draft_->opening.receipt != current.receipt ||
            draft_->opening.player != current.player || draft_->opening.narrator != current.narrator)) {
            draft_->opening = {};
            clear_book_locked();
        }
    }

    // Game thread: the location export's progress line. Separate from the status line, so it never clears a pending
    // echo, and it stays while the menu is closed so the next open shows where the export is.
    void publish_locations(std::string line, bool running) {
        auto text = clamp(std::move(line), status_limit);
        std::scoped_lock lock{mutex_};
        locations_ = std::move(text);
        locations_running_ = running;
    }

    // Render thread: everything the menu draws, in one copy.
    [[nodiscard]] View status() const {
        std::scoped_lock lock{mutex_};
        return View{mode_, model_, status_, pending_mode_, pending_model_, pending_action_, audience_, pending_audience_,
                    locations_, locations_running_, model_mode_, pending_model_mode_, model_modes_};
    }

    // Render thread: the player closed the menu. A renderer holding an obsolete
    // receipt cannot close the draft that replaced it. A submitted selection
    // deliberately survives: closing the menu is not a way to take back a choice
    // the player already made.
    void cancel(std::uint64_t revision) {
        std::scoped_lock lock{mutex_};
        if (!draft_ || draft_->revision != revision) return;
        clear_book_locked();
        draft_.reset();
        open_pending_ = false;
        open_.store(false, std::memory_order_relaxed);
    }

    // Game thread, lock-free: whether the menu is up right now, for pausing on
    // it. A cached mirror written at every state change, not a framework read.
    [[nodiscard]] bool is_open() const noexcept {
        return open_.load(std::memory_order_relaxed);
    }

    // Game thread: drop every queued request and echo. Used when the session the
    // selection was meant for is gone, so nothing survives into the next one.
    // Bumping the revision alongside means a renderer still holding the old
    // receipt cannot queue a replacement selection against whatever comes next.
    void invalidate() {
        std::scoped_lock lock{mutex_};
        open_pending_ = false;
        clear_book_locked();
        draft_.reset();
        request_.reset();
        mode_.clear();
        model_.clear();
        audience_.clear();
        status_.clear();
        locations_.clear();
        locations_running_ = false;
        model_mode_.clear();
        model_modes_.clear();
        clear_pending_locked();
        ++revision_;
        open_.store(false, std::memory_order_relaxed);
    }

private:
    Book book_;
    std::uint64_t diary_ticket_{};

    void clear_book_locked() {
        book_ = {};
        if (request_ && request_->action == ControlAction::read_diary) request_.reset();
    }

    void clear_pending_locked() noexcept {
        pending_mode_.clear();
        pending_model_.clear();
        pending_audience_.clear();
        pending_model_mode_.clear();
        pending_action_.reset();
    }

    void note_pending_locked(ControlAction action, const std::string& value) {
        switch (action) {
        case ControlAction::chat_mode:
            pending_mode_ = value;
            pending_action_.reset();
            break;
        case ControlAction::model_slot:
            pending_model_ = value;
            pending_action_.reset();
            break;
        case ControlAction::audience:
            pending_audience_ = value;
            pending_action_.reset();
            break;
        case ControlAction::model_mode:
            pending_model_mode_ = value;
            pending_action_.reset();
            break;
        default:
            // The one-shots have no slot to echo, so the menu names the action
            // itself until the game thread answers.
            pending_action_ = action;
            break;
        }
    }

    // Never split a UTF-8 sequence: step back off any continuation byte.
    [[nodiscard]] static std::string clamp(std::string text, std::size_t limit) {
        if (text.size() <= limit) return text;
        auto cut = limit;
        while (cut > 0 && (static_cast<unsigned char>(text[cut]) & 0xC0U) == 0x80U) --cut;
        text.resize(cut);
        return text;
    }

    mutable std::mutex mutex_;
    std::optional<Draft> draft_;
    std::optional<ControlRequest> request_;
    std::string mode_;
    std::string model_;
    std::string status_;
    std::string pending_mode_;
    std::string pending_model_;
    std::string audience_;
    std::string pending_audience_;
    std::string model_mode_;
    std::string pending_model_mode_;
    std::vector<ModelModeOption> model_modes_;
    std::string locations_;
    bool locations_running_{};
    std::optional<ControlAction> pending_action_;
    std::uint64_t revision_{};
    bool open_pending_{};
    mutable std::atomic<bool> open_{false};
};

inline ControlMenuBridge control_menu{};

}  // namespace detail

#if SYNTH_HAS_MENU_FRAMEWORK

namespace detail {

// Which list the menu is showing. Render thread only.
enum class ControlLevel : unsigned char {
    root,
    chat_mode,
    llm_model,
    model_mode,
    profiles,
    diary,
};

// Owned by the framework; SYNTH only flips the atomics on it and never touches
// the framework's own main menu. The pointer is atomic because the render thread
// publishes it - creation is deferred to `kBeforeRender` - while the game thread
// reads it. Release/acquire, so a reader that sees the pointer also sees the
// `WindowInterface` the framework built behind it.
inline std::atomic<F4SEMenuFramework::Model::WindowInterface*> control_menu_window{nullptr};
inline bool control_menu_window_requested = false;  // render thread only

// Render thread only, so none of this needs a lock.
inline std::optional<ControlMenuBridge::Draft> control_menu_draft;
inline ControlLevel control_menu_level = ControlLevel::root;
inline const char* control_menu_notice = nullptr;

inline void clear_control_menu_state() noexcept {
    control_menu_level = ControlLevel::root;
    control_menu_notice = nullptr;
}

// Game thread. No bridge lock is held while the window pointer is read, and the
// framework's visibility flag is published by the render lifecycle, so an older
// render close cannot lose this request between the bridge and that flag.
inline bool open_control_menu(std::uint64_t generation, std::string target_name, std::string mode,
                              std::string model, std::string audience, DiaryOpening opening,
                              std::string editor_name) {
    if (control_menu_window.load(std::memory_order_acquire) == nullptr) return false;
    return control_menu.request_open(generation, std::move(target_name), std::move(mode),
                                     std::move(model), std::move(audience), std::move(opening),
                                     std::move(editor_name));
}

// The player-facing name of a value, or the raw value when the catalog does not
// know it - a server that grows a mode before the client does still reads.
[[nodiscard]] inline const char* control_label(std::span<const ControlOption> options,
                                               const std::string& value) {
    for (const auto& option : options) {
        if (value == option.value) return option.label;
    }
    return value.empty() ? "unset" : value.c_str();
}

// A named chat mode's server label; an empty key means the model slot is in force.
[[nodiscard]] inline std::string model_mode_label(const ControlMenuBridge::View& view, const std::string& key) {
    if (key.empty()) return "Model Slot";
    for (const auto& option : view.model_modes) {
        if (option.key == key) return option.label;
    }
    return key;
}

[[nodiscard]] inline const char* pending_action_label(ControlAction action) {
    switch (action) {
    case ControlAction::profile_target: return "Refreshing this NPC's profile...";
    case ControlAction::profile_nearby: return "Refreshing nearby NPC profiles...";
    case ControlAction::profile_narrator: return "Refreshing The Narrator's profile...";
    // The wait rows close the menu as soon as the game thread owns the
    // selection, so in practice these two are drawn for no frame at all. They
    // are still named here: the label belongs to the action, not to the row that
    // happened to queue it, and a caller that submits one without closing - a
    // test, or a future row - must not fall through to "Applying...".
    case ControlAction::wait_here: return "Asking this NPC to wait here...";
    case ControlAction::release_wait: return "Asking this NPC to stop waiting...";
    case ControlAction::follow_player: return "Asking this NPC to follow you...";
    case ControlAction::diary_target: return "Requesting this NPC\'s diary...";
    case ControlAction::open_dashboard: return "Opening the server dashboard...";
    case ControlAction::send_locations: return "Asking SYNTH to send locations...";
    case ControlAction::narrator_diary: return "Opening the Narrator Diary...";
    case ControlAction::narrator_update_profile: return "Updating the narrator's dynamic profile...";
    default: return "Applying...";
    }
}

// One keyboard-navigable row. The framework's ImGui build drives arrow keys and
// Enter across `Selectable`s itself; SYNTH only says which row a freshly opened
// list should start on.
[[nodiscard]] inline bool control_row(const std::string& label, bool focus) {
    const auto activated = ImGuiMCP::Selectable(label.c_str(), false);
    if (focus) ImGuiMCP::SetItemDefaultFocus();
    return activated;
}

inline void describe_option(const ControlOption& option) {
    if (option.help == nullptr || *option.help == '\0') return;
    if (ImGuiMCP::IsItemHovered()) ImGuiMCP::SetTooltip("%s", option.help);
}

// Queue a selection and say what happened. Never called without a draft.
// Returns whether the game thread now owns the selection, so a row that closes
// the menu on submission closes it only when there is something to close it
// for - a refused selection keeps the window and its explanation up.
inline bool control_submit(ControlAction action, std::string value) {
    switch (control_menu.submit(action, std::move(value), control_menu_draft->revision)) {
    case ControlSubmit::accepted:
        control_menu_level = ControlLevel::root;
        control_menu_notice = nullptr;
        return true;
    case ControlSubmit::busy:
        control_menu_notice = "SYNTH is still applying the last selection. Try again in a moment.";
        break;
    case ControlSubmit::stale:
        control_menu_notice = "This menu expired. Close it and open a new one.";
        break;
    }
    return false;
}

// Render thread. Reads its own cursor and one copied bridge view and nothing
// else: no `RE::*` object, no session, no configuration snapshot, no framework
// close call, no filesystem and no network.
inline void __stdcall render_control_menu() {
    auto* window = control_menu_window.load(std::memory_order_acquire);
    if (window == nullptr) return;
    // Defensive: a framework that polls closed windows must not draw one.
    if (!window->IsOpen.load()) return;

    if (auto draft = control_menu.consume_open_request()) {
        control_menu_draft = std::move(draft);
        clear_control_menu_state();
    }
    if (!control_menu_draft) { window->IsOpen.store(false); return; }

    const auto view = control_menu.status();
    const auto& target = control_menu_draft->target_name;

    ImGuiMCP::SetNextWindowSize(ImGuiMCP::ImVec2{420.0f, 380.0f},
                                ImGuiMCP::ImGuiCond_FirstUseEver);
    auto keep_open = true;
    auto go_back = false;
    if (ImGuiMCP::Begin("SYNTH Control##SYNTH.Control", &keep_open,
                        ImGuiMCP::ImGuiWindowFlags_NoSavedSettings)) {
        ImGuiMCP::TextWrapped(
            "Arrow keys move, Enter selects. Escape returns from a submenu or closes SYNTH "
            "Control from its main page.");
        if (!target.empty()) ImGuiMCP::TextWrapped("Talking to: %s", target.c_str());
        ImGuiMCP::Spacing();

        switch (control_menu_level) {
        case ControlLevel::root: {
            ImGuiMCP::SeparatorText("SYNTH Control");
            // Each row shows the pending value while one is unconfirmed, so the
            // player reads what they chose rather than what is still in force.
            const auto mode_row =
                std::string{"Chat Mode  ["} +
                control_label(chat_modes,
                              view.pending_mode.empty() ? view.mode : view.pending_mode) +
                (view.pending_mode.empty() ? "]" : "] (pending)") + "##SYNTH.Control.ChatMode";
            if (control_row(mode_row, true)) control_menu_level = ControlLevel::chat_mode;

            const auto model_row =
                std::string{"Model Slot  ["} +
                control_label(llm_models,
                              view.pending_model.empty() ? view.model : view.pending_model) +
                (view.pending_model.empty() ? "]" : "] (pending)") + "##SYNTH.Control.LlmMode";
            if (control_row(model_row, false)) control_menu_level = ControlLevel::llm_model;

            // Only a server that listed its named chat modes gets this row; the choice applies to NPC replies.
            if (!view.model_modes.empty()) {
                const auto named_row = "Model Mode  [" +
                    model_mode_label(view, view.pending_model_mode.empty() ? view.model_mode : view.pending_model_mode) +
                    (view.pending_model_mode.empty() ? "]" : "] (pending)") + "##SYNTH.Control.ModelMode";
                if (control_row(named_row, false)) control_menu_level = ControlLevel::model_mode;
            }

            // Two values, so Enter asks for the other one. The game thread refuses an unsupported server or an
            // incompatible chat mode on the status line instead of quietly keeping Normal.
            const auto& shown_audience = view.pending_audience.empty() ? view.audience : view.pending_audience;
            const auto audience_row =
                std::string{"Audience  ["} + control_label(audiences, shown_audience) +
                (view.pending_audience.empty() ? "]" : "] (pending)") + "##SYNTH.Control.Audience";
            if (control_row(audience_row, false)) {
                control_submit(ControlAction::audience, shown_audience == "everyone" ? "normal" : "everyone");
            }
            for (const auto& option : audiences) {
                if (shown_audience == option.value) describe_option(option);
            }

            if (control_row("Dynamic Profiles##SYNTH.Control.Profiles", false)) {
                control_menu_level = ControlLevel::profiles;
            }

            // The wait pair, side by side, so asking an NPC to stay put and
            // letting them go are read as the one decision they are. Both name
            // the NPC the draft was opened against and neither can retarget:
            // the value is the draft's target, and the game thread revalidates
            // that actor before it acts.
            //
            // Both drop `keep_open` on an accepted submission. That runs the
            // ordinary close below - `cancel` on this draft's own revision -
            // which is deliberately not a way to take back a selection already
            // made, so the generation-tagged request stays queued for the game
            // thread and is still taken exactly once.
            const auto wait_row = target.empty()
                                      ? std::string{"Wait Here##SYNTH.Control.WaitHere"}
                                      : "Wait Here  [" + target + "]##SYNTH.Control.WaitHere";
            if (control_row(wait_row, false) && control_submit(ControlAction::wait_here, target)) {
                keep_open = false;
            }

            const auto release_row =
                target.empty()
                    ? std::string{"Release Wait##SYNTH.Control.ReleaseWait"}
                    : "Release Wait  [" + target + "]##SYNTH.Control.ReleaseWait";
            if (control_row(release_row, false) &&
                control_submit(ControlAction::release_wait, target)) {
                keep_open = false;
            }

            const auto opening = control_menu.current_opening(control_menu_draft->revision);
            const bool player_book = opening.player && control_row("Read My Diary##SYNTH.Control.ReadPlayer", false);
            const bool narrator_book = opening.narrator && control_row("Read Narrator Diary##SYNTH.Control.ReadNarrator", false);
            if (player_book || narrator_book) {
                const auto* role = player_book ? "player" : "narrator";
                if (control_menu.open_page(control_menu_draft->revision, role)) {
                    control_menu_level = ControlLevel::diary;
                    control_menu_notice = nullptr;
                } else control_menu_notice = "SYNTH is busy. Try again.";
            }

            const auto diary_row = target.empty()
                ? std::string{"Write NPC Diary##SYNTH.Control.Diary"}
                : "Write Diary  [" + target + "]##SYNTH.Control.Diary";
            if (control_row(diary_row, false) && control_submit(ControlAction::diary_target, target)) {
                keep_open = false;
            }

            // Explicit, and kept apart from every in-game control: this is the
            // one row that asks for something outside the game. The game thread
            // owns whether and how the dashboard is opened.
            // The location catalog export: one row that starts it, or stops it while it runs, with its progress below.
            const auto* locations_row = view.locations_running ? "Stop Sending Locations##SYNTH.Control.Locations"
                                                               : "Send Locations##SYNTH.Control.Locations";
            if (control_row(locations_row, false)) control_submit(ControlAction::send_locations, {});
            if (!view.locations.empty()) ImGuiMCP::TextWrapped("%s", view.locations.c_str());

            // The editor never inherits the nearest NPC used by other controls.
            const auto& editor = control_menu_draft->editor_name;
            if (editor.empty()) {
                ImGuiMCP::TextDisabled("Configure NPC - point at or speak to an NPC first");
            } else if (control_row("Configure NPC  [" + editor + "]##SYNTH.Control.ConfigureNPC", false)) {
                control_submit(ControlAction::configure_npc, {});
            }
            if (control_row("Open Server Dashboard##SYNTH.Control.Dashboard", false)) {
                control_submit(ControlAction::open_dashboard, {});
            }

            ImGuiMCP::Spacing();
            if (control_row("Close##SYNTH.Control.Close", false)) keep_open = false;
            break;
        }
        case ControlLevel::chat_mode: {
            ImGuiMCP::SeparatorText("Chat Mode");
            ImGuiMCP::TextWrapped("Choose one mode. Whisper: selected listener only. Close: nearby NPCs may overhear.");
            auto first = true;
            std::string_view group;
            for (const auto& option : chat_modes) {
                if (option.group != nullptr && group != option.group) {
                    group = option.group;
                    ImGuiMCP::SeparatorText(option.group);
                }
                const auto current = view.mode == option.value;
                auto row = std::string{option.label};
                if (view.pending_mode == option.value) row += "  (pending)";
                else if (current) row += "  (current)";
                row += "##SYNTH.Control.ChatMode.";
                row += option.value;
                const auto activated = control_row(row, first || current);
                describe_option(option);
                if (activated) {
                    control_submit(ControlAction::chat_mode, option.value);
                    break;
                }
                first = false;
            }
            ImGuiMCP::Spacing();
            if (control_row("Back##SYNTH.Control.ChatMode.Back", false)) go_back = true;
            break;
        }
        case ControlLevel::llm_model: {
            ImGuiMCP::SeparatorText("Model Slot");
            ImGuiMCP::TextWrapped("Choose a server-configured model slot. Configure its provider and model in the server dashboard; availability depends on the NPC profile.");
            ImGuiMCP::Spacing();
            auto first = true;
            for (const auto& option : llm_models) {
                const auto current = view.model == option.value;
                auto row = std::string{option.label};
                if (view.pending_model == option.value) row += "  (pending)";
                else if (current) row += "  (current)";
                row += "##SYNTH.Control.LlmMode.";
                row += option.value;
                const auto activated = control_row(row, first || current);
                describe_option(option);
                if (activated) {
                    control_submit(ControlAction::model_slot, option.value);
                    break;
                }
                first = false;
            }
            ImGuiMCP::Spacing();
            if (control_row("Back##SYNTH.Control.LlmMode.Back", false)) go_back = true;
            break;
        }
        case ControlLevel::model_mode: {
            ImGuiMCP::SeparatorText("Model Mode");
            ImGuiMCP::TextWrapped("Choose the server model NPCs reply with. Rotate picks among the modes set for rotation. "
                                  "Choosing a Model Slot returns to the profile's slots. Edit modes in the server dashboard.");
            ImGuiMCP::Spacing();
            auto first = true;
            for (const auto& option : view.model_modes) {
                const auto current = view.model_mode == option.key;
                auto row = option.label;
                if (view.pending_model_mode == option.key) row += "  (pending)";
                else if (current) row += "  (current)";
                row += "##SYNTH.Control.ModelMode.";
                row += option.key;
                if (control_row(row, first || current)) {
                    control_submit(ControlAction::model_mode, option.key);
                    break;
                }
                first = false;
            }
            ImGuiMCP::Spacing();
            if (control_row("Back##SYNTH.Control.ModelMode.Back", false)) go_back = true;
            break;
        }
        case ControlLevel::diary: {
            const auto revision = control_menu_draft->revision;
            const auto book = control_menu.book(revision);
            ImGuiMCP::SeparatorText(book.role == "player" ? "My Diary" : "Narrator Diary");
            if (control_row("Back##SYNTH.Control.Diary.Back", true)) go_back = true;
            if (book.pending) {
                ImGuiMCP::TextDisabled("Loading diary...");
            } else if (!book.page) {
                ImGuiMCP::TextWrapped("Diary unavailable. Return to the game and try again.");
            } else if (!book.page->id) {
                ImGuiMCP::TextDisabled("No entries in this save yet.");
            } else {
                const auto& page = *book.page;
                if (page.newer && control_row("Newer entry##SYNTH.Control.Newer", false))
                    control_menu.open_page(revision, book.role, page.newer, page.read.sequence);
                if (page.older && control_row("Older entry##SYNTH.Control.Older", false))
                    control_menu.open_page(revision, book.role, page.older, page.read.sequence);
                ImGuiMCP::TextDisabled("%s  (%s)", page.date.empty() ? "Undated" : page.date.c_str(), page.reason.c_str());
                ImGuiMCP::ImVec2 area{};
                ImGuiMCP::GetContentRegionAvail(&area);
                const auto minimum = ImGuiMCP::GetTextLineHeightWithSpacing() * 4.0f;
                if (ImGuiMCP::BeginChild("SYNTH.Control.Book", ImGuiMCP::ImVec2{0.0f, area.y > minimum ? area.y : minimum},
                                         ImGuiMCP::ImGuiChildFlags_Border)) {
                    static std::uint64_t displayed_ticket{};
                    if (displayed_ticket != page.read.ticket) {
                        ImGuiMCP::SetScrollY(0.0f);
                        displayed_ticket = page.read.ticket;
                    }
                    ImGuiMCP::PushTextWrapPos(0.0f);
                    ImGuiMCP::TextUnformatted(page.topic.c_str());
                    ImGuiMCP::Separator();
                    ImGuiMCP::TextUnformatted(page.content.c_str());
                    ImGuiMCP::PopTextWrapPos();
                }
                ImGuiMCP::EndChild();
            }
            break;
        }
        case ControlLevel::profiles: {
            ImGuiMCP::SeparatorText("Dynamic Profiles");
            ImGuiMCP::TextWrapped("Rebuild NPC profile details from the server's current context. Refresh runs after SYNTH Control closes.");
            auto first = true;
            for (const auto& scope : profile_scopes) {
                const auto is_target = std::string_view{scope.value} == "target";
                auto row = std::string{scope.label};
                if (is_target && !target.empty()) row += "  [" + target + "]";
                row += "##SYNTH.Control.Profiles.";
                row += scope.value;
                const auto activated = control_row(row, first);
                describe_option(scope);
                if (activated) {
                    const auto action = is_target ? ControlAction::profile_target
                                        : std::string_view{scope.value} == "narrator"
                                            ? ControlAction::profile_narrator
                                            : ControlAction::profile_nearby;
                    control_submit(action, is_target ? target : std::string{});
                    break;
                }
                first = false;
            }
            ImGuiMCP::Spacing();
            if (control_row("Back##SYNTH.Control.Profiles.Back", false)) go_back = true;
            break;
        }
        }

        ImGuiMCP::Spacing();
        if (view.pending_action) {
            const auto warn = theme::warn();
            ImGuiMCP::TextColored(ImGuiMCP::ImVec4{warn[0], warn[1], warn[2], warn[3]}, "%s",
                                  pending_action_label(*view.pending_action));
        }
        if (!view.status.empty()) ImGuiMCP::TextWrapped("%s", view.status.c_str());
        if (control_menu_notice != nullptr) {
            ImGuiMCP::TextColored(ImGuiMCP::ImVec4{1.0f, 0.45f, 0.35f, 1.0f}, "%s",
                                  control_menu_notice);
        }

        // Escape backs out of a list and closes the root, and only while focused.
        if (ImGuiMCP::IsWindowFocused(ImGuiMCP::ImGuiFocusedFlags_RootAndChildWindows) &&
            ImGuiMCP::IsKeyPressed(ImGuiMCP::ImGuiKey_Escape, false)) {
            if (control_menu_level == ControlLevel::root) keep_open = false;
            else go_back = true;
        }
    }
    ImGuiMCP::End();

    // Closing wins over Back in the same frame.
    if (go_back && keep_open) {
        if (control_menu_level == ControlLevel::diary) control_menu.close_book(control_menu_draft->revision);
        control_menu_level = ControlLevel::root;
        control_menu_notice = nullptr;
    }

    // Released after `End()` and outside every SYNTH critical section: this flag
    // is the framework's, it is what drops the window's input capture, and the
    // framework reads it on its own schedule.
    if (!keep_open) {
        control_menu.cancel(control_menu_draft->revision);
        control_menu_draft.reset();
        clear_control_menu_state();
        window->IsOpen.store(false);
    }
}

// Framework render thread, once per frame, from the single lifecycle listener
// `menu_framework_ui.hpp` registers. That callback is the owning thread for the
// framework's window registry, so this is where the window is created - once,
// never retried, because it fires every frame and a refused registration would
// otherwise keep mutating that registry and keep writing the log.
inline void control_menu_tick() {
    if (!control_menu_window_requested) {
        control_menu_window_requested = true;
        auto* window = F4SEMenuFramework::AddWindow(render_control_menu, true);
        control_menu_window.store(window, std::memory_order_release);
        if (window != nullptr) {
            REX::INFO("SYNTH UI: control menu registered on the framework render lifecycle");
        } else {
            REX::WARN("SYNTH UI: framework rejected the control menu window");
        }
    }
    if (auto* window = control_menu_window.load(std::memory_order_acquire)) {
        const auto visible = control_menu.is_open();
        window->IsOpen.store(visible);
        if (!visible && control_menu_draft) {
            control_menu_draft.reset();
            clear_control_menu_state();
        }
    }
}

}  // namespace detail

#endif  // SYNTH_HAS_MENU_FRAMEWORK

// Game-thread facade for the native Control menu. Every entry point is safe to
// call when the framework is not installed, or when SYNTH was built without its
// consumer header; the menu is then simply never shown and nothing is ever
// queued. Nothing here reaches into the render thread's cursor and nothing on
// the render thread reaches into the session: the two meet only at
// `ControlMenuBridge`.
class ControlMenu final {
public:
    static constexpr std::size_t label_limit = detail::ControlMenuBridge::label_limit;
    static constexpr std::size_t status_limit = detail::ControlMenuBridge::status_limit;

    // Game thread. The window pointer is only ever published from the framework's
    // own render lifecycle, so a non-null pointer already means the framework is
    // installed; asking it again would be a framework call from this thread for
    // no extra answer.
    [[nodiscard]] static bool available() noexcept {
#if SYNTH_HAS_MENU_FRAMEWORK
        return detail::control_menu_window.load(std::memory_order_acquire) != nullptr;
#else
        return false;
#endif
    }

    // Ask for the menu, in the runtime generation the caller is on and showing
    // the mode and model it currently believes are in force. Returns false when
    // there is no window to show or a selection is still in flight, so the caller
    // can fall back to its own notification.
    static bool request_open(std::uint64_t generation, std::string target_name, std::string mode,
                             std::string model, std::string audience = {}, DiaryOpening opening = {},
                             std::string editor_name = {}) {
#if SYNTH_HAS_MENU_FRAMEWORK
        return detail::open_control_menu(generation, std::move(target_name), std::move(mode),
                                         std::move(model), std::move(audience), std::move(opening),
                                         std::move(editor_name));
#else
        (void)generation;
        (void)opening;
        (void)editor_name;
        (void)target_name;
        (void)mode;
        (void)model;
        (void)audience;
        return false;
#endif
    }

    // Game thread: take the player's selection exactly once. Empty on every pump
    // but the one that follows a selection. The caller owns every session,
    // network and game step the action implies, and must re-check the request's
    // generation against its own before acting on it.
    [[nodiscard]] static std::optional<ControlRequest> take_request() {
        return detail::control_menu.take_request();
    }

    static void check_diary(const DiaryOpening& current) { detail::control_menu.check_diary(current); }

    static void publish_diary(std::uint64_t ticket, std::optional<DiaryPage> page) {
        detail::control_menu.publish_diary(ticket, std::move(page));
    }

    // Game thread: publish what is now in force, plus one line explaining the
    // last selection. This is what clears the menu's pending echo, so call it
    // whether the selection was applied or refused.
    static void publish_status(std::string mode, std::string model, std::string status, std::string audience = {}) {
        detail::control_menu.publish_status(std::move(mode), std::move(model), std::move(status), std::move(audience));
    }

    // Game thread: the server's named chat modes and the selected key; an empty list hides the menu row.
    static void publish_model_modes(std::string selected, std::vector<detail::ControlMenuBridge::ModelModeOption> options) {
        detail::control_menu.publish_model_modes(std::move(selected), std::move(options));
    }

    // Game thread: the location export's progress line, kept apart from the status line.
    static void publish_locations(std::string line, bool running) {
        detail::control_menu.publish_locations(std::move(line), running);
    }

    // Game thread: drop the menu and everything queued for a session that is
    // going away. The framework flag is cleared first and on its own, so no SYNTH
    // lock is ever held across a call the framework acts on.
    static void invalidate() {
#if SYNTH_HAS_MENU_FRAMEWORK
        auto* window = detail::control_menu_window.load(std::memory_order_acquire);
        if (window != nullptr) window->IsOpen.store(false);
#endif
        detail::control_menu.invalidate();
    }

    // Game thread, lock-free: whether the menu is up right now, for pausing on
    // it. Reads SYNTH's own cached flag rather than the framework's window, so it
    // costs one relaxed load and touches no renderer-owned state. Unconditional:
    // without the framework nothing ever opens a draft, so it is permanently
    // false.
    [[nodiscard]] static bool is_open() noexcept {
        return detail::control_menu.is_open();
    }
};

}  // namespace synth::ui
