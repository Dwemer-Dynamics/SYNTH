#pragma once

#include "actions/equipment.hpp"
#include "actions/player_confirm.hpp"
#include "client/action_inventory.hpp"
#include "client/attack_action.hpp"
#include "client/context_publication.hpp"
#include "client/player_dialogue.hpp"
#include "client/synth_client.hpp"
#include "client/order_action.hpp"
#include "client/npc_action.hpp"
#include "client/wait_action.hpp"
#include "core/config.hpp"
#include "core/snapshot.hpp"
#include "fallout/action_completion.hpp"
#include "fallout/game_thread_dispatcher.hpp"
#include "core/task_lanes.hpp"
#include "presentation/dialogue_presentation.hpp"
#include "trade/confirmed_trade.hpp"

#include <atomic>
#include <charconv>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <cstdio>
#include <deque>
#include <exception>
#include <functional>
#include <future>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <system_error>
#include <thread>
#include <utility>

namespace synth::client {

namespace confirm = actions::confirm;

// Owns one session's server-requested actions: the bounded pending queue, the Wait/attack replay
// guard, the Wait lifetime, the active-action count read by every idle and admission gate, and the
// execute workflow with its receipt. Native work runs only as a dispatcher task on the game thread
// through the selected IFalloutRuntime; the network worker waits on a shared completion and sends
// exactly one bounded result. Wait outlives turn replacement: clear() drops queued actions but not
// the Wait lifetime, which ends only on stop_wait() (local Stop) or when the session token is
// cancelled at retirement (load, new game, main menu, shutdown, or after a completed halt). Hard
// halt itself only clears the queue: the flat entry releases installed native Wait packages through
// its adapter before calling hard_halt(), and the token is cancelled when that session retires.
//
// The session keeps hold suspension before enqueue, the response binding and its rollback and
// conversation ending, and its social task owner keeps the release policy; this object reaches them
// only through the route_line, end_conversation and release_social callbacks. The queue lock is a leaf: it is never held across
// a callback, a runtime call or HTTP, except that while_idle()/try_while_idle() run the caller's
// rechat check under it. Lock order is therefore action queue, then rechat.
//
// Lifetimes: the borrowed configuration, client, network lane, dispatcher, dialogue, context
// publication and terminal flag outlive this object; it is declared after all of them. Network
// tasks queued here capture this object and copied snapshots/actions/bindings only; the session
// joins the network lane in its destructor body before any member is destroyed, and a rejected,
// expired or discarded task is destroyed unrun with its activity guard released once. Dispatcher
// tasks capture only the shared completion, the copied request, token and deadline, never this
// object, so a late game-thread run after a worker abandons the completion touches no owner state.
class ActionExecution final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    // Routes a validated continuation line with the receipt's snapshot and cancellation.
    using RouteLine = std::function<void(const protocol_native::Line&, const Snapshot&, const core::CancellationToken&)>;
    // Ends SYNTH-owned conversation state for the exact actor; runs while the turn is held current.
    using EndConversation = std::function<void(const protocol_native::Identity&)>;
    // Game thread only. Releases a social visit owned by the queued actor; false keeps the queue blocked.
    using ReleaseSocial = std::function<bool(const protocol_native::Identity&, runtime::IFalloutRuntime&)>;
    // Use PipVision (action.use_pipvision, flat). Game thread, from pump(): freeze one frame for the action's actor and
    // return the opaque capture, or null with `refusal` set. Worker: describe that capture under the action id and
    // return the bound reaction to run after the action result, or nothing when the capture failed (a notice says why).
    using FreezePipVision = std::function<std::shared_ptr<void>(const protocol_native::Action&, const Snapshot&,
                                                                runtime::IFalloutRuntime&, std::string& refusal)>;
    using DescribePipVision = std::function<std::optional<std::function<void()>>(const std::shared_ptr<void>&,
                                                                                  const protocol_native::Action&,
                                                                                  const core::CancellationToken&)>;
    using ObserveWorldEvent = std::function<void(Snapshot, core::WorldEvent)>;

    struct Dependencies final {
        const config::Config& configuration;
        SynthClient& client;
        tasks::TaskLanes& network;
        runtime::GameThreadDispatcher& dispatcher;
        PlayerDialogue& dialogue;
        ContextPublication& context;
        const std::atomic_bool& terminal;
        core::CancellationToken session;
        RouteLine route_line;
        EndConversation end_conversation;
        ReleaseSocial release_social;
        Notify notify;
        FreezePipVision freeze_pipvision{};
        DescribePipVision describe_pipvision{};
        ObserveWorldEvent observe_world_event{};
    };

    explicit ActionExecution(Dependencies dependencies)
        : configuration_{dependencies.configuration},
          client_{dependencies.client},
          network_{dependencies.network},
          dispatcher_{dependencies.dispatcher},
          dialogue_{dependencies.dialogue},
          context_{dependencies.context},
          terminal_{dependencies.terminal},
          session_{std::move(dependencies.session)},
          wait_lifetime_{session_},
          route_line_{std::move(dependencies.route_line)},
          end_conversation_{std::move(dependencies.end_conversation)},
          release_social_{std::move(dependencies.release_social)},
          notify_{std::move(dependencies.notify)},
          freeze_pipvision_{std::move(dependencies.freeze_pipvision)},
          describe_pipvision_{std::move(dependencies.describe_pipvision)},
          observe_world_event_{std::move(dependencies.observe_world_event)} {
        if (!route_line_ || !end_conversation_ || !release_social_ || !notify_)
            throw std::invalid_argument{"action execution requires line, conversation, social and notification sinks"};
    }

    ActionExecution(const ActionExecution&) = delete;
    ActionExecution& operator=(const ActionExecution&) = delete;

    // Admitted, queued-on-the-network-lane or running action tasks.
    [[nodiscard]] std::size_t active() const noexcept { return active_actions_.load(std::memory_order_acquire); }

    [[nodiscard]] core::CancellationToken wait_lifetime() { return wait_lifetime_.token(); }
    void stop_wait() { wait_lifetime_.stop(); }

    // Turn replacement and hard halt drop queued actions; the replay guard and Wait lifetime remain. `reason` is why the
    // player's turn ended (new speech, push-to-talk, or any other interruption): an open confirm box closes with it, and
    // a confirm action still queued is answered with it, because every player-confirmed action is owed one result.
    void clear(std::optional<confirm::Interrupt> reason = std::nullopt) {
        const auto ended = reason.value_or(confirm::Interrupt::interrupted);
        turn_end_reason_.store(ended, std::memory_order_release);
        std::deque<PendingAction> dropped;
        {
            std::scoped_lock lock{action_mutex_};
            dropped.swap(pending_actions_);
            early_actions_.clear();
        }
        confirm::prompt().interrupt(ended);
        if (terminal_.load(std::memory_order_acquire)) return;
        for (auto& pending : dropped) {
            if (!protocol_native::is_player_confirm_action(pending.action.name)) continue;
            if (const auto owed = confirm::outcome_for(confirm::answer_for(ended))) deliver_confirm(std::move(pending), *owed);
        }
    }

    // Runs `check` under the queue lock only while no action is queued; false when not idle.
    template <class Check>
    [[nodiscard]] bool while_idle(Check&& check) {
        std::scoped_lock lock{action_mutex_};
        return pending_actions_.empty() && early_actions_.empty() && std::forward<Check>(check)();
    }

    // Nonblocking variant for frame-rate admission checks; a contended queue reads as busy.
    template <class Check>
    [[nodiscard]] bool try_while_idle(Check&& check) {
        std::unique_lock lock{action_mutex_, std::try_to_lock};
        return lock.owns_lock() && pending_actions_.empty() && early_actions_.empty() && std::forward<Check>(check)();
    }

    // Freeze the start window on receipt. The caller suspends holds and filters social-owned lines. A non-empty
    // `early_request` (action.before_reply.v1) puts the action in the early lane, which pump(runtime, true) starts while
    // that request's reply still streams or plays; its result is posted only once that response closed.
    void enqueue(const protocol_native::Action& action, Snapshot snapshot, ContextBinding binding, std::string early_request = {},
                 tasks::TaskLanes::Clock::time_point received = tasks::TaskLanes::Clock::now()) {
        // Human menu selection has its own bounded window, independent of the HTTP timeout; so does the flat Give Caps box.
        const auto action_budget=action.name=="open_inventory" && action.capability=="action.open_inventory" && client_.gift_menu_ready()
            ? std::uint64_t{120000}
            : action.name == "take_caps_from_player" && snapshot && snapshot->variant() == core::RuntimeVariant::flat
            ? std::max<std::uint64_t>(request_timeout_ms(), 60000) : request_timeout_ms();
        // A player-confirmed action keeps its own 60 s confirm window, independent of the HTTP timeout.
        const auto action_deadline = protocol_native::is_player_confirm_action(action.name)
            ? received + std::chrono::milliseconds{std::min<std::uint64_t>(action.deadline_ms, 60000)}
            : runtime::action_start_deadline(action.deadline_ms, action_budget, received);
        std::scoped_lock lock{action_mutex_};
        auto& queue = early_request.empty() ? pending_actions_ : early_actions_;
        if (queue.size() >= (early_request.empty() ? 32U : 4U)) {
            notify_("SYNTH action queue is full");
            return;
        }
        const bool vr_inventory = snapshot && snapshot->variant() == core::RuntimeVariant::vr &&
            (action.name == "consume" || action.name == "open_inventory" || action.name == "give_item_to" ||
             action.name == "take_item_from_player" || action.name == "give_caps_to" || action.name == "take_caps_from_player");
        if ((vr_inventory || action.name == "wait_here" || action.name == "release_wait" || action.name == "attack" || action.name == "barter" || is_order_action(action.name) || is_npc_action(action.name) ||
             is_use_pipvision(action) || protocol_native::is_player_confirm_action(action.name)) && !wait_replays_.claim(action)) {
            notify_("SYNTH action was repeated or its session limit was reached");
            return;
        }
        queue.push_back(PendingAction{action, std::move(snapshot), std::move(binding),
            action_deadline, ++next_serial_, {}, {}, std::move(early_request)});
    }

    enum class Pump : unsigned char { idle, blocked, dispatched };

    // Game thread, after the session's speech/response/activity idle gate. The front actor is copied
    // and the lock released before the social release runs native work; dispatch then requires the
    // same front entry, so a replaced or newly arrived front waits for its own release next frame.
    // `early` pumps only the early lane, before that idle gate (pause and player voice still stop it).
    [[nodiscard]] Pump pump(runtime::IFalloutRuntime& runtime, bool early = false) {
        auto& queue = early ? early_actions_ : pending_actions_;
        std::optional<std::uint64_t> front;
        std::optional<protocol_native::Identity> actor;
        {
            std::scoped_lock lock{action_mutex_};
            if (!queue.empty()) {
                front = queue.front().serial;
                actor = queue.front().action.actor;
            }
        }
        if (early && !front) return Pump::idle;
        if (actor && !release_social_(*actor, runtime)) return Pump::blocked;
        if (!runtime.conversation_actions_ready()) return Pump::blocked;
        std::optional<PendingAction> pending;
        {
            std::scoped_lock lock{action_mutex_};
            if (!queue.empty()) {
                if (!front || queue.front().serial != *front) return Pump::blocked;
                pending.emplace(std::move(queue.front()));
                queue.pop_front();
            }
        }
        if (!pending) return Pump::idle;
        // Use PipVision freezes its one frame here, on the game thread, after the NPC's line was spoken.
        if (is_use_pipvision(pending->action)) {
            if (!freeze_pipvision_) pending->pipvision_refusal = "refused: PipVision is not available in this runtime";
            else pending->pipvision = freeze_pipvision_(pending->action, pending->snapshot, runtime, pending->pipvision_refusal);
            if (!pending->pipvision && pending->pipvision_refusal.empty()) pending->pipvision_refusal = "refused: no capture was taken";
        }
        execute_action(std::move(*pending));
        return Pump::dispatched;
    }

private:
    struct PendingAction final {
        protocol_native::Action action;
        Snapshot snapshot;
        ContextBinding binding;
        tasks::TaskLanes::Deadline deadline;
        std::uint64_t serial{};
        // Use PipVision only: the frame frozen in pump() (it holds the one-capture admission) or why none was taken.
        std::shared_ptr<void> pipvision;
        std::string pipvision_refusal;
        // action.before_reply.v1: the request whose reply was still open when this action arrived; empty otherwise.
        std::string early_request;
    };

    using RuntimeActionCompletion = runtime::ActionCompletion;

    // Runs an action another plugin registered. Nothing runs unless this session negotiated action.plugin and a loaded
    // plugin registered the id; the plugin's own answer, or the deadline, is the result. Empty when the turn was
    // cancelled: nothing is sent then.
    [[nodiscard]] std::optional<PluginActions::Result> run_plugin_action(const protocol_native::Action& action,
        core::RuntimeGeneration generation, const core::CancellationToken& cancellation, tasks::TaskLanes::Deadline deadline) {
        if (!client_.plugin_actions_ready())
            return PluginActions::Result{"rejected", "server has not acknowledged plugin actions; no action was executed"};
        std::uint32_t form_id{};
        const auto& text = action.actor.form_id;
        const auto parsed = text.size() == 10 && text.starts_with("0x")
            ? std::from_chars(text.data() + 2, text.data() + text.size(), form_id, 16) : std::from_chars_result{nullptr, std::errc::invalid_argument};
        if (parsed.ec != std::errc{} || parsed.ptr != text.data() + text.size() || form_id == 0)
            return PluginActions::Result{"rejected", "action actor has an invalid canonical form ID"};
        const auto* argument = action.arguments.find("argument");
        std::string refusal;
        const auto request = PluginActions::get().open(action.arguments.find("plugin_action")->as_string(),
            argument ? std::string_view{argument->as_string()} : std::string_view{}, form_id, refusal);
        if (!request) return PluginActions::Result{"rejected", std::move(refusal)};
        const auto dispatch = dispatcher_.try_enqueue(generation, [request = *request](runtime::IFalloutRuntime&) {
            PluginActions::get().dispatch(request);
        });
        if (dispatch != runtime::DispatchResult::accepted) {
            PluginActions::get().close(*request);
            return dispatch == runtime::DispatchResult::saturated
                ? PluginActions::Result{"failed", "game-thread action queue is full"}
                : PluginActions::Result{"cancelled", "runtime generation changed or the dispatcher stopped before action dispatch"};
        }
        return PluginActions::get().wait(*request, deadline, [&] {
            return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire);
        });
    }

    void execute_action(PendingAction pending) {
        if (protocol_native::is_player_confirm_action(pending.action.name)) {
            execute_confirm(std::move(pending));
            return;
        }
        const auto turn = pending.binding.cancellation;
        if (turn.is_cancelled()) return;
        const auto deadline = pending.deadline;
        // Expired actions still need a bounded terminal receipt; this budget never authorizes execution.
        const auto delivery_deadline = tasks::TaskLanes::Clock::now() +
                                       std::chrono::milliseconds{request_timeout_ms()};
        const auto accepted = network_.try_submit(
            "network", tasks::TaskClass::current_turn, delivery_deadline, turn,
            tasks::TaskLanes::track_activity(active_actions_,
            [this, pending = std::move(pending), deadline](const core::CancellationToken& cancellation) {
                if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                const auto& action = pending.action;
                const auto& snapshot = pending.snapshot;
                std::string status{"unsupported_runtime"};
                std::string detail{"action capability is not implemented by this runtime"};
                // Use PipVision's bound reaction, run once the result is delivered.
                std::function<void()> after_result;
                std::optional<runtime::RuntimeInventoryObservation> inventory_observation;
                std::optional<runtime::RuntimeTransferObservation> transfer_observation;
                // A confirmed sale reports its own paired inventories; it never reuses a single native transfer's.
                std::optional<protocol_native::ActionTransferObservation> trade_observation;
                Snapshot trade_snapshot;
                if (tasks::TaskLanes::Clock::now() >= deadline) {
                    status = "timed_out";
                    detail = "action expired while awaiting presentation or worker dispatch";
                } else if ((action.name == "equip_item" || action.name == "unequip_item") &&
                    action.capability == "action." + action.name && !client_.equipment_actions_ready()) {
                    status = "rejected";
                    detail = "server has not acknowledged equipment inventory observations; no action was executed";
                } else if (action.name == "consume" && action.capability == "action.consume" && !client_.consumption_ready()) {
                    status = "rejected";
                    detail = "server has not acknowledged consumption inventory observations; no action was executed";
                } else if (action.name == "give_item_to" && action.capability == "action.give_item_to" && !client_.transfer_ready()) {
                    status = "rejected";
                    detail = "server has not acknowledged paired transfer inventories; no action was executed";
                } else if (action.name == "give_caps_to" && action.capability == "action.give_caps_to" && !client_.caps_ready()) {
                    status = "rejected";
                    detail = "server has not acknowledged caps inventory observations; no action was executed";
                } else if (action.name == "take_caps_from_player" && action.capability == "action.take_caps_from_player" && !client_.player_caps_ready()) {
                    status = "rejected";
                    detail = "server has not acknowledged player payment inventories; no action was executed";
                } else if (action.name == "take_item_from_player" && action.capability == "action.take_item_from_player" && !client_.player_item_ready()) {
                    status = "rejected";
                    detail = "server has not acknowledged player item inventories; no action was executed";
                } else if (action.name=="open_inventory" && action.capability=="action.open_inventory" && !client_.gift_menu_ready()) {
                    status="rejected";detail="server has not acknowledged gift menu inventory observations";
                } else if (action.name == "barter" && action.capability == "action.barter" && !client_.trade_ready()) {
                    status = "rejected";
                    detail = "server has not acknowledged confirmed trading; no action was executed";
                } else if (action.name == "barter" && action.capability == "action.barter") {
                    // The player's own Allow/Cancel answer decides; this worker waits for it and sends exactly one receipt.
                    auto trade = run_barter(pending, cancellation, deadline);
                    if (!trade) return;  // the turn ended or the session retired while the box was open
                    status = std::move(trade->status);
                    detail = std::move(trade->detail);
                    trade_observation = std::move(trade->transfer);
                    trade_snapshot = std::move(trade->snapshot);
                } else if (action.name == "end_conversation" &&
                    action.capability == "action.end_conversation") {
                    const auto matches = [&](const core::ActorSnapshot& actor) {
                        const auto actor_identity = identity(actor);
                        return actor_identity.form_id == action.actor.form_id &&
                               actor.origin_plugin() == action.actor.origin_plugin &&
                               actor.playthrough_id() == action.actor.playthrough_id;
                    };
                    auto present = matches(snapshot->player());
                    for (const auto& actor : snapshot->actors()) {
                        if (!present && matches(actor)) present = true;
                    }
                    if (!present) {
                        status = "unavailable";
                        detail = "canonical actor is no longer present in the captured frame";
                    } else {
                        bool expired{};
                        if (!dialogue_.while_turn_current(cancellation, [&] {
                            expired = tasks::TaskLanes::Clock::now() >= deadline;
                            if (!expired) end_conversation_(action.actor);
                        })) return;
                        if (expired) {
                            status = "timed_out";
                            detail = "action expired before conversation control";
                        } else {
                            // The status stays succeeded; the outcome word rides in the free-text detail only.
                            status = "succeeded";
                            detail = "SYNTH conversation ended and reactivation cooldown applied; " +
                                resume_after_conversation(action.actor, cancellation);
                        }
                    }
                } else if (is_use_pipvision(action)) {
                    // The capture is described first and the result follows; the bound reaction runs only after that
                    // result is delivered, because it starts a newer turn that would supersede this one.
                    if (!pending.pipvision || !describe_pipvision_) {
                        status = "rejected";
                        detail = pending.pipvision_refusal.empty() ? "refused: no capture was taken" : pending.pipvision_refusal;
                    } else {
                        auto react = describe_pipvision_(pending.pipvision, action, cancellation);
                        if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                        if (react) {
                            status = "succeeded";
                            detail = "applied";
                            after_result = std::move(*react);
                        } else {
                            status = "failed";
                            detail = "the PipVision capture was not described";
                        }
                    }
                } else if (action.name == "plugin_action" && action.capability == "action.plugin") {
                    // Another plugin's action: the registry hands it to that plugin on the game thread and waits for its answer.
                    auto outcome = run_plugin_action(action, snapshot->generation(), cancellation, deadline);
                    if (!outcome) return;
                    status = std::move(outcome->status);
                    detail = std::move(outcome->detail);
                } else if ((action.name == "sheathe_weapon" || action.name == "equip_item" || action.name == "unequip_item" || action.name == "consume" || action.name == "give_item_to" || action.name == "give_caps_to" || action.name == "take_caps_from_player" || action.name == "take_item_from_player" || action.name == "open_inventory" || action.name == "wait_here" || action.name == "release_wait" || action.name == "attack" || is_order_action(action.name) || is_npc_action(action.name)) &&
                    action.capability == "action." + action.name) {
                    std::uint32_t form_id{};
                    if (action.actor.form_id.size() != 10 ||
                        !action.actor.form_id.starts_with("0x")) {
                        status = "rejected";
                        detail = "action actor has an invalid canonical form ID";
                    } else {
                        const auto first = action.actor.form_id.data() + 2;
                        const auto last = action.actor.form_id.data() + action.actor.form_id.size();
                        const auto parsed = std::from_chars(first, last, form_id, 16);
                        if (parsed.ec != std::errc{} || parsed.ptr != last || form_id == 0) {
                            status = "rejected";
                            detail = "action actor has an invalid canonical form ID";
                        } else {
                            runtime::RuntimeActionRequest request{
                                runtime::RuntimeActionName::sheathe_weapon,
                                {form_id, action.actor.origin_plugin, action.actor.playthrough_id}};
                            bool request_valid=true;
                            std::vector<core::InventoryItemSnapshot> worn;
                            if (action.name=="attack") {
                                try { request=prepare_attack_action(*snapshot,action,cancellation,deadline); }
                                catch (const std::invalid_argument& error) { request_valid=false;status="rejected";detail=error.what(); }
                            } else if (action.name == "wait_here" || action.name == "release_wait") {
                                try { request = prepare_wait_action(*snapshot, action, cancellation, wait_lifetime_.token(), deadline); }
                                catch (const std::invalid_argument& error) {
                                    request_valid = false; status = "rejected"; detail = error.what();
                                }
                            } else if (is_order_action(action.name)) {
                                try { request = prepare_order_action(*snapshot, action, cancellation, deadline); }
                                catch (const std::invalid_argument& error) { request_valid = false; status = "rejected"; detail = error.what(); }
                            } else if (is_npc_action(action.name)) {
                                try { request = prepare_npc_action(*snapshot, action, cancellation, deadline); }
                                catch (const std::invalid_argument& error) { request_valid = false; status = "rejected"; detail = error.what(); }
                            } else if (action.name=="open_inventory") {
                                try {request=prepare_gift_menu_action(*snapshot,action,cancellation,deadline,client_.vr_exchange_ready());}
                                catch(const std::invalid_argument& error){request_valid=false;status="rejected";detail=error.what();}
                            } else if (action.name == "give_item_to" || action.name == "give_caps_to" || action.name == "take_caps_from_player" || action.name == "take_item_from_player" || action.name == "open_inventory") {
                                try { request=prepare_transfer_action(*snapshot,action,cancellation,deadline,client_.vr_exchange_ready()); }
                                catch (const std::invalid_argument& error) {
                                    request_valid=false;status="rejected";detail=error.what();
                                }
                            } else if (action.name != "sheathe_weapon") {
                                request.name = action.name == "consume" ? runtime::RuntimeActionName::consume :
                                               action.name == "equip_item" ? runtime::RuntimeActionName::equip_item
                                                                           : runtime::RuntimeActionName::unequip_item;
                                request.cancellation = cancellation;
                                request.deadline = deadline;
                                request.action_id = action.action_id;
                                const auto* item = action.arguments.find("item");
                                if (action.arguments.find("worn")) {
                                    if (action.name == "unequip_item" && client_.worn_gear_ready() &&
                                        (snapshot->variant() == core::RuntimeVariant::flat ||
                                         snapshot->variant() == core::RuntimeVariant::vr) && !snapshot->player().in_combat()) {
                                        for (const auto& actor : snapshot->actors()) {
                                            if (actor_key(identity(actor)) == actor_key(action.actor))
                                                worn = select_worn_gear(actor, action);
                                        }
                                    }
                                    request.worn_batch = !worn.empty();
                                    if (!request.worn_batch) {
                                        request_valid = false;
                                        status = "rejected";
                                        detail = "worn gear selection unavailable or not negotiated";
                                    }
                                } else if (item && item->is_string() && action.arguments.as_object().size() == 1 &&
                                    (!action.target || actor_key(*action.target) == actor_key(action.actor))) {
                                    for (const auto& actor : snapshot->actors()) {
                                        if (actor_key(identity(actor)) != actor_key(action.actor)) continue;
                                        request.item = action.name == "consume"
                                            ? select_split_stack_consumable(actor.inventory(), actor.inventory_observation(), item->as_string())
                                            : actions::select_equipment_item(actor.inventory(), actor.inventory_observation(), item->as_string());
                                        break;
                                    }
                                }
                            }
                            // An NPC's request for caps takes nothing until the player presses Give Caps (CHIM 4's payment
                            // confirmation); every other answer is the action's one result.
                            if (request_valid && action.name == "take_caps_from_player" && snapshot->variant() == core::RuntimeVariant::flat) {
                                const auto refused = confirm_payment(*snapshot, action, request, cancellation, deadline);
                                if (refused && refused->first.empty()) return;  // the session retired with the box open
                                if (refused) { request_valid = false; status = refused->first; detail = refused->second; }
                            }
                            if (request_valid) {
                              bool action_pending{};
                              do {
                                action_pending=false;
                                auto completion = std::make_shared<RuntimeActionCompletion>();
                                const auto dispatch = dispatcher_.try_enqueue(
                                    snapshot->generation(),
                                    [completion, request, cancellation, deadline, worn](
                                        runtime::IFalloutRuntime& fallout) {
                                        completion->execute([&] {
                                            return request.worn_batch ? remove_worn_gear(fallout, request, worn)
                                                                      : fallout.execute_action(request);
                                        }, cancellation, deadline);
                                    });
                                if (dispatch == runtime::DispatchResult::stale) {
                                    status = "cancelled";
                                    detail = "runtime generation changed before action dispatch";
                                } else if (dispatch == runtime::DispatchResult::saturated) {
                                    status = "failed";
                                    detail = "game-thread action queue is full";
                                } else if (dispatch == runtime::DispatchResult::stopped) {
                                    status = "cancelled";
                                    detail = "game-thread action dispatcher is stopped";
                                } else {
                                    std::unique_lock lock{completion->mutex};
                                    while (completion->phase !=
                                           RuntimeActionCompletion::Phase::complete) {
                                        if (cancellation.is_cancelled() ||
                                            terminal_.load(std::memory_order_acquire)) {
                                            if (completion->phase ==
                                                RuntimeActionCompletion::Phase::pending) {
                                                completion->phase =
                                                    RuntimeActionCompletion::Phase::abandoned;
                                            }
                                            return;
                                        }
                                        if (tasks::TaskLanes::Clock::now() >= deadline &&
                                            completion->phase == RuntimeActionCompletion::Phase::pending) {
                                            completion->phase =
                                                RuntimeActionCompletion::Phase::abandoned;
                                            status = "timed_out";
                                            detail = "action expired before game-thread dispatch";
                                            break;
                                        }
                                        completion->changed.wait_for(
                                            lock, std::chrono::milliseconds{10});
                                    }
                                    if (completion->result) {
                                        action_pending=completion->result->pending;
                                        if (completion->result->inventory && completion->result->inventory->valid_for(request))
                                            inventory_observation=completion->result->inventory;
                                        if (completion->result->transfer && completion->result->transfer->valid_for(request))
                                            transfer_observation=completion->result->transfer;
                                        detail = completion->result->detail;
                                        switch (completion->result->status) {
                                        case runtime::RuntimeActionStatus::succeeded:
                                            status = "succeeded";
                                            break;
                                        case runtime::RuntimeActionStatus::rejected:
                                            status = "rejected";
                                            break;
                                        case runtime::RuntimeActionStatus::unavailable:
                                            status = "unavailable";
                                            break;
                                        case runtime::RuntimeActionStatus::failed:
                                            status = "failed";
                                            break;
                                        case runtime::RuntimeActionStatus::unsupported_runtime:
                                            status = "unsupported_runtime";
                                            break;
                                        case runtime::RuntimeActionStatus::timed_out:
                                            status = "timed_out";
                                            break;
                                        }
                                        if(!action_pending && status=="succeeded" &&
                                            (action.name=="wait_here"||action.name=="release_wait")) {
                                            try {
                                                if(!completion->result->wait)throw std::invalid_argument{"wait action lacks a physical receipt"};
                                                detail=verified_wait_result(action,request,*completion->result->wait);
                                            } catch(const std::invalid_argument& error) {status="failed";detail=error.what();}
                                        }
                                        if(!action_pending && status=="succeeded" && is_order_action(action.name)) {
                                            try {
                                                if(!completion->result->order)throw std::invalid_argument{"order action lacks a physical receipt"};
                                                detail=verified_order_result(action,request,*completion->result->order);
                                            } catch(const std::invalid_argument& error) {status="failed";detail=error.what();}
                                        }
                                        if(!action_pending && status=="succeeded" && action.name=="consume" && request.item &&
                                            !cancellation.is_cancelled()) {
                                            if (auto notice = presentation::consume_notice_for(action.actor.display_name, request.item->display_name);
                                                !notice.empty()) {
                                                notify_(std::move(notice));
                                            }
                                        }
                                    }
                                }
                                if (action_pending) {
                                    if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                                    if (tasks::TaskLanes::Clock::now()>=deadline) {
                                        action_pending=false;status="timed_out";detail="native action was queued but its physical postcondition was not confirmed";
                                    } else std::this_thread::sleep_for(std::chrono::milliseconds{25});
                                }
                              } while (action_pending);
                            }
                        }
                    }
                } else if (action.name == "inspect_actor" &&
                           action.capability == "action.inspect_actor") {
                    const core::ActorSnapshot* found{};
                    const auto matches = [&](const core::ActorSnapshot& actor) {
                        const auto actor_identity = identity(actor);
                        return actor_identity.form_id == action.actor.form_id &&
                               actor.origin_plugin() == action.actor.origin_plugin &&
                               actor.playthrough_id() == action.actor.playthrough_id;
                    };
                    if (matches(snapshot->player())) found = &snapshot->player();
                    for (const auto& actor : snapshot->actors()) {
                        if (found == nullptr && matches(actor)) found = &actor;
                    }
                    if (found == nullptr) {
                        status = "unavailable";
                        detail = "canonical actor is no longer present in the captured frame";
                    } else {
                        status = "succeeded";
                        json::Value::Object position{{"x", found->position().x},
                                                     {"y", found->position().y},
                                                     {"z", found->position().z}};
                        json::Value::Object inspection{
                            {"display_name", found->name()}, {"form_id", action.actor.form_id},
                            {"origin_plugin", found->origin_plugin()},
                            {"playthrough_id", found->playthrough_id()},
                            {"position", json::Value{std::move(position)}}};
                        inspection.emplace_back("alive", found->alive());
                        inspection.emplace_back("disabled", found->disabled());
                        inspection.emplace_back("in_combat", found->in_combat());
                        inspection.emplace_back("hostile_to_player", found->hostile_to_player());
                        inspection.emplace_back("sneaking", found->sneaking());
                        inspection.emplace_back("level", static_cast<std::int64_t>(found->level()));
                        inspection.emplace_back("race", found->race());
                        inspection.emplace_back("sex", found->sex());
                        inspection.emplace_back("voice_type", found->voice_type());
                        inspection.emplace_back("teammate", found->teammate());
                        inspection.emplace_back("health_percent", found->health_percent_available() ? json::Value{found->health_percent()} : json::Value{});
                        inspection.emplace_back("action_points_percent", found->action_points_percent_available() ? json::Value{found->action_points_percent()} : json::Value{});
                        inspection.emplace_back(
                            "line_of_sight",
                            found->line_of_sight()
                                ? (*found->line_of_sight() ? "visible" : "blocked")
                                : "unknown");
                        detail = json::write(json::Value{std::move(inspection)});
                    }
                } else if (action.name == "inspect_surroundings" &&
                           action.capability == "action.inspect_surroundings") {
                    detail.clear();
                    json::Value::Array actors;
                    json::Value::Array items;
                    json::Value::Array points_of_interest;
                    const auto encode = [&](const auto& actor_rows, const auto& item_rows,
                                            const auto& poi_rows) {
                        return json::write(json::Value{protocol_native::object({
                            {"schema", "synth.action.inspect_surroundings.result.v1"},
                            {"actors", actor_rows}, {"items", item_rows},
                            {"points_of_interest", poi_rows},
                            {"nearby_items_observation", protocol_native::retained_collection_observation(
                                snapshot->nearby_items_observation(), snapshot->nearby_items().size(), item_rows.size())},
                            {"points_of_interest_observation", protocol_native::retained_collection_observation(
                                snapshot->points_of_interest_observation(), snapshot->points_of_interest().size(), poi_rows.size())},
                            {"truncated", actor_rows.size() < snapshot->actors().size() ||
                                              item_rows.size() < snapshot->nearby_items().size() ||
                                              poi_rows.size() < snapshot->points_of_interest().size()},
                        })});
                    };
                    for (const auto& nearby : snapshot->actors()) {
                        if (actors.size() == 2) break;
                        const auto& position = nearby.position();
                        const auto& player_position = snapshot->player_pose().position();
                        const auto dx = position.x - player_position.x;
                        const auto dy = position.y - player_position.y;
                        const auto dz = position.z - player_position.z;
                        auto candidate = actors;
                        candidate.emplace_back(json::Value{protocol_native::object({
                            {"identity", protocol_native::identity_value(identity(nearby))},
                            {"distance", std::sqrt(dx * dx + dy * dy + dz * dz)},
                            {"in_combat", nearby.in_combat()},
                            {"hostile_to_player", nearby.hostile_to_player()},
                            {"line_of_sight", nearby.line_of_sight()
                                                   ? (*nearby.line_of_sight() ? "visible" : "blocked")
                                                   : "unknown"},
                        })});
                        auto encoded = encode(candidate, items, points_of_interest);
                        if (encoded.size() > 1024) break;
                        actors = std::move(candidate);
                        detail = std::move(encoded);
                    }
                    for (const auto& item : snapshot->nearby_items()) {
                        if (items.size() == 2) break;
                        char reference_id[11]{};
                        char base_form_id[11]{};
                        std::snprintf(reference_id, sizeof(reference_id), "0x%08X", item.reference_id);
                        std::snprintf(base_form_id, sizeof(base_form_id), "0x%08X", item.base_form_id);
                        auto candidate = items;
                        candidate.emplace_back(json::Value{protocol_native::object({
                            {"reference_id", reference_id}, {"base_form_id", base_form_id},
                            {"base_origin_plugin", item.base_origin_plugin},
                            {"display_name", item.display_name}, {"distance", item.distance},
                            {"count", static_cast<std::uint64_t>(item.count)},
                            {"stealing", item.stealing},
                            {"looking_at", item.looking_at}, {"held", item.held},
                        })});
                        auto encoded = encode(actors, candidate, points_of_interest);
                        if (encoded.size() > 1024) break;
                        items = std::move(candidate);
                        detail = std::move(encoded);
                    }
                    for (const auto& poi : snapshot->points_of_interest()) {
                        if (points_of_interest.size() == 2) break;
                        char reference_id[11]{};
                        std::snprintf(reference_id, sizeof(reference_id), "0x%08X", poi.reference_id);
                        auto candidate = points_of_interest;
                        candidate.emplace_back(json::Value{protocol_native::object({
                            {"reference_id", reference_id}, {"display_name", poi.display_name},
                            {"kind", poi.kind}, {"distance", poi.distance},
                            {"locked", poi.locked}, {"looking_at", poi.looking_at},
                        })});
                        auto encoded = encode(actors, items, candidate);
                        if (encoded.size() > 1024) break;
                        points_of_interest = std::move(candidate);
                        detail = std::move(encoded);
                    }
                    status = "succeeded";
                    if (detail.empty()) detail = encode(actors, items, points_of_interest);
                } else if (action.name == "check_inventory" &&
                           action.capability == "action.check_inventory") {
                    const core::ActorSnapshot* found{};
                    const auto matches = [&](const core::ActorSnapshot& actor) {
                        const auto actor_identity = identity(actor);
                        return actor_identity.form_id == action.actor.form_id &&
                               actor.origin_plugin() == action.actor.origin_plugin &&
                               actor.playthrough_id() == action.actor.playthrough_id;
                    };
                    if (matches(snapshot->player())) found = &snapshot->player();
                    for (const auto& actor : snapshot->actors()) {
                        if (found == nullptr && matches(actor)) found = &actor;
                    }
                    if (found == nullptr) {
                        status = "unavailable";
                        detail = "canonical actor is no longer present in the captured frame";
                    } else {
                        json::Value::Array items;
                        for (const auto& item : found->inventory()) {
                            char form_id[11]{};
                            std::snprintf(form_id, sizeof(form_id), "0x%08X", item.form_id);
                            items.emplace_back(json::Value{protocol_native::object({
                                {"form_id", form_id}, {"origin_plugin", item.origin_plugin},
                                {"display_name", item.display_name},
                                {"count", static_cast<std::uint64_t>(item.count)},
                                {"value", static_cast<std::int64_t>(item.value)},
                                {"weight", item.weight},
                                {"form_type", static_cast<std::uint64_t>(item.form_type)},
                                {"equipped", item.equipped},
                            })});
                        }
                        auto result = protocol_native::inventory_action_result(
                            action.actor, std::move(items), found->inventory_observation());
                        status = std::move(result.first);
                        detail = std::move(result.second);
                    }
                } else if (action.name == "read_quests" &&
                           action.capability == "action.read_quests") {
                    json::Value::Array quests;
                    for (const auto& quest : snapshot->active_quests()) {
                        char form_id[11]{};
                        std::snprintf(form_id, sizeof(form_id), "0x%08X", quest.form_id);
                        quests.emplace_back(protocol_native::quest_state_value({
                            form_id, quest.origin_plugin, quest.display_name, quest.editor_id,
                            quest.current_stage, quest.active_objectives, quest.objectives,
                            quest.objectives_observation, quest.tracked}, client_.quest_tracking_ready()));
                    }
                    auto result = protocol_native::quest_action_result(
                        std::move(quests), snapshot->active_quests_observation());
                    status = std::move(result.first);
                    detail = std::move(result.second);
                }
                if (detail.size() > 1024) detail.resize(1024);
                // Posts the result; for an early action this may run later, as its own network task.
                auto deliver = [this, pending, status = std::move(status), detail = std::move(detail),
                    after_result = std::move(after_result), inventory_observation = std::move(inventory_observation),
                    transfer_observation = std::move(transfer_observation), trade_observation = std::move(trade_observation),
                    trade_snapshot = std::move(trade_snapshot)](const core::CancellationToken& cancellation) mutable {
                const auto& action = pending.action;
                const auto& snapshot = pending.snapshot;
                // The v2 results (with inventories) also carry the action's receipt; send_action_result drops it on v1.
                const auto receipt_status = status;
                const auto receipt_detail = detail;
                try {
                    auto continuation_snapshot=snapshot;
                    std::optional<protocol_native::ActionInventoryObservation> inventory;
                    std::optional<protocol_native::ActionTransferObservation> transfer;
                    if (client_.action_inventory_ready() &&
                        (action.name=="equip_item" || action.name=="unequip_item" ||
                            (action.name=="consume" && client_.consumption_ready())) && action.capability=="action."+action.name) {
                        auto prepared=prepare_action_inventory(snapshot,action,cancellation,inventory_observation,client_.extended_inventory_ready());
                        continuation_snapshot=std::move(prepared.snapshot);inventory=std::move(prepared.inventory);
                    }
                    if (action.name == "barter" && action.capability == "action.barter") {
                        // The server only accepts a sale's receipt as a paired observation, so even a refusal carries one.
                        transfer = trade_observation ? std::move(trade_observation) : unavailable_pair(action);
                        if (trade_snapshot) continuation_snapshot = std::move(trade_snapshot);
                    }
                    if (((client_.transfer_ready() && action.name=="give_item_to") || (client_.caps_ready() && action.name=="give_caps_to") ||
                        (client_.player_caps_ready() && action.name=="take_caps_from_player") ||
                        (client_.player_item_ready() && action.name=="take_item_from_player") ||
                        (client_.gift_menu_ready() && action.name=="open_inventory"))
                        && action.capability=="action."+action.name) {
                        auto prepared=prepare_transfer_inventory(snapshot,action,cancellation,transfer_observation,client_.extended_inventory_ready(),client_.vr_exchange_ready());
                        continuation_snapshot=std::move(prepared.snapshot);transfer=std::move(prepared.transfer);
                    }
                    const auto outcome = client_.send_action_result(
                        action.action_id, action.idempotency_key, std::move(status),
                        std::move(detail), [this, continuation_snapshot, cancellation](const protocol_native::Line& continuation) {
                            route_line_(continuation, continuation_snapshot, cancellation);
                        }, pending.binding, std::move(inventory), std::move(transfer),
                        action.name=="give_caps_to" || action.name=="take_caps_from_player", action.name=="take_caps_from_player", action.name=="take_item_from_player", action.name=="open_inventory",
                        receipt_for_result(receipt_status, receipt_detail));
                    if (client_.delivery_receipts_ready()) {
                        if (const auto possible=possible_input_history_generation(outcome))
                            context_.note_possible_input_history(*possible, session_);
                    }
                    if (outcome.status != RequestStatus::complete) {
                        notify_("SYNTH action result delivery failed: " + outcome.detail);
                    } else if(action.name=="wait_here"||action.name=="release_wait") {
                        context_.note_wait_outcome(cancellation);
                    } else if (after_result && !cancellation.is_cancelled() && !terminal_.load(std::memory_order_acquire)) {
                        after_result();
                    }
                } catch (const std::exception& error) {
                    notify_(std::string{"SYNTH action result: "} + error.what());
                    if ((action.name=="give_item_to" || action.name=="give_caps_to" || action.name=="take_caps_from_player" || action.name=="take_item_from_player" || action.name=="open_inventory") && action.capability=="action."+action.name) {
                        // An impossible pair cannot produce a truthful receipt. Retire only its owned chain.
                        (void)dialogue_.cancel_turn_if_owner(pending.binding.owner.generation().valid() ? pending.binding.owner : cancellation);
                        if (!pending.binding.context_request_id.empty()) {
                            try {
                                const auto stopped=client_.cancel(pending.binding.context_request_id,pending.binding.generation);
                                if (stopped.status!=RequestStatus::complete && stopped.status!=RequestStatus::cancelled)
                                    notify_("SYNTH transfer stopped locally; server cancellation was not acknowledged");
                            } catch (const std::exception&) {
                                notify_("SYNTH transfer stopped locally; server cancellation failed");
                            }
                        }
                    }
                }
                };
                if (pending.early_request.empty()) {
                    deliver(cancellation);
                    return;
                }
                // An early action's result waits until its own response closed, so it never opens a continuation while
                // that reply still owns the turn. It is parked, not slept on: this worker is free for the rest of the
                // reply, and the result is resubmitted as a fresh network task when the response closes (the activity
                // count stays held meanwhile). A cancel or retirement meanwhile drops it (the action stays done).
                auto parked = std::make_shared<decltype(deliver)>(std::move(deliver));
                auto resubmit = [this, turn = pending.binding.cancellation,
                    task = tasks::TaskLanes::track_activity(active_actions_, [this, parked](const core::CancellationToken& next) {
                        if (next.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                        (*parked)(next);
                    })] {
                    if (turn.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                    if (network_.try_submit("network", tasks::TaskClass::current_turn,
                            tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{request_timeout_ms()}, turn, task)
                        != tasks::SubmitResult::accepted)
                        notify_("SYNTH action result delivery queue is full");
                };
                if (!client_.defer_until_early_response_closed(pending.early_request, resubmit)) (*parked)(cancellation);
            }));
        if (accepted != tasks::SubmitResult::accepted) {
            notify_("SYNTH action dispatch queue is full");
        }
    }

    // Player-confirmed actions. The worker waits on the session, not the turn: a turn that ends while the box is open is
    // answered with the reason the session posted, never dropped. The answer is one confirm result on the network lane.
    void execute_confirm(PendingAction pending) {
        const auto delivery_deadline = tasks::TaskLanes::Clock::now() + confirm::confirmation_window +
            std::chrono::milliseconds{request_timeout_ms()};
        const auto accepted = network_.try_submit(
            "network", tasks::TaskClass::current_turn, delivery_deadline, session_,
            tasks::TaskLanes::track_activity(active_actions_, [this, pending = std::move(pending)](const core::CancellationToken&) mutable {
                if (terminal_.load(std::memory_order_acquire) || session_.is_cancelled()) return;
                auto owed = decide_confirm(pending);
                if (!owed) return;  // the session retired with the box open: nothing can be answered
                send_confirm(pending, *owed);
            }));
        if (accepted != tasks::SubmitResult::accepted) notify_("SYNTH action dispatch queue is full");
    }

    // Answer a confirm action without asking (it was dropped from the queue when its turn ended).
    void deliver_confirm(PendingAction pending, confirm::Outcome owed) {
        const auto accepted = network_.try_submit(
            "network", tasks::TaskClass::current_turn, tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{request_timeout_ms()}, session_,
            tasks::TaskLanes::track_activity(active_actions_, [this, pending = std::move(pending), owed = std::move(owed)](const core::CancellationToken&) {
                if (terminal_.load(std::memory_order_acquire) || session_.is_cancelled()) return;
                send_confirm(pending, owed);
            }));
        if (accepted != tasks::SubmitResult::accepted) notify_("SYNTH action dispatch queue is full");
    }

    // Worker thread. Empty only when the session retired with the box open.
    [[nodiscard]] std::optional<confirm::Outcome> decide_confirm(const PendingAction& pending) {
        const auto& action = pending.action;
        const auto& turn = pending.binding.cancellation;
        const auto deadline = pending.deadline;
        if (tasks::TaskLanes::Clock::now() >= deadline) return confirm::outcome("timed_out", "expired", "expired");
        if (!client_.player_confirm_ready() || !confirm::prompt().installed())
            return confirm::refused("confirm_unavailable", "unavailable", "no confirmation box is available; nothing ran");
        // The turn ended before the action reached the box: answered with the session's reason, nothing is asked.
        if (turn.is_cancelled()) return confirm::outcome_for(confirm::answer_for(turn_end_reason_.load(std::memory_order_acquire)));
        confirm::Binding binding;
        try { binding = confirm::bind(*pending.snapshot, action); }
        catch (const std::invalid_argument& error) { return confirm::refused("command_refused", "rejected", error.what()); }
        const auto generation = pending.snapshot->generation();
        confirm::Io io;
        io.capture = [&] { return capture_fresh(generation, session_); };
        io.ask = [&](const confirm::Binding& shown) {
            if (turn.is_cancelled()) return confirm::answer_for(turn_end_reason_.load(std::memory_order_acquire));
            const auto window = std::min<std::chrono::steady_clock::duration>(
                confirm::confirmation_window, std::max<std::chrono::steady_clock::duration>(
                    deadline - tasks::TaskLanes::Clock::now(), std::chrono::milliseconds{1}));
            return confirm::prompt().ask(shown.summary, session_, terminal_, window);
        };
        io.execute = [&](const runtime::RuntimeActionRequest& request) {
            return request.name == runtime::RuntimeActionName::bring_npc ? bring_npc(request, deadline) : run_native(request, session_, deadline);
        };
        auto decided = confirm::run(binding, io, session_, deadline);
        if (!decided) return std::nullopt;
        if (decided->receipt.outcome == "applied" && action.name != "director_command") notify_("Done: " + binding.summary);
        else if (decided->receipt.outcome == "failed" || decided->receipt.outcome == "unknown")
            notify_("SYNTH could not confirm that the action ran. Check the game.");
        else if (decided->receipt.reason == "binding_mismatch" || decided->receipt.reason == "superseded")
            notify_("That request no longer matches the scene. Nothing happened.");
        return decided;
    }

    // Worker thread. Exactly one confirm result. While the action's turn is still current the result keeps the turn's
    // binding and may carry the server's continuation; once the turn has ended it is sent under the session alone.
    void send_confirm(const PendingAction& pending, const confirm::Outcome& owed) {
        const auto& action = pending.action;
        const auto send = [&](bool owns_turn) {
            auto binding = pending.binding;
            if (!owns_turn) {
                binding.cancellation = session_;
                binding.invalidate_response = {};
            }
            const auto cancellation = pending.binding.cancellation;
            auto snapshot = pending.snapshot;
            return client_.send_confirm_result(action.action_id, action.idempotency_key, owed.status, owed.detail, owed.receipt, std::move(binding),
                [this, snapshot, cancellation](const protocol_native::Line& continuation) {
                    route_line_(continuation, snapshot, cancellation);
                }, owns_turn);
        };
        try {
            auto outcome = send(!pending.binding.cancellation.is_cancelled());
            // The turn ended between the check and the send: the result is still owed, once, under the session.
            if (outcome.status == RequestStatus::cancelled && pending.binding.cancellation.is_cancelled() && !session_.is_cancelled())
                outcome = send(false);
            if (outcome.status != RequestStatus::complete) notify_("SYNTH confirm result delivery failed: " + outcome.detail);
        } catch (const std::exception& error) {
            notify_(std::string{"SYNTH confirm result: "} + error.what());
        }
    }

    // The receipt an ordinary action result carries (synth.action.result.v2 / transfer-result.v2): the same closed codes
    // as the confirm results, derived from the status the client already reports. Trade's own reasons keep their meaning.
    [[nodiscard]] static protocol_native::ActionReceipt receipt_for_result(std::string_view status, std::string_view detail) {
        if (status == "succeeded") return {"applied", "command_run"};
        if (status == "timed_out") return {"expired", "expired"};
        if (status == "failed") return {"failed", ""};
        if (status == "cancelled") {
            if (detail == trade::reason_declined) return {"cancelled", "player_cancel"};
            if (detail.starts_with("stale_")) return {"refused", "binding_mismatch"};
            return {"cancelled", "interrupted"};
        }
        if (status == "rejected" || status == "unavailable" || status == "unsupported_runtime" || status == "unsupported_without_esp")
            return {"refused", "command_refused"};
        return {"unknown", ""};
    }

    struct BarterOutcome final {
        std::string status, detail;
        std::optional<protocol_native::ActionTransferObservation> transfer;
        Snapshot snapshot;
    };

    [[nodiscard]] static protocol_native::ActionTransferObservation unavailable_pair(const protocol_native::Action& action) {
        return {{action.actor, {}, "unavailable"}, {action.target.value_or(protocol_native::Identity{}), {}, "unavailable"}};
    }

    // Worker thread. One fresh copied capture of the scene, taken on the game thread; null when none was taken.
    [[nodiscard]] Snapshot capture_fresh(core::RuntimeGeneration generation, const core::CancellationToken& cancellation) {
        auto promise = std::make_shared<std::promise<Snapshot>>();
        auto future = promise->get_future();
        const auto dispatch = dispatcher_.try_enqueue(generation, [promise](runtime::IFalloutRuntime& fallout) {
            try { promise->set_value(fallout.capture_snapshot(core::SnapshotClock::now(), runtime::RuntimeCapturePurpose::dialogue)); }
            catch (...) { promise->set_value(nullptr); }
        });
        if (dispatch != runtime::DispatchResult::accepted) return nullptr;
        const auto limit = std::chrono::steady_clock::now() + std::chrono::seconds{5};
        while (future.wait_for(std::chrono::milliseconds{10}) != std::future_status::ready) {
            if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
                std::chrono::steady_clock::now() >= limit) return nullptr;
        }
        return future.get();
    }

    // Worker thread. A87-1: after end_conversation released SYNTH's hold, lets the NPC's own AI choose its package
    // again on the game thread (flat only; other runtimes touch nothing). Returns the receipt outcome word.
    [[nodiscard]] std::string resume_after_conversation(const protocol_native::Identity& actor,
                                                        const core::CancellationToken& cancellation) {
        const auto form = confirm::detail::parse_form_id(actor.form_id);
        if (!form) return "conversation_ended";
        auto promise = std::make_shared<std::promise<std::string>>();
        auto future = promise->get_future();
        const auto dispatch = dispatcher_.try_enqueue(cancellation.generation(),
            [promise, who = runtime::RuntimeActorIdentity{*form, actor.origin_plugin, actor.playthrough_id}](
                runtime::IFalloutRuntime& fallout) {
                try { promise->set_value(fallout.resume_after_conversation(who)); }
                catch (...) { promise->set_value("conversation_ended"); }
            });
        if (dispatch != runtime::DispatchResult::accepted) return "conversation_ended";
        const auto limit = std::chrono::steady_clock::now() + std::chrono::seconds{5};
        while (future.wait_for(std::chrono::milliseconds{10}) != std::future_status::ready) {
            if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
                std::chrono::steady_clock::now() >= limit) return "conversation_ended";
        }
        return future.get();
    }

    // Worker thread. A87-3: the narrator's confirmed Bring here, run as the NPC editor's own flat move (npc.travel teleport):
    // the game thread checks the NPC and starts the SYNTHWait call, then this thread waits for the script's answer. Null
    // when it was not dispatched; a move that has not answered in time is pending (its outcome is unknown, it may still
    // happen).
    [[nodiscard]] std::optional<runtime::RuntimeActionResult> bring_npc(const runtime::RuntimeActionRequest& request,
                                                                        core::SnapshotClock::time_point deadline) {
        using Status = runtime::RuntimeActionStatus;
        const auto& cancellation = request.cancellation;
        const auto stopped = [&] {
            return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) || core::SnapshotClock::now() >= deadline;
        };
        auto promise = std::make_shared<std::promise<std::optional<NpcTravel::Start>>>();
        auto future = promise->get_future();
        const NpcTravel::Request move{request.actor.form_id, request.actor.origin_plugin, request.actor.playthrough_id,
                                      NpcTravel::Action::TELEPORT};
        const auto dispatch = dispatcher_.try_enqueue(cancellation.generation(), [promise, move](runtime::IFalloutRuntime& fallout) {
            try { promise->set_value(fallout.start_npc_travel(move)); }
            catch (...) { promise->set_value(std::nullopt); }
        });
        if (dispatch != runtime::DispatchResult::accepted) return std::nullopt;
        while (future.wait_for(std::chrono::milliseconds{10}) != std::future_status::ready) {
            if (stopped()) return std::nullopt;
        }
        const auto start = future.get();
        if (!start) return runtime::RuntimeActionResult{Status::unavailable, "the NPC is not loaded in this playthrough or the move is unavailable"};
        auto outcome = start->outcome;
        // The script answers within a few frames; the NPC editor's own call waits about six seconds.
        const auto until = std::min(deadline, core::SnapshotClock::now() + std::chrono::seconds{10});
        while (!outcome) {
            if (const auto result = NpcTravel::get().result(start->ticket)) { outcome = result->outcome; break; }
            if (stopped() || core::SnapshotClock::now() >= until)
                return runtime::RuntimeActionResult{Status::failed, "the move did not answer in time; it may still happen", {}, {}, true};
            std::this_thread::sleep_for(std::chrono::milliseconds{10});
        }
        switch (*outcome) {
        case NpcTravel::Outcome::DONE: return runtime::RuntimeActionResult{Status::succeeded, "the NPC was moved to the player"};
        case NpcTravel::Outcome::FULL: return runtime::RuntimeActionResult{Status::rejected, "too many NPCs already wait to be sent back"};
        case NpcTravel::Outcome::NO_RETURN:
        case NpcTravel::Outcome::BLOCKED: break;
        }
        return runtime::RuntimeActionResult{Status::rejected, "the game cannot move this NPC now (combat, scene, quest, follower or menu)"};
    }

    // Worker thread. One native request on the game thread with the same completion, deadline and pending
    // rules as every other action; null when it was not dispatched or did not complete.
    [[nodiscard]] std::optional<runtime::RuntimeActionResult> run_native(const runtime::RuntimeActionRequest& request,
                                                                         const core::CancellationToken& cancellation,
                                                                         core::SnapshotClock::time_point deadline) {
        for (;;) {
            auto completion = std::make_shared<RuntimeActionCompletion>();
            const auto dispatch = dispatcher_.try_enqueue(cancellation.generation(),
                [completion, request, cancellation, deadline](runtime::IFalloutRuntime& fallout) {
                    completion->execute([&] { return fallout.execute_action(request); }, cancellation, deadline);
                });
            if (dispatch != runtime::DispatchResult::accepted) return std::nullopt;
            std::unique_lock lock{completion->mutex};
            while (completion->phase != RuntimeActionCompletion::Phase::complete) {
                if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
                    tasks::TaskLanes::Clock::now() >= deadline) {
                    if (completion->phase == RuntimeActionCompletion::Phase::pending)
                        completion->phase = RuntimeActionCompletion::Phase::abandoned;
                    if (completion->phase != RuntimeActionCompletion::Phase::executing) return std::nullopt;
                }
                completion->changed.wait_for(lock, std::chrono::milliseconds{10});
            }
            if (!completion->result) return std::nullopt;
            if (!completion->result->pending) return completion->result;
            lock.unlock();
            if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
                tasks::TaskLanes::Clock::now() >= deadline) return std::nullopt;
            std::this_thread::sleep_for(std::chrono::milliseconds{25});
        }
    }

    // Worker thread. Asks the player to give the caps an NPC asked for. Empty means Give Caps; otherwise the result status
    // and detail to send, or an empty status when the session retired and no result is owed.
    [[nodiscard]] std::optional<std::pair<std::string, std::string>> confirm_payment(
        const core::RuntimeSnapshot& snapshot, const protocol_native::Action& action, const runtime::RuntimeActionRequest& request,
        const core::CancellationToken& cancellation, core::SnapshotClock::time_point deadline) {
        if (!confirm::prompt().installed())
            return std::pair<std::string, std::string>{"rejected", "no confirmation box is available; no caps were taken"};
        std::string asker = "Someone";
        for (const auto& actor : snapshot.actors())
            if (actor_key(identity(actor)) == actor_key(action.actor) && !actor.name().empty()) asker = actor.name();
        const auto held = request.item ? request.item->count : 0U;
        auto body = asker + " asks you for " + std::to_string(request.amount) + (request.amount == 1 ? " cap." : " caps.") +
            "\n\nYou have " + std::to_string(held) + (held == 1 ? " cap." : " caps.");
        const auto window = std::min<std::chrono::steady_clock::duration>(
            confirm::confirmation_window, std::max<std::chrono::steady_clock::duration>(
                deadline - tasks::TaskLanes::Clock::now(), std::chrono::milliseconds{1}));
        const auto answer = confirm::prompt().ask(std::move(body), cancellation, terminal_, window, confirm::Prompt::Kind::payment);
        switch (answer) {
        case confirm::Answer::yes: return std::nullopt;
        case confirm::Answer::withdrawn: return std::pair<std::string, std::string>{};
        case confirm::Answer::cancel:
            notify_("You declined. No caps were given.");
            return std::pair<std::string, std::string>{"cancelled", "player_declined"};
        case confirm::Answer::expired: return std::pair<std::string, std::string>{"timed_out", "the request for caps expired unanswered"};
        case confirm::Answer::unavailable:
            return std::pair<std::string, std::string>{"rejected", "no confirmation box is available; no caps were taken"};
        default: return std::pair<std::string, std::string>{"cancelled", "the player's turn ended before an answer; no caps were taken"};
        }
    }

    // Worker thread. Binds the offer to its captured scene, asks the player, and carries out only an
    // answered Yes that still matches. Null means the turn ended and no receipt is owed.
    [[nodiscard]] std::optional<BarterOutcome> run_barter(const PendingAction& pending, const core::CancellationToken& cancellation,
                                                          core::SnapshotClock::time_point deadline) {
        const auto& action = pending.action;
        if (trade::trading_stopped().load(std::memory_order_acquire))
            return BarterOutcome{"rejected", "trading is stopped for this game session; nothing was bought", std::nullopt, nullptr};
        trade::TradeOffer offer;
        try { offer = trade::prepare_trade_offer(*pending.snapshot, action, cancellation); }
        catch (const std::invalid_argument& error) {
            return BarterOutcome{"rejected", error.what(), std::nullopt, nullptr};
        }
        const auto generation = pending.snapshot->generation();
        trade::TradeIo io;
        io.ask = [&](const trade::TradeOffer& shown) {
            const auto window = std::min<std::chrono::steady_clock::duration>(
                trade::confirmation_window, std::max<std::chrono::steady_clock::duration>(
                    deadline - tasks::TaskLanes::Clock::now(), std::chrono::milliseconds{1}));
            return trade::prompt().ask(shown, cancellation, terminal_, window);
        };
        io.capture = [&] { return capture_fresh(generation, cancellation); };
        io.transfer = [&](const runtime::RuntimeActionRequest& request) { return run_native(request, cancellation, deadline); };
        auto run = trade::run_trade(offer, pending.snapshot, io, cancellation, deadline);
        if (!run) return std::nullopt;
        if (run->stop_trading) {
            trade::trading_stopped().store(true, std::memory_order_release);
            notify_("SYNTH trading stopped: the last sale could not be verified. Check your inventory.");
        } else if (run->status == "succeeded") {
            notify_("Bought " + std::to_string(offer.count) + " " + offer.item.display_name + " from " + offer.seller_name +
                    " for " + std::to_string(offer.price) + " caps.");
            if (observe_world_event_ && run->snapshot) {
                observe_world_event_(run->snapshot, trade::make_confirmed_purchase_event(offer, core::SnapshotClock::now()));
            }
        } else if (run->status == "cancelled" && run->detail == trade::reason_declined) {
            notify_("You declined. Nothing changed.");
        } else if (run->status == "cancelled" || run->status == "timed_out") {
            notify_("That offer is no longer valid. Nothing changed.");
        }
        BarterOutcome outcome{std::move(run->status), std::move(run->detail), std::nullopt, run->snapshot};
        if (run->snapshot && action.target)
            outcome.transfer = trade::observe_pair(*run->snapshot, offer, action.actor, *action.target, client_.extended_inventory_ready());
        return outcome;
    }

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
    runtime::GameThreadDispatcher& dispatcher_;
    PlayerDialogue& dialogue_;
    ContextPublication& context_;
    const std::atomic_bool& terminal_;
    core::CancellationToken session_;
    WaitActionLifetime wait_lifetime_;
    WaitActionReplayGuard wait_replays_;
    RouteLine route_line_;
    EndConversation end_conversation_;
    ReleaseSocial release_social_;
    Notify notify_;
    FreezePipVision freeze_pipvision_;
    DescribePipVision describe_pipvision_;
    ObserveWorldEvent observe_world_event_;
    std::atomic_size_t active_actions_{};
    std::atomic<confirm::Interrupt> turn_end_reason_{confirm::Interrupt::interrupted};
    std::mutex action_mutex_;
    std::deque<PendingAction> pending_actions_;
    // action.before_reply.v1 actions, started by pump(runtime, true) ahead of the speech idle gate.
    std::deque<PendingAction> early_actions_;
    std::uint64_t next_serial_{};
};

}  // namespace synth::client
