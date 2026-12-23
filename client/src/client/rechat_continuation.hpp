#pragma once

#include "client/action_execution.hpp"
#include "client/context_publication.hpp"
#include "client/conversation_holds.hpp"
#include "client/dialogue_requests.hpp"
#include "client/player_dialogue.hpp"
#include "client/rechat_prefetch.hpp"
#include "client/social_task_execution.hpp"
#include "client/speech_delivery.hpp"
#include "client/synth_client.hpp"
#include "core/config.hpp"
#include "core/snapshot.hpp"
#include "core/conversation_trace.hpp"
#include "integration/prompt_target.hpp"
#include "presentation/dialogue_presentation.hpp"
#include "presentation/scene_admission.hpp"
#include "targeting/targeting.hpp"
#include "core/task_lanes.hpp"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <cstdint>
#include <exception>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <ranges>
#include <stdexcept>
#include <string>
#include <unordered_map>
#include <utility>
#include <vector>

namespace synth::client {

// Owns one session's NPC continuation (rechat): the pending parent, the fresh-scene capture request
// and the speculative prefetched child, the parent completion and delivery gates, the bounded
// fresh-scene retries, the child RPC scheduling, the speculative first-line media request and the
// social execution continuation hooks. RechatPrefetch remains the speculative buffer primitive.
//
// A parent is the last eligible NPC line of a followup-capable response. Only the completed
// response's final currently playing line may promote it to one speculative child; otherwise the
// delivered parent is captured again (scene contract) or queued directly (legacy servers). Child
// lines require parent delivery or an explicit negotiated timing offer, and a
// fresh scene revalidates every copied speaker and action actor without retargeting.
//
// Lock order is action queue, then rechat: the gates below run their rechat check inside
// ActionExecution::while_idle()/try_while_idle(). Otherwise the rechat lock is a leaf: it is never
// held across HTTP, a runtime call, publication, notification or line routing. No engine object is
// touched here; the host captures the fresh scene outside the session and passes a copied snapshot.
//
// The session keeps line routing, the response binding and its rollback and turn replacement; this
// object reaches them only through the route_line and notify callbacks. Retained actors revalidate
// through PlayerDialogue's exact selected-target policy. The session calls the hooks below from its
// pump, line handler, capture entry points, turn replacement, halt and conversation ending.
//
// Lifetimes: every borrowed owner, lane, flag and the trace outlive this object; it is declared after
// all of them. Network tasks queued here capture this object, copied snapshots, lines, bindings and
// the shared prefetch only; the session joins the network lane in its destructor body before any
// member is destroyed, and a rejected, expired or discarded task is destroyed unrun with its response
// guard released once. The speculative media job on the speech lane captures only the copied line and
// shared prefetch, never this object.
class RechatContinuation final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    using PerformerRoleProbe = std::function<std::optional<std::string>(std::uint32_t)>;
    // Routes a child line to the session line handler with allow_followup and its released prefetch.
    using RouteLine = std::function<void(const protocol_native::Line&, const Snapshot&, const core::CancellationToken&,
                                         bool, const std::shared_ptr<RechatPrefetch>&)>;

    // Present Item NPC resolved for public Rechat participation (private objects are strictly refused).
    struct ObjectRechatParticipant final {
        std::uint32_t form_id{};
        std::uint32_t base_form_id{};
        std::uint32_t location_form_id{};
        std::string origin_plugin;
        std::string base_origin_plugin;
        std::string playthrough_id;
        std::string name;
        bool is_private{};
    };
    using ObjectRechatResolver = std::function<std::optional<ObjectRechatParticipant>(
        const core::RuntimeSnapshot&, const protocol_native::Identity&)>;

    struct Dependencies final {
        const config::Config& configuration;
        SynthClient& client;
        tasks::TaskLanes& network;
        DialogueRequests& requests;
        SpeechDelivery& speech;
        ContextPublication& context;
        SocialTaskExecution& social;
        ActionExecution& actions;
        PlayerDialogue& dialogue;
        ConversationHolds& holds;
        diagnostics::ConversationTrace& trace;
        const std::atomic_bool& terminal;
        const std::atomic_bool& paused;
        RouteLine route_line;
        Notify notify;
    };

    explicit RechatContinuation(Dependencies dependencies)
        : configuration_{dependencies.configuration},
          client_{dependencies.client},
          network_{dependencies.network},
          requests_{dependencies.requests},
          speech_{dependencies.speech},
          context_{dependencies.context},
          social_{dependencies.social},
          actions_{dependencies.actions},
          dialogue_{dependencies.dialogue},
          conversation_holds_{dependencies.holds},
          trace_{dependencies.trace},
          terminal_{dependencies.terminal},
          paused_{dependencies.paused},
          route_line_{std::move(dependencies.route_line)},
          notify_{std::move(dependencies.notify)} {
        if (!route_line_ || !notify_)
            throw std::invalid_argument{"rechat continuation requires line and notification sinks"};
    }

    RechatContinuation(const RechatContinuation&) = delete;
    RechatContinuation& operator=(const RechatContinuation&) = delete;

    // Game thread only: captures live performer_role right before queuing a rechat trigger.
    void set_performer_role_probe(PerformerRoleProbe probe) {
        std::scoped_lock lock{mutex_};
        performer_role_probe_ = std::move(probe);
    }

    // Any thread: installs the Item NPC resolver that allows public Item NPCs to open and join Rechat
    // while keeping private Item NPCs strictly excluded.
    void set_object_npc_resolver(ObjectRechatResolver resolver) {
        std::scoped_lock lock{mutex_};
        object_resolver_ = std::move(resolver);
    }

    // Any thread, plain IDs only: ends a pending, captured, or prefetched Rechat exchange whose object speaker
    // or watched object reference unloaded, moved, or changed containers.
    [[nodiscard]] bool on_object_changed(std::uint32_t ref_form_id, std::uint32_t base_form_id) {
        if (ref_form_id == 0 && base_form_id == 0) return false;
        const auto matches = [&](const PendingRechat& item) {
            if (!item.is_object) return false;
            const bool ref_hit = ref_form_id != 0 &&
                (item.target.form_id == ref_form_id || item.object_location_form_id == ref_form_id);
            const bool base_hit = base_form_id != 0 && item.object_base_form_id == base_form_id;
            return ref_hit || base_hit;
        };
        bool cancelled{};
        std::scoped_lock lock{mutex_};
        if (pending_ && matches(*pending_)) {
            pending_.reset();
            cancelled = true;
        }
        if (capture_ && matches(*capture_)) {
            if (capture_->prefetch) capture_->prefetch->cancel();
            capture_.reset();
            cancelled = true;
        }
        if (prefetched_ && matches(*prefetched_)) {
            if (prefetched_->prefetch) prefetched_->prefetch->cancel();
            prefetched_.reset();
            cancelled = true;
        }
        return cancelled;
    }

    // Turn replacement and hard halt drop every parent, capture and speculative child.
    void clear() {
        std::scoped_lock lock{mutex_};
        pending_.reset();
        capture_.reset();
        if (prefetched_) prefetched_->prefetch->cancel();
        prefetched_.reset();
    }

    // Ending a conversation drops only that actor's continuation.
    void forget(const std::string& key) {
        std::scoped_lock lock{mutex_};
        if (pending_ && actor_key(pending_->actor) == key) {
            pending_.reset();
        }
        if (capture_ && actor_key(capture_->actor)==key) capture_.reset();
        if (prefetched_ && actor_key(prefetched_->actor)==key) {
            prefetched_->prefetch->cancel();
            prefetched_.reset();
        }
    }

    // Ambient gate: true only while no action is queued and no continuation exists.
    [[nodiscard]] bool idle() {
        return actions_.while_idle([&] {
            std::scoped_lock lock{mutex_};
            return !pending_ && !capture_ && !prefetched_;
        });
    }

    // Nonblocking frame-rate variant; a contended action or rechat lock reads as busy.
    [[nodiscard]] bool try_idle() {
        return actions_.try_while_idle([&] {
            std::unique_lock rechat{mutex_,std::try_to_lock};
            return rechat.owns_lock() && !pending_ && !capture_ && !prefetched_;
        });
    }

    // End only the matching direct reply, leaving any replacement turn intact.
    void drop_direct_parent(const protocol_native::Line& line) {
        std::scoped_lock lock{mutex_};
        if (pending_ && pending_->parent.request_id==line.request_id &&
            pending_->binding.sequence==line.context_sequence) {
            pending_.reset();
        }
    }

    void complete_parent(const std::string& request_id, bool complete) {
        std::scoped_lock lock{mutex_};
        if (pending_ && pending_->parent.request_id == request_id)
            pending_->response_complete = complete;
    }

    // Called for each followup-capable NPC-identity dialogue line after its caption is queued.
    void observe_speaker(const protocol_native::Line& line, const protocol_native::Identity& actor, const Snapshot& snapshot,
                         const core::CancellationToken& cancellation, const presentation::DialogueCaptions::Caption& caption,
                         ContextBinding binding) {
        if (actor_key(actor) == actor_key(identity(snapshot->player()))) return;
        // A later ineligible NPC line must not leave an earlier line as the continuation parent.
        {
            std::scoped_lock lock{mutex_};
            pending_.reset();
            capture_.reset();
        }
        const auto* said_line = std::get_if<protocol_native::Dialogue>(&line.payload);
        if ((said_line && said_line->music_song) ||
            client_.rechat_blocked(line.turn_id) ||
            whisper_turn_blocked(cancellation, binding, line.generation, line.context_sequence) ||
            dialogue_.is_private_object(actor) ||
            dialogue_.is_deactivated(actor_key(actor))) return;
        const auto current_actor = std::ranges::find_if(
            snapshot->actors(), [&](const core::ActorSnapshot& candidate) {
                return actor_key(identity(candidate)) == actor_key(actor);
            });
        if (current_actor != snapshot->actors().end() &&
            targeting::dialogue_actor_available(*current_actor) &&
            !dialogue_.consume_rechat_suppression(actor_key(actor)) &&
            !dialogue_.on_cooldown(actor_key(actor), core::SnapshotClock::now())) {
            std::scoped_lock lock{mutex_};
            pending_ = PendingRechat{actor, snapshot,
                std::move(binding),
                {line.request_id, line.line_id}, caption};
            // The per-line offer permits overlap only. Serial delivery still requires the exact accepted receipt.
            const auto* said = std::get_if<protocol_native::Dialogue>(&line.payload);
            pending_->receipt_gated = said && (said->receipt_required || said->native_turn);
            pending_->prepare = said && said->receipt_required && !said->native_turn && caption->on_terminal &&
                said->timing == protocol_native::Dialogue::Timing::prepare && client_.timed_rechat_ready();
            pending_->target={cancellation,current_actor->form_id(),current_actor->base_form_id(),
                current_actor->origin_plugin(),current_actor->base_origin_plugin(),current_actor->playthrough_id(),
                current_actor->name(),true};
            if (core::runtime_form_id(current_actor->form_id())) {
                pending_->target.runtime_id = core::runtime_actor_store().id_for(current_actor->form_id());
                if (pending_->target.runtime_id.empty()) pending_.reset();
            }
            return;
        }
        // Public Item NPCs open and participate in Rechat like NPCs; private Item NPCs stay strictly excluded.
        // Objects also never open Rechat while a manual Group Conversation is active.
        if (current_actor == snapshot->actors().end() && dialogue_.group_size() == 0) {
            const auto obj = resolve_public_object(*snapshot, actor);
            if (obj && !obj->is_private &&
                !dialogue_.consume_rechat_suppression(actor_key(actor)) &&
                !dialogue_.on_cooldown(actor_key(actor), core::SnapshotClock::now())) {
                std::scoped_lock lock{mutex_};
                pending_ = PendingRechat{actor, snapshot,
                    std::move(binding),
                    {line.request_id, line.line_id}, caption};
                const auto* said = std::get_if<protocol_native::Dialogue>(&line.payload);
                pending_->receipt_gated = said && (said->receipt_required || said->native_turn);
                pending_->prepare = said && said->receipt_required && !said->native_turn && caption->on_terminal &&
                    said->timing == protocol_native::Dialogue::Timing::prepare && client_.timed_rechat_ready();
                pending_->target = {cancellation, obj->form_id, obj->base_form_id,
                    obj->origin_plugin, obj->base_origin_plugin, obj->playthrough_id, obj->name, true};
                pending_->is_object = true;
                pending_->object_base_form_id = obj->base_form_id;
                pending_->object_location_form_id = obj->location_form_id;
            }
        }
    }

    // Game pump: a speculative child owns the pump until it is captured or invalid. True means return.
    [[nodiscard]] bool pump_prefetched() {
        std::scoped_lock lock{mutex_};
        if (!prefetched_) return false;
        auto& deferred = *prefetched_;
        const auto now = tasks::TaskLanes::Clock::now();
        if (deferred.prefetch->invalid(now)) prefetched_.reset();
        else if (runtime_paused() || dialogue_.voice_active()) return true;
        else if (const auto released = parent_released(deferred); released == false) {
            deferred.prefetch->cancel();
            prefetched_.reset();
        } else if (auto lines = deferred.prefetch->take(now, client_.timed_rechat_ready(),
                       deferred.prepare, released == true)) {
            // Only a completed, explicit refusal before reservation permits a new serial request.
            if (deferred.prepare && released == true && lines->size() == 3 &&
                std::holds_alternative<protocol_native::Start>(lines->front().payload) &&
                std::holds_alternative<protocol_native::End>(lines->back().payload)) {
                const auto* status = std::get_if<protocol_native::Status>(&(*lines)[1].payload);
                if (status && status->code == "rechat_complete" && status->detail == "wait_for_receipt") {
                    if (pending_ || capture_) {
                        deferred.prefetch->cancel();
                        prefetched_.reset();
                        return true;
                    }
                    deferred.binding.cancellation = deferred.caption->cancellation;
                    deferred.prefetch->cancel();
                    deferred.prefetch.reset();
                    deferred.prepare = false;
                    pending_ = std::move(deferred);
                    prefetched_.reset();
                    return true;
                }
            }
            deferred.prefetched_lines = std::move(*lines);
            capture_ = std::move(deferred);
            prefetched_.reset();
        }
        return true;
    }

    // Game pump after pause/voice gates. Only the completed response's final currently playing line
    // may authorize one speculative child. True means the parent was promoted and the pump returns.
    [[nodiscard]] bool promote_playing_parent() {
        if (!client_.rechat_scene_ready() || requests_.responses() != 0 ||
            actions_.active() != 0 || speech_.jobs_active() ||
            !speech_.captions_idle()) return false;
        std::optional<ContextBinding> pending_binding;
        {
            std::scoped_lock lock{mutex_};
            if (pending_) pending_binding = pending_->binding;
        }
        if (pending_binding && whisper_turn_blocked(pending_binding->cancellation, *pending_binding)) {
            std::scoped_lock lock{mutex_};
            if (pending_ && pending_->binding.sequence == pending_binding->sequence &&
                pending_->binding.generation == pending_binding->generation) {
                pending_.reset();
                capture_.reset();
            }
            return false;
        }
        const auto playing = speech_.playback_frame();
        // Lock order is action queue, then rechat; no action may be queued while the parent is promoted.
        return actions_.while_idle([&] {
            std::scoped_lock lock{mutex_};
            if (!capture_ && pending_ && (!pending_->receipt_gated || pending_->prepare) && playing &&
                playing->caption == pending_->caption && pending_->response_complete &&
                !pending_->caption->music_song &&
                !pending_->binding.cancellation.is_cancelled() &&
                pending_->caption->delivery->load(std::memory_order_acquire) == presentation::DialogueDelivery::playing) {
                pending_->prefetch = std::make_shared<RechatPrefetch>(pending_->caption,
                    tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{request_timeout_ms() * 2ULL});
                capture_ = std::move(pending_);
                pending_.reset();
                return true;
            }
            return false;
        });
    }

    // Game pump once speech, responses and actions are idle. True when a delivered parent was taken.
    [[nodiscard]] bool pump_delivered_parent(std::uint64_t generation) {
        std::optional<PendingRechat> rechat;
        {
            std::scoped_lock lock{mutex_};
            if (pending_ && (pending_->binding.cancellation.is_cancelled() ||
                !pending_->snapshot || pending_->snapshot->generation().value() != generation ||
                pending_->caption->delivery->load(std::memory_order_acquire) == presentation::DialogueDelivery::discarded)) {
                pending_.reset();
                capture_.reset();
            }
            const auto released = pending_ && pending_->response_complete ? parent_released(*pending_) : std::optional<bool>{};
            if (pending_ && released.has_value() && !*released) {
                trace_.record(diagnostics::ConversationStage::continuation_scene_rejected,pending_->binding.generation,
                    pending_->binding.sequence,pending_->parent.request_id,pending_->parent.line_id);
                pending_.reset();
                capture_.reset();
            }
            if (pending_ && released == true) {
                rechat = std::move(pending_);
                pending_.reset();
                capture_.reset();
            }
        }
        if (!rechat) return false;
        if (whisper_turn_blocked(rechat->binding.cancellation, rechat->binding)) return false;
        if (client_.rechat_scene_ready()) {
            std::scoped_lock lock{mutex_};
            capture_=std::move(rechat);
        } else if (!client_.uses_rechat_scene_contract()) {
            rechat->performer_role = probe_performer_role(rechat->target.form_id);
            queue(std::move(*rechat));
        }
        return true;
    }

    // A menu may close again before the network lane observes the paused flag.
    void on_pause_started() noexcept { pause_revision_.fetch_add(1, std::memory_order_release); }

    // The host captures outside the session: a game-thread capture can retire the whole session.
    [[nodiscard]] std::optional<integration::PromptTarget> capture_target() {
        std::scoped_lock lock{mutex_};
        if (capture_ && (capture_->binding.cancellation.is_cancelled() ||
            (capture_->prefetch && capture_->prefetch->invalid(core::SnapshotClock::now())))) {
            if (capture_->prefetch) capture_->prefetch->cancel();
            capture_.reset();
        }
        if (capture_) capture_->pause_revision = pause_revision_.load(std::memory_order_acquire);
        if (runtime_paused() || dialogue_.voice_active()) return {};
        return capture_ ? std::optional{capture_->target} : std::nullopt;
    }

    void submit_capture(Snapshot snapshot, const integration::PromptTarget& target) {
        std::optional<PendingRechat> rechat;
        {
            std::scoped_lock lock{mutex_};
            rechat=std::move(capture_);
            capture_.reset();
        }
        if (rechat && runtime_paused() && !rechat->binding.cancellation.is_cancelled() &&
            !terminal_.load(std::memory_order_acquire)) {
            std::scoped_lock lock{mutex_};
            capture_=std::move(rechat);
            return;
        }
        if (!rechat || !snapshot || target.session.is_cancelled() ||
            rechat->binding.cancellation.is_cancelled() || runtime_paused() ||
            terminal_.load(std::memory_order_acquire)) {
            if (rechat && rechat->prefetch) rechat->prefetch->cancel();
            return;
        }
        const auto now=core::SnapshotClock::now();
        const auto& previous=*rechat->snapshot;
        if (snapshot->generation()!=previous.generation() || snapshot->variant()!=previous.variant() ||
            now<snapshot->captured_at() || snapshot->captured_at()<previous.captured_at() ||
            now-snapshot->captured_at()>std::chrono::seconds{2} ||
            !snapshot->world() || !previous.world() ||
            !presentation::same_presentation_scene(*previous.world(),*snapshot->world()) ||
            actor_key(identity(snapshot->player()))!=actor_key(identity(previous.player())) ||
            target.form_id!=rechat->target.form_id ||
            (rechat->is_object ? !resolve_public_object(*snapshot, rechat->actor).has_value()
                               : !retained_target(*snapshot,rechat->target))) {
            trace_.record(diagnostics::ConversationStage::continuation_scene_rejected,rechat->binding.generation,
                rechat->binding.sequence,rechat->parent.request_id,rechat->parent.line_id);
            if (rechat->prefetch) rechat->prefetch->cancel();
            return;
        }
        if (client_.rechat_blocked(rechat->binding.turn_id) ||
            whisper_turn_blocked(rechat->binding.cancellation, rechat->binding)) {
            if (rechat->prefetch) rechat->prefetch->cancel();
            return;
        }
        if (rechat->prefetched_lines) {
            // Revalidate every copied speaker, listener and action actor against the release capture, without retargeting.
            const auto available = [&](const protocol_native::Identity& actor) {
                const auto key = actor_key(actor);
                if (key == actor_key(identity(previous.player()))) return true;
                const auto found = std::ranges::find_if(previous.actors(), [&](const auto& candidate) {
                    return actor_key(identity(candidate)) == key;
                });
                if (found == previous.actors().end()) {
                    return resolve_public_object(*snapshot, actor).has_value();
                }
                integration::PromptTarget retained{rechat->binding.cancellation,found->form_id(),found->base_form_id(),
                    found->origin_plugin(),found->base_origin_plugin(),found->playthrough_id(),found->name(),true};
                if (core::runtime_form_id(found->form_id())) {
                    const auto saved = rechat->runtime_ids.find(found->form_id());
                    if (saved == rechat->runtime_ids.end() || saved->second.empty()) return false;
                    retained.runtime_id = saved->second;
                }
                return retained_target(*snapshot,retained);
            };
            for (const auto& line : *rechat->prefetched_lines) {
                if (const auto* speech = std::get_if<protocol_native::Dialogue>(&line.payload)) {
                    const auto* speaker = std::get_if<protocol_native::Identity>(&speech->speaker);
                    if ((speaker && !available(*speaker)) || (speech->listener && !available(*speech->listener))) {
                        rechat->prefetch->cancel();
                        return;
                    }
                }
                if (const auto* action = std::get_if<protocol_native::Action>(&line.payload)) {
                    if (!available(action->actor) || (action->target && !available(*action->target))) {
                        rechat->prefetch->cancel();
                        return;
                    }
                }
            }
            if (rechat->prefetch->invalid(now)) return;
            const auto buffered = rechat->prefetch;
            const auto token = buffered->token();
            const auto accepted = network_.try_submit("network", tasks::TaskClass::current_turn,
                now + std::chrono::milliseconds{request_timeout_ms()}, token,
                requests_.track_response(
                    [this, snapshot = std::move(snapshot), deferred = std::move(*rechat)](const core::CancellationToken& cancellation) mutable {
                        const auto& prefetch = deferred.prefetch;
                        const auto release_time = core::SnapshotClock::now();
                        if (terminal_.load(std::memory_order_acquire) || cancellation.is_cancelled() ||
                            client_.rechat_blocked(deferred.binding.turn_id) || prefetch->invalid(release_time)) {
                            prefetch->cancel();
                            return;
                        }
                        // A menu can open after the release capture but before this worker runs.
                        // Retain the completed response and recapture on resume. Never repeat its RPC.
                        if (runtime_paused() || deferred.pause_revision != pause_revision_.load(std::memory_order_acquire) ||
                            release_time - snapshot->captured_at() > std::chrono::seconds{2}) {
                            defer_capture(std::move(deferred));
                            return;
                        }
                        if (!prefetch->release(release_time)) return;
                        for (const auto& line : *deferred.prefetched_lines) {
                            if (cancellation.is_cancelled() || client_.rechat_blocked(line.turn_id)) return;
                            route_line_(line, snapshot, cancellation, true, prefetch);
                        }
                    }));
            if (accepted != tasks::SubmitResult::accepted) buffered->cancel();
            return;
        }
        // The same dynamic reference and base can be reused while a speculative reply is in flight.
        if (rechat->prefetch) {
            rechat->runtime_ids.clear();
            for (const auto& actor : snapshot->actors()) {
                if (core::runtime_form_id(actor.form_id()))
                    rechat->runtime_ids.emplace(actor.form_id(), core::runtime_actor_store().id_for(actor.form_id()));
            }
        }
        rechat->performer_role = probe_performer_role(rechat->target.form_id);
        rechat->snapshot=std::move(snapshot);
        rechat->fresh_scene=true;
        queue(std::move(*rechat));
    }

    // Explicit client-side defense-in-depth: never initiate or continue Rechat after a WHISPER or private object NPC turn.
    // Published context state (recorded for both WHISPER and private_object publications) takes precedence over
    // turn-level capture state so subsequent non-private turns sharing turn_cancellation_ (such as bored or
    // auto_greeting) are never falsely blocked.
    [[nodiscard]] static bool whisper_turn_blocked(const ContextPublication& context,
                                                   PlayerDialogue& dialogue,
                                                   const core::CancellationToken& cancellation,
                                                   const ContextBinding& binding,
                                                   std::uint64_t line_generation = 0,
                                                   std::uint64_t line_sequence = 0) {
        const auto binding_state = context.whisper_context_state(binding.generation, binding.sequence);
        const auto line_state = line_sequence != 0
            ? context.whisper_context_state(line_generation, line_sequence)
            : std::nullopt;
        if (binding_state == true || line_state == true) return true;
        if (binding_state == false || line_state == false) return false;
        return dialogue.whisper_capture(cancellation) ||
               dialogue.whisper_capture(binding.cancellation) ||
               dialogue.private_object_capture(cancellation) ||
               dialogue.private_object_capture(binding.cancellation);
    }

private:
    // Atomically retain the emitted actor and parent with their copied world/cancellation owner.
    struct PendingRechat final {
        protocol_native::Identity actor;
        Snapshot snapshot;
        ContextBinding binding;
        protocol_native::RechatParent parent;
        presentation::DialogueCaptions::Caption caption;
        bool response_complete{};
        integration::PromptTarget target;
        bool fresh_scene{};
        unsigned scene_retries{};
        std::shared_ptr<RechatPrefetch> prefetch;
        std::optional<std::vector<protocol_native::Line>> prefetched_lines;
        bool receipt_gated{};
        bool prepare{};
        std::optional<tasks::TaskLanes::Clock::time_point> delivered_at;
        std::unordered_map<std::uint32_t, std::string> runtime_ids;
        std::uint64_t pause_revision{};
        std::optional<std::string> performer_role;
        bool is_object{};
        std::uint32_t object_base_form_id{};
        std::uint32_t object_location_form_id{};
    };

    [[nodiscard]] std::optional<ObjectRechatParticipant> resolve_public_object(
        const core::RuntimeSnapshot& snapshot, const protocol_native::Identity& actor) {
        ObjectRechatResolver resolver;
        {
            std::scoped_lock lock{mutex_};
            resolver = object_resolver_;
        }
        if (!resolver) return std::nullopt;
        auto found = resolver(snapshot, actor);
        if (!found || found->is_private) return std::nullopt;
        return found;
    }

    [[nodiscard]] std::optional<std::string> probe_performer_role(std::uint32_t form_id) {
        if (!client_.uses_music_performance_contract() || form_id == 0 || form_id == 0x14) return std::nullopt;
        PerformerRoleProbe probe;
        {
            std::scoped_lock lock{mutex_};
            probe = performer_role_probe_;
        }
        return probe ? probe(form_id) : std::nullopt;
    }

    [[nodiscard]] bool runtime_paused() const noexcept { return paused_.load(std::memory_order_acquire); }

    // Under mutex_. An ungated parent is released by its delivered caption, as before. A receipt-gated parent waits
    // (nullopt) for its exchanged receipt after delivery and is released only by an accepted heard outcome; any other
    // settled outcome, or no exchange within the response timeout, retires it (false) without fabricating delivery.
    [[nodiscard]] std::optional<bool> parent_released(PendingRechat& rechat) {
        if (!rechat.caption->delivered()) return std::nullopt;
        if (!rechat.receipt_gated) return true;
        if (const auto settled = speech_.receipt_settled(rechat.binding.generation, rechat.parent.request_id,
                rechat.parent.line_id)) return *settled;
        const auto now = tasks::TaskLanes::Clock::now();
        if (!rechat.delivered_at) rechat.delivered_at = now;
        if (now - *rechat.delivered_at > std::chrono::milliseconds{request_timeout_ms()}) return false;
        return std::nullopt;
    }

    [[nodiscard]] bool whisper_turn_blocked(const core::CancellationToken& cancellation,
                                            const ContextBinding& binding,
                                            std::uint64_t line_generation = 0,
                                            std::uint64_t line_sequence = 0) {
        return whisper_turn_blocked(context_, dialogue_, cancellation, binding, line_generation, line_sequence);
    }

    [[nodiscard]] std::uint64_t request_timeout_ms() const noexcept {
        return static_cast<std::uint64_t>(configuration_.behavior.ai_response_timeout_seconds) * 1000ULL;
    }

    [[nodiscard]] static protocol_native::Identity identity(const core::ActorSnapshot& actor) {
        return PlayerDialogue::identity(actor);
    }

    // True only if the retained actor is still a selectable dialogue target in this snapshot.
    [[nodiscard]] bool retained_target(const core::RuntimeSnapshot& snapshot, const integration::PromptTarget& retained) {
        return dialogue_.selected_target(snapshot, false, &retained).has_value();
    }

    [[nodiscard]] static std::string actor_key(const protocol_native::Identity& actor) {
        return PlayerDialogue::actor_key(actor);
    }

    // Retry a capture before dispatch or with a complete buffered response. Never replay a child RPC.
    void defer_capture(PendingRechat rechat) {
        std::scoped_lock lock{mutex_};
        if (rechat.binding.cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
            capture_ || pending_ || (prefetched_ && prefetched_->prefetch != rechat.prefetch) ||
            (!runtime_paused() && ++rechat.scene_retries > 2)) {
            if (rechat.prefetch) rechat.prefetch->cancel();
            trace_.record(diagnostics::ConversationStage::continuation_scene_rejected,rechat.binding.generation,
                rechat.binding.sequence,rechat.parent.request_id,rechat.parent.line_id);
            return;
        }
        prefetched_.reset();
        capture_=std::move(rechat);
    }

    void queue(PendingRechat rechat) {
        if (whisper_turn_blocked(rechat.binding.cancellation, rechat.binding)) {
            if (rechat.prefetch) rechat.prefetch->cancel();
            return;
        }
        const auto social_execution=social_.execution_for_request(rechat.parent.request_id);
        const auto prefetch = rechat.prefetch;
        if (rechat.prefetch) {
            rechat.binding.cancellation = rechat.prefetch->token();
            std::scoped_lock lock{mutex_};
            prefetched_ = rechat;
        }
        const auto binding = rechat.binding;
        const auto deadline = tasks::TaskLanes::Clock::now() +
                              std::chrono::milliseconds{request_timeout_ms() * 2ULL};
        const auto accepted = network_.try_submit(
            "network", tasks::TaskClass::current_turn, deadline, binding.cancellation,
            requests_.track_response(
            [this, rechat = std::move(rechat),social_execution](
                const core::CancellationToken& cancellation) mutable {
                if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;

                try {
                    if (whisper_turn_blocked(cancellation, rechat.binding)) {
                        if (rechat.prefetch) rechat.prefetch->cancel();
                        return;
                    }
                    if (rechat.prefetch && rechat.prefetch->invalid(core::SnapshotClock::now())) return;
                    if (rechat.fresh_scene) {
                        if (!client_.rechat_scene_ready()) {
                            if (rechat.prefetch) rechat.prefetch->cancel();
                            return;
                        }
                        if (runtime_paused() || core::SnapshotClock::now()-rechat.snapshot->captured_at()>std::chrono::seconds{2}) {
                            defer_capture(std::move(rechat));
                            return;
                        }
                        // Only this still-live turn may inherit Close; a later UI selection cannot widen its capture.
                        const protocol_native::ControlSelection capture_controls{
                            dialogue_.close_capture(cancellation) ? "CLOSE" : "", 1};
                        const auto publication=context_.publish(rechat.snapshot,rechat.actor,cancellation,
                            nullptr, {}, {}, {}, capture_controls);
                        if (publication.status==RequestStatus::complete && !cancellation.is_cancelled() &&
                            (runtime_paused() || core::SnapshotClock::now()-rechat.snapshot->captured_at()>std::chrono::seconds{2}) &&
                            !terminal_.load(std::memory_order_acquire)) {
                            // No child request exists yet. Recapture on resume, without spending a second round.
                            defer_capture(std::move(rechat));
                            return;
                        }
                        if (publication.status!=RequestStatus::complete || cancellation.is_cancelled() ||
                            runtime_paused() || core::SnapshotClock::now()-rechat.snapshot->captured_at()>std::chrono::seconds{2}) {
                            if (rechat.prefetch) rechat.prefetch->cancel();
                            return;
                        }
                        rechat.parent.scene_context_sequence=publication.context_binding.sequence;
                    }
                    if (client_.rechat_blocked(rechat.binding.turn_id) ||
                        whisper_turn_blocked(cancellation, rechat.binding)) {
                        if (rechat.prefetch) rechat.prefetch->cancel();
                        return;
                    }
                    // The parent may have been cut off while context publication was in flight.
                    if (rechat.prefetch && rechat.prefetch->invalid(core::SnapshotClock::now())) return;
                    trace_.record(diagnostics::ConversationStage::continuation_dispatch,rechat.binding.generation,
                        rechat.binding.sequence,rechat.parent.request_id,rechat.parent.line_id);
                    const auto outcome = client_.trigger(
                        "rechat", rechat.actor, [this, snapshot = rechat.snapshot, cancellation, prefetch = rechat.prefetch, parent_request=rechat.parent.request_id,social_execution](const protocol_native::Line& line) {
                            if (client_.rechat_blocked(line.turn_id)) {
                                if (prefetch) prefetch->cancel();
                                return;
                            }
                            social_.child_request(parent_request,line.request_id);
                            if (prefetch) {
                                trace_.record(diagnostics::ConversationStage::prefetch_received,line.generation,line.context_sequence,line.request_id,line.line_id);
                                prefetch->append(line);
                                if (prefetch->claim_media(line)) speech_.prepare_rechat_media(line, prefetch);
                            }
                            else route_line_(line, snapshot, cancellation, true, {});
                            if (const auto* status = std::get_if<protocol_native::Status>(&line.payload);
                                status && status->code == "rechat_complete") {
                                auto stage = diagnostics::ConversationStage::continuation_complete;
                                if (status->detail == "no_candidate") stage = diagnostics::ConversationStage::continuation_no_candidate;
                                else if (status->detail == "private") stage = diagnostics::ConversationStage::continuation_private;
                                else if (status->detail == "budget_exhausted") stage = diagnostics::ConversationStage::continuation_budget_exhausted;
                                else if (status->detail == "ineligible") stage = diagnostics::ConversationStage::continuation_ineligible;
                                trace_.record(stage,line.generation,line.context_sequence,line.request_id,line.line_id);
                                if(!social_execution.empty()&&(status->detail=="no_candidate"||status->detail=="private"||
                                    status->detail=="budget_exhausted"||status->detail=="ineligible"))social_.fail_execution(social_execution);
                            }
                        }, std::nullopt, std::nullopt, rechat.binding, std::nullopt, std::nullopt, std::nullopt,
                        client_.uses_rechat_parent_contract() ? std::optional{rechat.parent} : std::nullopt, {},
                        rechat.performer_role);
                    if (rechat.prefetch) rechat.prefetch->finish(outcome.status == RequestStatus::complete);
                    if (outcome.status != RequestStatus::complete && outcome.status != RequestStatus::cancelled) {
                        if(!social_execution.empty())social_.fail_execution(social_execution);
                        conversation_holds_.suspend(cancellation);
                        trace_.record(diagnostics::ConversationStage::continuation_failed,rechat.binding.generation,
                            rechat.binding.sequence,rechat.parent.request_id,rechat.parent.line_id);
                        notify_("SYNTH rechat stopped: " + outcome.detail);
                    }
                } catch (const std::exception& error) {
                    if(!social_execution.empty())social_.fail_execution(social_execution);
                    conversation_holds_.suspend(cancellation);
                    notify_(std::string{"SYNTH rechat stopped: "} + error.what());
                    if (rechat.prefetch) rechat.prefetch->cancel();
                }
            }));
        if (accepted != tasks::SubmitResult::accepted) {
            trace_.record(diagnostics::ConversationStage::continuation_queue_full,binding.generation,binding.sequence);
            notify_("SYNTH rechat stopped because the network queue is full");
            if (prefetch) prefetch->cancel();
        }
    }

    const config::Config& configuration_;
    SynthClient& client_;
    tasks::TaskLanes& network_;
    DialogueRequests& requests_;
    SpeechDelivery& speech_;
    ContextPublication& context_;
    SocialTaskExecution& social_;
    ActionExecution& actions_;
    PlayerDialogue& dialogue_;
    ConversationHolds& conversation_holds_;
    diagnostics::ConversationTrace& trace_;
    const std::atomic_bool& terminal_;
    const std::atomic_bool& paused_;
    std::atomic<std::uint64_t> pause_revision_{};
    RouteLine route_line_;
    Notify notify_;
    std::mutex mutex_;
    std::optional<PendingRechat> pending_;
    std::optional<PendingRechat> capture_;
    std::optional<PendingRechat> prefetched_;
    PerformerRoleProbe performer_role_probe_;
    ObjectRechatResolver object_resolver_;
};

} // namespace synth::client
