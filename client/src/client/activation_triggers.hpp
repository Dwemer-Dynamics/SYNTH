#pragma once

#include "client/ambient_exchange.hpp"
#include "client/automatic_activation.hpp"
#include "client/context_publication.hpp"
#include "client/dialogue_requests.hpp"
#include "client/observed_event_delivery.hpp"
#include "client/player_dialogue.hpp"
#include "client/synth_client.hpp"
#include "core/config.hpp"
#include "context/context.hpp"
#include "core/companion_combat_comment.hpp"
#include "core/snapshot.hpp"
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
#include <utility>
#include <vector>

namespace synth::client {

// Owns one session's NPC activation and unsolicited context reactions: the activation request
// (context publication, activation ACK, automatic greeting), the flat automatic cadence and VR
// last-automatic actor, the bounded list of actors whose activation the server acknowledged, the
// shared activity clock with the bored and combat-bark claims, observation reactor selection, and
// the context trigger RPC (bored, combat bark, quest/player reaction and external one-shots).
//
// The session keeps cross-feature admission: every maybe_trigger_* and activate_target gate over
// readiness, pause, microphone, responses, actions, speech and rechat, target selection, player
// turn replacement (passed per call to submit_activation) and response line routing. It calls in
// on the game thread with a copied snapshot and a resolved actor identity; enrichment through the
// observed-event owner runs there before worker admission and outside every lock here.
//
// Locks: activation_mutex_ and activity_mutex_ are leaves over copied values. Reactor selection
// try-locks the acknowledged actor list and then PlayerDialogue's conversation state, and returns
// on contention; the worker takes the list lock alone. No lock here is held across HTTP, a callback,
// the enricher or a notification. automatic_current() also runs on the network worker; its voice
// read is PlayerDialogue's single game-thread-published voice activity value.
//
// Lifetimes: the borrowed configuration, client, network lane, response accounting, context
// publication, dialogue, observed-event owner and flags outlive this object; the session declares it
// last. Its network tasks capture this object and copied snapshots/identities only; their line
// callback routes into the session. The session joins the network lane in its destructor body before
// any member is destroyed, and a rejected, expired or discarded task is destroyed unrun with its
// response guard released once.
class ActivationTriggers final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    // Session control-mode read: no settings request pending and STANDARD selected.
    using AmbientReady = std::function<bool()>;
    // Session response routing for a trigger's lines; one-shots disallow follow-up.
    using LineSink = std::function<void(const protocol_native::Line&, const Snapshot&, const core::CancellationToken&,
                                        bool allow_followup, bool combat_bark,
                                        std::optional<core::SnapshotClock::time_point> companion_start_by)>;

    // Wheel actions are directional; Hotkeys.ManualActivate toggles confirmed state.
    enum class ManualAction : unsigned char { toggle, enable, disable };
    using OnDeactivated = std::function<void(const std::string&)>;
    using OnActivated = std::function<void(const protocol_native::Identity&)>;

    struct Dependencies final {
        const config::Config& configuration;
        SynthClient& client;
        tasks::TaskLanes& network;
        DialogueRequests& requests;
        ContextPublication& context;
        PlayerDialogue& dialogue;
        ObservedEventDelivery& observations;
        const std::atomic_bool& terminal;
        const std::atomic_bool& paused;
        const std::atomic_bool& composing;
        core::CancellationToken session;
        AmbientReady ambient_ready;
        LineSink line;
        Notify notify;
        OnDeactivated on_deactivated{};
        OnActivated on_activated{};
    };

    explicit ActivationTriggers(Dependencies dependencies)
        : configuration_{dependencies.configuration},
          client_{dependencies.client},
          network_{dependencies.network},
          requests_{dependencies.requests},
          context_{dependencies.context},
          dialogue_{dependencies.dialogue},
          observations_{dependencies.observations},
          terminal_{dependencies.terminal},
          paused_{dependencies.paused},
          composing_{dependencies.composing},
          session_{std::move(dependencies.session)},
          ambient_ready_{std::move(dependencies.ambient_ready)},
          line_{std::move(dependencies.line)},
          notify_{std::move(dependencies.notify)},
          on_deactivated_{std::move(dependencies.on_deactivated)},
          on_activated_{std::move(dependencies.on_activated)} {
        if (!ambient_ready_ || !line_ || !notify_)
            throw std::invalid_argument{"activation triggers require ambient mode, line and notification sinks"};
    }

    ActivationTriggers(const ActivationTriggers&) = delete;
    ActivationTriggers& operator=(const ActivationTriggers&) = delete;

    [[nodiscard]] bool automatic_current(const Snapshot& snapshot) const {
        const auto now=core::SnapshotClock::now();
        return snapshot&&!paused_.load(std::memory_order_acquire)&&ambient_ready_()&&!dialogue_.voice_active()&&
            !composing_.load(std::memory_order_acquire)&&now>=snapshot->captured_at()&&
            now-snapshot->captured_at()<=std::chrono::seconds{2};
    }

    // Game thread: an automatic pass found no eligible target.
    void forget_automatic_target(core::RuntimeVariant variant) {
        std::scoped_lock lock{activation_mutex_};
        if(variant==core::RuntimeVariant::flat)automatic_activation_cadence_.clear();
        else last_automatic_actor_.clear();
    }

    // True once the server's playthrough deactivation sync completed (or when the server did not negotiate it).
    [[nodiscard]] bool deactivation_sync_ready() const noexcept {
        return !client_.agents_deactivate_ready() || deactivation_sync_completed_.load(std::memory_order_acquire);
    }

    // Populated from context_accepted after the first context binds playthrough_id (and kept current on later contexts).
    void sync_deactivated_actors(std::uint64_t generation, const std::string& playthrough_id,
                                 const std::vector<protocol_native::Identity>& actors) {
        if (generation != session_.generation().value() || playthrough_id.empty()) return;
        std::vector<std::string> keys;
        keys.reserve(std::min<std::size_t>(actors.size(), 256));
        for (const auto& actor : actors) {
            if (keys.size() == 256) break;
            auto key = actor_key(actor);
            if (!key.empty() && std::ranges::find(keys, key) == keys.end()) keys.push_back(std::move(key));
        }
        {
            std::scoped_lock lock{active_quest_actors_mutex_};
            deactivated_actors_ = keys;
            synced_playthrough_ = playthrough_id;
            for (const auto& key : keys) {
                std::erase(active_quest_actors_, key);
                std::erase(pending_activations_, key);
            }
        }
        {
            std::scoped_lock lock{activation_mutex_};
            for (const auto& key : keys) {
                automatic_activation_cadence_.forget(key);
                if (last_automatic_actor_ == key) last_automatic_actor_.clear();
            }
        }
        deactivation_sync_completed_.store(true, std::memory_order_release);
    }

    [[nodiscard]] bool is_deactivated(const std::string& key) const {
        if (key.empty()) return false;
        std::scoped_lock lock{active_quest_actors_mutex_};
        return std::ranges::find(deactivated_actors_, key) != deactivated_actors_.end();
    }

    [[nodiscard]] bool is_deactivated(const core::ActorSnapshot& actor) const {
        return is_deactivated(actor_key(identity(actor)));
    }

    [[nodiscard]] bool is_deactivated(const core::RuntimeSnapshot& snapshot, const integration::PromptTarget& target) const {
        if (target.session.is_cancelled() || target.session.generation() != snapshot.generation()) return false;
        const auto actor = std::ranges::find_if(snapshot.actors(), [&](const auto& value) { return target.matches(value); });
        return actor != snapshot.actors().end() && is_deactivated(*actor);
    }

    // Local registration state of an actor key in this session, for the passive Info HUD (zero HTTP calls).
    [[nodiscard]] const char* registration_state(const std::string& key) const {
        if (key.empty()) return "none";
        std::scoped_lock lock{active_quest_actors_mutex_};
        if (std::ranges::find(pending_activations_, key) != pending_activations_.end()) return "pending";
        if (std::ranges::find(deactivated_actors_, key) != deactivated_actors_.end()) return "inactive";
        if (std::ranges::find(active_quest_actors_, key) != active_quest_actors_.end()) return "active";
        return "none";
    }

    // Active state for the NPC wheel and Hotkeys.ManualActivate toggle:
    // - Manually deactivated actors are always inactive until manually reactivated.
    // - When AutoActivate is disabled, an actor is active only after a confirmed activation ACK.
    // - When AutoActivate is enabled, a non-deactivated actor is treated as active.
    [[nodiscard]] bool is_actor_active(const std::string& key) const {
        if (key.empty()) return false;
        std::scoped_lock lock{active_quest_actors_mutex_};
        if (std::ranges::find(deactivated_actors_, key) != deactivated_actors_.end()) return false;
        return configuration_.activation.enabled ||
               std::ranges::find(active_quest_actors_, key) != active_quest_actors_.end();
    }

    [[nodiscard]] bool is_active_for_wheel(const core::RuntimeSnapshot& snapshot, const integration::PromptTarget& target) const {
        if (target.session.is_cancelled() || target.session.generation() != snapshot.generation()) return false;
        const auto actor = std::ranges::find_if(snapshot.actors(), [&](const auto& value) { return target.matches(value); });
        if (actor == snapshot.actors().end() || !actor->alive() || actor->disabled()) return false;
        return is_actor_active(actor_key(identity(*actor)));
    }

    // Game thread, after the session's admission and target selection. `begin_turn` replaces the
    // player turn for a manual activation and is invoked at most once, during this call.
    template <class BeginTurn>
    [[nodiscard]] bool submit_activation(Snapshot snapshot, const protocol_native::Identity& actor, bool manual,
                                         BeginTurn&& begin_turn, ManualAction action = ManualAction::toggle) {
        const bool flat_automatic=!manual&&snapshot->variant()==core::RuntimeVariant::flat;
        const auto automatic_key=actor_key(actor);
        if (!manual) {
            if (!deactivation_sync_ready() || is_deactivated(automatic_key)) return false;
        }
        std::string wire_source = "automatic";
        if (manual) {
            bool disable = false;
            if (action == ManualAction::disable) disable = true;
            else if (action == ManualAction::enable) disable = false;
            else disable = is_actor_active(automatic_key) && client_.agents_deactivate_ready();
            if (disable && !client_.agents_deactivate_ready()) {
                notify_("SYNTH deactivation requires a compatible server");
                return false;
            }
            wire_source = disable ? "manual_off" : "manual";
        }
        if (wire_source != "manual_off" && snapshot) {
            const auto found = std::ranges::find_if(snapshot->actors(), [&](const auto& candidate) {
                return actor_key(identity(candidate)) == automatic_key;
            });
            if (found != snapshot->actors().end() &&
                (!targeting::child_activation_allowed(*found, configuration_.activation.children_mode, !manual) ||
                 !targeting::extended_activation_allowed(*found, configuration_.activation, configuration_.extended, !manual))) {
                return false;
            }
        }
        if(flat_automatic) {
            std::scoped_lock lock{activation_mutex_};
            if(!automatic_activation_cadence_.due(automatic_key,tasks::TaskLanes::Clock::now()))return false;
        }
        if (!observations_.enrich_selected_actor(snapshot, actor)) return false;
        const auto deadline = flat_automatic ? snapshot->captured_at()+std::chrono::seconds{2}
            : tasks::TaskLanes::Clock::now()+std::chrono::milliseconds{request_timeout_ms()*2ULL};
        const bool track_pending = wire_source != "manual_off";
        std::shared_ptr<void> pending_guard;
        if (track_pending) {
            {
                std::scoped_lock lock{active_quest_actors_mutex_};
                if (std::ranges::find(pending_activations_, automatic_key) == pending_activations_.end()) {
                    if (pending_activations_.size() == 64) pending_activations_.erase(pending_activations_.begin());
                    pending_activations_.push_back(automatic_key);
                }
            }
            // Capture RAII cleanup inside the task closure so unrun task discard/expiry always clears pending state.
            pending_guard = std::shared_ptr<void>(nullptr, [this, key = automatic_key](void*) {
                std::scoped_lock lock{active_quest_actors_mutex_};
                std::erase(pending_activations_, key);
            });
        }
        const auto accepted = network_.try_submit(
            "network", manual ? tasks::TaskClass::current_turn : tasks::TaskClass::background,
            deadline, manual ? std::forward<BeginTurn>(begin_turn)() : dialogue_.current_turn(),
            requests_.track_response(
            [this, snapshot = std::move(snapshot), actor, manual, flat_automatic, wire_source = std::move(wire_source),
             pending_guard = std::move(pending_guard)](
                const core::CancellationToken& cancellation) {
                (void)pending_guard;
                if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                if(flat_automatic&&(!automatic_current(snapshot)||!deactivation_sync_ready()||is_deactivated(actor_key(actor))))return;

                try {
                    const auto context_turn = client_.begin_context_turn();
                    if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                    if(flat_automatic&&(!automatic_current(snapshot)||!deactivation_sync_ready()||is_deactivated(actor_key(actor))))return;
                    const auto context_outcome = context_.publish(snapshot, actor, cancellation);
                    if (context_outcome.status != RequestStatus::complete) {
                        notify_("SYNTH activation context failed: " + context_outcome.detail);
                        return;
                    }
                    if (flat_automatic && is_deactivated(actor_key(actor))) return;
                    const auto outcome = client_.activate(actor, wire_source, context_outcome.context_binding);
                    const auto key = actor_key(actor);
                    if (wire_source == "manual_off") {
                        if (outcome.status == RequestStatus::complete) {
                            {
                                std::scoped_lock lock{active_quest_actors_mutex_};
                                std::erase(active_quest_actors_, key);
                                std::erase(pending_activations_, key);
                                if (std::ranges::find(deactivated_actors_, key) == deactivated_actors_.end()) {
                                    if (deactivated_actors_.size() == 256) deactivated_actors_.erase(deactivated_actors_.begin());
                                    deactivated_actors_.push_back(key);
                                }
                            }
                            forget(key);
                            if (on_deactivated_) on_deactivated_(key);
                            notify_("SYNTH deactivated " + actor.display_name);
                        } else {
                            notify_("SYNTH deactivation failed: " + outcome.detail);
                        }
                        return;
                    }
                    if (outcome.status == RequestStatus::complete) {
                        const bool refused_manual_off = !manual && std::ranges::any_of(outcome.lines, [](const auto& line) {
                            const auto* status = std::get_if<protocol_native::Status>(&line.payload);
                            return status && status->code == "activate_accepted" && status->detail == "manual_off";
                        });
                        if (refused_manual_off) {
                            {
                                std::scoped_lock lock{active_quest_actors_mutex_};
                                std::erase(active_quest_actors_, key);
                                std::erase(pending_activations_, key);
                                if (std::ranges::find(deactivated_actors_, key) == deactivated_actors_.end()) {
                                    if (deactivated_actors_.size() == 256) deactivated_actors_.erase(deactivated_actors_.begin());
                                    deactivated_actors_.push_back(key);
                                }
                            }
                            forget(key);
                            if (on_deactivated_) on_deactivated_(key);
                            return;
                        }
                        dialogue_.clear_rechat_suppression(key);
                        {
                            std::scoped_lock lock{active_quest_actors_mutex_};
                            if (manual) std::erase(deactivated_actors_, key);
                            if (std::ranges::find(active_quest_actors_, key) == active_quest_actors_.end()) {
                                if (active_quest_actors_.size() == 128) active_quest_actors_.erase(active_quest_actors_.begin());
                                active_quest_actors_.push_back(key);
                            }
                        }
                        if (on_activated_) on_activated_(actor);
                        if (manual) {
                            notify_("SYNTH activated " + actor.display_name);
                        } else if (snapshot->game_time_ticks() > 0) {
                            if(flat_automatic&&(!automatic_current(snapshot)||is_deactivated(key)))return;
                            bool newly_observed=flat_automatic;
                            if(!flat_automatic) {
                                std::scoped_lock lock{activation_mutex_};
                                newly_observed = key != last_automatic_actor_;
                                last_automatic_actor_ = key;
                            }
                            {
                                std::scoped_lock lock{activation_mutex_};
                                (void)return_greetings_.enqueue(actor, key, snapshot->generation().value(),
                                                                core::SnapshotClock::now());
                            }
                            if (newly_observed) {
                                {
                                    std::scoped_lock lock{activation_mutex_};
                                    return_greetings_.forget(key);
                                }
                                const auto greeting = client_.trigger(
                                    "auto_greeting", actor,
                                    [this, snapshot, cancellation](const protocol_native::Line& line) {
                                        line_(line, snapshot, cancellation, true, false, std::nullopt);
                                    },
                                    snapshot->game_time_ticks(), std::nullopt, context_outcome.context_binding);
                                if (greeting.status != RequestStatus::complete) {
                                    notify_("SYNTH auto greeting stopped: " + greeting.detail);
                                }
                            }
                        }
                    } else if (manual) {
                        notify_("SYNTH activation failed: " + outcome.detail);
                    }
                } catch (const std::exception& error) {
                    if (manual) notify_(std::string{"SYNTH activation: "} + error.what());
                }
            }));
        if (accepted != tasks::SubmitResult::accepted) {
            if (manual) notify_("SYNTH network queue is full; activation deferred");
            return false;
        }
        if(flat_automatic) {
            std::scoped_lock lock{activation_mutex_};
            automatic_activation_cadence_.admitted(automatic_key,tasks::TaskLanes::Clock::now());
        }
        dialogue_.claim_external(actor_key(actor));
        return true;
    }

    // A missed or evicted acknowledgement is inconclusive. Reused runtime form IDs cannot prove identity here.
    [[nodiscard]] bool activation_confirmed(const core::RuntimeSnapshot& snapshot, const integration::PromptTarget& target) {
        if ((target.form_id >> 24) == 0xFF || target.session.is_cancelled() ||
            target.session.generation() != snapshot.generation()) return false;
        const auto actor = std::ranges::find_if(snapshot.actors(), [&](const auto& value) { return target.matches(value); });
        if (actor == snapshot.actors().end()) return false;
        const auto key = actor_key(identity(*actor));
        std::unique_lock lock{active_quest_actors_mutex_, std::try_to_lock};
        return lock.owns_lock() && std::ranges::find(active_quest_actors_, key) != active_quest_actors_.end();
    }

    // Server-activated Return Greetings queue (Flat + VR): enqueue activated NPCs and poll only queued entries.
    [[nodiscard]] bool enqueue_return_greeting(protocol_native::Identity actor, std::uint64_t generation,
                                               core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        const auto key = actor_key(actor);
        if (is_deactivated(key)) return false;
        std::scoped_lock lock{activation_mutex_};
        return return_greetings_.enqueue(std::move(actor), key, generation, now);
    }

    // Dialogue menu opened: drop all pending return greetings so the player isn't interrupted mid-menu.
    std::vector<ReturnGreetingQueue::ExpiredGreeting> clear_return_greetings_for_dialogue() {
        std::scoped_lock lock{activation_mutex_};
        return return_greetings_.clear_for_dialogue_menu();
    }

    // Polls only the queued return greetings against `snapshot`, accepting bidirectional LOS (NPC sees player
    // OR player sees NPC). Returns the expired entries (with their exact last hold reasons) and dispatches
    // auto_greeting for the first ready NPC if nothing else has priority.
    template <class PlayerSeesFn = std::function<bool(const core::ActorSnapshot&)>>
    std::vector<ReturnGreetingQueue::ExpiredGreeting> poll_return_greetings(
        Snapshot snapshot, core::SnapshotClock::time_point now, bool game_busy,
        PlayerSeesFn&& player_sees_actor = [](const core::ActorSnapshot&) { return false; }) {
        std::vector<ReturnGreetingQueue::ExpiredGreeting> expired;
        if (!snapshot || snapshot->generation() != session_.generation()) return expired;
        const auto generation = snapshot->generation().value();
        std::optional<ReturnGreetingQueue::QueuedGreeting> ready;
        {
            std::scoped_lock lock{activation_mutex_};
            return_greetings_.note_generation(generation, now);
            expired = return_greetings_.expire(generation, now);
            const bool busy = game_busy || paused_.load(std::memory_order_acquire) ||
                composing_.load(std::memory_order_acquire) || dialogue_.voice_active() || !ambient_ready_();
            ready = return_greetings_.take_ready(
                *snapshot, now, configuration_.activation.automatic_hearing_distance, busy,
                [](const core::ActorSnapshot& candidate) { return actor_key(identity(candidate)); },
                [&](const core::ActorSnapshot& candidate) {
                    const auto key = actor_key(identity(candidate));
                    return !is_deactivated(key) && !dialogue_.on_cooldown(key, now) &&
                        !candidate.talking_to_player() &&
                        (candidate.posture() == "normal" || candidate.posture() == "sitting");
                },
                std::forward<PlayerSeesFn>(player_sees_actor));
        }
        if (ready && snapshot->game_time_ticks() > 0) {
            if (!queue_context_trigger("auto_greeting", ready->actor, std::move(snapshot), "auto greeting")) {
                std::scoped_lock lock{activation_mutex_};
                (void)return_greetings_.requeue(std::move(*ready), now);
            }
        }
        return expired;
    }

    [[nodiscard]] std::size_t pending_return_greetings() {
        std::scoped_lock lock{activation_mutex_};
        return return_greetings_.size();
    }

    // end_conversation: the actor may be greeted again by a later automatic pass.
    void forget(const std::string& key) {
        std::scoped_lock lock{activation_mutex_};
        if (last_automatic_actor_ == key) last_automatic_actor_.clear();
        automatic_activation_cadence_.forget(key);
        return_greetings_.forget(key);
    }

    // Shared current-owner, crosshair, then nearest selection; never auto-activate an actor to manufacture a reaction.
    // With `offered`, also lists up to 8 eligible speakers for the server to pick from: the selected one first, then
    // the others nearest first. Runtime (0xFF) actors are never offered. `only`, when set, narrows who is eligible.
    [[nodiscard]] std::optional<context::TargetContext> select_observation_reactor(
        const core::RuntimeSnapshot& snapshot, core::SnapshotClock::time_point now,
        std::vector<protocol_native::Identity>* offered = nullptr,
        const std::function<bool(const core::ActorSnapshot&)>& only = {}) {
        std::optional<context::TargetContext> selected;
        std::unique_lock lock{active_quest_actors_mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return std::nullopt;
        if (!dialogue_.try_with_conversation([&](const std::optional<std::string>& owner, const auto& cooling) {
            const context::PlaythroughIdentity playthrough{snapshot.player().playthrough_id()};
            const auto eligible = [&](const core::ActorSnapshot& actor) {
                const auto key = actor_key(identity(actor));
                return std::ranges::find(deactivated_actors_, key) == deactivated_actors_.end() &&
                    std::ranges::find(active_quest_actors_, key) != active_quest_actors_.end() &&
                    targeting::child_activation_allowed(actor, configuration_.activation.children_mode, false) &&
                    !cooling(key, now) && (!only || only(actor)) &&
                    targeting::dialogue_actor_available(actor) && actor.life_state() == "alive" &&
                    (actor.posture() == "normal" || actor.posture() == "sitting") &&
                    actor.line_of_sight() == true && !actor.in_combat() && !actor.hostile_to_player() &&
                    !actor.talking_to_player() && targeting::distance(snapshot.player_pose().position(), actor.position()) <=
                        configuration_.activation.automatic_hearing_distance;
            };
            if (owner && !owner->empty()) {
                selected = targeting::select_nearest(snapshot, playthrough, snapshot.player_pose().position(),
                    configuration_.activation.automatic_hearing_distance, [&](const auto& actor) {
                        return actor_key(identity(actor)) == *owner && eligible(actor);
                    }).target;
            }
            if (!selected) selected = targeting::select_flat_crosshair(snapshot, playthrough, {}, eligible).target;
            if (!selected) selected = targeting::select_nearest(snapshot, playthrough, snapshot.player_pose().position(),
                configuration_.activation.automatic_hearing_distance, eligible).target;
            if (!selected || !offered) return;
            const auto first = PlayerDialogue::identity(*selected);
            offered->assign(1, first);
            std::vector<const core::ActorSnapshot*> others;
            for (const auto& actor : snapshot.actors())
                if (eligible(actor) && actor_key(identity(actor)) != actor_key(first) && identity(actor).runtime_actor_id.empty())
                    others.push_back(&actor);
            std::ranges::sort(others, {}, [&](const core::ActorSnapshot* actor) {
                return targeting::distance(snapshot.player_pose().position(), actor->position()); });
            for (const auto* actor : others) {
                if (offered->size() == 8) break;
                offered->push_back(identity(*actor));
            }
        })) return std::nullopt;
        if (offered && (!selected || !offered->front().runtime_actor_id.empty())) offered->clear();
        return selected;
    }

    // Registered recorded participant only; nearest wins, ties by reference ID, never owner or crosshair.
    [[nodiscard]] std::optional<std::pair<protocol_native::Identity, std::uint32_t>> select_companion_speaker(
        const core::RuntimeSnapshot& snapshot, const core::PlayerEventTransition& end, core::SnapshotClock::time_point now) {
        const core::ActorSnapshot* selected{};
        std::unique_lock lock{active_quest_actors_mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return std::nullopt;
        if (!dialogue_.try_with_conversation([&](const std::optional<std::string>&, const auto& cooling) {
            selected = core::select_companion_speaker(snapshot, end, configuration_.activation.automatic_hearing_distance,
                [&](const core::ActorSnapshot& actor) {
                    const auto key = actor_key(identity(actor));
                    return std::ranges::find(deactivated_actors_, key) == deactivated_actors_.end() &&
                        std::ranges::find(active_quest_actors_, key) != active_quest_actors_.end() && !cooling(key, now) &&
                        targeting::dialogue_actor_available(actor);
                });
        }) || !selected) return std::nullopt;
        return std::pair{identity(*selected), selected->form_id()};
    }

    void mark_activity(core::SnapshotClock::time_point when) {
        std::scoped_lock lock{activity_mutex_};
        last_activity_at_ = when;
    }

    // Menu and chat pauses are not quiet time: shift the bored clock forward by the paused span (capped at now), so the
    // quiet time from before the pause is kept and resuming does not fire an ambient line at once (CHIM 4 #633).
    void extend_activity(core::SnapshotClock::duration paused) {
        if (paused <= core::SnapshotClock::duration::zero()) return;
        const auto now = core::SnapshotClock::now();
        std::scoped_lock lock{activity_mutex_};
        last_activity_at_ = now - last_activity_at_ > paused ? last_activity_at_ + paused : now;
    }

    // Quiet time before a bored trigger: the server's Next Conversation Delay when this session negotiated it (never
    // under 5 s, the INI minimum, so a 0 delay cannot send a trigger every frame), else [BoredEvents] TimerSeconds.
    [[nodiscard]] std::chrono::seconds bored_interval() const noexcept {
        if (const auto tuning = client_.conversation_tuning())
            return std::chrono::seconds{std::max<std::uint32_t>(5, tuning->delay_seconds)};
        return std::chrono::seconds{configuration_.behavior.bored_event_seconds};
    }

    [[nodiscard]] bool claim_bored(core::SnapshotClock::time_point now) {
        const auto interval = bored_interval();
        std::scoped_lock lock{activity_mutex_};
        if (now - last_activity_at_ < interval) {
            return false;
        }
        last_activity_at_ = now;
        return true;
    }

    [[nodiscard]] bool claim_combat_bark(core::SnapshotClock::time_point now) {
        std::scoped_lock lock{activity_mutex_};
        if (last_combat_bark_at_.time_since_epoch().count() != 0 &&
            now - last_combat_bark_at_ <
                std::chrono::seconds{configuration_.behavior.combat_bark_period_seconds}) {
            return false;
        }
        last_combat_bark_at_ = now;
        return true;
    }

    void release_combat_bark_claim() {
        std::scoped_lock lock{activity_mutex_};
        last_combat_bark_at_ = {};
    }

    // One 30-second claim shared by every companion; released only when the request is not queued.
    [[nodiscard]] bool claim_companion_comment(core::SnapshotClock::time_point now) {
        std::scoped_lock lock{activity_mutex_};
        if (last_companion_comment_at_ && now - *last_companion_comment_at_ < core::companion_comment_cooldown) return false;
        last_companion_comment_at_ = now;
        return true;
    }
    void release_companion_comment_claim() {
        std::scoped_lock lock{activity_mutex_};
        last_companion_comment_at_.reset();
    }

    // Game thread. Publishes the captured frame before issuing an unsolicited dialogue trigger.
    [[nodiscard]] bool queue_context_trigger(std::string kind, protocol_native::Identity actor,
                                             Snapshot snapshot, std::string failure_label,
                                             std::optional<std::string> external_text = std::nullopt,
                                             std::optional<std::uint64_t> previous_sequence = std::nullopt,
                                             std::optional<std::uint64_t> player_event_serial = std::nullopt,
                                             std::optional<core::SnapshotClock::time_point> event_deadline = std::nullopt,
                                             std::optional<core::CancellationToken> owner_turn = std::nullopt,
                                             std::vector<protocol_native::Identity> candidates = {},
                                             std::optional<std::string> performer_role = std::nullopt) {
        if (!observations_.enrich_selected_actor(snapshot, actor)) return false;
        if ((kind == "bored" || kind == "combat_bark" || kind == "reading_continue" || kind == "auto_greeting" ||
             kind == "quest_updated" || kind == "player_reaction" || kind == "companion_combat_comment" ||
             kind == "world_reaction" || kind == "overheard_reaction") && is_deactivated(actor_key(actor))) {
            return false;
        }
        if (kind == "bored") {
            if (!deactivation_sync_ready()) return false;
            const auto captured_deadline = snapshot->captured_at() + std::chrono::seconds{2};
            event_deadline = std::min(event_deadline.value_or(captured_deadline), captured_deadline);
            const auto observed_now = core::SnapshotClock::now();
            const auto hearing = snapshot->world() && snapshot->world()->interior
                ? configuration_.activation.interior_hearing_distance : configuration_.activation.exterior_hearing_distance;
            const auto pair = select_ambient_pair(*snapshot, observed_now, session_.generation(),
                hearing, configuration_.activation.automatic_hearing_distance,
                [&](const auto& value) {
                    const auto key = actor_key(identity(value));
                    return !is_deactivated(key) &&
                        targeting::child_activation_allowed(value, configuration_.activation.children_mode, true) &&
                        !dialogue_.on_cooldown(key, observed_now);
                });
            if (!pair || actor_key(identity(*pair->speaker)) != actor_key(actor) || !ambient_ready_()) return false;
        }
        const auto owner = actor_key(actor);
        const auto now = tasks::TaskLanes::Clock::now();
        const auto deadline = std::min(now + std::chrono::milliseconds{request_timeout_ms() * 2ULL},
            event_deadline.value_or(core::SnapshotClock::time_point::max()));
        if (deadline <= now) return false;
        const auto accepted = network_.try_submit(
            "network", tasks::TaskClass::current_turn, deadline, owner_turn ? *owner_turn : dialogue_.current_turn(),
            requests_.track_response(
            [this, kind = std::move(kind), actor = std::move(actor),
             snapshot = std::move(snapshot), failure_label = std::move(failure_label), external_text = std::move(external_text), previous_sequence,
             player_event_serial, event_deadline, candidates = std::move(candidates),
             performer_role = std::move(performer_role)](
                const core::CancellationToken& cancellation) {
                if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;

                try {
                    const auto context_turn = client_.begin_context_turn();
                    if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                    if (kind == "bored" && (!client_.ambient_npc_ready() || composing_.load(std::memory_order_acquire) ||
                        !ambient_ready_())) return;
                    if (event_deadline && (core::SnapshotClock::now() > *event_deadline || paused_.load(std::memory_order_acquire) ||
                        core::SnapshotClock::now() - snapshot->captured_at() > std::chrono::seconds{2})) return;
                    if (previous_sequence && !context_.quest_sequence_current(*previous_sequence)) return;
                    const auto context_outcome = kind == "bored"
                        ? context_.publish(snapshot, actor, cancellation, nullptr, {}, {}, {}, {"STANDARD", 1})
                        : context_.publish(snapshot, actor, cancellation);
                    if (context_outcome.status != RequestStatus::complete) return;
                    if (event_deadline && (core::SnapshotClock::now() > *event_deadline || cancellation.is_cancelled() ||
                        paused_.load(std::memory_order_acquire))) return;
                    if (kind == "bored" && (composing_.load(std::memory_order_acquire) || !ambient_ready_())) return;
                    const auto one_shot=kind=="external_tts" || kind=="external_comment" || kind=="external_reaction" || kind=="quest_updated" || kind=="player_reaction" || kind=="combat_bark" || kind=="companion_combat_comment" || kind=="world_reaction" || kind=="overheard_reaction" || kind=="reading_continue";
                    const auto start_by = kind == "companion_combat_comment" ? event_deadline : std::nullopt;
                    const auto outcome = client_.trigger(
                        kind, actor, [this, snapshot, cancellation, actor, one_shot, combat_bark = kind == "combat_bark", start_by, candidates](const protocol_native::Line& line) {
                            // The server names which offered NPC speaks; a line from anyone else is never presented.
                            if (const auto* dialogue = std::get_if<protocol_native::Dialogue>(&line.payload); dialogue && !candidates.empty()) {
                                const auto* speaker = std::get_if<protocol_native::Identity>(&dialogue->speaker);
                                if (!speaker || std::ranges::none_of(candidates, [&](const auto& offered) {
                                        return actor_key(offered) == actor_key(*speaker); })) return;
                            }
                            if (start_by) {
                                if (core::SnapshotClock::now() > *start_by || cancellation.is_cancelled()) return;
                                if (const auto* dialogue = std::get_if<protocol_native::Dialogue>(&line.payload)) {
                                    const auto* speaker = std::get_if<protocol_native::Identity>(&dialogue->speaker);
                                    if (!speaker || actor_key(*speaker) != actor_key(actor)) return;
                                }
                            }
                            line_(line, snapshot, cancellation, !one_shot, combat_bark, start_by);
                        }, std::nullopt, external_text, context_outcome.context_binding, std::nullopt, previous_sequence, player_event_serial,
                        std::nullopt, candidates, kind == "bored" ? performer_role : std::nullopt);
                    if (outcome.status != RequestStatus::complete && outcome.status != RequestStatus::cancelled) {
                        notify_("SYNTH " + failure_label + ": " + outcome.detail);
                    }
                } catch (const std::exception& error) {
                    notify_("SYNTH " + failure_label + ": " + error.what());
                }
            }));
        if (accepted == tasks::SubmitResult::accepted) dialogue_.claim_external(owner);
        return accepted == tasks::SubmitResult::accepted;
    }

private:
    [[nodiscard]] static protocol_native::Identity identity(const core::ActorSnapshot& actor) {
        return PlayerDialogue::identity(actor);
    }
    [[nodiscard]] static std::string actor_key(const protocol_native::Identity& actor) {
        return PlayerDialogue::actor_key(actor);
    }
    [[nodiscard]] std::uint64_t request_timeout_ms() const noexcept {
        return static_cast<std::uint64_t>(configuration_.behavior.ai_response_timeout_seconds) * 1000ULL;
    }

    const config::Config& configuration_;
    SynthClient& client_;
    tasks::TaskLanes& network_;
    DialogueRequests& requests_;
    ContextPublication& context_;
    PlayerDialogue& dialogue_;
    ObservedEventDelivery& observations_;
    const std::atomic_bool& terminal_;
    const std::atomic_bool& paused_;
    const std::atomic_bool& composing_;
    const core::CancellationToken session_;
    AmbientReady ambient_ready_;
    LineSink line_;
    Notify notify_;
    OnDeactivated on_deactivated_;
    OnActivated on_activated_;
    std::mutex activation_mutex_;
    std::string last_automatic_actor_;
    AutomaticActivationCadence automatic_activation_cadence_;
    ReturnGreetingQueue return_greetings_;
    std::vector<std::string> active_quest_actors_; // Successful activation ACKs only; bounded.
    std::vector<std::string> deactivated_actors_;  // Confirmed manual_off ACKs & server sync; bounded.
    std::vector<std::string> pending_activations_; // In-flight activation requests; bounded.
    std::string synced_playthrough_;
    std::atomic_bool deactivation_sync_completed_{false};
    mutable std::mutex active_quest_actors_mutex_;
    std::mutex activity_mutex_;
    core::SnapshotClock::time_point last_activity_at_{core::SnapshotClock::now()};
    core::SnapshotClock::time_point last_combat_bark_at_{};
    std::optional<core::SnapshotClock::time_point> last_companion_comment_at_;
};

}  // namespace synth::client
