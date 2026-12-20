#pragma once

// Follow, Follow an actor, Stop Following, Take a Seat and Set Pace orders. The server only names the order (and, for Set
// Pace, one closed pace word; for Follow, one captured nearby actor); the game applies it through the runtime adapter, and
// the order is bound to the exact reply line it rode on. Nothing here touches an actor: validation and receipts are
// engine-free, the adapter owns the physical order.

#include "protocol/v1_codec.hpp"
#include "fallout/fallout_runtime.hpp"
#include "targeting/targeting.hpp"
#include <algorithm>
#include <array>
#include <charconv>
#include <cstdio>
#include <deque>
#include <mutex>
#include <string>
#include <unordered_set>
#include <vector>

namespace synth::client {

[[nodiscard]] inline bool is_order_action(std::string_view name) noexcept {
    return name == "follow_player" || name == "stop_following" || name == "take_a_seat" || name == "set_pace" || name == "follow";
}

// Set Pace's closed argument: default (the Follow package as authored), walk, jog or run.
inline constexpr std::array<std::string_view, 4> kOrderPaces{"default", "walk", "jog", "run"};

// Advertised only by a runtime whose adapter applies and observes the orders (orders_ready()).
inline void append_order_capabilities(std::vector<std::string>& capabilities, core::RuntimeVariant variant, bool orders_ready) {
    if ((variant == core::RuntimeVariant::flat || variant == core::RuntimeVariant::vr) && orders_ready) {
        capabilities.push_back("action.follow_player");
        capabilities.push_back("action.stop_following");
        capabilities.push_back("action.take_a_seat");
        capabilities.push_back("action.set_pace");
        capabilities.push_back("action.order_verified");
    }
}

[[nodiscard]] inline std::string order_actor_key(const protocol_native::Identity& actor) {
    std::string plugin{actor.origin_plugin};
    std::ranges::transform(plugin, plugin.begin(), [](unsigned char c) { return static_cast<char>(c >= 'A' && c <= 'Z' ? c + ('a' - 'A') : c); });
    return actor.form_id + "|" + plugin + "|" + actor.playthrough_id;
}

// Remembers the NPC reply lines this session accepted, so an order applies only for the exact line it rode on.
// A cancelled or replaced turn never applies its order. A reply line carries one order for its speaker, or a group
// order: one order per member (up to 5, each once), and only actions marked as group orders name another actor.
class OrderReplyBinding final {
public:
    void note_reply(const protocol_native::Line& line, const protocol_native::Identity& speaker, const core::CancellationToken& turn) {
        if (line.line_id.empty() || line.line_id.size() > 128 || turn.is_cancelled()) return;
        std::scoped_lock lock{mutex_};
        if (replies_.size() >= 64) replies_.pop_front();
        replies_.push_back(Reply{line.generation, line.request_id, line.turn_id, line.line_id, order_actor_key(speaker), turn, false});
    }

    // Called under the action queue lock path; true exactly once per reply line (per member for a group order) while
    // its turn is live.
    [[nodiscard]] bool claim(const protocol_native::Line& line, const protocol_native::Action& action, const core::CancellationToken& turn) {
        if (action.reply_line_id.empty() || turn.is_cancelled()) return false;
        const auto actor = order_actor_key(action.actor);
        std::scoped_lock lock{mutex_};
        for (auto& reply : replies_) {
            if (reply.line_id != action.reply_line_id) continue;
            if (reply.consumed || reply.generation != line.generation || reply.request_id != line.request_id ||
                reply.turn_id != line.turn_id || reply.turn.is_cancelled() || reply.turn.generation() != turn.generation()) return false;
            if (!action.group) {
                if (reply.actor != actor || !reply.members.empty()) return false;
                reply.consumed = true;
                return true;
            }
            if (!is_order_action(action.name) || reply.members.size() >= kGroupLimit ||
                std::ranges::find(reply.members, actor) != reply.members.end()) return false;
            reply.members.push_back(actor);
            return true;
        }
        return false;
    }

    void clear() {
        std::scoped_lock lock{mutex_};
        replies_.clear();
    }

private:
    static constexpr std::size_t kGroupLimit = 5;
    struct Reply {
        std::uint64_t generation{};
        std::string request_id, turn_id, line_id, actor;
        core::CancellationToken turn;
        bool consumed{};
        std::vector<std::string> members; // Group order members already claimed on this line.
    };
    std::mutex mutex_;
    std::deque<Reply> replies_;
};

// A bounded receipt on the existing action-detail channel, like Wait. A queue acceptance or another
// actor's observation never becomes a remembered success.
[[nodiscard]] inline std::string verified_order_result(const protocol_native::Action& action,
    const runtime::RuntimeActionRequest& request, const runtime::RuntimeOrderObservation& observed) {
    if (!observed.confirms_success(request) || action.action_id != request.action_id || action.capability != "action." + action.name ||
        !is_order_action(action.name) || action.actor.playthrough_id != request.actor.playthrough_id)
        throw std::invalid_argument{"order result has no owned physical postcondition"};
    std::uint32_t form{};
    const auto& id = action.actor.form_id;
    if (id.size() != 10 || !id.starts_with("0x")) throw std::invalid_argument{"invalid order result actor"};
    const auto parsed = std::from_chars(id.data() + 2, id.data() + id.size(), form, 16);
    if (parsed.ec != std::errc{} || parsed.ptr != id.data() + id.size() || form != request.actor.form_id)
        throw std::invalid_argument{"order result actor identity differs"};
    char package[11]{}, seat[11]{};
    std::snprintf(package, sizeof(package), "0x%08X", observed.owned_package);
    std::snprintf(seat, sizeof(seat), "0x%08X", observed.seat_form);
    json::Value::Object receipt{
        {"schema", "synth.action.order.result.v1"}, {"action_id", action.action_id}, {"action", action.name},
        {"actor", protocol_native::identity_value(action.actor)}, {"reply_line_id", action.reply_line_id},
        {"following", observed.follows_player}, {"seated", observed.seated}, {"released", observed.released},
        {"owned_package", package}, {"seat", seat}, {"reload_policy", "release_owned_order"}};
    // Set Pace alone reports the pace the running follow package now has.
    if (action.name == "set_pace") {
        if (observed.pace >= kOrderPaces.size()) throw std::invalid_argument{"order result pace is unknown"};
        receipt.emplace_back("pace", std::string{kOrderPaces[observed.pace]});
    }
    // Follow alone reports the actor the running follow-actor package follows: the action's own target.
    if (action.name == "follow") {
        // prepare_order_action parsed request.form from this action's target.
        if (!action.target || request.form == 0 || !observed.follows_actor || observed.target_form != request.form)
            throw std::invalid_argument{"order result target differs"};
        receipt.emplace_back("follows_actor", true);
        receipt.emplace_back("target", protocol_native::identity_value(*action.target));
    }
    auto encoded = json::write(json::Value{std::move(receipt)});
    if (encoded.size() > 1024) throw std::invalid_argument{"order physical receipt exceeds detail budget"};
    return encoded;
}

// The NPC must be the addressed, live, non-player actor of this playthrough; the order carries no target and no
// arguments, except Set Pace's one closed pace and Follow's one captured actor, and the game decides where and how it is
// applied.
[[nodiscard]] inline runtime::RuntimeActionRequest prepare_order_action(const core::RuntimeSnapshot& snapshot,
    const protocol_native::Action& action, const core::CancellationToken& turn, core::SnapshotClock::time_point deadline) {
    if (snapshot.game() != core::Game::fallout4 || (snapshot.variant() != core::RuntimeVariant::flat && snapshot.variant() != core::RuntimeVariant::vr) ||
        turn.is_cancelled() || snapshot.generation() != turn.generation() || snapshot.frame() == 0 ||
        deadline <= core::SnapshotClock::now() || deadline <= snapshot.captured_at() ||
        !is_order_action(action.name) || action.capability != "action." + action.name ||
        action.action_id.empty() || action.action_id.size() > 128 || action.reply_line_id.empty() ||
        action.reply_line_id.size() > 128 || (action.name == "follow") != action.target.has_value() || !action.arguments.is_object() ||
        action.arguments.as_object().size() != (action.name == "set_pace" ? 1U : 0U))
        throw std::invalid_argument{"invalid order owner, deadline, reply binding or arguments"};
    std::uint8_t pace{};
    if (action.name == "set_pace") {
        const auto* word = action.arguments.find("pace");
        const auto found = word && word->is_string() ? std::ranges::find(kOrderPaces, word->as_string()) : kOrderPaces.end();
        if (found == kOrderPaces.end()) throw std::invalid_argument{"set_pace requires one pace: walk, jog, run or default"};
        pace = static_cast<std::uint8_t>(found - kOrderPaces.begin());
    }
    (void)protocol_native::identity(protocol_native::identity_value(action.actor));
    std::uint32_t form_id{};
    if (action.actor.form_id.size() != 10 || !action.actor.form_id.starts_with("0x"))
        throw std::invalid_argument{"invalid order actor FormID"};
    const auto parsed = std::from_chars(action.actor.form_id.data() + 2, action.actor.form_id.data() + 10, form_id, 16);
    if (parsed.ec != std::errc{} || parsed.ptr != action.actor.form_id.data() + 10 || form_id == 0 ||
        form_id == 0x14 || form_id == snapshot.player().form_id() || action.actor.playthrough_id != snapshot.player().playthrough_id())
        throw std::invalid_argument{"an order requires an NPC in this playthrough"};
    const core::ActorSnapshot* performer{};
    for (const auto& actor : snapshot.actors()) {
        if (actor.form_id() != form_id) continue;
        if (performer || actor.origin_plugin() != action.actor.origin_plugin ||
            actor.playthrough_id() != action.actor.playthrough_id || !actor.alive() || actor.disabled())
            throw std::invalid_argument{"unavailable, ambiguous or mismatched order actor"};
        performer = &actor;
    }
    if (!performer) throw std::invalid_argument{"order actor is absent from the captured scene"};
    // A hostile or fighting NPC takes no order; the game's own AI keeps priority in combat.
    if (performer->in_combat() || performer->hostile_to_player())
        throw std::invalid_argument{"order actor is in combat or hostile"};
    // Follow: one captured, live, calm actor of this playthrough within 1024 units of the NPC, never the player (the server
    // sends Follow Player for that) and never the NPC itself. The adapter checks it again live, with its cell.
    std::uint32_t leader{};
    if (action.name == "follow") {
        (void)protocol_native::identity(protocol_native::identity_value(*action.target));
        const auto& text = action.target->form_id;
        if (text.size() != 10 || !text.starts_with("0x")) throw std::invalid_argument{"invalid Follow target FormID"};
        const auto read = std::from_chars(text.data() + 2, text.data() + 10, leader, 16);
        if (read.ec != std::errc{} || read.ptr != text.data() + 10 || leader == 0 || leader == 0x14 ||
            leader == snapshot.player().form_id() || leader == form_id || action.target->playthrough_id != snapshot.player().playthrough_id())
            throw std::invalid_argument{"target_unavailable: Follow requires another actor of this playthrough"};
        const core::ActorSnapshot* found{};
        for (const auto& actor : snapshot.actors()) {
            if (actor.form_id() != leader) continue;
            if (found || actor.origin_plugin() != action.target->origin_plugin || actor.playthrough_id() != action.target->playthrough_id ||
                !actor.alive() || actor.disabled() || actor.hostile_to_player())
                throw std::invalid_argument{"target_unavailable: unavailable, hostile, ambiguous or mismatched Follow target"};
            found = &actor;
        }
        if (!found) throw std::invalid_argument{"target_unavailable: the Follow target is absent from the captured scene"};
        if (!(targeting::distance(performer->position(), found->position()) <= 1024.0))
            throw std::invalid_argument{"target_unavailable: the Follow target is out of the NPC's reach"};
    }
    const auto name = action.name == "follow_player" ? runtime::RuntimeActionName::follow_player
        : action.name == "stop_following" ? runtime::RuntimeActionName::stop_following
        : action.name == "follow" ? runtime::RuntimeActionName::follow_actor
        : action.name == "set_pace" ? runtime::RuntimeActionName::set_pace : runtime::RuntimeActionName::take_a_seat;
    runtime::RuntimeActionRequest request{name, {form_id, performer->origin_plugin(), performer->playthrough_id()}, {}, turn, deadline,
        action.action_id};
    request.pace = pace;
    request.form = leader;
    return request;
}

}  // namespace synth::client
