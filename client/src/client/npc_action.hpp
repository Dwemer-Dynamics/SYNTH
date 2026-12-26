#pragma once

// Come Closer, Move To, Surrender, Return Home, Sleep, Make Follower, Pick Up Item, Go To Place, Send To Settlement and
// Interact Recipe. The server only names the action; the
// game applies it through one owned Papyrus call and reports what it observed. Nothing here touches an actor:
// validation is engine-free, the adapter (FlatNpcAction, or VrNpcAction on VR) owns the physical action.

#include "protocol/v1_codec.hpp"
#include "client/action_inventory.hpp"
#include "fallout/fallout_runtime.hpp"
#include "targeting/targeting.hpp"
#include <algorithm>
#include <charconv>
#include <cmath>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace synth::client {

[[nodiscard]] inline bool is_npc_action(std::string_view name) noexcept {
    return name == "come_closer" || name == "move_to" || name == "surrender" || name == "return_home" || name == "sleep" ||
        name == "make_follower" || name == "pickup_item" || name == "go_to_place" || name == "take_held_item" ||
        name == "interact_recipe" || name == "send_to_settlement";
}

// VR runs every NPC action except Take Held Item (no VR held item) and Interact Recipe (its described wheel action is
// flat) through VrNpcAction. Sleep uses VrNpcAction's cell bed scan and VR SYNTHWait.pex SleepByFormIds.
[[nodiscard]] inline bool is_vr_npc_action(std::string_view name) noexcept {
    return is_npc_action(name) && name != "take_held_item" && name != "interact_recipe" && name != "send_to_settlement";
}

// Flat always lists these; VR lists its 7 core actions once its adapter is ready (vr_adapter_ready), keeping the 128-cap
// first-launch budget intact, while action.sleep is appended in the capabilities_max >= 256 VR tail of
// ContextPublication::capabilities. Take Held Item and Interact Recipe are listed on their own at the end of the manifest.
inline void append_npc_action_capabilities(std::vector<std::string>& capabilities, core::RuntimeVariant variant,
                                           bool vr_adapter_ready = false) {
    if (variant != core::RuntimeVariant::flat && (variant != core::RuntimeVariant::vr || !vr_adapter_ready)) return;
    for (const auto* name : {"come_closer", "move_to", "surrender", "return_home", "sleep", "make_follower", "pickup_item", "go_to_place"})
        if (variant == core::RuntimeVariant::flat || (is_vr_npc_action(name) && std::string_view{name} != "sleep"))
            capabilities.push_back(std::string{"action."} + name);
}

// Use PipVision: the exact capability, empty arguments and no target. The session freezes the frame for the action's
// actor (VisualCapture::begin_action) and checks that actor live there (flat or VR HMD desktop mirror).
[[nodiscard]] inline bool is_use_pipvision(const protocol_native::Action& action) {
    return action.name == "use_pipvision" && action.capability == "action.use_pipvision" && !action.target &&
        action.arguments.is_object() && action.arguments.as_object().empty() && !action.action_id.empty();
}

// Go_To_Place's and Send To Settlement's arguments: exactly the place's name, its BGSLocation form id and the plugin that defines it, as the server
// resolved them from the NPC's remembered places. The adapter checks the plugin against the loaded form.
[[nodiscard]] inline std::optional<std::pair<std::uint32_t, std::string>> go_to_place_arguments(const json::Value& arguments) {
    if (!arguments.is_object() || arguments.as_object().size() != 3) return std::nullopt;
    const auto* name = arguments.find("location");
    const auto* form = arguments.find("location_form_id");
    const auto* plugin = arguments.find("location_origin_plugin");
    if (!name || !name->is_string() || name->as_string().empty() || name->as_string().size() > 255 ||
        !form || !form->is_string() || !plugin || !plugin->is_string()) return std::nullopt;
    const auto& text = form->as_string();
    const auto& file = plugin->as_string();
    std::uint32_t form_id{};
    if (text.size() != 10 || !text.starts_with("0x")) return std::nullopt;
    const auto parsed = std::from_chars(text.data() + 2, text.data() + 10, form_id, 16);
    if (parsed.ec != std::errc{} || parsed.ptr != text.data() + 10 || form_id == 0 || (form_id >> 24) == 0xFF ||
        file.size() < 5 || file.size() > 255 || file.find_first_of("/\\") != std::string::npos) return std::nullopt;
    return std::pair{form_id, file};
}

// Interact Recipe's arguments: the recipe's id, the revision the server read, and 1 to 5 closed steps across all 35
// Fallout 4 Interact effects (plus optional duration, direction and axis). A step may need only earlier steps.
[[nodiscard]] inline std::optional<std::vector<runtime::RuntimeActionRequest::RecipeStep>> interact_recipe_steps(const json::Value& arguments) {
    using Step = runtime::RuntimeActionRequest::RecipeStep;
    if (!arguments.is_object() || arguments.as_object().size() != 3) return std::nullopt;
    const auto* recipe = arguments.find("recipe");
    const auto* revision = arguments.find("revision");
    const auto* list = arguments.find("steps");
    const auto whole = [](const json::Value* value, double maximum) {
        return value && value->is_number() && std::isfinite(value->as_double()) &&
            value->as_double() >= 0.0 && value->as_double() <= maximum &&
            value->as_double() == std::floor(value->as_double());
    };
    if (!recipe || !recipe->is_string() || recipe->as_string().empty() || recipe->as_string().size() > 51 ||
        !whole(revision, 2147483647.0) || !list || !list->is_array() || list->as_array().empty() || list->as_array().size() > 5)
        return std::nullopt;
    std::vector<Step> steps;
    steps.reserve(list->as_array().size());
    for (const auto& item : list->as_array()) {
        if (!item.is_object() || item.as_object().size() < 3 || item.as_object().size() > 6) return std::nullopt;
        for (const auto& [key, _] : item.as_object()) {
            if (key != "effect" && key != "value" && key != "requires" &&
                key != "duration" && key != "direction" && key != "axis")
                return std::nullopt;
        }
        const auto* effect = item.find("effect");
        const auto* value = item.find("value");
        const auto* needs = item.find("requires");
        if (!effect || !effect->is_string() || !value || !value->is_number() ||
            !needs || !needs->is_array() || needs->as_array().size() > steps.size())
            return std::nullopt;
        const auto* spec = runtime::find_interact_effect(effect->as_string());
        if (!spec || !runtime::valid_interact_value(*spec, value->as_double())) return std::nullopt;

        std::uint32_t duration{};
        if (const auto* dur = item.find("duration")) {
            if (!whole(dur, static_cast<double>(runtime::kInteractMaxDuration))) return std::nullopt;
            duration = static_cast<std::uint32_t>(dur->as_double());
            if (!runtime::valid_interact_duration(*spec, duration)) return std::nullopt;
        }
        std::string direction;
        if (const auto* dir = item.find("direction")) {
            if (!dir->is_string() || !runtime::valid_interact_direction(*spec, dir->as_string())) return std::nullopt;
            direction = dir->as_string();
        }
        std::string axis;
        if (const auto* ax = item.find("axis")) {
            if (!ax->is_string() || !runtime::valid_interact_axis(*spec, ax->as_string())) return std::nullopt;
            axis = ax->as_string();
        }

        Step step{spec->id, static_cast<float>(value->as_double()), {}, duration, std::move(direction), std::move(axis)};
        for (const auto& index : needs->as_array()) {
            if (!whole(&index, 3.0) || index.as_double() >= static_cast<double>(steps.size())) return std::nullopt;
            const auto dep = static_cast<std::size_t>(index.as_double());
            if (std::ranges::contains(step.needs, dep)) return std::nullopt;
            step.needs.push_back(dep);
        }
        steps.push_back(std::move(step));
    }
    return steps;
}

// The NPC must be the addressed, live, non-player actor of this playthrough. Pick Up Item names one exact observed world
// item; Move To names one captured NPC as its target; every other action carries no target and no argument. Take Held
// Item takes the one item the player held in this turn's captured scene. Interact Recipe carries its steps.
[[nodiscard]] inline runtime::RuntimeActionRequest prepare_npc_action(const core::RuntimeSnapshot& snapshot,
    const protocol_native::Action& action, const core::CancellationToken& turn, core::SnapshotClock::time_point deadline) {
    if (action.name == "pickup_item") {
        auto pickup = prepare_pickup_action(snapshot, action, turn, deadline);
        runtime::RuntimeActionRequest request{runtime::RuntimeActionName::pickup_item, std::move(pickup.actor), {}, turn, deadline,
            action.action_id};
        request.form = pickup.item.reference_id;
        return request;
    }
    std::optional<std::vector<runtime::RuntimeActionRequest::RecipeStep>> parsed_recipe_steps;
    if (action.name == "interact_recipe") parsed_recipe_steps = interact_recipe_steps(action.arguments);
    if (snapshot.game() != core::Game::fallout4 ||
        (snapshot.variant() != core::RuntimeVariant::flat &&
         (snapshot.variant() != core::RuntimeVariant::vr || !is_vr_npc_action(action.name))) ||
        turn.is_cancelled() || snapshot.generation() != turn.generation() || snapshot.frame() == 0 ||
        deadline <= core::SnapshotClock::now() || deadline <= snapshot.captured_at() ||
        !is_npc_action(action.name) || action.capability != "action." + action.name ||
        action.action_id.empty() || action.action_id.size() > 128 || (action.name == "move_to") != action.target.has_value() ||
        (action.name == "go_to_place" || action.name == "send_to_settlement" ? !go_to_place_arguments(action.arguments)
            : action.name == "interact_recipe" ? !parsed_recipe_steps.has_value()
            : !action.arguments.is_object() || !action.arguments.as_object().empty()))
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
    // Only Surrender belongs to a fight; the others wait until the NPC is calm. A friend may be treated mid-fight, and
    // hostile-allowed Interact effects (injure, calm, push, disarm, etc.) may target a hostile NPC. The adapter checks live.
    const bool recipe_allows_hostile = parsed_recipe_steps && std::ranges::any_of(*parsed_recipe_steps, [](const auto& s) {
        const auto* spec = runtime::find_interact_effect(s.effect);
        return spec && spec->allow_hostile;
    });
    const bool fighting = (performer->in_combat() && action.name != "interact_recipe") ||
        (performer->hostile_to_player() && !recipe_allows_hostile);
    if (action.name == "surrender" ? !performer->in_combat() : fighting)
        throw std::invalid_argument{action.name == "surrender" ? "Surrender requires an NPC in combat" : "the NPC is in combat or hostile"};
    // Move To: one captured, live, calm NPC of this playthrough near the performer, never the player or the performer.
    // The adapter checks the target again live.
    const core::ActorSnapshot* destination{};
    if (action.name == "move_to") {
        (void)protocol_native::identity(protocol_native::identity_value(*action.target));
        std::uint32_t target_id{};
        const auto& text = action.target->form_id;
        if (text.size() != 10 || !text.starts_with("0x")) throw std::invalid_argument{"invalid Move To target FormID"};
        const auto read = std::from_chars(text.data() + 2, text.data() + 10, target_id, 16);
        if (read.ec != std::errc{} || read.ptr != text.data() + 10 || target_id == 0 || target_id == 0x14 ||
            target_id == snapshot.player().form_id() || target_id == form_id || action.target->playthrough_id != snapshot.player().playthrough_id())
            throw std::invalid_argument{"Move To requires another NPC of this playthrough as its target"};
        for (const auto& actor : snapshot.actors()) {
            if (actor.form_id() != target_id) continue;
            if (destination || actor.origin_plugin() != action.target->origin_plugin || actor.playthrough_id() != action.target->playthrough_id ||
                !actor.alive() || actor.disabled() || actor.hostile_to_player())
                throw std::invalid_argument{"unavailable, hostile, ambiguous or mismatched Move To target"};
            destination = &actor;
        }
        if (!destination) throw std::invalid_argument{"Move To target is absent from the captured scene"};
        if (!(targeting::distance(performer->position(), destination->position()) <= 1024.0))
            throw std::invalid_argument{"Move To target is out of the NPC's reach"};
    }
    const auto name = action.name == "come_closer" ? runtime::RuntimeActionName::come_closer
        : action.name == "move_to" ? runtime::RuntimeActionName::move_to
        : action.name == "surrender" ? runtime::RuntimeActionName::surrender
        : action.name == "return_home" ? runtime::RuntimeActionName::return_home
        : action.name == "sleep" ? runtime::RuntimeActionName::sleep
        : action.name == "go_to_place" ? runtime::RuntimeActionName::go_to_place
        : action.name == "send_to_settlement" ? runtime::RuntimeActionName::send_to_settlement
        : action.name == "interact_recipe" ? runtime::RuntimeActionName::interact_recipe
        : action.name == "take_held_item" ? runtime::RuntimeActionName::take_held_item : runtime::RuntimeActionName::make_follower;
    runtime::RuntimeActionRequest request{name, {form_id, performer->origin_plugin(), performer->playthrough_id()}, {}, turn,
        deadline, action.action_id};
    if (destination) request.form = destination->form_id();
    if (action.name == "take_held_item") request.form = held_item_reference(snapshot);
    if (const auto place = action.name == "go_to_place" || action.name == "send_to_settlement"
            ? go_to_place_arguments(action.arguments) : std::nullopt) {
        request.form = place->first;
        request.form_plugin = place->second;
    }
    if (parsed_recipe_steps) request.recipe_steps = std::move(*parsed_recipe_steps);
    return request;
}

}  // namespace synth::client
