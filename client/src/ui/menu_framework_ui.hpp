#pragma once
#include "ui/narrator_transcript.hpp"
#include "ui/hud_layout.hpp"

// SYNTH's native F4SE Menu Framework surface.
//
// SYNTH registers its own pages and hotkeys through the framework's official
// consumer API (DCCStudios/F4SEMenuFramework `resources/F4SEMenuFramework.h`).
// It ships no MCM JSON, so it never appears under "MCM Mod Configs (Legacy)".
//
// Threading. Framework render callbacks run on the renderer's present thread,
// never on the game thread, so this adapter touches no `RE::*` object and no
// live session. The game thread publishes an immutable configuration snapshot;
// the render thread only reads that snapshot and appends keyed INI writes.
//
// Persistence. Edits are written to `Data/F4SE/Plugins/SYNTH_custom.ini` and
// then read back through the plugin's normal configuration reload, so the INI
// chain stays the one authoritative settings source. A hotkey selected on
// SYNTH's page is checked and mirrored into the framework registry during that
// explicit edit only; the render lifecycle never polls or reconciles bindings.
//
// Hotkey registry ownership. That registry is framework-owned and not
// internally synchronized. Registration happens during F4SE kPostLoad, and a
// binding is queried or changed only inside the framework-rendered Controls page
// as a direct result of a selection. Neither the gameplay pump nor the
// per-frame render lifecycle walks the registry.
//
// Framework state ownership generally. The same applies to every framework
// entry point, not just the hotkey registry: each one resolves and caches a
// framework export behind a function-local static and then reads state the
// renderer owns. So the gameplay thread makes no framework call at all. Where
// it needs an answer from the framework - today that is only whether a window
// is capturing input - the render thread republishes it into a SYNTH-owned
// atomic on `kBeforeRender` and the gameplay thread reads the atomic. Those
// answers therefore lag by at most one rendered frame, which is the same
// resolution the polled hotkeys already run at.
//
// Gestures. The framework dispatches a hotkey once per physical press. SYNTH
// needs held and tap/double-tap/hold gestures, so it keeps polling key state
// itself from SYNTH's authoritative configuration. The registered framework
// entries provide conflict awareness; their callbacks are intentionally inert.
// The chatbox is the one exception: opening a window is a plain one-shot press,
// so its callback opens the window directly while the polled route stays in
// place unchanged.
//
// Chatbox. SYNTH's first framework window, for text input. Window creation is
// deferred to the framework's first render lifecycle event: adding a consumer
// window from F4SE kPostLoad can stall this framework build while its renderer
// is still initializing. The game thread asks for the window and consumes the
// submitted message; the render thread owns the edit buffer and never reads
// back. SYNTH owns only its own windows: it never opens or closes the
// framework's own main menu.
//
// Control menu. SYNTH's second and last framework window lives in
// `ui/control_menu.hpp`, built the same way and for the same reasons. This file
// keeps the one lifecycle listener and drives that window's deferred creation
// from it, so both windows are created on the thread that owns the framework's
// window registry and SYNTH still registers exactly one listener.
//
// The window carries one other control the game thread acts on: Stop, which
// asks for the reply currently being spoken to end. It travels the same bridge
// as a message and under the same generation rules, so a stop the player
// pressed cannot outlive the session it was pressed in. Opening and closing the
// window queues nothing by itself - only Send and Stop do.

#include "core/config.hpp"
#include "core/DefaultIni.h"
#include "integration/prompt_target.hpp"
#include "ui/control_menu.hpp"
#include "ui/trade_prompt.hpp"
#include "ui/confirm_prompt.hpp"
#include "ui/settings_catalog.hpp"
#include "features/chat/ChatPanel.h"

#if defined(SYNTH_WITH_F4SE) && defined(__has_include)
#  if __has_include("F4SEMenuFramework.h")
#    define SYNTH_HAS_MENU_FRAMEWORK 1
#  endif
#endif
#ifndef SYNTH_HAS_MENU_FRAMEWORK
#  define SYNTH_HAS_MENU_FRAMEWORK 0
#endif

#include <atomic>
#include <cctype>
#include <cstddef>
#include <cstdint>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <utility>
#include <vector>

#if SYNTH_HAS_MENU_FRAMEWORK
#include "fallout/native_microphone.hpp"
#include "ui/settings_store.hpp"
#include "ui/theme_colour.hpp"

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

#include <algorithm>
#include <array>
#include <cmath>
#include <cstring>
#include <map>
#include <vector>
#endif

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
#include "fallout/flat/prisma_settings_host.hpp"
#include "fallout/flat/flat_menu_hud.hpp"
#include "fallout/flat/prisma_settings_store.hpp"
#endif

namespace synth::ui {

using ConfigSnapshot = std::shared_ptr<const config::Config>;

struct ChatboxSubmission final {
    std::string text;
    std::optional<integration::PromptTarget> target;
    std::uint64_t draft_revision{};
};

// What the Status page has asked the game thread to do about voice imports. The
// render thread only ever names one of these; every filesystem, network and
// game step the request implies belongs to the thread that takes it.
enum class VoiceAction : unsigned char {
    none,
    import_all,
    cancel,
};

namespace detail {

// Why a submitted draft was, or was not, handed to the game thread. The render
// thread turns this into the line it shows the player.
enum class ChatboxSubmit : unsigned char {
    accepted,
    empty,     // nothing but whitespace
    too_long,  // beyond the transport's character bound
    busy,      // the previous message has not been read yet
    stale,     // the draft was closed or its session retired
};

// Engine-free hand-off between the framework render thread, which owns the edit
// buffer, and the game thread, which owns everything that can act on a message.
// It holds no `RE::*` object, no F4SE handle and no session, so both sides can
// touch it without either reaching into the other's world - and so it compiles
// and is testable with neither the framework nor the game present.
class ChatboxBridge final {
public:
    // The same 1-4096 character window `PluginSession::submit_text` enforces, so
    // the UI can never build a message the transport would reject.
    static constexpr std::size_t message_limit = 4096;
    static constexpr std::size_t target_limit = 16;

    // A draft receipt is copied atomically with its target, never read separately.
    struct Draft final {
        std::uint64_t revision{};
        std::optional<integration::PromptTarget> target;
        std::vector<integration::PromptTarget> targets;
    };

    bool request_open(std::optional<integration::PromptTarget> target = {},std::vector<integration::PromptTarget> targets = {}) {
        std::scoped_lock lock{mutex_};
        if (open_pending_ || draft_ || message_) return false;
        if (target && target->session.is_cancelled()) return false;
        if(targets.size()>target_limit||(!targets.empty()&&(!target||!valid_target(*target))))return false;
        for(std::size_t index=0;index<targets.size();++index) {
            const auto& choice=targets[index];
            if(!valid_target(choice)||!choice.manual_chat||!choice.nearby_conversation||
                choice.session.generation()!=target->session.generation()||choice.playthrough_id!=target->playthrough_id)return false;
            for(std::size_t previous=0;previous<index;++previous)if(same_identity(choice,targets[previous]))return false;
        }
        draft_ = Draft{++revision_, std::move(target),std::move(targets)};
        open_pending_ = true;
        refresh_open_locked();
        return true;
    }

    // Render thread: one receipt per accepted open request.
    [[nodiscard]] std::optional<Draft> consume_open_request() {
        std::scoped_lock lock{mutex_};
        if (!open_pending_) return {};
        open_pending_ = false;
        return draft_;
    }

    // The renderer can choose only an index in the game thread's copied list.
    // Selection replaces the receipt, so a stale Send/Stop cannot use a new target.
    [[nodiscard]] std::optional<Draft> choose_target(std::size_t index,std::uint64_t revision) {
        std::scoped_lock lock{mutex_};
        if(!draft_||draft_->revision!=revision||index>=draft_->targets.size()||
            !draft_->target||draft_->target->session.is_cancelled()||draft_->targets[index].session.is_cancelled())return {};
        draft_->target=draft_->targets[index];draft_->revision=++revision_;
        refresh_open_locked();return draft_;
    }

    // Render thread: offer the game thread one message. A second draft is
    // refused while the first is still unread rather than overwriting it, so a
    // slow consumer can lose neither message nor gain a duplicate.
    [[nodiscard]] ChatboxSubmit submit(std::string text, std::uint64_t revision) {
        auto trimmed = trim(std::move(text));
        if (trimmed.empty()) return ChatboxSubmit::empty;
        if (trimmed.size() > message_limit) return ChatboxSubmit::too_long;
        std::scoped_lock lock{mutex_};
        if (message_) return ChatboxSubmit::busy;
        if (!draft_ || draft_->revision != revision ||
            (draft_->target && draft_->target->session.is_cancelled())) return ChatboxSubmit::stale;
        message_ = ChatboxSubmission{std::move(trimmed), std::move(draft_->target),draft_->revision};
        draft_.reset();
        refresh_open_locked();
        return ChatboxSubmit::accepted;
    }

    // Render thread: the player pressed Stop. Bound to the receipt that drew the
    // button, so a renderer holding an obsolete one cannot stop the dialogue a
    // replacement draft belongs to, and a draft whose session has already been
    // retired can stop nothing at all. Stop is deliberately independent of the
    // draft: it neither submits nor discards what has been typed, and it does
    // not close the window.
    bool request_stop(std::uint64_t revision) {
        std::scoped_lock lock{mutex_};
        if (!draft_ || draft_->revision != revision) return false;
        if (draft_->target && draft_->target->session.is_cancelled()) return false;
        stop_pending_ = true;
        return true;
    }

    [[nodiscard]] bool has_stop_request() const {
        std::scoped_lock lock{mutex_};
        return stop_pending_;
    }

    // Game thread: take the pending stop exactly once. False on every pump but
    // the one that follows a press.
    [[nodiscard]] bool take_stop_request() {
        std::scoped_lock lock{mutex_};
        return std::exchange(stop_pending_, false);
    }

    [[nodiscard]] bool has_message() const noexcept {
        std::scoped_lock lock{mutex_};
        return message_.has_value();
    }

    [[nodiscard]] bool has_draft() const {
        std::scoped_lock lock{mutex_};
        return refresh_open_locked();
    }

    // Game thread, lock-free: whether the player is composing right now. A
    // cached mirror of `has_draft()`, not a framework or ImGui read, so the
    // gameplay pump can pause on it without touching renderer-owned state.
    // Written at every state change and refreshed again by `has_draft()`, which
    // the render lifecycle evaluates once a frame, so an answer is never more
    // than one rendered frame behind a session retirement - the same resolution
    // `framework_input_captured` already publishes at.
    [[nodiscard]] bool is_open() const noexcept {
        return open_.load(std::memory_order_relaxed);
    }

    // Game thread: take the pending message exactly once.
    [[nodiscard]] std::optional<std::string> take_message() {
        std::scoped_lock lock{mutex_};
        if (!message_ || message_->target) return {};
        auto result = std::move(message_->text);
        message_.reset();
        return result;
    }

    [[nodiscard]] std::optional<ChatboxSubmission> take_submission() {
        std::scoped_lock lock{mutex_};
        return std::exchange(message_, std::nullopt);
    }

    // A renderer holding an obsolete receipt cannot cancel a replacement draft or a sent message.
    void cancel(std::uint64_t revision) {
        std::scoped_lock lock{mutex_};
        if (draft_ && draft_->revision == revision) {
            draft_.reset();
            open_pending_ = false;
            refresh_open_locked();
        }
        // A pending stop deliberately survives: closing the window is not a way
        // to take back a Stop the player already pressed, and conversely merely
        // opening and closing the window never queues one.
    }

    // Drop every queued request and message. Used when the session the message
    // was meant for is gone, so nothing survives into the next one.
    void discard() {
        std::scoped_lock lock{mutex_};
        open_pending_ = false;
        draft_.reset();
        message_.reset();
        // The stop goes with the session it was pressed in. Bumping the
        // revision alongside it means a renderer still holding the old receipt
        // cannot queue a replacement stop against whatever comes next either.
        stop_pending_ = false;
        ++revision_;
        refresh_open_locked();
    }

private:
    [[nodiscard]] static bool same_identity(const integration::PromptTarget& a,const integration::PromptTarget& b) noexcept {
        return a.form_id==b.form_id&&a.origin_plugin==b.origin_plugin&&a.playthrough_id==b.playthrough_id;
    }
    [[nodiscard]] static bool valid_target(const integration::PromptTarget& target) noexcept {
        return !target.session.is_cancelled()&&target.session.generation().valid()&&target.form_id&&target.form_id!=0x14&&
            target.base_form_id&&!target.origin_plugin.empty()&&!target.base_origin_plugin.empty()&&
            !target.playthrough_id.empty()&&!target.display_name.empty();
    }
    // Caller holds `mutex_`. Publishes and returns the same answer, so the
    // lock-free `is_open()` can never disagree with `has_draft()` by more than
    // the frame in which the session was retired.
    bool refresh_open_locked() const noexcept {
        const auto open = draft_.has_value() &&
                          (!draft_->target || !draft_->target->session.is_cancelled());
        open_.store(open, std::memory_order_relaxed);
        return open;
    }

    [[nodiscard]] static std::string trim(std::string text) {
        const auto blank = [](char character) {
            return std::isspace(static_cast<unsigned char>(character)) != 0;
        };
        while (!text.empty() && blank(text.back())) text.pop_back();
        std::size_t begin = 0;
        while (begin < text.size() && blank(text[begin])) ++begin;
        text.erase(0, begin);
        return text;
    }

    mutable std::mutex mutex_;
    std::optional<ChatboxSubmission> message_;
    std::optional<Draft> draft_;
    std::uint64_t revision_{};
    bool open_pending_{};
    bool stop_pending_{};
    mutable std::atomic<bool> open_{false};
};

inline ChatboxBridge chatbox{};

// Engine-free hand-off for the Status page's voice-import controls, built like
// `ChatboxBridge`: no `RE::*` object, no F4SE handle and no session, so flat and
// VR share it and it compiles with neither the framework nor the game present.
//
// The request travels render thread -> game thread as a single atomic, and the
// status line travels back under a mutex. The render thread only ever takes a
// copy of that line, so no SYNTH lock is held while ImGui draws.
class VoiceImportBridge final {
public:
    // A status line is a caption, not a log: bound it so a runaway publisher
    // cannot grow the string the render thread copies every frame.
    static constexpr std::size_t status_limit = 240;

    // Render thread: name the action the game thread should take. A newer
    // request replaces an unread one, so pressing Cancel after Send All cancels
    // rather than queueing both.
    [[nodiscard]] bool request(VoiceAction action, std::uint64_t ticket) noexcept {
        if (ticket == 0 || (ticket & 4) == 0 ||
            (action != VoiceAction::import_all && action != VoiceAction::cancel)) return false;
        auto observed = state_.load(std::memory_order_acquire);
        while ((observed & ~std::uint64_t{3}) == ticket) {
            const auto next = ticket | static_cast<std::uint64_t>(action);
            if (state_.compare_exchange_weak(observed,next,std::memory_order_acq_rel)) return true;
        }
        return false;
    }

    // A rendered frame retains this revision; retirement cannot authorize its buttons in a new session.
    [[nodiscard]] std::uint64_t ticket() const noexcept {
        const auto value = state_.load(std::memory_order_acquire);
        return (value & 4) != 0 ? value & ~std::uint64_t{3} : 0;
    }

    // Game thread: changing session availability advances the revision and drops unread actions atomically.
    void set_available(bool available) noexcept {
        auto observed = state_.load(std::memory_order_acquire);
        for (;;) {
            if (((observed & 4) != 0) == available) return;
            const auto next = ((observed & ~std::uint64_t{7}) + 8) | (available ? 4 : 0);
            if (state_.compare_exchange_weak(observed,next,std::memory_order_acq_rel)) return;
        }
    }

    // Game thread: take the pending action exactly once. Returns `none` on every
    // pump but the one that follows a press.
    [[nodiscard]] VoiceAction take() noexcept {
        const auto value = state_.fetch_and(~std::uint64_t{3},std::memory_order_acq_rel);
        return (value & 4) != 0 ? static_cast<VoiceAction>(value & 3) : VoiceAction::none;
    }

    // Game thread: publish one line of progress for the page to show.
    void publish_status(std::string status) {
        if (status.size() > status_limit) {
            auto cut = status_limit;
            // Never split a UTF-8 sequence: step back off any continuation byte.
            while (cut > 0 && (static_cast<unsigned char>(status[cut]) & 0xC0U) == 0x80U) --cut;
            status.resize(cut);
        }
        std::scoped_lock lock{mutex_};
        status_ = std::move(status);
    }

    // Render thread: a copy of the last published line, empty until there is one.
    [[nodiscard]] std::string status() const {
        std::scoped_lock lock{mutex_};
        return status_;
    }

private:
    mutable std::mutex mutex_;
    std::string status_;
    // Low two bits: action; bit two: availability; remaining bits: session revision.
    std::atomic<std::uint64_t> state_{};
};

inline VoiceImportBridge voice_import{};

}  // namespace detail

#if SYNTH_HAS_MENU_FRAMEWORK

namespace detail {

// Published by the game thread when a session is created, reloaded or dropped.
inline std::atomic<ConfigSnapshot> published_configuration{};

// The framework's input-capture answer, republished by the render thread on
// every `kBeforeRender` so the gameplay pump never has to ask the framework
// itself. Relaxed on both sides: this gates nothing but SYNTH's own polled
// hotkeys, and neither thread reads anything else through it.
//
// It stays false while the framework is absent, because the lifecycle listener
// that writes it is only registered once the framework is installed - the same
// answer the direct call gave.
inline std::atomic<bool> framework_input_captured{false};

// Values the player has changed in the UI but that the authoritative reload has
// not surfaced yet. Purely a transient echo of an in-flight write: an entry is
// dropped as soon as the published configuration agrees with it, so this never
// becomes a parallel settings store.
inline std::mutex edit_mutex;
inline std::map<std::string, double> pending_edits;
inline std::optional<std::string> pending_microphone;
inline std::string last_write_error;

[[nodiscard]] inline std::string edit_key(const Setting& setting) {
    return std::string{setting.section} + "." + std::string{setting.key};
}

[[nodiscard]] inline std::string widget_id(const Setting& setting) {
    return std::string{setting.label} + "##SYNTH." + edit_key(setting);
}

[[nodiscard]] inline bool matches(const Setting& setting, double left, double right) {
    return setting.kind == SettingKind::decimal ? std::fabs(left - right) < 1e-6
                                                : left == right;
}

// Snaps to the same discrete steps the previous settings surface exposed, so a
// continuous ImGui slider cannot persist an off-step value.
[[nodiscard]] inline double snap(const Setting& setting, double value) {
    if (setting.step <= 0.0) return value;
    const auto steps = std::round((value - setting.minimum) / setting.step);
    const auto snapped = setting.minimum + steps * setting.step;
    return std::clamp(snapped, setting.minimum, setting.maximum);
}

inline void note_pending(const Setting& setting, double value) {
    std::scoped_lock lock{edit_mutex};
    pending_edits[edit_key(setting)] = value;
}

inline bool commit(const Setting& setting, double value, bool slider_preview = false) {
    const auto identifier = edit_key(setting);
    if (write_setting(setting, value)) {
        std::scoped_lock lock{edit_mutex};
        last_write_error.clear();
        return true;
    }
    std::scoped_lock lock{edit_mutex};
    // Only a drag echoes an unsaved value. A failed reset must leave an earlier successful edit visible.
    if (slider_preview) pending_edits.erase(identifier);
    last_write_error = "SYNTH could not write " + identifier + " to SYNTH_custom.ini";
    return false;
}

// Returns the value to show: the authoritative one, unless an edit is still in
// flight toward the INI.
[[nodiscard]] inline double displayed(const Setting& setting, double authoritative) {
    const auto identifier = edit_key(setting);
    std::scoped_lock lock{edit_mutex};
    const auto entry = pending_edits.find(identifier);
    if (entry == pending_edits.end()) return authoritative;
    if (matches(setting, entry->second, authoritative)) {
        pending_edits.erase(entry);
        return authoritative;
    }
    return entry->second;
}

inline void describe(const Setting& setting) {
    if (setting.help == nullptr || *setting.help == '\0') return;
    if (ImGuiMCP::IsItemHovered()) {
        ImGuiMCP::SetTooltip("%s", setting.help);
    }
}

#if F4SEMENUFRAMEWORK_HAS_DIK
struct KeyOption final {
    const char* name;
    unsigned int code;
};

// Built from the framework's own canonical DIK table so SYNTH and the framework
// can never disagree about a code or its display name. Mouse and other codes
// above 255 are excluded: SYNTH persists scan codes as 0-255.
[[nodiscard]] inline const std::vector<KeyOption>& key_options() {
    static const std::vector<KeyOption> options = [] {
        std::vector<KeyOption> result;
#define SYNTH_DIK_ENTRY(ident, name, code) result.push_back(KeyOption{name, (code)});
        F4SEMF_DIK_LIST(SYNTH_DIK_ENTRY)
#undef SYNTH_DIK_ENTRY
        std::erase_if(result, [](const KeyOption& option) { return option.code > 255; });
        return result;
    }();
    return options;
}

[[nodiscard]] inline const char* key_name(unsigned int code) {
    for (const auto& option : key_options()) {
        if (option.code == code) return option.name;
    }
    return "UNKNOWN";
}
#endif

[[nodiscard]] inline const HotkeyBinding* binding_for(std::string_view key) {
    for (const auto& binding : hotkey_bindings) {
        if (binding.key == key) return &binding;
    }
    return nullptr;
}

// Render-thread UI action only: keep the framework registry and SYNTH's
// authoritative INI aligned without any lifecycle-time registry polling.
inline void commit_hotkey_selection(const Setting& setting, const HotkeyBinding& binding,
                                    unsigned int previous, unsigned int selected) {
    if (selected == previous) return;
    if (selected != 0 &&
        F4SEMenuFramework::Hotkeys::HasConflict(selected, binding.framework_id)) {
        std::scoped_lock lock{edit_mutex};
        last_write_error = std::string{setting.label} +
                           " was not changed because that key is already in use.";
        return;
    }

    F4SEMenuFramework::Hotkeys::SetBinding(binding.framework_id, selected);
    if (F4SEMenuFramework::Hotkeys::GetBinding(binding.framework_id) != selected) {
        std::scoped_lock lock{edit_mutex};
        last_write_error = std::string{setting.label} +
                           " was not changed because the menu framework rejected it.";
        return;
    }

    if (commit(setting, selected)) {
        note_pending(setting, selected);
    } else {
        F4SEMenuFramework::Hotkeys::SetBinding(binding.framework_id, previous);
    }
}

inline void draw_keybind(const Setting& setting, double authoritative, const config::Config* defaults) {
    const auto* binding = binding_for(setting.key);
    if (binding == nullptr) return;
    if (defaults) {
        commit_hotkey_selection(setting, *binding, static_cast<unsigned int>(displayed(setting, authoritative)),
                                static_cast<unsigned int>(current_value(*defaults, setting)));
    }
    const auto code = static_cast<unsigned int>(displayed(setting, authoritative));
    const auto identifier = widget_id(setting);

#if F4SEMENUFRAMEWORK_HAS_DIK
    if (ImGuiMCP::BeginCombo(identifier.c_str(), key_name(code))) {
        for (const auto& option : key_options()) {
            const auto selected = option.code == code;
            if (ImGuiMCP::Selectable(option.name, selected)) {
                commit_hotkey_selection(setting, *binding, code, option.code);
            }
            if (selected) ImGuiMCP::SetItemDefaultFocus();
        }
        ImGuiMCP::EndCombo();
    }
    describe(setting);
#else
    auto value = static_cast<int>(code);
    if (ImGuiMCP::SliderInt(identifier.c_str(), &value, 0, 255)) {
        commit_hotkey_selection(setting, *binding, code, static_cast<unsigned int>(value));
    }
    describe(setting);
#endif
}

// Connected recording devices, read when the picker opens and kept for showing the saved device's name.
inline std::vector<input::MicrophoneDevice> microphone_choices;
inline bool microphone_choices_fresh{};

// Microphone picker: Windows Default plus every connected recording device. The saved value is the
// device's Windows endpoint ID; a saved device that is not connected stays selected and is named so.
inline void draw_microphone(const Setting& setting, const config::Config& configuration, const config::Config* defaults) {
    auto saved = configuration.audio.microphone_device;
    {
        std::scoped_lock lock{edit_mutex};
        if (pending_microphone == saved) pending_microphone.reset();
        if (pending_microphone) saved = *pending_microphone;
    }
    const auto choose = [&setting, &saved](const std::string& id) {
        if (id == saved) return;
        const auto written = write_setting(setting.section, setting.key, id);
        std::scoped_lock lock{edit_mutex};
        if (written) {
            pending_microphone = id;
            saved = id;
            last_write_error.clear();
        } else last_write_error = "SYNTH could not write " + edit_key(setting) + " to SYNTH_custom.ini";
    };
    if (defaults) choose(defaults->audio.microphone_device);
    std::string shown = saved.empty() ? "Windows Default" : "Saved microphone (not connected)";
    for (const auto& device : microphone_choices) {
        if (!saved.empty() && device.id == saved) shown = device.name.empty() ? device.id : device.name;
    }
    const auto identifier = widget_id(setting);
    if (ImGuiMCP::BeginCombo(identifier.c_str(), shown.c_str())) {
        // Read the device list once per opening, never every frame.
        if (!microphone_choices_fresh) {
            microphone_choices = input::NativeMicrophone::devices();
            microphone_choices_fresh = true;
        }
        if (ImGuiMCP::Selectable("Windows Default", saved.empty())) choose({});
        for (const auto& device : microphone_choices) {
            const auto label = (device.name.empty() ? device.id : device.name) +
                (device.is_default ? " (Windows default)" : "") + "##" + device.id;
            if (ImGuiMCP::Selectable(label.c_str(), device.id == saved)) choose(device.id);
        }
        ImGuiMCP::EndCombo();
    } else {
        microphone_choices_fresh = false;
    }
    describe(setting);
}

inline void draw_setting(const Setting& setting, const config::Config& configuration) {
    switch (setting.kind) {
    case SettingKind::section:
        ImGuiMCP::Spacing();
        ImGuiMCP::SeparatorText(setting.label);
        return;
    case SettingKind::note:
        ImGuiMCP::TextDisabled("%s", setting.label);
        if (setting.help != nullptr && *setting.help != '\0') {
            if (ImGuiMCP::IsItemHovered()) ImGuiMCP::SetTooltip("%s", setting.help);
        }
        return;
    default:
        break;
    }

    // Read the shipped layer only on a click, falling back to built-in defaults on read-only installs.
    std::optional<config::Config> defaults;
    if (setting.kind != SettingKind::action) {
        if (ImGuiMCP::SmallButton(("Default##SYNTH.Default." + edit_key(setting)).c_str())) {
            const auto defaults_path = settings_override_path().parent_path() / "SYNTH.ini";
            std::error_code error;
            if (std::filesystem::is_regular_file(defaults_path, error) && !error) {
                try {
                    defaults = config::load(defaults_path);
                } catch (const std::exception&) {
                }
            }
            if (!defaults) {
                try {
                    config::Config fallback;
                    config::detail::merge_text(fallback, config::DefaultIni::text(), "built-in defaults");
                    config::detail::validate(fallback);
                    defaults = std::move(fallback);
                } catch (const std::exception&) {
                    std::scoped_lock lock{edit_mutex};
                    last_write_error = "SYNTH could not read defaults from SYNTH.ini";
                }
            }
        }
        if (ImGuiMCP::IsItemHovered()) ImGuiMCP::SetTooltip("Restore %s from SYNTH.ini", setting.label);
        ImGuiMCP::SameLine();
    }
    // Reserve room for the label after the control and the Default button before it.
    if (setting.kind != SettingKind::toggle && setting.kind != SettingKind::action) {
        ImGuiMCP::ImVec2 available{};
        ImGuiMCP::GetContentRegionAvail(&available);
        ImGuiMCP::SetNextItemWidth(available.x * 0.36f);
    }
    if (setting.kind == SettingKind::microphone) {
        draw_microphone(setting, configuration, defaults ? &*defaults : nullptr);
        return;
    }
    const auto authoritative = current_value(configuration, setting);
    if (setting.kind == SettingKind::keybind) {
        draw_keybind(setting, authoritative, defaults ? &*defaults : nullptr);
        return;
    }

    if (defaults) {
        const auto value = current_value(*defaults, setting);
        if (!matches(setting, displayed(setting, authoritative), value) && commit(setting, value))
            note_pending(setting, value);
    }
    const auto identifier = widget_id(setting);
    const auto shown = displayed(setting, authoritative);
    switch (setting.kind) {
    case SettingKind::toggle: {
        auto value = shown != 0.0;
        if (ImGuiMCP::Checkbox(identifier.c_str(), &value)) {
            if (commit(setting, value ? 1.0 : 0.0)) note_pending(setting, value ? 1.0 : 0.0);
        }
        describe(setting);
        break;
    }
    case SettingKind::action: {
        if (ImGuiMCP::Button(identifier.c_str())) {
            // The runtime observes the request on its next configuration
            // reload and re-arms the control, exactly as before.
            commit(setting, 1.0);
        }
        describe(setting);
        break;
    }
    case SettingKind::integer: {
        auto value = static_cast<int>(shown + 0.5);
        if (ImGuiMCP::SliderInt(identifier.c_str(), &value, static_cast<int>(setting.minimum),
                                static_cast<int>(setting.maximum))) {
            note_pending(setting, snap(setting, value));
        }
        describe(setting);
        if (!defaults && ImGuiMCP::IsItemDeactivatedAfterEdit()) commit(setting, snap(setting, value), true);
        break;
    }
    case SettingKind::choice: {
        const auto index = static_cast<std::size_t>(shown + 0.5);
        if (ImGuiMCP::BeginCombo(identifier.c_str(), index < setting.options.size() ? setting.options[index] : "")) {
            for (std::size_t option = 0; option < setting.options.size(); ++option) {
                if (ImGuiMCP::Selectable(setting.options[option], option == index) && option != index &&
                    commit(setting, static_cast<double>(option)))
                    note_pending(setting, static_cast<double>(option));
            }
            ImGuiMCP::EndCombo();
        }
        describe(setting);
        break;
    }
    case SettingKind::decimal: {
        auto value = static_cast<float>(shown);
        if (ImGuiMCP::SliderFloat(identifier.c_str(), &value, static_cast<float>(setting.minimum),
                                  static_cast<float>(setting.maximum), "%.1f")) {
            note_pending(setting, snap(setting, value));
        }
        describe(setting);
        if (!defaults && ImGuiMCP::IsItemDeactivatedAfterEdit()) commit(setting, snap(setting, value), true);
        break;
    }
    default:
        break;
    }
}

inline void draw_page(const Page& page) {
    const auto configuration = published_configuration.load();
    if (!configuration) {
        ImGuiMCP::TextWrapped(
            "SYNTH has not loaded its configuration yet. Load a save or start a new game, then "
            "reopen this page. Every setting also remains editable in "
            "Data/F4SE/Plugins/SYNTH_custom.ini.");
        return;
    }
    {
        std::scoped_lock lock{edit_mutex};
        if (!last_write_error.empty()) {
            ImGuiMCP::TextColored(ImGuiMCP::ImVec4{1.0f, 0.45f, 0.35f, 1.0f}, "%s",
                                  last_write_error.c_str());
        }
    }
    const auto draw_rows = [&](std::span<const Setting> rows) {
        for (const auto& setting : rows) {
#if defined(SYNTH_WITH_F4SEVR)
            if (setting.section == "PipVision" && setting.key == "AutoPortraits") continue;
            if (setting.section == "Menu" && setting.key == "ThemeColour") continue;
#endif
#if !defined(SYNTH_PRISMA_F4) || defined(SYNTH_WITH_F4SEVR)
            if (setting.section == "Menu" && (setting.key == "UiScale" || setting.key == "RecentContext" || setting.key == "ShowInfoHud")) continue;
#endif
            ImGuiMCP::PushID(setting.label);
            try {
                draw_setting(setting, *configuration);
            } catch (const std::exception&) {
                // A catalog row with no configuration backing must not take down the
                // renderer; skip it and keep the rest of the page usable.
                ImGuiMCP::TextDisabled("%s (unavailable)", setting.label);
            }
            ImGuiMCP::PopID();
        }
    };

    // Stack both sections in the parent on narrow panels or with large framework text.
    ImGuiMCP::ImVec2 area{};
    ImGuiMCP::GetContentRegionAvail(&area);
    const auto line = ImGuiMCP::GetTextLineHeightWithSpacing();
    if (!page.right_heading.empty() && area.x >= 58.0f * line && area.y >= 8.0f * line) {
        for (std::size_t i = 0; i < page.settings.size(); ++i) {
            const auto& row = page.settings[i];
            if (row.kind != SettingKind::section || row.label != page.right_heading) continue;
            ImGuiMCP::PushID(page.title);
            if (ImGuiMCP::BeginChild("Left", ImGuiMCP::ImVec2{(area.x - line) * 0.5f, 0.0f}))
                draw_rows(page.settings.first(i));
            ImGuiMCP::EndChild();
            ImGuiMCP::SameLine();
            if (ImGuiMCP::BeginChild("Right", ImGuiMCP::ImVec2{0.0f, 0.0f}))
                draw_rows(page.settings.subspan(i));
            ImGuiMCP::EndChild();
            ImGuiMCP::PopID();
            return;
        }
    }
    draw_rows(page.settings);
}

// The Status page's voice-import controls. Render thread only, and deliberately
// the cheapest possible callback: each button stores one action on the bridge
// and the status line is a copy of what the game thread last published. Nothing
// here opens a file, sends a request, touches a `RE::*` object or writes the
// INI, so a press costs the renderer nothing beyond an atomic store.
inline void draw_voice_import_controls() {
    const auto ticket = voice_import.ticket();
    const auto status = voice_import.status();
    const char* message = status.empty() ? "Import idle." : status.c_str();
    const char* send = "Send All Voice Samples###SYNTH.Voice.ImportAll";
    constexpr auto cancel = "Cancel##SYNTH.Voice.Cancel";
    ImGuiMCP::Spacing();
    ImGuiMCP::ImVec2 area{}, origin{}, screen{}, title{}, primary{}, secondary{}, readback{};
    ImGuiMCP::GetContentRegionAvail(&area);
    ImGuiMCP::GetCursorPos(&origin);
    ImGuiMCP::GetCursorScreenPos(&screen);
    const float scale = std::max(1.0f, ImGuiMCP::GetFontSize() / 16.0f);
    const float inset = std::min(11.0f * scale, std::max(0.0f, area.x * 0.05f));
    const float left = origin.x + inset;
    const float inner = std::max(1.0f, area.x - 2.0f * inset);
    const float gap = (area.x <= 630.0f * scale ? 6.0f : 14.0f) * scale;

    // Both actions stay available. Fit the real labels before sharing a row with the readback.
    ImGuiMCP::CalcTextSize(&primary, send, nullptr, true, -1.0f);
    ImGuiMCP::CalcTextSize(&secondary, cancel, nullptr, true, -1.0f);
    const float primary_width = std::max(106.0f * scale, primary.x + 28.0f * scale);
    const float secondary_width = std::max(106.0f * scale, secondary.x + 28.0f * scale);
    const float actions = primary_width + gap + secondary_width;
    const bool stack = inner < actions;
    if (inner < primary.x + 8.0f * scale) {
        send = "Send All\nVoice Samples###SYNTH.Voice.ImportAll";
        ImGuiMCP::CalcTextSize(&primary, send, nullptr, true, -1.0f);
    }
    const float send_width = stack ? inner : primary_width;
    const float cancel_width = stack ? inner : secondary_width;
    const float height = std::max(48.0f * scale, primary.y + 12.0f * scale);
    ImGuiMCP::CalcTextSize(&title, "Import Game Voices", nullptr, false, inner);
    const float columns = inner - actions - 2.0f * gap;
    const float title_width = std::max({125.0f * scale, title.x, columns / 3.0f});
    const bool wide = area.x > 630.0f * scale && columns >= title_width + 125.0f * scale;
    const float wrap = wide ? columns - title_width : inner;
    ImGuiMCP::CalcTextSize(&readback, message, nullptr, false, wrap);
    const float row = wide ? std::max({height, title.y, readback.y}) : title.y + gap + readback.y;
    const float top = origin.y + inset;
    const float buttons_y = top + (wide ? (row - height) * 0.5f : row + gap);
    const float bottom = wide ? top + row : buttons_y + height + (stack ? height + gap : 0.0f);

    // The Theme Colour (Pip-Boy green by default) at full strength for headings, dimmer for readback.
    [[maybe_unused]] const auto [hue_r, hue_g, hue_b, hue_a] = theme::colour(1.0f);
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_Text, ImGuiMCP::ImVec4{hue_r, hue_g, hue_b, 1.0f});
    ImGuiMCP::SetCursorPos(ImGuiMCP::ImVec2{left, top + (wide ? (row - title.y) * 0.5f : 0.0f)});
    ImGuiMCP::PushTextWrapPos(left + inner);
    ImGuiMCP::TextUnformatted("Import Game Voices");
    ImGuiMCP::PopTextWrapPos();
    ImGuiMCP::PopStyleColor();

    const float message_x = wide ? left + title_width + gap : left;
    ImGuiMCP::SetCursorPos(ImGuiMCP::ImVec2{message_x, top + (wide ? (row - readback.y) * 0.5f : title.y + gap)});
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_Text, ImGuiMCP::ImVec4{hue_r, hue_g, hue_b, 0.72f});
    ImGuiMCP::PushTextWrapPos(message_x + wrap);
    ImGuiMCP::TextUnformatted(message);
    ImGuiMCP::PopTextWrapPos();
    ImGuiMCP::PopStyleColor();

    ImGuiMCP::SetCursorPos(ImGuiMCP::ImVec2{wide ? left + inner - actions : left, buttons_y});
    ImGuiMCP::PushStyleVar(ImGuiMCP::ImGuiStyleVar_FramePadding, ImGuiMCP::ImVec2{4.0f, 4.0f});
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_Text, ImGuiMCP::ImVec4{hue_r, hue_g, hue_b, 1.0f});
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_Button, ImGuiMCP::ImVec4{hue_r, hue_g, hue_b, 0.10f});
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_ButtonHovered, ImGuiMCP::ImVec4{hue_r, hue_g, hue_b, 0.32f});
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_ButtonActive, ImGuiMCP::ImVec4{hue_r, hue_g, hue_b, 0.50f});
    if (ImGuiMCP::Button(send, ImGuiMCP::ImVec2{send_width, height})) {
        (void)voice_import.request(VoiceAction::import_all,ticket);
    }
    if (ImGuiMCP::IsItemHovered()) {
        ImGuiMCP::SetTooltip(
            "Finds one sample per supported voice in active game files and imports missing samples "
            "in the background. Existing samples are kept. Preview imported voices in TTS Studio.");
    }
    if (stack) ImGuiMCP::SetCursorPos(ImGuiMCP::ImVec2{left, buttons_y + height + gap});
    else ImGuiMCP::SameLine(0.0f, gap);
    if (ImGuiMCP::Button(cancel, ImGuiMCP::ImVec2{cancel_width, height})) {
        (void)voice_import.request(VoiceAction::cancel,ticket);
    }
    if (ImGuiMCP::IsItemHovered()) {
        ImGuiMCP::SetTooltip(
            "Stops an import that is still running. Samples already uploaded are kept.");
    }
    ImGuiMCP::PopStyleColor(4);
    ImGuiMCP::PopStyleVar();

    const float card_height = bottom + inset - origin.y;
    ImGuiMCP::ImDrawListManager::AddRect(ImGuiMCP::GetWindowDrawList(), screen,
        ImGuiMCP::ImVec2{screen.x + area.x, screen.y + card_height},
        ImGuiMCP::GetColorU32(ImGuiMCP::ImVec4{hue_r, hue_g, hue_b, 0.55f}), 0.0f, 0, 1.0f);
    ImGuiMCP::SetCursorPos(origin);
    ImGuiMCP::Dummy(ImGuiMCP::ImVec2{area.x, card_height});
}

inline void __stdcall render_controls() {
    // Keep the catalog in wire order. Only the framework's Controls page uses this layout.
    static constexpr auto layout = [] {
        const auto& [tools, start, saving, conflicts, chat, talk, halt, control, mute,
                     npc, activate, pip_vision, diary, cancel, resume, hud, item_npc] = hotkeys_page;
        return std::array{tools, start, saving, conflicts, control, chat, talk, mute, pip_vision,
                          halt, npc, activate, diary, cancel, resume, hud, item_npc};
    }();
    draw_page({pages[0].title, layout, pages[0].right_heading});
}
inline void __stdcall render_voice() { draw_page(pages[1]); }
inline void __stdcall render_dialogue() {
    // Group Combat below HUD without changing the serialized settings catalog.
    static constexpr auto layout = [] {
        const auto& [scenes, safety, timeout, hold, mute, cooldown,
                     combat, allow, cancel, barks, period, comments, orders, pipvision,
                     hud, subtitles, scale, recent, info_hud, theme, portraits, notice] = behavior_page;
        return std::array{scenes, safety, timeout, hold, mute, cooldown,
                          hud, subtitles, scale, recent, info_hud, theme, portraits, notice,
                          combat, allow, cancel, barks, period, comments, orders, pipvision};
    }();
    draw_page({pages[2].title, layout, pages[2].right_heading});
}
inline void __stdcall render_activation() { draw_page(pages[3]); }
inline void __stdcall render_world() { draw_page(pages[4]); }

// Keep the import queue and its progress available even before settings are published.
inline void __stdcall render_status() {
    const auto status = ChatPanel::get().status();
    ImGuiMCP::SeparatorText("Status When Opened");
    if (status.session) ImGuiMCP::TextWrapped("%s", ChatPanel::statusLine(status).c_str());
    else ImGuiMCP::TextDisabled("No active session.");
    draw_page(pages[5]);
    draw_voice_import_controls();
}

// SYNTH polls key state itself to preserve hold, tap and double-tap gestures,
// so the framework only needs a binding entry, not a dispatch target.
inline void __stdcall on_hotkey() {}

// ---------------------------------------------------------------- chatbox ---

// The one window SYNTH registers. Owned by the framework; SYNTH only flips the
// atomics on it and never touches the framework's own main menu.
//
// The pointer itself is atomic because the render thread is what publishes it -
// window creation is deferred to `kBeforeRender` - while the game thread and the
// framework's hotkey dispatch both read it. Release/acquire, so a reader that
// sees the pointer also sees the `WindowInterface` the framework built behind it.
inline std::atomic<F4SEMenuFramework::Model::WindowInterface*> chatbox_window{nullptr};
inline bool chatbox_window_requested = false;  // render thread only
inline std::int64_t chatbox_lifecycle_listener = -1;

// Render thread only, so it needs no lock: an extra byte holds the terminator
// for a full-length message.
inline std::array<char, ChatboxBridge::message_limit + 1> chatbox_buffer{};
inline bool chatbox_focus_pending = false;
inline const char* chatbox_status = nullptr;
inline std::optional<ChatboxBridge::Draft> chatbox_draft;

// In-game chat panel (P48), render thread only. The chatbox's History and Scene note tabs draw ChatPanel's copied view and
// queue the player's orders; the game thread and its network workers do the rest. One history read is asked per opened
// draft, which also brings the addressed NPC's mood for the Message tab.
inline std::uint64_t chat_panel_read_revision = 0;  // the draft revision whose history read was queued
inline std::uint64_t chat_delete_armed = 0;         // the line whose Delete was pressed once; a second press confirms
inline std::array<char, ChatPanel::NOTE_LIMIT * 4 + 1> chat_note_buffer{};

// No bridge lock is held while the framework's visibility flag is changed.
inline bool open_chatbox(std::optional<integration::PromptTarget> target = {},std::vector<integration::PromptTarget> targets = {}) {
    auto* window = chatbox_window.load(std::memory_order_acquire);
    if (window == nullptr) return false;
    if (!chatbox.request_open(std::move(target),std::move(targets))) return false;
    // The render lifecycle publishes visibility, so an older render close
    // cannot lose this request between the bridge and the framework flag.
    return true;
}

inline void clear_chatbox_draft() noexcept {
    chatbox_buffer[0] = '\0';
    chatbox_focus_pending = false;
    chatbox_status = nullptr;
    chat_delete_armed = 0;
}

// Render thread: one history read per opened draft.
inline void request_chat_panel_read() {
    if (chat_panel_read_revision != chatbox_draft->revision && ChatPanel::get().request(ChatPanel::Order::refresh))
        chat_panel_read_revision = chatbox_draft->revision;
}

// Render-thread display preferences only. Neither changes capture, history or the game subtitle setting.
inline bool recent_on_hud = false;

inline void draw_recent_context(const ChatPanel::Recent& lines, bool passive) {
    unsigned shown = 0;
    for (const auto& line : lines) {
        if (!line) break;
        ImGuiMCP::TextWrapped("%s%s%s%s", line->vanilla ? "[Vanilla] " : "", line->speaker.c_str(),
                              line->speaker.empty() ? "" : ": ", line->text.c_str());
        if (++shown == 3 && passive) break;
    }
    if (!shown) ImGuiMCP::TextDisabled("Nothing said yet.");
}

inline void draw_chat_shortcuts() {
    ImGuiMCP::TextWrapped("Enter sends. Ctrl+Enter starts a new line. Escape closes the chatbox.");
    if (!chatbox_draft->target || chatbox_draft->target->manual_chat) {
        ImGuiMCP::Separator();
        ImGuiMCP::TextWrapped("/narrator lists private controls. /narrator npcs returns to NPC chat.");
        ImGuiMCP::TextWrapped("In NPC chat, /talk <message> requests conversation only when supported.");
        ImGuiMCP::TextWrapped("/diary, /diary player and /diary narrator request diary entries.");
    }
    if (chatbox_draft->target) ImGuiMCP::TextWrapped("/share-note shares the last eligible note with the selected NPC.");
    ImGuiMCP::Separator();
    ImGuiMCP::TextDisabled("Gameplay keys outside chat. Change them under SYNTH > Hotkeys.");
    if (const auto config = published_configuration.load()) {
        for (const auto& setting : hotkeys_page) {
            if (setting.kind != SettingKind::keybind) continue;
            const auto code = static_cast<unsigned int>(current_value(*config, setting));
            if (!code) ImGuiMCP::TextDisabled("%s: unbound", setting.label);
#if F4SEMENUFRAMEWORK_HAS_DIK
            else ImGuiMCP::TextWrapped("%s: %s", setting.label, key_name(code));
#else
            else ImGuiMCP::TextWrapped("%s: scan code %u", setting.label, code);
#endif
        }
    } else ImGuiMCP::TextDisabled("Waiting for key bindings.");
}

// The History tab: the conversation with the server's current target, oldest first, Delete on the lines the server allows.
inline void draw_chat_history(const ChatPanel::View& view, float height) {
    auto& panel = ChatPanel::get();
    if (!view.history_loaded) {
        ImGuiMCP::TextDisabled("%s", view.pending ? "Loading the conversation..." : "The conversation could not be loaded.");
    } else if (view.history.target.empty()) {
        ImGuiMCP::TextDisabled("Talk to an NPC first; the conversation shows here.");
    } else {
        if (view.history.mood.empty() || view.history.mood == "default")
            ImGuiMCP::TextWrapped("Conversation with %s", view.history.target.c_str());
        else
            ImGuiMCP::TextWrapped("Conversation with %s (mood: %s)", view.history.target.c_str(), view.history.mood.c_str());
        if (ImGuiMCP::BeginChild("SYNTH.Chat.History", ImGuiMCP::ImVec2{0.0f, height}, ImGuiMCP::ImGuiChildFlags_Border)) {
            if (view.history.lines.empty()) ImGuiMCP::TextDisabled("Nothing has been said yet.");
            for (const auto& line : view.history.lines) {
                ImGuiMCP::PushID(static_cast<int>(line.id % 2147483647ULL));
                if (line.deletable) {
                    const auto armed = chat_delete_armed == line.id;
                    if (ImGuiMCP::SmallButton(armed ? "Confirm" : "Delete")) {
                        if (!armed) chat_delete_armed = line.id;
                        else if (panel.request(ChatPanel::Order::delete_line, line.id)) chat_delete_armed = 0;
                    }
                    if (ImGuiMCP::IsItemHovered())
                        ImGuiMCP::SetTooltip(armed ? "Press again to delete this line for good." : "Delete this line from the history.");
                    ImGuiMCP::SameLine();
                }
                const auto& speaker = line.speaker.empty() ? std::string{line.role == "player" ? "You" : "Someone"} : line.speaker;
                ImGuiMCP::TextWrapped("%s: %s", speaker.c_str(), line.text.c_str());
                ImGuiMCP::PopID();
            }
        }
        ImGuiMCP::EndChild();
        ImGuiMCP::TextDisabled("Only lines said since this save was loaded can be deleted.");
    }
    if (ImGuiMCP::Button("Refresh##SYNTH.Chat.History") && !panel.request(ChatPanel::Order::refresh))
        chatbox_status = "SYNTH is still working on the last request.";
}

// The Scene note tab: one short note every NPC prompt shows for the current scene, until cleared or an hour passes.
inline void draw_scene_note(const ChatPanel::View& view) {
    auto& panel = ChatPanel::get();
    ImGuiMCP::TextWrapped("A scene note tells every NPC what is going on right now, for example \"It is pouring with rain.\"");
    if (!view.noteError.empty()) ImGuiMCP::TextWrapped("%s", view.noteError.c_str());
    else if (!view.note) ImGuiMCP::TextDisabled("%s", view.pending ? "Loading the scene note..." : "The scene note could not be loaded.");
    else if (view.note->text.empty()) ImGuiMCP::TextDisabled("No scene note is set.");
    else ImGuiMCP::TextWrapped("Current note (%u min left): %s", (view.note->expiresIn + 59) / 60, view.note->text.c_str());
    ImGuiMCP::SetNextItemWidth(-1.0f);
    ImGuiMCP::InputTextWithHint("##SYNTH.Chat.Note", "Write a new scene note", chat_note_buffer.data(), chat_note_buffer.size());
    if (ImGuiMCP::Button("Save note##SYNTH.Chat.Note")) {
        const std::string text{chat_note_buffer.data()};
        if (text.find_first_not_of(" \t") == std::string::npos) chatbox_status = "Type a note first.";
        else if (!panel.request(ChatPanel::Order::save_note, 0, 0, text)) chatbox_status = "SYNTH is still working on the last request.";
        else chat_note_buffer[0] = '\0';
    }
    ImGuiMCP::SameLine();
    if (ImGuiMCP::Button("Clear note##SYNTH.Chat.Note") && !panel.request(ChatPanel::Order::clear_note))
        chatbox_status = "SYNTH is still working on the last request.";
}

// Render thread. Reads the published configuration snapshot and its own buffer
// and nothing else: no `RE::*` object, no session, no framework close call.
inline void __stdcall render_chatbox() {
    auto* window = chatbox_window.load(std::memory_order_acquire);
    if (window == nullptr) return;
    // Defensive: a framework that polls closed windows must not draw one.
    if (!window->IsOpen.load()) return;

    if (auto draft = chatbox.consume_open_request()) {
        chatbox_draft = std::move(draft);
        chatbox_buffer[0] = '\0';
        chatbox_focus_pending = true;
        chatbox_status = nullptr;
    }
    if (!chatbox_draft) { window->IsOpen.store(false); return; }

    // Center against the current viewport every frame, including resolution changes.
    // Scale only this dialog; do not change the framework's fonts or other menus.
    const auto* viewport = ImGuiMCP::GetMainViewport();
    if (!viewport || viewport->WorkSize.x <= 0.0f || viewport->WorkSize.y <= 0.0f) return;
    const auto scale = std::clamp(viewport->WorkSize.y / 1080.0f, 1.0f, 1.5f);
    const auto width = std::min(900.0f * scale, std::max(1.0f, viewport->WorkSize.x - 48.0f));
    const auto height = std::min(460.0f * scale, std::max(1.0f, viewport->WorkSize.y - 48.0f));
    ImGuiMCP::SetNextWindowPos(
        ImGuiMCP::ImVec2{viewport->WorkPos.x + viewport->WorkSize.x * 0.5f,
                        viewport->WorkPos.y + viewport->WorkSize.y * 0.5f},
        ImGuiMCP::ImGuiCond_Always, ImGuiMCP::ImVec2{0.5f, 0.5f});
    ImGuiMCP::SetNextWindowSize(ImGuiMCP::ImVec2{width, height}, ImGuiMCP::ImGuiCond_Always);
    auto keep_open = true;
    auto submit_requested = false;
    if (ImGuiMCP::Begin("SYNTH Chatbox##SYNTH.Chatbox", &keep_open,
                        ImGuiMCP::ImGuiWindowFlags_NoSavedSettings |
                            ImGuiMCP::ImGuiWindowFlags_NoMove |
                            ImGuiMCP::ImGuiWindowFlags_NoResize |
                            ImGuiMCP::ImGuiWindowFlags_NoCollapse)) {
        ImGuiMCP::SetWindowFontScale(1.25f * scale);
        ImGuiMCP::PushTextWrapPos(0.0f);
        // An untargeted draft follows the current chat mode; never promise an NPC it lacks.
        const auto& target = chatbox_draft->target;
        const char* target_instruction = "No NPC selected. Using the current chat mode.";
        if ((!target || target->manual_chat) && ChatPanel::get().status().privateChat) {
            target_instruction = "Private chat active. Type /narrator npcs to return.";
        } else if (target && target->manual_chat && control_menu.status().audience == "everyone") {
            target_instruction = "Everyone active. Nearby listeners are chosen at Send.";
        } else if (target) {
            target_instruction = target->activation_confirmed ? "NPC registration confirmed when chat opened."
                                                              : "NPC registration unconfirmed when chat opened.";
        }
        ImGuiMCP::TextDisabled(
            "%s Enter sends, Ctrl+Enter starts a new line, Escape closes.", target_instruction);
        const auto narrator_page = narrator_transcript.page();
        if (narrator_page.visible) {
            ImGuiMCP::TextWrapped("Private narrator transcript");
            if (ImGuiMCP::BeginChild("SYNTH.Narrator.Transcript", ImGuiMCP::ImVec2{0.0f, std::min(150.0f * scale, height * 0.3f)}))
                for (const auto& [name, text] : narrator_page.entries)
                    ImGuiMCP::TextWrapped("%s: %s", name.c_str(), text.c_str());
            ImGuiMCP::EndChild();
            ImGuiMCP::TextDisabled(narrator_page.older ? "Type /narrator older for the previous page." : "Beginning of transcript.");
            if (ImGuiMCP::Button("Hide transcript##SYNTH.Narrator")) narrator_transcript.hide();
        }
        if (chatbox_draft->target) {
            if(chatbox_draft->targets.empty())ImGuiMCP::TextWrapped("To: %s",chatbox_draft->target->display_name.c_str());
            else if(ImGuiMCP::BeginCombo("To:##SYNTH.Chatbox.Target",chatbox_draft->target->display_name.c_str())) {
                std::optional<std::size_t> chosen;
                for(std::size_t index=0;index<chatbox_draft->targets.size();++index) {
                    const auto& option=chatbox_draft->targets[index];
                    const auto selected=option.form_id==chatbox_draft->target->form_id&&
                        option.origin_plugin==chatbox_draft->target->origin_plugin&&option.playthrough_id==chatbox_draft->target->playthrough_id;
                    auto label=option.display_name;
                    const auto repeated=std::ranges::count_if(chatbox_draft->targets,[&](const auto& value){return value.display_name==option.display_name;});
                    if(repeated>1)label+=" ("+std::to_string(index+1)+")";
                    label+="##SYNTH.Chatbox.Target."+std::to_string(index);
                    if(ImGuiMCP::Selectable(label.c_str(),selected))chosen=index;
                }
                ImGuiMCP::EndCombo();
                if(chosen) {
                    if(auto selected=chatbox.choose_target(*chosen,chatbox_draft->revision)) {
                        chatbox_draft=std::move(selected);chatbox_focus_pending=true;
                    }
                    else chatbox_status="This prompt expired. Close it and open a new prompt.";
                }
            }
        }
        // The addressed NPC's mood (P48), once the server's history read names the same NPC.
        request_chat_panel_read();
        const auto panel_view = ChatPanel::get().view();
        if (chatbox_draft->target && panel_view.history.target == chatbox_draft->target->display_name &&
            !panel_view.history.mood.empty() && panel_view.history.mood != "default") {
            ImGuiMCP::TextDisabled("%s seems %s.", panel_view.history.target.c_str(), panel_view.history.mood.c_str());
        }
        if (!panel_view.message.empty()) ImGuiMCP::TextWrapped("%s", panel_view.message.c_str());
        if (!published_configuration.load()) {
            const auto warn = theme::warn();
            ImGuiMCP::TextColored(ImGuiMCP::ImVec4{warn[0], warn[1], warn[2], warn[3]},
                                  "SYNTH has not loaded a session yet, so there may be nobody to "
                                  "receive this message.");
        }

        // Tabs (P48): Message is the original chatbox; History and Scene note belong to the in-game chat panel.
        auto tab = 0;
        if (ImGuiMCP::BeginTabBar("##SYNTH.Chatbox.Tabs")) {
            if (ImGuiMCP::BeginTabItem("Message##SYNTH.Chatbox.Tab")) ImGuiMCP::EndTabItem();
            if (ImGuiMCP::BeginTabItem("Recent Context##SYNTH.Chatbox.Tab")) { tab = 3; ImGuiMCP::EndTabItem(); }
            if (ImGuiMCP::BeginTabItem("History##SYNTH.Chatbox.Tab")) { tab = 1; ImGuiMCP::EndTabItem(); }
            if (ImGuiMCP::BeginTabItem("Scene note##SYNTH.Chatbox.Tab")) { tab = 2; ImGuiMCP::EndTabItem(); }
            if (ImGuiMCP::BeginTabItem("Shortcuts##SYNTH.Chatbox.Tab")) { tab = 4; ImGuiMCP::EndTabItem(); }
            ImGuiMCP::EndTabBar();
        }
        if (tab == 1) {
            ImGuiMCP::ImVec2 area{};
            ImGuiMCP::GetContentRegionAvail(&area);
            draw_chat_history(panel_view, std::max(area.y - ImGuiMCP::GetFrameHeightWithSpacing() * 2.0f -
                                                    ImGuiMCP::GetTextLineHeightWithSpacing() * 4.0f,
                                                    ImGuiMCP::GetFrameHeightWithSpacing() * 3.0f));
        } else if (tab == 2) {
            draw_scene_note(panel_view);
        } else if (tab == 3) {
            ImGuiMCP::Checkbox("Show on HUD##SYNTH.Chat.Recent", &recent_on_hud);
            ImGuiMCP::SameLine();
            auto& preference = ChatPanel::get().showVanilla;
            bool vanilla = preference.load();
            if (ImGuiMCP::Checkbox("Show vanilla dialogue##SYNTH.Chat.Recent", &vanilla)) preference.store(vanilla);
            ImGuiMCP::TextDisabled("Newest first. Display only. Capture and AI context stay unchanged.");
            if (ImGuiMCP::BeginChild("SYNTH.Chat.Recent", ImGuiMCP::ImVec2{0.0f, 0.0f}))
                draw_recent_context(ChatPanel::get().recent(), false);
            ImGuiMCP::EndChild();
        } else if (tab == 4) {
            if (ImGuiMCP::BeginChild("SYNTH.Chat.Shortcuts", ImGuiMCP::ImVec2{0.0f, 0.0f})) draw_chat_shortcuts();
            ImGuiMCP::EndChild();
        } else {
            if (chatbox_focus_pending) {
                ImGuiMCP::SetKeyboardFocusHere();
                chatbox_focus_pending = false;
            }
            ImGuiMCP::ImVec2 area{};
            ImGuiMCP::GetContentRegionAvail(&area);
            // Reserve scaled buttons and two wrapped status lines below the editor.
            const auto footer = ImGuiMCP::GetFrameHeightWithSpacing() +
                                ImGuiMCP::GetTextLineHeightWithSpacing() * 2.0f;
            const auto input_height = std::max(area.y - footer, ImGuiMCP::GetFrameHeightWithSpacing() * 3.0f);
            submit_requested = ImGuiMCP::InputTextMultiline(
                "##SYNTH.Chatbox.Text", chatbox_buffer.data(), chatbox_buffer.size(),
                ImGuiMCP::ImVec2{-1.0f, input_height},
                ImGuiMCP::ImGuiInputTextFlags_EnterReturnsTrue |
                    ImGuiMCP::ImGuiInputTextFlags_CtrlEnterForNewLine,
                nullptr, nullptr);

            // Evaluated into one request: Enter and the button can never queue the
            // same draft twice in a frame.
            if (ImGuiMCP::Button("Send##SYNTH.Chatbox.Send")) submit_requested = true;
            ImGuiMCP::SameLine();
            if (ImGuiMCP::Button("Cancel##SYNTH.Chatbox.Cancel")) keep_open = false;
            ImGuiMCP::SameLine();
            // Stop only asks the game thread to end the reply that is playing. It
            // leaves the window open and the typed draft untouched, so it is not a
            // second Cancel, and it is refused outright once the draft's session is
            // gone rather than being queued for the next one.
            if (ImGuiMCP::Button("Stop##SYNTH.Chatbox.Stop")) {
                chatbox_status = chatbox.request_stop(chatbox_draft->revision)
                                     ? "Stopping the current reply."
                                     : "This prompt expired, so there is nothing to stop.";
            }
            if (ImGuiMCP::IsItemHovered()) {
                ImGuiMCP::SetTooltip("Stop the reply SYNTH is speaking. Keeps this window open.");
            }
            // Continue Speaking (P48): the reply can start only once this window is down, so it closes like Send.
            if (chatbox_draft->target) {
                ImGuiMCP::SameLine();
                if (ImGuiMCP::Button("Continue##SYNTH.Chatbox.Continue")) {
                    if (ChatPanel::get().request(ChatPanel::Order::continue_speaking, 0, chatbox_draft->target->form_id)) keep_open = false;
                    else chatbox_status = "SYNTH is still working on the last request.";
                }
                if (ImGuiMCP::IsItemHovered()) {
                    ImGuiMCP::SetTooltip("Ask %s to keep talking. Closes this window.", chatbox_draft->target->display_name.c_str());
                }
            }
        }

        // Closing wins over Send/Enter in the same frame and only applies while focused.
        if (ImGuiMCP::IsWindowFocused(ImGuiMCP::ImGuiFocusedFlags_RootAndChildWindows) &&
            ImGuiMCP::IsKeyPressed(ImGuiMCP::ImGuiKey_Escape, false)) {
            keep_open = false;
        }

        if (submit_requested && keep_open) {
            switch (chatbox.submit(std::string{chatbox_buffer.data()}, chatbox_draft->revision)) {
            case ChatboxSubmit::accepted:
                chatbox_buffer[0] = '\0';
                chatbox_status = nullptr;
                keep_open = false;
                break;
            case ChatboxSubmit::empty:
                chatbox_status = "Type a message first.";
                chatbox_focus_pending = true;
                break;
            case ChatboxSubmit::too_long:
                chatbox_status = "That message is too long to send.";
                break;
            case ChatboxSubmit::busy:
                chatbox_status = "SYNTH is still reading the last message. Try again in a moment.";
                break;
            case ChatboxSubmit::stale:
                chatbox_status = "This prompt expired. Close it and open a new prompt.";
                break;
            }
        }
        if (chatbox_status != nullptr) {
            ImGuiMCP::TextColored(ImGuiMCP::ImVec4{1.0f, 0.45f, 0.35f, 1.0f}, "%s", chatbox_status);
        }
        ImGuiMCP::PopTextWrapPos();
    }
    ImGuiMCP::End();

    // Released after `End()` and outside every SYNTH critical section: this flag
    // is the framework's, it is what drops the window's input capture, and the
    // framework reads it on its own schedule.
    if (!keep_open) {
        chatbox.cancel(chatbox_draft->revision);
        chatbox_draft.reset();
        clear_chatbox_draft();
        window->IsOpen.store(false);
    }
}

// Framework render thread, once per frame. This callback is the owning thread
// for the framework's window registry. AddWindow mutates that registry, so
// SYNTH's window is created on this lifecycle after renderer startup and before
// that frame iterates it. Hotkey registry work is intentionally absent here;
// it happens only from an explicit Controls-page edit. The permanent, guarded
// listener also avoids unregistering from inside the framework traversal.
// Status HUD (P48): a passive card stacked inward from Recent Context on a shared corner while a game is loaded, drawn from the status the game thread
// publishes each frame. It takes no input and no focus. The Status HUD hotkey hides and shows it.
inline std::atomic<bool> status_hud_visible{true};
inline bool status_hud_requested = false;  // render thread only

inline void __stdcall render_status_hud() {
    // When flat PrismaUI owns the Info HUD, keep the legacy ImGui status card completely suppressed.
    const bool prisma_owns_info = prisma_info_hud_owned.load(std::memory_order_relaxed) ||
                                  prisma_info_hud_shown.load(std::memory_order_relaxed);
    const bool show_status = !prisma_owns_info && status_hud_visible.load(std::memory_order_relaxed);
    // The flat Prisma viewer replaces the native caption while it is on screen; the status card still stacks below it.
    const bool overlay = prisma_recent_shown.load(std::memory_order_relaxed);
    const bool show_recent = recent_on_hud && !overlay && !chatbox.is_open() && !framework_input_captured.load(std::memory_order_relaxed);
    if (!show_status && !show_recent) return;
    const auto status = ChatPanel::get().status();
    if (!status.session) return;
    const auto* viewport = ImGuiMCP::GetMainViewport();
    if (!viewport || !(viewport->WorkSize.x > 0 && viewport->WorkSize.y > 0)) return;
    const auto configuration = published_configuration.load();
    const auto corners = configuration ? configuration->hud_corners : config::HudCorners{};
    const auto lines = show_recent ? ChatPanel::get().recent() : ChatPanel::Recent{};
    const auto layout = hud_layout(viewport->WorkPos.x, viewport->WorkPos.y,
                                   viewport->WorkSize.x, viewport->WorkSize.y,
                                   corners, show_recent && lines.front(), show_status, ImGuiMCP::GetFontSize(), overlay);
    if (layout.context) {
        const auto& box = *layout.context;
        ImGuiMCP::SetNextWindowPos(ImGuiMCP::ImVec2{box.x, box.y}, ImGuiMCP::ImGuiCond_Always, ImGuiMCP::ImVec2{0.0f, 0.0f});
        ImGuiMCP::SetNextWindowSize(ImGuiMCP::ImVec2{box.width, box.height}, ImGuiMCP::ImGuiCond_Always);
        ImGuiMCP::SetNextWindowBgAlpha(0.45f);
        if (ImGuiMCP::Begin("##SYNTH.RecentContext", nullptr,
                            ImGuiMCP::ImGuiWindowFlags_NoDecoration | ImGuiMCP::ImGuiWindowFlags_NoInputs |
                                ImGuiMCP::ImGuiWindowFlags_NoSavedSettings | ImGuiMCP::ImGuiWindowFlags_NoNav |
                                ImGuiMCP::ImGuiWindowFlags_NoFocusOnAppearing)) {
            ImGuiMCP::TextDisabled("Recent Context");
            draw_recent_context(lines, true);
        }
        ImGuiMCP::End();
    }
    if (!layout.status) return;
    const auto& card = *layout.status;
    const float width = card.width;
    const auto measure = [](const char* text) {
        ImGuiMCP::ImVec2 size{};
        ImGuiMCP::CalcTextSize(&size, text, nullptr, false, -1.0f);
        return size.x;
    };
    const auto pending = std::to_string(status.pending);
    const auto queued = std::to_string(status.queued);
    const float value_width = width - 26.0f - std::max({measure("Speaking"), measure("Pending"), measure("Waiting")});
    if (value_width < std::max({measure("..."), measure(pending.c_str()), measure(queued.c_str())}) ||
        measure("Not connected") > width - 20.0f) return;

    // Keep the caption on one row. Bound work and trim only at UTF-8 character boundaries.
    auto speaker = status.speaker.empty() ? std::string{"-"} : status.speaker.substr(0, 96);
    for (auto& ch : speaker) {
        if (static_cast<unsigned char>(ch) < 32) ch = ' ';
    }
    if (status.speaker.size() > speaker.size() || measure(speaker.c_str()) > value_width) {
        auto end = speaker.size();
        const float limit = value_width - measure("...");
        while (end > 0) {
            while (end > 0 && (static_cast<unsigned char>(status.speaker[end]) & 0xc0) == 0x80) --end;
            speaker.resize(end);
            if (measure(speaker.c_str()) <= limit) break;
            --end;
        }
        speaker.resize(end);
        speaker += "...";
    }

    ImGuiMCP::SetNextWindowPos(ImGuiMCP::ImVec2{card.x, card.y}, ImGuiMCP::ImGuiCond_Always, ImGuiMCP::ImVec2{0.0f, 0.0f});
    ImGuiMCP::SetNextWindowSize(ImGuiMCP::ImVec2{width, card.height}, ImGuiMCP::ImGuiCond_Always);
    ImGuiMCP::PushStyleVar(ImGuiMCP::ImGuiStyleVar_WindowPadding, ImGuiMCP::ImVec2{10.0f, 9.0f});
    ImGuiMCP::PushStyleVar(ImGuiMCP::ImGuiStyleVar_ItemSpacing, ImGuiMCP::ImVec2{6.0f, 5.0f});
    // Fallout 4 HUD look: one hue (the Theme Colour, Pip-Boy green by default), square card with a thin line.
    const auto hue = [](float alpha) { const auto c = theme::colour(alpha); return ImGuiMCP::ImVec4{c[0], c[1], c[2], c[3]}; };
    const auto ground = theme::shade(0.0f, 0.02f, 0.01f, 0.62f);
    ImGuiMCP::PushStyleVar(ImGuiMCP::ImGuiStyleVar_WindowRounding, 0.0f);
    ImGuiMCP::PushStyleVar(ImGuiMCP::ImGuiStyleVar_WindowBorderSize, 1.0f);
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_WindowBg, ImGuiMCP::ImVec4{ground[0], ground[1], ground[2], ground[3]});
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_Text, hue(1.0f));
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_Border, hue(0.45f));
    ImGuiMCP::PushStyleColor(ImGuiMCP::ImGuiCol_Separator, hue(0.45f));
    if (ImGuiMCP::Begin("##SYNTH.StatusHud", nullptr,
                        ImGuiMCP::ImGuiWindowFlags_NoDecoration | ImGuiMCP::ImGuiWindowFlags_NoInputs |
                            ImGuiMCP::ImGuiWindowFlags_NoSavedSettings |
                            ImGuiMCP::ImGuiWindowFlags_NoFocusOnAppearing | ImGuiMCP::ImGuiWindowFlags_NoNav)) {
        ImGuiMCP::TextUnformatted("SYNTH");
        if (status.connected) ImGuiMCP::TextColored(hue(0.72f), "Connected");
        else ImGuiMCP::TextColored(ImGuiMCP::ImVec4{1.0f, 0.45f, 0.35f, 1.0f}, "Not connected");
        ImGuiMCP::Separator();
        const auto fact = [&](const char* label, const char* value) {
            ImGuiMCP::TextColored(hue(0.62f), "%s", label);
            ImGuiMCP::SameLine(width - 10.0f - measure(value));
            ImGuiMCP::TextUnformatted(value);
        };
        fact("Speaking", speaker.c_str());
        fact("Pending", pending.c_str());
        fact("Waiting", queued.c_str());
    }
    ImGuiMCP::End();
    ImGuiMCP::PopStyleColor(4);
    ImGuiMCP::PopStyleVar(4);
}

inline void __stdcall on_framework_lifecycle(F4SEMenuFramework::Events::Type type) {
    if (type != F4SEMenuFramework::Events::kBeforeRender) return;
    // Sample on the framework thread before any queued settings write can run.
    const bool blocked = F4SEMenuFramework::IsAnyBlockingWindowOpened();
    framework_input_captured.store(blocked, std::memory_order_relaxed);
#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
    if (adapters::mcm::owner.load() == adapters::mcm::Owner::render) {
        adapters::flat_menu::hud::dispatch<adapters::PrismaSettingsStore>(blocked, adapters::mcm::registry_ready);
        if (blocked) adapters::mcm::revoke();
        else adapters::mcm::dispatch<adapters::PrismaSettingsStore>();
    }
#endif
    if (!status_hud_requested) {
        // One attempt, on the thread that owns the framework's registries, like the windows below.
        status_hud_requested = true;
        (void)F4SEMenuFramework::AddHudElement(render_status_hud);  // lives as long as the process
    }
    if (!chatbox_window_requested) {
        // Exactly one attempt. This fires every frame, so retrying would keep
        // mutating the framework's window registry, and keep writing the log,
        // for as long as the framework refused.
        chatbox_window_requested = true;
        auto* window = F4SEMenuFramework::AddWindow(render_chatbox, true);
        chatbox_window.store(window, std::memory_order_release);
        if (window != nullptr) {
            REX::INFO("SYNTH UI: chatbox registered on the framework render lifecycle");
        } else {
            REX::WARN("SYNTH UI: framework rejected the chatbox window");
        }
    }
    if (auto* window = chatbox_window.load(std::memory_order_acquire)) {
        const auto visible = chatbox.has_draft();
        window->IsOpen.store(visible);
        if (!visible) { clear_chatbox_draft(); chatbox_draft.reset(); }
    }
    // SYNTH's other window, created and pumped on this same lifecycle for the
    // same reason. It reads only its own bridge, so it adds no framework state
    // read and no configuration read to this callback.
    control_menu_tick();
    // The confirmed-sale and player-confirm boxes stay suppressed when flat PrismaUI owns confirmations.
    if (prisma_confirmation_owned.load(std::memory_order_acquire)) {
        if (auto* window = trade_window.load(std::memory_order_acquire)) window->IsOpen.store(false);
        if (auto* window = confirm_window.load(std::memory_order_acquire)) window->IsOpen.store(false);
    } else {
        // The confirmed-sale box is a third window on the same lifecycle; it exists only while a sale awaits its answer.
        trade_prompt_tick();
        // The player-confirm box is a fourth; it exists only while a narrator action awaits the player's Yes.
        confirm_prompt_tick();
    }
}

}  // namespace detail

#endif  // SYNTH_HAS_MENU_FRAMEWORK

// Game-thread facade for the native chatbox window. Every entry point is safe
// to call when the framework is not installed, or when SYNTH was built without
// its consumer header; the chatbox is then simply never shown.
//
// Nothing here reaches into the render thread's buffer and nothing on the render
// thread reaches into the session: the two meet only at `ChatboxBridge`.
class Chatbox final {
public:
    static constexpr std::size_t message_limit = detail::ChatboxBridge::message_limit;

    // Game thread. The window pointer is only ever published from the framework's
    // own render lifecycle, so a non-null pointer already means the framework is
    // installed; asking it again would be a framework call from this thread for
    // no extra answer.
    [[nodiscard]] static bool available() noexcept {
#if SYNTH_HAS_MENU_FRAMEWORK
        return detail::chatbox_window.load(std::memory_order_acquire) != nullptr;
#else
        return false;
#endif
    }

    // Ask for an empty chatbox. Returns false when there is no window to show,
    // so the caller can fall back to its own notification.
    static bool request_open() noexcept {
#if SYNTH_HAS_MENU_FRAMEWORK
        return detail::open_chatbox();
#else
        return false;
#endif
    }

    static bool request_open(integration::PromptTarget target,std::vector<integration::PromptTarget> targets = {}) {
#if SYNTH_HAS_MENU_FRAMEWORK
        return detail::open_chatbox(std::move(target),std::move(targets));
#else
        (void)target;
        (void)targets;
        return false;
#endif
    }

    [[nodiscard]] static std::optional<ChatboxSubmission> take_submission() {
#if SYNTH_HAS_MENU_FRAMEWORK
        return detail::chatbox.take_submission();
#else
        return {};
#endif
    }

    [[nodiscard]] static bool visible() noexcept {
#if SYNTH_HAS_MENU_FRAMEWORK
        const auto* window = detail::chatbox_window.load(std::memory_order_acquire);
        return window != nullptr && window->IsOpen.load();
#else
        return false;
#endif
    }

    // Game thread: whether the player is composing right now, for pausing while
    // the chatbox is up. Unlike `visible()` this reads SYNTH's own cached flag
    // rather than the framework's window, so it costs one relaxed load and
    // touches no renderer-owned state. Unconditional like the voice-import
    // entry points: without the framework nothing ever opens a draft, so it is
    // permanently false.
    [[nodiscard]] static bool is_open() noexcept {
        return detail::chatbox.is_open();
    }

    // Keep playback paused until a submitted draft reaches game-thread turn admission.
    [[nodiscard]] static bool has_submission() noexcept {
        return detail::chatbox.has_message();
    }

    // Game thread: take the player's Stop request exactly once. False on every
    // pump but the one that follows a press. `close()` clears it along with the
    // rest of the session's queued work, so a stop pressed in a session that
    // has gone away cannot reach the next one.
    [[nodiscard]] static bool take_stop_request() {
        return detail::chatbox.take_stop_request();
    }

    // Game thread: take the message the player submitted, once. Returns an empty
    // optional when there is nothing new, which is every frame but one.
    [[nodiscard]] static std::optional<std::string> take_message() {
#if SYNTH_HAS_MENU_FRAMEWORK
        return detail::chatbox.take_message();
#else
        return std::nullopt;
#endif
    }

    // Game thread: hide the window and drop anything still queued for a session
    // that is going away. The framework flag is cleared first and on its own, so
    // no SYNTH lock is ever held across a call the framework acts on.
    static void close() {
#if SYNTH_HAS_MENU_FRAMEWORK
        auto* window = detail::chatbox_window.load(std::memory_order_acquire);
        if (window != nullptr) window->IsOpen.store(false);
        detail::chatbox.discard();
#endif
    }

    // Voice import, Status page. The render thread queues a request; the game
    // thread takes it and owns every filesystem, network and game step it
    // implies. Both entry points are unconditional: the bridge behind them is
    // plain C++ with no framework, F4SE or `RE::*` type in it, so flat and VR
    // build them identically and a build without the consumer header simply
    // never has anything queued.

    // Game thread: take the pending request exactly once, consuming it.
    [[nodiscard]] static VoiceAction take_voice_action() noexcept {
        return detail::voice_import.take();
    }

    static void set_voice_session_available(bool available) noexcept {
        detail::voice_import.set_available(available);
    }

    // Game thread: publish the line the Status page shows. Not `noexcept`: it
    // takes the bridge's mutex and owns a string.
    static void publish_voice_status(std::string status) {
        detail::voice_import.publish_status(std::move(status));
    }
};

// Adapter facade. Every entry point is safe to call when the framework is not
// installed, or when SYNTH was built without its consumer header.
class MenuFramework final {
public:
    // Game thread: the Status HUD hotkey (P48) hides or shows the status card. Not saved: the next game launch shows it.
    static void toggle_status_hud() noexcept {
#if SYNTH_HAS_MENU_FRAMEWORK
        detail::status_hud_visible.store(!detail::status_hud_visible.load(std::memory_order_relaxed), std::memory_order_relaxed);
#endif
    }

    // The main menu's Info HUD switch shows this flag; empty when the framework cannot draw the status card.
    [[nodiscard]] static std::optional<bool> status_hud_shown() noexcept {
#if SYNTH_HAS_MENU_FRAMEWORK
        if (F4SEMenuFramework::IsInstalled()) return detail::status_hud_visible.load(std::memory_order_relaxed);
#endif
        return std::nullopt;
    }

    // `IsInstalled` is a plain `GetModuleHandleW` probe: it resolves no framework
    // export and reads no renderer-owned state, so it is the one framework entry
    // point with no owning thread. It is still not for the per-frame pump - the
    // pump has `input_captured` for that.
    [[nodiscard]] static bool available() noexcept {
#if SYNTH_HAS_MENU_FRAMEWORK
        return F4SEMenuFramework::IsInstalled();
#else
        return false;
#endif
    }

    // Call from the F4SE kPostLoad message: the framework DLL is only mapped
    // once every plugin has finished loading, so registering earlier silently
    // does nothing when SYNTH sorts first in plugins.txt.
    static void register_surface() noexcept {
#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
        namespace mcm = adapters::mcm;
        if (mcm::owner.load() != mcm::Owner::unavailable) return;
        if (!available()) {
            mcm::worker = [](PTP_CALLBACK_INSTANCE, void*) noexcept {
                mcm::dispatch<adapters::PrismaSettingsStore>();
            };
            mcm::owner.store(mcm::Owner::pool);
            return;
        }
#endif
#if SYNTH_HAS_MENU_FRAMEWORK
        static bool registered = false;
        if (registered || !F4SEMenuFramework::IsInstalled()) return;
        try {
            F4SEMenuFramework::SetSection("SYNTH");
            F4SEMenuFramework::AddSectionItem(pages[0].title, detail::render_controls);
            F4SEMenuFramework::AddSectionItem(pages[1].title, detail::render_voice);
            F4SEMenuFramework::AddSectionItem(pages[2].title, detail::render_dialogue);
            F4SEMenuFramework::AddSectionItem(pages[4].title, detail::render_world);
            F4SEMenuFramework::AddSectionItem(pages[5].title, detail::render_status);
            F4SEMenuFramework::AddSectionItem(pages[3].title, detail::render_activation);

            // Defer SYNTH's windows - the chatbox and the control menu - to the
            // framework's render lifecycle. Both block game input while open so
            // typing or navigating cannot also drive the player. One listener
            // creates and pumps both. The framework keeps ownership of its own
            // main menu: SYNTH neither opens nor closes that.
            detail::chatbox_lifecycle_listener =
                F4SEMenuFramework::Events::Register(detail::on_framework_lifecycle);

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
            bool bindings_ready = true;
#endif
            // Publish every SYNTH hotkey into the framework-wide registry for
            // conflict detection. The framework keeps its persisted value; an
            // edit on SYNTH's Controls page updates both it and SYNTH_custom.ini.
            // The runtime itself always reads SYNTH's configuration.
            for (const auto& binding : hotkey_bindings) {
                // Registration is for conflict detection only. The game-thread
                // poll owns every dispatch, including capture-before-pause targeting.
                [[maybe_unused]] const auto handle =
                    F4SEMenuFramework::Hotkeys::Register(binding.framework_id, 0, detail::on_hotkey);
#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
                if (handle < 0) bindings_ready = false;
#endif
            }
#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
            if (detail::chatbox_lifecycle_listener >= 0) {
                mcm::registry_ready = bindings_ready;
                mcm::owner.store(mcm::Owner::render);
            }
#endif
            // A presenter now exists, so the flat client may offer confirmed sales (the window follows on the lifecycle).
            trade::prompt().set_installed(true);
            // The same presenter lets the flat client offer player-confirmed actions (action.player_confirm).
            actions::confirm::prompt().set_installed(true);
            registered = true;
        } catch (...) {
            // Registration is best effort: without it SYNTH simply has no
            // in-game pages, which is the same as the framework being absent.
        }
#endif
    }

    // Game thread: hand the render thread an immutable view of the authoritative
    // configuration. Pass an empty snapshot when no session is loaded.
    static void publish(ConfigSnapshot configuration) {
        if (!configuration) {
            detail::voice_import.set_available(false);
            detail::voice_import.publish_status({});
            // Unconditional like the voice-import reset above: the bridge behind
            // it is plain C++, so a build without the consumer header simply has
            // nothing queued to drop. Nothing the player chose in the session
            // that just ended survives into the next one.
            ControlMenu::invalidate();
        }
#if SYNTH_HAS_MENU_FRAMEWORK
        const auto dropped = !configuration;
        if (dropped) {
            std::scoped_lock lock{detail::edit_mutex};
            detail::pending_edits.clear();
            detail::pending_microphone.reset();
        }
        detail::published_configuration.store(std::move(configuration));
        // Outside that lock: with the session gone nothing is left to read a
        // queued message, and the window must not keep input captured.
        if (dropped) Chatbox::close();
#else
        (void)configuration;
#endif
    }

    // True while a framework window is capturing input. SYNTH suppresses its own
    // polled hotkeys then, matching how the framework suppresses its own.
    //
    // Game thread, and called from the hotkey poll on every pump: a plain read of
    // the state the render thread republished on its last `kBeforeRender`, never
    // a call into the framework. Asking `IsAnyBlockingWindowOpened` here instead
    // put a framework export resolve and a renderer-owned read inside
    // `PlayerCharacter::Update` and hung the frame after a load.
    [[nodiscard]] static bool input_captured() noexcept {
#if SYNTH_HAS_MENU_FRAMEWORK
        return detail::framework_input_captured.load(std::memory_order_relaxed);
#else
        return false;
#endif
    }
};

}  // namespace synth::ui
