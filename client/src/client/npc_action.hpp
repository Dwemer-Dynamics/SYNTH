#pragma once

// Come Closer, Surrender, Return Home, Sleep, Make Follower and Pick Up Item. The server only names the action; the
// flat game applies it through one owned Papyrus call and reports what it observed. Nothing here touches an actor:
// validation is engine-free, the adapter (FlatNpcAction) owns the physical action.

#include "protocol/v1_codec.hpp"
#include "client/action_inventory.hpp"
#include "fallout/fallout_runtime.hpp"
#include <charconv>
#include <string>
#include <vector>

namespace synth::client {

[[nodiscard]] inline bool is_npc_action(std::string_view name) noexcept {
    return name == "come_closer" || name == "surrender" || name == "return_home" || name == "sleep" ||
        name == "make_follower" || name == "pickup_item";
}

// Flat only: VR has no audited adapter for these yet, so it never lists them and the server never sends them.
inline void append_npc_action_capabilities(std::vector<std::string>& capabilities, core::RuntimeVariant variant) {
    if (variant != core::RuntimeVariant::flat) return;
    for (const auto* name : {"come_closer", "surrender", "return_home", "sleep", "make_follower", "pickup_item"})
        capabilities.push_back(std::string{"action."} + name);
}

// The NPC must be the addressed, live, non-player actor of this playthrough. Pick Up Item names one exact observed world
// item; every other action carries no target and no argument.
[[nodiscard]] inline runtime::RuntimeActionRequest prepare_npc_action(const core::RuntimeSnapshot& snapshot,
    const protocol_native::Action& action, const core::CancellationToken& turn, core::SnapshotClock::time_point deadline) {
    if (action.name == "pickup_item") {
        auto pickup = prepare_pickup_action(snapshot, action, turn, deadline);
        runtime::RuntimeActionRequest request{runtime::RuntimeActionName::pickup_item, std::move(pickup.actor), {}, turn, deadline,
            action.action_id};
        request.form = pickup.item.reference_id;
        return request;
    }
    if (snapshot.game() != core::Game::fallout4 || snapshot.variant() != core::RuntimeVariant::flat ||
        turn.is_cancelled() || snapshot.generation() != turn.generation() || snapshot.frame() == 0 ||
        deadline <= core::SnapshotClock::now() || deadline <= snapshot.captured_at() ||
        !is_npc_action(action.name) || action.capability != "action." + action.name ||
        action.action_id.empty() || action.action_id.size() > 128 || action.target ||
        !action.arguments.is_object() || !action.arguments.as_object().empty())
        throw std::invalid_argument{"invalid NPC action owner, deadline or arguments"};
    (void)protocol_native::identity(protocol_native::identity_value(action.actor));
    std::uint32_t form_id{};
    if (action.actor.form_id.size() != 10 || !action.actor.form_id.starts_with("0x"))
        throw std::invalid_argument{"invalid NPC action actor FormID"};
    const auto parsed = std::from_chars(action.actor.form_id.data() + 2, action.actor.form_id.data() + 10, form_id, 16);
    if (parsed.ec != std::errc{} || parsed.ptr != action.actor.form_id.data() + 10 || form_id == 0 ||
        form_id == 0x14 || form_id == snapshot.player().form_id() || action.actor.playthrough_id != snapshot.player().playthrough_id())
        throw std::invalid_argument{"an NPC action requires an NPC in this playthrough"};
    const core::ActorSnapshot* performer{};
    for (const auto& actor : snapshot.actors()) {
        if (actor.form_id() != form_id) continue;
        if (performer || actor.origin_plugin() != action.actor.origin_plugin ||
            actor.playthrough_id() != action.actor.playthrough_id || !actor.alive() || actor.disabled())
            throw std::invalid_argument{"unavailable, ambiguous or mismatched NPC action actor"};
        performer = &actor;
    }
    if (!performer) throw std::invalid_argument{"NPC action actor is absent from the captured scene"};
    // Only Surrender belongs to a fight; the others wait until the NPC is calm. The adapter checks again live.
    const bool fighting = performer->in_combat() || performer->hostile_to_player();
    if (action.name == "surrender" ? !performer->in_combat() : fighting)
        throw std::invalid_argument{action.name == "surrender" ? "Surrender requires an NPC in combat" : "the NPC is in combat or hostile"};
    const auto name = action.name == "come_closer" ? runtime::RuntimeActionName::come_closer
        : action.name == "surrender" ? runtime::RuntimeActionName::surrender
        : action.name == "return_home" ? runtime::RuntimeActionName::return_home
        : action.name == "sleep" ? runtime::RuntimeActionName::sleep : runtime::RuntimeActionName::make_follower;
    return {name, {form_id, performer->origin_plugin(), performer->playthrough_id()}, {}, turn, deadline, action.action_id};
}

}  // namespace synth::client
