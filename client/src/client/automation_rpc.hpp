#pragma once

// The server automations' three game calls (protocol v2 game RPC): `npc.order` gives one NPC one closed order,
// `automation.state` reads the clock, the player's fight and place and up to eight NPCs, and `narrator.cue` has the private
// narrator speak one line of a script when it is free. Flat only; VR never lists them.
//
// An order is the same RuntimeActionRequest a dialogue action makes, checked by the same prepare functions against a fresh
// capture and run by the same adapter, so an automation can do nothing a reply could not. It is owned by the runtime
// generation: a load, new game or the main menu ends it. The server names each order with a request id and asks again with
// that id until it is done, so an order whose answer was lost is never given twice.

#include "client/action_inventory.hpp"
#include "client/npc_action.hpp"
#include "client/order_action.hpp"
#include "client/wait_action.hpp"
#include "fallout/fallout_runtime.hpp"
#include "features/automation/AutomationState.h"
#include "net/game_rpc_reads.hpp"

#include <algorithm>
#include <chrono>
#include <deque>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <thread>
#include <utility>
#include <vector>

namespace synth::client {

// The orders of this session, by request id. One lives here for the whole plugin session so a rebound wake channel still
// answers an order it already gave.
class AutomationOrders final {
public:
    using Clock = core::SnapshotClock;

    struct Order {
        // Guards everything below: a game-thread step the channel thread stopped waiting for may still finish.
        std::mutex mutex;
        protocol_native::Action action;
        std::string echo;  // The exact order as asked; a request id never changes its order.
        std::optional<runtime::RuntimeActionRequest> request;
        bool done{};
        bool ok{};
        bool at_place{};
        std::string detail;
    };

    // The order of this request id: the stored one, or a new one made from `action`. Nothing when the id already names a
    // different order.
    [[nodiscard]] std::shared_ptr<Order> take(protocol_native::Action action, const std::string& echo) {
        const std::scoped_lock lock{mutex_};
        for (const auto& order : orders_)
            if (order->action.action_id == action.action_id) return order->echo == echo ? order : nullptr;
        if (orders_.size() == maximum_orders) orders_.pop_front();
        auto order = std::make_shared<Order>();
        order->action = std::move(action);
        order->echo = echo;
        orders_.push_back(order);
        return order;
    }

private:
    static constexpr std::size_t maximum_orders = 32;

    std::mutex mutex_;
    std::deque<std::shared_ptr<Order>> orders_;
};

// Script lines waiting for the private narrator, oldest first. The RPC thread adds one; the game thread takes it in a quiet
// moment. A load, new game or main menu drops them, and so does waiting too long.
class NarratorCues final {
public:
    using Clock = std::chrono::steady_clock;

    // False when no more can wait. The same id again is the same line.
    [[nodiscard]] bool add(const std::string& id, core::RuntimeGeneration generation, Clock::time_point now = Clock::now()) {
        const std::scoped_lock lock{mutex_};
        prune(generation, now);
        if (id == sent_ || std::ranges::find(cues_, id, &Cue::id) != cues_.end()) return true;
        if (cues_.size() >= maximum_cues) return false;
        cues_.push_back({id, generation, now + longest_wait});
        return true;
    }

    [[nodiscard]] std::optional<std::string> next(core::RuntimeGeneration generation, Clock::time_point now) {
        const std::scoped_lock lock{mutex_};
        prune(generation, now);
        return cues_.empty() ? std::nullopt : std::optional{cues_.front().id};
    }

    void sent(const std::string& id) {
        const std::scoped_lock lock{mutex_};
        sent_ = id;
        std::erase_if(cues_, [&id](const Cue& cue) { return cue.id == id; });
    }

private:
    struct Cue final {
        std::string id;
        core::RuntimeGeneration generation;
        Clock::time_point expires;
    };
    static constexpr std::size_t maximum_cues = 8;
    static constexpr std::chrono::seconds longest_wait{90}; // The server gives up on a line after 120 seconds.

    void prune(core::RuntimeGeneration generation, Clock::time_point now) {
        std::erase_if(cues_, [&](const Cue& cue) { return cue.generation != generation || cue.expires <= now; });
    }

    std::mutex mutex_;
    std::deque<Cue> cues_;
    std::string sent_;
};

// What the calls need from the plugin session. `turn` owns an order (the session's own token, not a dialogue turn's);
// `wait_lifetime` owns an accepted Wait, as it does for dialogue.
struct AutomationRpcSources final {
    runtime::GameThreadDispatcher& dispatcher;
    AutomationOrders& orders;
    std::string session_id;
    std::function<core::CancellationToken()> turn;
    std::function<core::CancellationToken()> wait_lifetime;
    std::function<bool()> stopping;
    std::function<bool()> companion_orders;
    std::function<bool(const std::string&)> narrator_cue;
};

namespace automation_rpc_detail {

[[nodiscard]] inline bool companion_order(std::string_view name) noexcept {
    return name == "follow_player" || name == "stop_following" || name == "take_a_seat";
}

// Plain text for the log and the automation's history: no control characters, at most 200 bytes on a UTF-8 boundary.
[[nodiscard]] inline std::string bounded_detail(std::string text) {
    std::ranges::replace_if(text, [](unsigned char c) { return c < 0x20 || c == 0x7F; }, ' ');
    if (text.size() <= 200) return text;
    std::size_t end = 200;
    while (end > 0 && (static_cast<unsigned char>(text[end]) & 0xC0) == 0x80) --end;
    text.resize(end);
    return text;
}

// An actor of a request: `form_id` and `origin_plugin`, never a form created in the save. The player is allowed only as the
// target of a gift.
[[nodiscard]] inline std::optional<protocol_native::Identity> actor(const json::Value* form, const json::Value* plugin,
                                                                    const std::string& playthrough, bool player_allowed) {
    using namespace transport::game_rpc_detail;
    if (!form || !form->is_string() || !plugin || !plugin->is_string() || !valid_plugin(plugin->as_string())) return std::nullopt;
    const auto form_id = parse_hex_form(form->as_string());
    if (!form_id || (*form_id >> 24) == 0xFF || (*form_id == 0x14 && !player_allowed)) return std::nullopt;
    return protocol_native::Identity{form->as_string(), plugin->as_string(), playthrough, {}, {}};
}

// The closed orders and what each may carry. Nothing for an unknown order or a member it does not take.
[[nodiscard]] inline std::optional<protocol_native::Action> order_action(const json::Value& params, std::string_view session) {
    using namespace transport::game_rpc_detail;
    const auto* playthrough = params.find("playthrough_id");
    const auto* session_id = params.find("session_id");
    const auto* request = params.find("request_id");
    const auto* name = params.find("action");
    const auto* arguments = params.find("arguments");
    if (params.as_object().size() != (arguments ? 7u : 6u) ||
        !only_keys(params, {"playthrough_id", "session_id", "request_id", "form_id", "origin_plugin", "action", "arguments"}) ||
        !playthrough || !valid_scoped_id(*playthrough) || !session_id || !valid_scoped_id(*session_id) ||
        session_id->as_string() != session || !request || !valid_scoped_id(*request) || !name || !name->is_string() ||
        (arguments && !arguments->is_object()))
        return std::nullopt;
    const auto performer = actor(params.find("form_id"), params.find("origin_plugin"), playthrough->as_string(), false);
    if (!performer) return std::nullopt;
    const auto& order = name->as_string();
    const auto size = arguments ? arguments->as_object().size() : 0;
    const auto argument = [arguments](const char* key) -> const json::Value* { return arguments ? arguments->find(key) : nullptr; };

    protocol_native::Action action;
    action.action_id = action.idempotency_key = action.reply_line_id = request->as_string();
    action.actor = *performer;
    action.arguments = json::Value{json::Value::Object{}};
    if (order == "give_item" || order == "give_caps" || order == "move_to") {
        const auto target = actor(argument("target_form_id"), argument("target_origin_plugin"), playthrough->as_string(), order != "move_to");
        if (!target) return std::nullopt;
        action.target = *target;
        json::Value::Object given;
        if (order != "move_to") {
            const auto* amount = argument("amount");
            if (!amount || !std::holds_alternative<std::uint64_t>(amount->storage()) || amount->as_uint64() == 0 ||
                amount->as_uint64() > 1'000'000)
                return std::nullopt;
            if (order == "give_item") {
                const auto* item = argument("item");
                if (!valid_letter_text(item, 255, 255)) return std::nullopt;
                given.emplace_back("item", item->as_string());
            }
            given.emplace_back("amount", amount->as_uint64());
        }
        if (size != (order == "give_item" ? 4u : order == "give_caps" ? 3u : 2u)) return std::nullopt;
        action.arguments = json::Value{std::move(given)};
        action.name = order == "move_to" ? order : order + "_to";
    } else if (order == "go_to_place") {
        if (!arguments || !go_to_place_arguments(*arguments)) return std::nullopt;
        action.arguments = *arguments;
        action.name = order;
    } else if (order == "wait_here" || order == "release_wait" || companion_order(order) || order == "come_closer" ||
               order == "return_home" || order == "sleep") {
        if (size != 0) return std::nullopt;
        action.name = order;
    } else {
        return std::nullopt;
    }
    action.capability = "action." + action.name;
    return action;
}

// Game thread: prepares the order against a fresh capture the first time, then runs or continues it.
inline void step_order(runtime::IFalloutRuntime& fallout, AutomationOrders::Order& order, const core::CancellationToken& turn,
                       const core::CancellationToken& wait_lifetime, bool companion_orders) {
    const std::scoped_lock lock{order.mutex};
    if (order.done) return;
    const auto finish = [&order](bool ok, std::string detail) {
        order.done = true;
        order.ok = ok;
        order.detail = bounded_detail(std::move(detail));
    };
    const auto& action = order.action;
    try {
        if (!order.request) {
            if (companion_order(action.name) && (!companion_orders || !fallout.orders_ready()))
                return finish(false, "Companion Orders is off or not installed in this game");
            const auto now = AutomationOrders::Clock::now();
            const auto performer = transport::game_rpc_detail::parse_hex_form(action.actor.form_id).value_or(0);
            auto snapshot = action.target ? fallout.capture_snapshot(now, runtime::RuntimeCapturePurpose::dialogue)
                                          : fallout.capture_actor_snapshot(now, performer);
            const bool gift = action.name == "give_item_to" || action.name == "give_caps_to";
            if (snapshot && gift) snapshot = fallout.enrich_actor_snapshot(snapshot, performer);
            if (!snapshot) return finish(false, "the NPC is not near the player");
            const auto deadline = AutomationOrders::Clock::now() + std::chrono::seconds{30};
            if (action.name == "wait_here" || action.name == "release_wait")
                order.request = prepare_wait_action(*snapshot, action, turn, wait_lifetime, deadline);
            else if (is_order_action(action.name)) order.request = prepare_order_action(*snapshot, action, turn, deadline);
            else if (gift) order.request = prepare_transfer_action(*snapshot, action, turn, deadline);
            else order.request = prepare_npc_action(*snapshot, action, turn, deadline);
        }
        const auto result = fallout.execute_action(*order.request);
        if (result.pending) {
            if (AutomationOrders::Clock::now() >= order.request->deadline) finish(false, "the game did not confirm the order in time");
            return;
        }
        order.at_place = result.at_place;
        auto ok = result.status == runtime::RuntimeActionStatus::succeeded;
        if (action.name == "wait_here" || action.name == "release_wait") ok = result.verified_wait_for(*order.request);
        else if (is_order_action(action.name)) ok = result.verified_order_for(*order.request);
        finish(ok, result.detail);
    } catch (const std::invalid_argument& error) {
        finish(false, error.what());
    } catch (...) {
        // The adapter may already have acted, so the order is closed and never tried again under this id.
        finish(false, "the game could not run the order");
    }
}

inline void add_form(json::Value::Object& row, const char* key, const BglPositions::Form& form) {
    if (form.formId == 0 || !transport::game_rpc_detail::valid_plugin(form.plugin)) {
        row.emplace_back(key, json::Value{});
        return;
    }
    row.emplace_back(key, json::Value{json::Value::Object{{"form_id", transport::game_rpc_detail::hex_form(form.formId)},
                                                          {"origin_plugin", form.plugin},
                                                          {"name", form.name}}});
}

}  // namespace automation_rpc_detail

// npc.order: `pending` until the game confirmed or refused the order; the server asks again with the same request id.
[[nodiscard]] inline transport::RpcMethodTable::Method automation_order_method(AutomationRpcSources sources) {
    return [sources = std::move(sources)](const json::Value& params, std::chrono::milliseconds deadline) {
        using transport::RpcResult;
        const auto until = std::chrono::steady_clock::now() + deadline - std::min(std::chrono::milliseconds{50}, deadline / 10);
        auto action = params.is_object() ? automation_rpc_detail::order_action(params, sources.session_id) : std::nullopt;
        if (!action) return RpcResult::failure("invalid_params");
        const auto order = sources.orders.take(std::move(*action), json::write(params));
        if (!order) return RpcResult::failure("invalid_params");
        const auto turn = sources.turn();
        const auto wait_lifetime = sources.wait_lifetime();
        const auto companion_orders = sources.companion_orders();
        const auto finished = [&order] {
            const std::scoped_lock lock{order->mutex};
            return order->done;
        };
        while (!finished()) {
            const auto left = std::chrono::duration_cast<std::chrono::milliseconds>(until - std::chrono::steady_clock::now());
            if (left < std::chrono::milliseconds{20}) break;
            const auto [status, ran] = transport::game_rpc_detail::run_on_game_thread<bool>(
                sources.dispatcher, turn.generation(), sources.stopping, left,
                [order, turn, wait_lifetime, companion_orders](runtime::IFalloutRuntime& fallout) {
                    automation_rpc_detail::step_order(fallout, *order, turn, wait_lifetime, companion_orders);
                    return true;
                });
            if (status != transport::GameReadStatus::ok) return transport::game_rpc_detail::read_failure(status);
            if (!ran) return RpcResult::failure("failed");
            if (!finished()) std::this_thread::sleep_for(std::chrono::milliseconds{50});
        }
        const std::scoped_lock lock{order->mutex};
        json::Value::Object result;
        for (const auto* key : {"playthrough_id", "session_id", "request_id", "form_id", "origin_plugin", "action"})
            result.emplace_back(key, *params.find(key));
        result.emplace_back("state", std::string{!order->done ? "pending" : order->ok ? "done" : "refused"});
        result.emplace_back("detail", order->detail);
        result.emplace_back("at_place", order->at_place);
        return RpcResult::success(json::Value{std::move(result)});
    };
}

// automation.state: one game-thread read. Unlike an order it needs nobody near the player.
[[nodiscard]] inline transport::RpcMethodTable::Method automation_state_method(AutomationRpcSources sources) {
    return [sources = std::move(sources)](const json::Value& params, std::chrono::milliseconds deadline) {
        using transport::RpcResult;
        using namespace transport::game_rpc_detail;
        const auto invalid = [] { return RpcResult::failure("invalid_params"); };
        if (!params.is_object() || params.as_object().size() != 4 ||
            !only_keys(params, {"playthrough_id", "session_id", "request_id", "actors"}))
            return invalid();
        const auto* playthrough = params.find("playthrough_id");
        const auto* session_id = params.find("session_id");
        const auto* request = params.find("request_id");
        const auto* actors = params.find("actors");
        if (!playthrough || !valid_scoped_id(*playthrough) || !session_id || !valid_scoped_id(*session_id) ||
            session_id->as_string() != sources.session_id || !request || !valid_scoped_id(*request) || !actors ||
            !actors->is_array() || actors->as_array().size() > AutomationState::MAX_ACTORS)
            return invalid();
        std::vector<AutomationState::Target> targets;
        for (const auto& row : actors->as_array()) {
            if (!row.is_object() || row.as_object().size() != 2) return invalid();
            const auto actor = automation_rpc_detail::actor(row.find("form_id"), row.find("origin_plugin"), playthrough->as_string(), false);
            if (!actor) return invalid();
            targets.push_back({parse_hex_form(actor->form_id).value_or(0), actor->origin_plugin});
        }
        const auto [status, read] = run_on_game_thread<std::optional<AutomationState::Read>>(
            sources.dispatcher, sources.turn().generation(), sources.stopping, deadline,
            [targets = std::move(targets)](runtime::IFalloutRuntime& fallout) { return fallout.read_automation_state(targets); });
        if (status != transport::GameReadStatus::ok) return read_failure(status);
        if (!read || read->playthroughId != playthrough->as_string()) return RpcResult::failure("failed");
        json::Value::Object player{{"in_combat", read->playerInCombat}, {"interior", read->interior}};
        automation_rpc_detail::add_form(player, "cell", read->cell);
        automation_rpc_detail::add_form(player, "worldspace", read->worldspace);
        automation_rpc_detail::add_form(player, "location", read->location);
        json::Value::Array rows;
        for (const auto& actor : read->actors) {
            json::Value::Object row{{"form_id", hex_form(actor.formId)}, {"origin_plugin", actor.originPlugin},
                                    {"loaded", actor.loaded}, {"alive", actor.alive}, {"in_combat", actor.inCombat},
                                    {"hostile", actor.hostile}, {"teammate", actor.teammate}};
            row.emplace_back("distance", actor.distance ? json::Value{*actor.distance} : json::Value{});
            row.emplace_back("sees_player", actor.seesPlayer ? json::Value{*actor.seesPlayer} : json::Value{});
            automation_rpc_detail::add_form(row, "location", actor.location);
            rows.emplace_back(std::move(row));
        }
        json::Value::Array missing;
        for (const auto index : read->missing) missing.emplace_back(static_cast<std::uint64_t>(index));
        return RpcResult::success(json::Value{json::Value::Object{
            {"playthrough_id", playthrough->as_string()}, {"session_id", session_id->as_string()},
            {"request_id", request->as_string()}, {"game_time_ticks", read->gameTimeTicks}, {"menu", read->menuOpen},
            {"player", std::move(player)}, {"actors", std::move(rows)}, {"missing", std::move(missing)}}});
    };
}

// narrator.cue: `queued` once the line waits for the narrator, `refused` when no narrator can speak. The request id is the
// script line's id; the client sends it back in the narrator turn, and the server alone knows the words.
[[nodiscard]] inline transport::RpcMethodTable::Method automation_cue_method(AutomationRpcSources sources) {
    return [sources = std::move(sources)](const json::Value& params, std::chrono::milliseconds) {
        using transport::RpcResult;
        using namespace transport::game_rpc_detail;
        const auto invalid = [] { return RpcResult::failure("invalid_params"); };
        if (!params.is_object() || params.as_object().size() != 3 || !only_keys(params, {"playthrough_id", "session_id", "request_id"}))
            return invalid();
        const auto* playthrough = params.find("playthrough_id");
        const auto* session_id = params.find("session_id");
        const auto* request = params.find("request_id");
        if (!playthrough || !valid_scoped_id(*playthrough) || !session_id || !valid_scoped_id(*session_id) ||
            session_id->as_string() != sources.session_id || !request || !request->is_string() ||
            !protocol_native::narrator_cue_id(request->as_string()))
            return invalid();
        const auto queued = !sources.stopping() && sources.narrator_cue(request->as_string());
        return RpcResult::success(json::Value{json::Value::Object{
            {"playthrough_id", playthrough->as_string()}, {"session_id", session_id->as_string()},
            {"request_id", request->as_string()}, {"state", queued ? "queued" : "refused"}}});
    };
}

}  // namespace synth::client
