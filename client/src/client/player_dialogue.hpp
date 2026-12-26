#pragma once

#include "client/ambient_exchange.hpp"
#include "client/automatic_activation.hpp"
#include "client/synth_client.hpp"
#include "client/wire_identity.hpp"
#include "core/config.hpp"
#include "core/conversation_trace.hpp"
#include "core/talking_object.hpp"
#include "features/speech/BargeInGate.h"
#include "features/speech/MicCalibration.h"
#include "features/speech/OpenMicRules.h"
#include "fallout/native_microphone.hpp"
#include "integration/external_requests.hpp"
#include "integration/prompt_target.hpp"
#include "fallout/fallout_runtime.hpp"
#include "targeting/targeting.hpp"
#include "core/task_lanes.hpp"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <cmath>
#include <cstddef>
#include <cstring>
#include <functional>
#include <limits>
#include <memory>
#include <mutex>
#include <optional>
#include <ranges>
#include <span>
#include <stdexcept>
#include <string>
#include <string_view>
#include <unordered_map>
#include <unordered_set>
#include <utility>
#include <vector>

namespace synth::client {

// Owns player dialogue input for one session: the player-turn cancellation source and its reserved
// server-cancel dispatch, persistent external conversation ownership with actor end-conversation
// cooldowns and rechat suppression, push-to-talk/open-microphone recording with the target and
// controls bound at speech admission, typed text admission, player conversation target selection and
// the shared exact selected/pointed/external target policy.
// Recording, binding and admission run on the game thread; the turn source and the conversation state
// are locked separately (turn before conversation, never the reverse) and workers may use them.
// Request submission, response routing and cross-feature Stop/replacement sequencing stay with the
// session, which passes operation-specific state (current controls, the turn sequence) per call.
// Borrowed client, configuration and control lane outlive this object; the session joins the control
// lane before destruction.
class PlayerDialogue final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    // Per-call views of session state; never retained beyond the call.
    using Controls = std::function<protocol_native::ControlSelection()>;
    using DeactivatedPredicate = std::function<bool(const std::string&)>;

    enum class MicrophoneEvent { none, speech_started, speech_finished };
    enum class TextCommand { text, diary_npc, diary_narrator, diary_player };

    static constexpr std::size_t maximum_text_bytes = 4096;
    // PushToTalk accidental-tap and silence guards: reject recordings shorter than 300ms
    // or quieter than peak 200 (~ -44 dBFS) before STT upload.
    static constexpr std::chrono::milliseconds min_ptt_recording{300};
    static constexpr std::uint32_t silence_peak_threshold{200};

    [[nodiscard]] static bool ptt_recording_too_short(std::chrono::milliseconds elapsed) noexcept {
        return elapsed < min_ptt_recording;
    }

    [[nodiscard]] static std::uint32_t wave_peak_amplitude(std::span<const std::byte> wave) noexcept {
        if (wave.size() <= 44U) return 0;
        std::uint32_t peak{};
        for (std::size_t offset = 44U; offset + sizeof(std::int16_t) <= wave.size(); offset += sizeof(std::int16_t)) {
            std::int16_t sample{};
            std::memcpy(&sample, wave.data() + offset, sizeof(sample));
            const auto magnitude = sample == std::numeric_limits<std::int16_t>::min()
                                       ? 32768U
                                       : static_cast<std::uint32_t>(sample < 0 ? -sample : sample);
            if (magnitude > peak) peak = magnitude;
        }
        return peak;
    }

    [[nodiscard]] static bool wave_below_silence_peak(std::span<const std::byte> wave,
                                                      std::uint32_t threshold = silence_peak_threshold) noexcept {
        return wave_peak_amplitude(wave) < threshold;
    }

    // A typed turn routed by the session; diary commands carry no text, controls or target.
    struct TextTurn final {
        TextCommand command{TextCommand::text};
        std::string text;
        protocol_native::ControlSelection controls;
        protocol_native::TextIntent intent{protocol_native::TextIntent::unmarked};
        std::optional<context::TargetContext> target; // Empty only for untargeted modes.
        bool object_npc{}; // The target is an object NPC (an item, not an actor).
        bool object_npc_private{}; // The target is a private object NPC (heard by the player only).
        bool hide_subtitle{}; // Cheat Mode directions are never shown as in-world player subtitles.
    };

    // Cheat Mode lines carry out-of-story compliance instructions that should never appear as player subtitles.
    [[nodiscard]] static bool should_hide_player_subtitle(const protocol_native::ControlSelection& controls) noexcept {
        return controls.mode == "CHEATMODE";
    }

    // A finished recording bound to the turn and target retained at speech admission.
    struct VoiceTurn final {
        std::vector<std::byte> wave;
        protocol_native::ControlSelection controls;
        std::optional<context::TargetContext> target; // Empty only for untargeted modes.
        core::CancellationToken turn;
        bool object_npc{}; // The target is an object NPC (an item, not an actor).
        // Two to eight named nearby listeners when the target came from the nearest fallback; empty otherwise.
        std::vector<protocol_native::Identity> name_candidates;
        bool object_npc_private{}; // The target is a private object NPC (heard by the player only).
    };

    struct OpenMicrophonePump final {
        MicrophoneEvent event{MicrophoneEvent::none};
        bool voiced{};
        // Lower NPC voices: speech over an NPC line is waiting to be confirmed.
        bool duck{};
    };

    // One copied Auto Chat departure observation request, fenced to the watch that issued it.
    struct AutoChatProbe final {
        std::uint64_t watch{};
        runtime::RuntimeConversationActorRequest actor;
    };
    static constexpr std::chrono::milliseconds autochat_poll_interval{250};

    PlayerDialogue(const config::Config& configuration, SynthClient& client, tasks::TaskLanes& control,
                   core::CancellationToken session, std::shared_ptr<diagnostics::ConversationTrace> trace,
                   Notify notify)
        : configuration_{configuration},
          client_{client},
          control_{control},
          session_{std::move(session)},
          turn_cancellation_{session_},
          trace_{std::move(trace)},
          notify_{std::move(notify)} {
        if (!trace_ || !notify_) throw std::invalid_argument{"player dialogue requires trace and notification sinks"};
    }

    PlayerDialogue(const PlayerDialogue&) = delete;
    PlayerDialogue& operator=(const PlayerDialogue&) = delete;

    // Object NPCs (npc.object.v1): `aimed` names the object NPC the player aims at or holds; `locate` finds the same reference
    // again at the end of a push-to-talk recording or Scene drawer selection; `is_private` checks privacy; `carried` finds a
    // carried fallback; `around` lists present world/carried object NPCs within radius for Scene drawer & name-addressing;
    // `nearest` picks the nearest world or carried object NPC when no human actor can answer.
    struct ObjectChoice final {
        context::TargetContext target;
        std::uint32_t base_form_id{};
        std::string base_origin_plugin;
        bool is_private{};
        bool held{};
    };
    struct ObjectNpcRoute final {
        std::function<std::optional<context::TargetContext>(const core::RuntimeSnapshot&, bool*)> aimed;
        std::function<std::optional<context::TargetContext>(const core::RuntimeSnapshot&, const context::ActorIdentity&, bool*, double)> locate;
        std::function<bool(const protocol_native::Identity&)> is_private;
        std::function<std::optional<context::TargetContext>(const core::RuntimeSnapshot&, bool*)> carried{};
        std::function<std::vector<ObjectChoice>(const core::RuntimeSnapshot&, double, bool)> around{};
        std::function<std::optional<context::TargetContext>(const core::RuntimeSnapshot&, double, bool*)> nearest{};
    };
    void route_object_npcs(ObjectNpcRoute route) { object_route_ = std::move(route); }
    [[nodiscard]] bool is_private_object(const protocol_native::Identity& actor) const {
        return object_route_.is_private && object_route_.is_private(actor);
    }

    // Scene drawer choices for present world & carried Item NPCs within conversation range.
    [[nodiscard]] std::vector<ObjectChoice> object_choices(
        const core::RuntimeSnapshot& snapshot, const protocol_native::ControlSelection& controls) const {
        if (!object_route_.around || snapshot.generation() != session_.generation() ||
            (controls.mode != "STANDARD" && controls.mode != "SHOUT") ||
            controls.audience != protocol_native::AudienceIntent::normal) return {};
        const auto range = object_hearing_range(snapshot, controls);
        return object_route_.around(snapshot, range, true);
    }

    // Currently pinned Scene drawer Item NPC, if still present in this snapshot.
    [[nodiscard]] std::optional<ObjectChoice> selected_object(
        const core::RuntimeSnapshot& snapshot, const protocol_native::ControlSelection& controls) const {
        std::optional<integration::PromptTarget> pinned;
        {
            std::scoped_lock lock{group_mutex_};
            pinned = selected_object_;
        }
        if (!pinned || pinned->session.is_cancelled() || pinned->session.generation() != snapshot.generation())
            return std::nullopt;
        for (auto& choice : object_choices(snapshot, controls)) {
            if (choice.target.identity().form().form_id() == pinned->form_id &&
                choice.target.identity().form().plugin() == pinned->origin_plugin &&
                choice.target.identity().playthrough().value() == pinned->playthrough_id) {
                return choice;
            }
        }
        return std::nullopt;
    }

    // Pins one present Item NPC from the Scene drawer (or clears the pin when target is null).
    bool choose_object(const core::RuntimeSnapshot& scene, const integration::PromptTarget* target,
                       const protocol_native::ControlSelection& controls) {
        if (session_.is_cancelled() || scene.generation() != session_.generation()) return false;
        if (!target) {
            std::scoped_lock lock{group_mutex_};
            selected_object_.reset();
            return true;
        }
        if (!target->session.same_owner(session_)) return false;
        const auto choices = object_choices(scene, controls);
        const auto found = std::ranges::find_if(choices, [&](const ObjectChoice& choice) {
            return choice.target.identity().form().form_id() == target->form_id &&
                   choice.target.identity().form().plugin() == target->origin_plugin &&
                   choice.target.identity().playthrough().value() == target->playthrough_id;
        });
        if (found == choices.end()) return false;
        std::scoped_lock lock{group_mutex_};
        listener_.reset();
        selected_object_ = *target;
        selected_object_->nearest_fallback = false;
        selected_object_->automatic = false;
        selected_object_->joining = 0;
        return true;
    }

    [[nodiscard]] static bool text_within_bounds(std::string_view text) noexcept {
        return !text.empty() && text.size() <= maximum_text_bytes;
    }

    // Wire identity and actor key forward to the single engine-free authority in wire_identity.hpp.
    [[nodiscard]] static protocol_native::Identity identity(const core::ActorSnapshot& actor) {
        return wire_identity(actor);
    }

    [[nodiscard]] static protocol_native::Identity identity(const context::TargetContext& actor) {
        return wire_identity(actor);
    }

    [[nodiscard]] static std::string actor_key(const protocol_native::Identity& actor) {
        return wire_actor_key(actor);
    }

    // The game thread owns the six choices. Retirement may also clear them during a load.
    void reset_group(bool clear_listener = true) {
        std::scoped_lock lock{group_mutex_};
        members_.clear();
        if (clear_listener) {
            listener_.reset();
            selected_object_.reset();
        }
        client_.retire_group_turn();
    }

    // Talk pins one copied identity (actor or present Item NPC) for subsequent chat and voice. Auto clears both pins.
    bool choose_listener(const core::RuntimeSnapshot& scene, const integration::PromptTarget* target,
                         const protocol_native::ControlSelection& controls) {
        if (session_.is_cancelled() || scene.generation() != session_.generation()) return false;
        if (target && !std::ranges::any_of(scene.actors(), [&](const auto& actor) { return target->matches(actor); })) {
            return choose_object(scene, target, controls);
        }
        if (!client_.manual_group_ready()) {
            if (!target) {
                std::scoped_lock lock{group_mutex_};
                selected_object_.reset();
                return true;
            }
            return false;
        }
        if (target && (!target->session.same_owner(session_) || !conversation_target(scene, controls, target, nullptr))) return false;
        std::scoped_lock lock{group_mutex_};
        listener_.reset();
        selected_object_.reset();
        if (target) {
            listener_ = *target;
            listener_->nearest_fallback = false;
            listener_->automatic = false;
            listener_->joining = 0;
        }
        return true;
    }

    // Count the full roster even if a narrow capture omits a member from Scene.
    [[nodiscard]] std::size_t group_size() const {
        std::scoped_lock lock{group_mutex_};
        return members_.size();
    }

    // Look up a joining by the complete copied identity, including the co-save ID for dynamic actors.
    [[nodiscard]] std::uint64_t joining(const core::ActorSnapshot& actor) const {
        std::scoped_lock lock{group_mutex_};
        for (const auto& member : members_)
            if (member.matches(actor) && (!core::runtime_form_id(actor.form_id()) ||
                member.runtime_id == core::runtime_actor_store().id_for(actor.form_id()))) return member.joining;
        return 0;
    }

    // A menu row is only a proposal. Recheck the exact live actor before adding it.
    bool toggle_member(const core::RuntimeSnapshot& scene, integration::PromptTarget target,
                       const protocol_native::ControlSelection& controls) {
        if (!client_.manual_group_ready() || !target.session.same_owner(session_) || session_.is_cancelled() ||
            scene.generation() != session_.generation()) return false;
        const auto actor = std::ranges::find_if(scene.actors(), [&](const auto& value) { return target.matches(value); });
        if (actor == scene.actors().end()) return false;
        const auto previous = joining(*actor);
        target.nearby_conversation = true;
        if (!previous && (actor->in_combat() || actor->hostile_to_player() ||
            !conversation_target(scene, controls, &target, nullptr))) return false;
        std::scoped_lock lock{group_mutex_};
        if (previous) {
            std::erase_if(members_, [&](const auto& value) { return value.joining == previous; });
            client_.retire_group_turn();
            return true;
        }
        if (members_.size() >= 6 || session_.is_cancelled()) return false;
        if (core::runtime_form_id(target.form_id)) {
            target.runtime_id = core::runtime_actor_store().id_for(target.form_id);
            if (target.runtime_id.empty()) return false;
        }
        target.joining = ++next_joining_;
        members_.push_back(std::move(target));
        client_.retire_group_turn();
        return true;
    }

    // Retire unavailable choices on a fresh ordinary scene, never on a narrower Whisper or Close capture.
    void refresh_group(const core::RuntimeSnapshot& scene, const protocol_native::ControlSelection& controls) {
        if (scene.variant() != core::RuntimeVariant::flat || !protocol_native::everyone_audience_mode(controls.mode) ||
            controls.audience != protocol_native::AudienceIntent::normal || scene.generation() != session_.generation()) return;
        std::scoped_lock lock{group_mutex_};
        if (std::erase_if(members_, [&](const auto& member) {
            return !conversation_target(scene, controls, &member, nullptr);
        })) client_.retire_group_turn();
    }

    // True when the captured actor is sleeping (excluded from collective orders unless directly addressed).
    [[nodiscard]] static bool is_actor_sleeping(const core::ActorSnapshot& actor) noexcept {
        return actor.posture() == "sleeping";
    }

    // Builds the collective-order candidate roster: excludes sleeping companions unless they are the explicitly
    // addressed listener. Returns at most max_members actors (default 5 for group orders) in snapshot order.
    [[nodiscard]] static std::vector<protocol_native::Identity> collective_order_roster(
        const core::RuntimeSnapshot& snapshot, const std::optional<protocol_native::Identity>& listener,
        const std::vector<protocol_native::Identity>& selected_group, std::size_t max_members = 5) {
        std::vector<protocol_native::Identity> result;
        const auto listener_key = listener ? actor_key(*listener) : std::string{};
        const bool explicit_group = !selected_group.empty();
        for (const auto& actor : snapshot.actors()) {
            if (!actor.alive() || actor.disabled() || actor.in_combat() || actor.hostile_to_player()) continue;
            const auto id = identity(actor);
            const auto key = actor_key(id);
            if (explicit_group) {
                if (std::ranges::none_of(selected_group, [&](const auto& member) { return actor_key(member) == key; }))
                    continue;
            } else if (!actor.teammate()) {
                continue;
            }
            if (is_actor_sleeping(actor) && key != listener_key) continue;
            result.push_back(id);
            if (result.size() == max_members) break;
        }
        return result;
    }

    // The roster grants no hearing. The server intersects it with both captured audiences.
    // An aimed direct line sends no group roster, leaves the player's chosen group untouched, and still allows
    // heard NPCs to open Rechat (open audience). Sleeping members stay out of collective rosters unless addressed.
    [[nodiscard]] bool route_input(const core::RuntimeSnapshot& scene, protocol_native::ControlSelection& controls,
                                   bool fallback, const integration::PromptTarget* retained,
                                   const std::optional<protocol_native::Identity>& listener = std::nullopt) {
        controls.group_roster_selected = false;
        if (controls.audience != protocol_native::AudienceIntent::normal) return true;
        controls.direct = !fallback || controls.mode == "WHISPER";
        if (controls.direct || scene.variant() != core::RuntimeVariant::flat) return true;
        std::scoped_lock lock{group_mutex_};
        if (client_.manual_group_ready()) controls.group_revision = client_.group_revision();
        if (members_.empty()) return !retained || !retained->joining;
        if (!client_.manual_group_ready()) return false;
        std::vector<protocol_native::Identity> selected_group;
        bool valid = !retained;
        for (const auto& member : members_) {
            const auto current = conversation_target(scene, controls, &member, nullptr);
            if (!current) continue;
            if (retained && retained->joining == member.joining) valid = true;
            selected_group.push_back(identity(*current));
        }
        if (selected_group.empty()) return false;
        controls.rechat_roster = collective_order_roster(scene, listener, selected_group, 6);
        controls.group_roster_selected = !controls.rechat_roster.empty();
        return valid && !controls.rechat_roster.empty();
    }

    // Player turn ownership. Replacement is game-thread admission only: no HTTP or worker joins.
    [[nodiscard]] core::CancellationToken current_turn() {
        std::scoped_lock lock{turn_mutex_};
        return turn_cancellation_.token();
    }

    // Autochat departure or a failed reply can leave no live turn. Give only the pending
    // observation a session child that the next player turn can still interrupt.
    [[nodiscard]] core::CancellationToken observation_turn() {
        std::scoped_lock lock{turn_mutex_};
        if (!turn_cancellation_.is_cancelled() || session_.is_cancelled() ||
            !client_.cancelled_context_refresh_due(session_.generation().value(), false))
            return turn_cancellation_.token();
        if (!context_recovery_) context_recovery_.emplace(session_);
        return context_recovery_->token();
    }

    // A background place look runs on the live player turn. When an autochat departure, a failed reply or an action
    // error left none, it gets a session child that the next player turn still cancels (shared with observation_turn).
    [[nodiscard]] core::CancellationToken background_turn() {
        std::scoped_lock lock{turn_mutex_};
        if (!turn_cancellation_.is_cancelled() || session_.is_cancelled()) return turn_cancellation_.token();
        if (!context_recovery_) context_recovery_.emplace(session_);
        return context_recovery_->token();
    }

    [[nodiscard]] core::CancellationToken replace_turn(bool close_capture = false, bool whisper_capture = false) {
        std::scoped_lock lock{turn_mutex_};
        if (context_recovery_) {
            context_recovery_->cancel();
            context_recovery_.reset();
        }
        turn_cancellation_.cancel();
        const core::CancellationSource next{session_};
        turn_cancellation_ = next;
        close_capture_ = close_capture;
        whisper_capture_ = whisper_capture;
        private_object_capture_ = false;
        return turn_cancellation_.token();
    }

    // The original turn's capture policy survives prefetch children, but never an unrelated or replaced owner.
    [[nodiscard]] bool close_capture(const core::CancellationToken& owner) {
        std::scoped_lock lock{turn_mutex_};
        return close_capture_ && !owner.is_cancelled() && turn_cancellation_.contains(owner);
    }

    // Defense-in-depth: mark a live WHISPER turn so Rechat never initiates or continues from it.
    void mark_whisper_capture(const core::CancellationToken& owner, bool whisper = true) {
        std::scoped_lock lock{turn_mutex_};
        if (!owner.is_cancelled() && turn_cancellation_.contains(owner))
            whisper_capture_ = whisper;
    }

    [[nodiscard]] bool whisper_capture(const core::CancellationToken& owner) {
        std::scoped_lock lock{turn_mutex_};
        return whisper_capture_ && !owner.is_cancelled() && turn_cancellation_.contains(owner);
    }

    // Defense-in-depth: mark a live private object NPC turn so Rechat never initiates or continues from it.
    void mark_private_object_capture(const core::CancellationToken& owner, bool is_private = true) {
        std::scoped_lock lock{turn_mutex_};
        if (!owner.is_cancelled() && turn_cancellation_.contains(owner))
            private_object_capture_ = is_private;
    }

    [[nodiscard]] bool private_object_capture(const core::CancellationToken& owner) {
        std::scoped_lock lock{turn_mutex_};
        return private_object_capture_ && !owner.is_cancelled() && turn_cancellation_.contains(owner);
    }

    [[nodiscard]] bool cancel_turn_if_owner(const core::CancellationToken& cancellation) {
        std::scoped_lock lock{turn_mutex_};
        return turn_cancellation_.cancel_if_owner(cancellation);
    }

    // Applies a turn-owned effect while replacement is excluded, so a cancelled turn cannot apply it late.
    template <class Effect>
    [[nodiscard]] bool while_turn_current(const core::CancellationToken& cancellation, Effect&& effect) {
        std::scoped_lock lock{turn_mutex_};
        if (cancellation.is_cancelled()) return false;
        std::forward<Effect>(effect)();
        return true;
    }

    // The control lane can overtake dialogue HTTP without blocking its caller.
    void cancel_interrupted_turn() {
        if (const auto anchor = client_.take_interrupted_turn()) {
            const auto queued = control_.try_submit("control", tasks::TaskClass::current_turn,
                tasks::TaskLanes::Clock::now() + std::chrono::seconds{2}, session_,
                [this, anchor = *anchor](const core::CancellationToken&) {
                    trace_->record(diagnostics::ConversationStage::cancel_sent,anchor.generation,0,anchor.context_request_id);
                    try {
                        const auto outcome = client_.cancel(anchor.context_request_id, anchor.generation);
                        trace_->record(outcome.status == RequestStatus::complete ? diagnostics::ConversationStage::cancel_acknowledged :
                            diagnostics::ConversationStage::cancel_unconfirmed,anchor.generation,0,anchor.context_request_id);
                        if (outcome.status != RequestStatus::complete && outcome.status != RequestStatus::cancelled)
                            notify_("SYNTH interrupted locally; server cancellation was not acknowledged");
                    } catch (const std::exception&) {
                        trace_->record(diagnostics::ConversationStage::cancel_unconfirmed,anchor.generation,0,anchor.context_request_id);
                        notify_("SYNTH interrupted locally; server cancellation failed");
                    }
                });
            if (queued != tasks::SubmitResult::accepted)
                notify_("SYNTH interrupted locally; server cancellation queue is full");
        }
    }

    // Persistent external conversation ownership is distinct from outstanding work. It shares one
    // mutex with actor cooldowns and rechat suppression so ending a conversation is atomic.
    void begin_external(std::optional<std::string> actor) {
        std::scoped_lock lock{conversation_mutex_};
        external_owner_.begin(std::move(actor));
    }

    void claim_external(std::optional<std::string> actor) {
        std::scoped_lock lock{conversation_mutex_};
        external_owner_.claim(std::move(actor));
    }

    void own_external_work(const std::string& actor) {
        std::scoped_lock lock{conversation_mutex_};
        external_owner_.begin(actor);
        external_owner_.claim(actor);
    }

    // Ends the owner, installs the actor cooldown and suppresses its rechat in one lock scope, so
    // game-thread admission cannot observe the released owner before the cooldown.
    void end_conversation(const std::string& actor, core::SnapshotClock::time_point cooldown_until) {
        {
            std::scoped_lock lock{group_mutex_};
            if (std::erase_if(members_, [&](const auto& member) {
                char form[11]{};
                std::snprintf(form, sizeof(form), "0x%08X", member.form_id);
                return actor_key({form, member.origin_plugin, member.playthrough_id, {}}) == actor;
            })) client_.retire_group_turn();
        }
        std::scoped_lock lock{conversation_mutex_};
        external_owner_.end(actor);
        conversation_cooldowns_.insert_or_assign(actor, cooldown_until);
        suppressed_rechat_actors_.insert(actor);
    }

    [[nodiscard]] bool on_cooldown(const std::string& actor, core::SnapshotClock::time_point now) {
        std::scoped_lock lock{conversation_mutex_};
        const auto found = conversation_cooldowns_.find(actor);
        if (found == conversation_cooldowns_.end()) return false;
        if (now >= found->second) {
            conversation_cooldowns_.erase(found);
            return false;
        }
        return true;
    }

    [[nodiscard]] bool consume_rechat_suppression(const std::string& actor) {
        std::scoped_lock lock{conversation_mutex_};
        return suppressed_rechat_actors_.erase(actor) != 0;
    }

    void clear_rechat_suppression(const std::string& actor) {
        std::scoped_lock lock{conversation_mutex_};
        suppressed_rechat_actors_.erase(actor);
    }

    void clear_cooldowns() {
        std::scoped_lock lock{conversation_mutex_};
        conversation_cooldowns_.clear();
        suppressed_rechat_actors_.clear();
    }

    [[nodiscard]] std::optional<std::string> external_owner() {
        std::scoped_lock lock{conversation_mutex_};
        return external_owner_.owner();
    }

    // Nonblocking game-pump reads: contention reports false, as busy admission did before.
    // `select(owner, cooling)` runs under the lock; `cooling(actor, now)` reads without expiring.
    template <class Select>
    [[nodiscard]] bool try_with_conversation(Select&& select) {
        std::unique_lock lock{conversation_mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return false;
        const auto cooling = [this](const std::string& actor, core::SnapshotClock::time_point now) {
            const auto found = conversation_cooldowns_.find(actor);
            return found != conversation_cooldowns_.end() && now < found->second;
        };
        std::forward<Select>(select)(external_owner_.owner(), cooling);
        return true;
    }

    [[nodiscard]] bool try_idle_external() {
        std::unique_lock lock{conversation_mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return false;
        external_owner_.idle();
        return true;
    }

    [[nodiscard]] bool try_allows_ask(const std::string& actor, bool pipeline_idle) {
        std::unique_lock lock{conversation_mutex_, std::try_to_lock};
        return lock.owns_lock() && external_owner_.allows_ask(actor, pipeline_idle);
    }

    // Microphone state. Recording, the open-microphone flags and target binding are game-thread only;
    // every transition publishes voice activity as one value, so worker reads never sample them apart.
    [[nodiscard]] bool recording() const noexcept { return microphone_.recording(); }
    enum class CaptureOwner { none, push_to_talk, open_mic };
    [[nodiscard]] CaptureOwner capture_owner() const noexcept {
        if (!recording()) return CaptureOwner::none;
        return open_mic_passive_recording_ ? CaptureOwner::open_mic : CaptureOwner::push_to_talk;
    }

    // Terminal teardown at halt or retirement, including sessions never adopted by the game thread.
    // Capture has definitively stopped, so this publishes false without reading game-thread flags.
    void cancel_microphone() noexcept {
        microphone_.cancel();
        publish_voice_inactive();
    }

    // Any thread: the last published recording && (!passive || voice detected).
    [[nodiscard]] bool voice_active() const noexcept { return voice_active_.load(std::memory_order_acquire); }
    // Recent recording peak for a level meter; 0 while nothing records.
    [[nodiscard]] std::uint32_t microphone_peak() const noexcept { return microphone_.recent_peak(); }

    [[nodiscard]] std::uint32_t voice_target_form_id() const noexcept {
        return voice_target_ ? voice_target_->form_id : 0;
    }

    [[nodiscard]] const std::optional<integration::PromptTarget>& voice_target() const noexcept {
        return voice_target_;
    }

    template <class BeginTurn, class Started>
    [[nodiscard]] bool begin_voice_capture(const Snapshot& snapshot, bool suspended, BeginTurn&& begin_turn,
                                           Started&& on_started, const Controls& controls) {
        if (!snapshot || snapshot->generation() != session_.generation() || suspended || microphone_.recording()) {
            return false;
        }
        const auto max_seconds = static_cast<std::uint32_t>(std::clamp(
            std::lround(std::ceil(configuration_.extended.voice_max_recording_seconds)), 1L, 120L));
        const auto started = microphone_.start(max_seconds, configuration_.audio.microphone_device);
        if (started) {
            open_mic_passive_recording_ = false;
            ptt_started_at_ = core::SnapshotClock::now();
            publish_voice_activity();
            voice_turn_ = begin_turn();
            bind_voice_target(snapshot, controls);
            std::forward<Started>(on_started)();
        }
        notify_(started ? "SYNTH voice capture started"
                        : "SYNTH microphone is unavailable");
        return started;
    }

    void cancel_voice_capture() {
        microphone_.cancel();
        barge_in_.reset();
        calibration_.cancel();
        open_mic_passive_recording_ = false;
        open_mic_voice_detected_ = false;
        ptt_started_at_ = {};
        publish_voice_inactive();
        voice_target_.reset();
        voice_object_.reset();
        voice_object_private_ = false;
        const auto turn = std::exchange(voice_turn_, {});
        if (!turn.is_cancelled()) {
            {
                std::scoped_lock lock{turn_mutex_};
                if (turn_cancellation_.contains(turn)) {
                    whisper_capture_ = false;
                    private_object_capture_ = false;
                }
            }
            std::scoped_lock lock{conversation_mutex_};
            external_owner_.end("");
        }
    }

    // Called once on the game thread at speech admission, never from the microphone worker.
    void bind_voice_target(const Snapshot& snapshot, const Controls& controls) {
        voice_target_.reset();
        voice_object_.reset();
        voice_object_private_ = false;
        voice_controls_ = controls();
        if (!snapshot || snapshot->generation() != session_.generation() ||
            voice_turn_.is_cancelled() || !microphone_.recording()) return;
        {
            std::scoped_lock lock{turn_mutex_};
            if (!voice_turn_.is_cancelled() && turn_cancellation_.contains(voice_turn_)) {
                close_capture_ = voice_controls_.mode == "CLOSE";
                whisper_capture_ = voice_controls_.mode == "WHISPER";
                private_object_capture_ = false;
            }
        }
        bool pinned_actor{};
        {
            std::scoped_lock lock{group_mutex_};
            pinned_actor = listener_.has_value() && client_.manual_group_ready();
        }
        const auto bind_object = [&](const context::TargetContext& obj, bool is_priv) {
            voice_object_ = obj.identity();
            voice_object_private_ = is_priv;
            if (is_priv) {
                std::scoped_lock lock{turn_mutex_};
                if (!voice_turn_.is_cancelled() && turn_cancellation_.contains(voice_turn_))
                    private_object_capture_ = true;
            }
        };
        bool object_private{};
        if (!pinned_actor) {
            if (const auto object = object_npc_target(*snapshot, voice_controls_,
                    protocol_native::TextIntent::unmarked, nullptr, &object_private)) {
                bind_object(*object, object_private);
                return;
            }
            if (const auto chosen_obj = selected_object(*snapshot, voice_controls_)) {
                bind_object(chosen_obj->target, chosen_obj->is_private);
                return;
            }
        }
        refresh_group(*snapshot, voice_controls_);
        voice_target_ = prepare_actor_chat_target(snapshot, [selection = voice_controls_] { return selection; }, false);
        if (!voice_target_ && !pinned_actor) {
            bool fallback_private{};
            if (const auto fallback = nearest_object_npc_target(*snapshot, voice_controls_,
                    protocol_native::TextIntent::unmarked, nullptr, &fallback_private)) {
                bind_object(*fallback, fallback_private);
            }
        }
    }

    // Empty and target-less recordings are reported here; the session submits an admitted turn.
    template <class Suspended>
    [[nodiscard]] std::optional<VoiceTurn> end_voice_capture(const Snapshot& snapshot, Suspended&& suspended) {
        std::optional<std::vector<std::byte>> wave;
        try {
            wave = microphone_.stop();
        } catch (...) {
            publish_voice_inactive(); // stop() ends recording before its wave allocation can throw.
            if (!voice_turn_.is_cancelled()) {
                std::scoped_lock lock{turn_mutex_};
                if (turn_cancellation_.contains(voice_turn_)) {
                    whisper_capture_ = false;
                    private_object_capture_ = false;
                }
            }
            throw;
        }
        const bool was_open_mic = open_mic_passive_recording_;
        const auto ptt_started = std::exchange(ptt_started_at_, {});
        open_mic_passive_recording_ = false;
        publish_voice_inactive();
        const auto retained = std::exchange(voice_target_, std::nullopt);
        const auto object = std::exchange(voice_object_, std::nullopt);
        const auto object_private = std::exchange(voice_object_private_, false);
        const auto turn = std::exchange(voice_turn_, {});
        const auto clear_aborted_whisper = [&] {
            if (!turn.is_cancelled()) {
                std::scoped_lock lock{turn_mutex_};
                if (turn_cancellation_.contains(turn)) {
                    whisper_capture_ = false;
                    private_object_capture_ = false;
                }
            }
        };
        if (!turn.is_cancelled()) {
            std::scoped_lock lock{conversation_mutex_};
            external_owner_.end(""); // Empty/failed recording must not leave an unresolved owner behind.
        }
        if (!wave || !snapshot || snapshot->generation() != session_.generation() ||
            turn.is_cancelled() || suspended()) {
            clear_aborted_whisper();
            notify_("SYNTH voice capture was empty");
            return std::nullopt;
        }
        // PushToTalk guards: reject accidental short taps (< 300ms), recordings past MaxRecordingSeconds,
        // and silence (< SILENCE_PEAK) before STT upload.
        if (!was_open_mic && ptt_started != core::SnapshotClock::time_point{}) {
            const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(
                core::SnapshotClock::now() - ptt_started);
            if (ptt_recording_too_short(elapsed)) {
                clear_aborted_whisper();
                return std::nullopt;
            }
            const auto max_ms = std::chrono::milliseconds{
                static_cast<std::int64_t>(std::llround(
                    std::clamp(configuration_.extended.voice_max_recording_seconds, 1.0, 120.0) * 1000.0))};
            if (elapsed > max_ms) {
                clear_aborted_whisper();
                notify_("SYNTH voice recording exceeded maximum length and was discarded");
                return std::nullopt;
            }
        }
        if (wave_below_silence_peak(*wave)) {
            clear_aborted_whisper();
            if (!was_open_mic) notify_("SYNTH voice capture was too quiet");
            return std::nullopt;
        }
        auto controls = voice_controls_;
        // Open Mic loudness speech mode: +-8 dB vs calibrated speaking level sets WHISPER/SHOUT for this turn only.
        if (was_open_mic && controls.mode == "STANDARD") {
            const auto rules = open_mic_rules();
            const auto speech_dbfs = OpenMicRules::waveRmsDbfs(*wave);
            const auto loudness_mode = OpenMicRules::classifyLoudnessSpeechMode(
                speech_dbfs, rules.speechLevelDbfs, rules.loudnessSpeechMode);
            if (!loudness_mode.empty()) {
                controls.mode = std::string{loudness_mode};
                if (controls.mode == "WHISPER") mark_whisper_capture(turn, true);
            }
        }
        if (object) {
            // The object NPC chosen at the press answers while the same item is still held or within hearing/look range.
            bool located_private = object_private;
            const auto hearing = object_hearing_range(*snapshot, controls);
            const auto max_range = hearing > core::talking_object_look_ray_range ? hearing : core::talking_object_look_ray_range;
            auto located = object_route_.locate ? object_route_.locate(*snapshot, *object, &located_private, max_range) : std::nullopt;
            if (!located) {
                clear_aborted_whisper();
                notify_("SYNTH voice input: the object you spoke to is out of reach");
                return std::nullopt;
            }
            auto object_controls = controls;
            if (located_private) {
                object_controls.direct = true;
                object_controls.private_object = true;
                object_controls.rechat_roster.clear();
                object_controls.group_revision.reset();
            }
            return VoiceTurn{std::move(*wave), std::move(object_controls), std::move(located), turn, true, {}, located_private};
        }
        const auto selected = retained ? conversation_target(*snapshot, controls, &*retained, nullptr) : std::nullopt;
        const auto untargeted = controls.mode == "NARRATOR" || controls.mode == "INJECTION_LOG";
        if (!selected && !untargeted) {
            clear_aborted_whisper();
            if (!refuse_everyone(controls, retained ? &*retained : nullptr))
                notify_("SYNTH voice input needs an eligible target");
            return std::nullopt;
        }
        VoiceTurn result{std::move(*wave), controls, untargeted ? std::nullopt : selected, turn, {}};
        if (result.target && !route_input(*snapshot, result.controls, retained->nearest_fallback, &*retained,
                                          identity(*result.target))) {
            clear_aborted_whisper();
            notify_("SYNTH: group changed during recording. Please try again.");
            return {};
        }
        if (result.target && retained->nearest_fallback && controls.audience == protocol_native::AudienceIntent::normal &&
            configuration_.behavior.name_addressing && client_.name_targeting_ready()) {
            auto candidates = name_candidates(*snapshot, controls, 8);
            if (candidates.size() >= 2) {
                for (const auto& candidate : candidates) result.name_candidates.push_back(identity(candidate));
            }
        }
        return result;
    }

    // Optional per-session loudness speech mode configuration.
    void set_loudness_speech_mode(bool enabled, std::optional<float> speech_level_dbfs = std::nullopt) noexcept {
        loudness_speech_mode_ = enabled;
        if (speech_level_dbfs) calibrated_speech_level_dbfs_ = *speech_level_dbfs;
    }

    // The game's own open mic settings with this session's Settings > Conversations values on top.
    [[nodiscard]] OpenMicRules open_mic_rules() const noexcept {
        OpenMicRules rules{.enabled = configuration_.input.open_microphone,
            .loudnessSpeechMode = loudness_speech_mode_,
            .speechLevelDbfs = calibrated_speech_level_dbfs_,
            .endDelaySeconds = configuration_.audio.open_mic_end_delay_seconds,
            .sensitivity = configuration_.audio.open_mic_sensitivity};
        if (const auto web = client_.open_mic_settings()) {
            rules.enabled = web->enabled.value_or(rules.enabled);
            rules.ignoreWhileNpcSpeaks = web->ignore_while_npc_speaks;
            rules.pauseInCombat = web->pause_in_combat;
            if (web->end_delay_ms != 0) rules.endDelaySeconds = web->end_delay_ms / 1000.0;
            rules.shortestSpeech = std::chrono::milliseconds{web->min_speech_ms};
            if (web->sensitivity != 0) rules.sensitivity = web->sensitivity;
            rules.perMinute = web->per_minute;
        }
        return rules;
    }

    // Pure echo-tail helper implementing OpenMicRules::NPC_TAIL (300ms post-NPC-audio guard).
    [[nodiscard]] bool open_mic_npc_active_with_tail(core::SnapshotClock::time_point now, bool npc_speaking,
                                                     std::chrono::milliseconds tail = OpenMicRules::NPC_TAIL) noexcept {
        if (npc_speaking) open_mic_npc_audio_until_ = now + tail;
        return npc_speaking || (open_mic_npc_audio_until_ != core::SnapshotClock::time_point{} &&
                                now < open_mic_npc_audio_until_);
    }

    // Only speech boundaries request a game-thread snapshot; idle/recording frames do no scene work.
    // npc_speaking: a SYNTH NPC line is playing or queued, so speech over it goes through the barge-in gate.
    template <class BeginTurn>
    [[nodiscard]] OpenMicrophonePump pump_open_microphone(core::SnapshotClock::time_point now, bool suspended,
                                                          bool npc_speaking, bool in_combat, BeginTurn&& begin_turn) {
        const auto rules = open_mic_rules();
        // Switched off or paused for combat on the web: a sentence already being heard still finishes, then the
        // microphone closes.
        const bool closed = !open_mic_voice_detected_ && (!rules.enabled || (rules.pauseInCombat && in_combat));
        if (closed || configuration_.audio.open_mic_muted || suspended) {
            if (closed && open_mic_passive_recording_) {
                microphone_.cancel();
                open_mic_passive_recording_ = false;
                open_mic_started_at_ = {};
                publish_voice_inactive();
            }
            barge_in_.reset();
            if (calibration_.active()) {
                calibration_.cancel();
                notify_("SYNTH microphone calibration stopped");
            }
            return {};
        }
        if (!microphone_.recording()) {
            // A missing or busy device is retried every few seconds, not every frame.
            if (now < open_mic_retry_at_) return {};
            if (microphone_.start(30, configuration_.audio.microphone_device)) {
                open_mic_passive_recording_ = true;
                open_mic_started_at_ = now;
                open_mic_voice_detected_ = false;
                publish_voice_activity();
                voice_target_.reset();
            } else {
                open_mic_retry_at_ = now + std::chrono::seconds{5};
            }
            return {};
        }
        if (calibration_.active()) {
            pump_calibration(now);
            return {};
        }
        barge_in_.configure(std::chrono::milliseconds{configuration_.audio.barge_in_confirm_ms}, rules.shortestSpeech);
        // OpenMicRules::NPC_TAIL (300ms): treat NPC audio as still playing briefly after playback stops
        // so room echo and speaker latency never self-trigger the player's microphone.
        const bool npc_active = open_mic_npc_active_with_tail(now, npc_speaking, rules.npcTail);
        const auto loud = microphone_.recent_peak() >= rules.sensitivity &&
            (open_mic_voice_detected_ || !npc_active || !rules.ignoreWhileNpcSpeaks);
        const auto barge_in = open_mic_voice_detected_ ? BargeInGate::Decision{} : barge_in_.sample(now, loud, npc_active);
        if (!open_mic_voice_detected_ && barge_in_.pending()) return {MicrophoneEvent::none, false, barge_in.duck};
        if (barge_in.startTurn) {
            // The limit holds the line back before it can interrupt anyone or be sent for recognition.
            const auto answer = open_mic_limit_.take(now, rules.perMinute);
            if (answer == OpenMicLimit::Answer::REFUSED_FIRST)
                notify_("SYNTH open microphone reached its lines per minute limit; push-to-talk still works");
            if (answer != OpenMicLimit::Answer::ALLOWED) return {};
        }
        if (open_mic_voice_detected_ ? loud : barge_in.startTurn) {
            if (!open_mic_voice_detected_) {
                // Publish before the callbacks: the network worker may recheck activation during them.
                open_mic_voice_detected_ = true;
                publish_voice_activity();
                voice_turn_ = begin_turn();
                voice_target_.reset();
                notify_("SYNTH open microphone detected speech");
                open_mic_last_voice_at_ = now;
                return {MicrophoneEvent::speech_started, true};
            }
            open_mic_voice_detected_ = true;
            open_mic_last_voice_at_ = now;
            return {MicrophoneEvent::none, true};
        }
        if (open_mic_voice_detected_) {
            const auto silence = std::chrono::duration<double>{now - open_mic_last_voice_at_}.count();
            if (silence >= rules.endDelaySeconds) {
                open_mic_voice_detected_ = false;
                publish_voice_activity();
                return {MicrophoneEvent::speech_finished, false};
            }
        } else if (open_mic_started_at_.time_since_epoch().count() != 0 &&
                   now - open_mic_started_at_ >= std::chrono::seconds{29}) {
            microphone_.cancel();
            open_mic_passive_recording_ = false;
            publish_voice_inactive();
            open_mic_started_at_ = {};
        }
        return {};
    }

    // Starts open mic calibration on the next open mic pump: the passive recording restarts so the
    // measurement holds only fresh samples. Needs open mic on and unmuted; says why when it cannot run.
    void request_calibration(core::SnapshotClock::time_point now) {
        if (!open_mic_rules().enabled || configuration_.audio.open_mic_muted) {
            notify_("SYNTH microphone calibration needs Open Mic on and unmuted");
            return;
        }
        if (open_mic_voice_detected_ || (microphone_.recording() && !open_mic_passive_recording_)) {
            notify_("SYNTH microphone calibration waits until you stop talking; try again");
            return;
        }
        microphone_.cancel();
        open_mic_passive_recording_ = false;
        publish_voice_inactive();
        open_mic_retry_at_ = {};
        barge_in_.reset();
        calibration_.start(now);
        notify_("SYNTH microphone calibration: stay quiet for 3 seconds");
    }

    // The sensitivity a finished calibration measured, once; the host saves it.
    [[nodiscard]] std::optional<std::uint32_t> take_calibrated_sensitivity() noexcept {
        auto result = calibrated_sensitivity_;
        calibrated_sensitivity_.reset();
        return result;
    }

    // Admit typed player chat text without parsing invented `/slash` commands (such as /diary or /talk).
    // A normal line that happens to start with `/` is sent verbatim as player speech.
    // Optional `speech_override` overrides the speech mode for this single turn without mutating server controls.
    [[nodiscard]] std::optional<TextTurn> admit_text(const core::RuntimeSnapshot& snapshot, std::string text,
                                                     const integration::PromptTarget* retained, bool native_turn_ready,
                                                     const Controls& current_controls,
                                                     std::string_view speech_override = {}) {
        (void)native_turn_ready;
        constexpr auto intent = protocol_native::TextIntent::unmarked;
        // Everyone is frozen here, at Send, from the acknowledged selection: the paused draft's actor and mode
        // do not apply. Normal keeps the draft's retained actor and controls exactly as before.
        const auto current = current_controls();
        const bool everyone = current.audience != protocol_native::AudienceIntent::normal;
        auto controls = !everyone && retained && !retained->conversation_mode.empty()
            ? protocol_native::ControlSelection{retained->conversation_mode, retained->conversation_model_slot, {}, 0,
                retained->conversation_mode == "NARRATOR" ? std::string{} : current.model_mode}
            : current;
        if (!speech_override.empty() && controls.mode != "NARRATOR" && controls.mode != "INJECTION_LOG") {
            if (speech_override == "whisper" || speech_override == "WHISPER") controls.mode = "WHISPER";
            else if (speech_override == "close" || speech_override == "CLOSE") controls.mode = "CLOSE";
            else if (speech_override == "normal" || speech_override == "STANDARD") controls.mode = "STANDARD";
            else if (speech_override == "shout" || speech_override == "SHOUT") controls.mode = "SHOUT";
            else if (speech_override == "CHEATMODE" || speech_override == "obey") controls.mode = "CHEATMODE";
            else if (speech_override == "AUTOCHAT") controls.mode = "AUTOCHAT";
            else if (speech_override == "DIRECTOR") controls.mode = "DIRECTOR";
        } else if (speech_override.empty() && !everyone && controls.mode != "NARRATOR" && controls.mode != "INJECTION_LOG") {
            // Per-line chat prefix shortcuts (never permanently mutate server controls):
            // '#' -> Cheat Mode (compliance "obey"), '**' -> Auto Chat, '>' -> Director.
            constexpr std::string_view ws{" \t\r\n\v\f"};
            const auto first = text.find_first_not_of(ws);
            if (first != std::string::npos) {
                const auto view = std::string_view{text}.substr(first);
                const auto trim_rest = [&](std::size_t prefix_len) -> std::optional<std::string> {
                    const auto body = view.substr(prefix_len);
                    const auto b = body.find_first_not_of(ws);
                    if (b == std::string_view::npos) return std::nullopt;
                    return std::string{body.substr(b)};
                };
                if (view.starts_with("#")) {
                    if (auto stripped = trim_rest(1)) {
                        controls.mode = "CHEATMODE";
                        text = std::move(*stripped);
                    }
                } else if (view.starts_with("**")) {
                    if (auto stripped = trim_rest(2)) {
                        controls.mode = "AUTOCHAT";
                        text = std::move(*stripped);
                    }
                } else if (view.starts_with(">")) {
                    if (auto stripped = trim_rest(1)) {
                        controls.mode = "DIRECTOR";
                        text = std::move(*stripped);
                    }
                }
            }
        }
        const auto make_object_turn = [&](context::TargetContext object, bool is_priv) {
            if (is_priv) {
                controls.direct = true;
                controls.private_object = true;
                controls.rechat_roster.clear();
                controls.group_revision.reset();
            }
            return TextTurn{TextCommand::text, std::move(text), controls, intent, std::move(object), true, is_priv};
        };
        // Explicit retained Item NPC (Chat opened on an Item NPC or Scene drawer pick): revalidate by exact identity.
        if (!everyone && retained && retained->form_id != 0 && !retained->automatic &&
            !std::ranges::any_of(snapshot.actors(), [&](const auto& actor) { return retained->matches(actor); })) {
            if (object_route_.locate && (controls.mode == "STANDARD" || controls.mode == "SHOUT") &&
                intent == protocol_native::TextIntent::unmarked && !retained->session.is_cancelled() &&
                retained->session.generation() == snapshot.generation()) {
                bool located_private{};
                const context::ActorIdentity obj_id{
                    context::FormIdentity{retained->form_id, retained->origin_plugin},
                    context::PlaythroughIdentity{retained->playthrough_id}};
                const auto hearing = object_hearing_range(snapshot, controls);
                const auto max_range = hearing > core::talking_object_look_ray_range ? hearing : core::talking_object_look_ray_range;
                if (auto located = object_route_.locate(snapshot, obj_id, &located_private, max_range)) {
                    return make_object_turn(std::move(*located), located_private);
                }
            }
        }
        // Object NPCs: an aimed or held object NPC (or pinned Scene drawer object) takes the line before any actor fallback.
        // A chat opened on an actor the player pointed at keeps that actor.
        bool object_private{};
        if (auto object = object_npc_target(snapshot, controls, intent, retained, &object_private)) {
            return make_object_turn(std::move(*object), object_private);
        }
        if (!everyone && intent == protocol_native::TextIntent::unmarked &&
            (!retained || (retained->nearby_conversation && retained->nearest_fallback))) {
            if (auto chosen_obj = selected_object(snapshot, controls)) {
                return make_object_turn(std::move(chosen_obj->target), chosen_obj->is_private);
            }
        }
        bool nearby{};
        const bool automatic = !everyone && retained && retained->automatic;
        auto selected = conversation_target(snapshot, controls, everyone || automatic ? nullptr : retained, &nearby, automatic);
        bool fallback = retained ? retained->nearest_fallback : nearby;
        const auto untargeted = controls.mode == "NARRATOR" || controls.mode == "INJECTION_LOG";
        if (!selected && !untargeted) {
            bool fallback_private{};
            if (auto nearest_obj = nearest_object_npc_target(snapshot, controls, intent, retained, &fallback_private)) {
                return make_object_turn(std::move(*nearest_obj), fallback_private);
            }
            if (!refuse_everyone(controls, nullptr)) notify_("SYNTH text input needs an eligible target");
            return std::nullopt;
        }
        // Name addressing replaces only the nearest-NPC fallback (supporting both actors and present Item NPCs);
        // Everyone, untargeted modes and /talk are unchanged.
        if (selected && !untargeted && !everyone && intent == protocol_native::TextIntent::unmarked &&
            configuration_.behavior.name_addressing && (retained ? retained->nearest_fallback : nearby)) {
            bool addressed_is_object{};
            bool addressed_is_private{};
            if (auto addressed = addressed_target(snapshot, controls, text, *selected,
                                                  &addressed_is_object, &addressed_is_private)) {
                if (addressed_is_object) return make_object_turn(std::move(*addressed), addressed_is_private);
                selected = std::move(addressed);
                fallback = false;
            }
        }
        if (!untargeted && !route_input(snapshot, controls, fallback, automatic ? nullptr : retained,
                                        selected ? std::optional{identity(*selected)} : std::nullopt)) {
            notify_("SYNTH: group changed. Choose a listener again.");
            return {};
        }
        return TextTurn{TextCommand::text, std::move(text), controls, intent,
            untargeted ? std::nullopt : selected, false, false, should_hide_player_subtitle(controls)};
    }

    // Auto Chat departure watch, game thread only: the exact actor and turn token of one successful typed/voice
    // admission. Any later turn, Stop, load or session end cancels that token and so releases the watch.
    void watch_autochat(const core::RuntimeSnapshot& snapshot, const protocol_native::Identity& target,
                        const protocol_native::ControlSelection& controls, core::CancellationToken turn) {
        if (controls.mode != "AUTOCHAT" || turn.is_cancelled() || snapshot.generation() != session_.generation()) return;
        const auto key = actor_key(target);
        const auto found = std::ranges::find_if(snapshot.actors(), [&](const auto& actor) { return actor_key(identity(actor)) == key; });
        if (found == snapshot.actors().end()) return;
        autochat_ = AutoChatWatch{++autochat_sequence_, {snapshot.generation(), found->form_id(), found->base_form_id(),
            found->origin_plugin(), found->base_origin_plugin(), found->playthrough_id()}, std::move(turn),
            snapshot.frame(), snapshot.captured_at()};
    }

    // Bounded cadence; `flow_idle()` is read only while a watch exists and ends it once the turn's work drains.
    template <class FlowIdle>
    [[nodiscard]] std::optional<AutoChatProbe> autochat_probe(core::SnapshotClock::time_point now, FlowIdle&& flow_idle) {
        if (!autochat_) return {};
        if (autochat_->turn.is_cancelled() || autochat_->actor.generation != session_.generation() ||
            std::forward<FlowIdle>(flow_idle)()) {
            autochat_.reset();
            return {};
        }
        if (now < autochat_->next_poll) return {};
        autochat_->next_poll = now + autochat_poll_interval;
        return AutoChatProbe{autochat_->id, autochat_->actor};
    }

    // True only when the first fresh departed frame for this watch cancelled its still-owned turn.
    // Unavailable and present samples are non-destructive; a stale probe can never cancel a replacement turn.
    [[nodiscard]] bool observe_autochat(const AutoChatProbe& probe, const runtime::RuntimeConversationActorObservation& observed) {
        if (!autochat_ || probe.watch != autochat_->id || observed.generation != autochat_->actor.generation ||
            observed.generation != session_.generation() || observed.frame <= autochat_->frame ||
            observed.captured_at < autochat_->admitted_at) return false;
        autochat_->frame = observed.frame;
        if (observed.status != runtime::RuntimeConversationActorStatus::departed) return false;
        const auto turn = std::exchange(autochat_, std::nullopt)->turn;
        if (!cancel_turn_if_owner(turn)) return false;
        cancel_interrupted_turn();
        return true;
    }

    void set_deactivated_predicate(DeactivatedPredicate predicate) {
        std::scoped_lock lock{deactivated_mutex_};
        is_deactivated_ = std::move(predicate);
    }

    [[nodiscard]] bool is_deactivated(const std::string& key) const {
        if (key.empty()) return false;
        DeactivatedPredicate predicate;
        {
            std::scoped_lock lock{deactivated_mutex_};
            predicate = is_deactivated_;
        }
        return predicate && predicate(key);
    }

    // Retain only identity before opening the pausing UI, never the old world snapshot.
    // Includes aimed/held/pinned Item NPCs before actor fallback and nearest world/carried Item NPCs when no actor is near.
    [[nodiscard]] std::optional<integration::PromptTarget> prepare_chat_target(
        const Snapshot& snapshot, const Controls& current_controls, bool allow_direct_deactivated = false) {
        if (!snapshot || snapshot->generation() != session_.generation()) return {};
        const auto controls = current_controls();
        bool pinned_actor{};
        {
            std::scoped_lock lock{group_mutex_};
            pinned_actor = listener_.has_value() && client_.manual_group_ready();
        }
        const auto make_object_prompt = [&](const context::TargetContext& obj, std::uint32_t base_id,
                                            std::string base_plugin, bool fallback_flag) {
            integration::PromptTarget target{session_, obj.identity().form().form_id(), base_id,
                obj.identity().form().plugin(), std::move(base_plugin), obj.identity().playthrough().value(),
                obj.name(), true, controls.mode, controls.model_slot, fallback_flag};
            target.nearest_fallback = fallback_flag;
            return target;
        };
        if (!pinned_actor && controls.audience == protocol_native::AudienceIntent::normal &&
            (controls.mode == "STANDARD" || controls.mode == "SHOUT")) {
            if (const auto aimed_obj = object_npc_target(*snapshot, controls,
                    protocol_native::TextIntent::unmarked, nullptr, nullptr)) {
                std::uint32_t base_id{};
                std::string base_plugin;
                for (const auto& choice : object_choices(*snapshot, controls)) {
                    if (choice.target.identity() == aimed_obj->identity()) {
                        base_id = choice.base_form_id;
                        base_plugin = choice.base_origin_plugin;
                        break;
                    }
                }
                return make_object_prompt(*aimed_obj, base_id, std::move(base_plugin), false);
            }
            if (const auto chosen_obj = selected_object(*snapshot, controls)) {
                return make_object_prompt(chosen_obj->target, chosen_obj->base_form_id,
                                          chosen_obj->base_origin_plugin, false);
            }
        }
        if (auto actor_target = prepare_actor_chat_target(snapshot, current_controls, allow_direct_deactivated)) {
            return actor_target;
        }
        if (!pinned_actor && controls.audience == protocol_native::AudienceIntent::normal &&
            (controls.mode == "STANDARD" || controls.mode == "SHOUT")) {
            if (const auto fallback_obj = nearest_object_npc_target(*snapshot, controls,
                    protocol_native::TextIntent::unmarked, nullptr, nullptr)) {
                std::uint32_t base_id{};
                std::string base_plugin;
                for (const auto& choice : object_choices(*snapshot, controls)) {
                    if (choice.target.identity() == fallback_obj->identity()) {
                        base_id = choice.base_form_id;
                        base_plugin = choice.base_origin_plugin;
                        break;
                    }
                }
                return make_object_prompt(*fallback_obj, base_id, std::move(base_plugin), true);
            }
        }
        return {};
    }

    // Game-thread caller supplies one fresh immutable scene. The renderer gets
    // copied canonical recipients (actors AND present/carried Item NPCs) only; it never resolves actors or target names.
    [[nodiscard]] std::vector<integration::PromptTarget> prepare_chat_targets(
        const Snapshot& snapshot, const Controls& current_controls) {
        const auto now=core::SnapshotClock::now();
        if(!snapshot||snapshot->generation()!=session_.generation()||
            now<snapshot->captured_at()||now-snapshot->captured_at()>std::chrono::seconds{2})return {};
        const auto controls=current_controls();
        if(controls.mode=="NARRATOR"||controls.mode=="INJECTION_LOG")return {};
        const auto current=prepare_chat_target(snapshot,current_controls);
        std::optional<integration::PromptTarget> preferred;
        std::vector<integration::PromptTarget> enrolled;
        std::vector<std::pair<double,integration::PromptTarget>> nearest;
        nearest.reserve(16);
        for(const auto& actor:snapshot->actors()) {
            if(!actor.alive()||actor.disabled()||actor.in_combat()||actor.hostile_to_player()||!actor.conversation_area_available())continue;
            integration::PromptTarget candidate{session_,actor.form_id(),actor.base_form_id(),actor.origin_plugin(),
                actor.base_origin_plugin(),actor.playthrough_id(),actor.name(),true,controls.mode,controls.model_slot,true};
            if (core::runtime_form_id(actor.form_id())) {
                candidate.runtime_id = core::runtime_actor_store().id_for(actor.form_id());
                if (candidate.runtime_id.empty()) continue;
            }
            if(!conversation_target(*snapshot,controls,&candidate,nullptr))continue;
            if(current&&current->matches(actor)) {preferred=std::move(candidate);continue;}
            // Reserve the six possible members before filling remaining rows by distance.
            if (joining(actor)) {
                enrolled.push_back(std::move(candidate));
                continue;
            }
            const auto distance=targeting::distance(snapshot->player_pose().position(),actor.position());
            const auto place=std::ranges::find_if(nearest,[&](const auto& value) {
                return distance<value.first||(distance==value.first&&actor.form_id()<value.second.form_id);
            });
            if(nearest.size()==16&&place==nearest.end())continue;
            nearest.insert(place,{distance,std::move(candidate)});
            if(nearest.size()>16)nearest.pop_back();
        }
        std::vector<integration::PromptTarget> object_rows;
        for (const auto& choice : object_choices(*snapshot, controls)) {
            integration::PromptTarget candidate{session_, choice.target.identity().form().form_id(),
                choice.base_form_id, choice.target.identity().form().plugin(), choice.base_origin_plugin,
                choice.target.identity().playthrough().value(), choice.target.name(), true,
                controls.mode, controls.model_slot, true};
            if (current && !preferred && current->form_id == candidate.form_id &&
                current->origin_plugin == candidate.origin_plugin &&
                current->playthrough_id == candidate.playthrough_id) {
                preferred = std::move(candidate);
            } else {
                object_rows.push_back(std::move(candidate));
            }
        }
        std::vector<integration::PromptTarget> result;result.reserve(16);
        if(preferred)result.push_back(std::move(*preferred));
        for (auto& member : enrolled) {
            if (result.size() == 16) break;
            result.push_back(std::move(member));
        }
        for(auto& [distance,target]:nearest) {
            (void)distance;
            if(result.size()==16)break;
            result.push_back(std::move(target));
        }
        for (auto& obj : object_rows) {
            if (result.size() == 16) break;
            if (std::ranges::any_of(result, [&](const auto& seen) { return seen.form_id == obj.form_id; })) continue;
            result.push_back(std::move(obj));
        }
        return result;
    }

    // Shared exact target for activation, context, diary, profile and rechat revalidation. A retained
    // target never retargets; automatic flat selection uses the physical automatic-hearing limit.
    // Direct crosshair / VR ray / HMD gaze and retained targets may reach deactivated actors only when
    // `allow_deactivated` is true (manual activation / wheel), while automatic and nearest fallback always exclude them.
    [[nodiscard]] std::optional<context::TargetContext> selected_target(
        const core::RuntimeSnapshot& snapshot, bool automatic, const integration::PromptTarget* retained = nullptr,
        bool allow_deactivated = false) {
        const context::PlaythroughIdentity playthrough{snapshot.player().playthrough_id()};
        const auto now = core::SnapshotClock::now();
        const auto eligible_base = [&](const core::ActorSnapshot& actor, bool permit_deactivated) {
            if (!targeting::dialogue_actor_available(actor) ||
                !targeting::child_activation_allowed(actor, configuration_.activation.children_mode, automatic) ||
                (configuration_.behavior.scene_safety && actor.talking_to_player()) ||
                (automatic && !configuration_.activation.include_hostile &&
                 actor.hostile_to_player())) {
                return false;
            }
            const auto key = actor_key(identity(actor));
            if (!permit_deactivated && is_deactivated(key)) return false;
            if (on_cooldown(key, now)) return false;
            if (!automatic) return true;
            if (!targeting::extended_activation_allowed(actor, configuration_.activation, configuration_.extended, true)) {
                return false;
            }
            if (configuration_.activation.include_creatures || configuration_.extended.activate_creatures_mode == 0) return true;
            return targeting::automatic_actor_class_supported(actor.race(), false);
        };
        const auto eligible = [&](const core::ActorSnapshot& actor) { return eligible_base(actor, false); };
        const auto direct_eligible = [&](const core::ActorSnapshot& actor) {
            return eligible_base(actor, !automatic && allow_deactivated);
        };
        if(automatic&&snapshot.variant()==core::RuntimeVariant::flat)
            return select_flat_automatic_activation(snapshot,now,session_.generation(),
                configuration_.activation.automatic_hearing_distance,eligible).target;
        if (retained) {
            if (retained->session.is_cancelled() || retained->session.generation() != snapshot.generation() ||
                snapshot.generation() != session_.generation()) return {};
            for (const auto& actor : snapshot.actors()) {
                if (!retained->matches(actor) || !direct_eligible(actor) ||
                    (!retained->runtime_id.empty() && retained->runtime_id != core::runtime_actor_store().id_for(actor.form_id()))) continue;
                const auto distance = targeting::distance(snapshot.player_pose().position(), actor.position());
                if (distance > targeting::SelectionBounds{}.maximum_distance) return {};
                return context::TargetContext{context::identity_of(actor), actor.name(), actor.position(),
                    distance, snapshot.generation(), snapshot.frame()};
            }
            return {}; // Never silently retarget a draft after pause or actor replacement.
        }
        if (snapshot.variant() == core::RuntimeVariant::flat) {
            auto selected = targeting::select_flat_crosshair(snapshot, playthrough, {}, direct_eligible);
            if (selected.target || !automatic) return std::move(selected.target);
        } else {
            auto selected = targeting::select_vr_controller_ray(
                snapshot, playthrough, targeting::Hand::right, now, {}, direct_eligible);
            if (!selected.target) {
                selected = targeting::select_vr_hmd_gaze(snapshot, playthrough, now, {}, direct_eligible);
            }
            if (selected.target) return std::move(selected.target);
        }
        auto selected = targeting::select_nearest(
            snapshot, playthrough, snapshot.player_pose().position(),
            automatic ? configuration_.activation.automatic_hearing_distance
                      : (snapshot.world() && snapshot.world()->interior
                             ? configuration_.activation.interior_distance
                             : configuration_.activation.exterior_distance),
            eligible);
        return std::move(selected.target);
    }

    // Revalidates the actor retained at speech admission under that admission's frozen controls; never retargets.
    [[nodiscard]] std::optional<context::TargetContext> revalidate_target(const core::RuntimeSnapshot& snapshot,
        const protocol_native::ControlSelection& controls, const integration::PromptTarget& retained) {
        return conversation_target(snapshot, controls, &retained, nullptr);
    }

    // Voice retarget follow-up under the voice turn's frozen controls: the named NPC (actor OR present Item NPC)
    // if it still passes hearing checks, otherwise the original listener (`kept`); empty when neither can hear.
    [[nodiscard]] std::optional<context::TargetContext> retarget_listener(const core::RuntimeSnapshot& snapshot,
        const protocol_native::ControlSelection& controls, const protocol_native::Identity& named,
        const protocol_native::Identity& original, bool& kept,
        bool* target_is_object = nullptr, bool* target_is_private = nullptr) {
        if (target_is_object) *target_is_object = false;
        if (target_is_private) *target_is_private = false;
        if (snapshot.generation() != session_.generation()) return {};
        const auto listener = [&](const protocol_native::Identity& wanted, bool& is_obj,
                                  bool& is_priv) -> std::optional<context::TargetContext> {
            is_obj = false;
            is_priv = false;
            const auto key = actor_key(wanted);
            for (const auto& actor : snapshot.actors()) {
                if (actor.name().empty() || actor_key(identity(actor)) != key) continue;
                const integration::PromptTarget candidate{session_, actor.form_id(), actor.base_form_id(), actor.origin_plugin(),
                    actor.base_origin_plugin(), actor.playthrough_id(), actor.name(), true, controls.mode, controls.model_slot, true};
                return conversation_target(snapshot, controls, &candidate, nullptr);
            }
            if ((controls.mode == "STANDARD" || controls.mode == "SHOUT") &&
                controls.audience == protocol_native::AudienceIntent::normal) {
                for (const auto& choice : object_choices(snapshot, controls)) {
                    if (actor_key(identity(choice.target)) == key) {
                        is_obj = true;
                        is_priv = choice.is_private;
                        return choice.target;
                    }
                }
            }
            return {};
        };
        bool named_obj{}, named_priv{};
        auto result = listener(named, named_obj, named_priv);
        kept = !result;
        if (result) {
            if (target_is_object) *target_is_object = named_obj;
            if (target_is_private) *target_is_private = named_priv;
            return result;
        }
        bool orig_obj{}, orig_priv{};
        auto fallback = listener(original, orig_obj, orig_priv);
        if (fallback) {
            if (target_is_object) *target_is_object = orig_obj;
            if (target_is_private) *target_is_private = orig_priv;
        }
        return fallback;
    }

    // Pointed subject for diary and portrait commands: availability only, no cooldown or range policy.
    [[nodiscard]] static std::optional<context::TargetContext> pointed_subject(const core::RuntimeSnapshot& snapshot) {
        const context::PlaythroughIdentity playthrough{snapshot.player().playthrough_id()};
        const auto eligible = [](const core::ActorSnapshot& actor) {
            return targeting::dialogue_actor_available(actor);
        };
        if (snapshot.variant() == core::RuntimeVariant::flat) {
            return targeting::select_flat_crosshair(snapshot, playthrough, {}, eligible).target;
        }
        const auto now = core::SnapshotClock::now();
        auto selected = targeting::select_vr_controller_ray(
            snapshot, playthrough, targeting::Hand::right, now, {}, eligible);
        if (!selected.target) {
            selected = targeting::select_vr_hmd_gaze(snapshot, playthrough, now, {}, eligible);
        }
        return std::move(selected.target);
    }

    // External request/prompt actor: the bounded scene lookup plus cooldown, hostility and combat policy.
    [[nodiscard]] const core::ActorSnapshot* external_actor(const core::RuntimeSnapshot& snapshot, std::uint32_t form_id,
                                                            core::SnapshotClock::time_point now) {
        const auto* actor = integration::external_actor(snapshot, form_id, now,
            configuration_.activation.automatic_hearing_distance);
        if (!actor || on_cooldown(actor_key(identity(*actor)), now) ||
            (configuration_.activation.children_mode == config::ChildActivationMode::off &&
             targeting::is_child_actor(*actor)) ||
            (!configuration_.activation.include_hostile && actor->hostile_to_player()) ||
            (actor->in_combat() && !configuration_.behavior.enable_combat_dialogue)) return nullptr;
        return actor;
    }

private:
    // Game-thread classification after capture starts or open-microphone speech flags change.
    void publish_voice_activity() noexcept {
        voice_active_.store(ambient_player_voice_active(microphone_.recording(), open_mic_passive_recording_,
            open_mic_voice_detected_), std::memory_order_release);
    }

    // Capture has definitively stopped; safe from teardown without reading game-thread state.
    void publish_voice_inactive() noexcept { voice_active_.store(false, std::memory_order_release); }

    // Explains a failed Everyone admission; nothing is sent. False leaves Normal's existing message to the caller.
    bool refuse_everyone(const protocol_native::ControlSelection& controls, const integration::PromptTarget* anchor) {
        if (controls.audience == protocol_native::AudienceIntent::normal) return false;
        if (controls.audience == protocol_native::AudienceIntent::everyone_unconfirmed)
            notify_("SYNTH Everyone audience is not confirmed by the server; nothing was sent");
        else if (anchor)
            notify_("SYNTH Everyone: " + anchor->display_name + " is no longer an eligible listener; nothing was sent");
        else
            notify_("SYNTH Everyone: no eligible NPC is within hearing range; nothing was sent");
        return true;
    }

    // Object NPCs: the aimed or held object NPC for an ordinary Standard or Shout line to one listener, unless a retained
    // draft names an actor the player pointed at. Whisper, Close, Everyone, /talk and untargeted modes keep actors.
    [[nodiscard]] std::optional<context::TargetContext> object_npc_target(const core::RuntimeSnapshot& snapshot,
        const protocol_native::ControlSelection& controls, protocol_native::TextIntent intent,
        const integration::PromptTarget* retained, bool* is_private = nullptr) const {
        if (is_private) *is_private = false;
        if (!object_route_.aimed || snapshot.generation() != session_.generation() ||
            (controls.mode != "STANDARD" && controls.mode != "SHOUT") ||
            controls.audience != protocol_native::AudienceIntent::normal || intent != protocol_native::TextIntent::unmarked ||
            (retained && (!retained->nearby_conversation || !retained->nearest_fallback))) return std::nullopt;
        return object_route_.aimed(snapshot, is_private);
    }

    [[nodiscard]] double object_hearing_range(const core::RuntimeSnapshot& snapshot,
                                              const protocol_native::ControlSelection& controls) const noexcept {
        return targeting::conversation_range(snapshot.world() && snapshot.world()->interior
            ? configuration_.activation.interior_hearing_distance
            : configuration_.activation.exterior_hearing_distance, controls.mode, snapshot.player().sneaking());
    }

    // Actor-only helper shared by bind_voice_target and prepare_chat_target.
    [[nodiscard]] std::optional<integration::PromptTarget> prepare_actor_chat_target(
        const Snapshot& snapshot, const Controls& current_controls, bool allow_direct_deactivated) {
        if (!snapshot || snapshot->generation() != session_.generation()) return {};
        const auto controls = current_controls();
        bool nearby{};
        if (controls.audience == protocol_native::AudienceIntent::normal && client_.manual_group_ready() &&
            controls.mode != "NARRATOR" && controls.mode != "INJECTION_LOG") {
            std::scoped_lock lock{group_mutex_};
            if (listener_) {
                if (!conversation_target(*snapshot, controls, &*listener_, nullptr)) {
                    const bool deactivated_listener = std::ranges::any_of(snapshot->actors(), [&](const auto& actor) {
                        return listener_->matches(actor) && is_deactivated(actor_key(identity(actor)));
                    });
                    listener_.reset();
                    if (!allow_direct_deactivated || !deactivated_listener) return {};
                } else {
                    auto selected = *listener_;
                    selected.conversation_mode = controls.mode;
                    selected.conversation_model_slot = controls.model_slot;
                    return selected;
                }
            }
        }
        const auto selected = conversation_target(*snapshot, controls, nullptr, &nearby, false, allow_direct_deactivated);
        if (!selected) return {};
        for (const auto& actor : snapshot->actors()) {
            if (context::identity_of(actor) == selected->identity()) {
                integration::PromptTarget target{session_, actor.form_id(), actor.base_form_id(),
                    actor.origin_plugin(), actor.base_origin_plugin(), actor.playthrough_id(), actor.name(), true,
                    controls.mode, controls.model_slot, nearby};
                target.nearest_fallback = nearby && controls.audience == protocol_native::AudienceIntent::normal;
                if (target.nearest_fallback) target.joining = joining(actor);
                if (core::runtime_form_id(actor.form_id())) target.runtime_id = core::runtime_actor_store().id_for(actor.form_id());
                return target;
            }
        }
        return {};
    }

    // Carried inventory object NPC fallback: only consulted after human actor targeting finds no eligible actor,
    // and never when the player is directly aiming at an actor.
    [[nodiscard]] std::optional<context::TargetContext> carried_object_npc_target(const core::RuntimeSnapshot& snapshot,
        const protocol_native::ControlSelection& controls, protocol_native::TextIntent intent,
        const integration::PromptTarget* retained, bool* is_private = nullptr) const {
        if (is_private) *is_private = false;
        if (!object_route_.carried || snapshot.generation() != session_.generation() ||
            snapshot.picked_actor_form_id().value_or(0) != 0 ||
            (controls.mode != "STANDARD" && controls.mode != "SHOUT") ||
            controls.audience != protocol_native::AudienceIntent::normal || intent != protocol_native::TextIntent::unmarked ||
            (retained && (!retained->nearby_conversation || !retained->nearest_fallback))) return std::nullopt;
        return object_route_.carried(snapshot, is_private);
    }

    // Nearest world OR carried object NPC fallback when no human actor is in range (
    // a nearby world object on a table answers too, not only carried items).
    [[nodiscard]] std::optional<context::TargetContext> nearest_object_npc_target(const core::RuntimeSnapshot& snapshot,
        const protocol_native::ControlSelection& controls, protocol_native::TextIntent intent,
        const integration::PromptTarget* retained, bool* is_private = nullptr) const {
        if (is_private) *is_private = false;
        if (snapshot.generation() != session_.generation() ||
            snapshot.picked_actor_form_id().value_or(0) != 0 ||
            (controls.mode != "STANDARD" && controls.mode != "SHOUT") ||
            controls.audience != protocol_native::AudienceIntent::normal || intent != protocol_native::TextIntent::unmarked ||
            (retained && (!retained->nearby_conversation || !retained->nearest_fallback))) return std::nullopt;
        if (object_route_.nearest) {
            return object_route_.nearest(snapshot, object_hearing_range(snapshot, controls), is_private);
        }
        return carried_object_npc_target(snapshot, controls, intent, retained, is_private);
    }

    // Player conversation only: commands retain their existing pointed/explicit selection semantics.
    [[nodiscard]] std::optional<context::TargetContext> conversation_target(
        const core::RuntimeSnapshot& snapshot, const protocol_native::ControlSelection& controls,
        const integration::PromptTarget* retained, bool* nearby, bool automatic = false,
        bool allow_direct_deactivated = false) {
        if (snapshot.generation() != session_.generation()) return {};
        const context::PlaythroughIdentity playthrough{snapshot.player().playthrough_id()};
        const auto now = core::SnapshotClock::now();
        auto origin = snapshot.player_pose().position();
        if (snapshot.variant() == core::RuntimeVariant::vr) {
            if (!snapshot.hmd_pose() || !snapshot.hmd_pose()->fresh_at(now) ||
                snapshot.hmd_pose()->frame() != snapshot.frame()) return {};
            origin = snapshot.hmd_pose()->pose().position();
        }
        const auto range = targeting::conversation_range(snapshot.world() && snapshot.world()->interior
            ? configuration_.activation.interior_hearing_distance
            : configuration_.activation.exterior_hearing_distance, controls.mode, snapshot.player().sneaking());
        // VR selects from the HMD, but the server-visible Whisper/Close radius is measured from the body pose.
        // A narrow addressed actor must satisfy both so context capture cannot omit the selected target.
        const bool narrow = controls.mode == "WHISPER" || controls.mode == "CLOSE";
        const auto direct_eligible = [&](const core::ActorSnapshot& actor) {
            const auto key = actor_key(identity(actor));
            return actor.conversation_area_available() && targeting::dialogue_actor_available(actor) &&
                targeting::child_activation_allowed(actor, configuration_.activation.children_mode, false) &&
                (!narrow || targeting::distance(snapshot.player_pose().position(), actor.position()) <= range) &&
                !(configuration_.behavior.scene_safety && actor.talking_to_player()) &&
                (allow_direct_deactivated || !is_deactivated(key)) &&
                !on_cooldown(key, now);
        };
        const auto nearby_eligible = [&](const core::ActorSnapshot& actor) {
            return direct_eligible(actor) &&
                !is_deactivated(actor_key(identity(actor))) &&
                targeting::child_activation_allowed(actor, configuration_.activation.children_mode, true) &&
                (configuration_.activation.include_hostile || !actor.hostile_to_player()) &&
                (configuration_.behavior.enable_combat_dialogue || !actor.in_combat()) &&
                targeting::automatic_actor_class_supported(actor.race(), configuration_.activation.include_creatures) &&
                targeting::player_speech_audible(range, targeting::distance(origin, actor.position()),
                                                 actor.hearing_path_clear());
        };
        // Everyone ignores crosshair, ray and gaze. Its one transport anchor must be an actual Standard/Shout hearer
        // under the nearby rules, from both the selection origin and the body pose the published context measures.
        const bool everyone = controls.audience == protocol_native::AudienceIntent::everyone;
        if (controls.audience == protocol_native::AudienceIntent::everyone_unconfirmed ||
            (everyone && !protocol_native::everyone_audience_mode(controls.mode))) return {};
        const auto everyone_hearer = [&](const core::ActorSnapshot& actor) {
            return nearby_eligible(actor) &&
                targeting::player_speech_audible(range, targeting::distance(snapshot.player_pose().position(), actor.position()),
                                                 actor.hearing_path_clear());
        };
        if (retained) {
            if (retained->session.is_cancelled() || retained->session.generation() != snapshot.generation()) return {};
            for (const auto& actor : snapshot.actors()) {
                if (!retained->matches(actor) || !direct_eligible(actor) ||
                    (!retained->runtime_id.empty() && retained->runtime_id != core::runtime_actor_store().id_for(actor.form_id())) ||
                    (retained->nearby_conversation && !nearby_eligible(actor)) || (everyone && !everyone_hearer(actor))) continue;
                const auto distance = targeting::distance(origin, actor.position());
                if (distance > range) return {};
                return context::TargetContext{context::identity_of(actor), actor.name(), actor.position(),
                    distance, snapshot.generation(), snapshot.frame()};
            }
            return {}; // A draft/recording never silently switches to another nearby actor.
        }
        if (everyone) {
            // Deterministic: nearest by body distance, then form identity; never one request per hearer.
            auto selected = targeting::select_nearest(snapshot, playthrough, snapshot.player_pose().position(), range,
                everyone_hearer);
            if (nearby) *nearby = selected.target.has_value();
            return std::move(selected.target);
        }
        const targeting::SelectionBounds bounds{range, 75.0};
        auto selected = targeting::select_conversation(snapshot, playthrough, now, bounds,
            [&](const core::ActorSnapshot& actor) { return !automatic && direct_eligible(actor); },
            [&](const core::ActorSnapshot& actor) {
                if (!nearby_eligible(actor)) return false;
                if (snapshot.variant() != core::RuntimeVariant::flat || controls.mode == "WHISPER") return true;
                const auto member = joining(actor);
                std::scoped_lock lock{group_mutex_};
                return members_.empty() || member != 0;
            }, nearby, configuration_.vr_input.voice_target);
        return std::move(selected.target);
    }

public:
    // Named listeners the nearest fallback could pick, nearest first: actors fill first, then present/carried
    // Item NPCs fill remaining slots up to limit (never offered while a manual Group Conversation is active).
    // Private Item NPCs are excluded by default so wire name_candidates never leak private identities on public turns;
    // local typed address matching passes include_private_objects = true.
    [[nodiscard]] std::vector<context::TargetContext> name_candidates(const core::RuntimeSnapshot& snapshot,
        const protocol_native::ControlSelection& controls, std::size_t limit,
        bool include_private_objects = false) {
        std::vector<context::TargetContext> result;
        for (const auto& actor : snapshot.actors()) {
            if (actor.name().empty()) continue;
            const integration::PromptTarget candidate{session_, actor.form_id(), actor.base_form_id(), actor.origin_plugin(),
                actor.base_origin_plugin(), actor.playthrough_id(), actor.name(), true, controls.mode, controls.model_slot, true};
            if (auto target = conversation_target(snapshot, controls, &candidate, nullptr)) result.push_back(std::move(*target));
        }
        std::ranges::sort(result, [](const auto& left, const auto& right) {
            return left.distance() < right.distance() ||
                (left.distance() == right.distance() && left.identity() < right.identity());
        });
        if (result.size() > limit) result.erase(result.begin() + static_cast<std::ptrdiff_t>(limit), result.end());
        if (result.size() < limit && group_size() == 0) {
            for (const auto& choice : object_choices(snapshot, controls)) {
                if (!include_private_objects && choice.is_private) continue;
                if (result.size() >= limit) break;
                if (choice.target.name().empty()) continue;
                if (std::ranges::any_of(result, [&](const auto& seen) { return seen.identity() == choice.target.identity(); }))
                    continue;
                result.push_back(choice.target);
            }
        }
        return result;
    }

private:
    // A unique opening name is direct even when it names the nearest actor or a present Item NPC. No match keeps
    // the target; two or more keep it too and say so. The text is never changed.
    [[nodiscard]] std::optional<context::TargetContext> addressed_target(const core::RuntimeSnapshot& snapshot,
        const protocol_native::ControlSelection& controls, std::string_view line, const context::TargetContext& current,
        bool* target_is_object = nullptr, bool* target_is_private = nullptr) {
        if (target_is_object) *target_is_object = false;
        if (target_is_private) *target_is_private = false;
        const auto objects = group_size() == 0 ? object_choices(snapshot, controls) : std::vector<ObjectChoice>{};
        std::optional<context::TargetContext> found;
        bool found_is_object{};
        bool found_is_private{};
        std::size_t matches{};
        for (auto& candidate : name_candidates(snapshot, controls, 16, true)) {
            if (!targeting::opens_with_address(line, candidate.name())) continue;
            ++matches;
            const auto obj = std::ranges::find_if(objects, [&](const ObjectChoice& choice) {
                return choice.target.identity() == candidate.identity();
            });
            found_is_object = obj != objects.end();
            found_is_private = found_is_object && obj->is_private;
            found = std::move(candidate);
        }
        if (matches > 1) {
            notify_("SYNTH: more than one nearby NPC has that name; speaking to " + current.name());
            return {};
        }
        if (!found) return {};
        if (target_is_object) *target_is_object = found_is_object;
        if (target_is_private) *target_is_private = found_is_private;
        if (found->identity() == current.identity()) return found;
        notify_("Speaking to " + found->name());
        return found;
    }

    struct AutoChatWatch final {
        std::uint64_t id{};
        runtime::RuntimeConversationActorRequest actor;
        core::CancellationToken turn;
        std::uint64_t frame{};
        core::SnapshotClock::time_point admitted_at{};
        core::SnapshotClock::time_point next_poll{};
    };

    const config::Config& configuration_;
    SynthClient& client_;
    tasks::TaskLanes& control_;
    const core::CancellationToken session_;
    mutable std::mutex group_mutex_;
    std::vector<integration::PromptTarget> members_;
    std::optional<integration::PromptTarget> listener_;
    std::optional<integration::PromptTarget> selected_object_;
    std::uint64_t next_joining_{};
    std::mutex turn_mutex_;
    core::CancellationSource turn_cancellation_;
    std::optional<core::CancellationSource> context_recovery_;
    bool close_capture_{};
    bool whisper_capture_{};
    bool private_object_capture_{};
    std::mutex conversation_mutex_;
    integration::ExternalConversationOwner external_owner_;
    std::unordered_map<std::string, core::SnapshotClock::time_point> conversation_cooldowns_;
    std::unordered_set<std::string> suppressed_rechat_actors_;
    std::shared_ptr<diagnostics::ConversationTrace> trace_;
    Notify notify_;
    mutable std::mutex deactivated_mutex_;
    DeactivatedPredicate is_deactivated_;
    // One calibration step per open mic frame; nothing is detected as speech meanwhile.
    void pump_calibration(core::SnapshotClock::time_point now) {
        switch (calibration_.feed(now, microphone_.recent_peak())) {
        case MicCalibration::Step::SPEAK_NOW:
            notify_("SYNTH microphone calibration: now speak normally for 4 seconds");
            break;
        case MicCalibration::Step::FINISHED:
            calibrated_sensitivity_ = calibration_.sensitivity();
            notify_("SYNTH microphone calibrated; saving the new open mic sensitivity");
            break;
        case MicCalibration::Step::FAILED:
            notify_("SYNTH microphone calibration failed: your voice was not clearly louder than the room");
            break;
        case MicCalibration::Step::NONE:
            break;
        }
    }

    input::NativeMicrophone microphone_;
    BargeInGate barge_in_;
    OpenMicLimit open_mic_limit_;
    MicCalibration calibration_;
    std::optional<std::uint32_t> calibrated_sensitivity_;
    core::SnapshotClock::time_point open_mic_retry_at_{};
    core::CancellationToken voice_turn_;
    std::optional<integration::PromptTarget> voice_target_;
    std::optional<context::ActorIdentity> voice_object_; // An object NPC chosen at speech admission.
    bool voice_object_private_{};
    ObjectNpcRoute object_route_;
    protocol_native::ControlSelection voice_controls_;
    core::SnapshotClock::time_point open_mic_started_at_{};
    core::SnapshotClock::time_point open_mic_last_voice_at_{};
    core::SnapshotClock::time_point open_mic_npc_audio_until_{};
    core::SnapshotClock::time_point ptt_started_at_{};
    bool open_mic_voice_detected_{};
    bool open_mic_passive_recording_{};
    bool loudness_speech_mode_{};
    std::optional<float> calibrated_speech_level_dbfs_{};
    std::atomic_bool voice_active_{};
    std::optional<AutoChatWatch> autochat_;
    std::uint64_t autochat_sequence_{};
};

}  // namespace synth::client
