#pragma once

// Player-confirmed actions (contract: protocol/v2/README.md, "Player-confirmed actions and action receipts").
//
// The narrator's cheat actions (director_command, spawn_caps, spawn_item, teleport_actor, kill_target, bring_npc) are
// never run on receipt. The game shows the server's one-line summary in an Allow/Cancel box and runs the action only on
// Allow, and only while the scene the action was bound to still stands. Every way the box can end has exactly one receipt:
//
//   Yes, and it ran                    succeeded   applied   / command_run
//   Cancel, or the box was closed      cancelled   cancelled / player_cancel
//   new player speech or text          cancelled   cancelled / new_line
//   push-to-talk                       cancelled   cancelled / push_to_talk
//   Stop, combat, another interruption cancelled   cancelled / interrupted
//   a newer confirm action replaced it cancelled   cancelled / replaced
//   60 s without an answer             timed_out   expired   / expired
//   scene or actors changed (no box)   rejected    refused   / binding_mismatch
//   generation changed (no box)        rejected    refused   / superseded
//   no box can be shown                unavailable refused   / confirm_unavailable
//   the game refused or cannot run it  rejected    refused   / command_refused
//   it ran but failed                  failed      failed
//   its outcome cannot be observed     failed      unknown
//
// This header is engine free: the binding, the staleness rules, the one-box mailbox shared with the render thread and
// the run sequence. The caller binds the seams to the dispatcher, the game thread and the Menu Framework window.

#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "protocol/v1_codec.hpp"
#include "fallout/fallout_runtime.hpp"

#include <algorithm>
#include <atomic>
#include <charconv>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>

namespace synth::actions::confirm {

inline constexpr std::uint32_t player_form_id = 0x14;
// The server's confirm deadline (deadline_ms 60000). The box never outlives it.
inline constexpr std::chrono::seconds confirmation_window{60};
inline constexpr std::uint32_t maximum_caps = 1000000;
inline constexpr std::uint32_t maximum_items = 100;

// How a box ended. Only `yes` may run anything.
enum class Answer : unsigned char {
    yes,
    cancel,         // Cancel, Escape or the window closed
    expired,        // the window ran out
    new_line,       // new player speech or text
    push_to_talk,   // push-to-talk pressed
    interrupted,    // Stop, combat, conversation cancel or any other turn replacement
    replaced,       // a newer confirm action took the box
    unavailable,    // no presenter
    withdrawn,      // the session retired (load, new game, shutdown): nothing can be answered
};

// Why the session took the box away from the player (posted by the session before it replaces the turn).
enum class Interrupt : unsigned char { new_line, push_to_talk, interrupted };

[[nodiscard]] constexpr Answer answer_for(Interrupt reason) noexcept {
    switch (reason) {
    case Interrupt::new_line: return Answer::new_line;
    case Interrupt::push_to_talk: return Answer::push_to_talk;
    case Interrupt::interrupted: return Answer::interrupted;
    }
    return Answer::interrupted;
}

// What the client answers: one confirm result's status, detail and receipt.
struct Outcome final {
    std::string status;
    std::string detail;
    protocol_native::ActionReceipt receipt;
    [[nodiscard]] bool operator==(const Outcome&) const = default;
};

[[nodiscard]] inline Outcome outcome(std::string status, std::string outcome_code, std::string reason, std::string detail = {}) {
    if (detail.empty()) detail = reason.empty() ? outcome_code : reason;
    return Outcome{std::move(status), std::move(detail), {std::move(outcome_code), std::move(reason)}};
}

[[nodiscard]] inline Outcome applied(std::string detail = "command_run") { return outcome("succeeded", "applied", "command_run", std::move(detail)); }
[[nodiscard]] inline Outcome refused(std::string_view reason, std::string status = "rejected", std::string detail = {}) {
    return outcome(std::move(status), "refused", std::string{reason}, std::move(detail));
}

// Every non-Yes answer's receipt. `yes` and `withdrawn` have none here: Yes runs, and a withdrawn box is owed nothing.
[[nodiscard]] inline std::optional<Outcome> outcome_for(Answer answer) {
    switch (answer) {
    case Answer::cancel: return outcome("cancelled", "cancelled", "player_cancel");
    case Answer::new_line: return outcome("cancelled", "cancelled", "new_line");
    case Answer::push_to_talk: return outcome("cancelled", "cancelled", "push_to_talk");
    case Answer::interrupted: return outcome("cancelled", "cancelled", "interrupted");
    case Answer::replaced: return outcome("cancelled", "cancelled", "replaced");
    case Answer::expired: return outcome("timed_out", "expired", "expired");
    case Answer::unavailable: return refused("confirm_unavailable", "unavailable");
    case Answer::yes:
    case Answer::withdrawn: return std::nullopt;
    }
    return std::nullopt;
}

// The game's report for a run that was attempted after Yes.
[[nodiscard]] inline Outcome outcome_for(const runtime::RuntimeActionResult& result) {
    auto detail = result.detail;
    if (detail.size() > 1024) detail.resize(1024);
    if (result.pending) return outcome("failed", "unknown", {}, detail.empty() ? "unknown" : detail);
    switch (result.status) {
    case runtime::RuntimeActionStatus::succeeded: return applied(detail.empty() ? "command_run" : detail);
    case runtime::RuntimeActionStatus::rejected: return refused("command_refused", "rejected", detail);
    case runtime::RuntimeActionStatus::unavailable: return refused("command_refused", "unavailable", detail);
    case runtime::RuntimeActionStatus::unsupported_runtime: return refused("command_refused", "unsupported_runtime", detail);
    case runtime::RuntimeActionStatus::timed_out: return outcome("timed_out", "expired", "expired", detail);
    case runtime::RuntimeActionStatus::failed: return outcome("failed", "failed", {}, detail.empty() ? "failed" : detail);
    }
    return outcome("failed", "unknown", {}, "unknown");
}

// What the box describes: the action, who it acts on, and the scene it was bound to.
struct Binding final {
    std::string action_id;
    std::string name;
    std::string summary;
    runtime::RuntimeActorIdentity player;
    // The actor the action changes: the target when the server named one, else the player. For bring_npc it is the
    // named NPC, which is usually far away and so not in the captured scene; the game checks it when it moves it.
    runtime::RuntimeActorIdentity subject;
    std::optional<core::SceneIdentity> scene;
    std::string cell;
    core::RuntimeGeneration generation;
    std::uint32_t amount{};
    std::uint32_t form{};  // spawn_item base form or teleport_actor destination
};

namespace detail {

[[nodiscard]] inline std::optional<std::uint32_t> parse_form_id(std::string_view text) {
    if (text.size() != 10 || (!text.starts_with("0x") && !text.starts_with("0X"))) return std::nullopt;
    std::uint32_t value{};
    const auto parsed = std::from_chars(text.data() + 2, text.data() + 10, value, 16);
    if (parsed.ec != std::errc{} || parsed.ptr != text.data() + 10 || value == 0) return std::nullopt;
    return value;
}

[[nodiscard]] inline std::optional<std::uint64_t> unsigned_integer(const json::Value* value) {
    if (!value) return std::nullopt;
    if (const auto* unsigned_value = std::get_if<std::uint64_t>(&value->storage())) return *unsigned_value;
    if (const auto* signed_value = std::get_if<std::int64_t>(&value->storage()); signed_value && *signed_value >= 0)
        return static_cast<std::uint64_t>(*signed_value);
    return std::nullopt;
}

[[nodiscard]] inline bool same_plugin(std::string_view a, std::string_view b) noexcept {
    const auto fold = [](unsigned char c) { return c >= 'A' && c <= 'Z' ? static_cast<unsigned char>(c + ('a' - 'A')) : c; };
    return a.size() == b.size() && std::equal(a.begin(), a.end(), b.begin(), [&](unsigned char x, unsigned char y) { return fold(x) == fold(y); });
}

[[nodiscard]] inline const core::ActorSnapshot* find_actor(const core::RuntimeSnapshot& snapshot, const runtime::RuntimeActorIdentity& who) {
    if (who.form_id == snapshot.player().form_id()) {
        return same_plugin(who.origin_plugin, snapshot.player().origin_plugin()) && who.playthrough_id == snapshot.player().playthrough_id()
            ? &snapshot.player() : nullptr;
    }
    const core::ActorSnapshot* found{};
    for (const auto& actor : snapshot.actors()) {
        if (actor.form_id() != who.form_id) continue;
        if (found || !same_plugin(actor.origin_plugin(), who.origin_plugin) || actor.playthrough_id() != who.playthrough_id) return nullptr;
        found = &actor;
    }
    return found;
}

[[nodiscard]] inline std::optional<runtime::RuntimeActorIdentity> identity(const protocol_native::Identity& wire) {
    const auto form = parse_form_id(wire.form_id);
    if (!form || wire.origin_plugin.empty() || wire.playthrough_id.empty()) return std::nullopt;
    return runtime::RuntimeActorIdentity{*form, wire.origin_plugin, wire.playthrough_id};
}

}  // namespace detail

// Bind a confirm action to the scene captured when its line arrived. Throws std::invalid_argument (command_refused)
// for an action this client cannot carry out as described; never touches the game.
[[nodiscard]] inline Binding bind(const core::RuntimeSnapshot& snapshot, const protocol_native::Action& action) {
    if (!action.confirmation || !protocol_native::is_player_confirm_action(action.name) || action.capability != "action." + action.name ||
        snapshot.game() != core::Game::fallout4)
        throw std::invalid_argument{"not a player-confirmed action for this game"};
    const auto player = detail::identity(action.actor);
    if (!player || player->form_id != player_form_id || player->playthrough_id != snapshot.player().playthrough_id())
        throw std::invalid_argument{"a player-confirmed action is carried out for the captured player only"};
    Binding binding;
    binding.action_id = action.action_id;
    binding.name = action.name;
    binding.summary = action.confirmation->summary;
    binding.player = *player;
    binding.subject = *player;
    if (action.target) {
        const auto target = detail::identity(*action.target);
        if (!target || target->playthrough_id != player->playthrough_id) throw std::invalid_argument{"the action's target is not a captured actor"};
        binding.subject = *target;
    }
    const auto& arguments = action.arguments;
    if (action.name == "kill_target" && !action.target) throw std::invalid_argument{"kill_target names no target"};
    if (action.name == "bring_npc" && (!action.target || binding.subject.form_id == player_form_id))
        throw std::invalid_argument{"bring_npc names no NPC"};
    if (action.name == "spawn_caps" || action.name == "spawn_item") {
        const auto amount = detail::unsigned_integer(arguments.find("amount"));
        const auto limit = action.name == "spawn_caps" ? maximum_caps : maximum_items;
        if (action.name == "spawn_caps" && !amount) throw std::invalid_argument{"spawn_caps names no amount"};
        binding.amount = static_cast<std::uint32_t>(amount.value_or(1));
        if (binding.amount < 1 || amount.value_or(1) > limit) throw std::invalid_argument{"the amount is out of range"};
    }
    if (action.name == "spawn_item" || action.name == "teleport_actor") {
        const auto* form = arguments.find(action.name == "spawn_item" ? "item_form_id" : "location_form_id");
        const auto parsed = form && form->is_string() ? detail::parse_form_id(form->as_string()) : std::nullopt;
        if (!parsed) throw std::invalid_argument{action.name == "spawn_item" ? "spawn_item names no item form" : "teleport_actor names no destination form"};
        binding.form = *parsed;
    }
    if (snapshot.world()) {
        binding.scene = snapshot.world()->scene;
        binding.cell = snapshot.world()->cell;
    }
    binding.generation = snapshot.generation();
    if (action.name != "bring_npc" && !detail::find_actor(snapshot, binding.subject))
        throw std::invalid_argument{"the action's actor is not in the captured scene"};
    return binding;
}

// Compare a fresh capture with the scene the action was bound to. Empty means it still stands.
[[nodiscard]] inline std::optional<Outcome> stale(const Binding& binding, const core::RuntimeSnapshot& fresh) {
    if (fresh.generation() != binding.generation) return refused("superseded");
    if (binding.scene.has_value() || !binding.cell.empty()) {
        if (!fresh.world()) return refused("binding_mismatch");
        if (binding.scene ? fresh.world()->scene != binding.scene : fresh.world()->cell != binding.cell) return refused("binding_mismatch");
    }
    const auto* player = detail::find_actor(fresh, binding.player);
    if (!player || !player->alive()) return refused("binding_mismatch");
    // bring_npc's NPC is elsewhere: the game's own move checks it (alive, enabled, not held) instead.
    if (binding.name == "bring_npc") return std::nullopt;
    const auto* subject = detail::find_actor(fresh, binding.subject);
    if (!subject || subject->disabled() || !subject->alive()) return refused("binding_mismatch");
    return std::nullopt;
}

// The runtime request a Yes runs, or none for director_command (the server runs it on the applied receipt).
[[nodiscard]] inline std::optional<runtime::RuntimeActionRequest> request_for(const Binding& binding, const core::CancellationToken& cancellation,
                                                                             core::SnapshotClock::time_point deadline) {
    runtime::RuntimeActionRequest request;
    if (binding.name == "spawn_caps") request.name = runtime::RuntimeActionName::spawn_caps;
    else if (binding.name == "spawn_item") request.name = runtime::RuntimeActionName::spawn_item;
    else if (binding.name == "teleport_actor") request.name = runtime::RuntimeActionName::teleport_actor;
    else if (binding.name == "kill_target") request.name = runtime::RuntimeActionName::kill_target;
    else if (binding.name == "bring_npc") request.name = runtime::RuntimeActionName::bring_npc;
    else return std::nullopt;
    request.actor = binding.subject;
    request.cancellation = cancellation;
    request.deadline = deadline;
    request.action_id = binding.action_id;
    request.amount = binding.amount == 0 ? 1 : binding.amount;
    request.form = binding.form;
    return request;
}

// The one open box. The worker opens it and waits; the render thread draws a copy and submits one answer; the session
// posts the reason it took the turn away. Every box has a token, so a late click on an older box answers nothing.
class Prompt final {
public:
    // What the box asks, as CHIM 4's confirmation kinds: an action (Allow Action? / Allow) or an NPC asking the player for
    // caps (Give Caps / Give Caps). Only the title and the Yes label differ; Cancel stays the resting choice.
    enum class Kind : unsigned char { action, payment };

    struct View final {
        std::uint64_t token{};
        std::string body;
        Kind kind{Kind::action};
    };

    // Set once at load when a presenter (the Menu Framework) exists. Without it the capability is never advertised.
    void set_installed(bool installed) noexcept { installed_.store(installed, std::memory_order_release); }
    [[nodiscard]] bool installed() const noexcept { return installed_.load(std::memory_order_acquire); }

    // Worker thread. Returns when answered, interrupted, replaced, expired, or the session retired. `session` is the
    // session's token, not the turn's: a turn ending is answered with its reason, never silently.
    [[nodiscard]] Answer ask(std::string body, const core::CancellationToken& session, const std::atomic_bool& terminal,
                             std::chrono::steady_clock::duration window = confirmation_window, Kind kind = Kind::action) {
        if (!installed()) return Answer::unavailable;
        auto mine = std::make_shared<Open>();
        mine->body = std::move(body);
        mine->kind = kind;
        std::unique_lock lock{mutex_};
        mine->token = ++next_token_;
        // One box at a time: a newer confirm action replaces the one on screen.
        if (open_ && !open_->answer) open_->answer = Answer::replaced;
        open_ = mine;
        changed_.notify_all();
        const auto expires = std::chrono::steady_clock::now() + window;
        while (!mine->answer) {
            if (session.is_cancelled() || terminal.load(std::memory_order_acquire)) mine->answer = Answer::withdrawn;
            else if (std::chrono::steady_clock::now() >= expires) mine->answer = Answer::expired;
            else changed_.wait_for(lock, std::chrono::milliseconds{25});
        }
        if (open_ == mine) open_.reset();
        return *mine->answer;
    }

    // Render thread: a copy of the open box, or nothing.
    [[nodiscard]] std::optional<View> view() const {
        std::scoped_lock lock{mutex_};
        if (!open_ || open_->answer) return std::nullopt;
        return View{open_->token, open_->body, open_->kind};
    }

    // Render thread: the first answer to the open box with this token wins. Anything but Yes is a cancel.
    bool answer(std::uint64_t token, bool yes) {
        std::scoped_lock lock{mutex_};
        if (!open_ || open_->token != token || open_->answer) return false;
        open_->answer = yes ? Answer::yes : Answer::cancel;
        changed_.notify_all();
        return true;
    }

    // Session (game thread), when it replaces the turn: the open box ends with this reason.
    void interrupt(Interrupt reason) {
        std::scoped_lock lock{mutex_};
        if (open_ && !open_->answer) {
            open_->answer = answer_for(reason);
            changed_.notify_all();
        }
    }

    [[nodiscard]] bool is_open() const {
        std::scoped_lock lock{mutex_};
        return open_ && !open_->answer;
    }

private:
    struct Open final {
        std::uint64_t token{};
        std::string body;
        Kind kind{Kind::action};
        std::optional<Answer> answer;
    };

    mutable std::mutex mutex_;
    std::condition_variable changed_;
    std::shared_ptr<Open> open_;
    std::uint64_t next_token_{};
    std::atomic_bool installed_{};
};

// Process-wide: the Menu Framework window and every session's action worker share this one box.
[[nodiscard]] inline Prompt& prompt() {
    static Prompt instance;
    return instance;
}

// Narrow seams the caller binds to the dispatcher, the game thread and the prompt.
struct Io final {
    // Show the box and wait for the answer. Worker thread only.
    std::function<Answer(const Binding&)> ask;
    // One fresh copied capture of the scene, taken on the game thread. Null when none could be taken.
    std::function<std::shared_ptr<const core::RuntimeSnapshot>()> capture;
    // Run the request on the game thread. Null when it was not dispatched or its completion was never observed.
    std::function<std::optional<runtime::RuntimeActionResult>(const runtime::RuntimeActionRequest&)> execute;
};

// The whole confirm sequence for one bound action. Empty only when the session retired and nothing can be answered.
// Never throws from the seams' own failures: a missing capture or completion is an outcome, not an exception.
[[nodiscard]] inline std::optional<Outcome> run(const Binding& binding, const Io& io, const core::CancellationToken& cancellation,
                                                core::SnapshotClock::time_point deadline) {
    // The scene is read again before the box opens: a changed scene is dropped without asking.
    auto fresh = io.capture();
    if (!fresh) return refused("binding_mismatch", "rejected", "the scene could not be read again; nothing was asked");
    if (auto changed = stale(binding, *fresh)) return changed;
    const auto answer = io.ask(binding);
    if (answer == Answer::withdrawn) return std::nullopt;
    if (answer != Answer::yes) return outcome_for(answer);
    // Yes. Nothing is trusted from before the box: the scene and both actors are read again.
    fresh = io.capture();
    if (!fresh) return refused("binding_mismatch", "rejected", "the scene could not be read after Yes; nothing ran");
    if (auto changed = stale(binding, *fresh)) return changed;
    if (core::SnapshotClock::now() >= deadline) return outcome("timed_out", "expired", "expired");
    const auto request = request_for(binding, cancellation, deadline);
    if (!request) return applied();  // director_command: the server runs the director on this receipt
    const auto result = io.execute(*request);
    if (!result) return outcome("failed", "unknown", {}, "the action's outcome could not be observed");
    return outcome_for(*result);
}

}  // namespace synth::actions::confirm
