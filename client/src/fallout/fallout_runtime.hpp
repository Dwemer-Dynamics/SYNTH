#pragma once

#include "../core/generation.hpp"
#include "../core/item_text.hpp"
#include "../core/location_catalog.hpp"
#include "../core/cancellation.hpp"
#include "../core/runtime_identity.hpp"
#include "../core/snapshot.hpp"
#include "../features/automation/AutomationState.h"
#include "../features/bgl/BglPositions.h"
#include "../features/npcs/CharacterPlacement.h"
#include "../features/npcs/NpcTravel.h"
#include "../features/vision/NpcPerception.h"
#if !defined(SYNTH_WITH_F4SEVR)
#include "../protocol/json.hpp"
#endif
#include "../radio/diagnostic.hpp"

#include <algorithm>
#include <array>
#include <cmath>
#include <cstdint>
#include <memory>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <vector>

namespace synth::runtime {

// Bootstrap captures contain only the stable identity required to connect.
// Dialogue captures add current actors, while background captures may also
// refresh one cached environmental domain.
enum class RuntimeCapturePurpose : unsigned char {
    bootstrap,
    dialogue,
    background,
    actor_events,
    player_inventory,
};

enum class RuntimeActionName : unsigned char {
    sheathe_weapon,
    equip_item,
    unequip_item,
    consume,
    give_item,
    give_caps,
    take_caps,
    take_item,
    open_inventory,
    wait_here,
    release_wait,
    attack,
    follow_player,
    stop_following,
    take_a_seat,
    // Set the pace of a held SYNTH Follow order (pace: 0 default, 1 walk, 2 jog, 3 run).
    set_pace,
    // Player-confirmed actions (action.player_confirm), run only after the player's Yes; flat only.
    spawn_caps,
    spawn_item,
    teleport_actor,
    kill_target,
    // The narrator's Bring here: the NPC editor's flat npc.travel teleport of a named NPC to the player. The action worker
    // runs it through start_npc_travel, never through execute_action.
    bring_npc,
    // NPC actions applied through one owned Papyrus call (FlatNpcAction); flat only.
    come_closer,
    surrender,
    return_home,
    sleep,
    make_follower,
    pickup_item,
    // Take Held Item (form = the world reference the player held when the turn was captured): waits for the player to
    // let go, then runs the same Papyrus pickup; flat only.
    take_held_item,
    // A remembered place (form = its BGSLocation, form_plugin its plugin): Go_To_Place and the daily routine; flat only.
    go_to_place,
    // Send To Settlement (form = an owned settlement's BGSLocation, form_plugin its plugin): the vanilla workshop Move
    // through WorkshopParent; flat only.
    send_to_settlement,
    // Walk to one named nearby NPC (form = that actor's FormID); flat only.
    move_to,
    // A SYNTH order: follow one named nearby actor (form = that actor's FormID), never the player.
    follow_actor,
    // Interact Recipe (recipe_steps): runs 1 to 5 validated Fallout 4 Interact effects on the NPC and reports each step; flat only.
    interact_recipe,
    // Release any held SYNTH order for the NPC (flat + VR; allowed in group orders and wordless replies).
    end_order,
    // Walk through one nearby load door named in context ways_out (flat only).
    go_through,
    // Travel to a destination from anywhere including interiors/walled settlements (flat only).
    travel_to,
    // A SYNTH order: get into a nearby free power armor frame (the adapter picks it), or get out of power armor.
    enter_power_armor,
    exit_power_armor,
};

enum class InteractEffectId : std::uint8_t {
    // Restorative / Survival
    heal,
    restore_limbs,
    restore_ap,
    cure_rads,
    add_rads,
    neutralize_poison,
    extinguish,
    // Damage / Elemental / Combat
    injure,
    poison,
    burning,
    shock,
    frost,
    drain_ap,
    absorb_health,
    absorb_ap,
    stagger,
    knockdown,
    paralysis,
    release_paralysis,
    kill,
    // Buffs / Debuffs
    slow,
    haste,
    fortify_armor,
    weaken_armor,
    fortify_weapon,
    weaken_weapon,
    // AI / Behavioral / Social
    calm,
    fear,
    frenzy,
    // Equipment / Physical
    disarm,
    unequip,
    push,
    rotate,
    move,
    observe,
};

enum class InteractEffectCategory : std::uint8_t {
    restorative,
    combat,
    buff_debuff,
    social_ai,
    equipment,
    physical,
};

struct InteractEffectSpec final {
    InteractEffectId id;
    std::string_view name;
    float min_value;
    float max_value;
    bool whole;
    InteractEffectCategory category;
    bool allow_hostile;
    bool timed;
    bool directional;
    bool axial;
};

inline constexpr std::uint32_t kInteractMaxDuration = 60U;

inline constexpr std::array<std::string_view, 9> kInteractDirections{
    "", "toward", "away", "up", "left", "right", "forward", "back", "down",
};

inline constexpr std::array<std::string_view, 4> kInteractAxes{
    "", "x", "y", "z",
};

// Fallout 4 Interact effect catalog mirrored 1:1 with server/managers/InteractManager/InteractEffects.php.
inline constexpr std::array<InteractEffectSpec, 35> kInteractEffects{{
    // Restorative / Survival
    {InteractEffectId::heal, "heal", 1.0F, 100.0F, false, InteractEffectCategory::restorative, false, false, false, false},
    {InteractEffectId::restore_limbs, "restore_limbs", 1.0F, 100.0F, false, InteractEffectCategory::restorative, false, false, false, false},
    {InteractEffectId::restore_ap, "restore_ap", 1.0F, 100.0F, false, InteractEffectCategory::restorative, false, false, false, false},
    {InteractEffectId::cure_rads, "cure_rads", 1.0F, 100.0F, false, InteractEffectCategory::restorative, false, false, false, false},
    {InteractEffectId::add_rads, "add_rads", 1.0F, 100.0F, false, InteractEffectCategory::restorative, true, false, false, false},
    {InteractEffectId::neutralize_poison, "neutralize_poison", 0.0F, 0.0F, true, InteractEffectCategory::restorative, false, false, false, false},
    {InteractEffectId::extinguish, "extinguish", 0.0F, 0.0F, true, InteractEffectCategory::restorative, false, false, false, false},
    // Damage / Elemental / Combat
    {InteractEffectId::injure, "injure", 1.0F, 100.0F, false, InteractEffectCategory::combat, true, false, false, false},
    {InteractEffectId::poison, "poison", 1.0F, 10.0F, false, InteractEffectCategory::combat, true, true, false, false},
    {InteractEffectId::burning, "burning", 1.0F, 10.0F, false, InteractEffectCategory::combat, true, true, false, false},
    {InteractEffectId::shock, "shock", 1.0F, 10.0F, false, InteractEffectCategory::combat, true, true, false, false},
    {InteractEffectId::frost, "frost", 1.0F, 10.0F, false, InteractEffectCategory::combat, true, true, false, false},
    {InteractEffectId::drain_ap, "drain_ap", 1.0F, 10.0F, false, InteractEffectCategory::combat, true, true, false, false},
    {InteractEffectId::absorb_health, "absorb_health", 1.0F, 10.0F, false, InteractEffectCategory::combat, true, true, false, false},
    {InteractEffectId::absorb_ap, "absorb_ap", 1.0F, 10.0F, false, InteractEffectCategory::combat, true, true, false, false},
    {InteractEffectId::stagger, "stagger", 0.0F, 1.0F, false, InteractEffectCategory::combat, true, false, false, false},
    {InteractEffectId::knockdown, "knockdown", 1.0F, 1.0F, true, InteractEffectCategory::combat, true, false, false, false},
    {InteractEffectId::paralysis, "paralysis", 1.0F, 1.0F, true, InteractEffectCategory::combat, true, true, false, false},
    {InteractEffectId::release_paralysis, "release_paralysis", 0.0F, 0.0F, true, InteractEffectCategory::combat, false, false, false, false},
    {InteractEffectId::kill, "kill", 0.0F, 0.0F, true, InteractEffectCategory::combat, true, false, false, false},
    // Buffs / Debuffs
    {InteractEffectId::slow, "slow", 1.0F, 50.0F, false, InteractEffectCategory::buff_debuff, true, true, false, false},
    {InteractEffectId::haste, "haste", 1.0F, 50.0F, false, InteractEffectCategory::buff_debuff, false, true, false, false},
    {InteractEffectId::fortify_armor, "fortify_armor", 1.0F, 100.0F, false, InteractEffectCategory::buff_debuff, false, true, false, false},
    {InteractEffectId::weaken_armor, "weaken_armor", 1.0F, 100.0F, false, InteractEffectCategory::buff_debuff, true, true, false, false},
    {InteractEffectId::fortify_weapon, "fortify_weapon", 1.0F, 50.0F, false, InteractEffectCategory::buff_debuff, false, true, false, false},
    {InteractEffectId::weaken_weapon, "weaken_weapon", 1.0F, 50.0F, false, InteractEffectCategory::buff_debuff, true, true, false, false},
    // AI / Behavioral / Social
    {InteractEffectId::calm, "calm", 1.0F, 100.0F, false, InteractEffectCategory::social_ai, true, true, false, false},
    {InteractEffectId::fear, "fear", 1.0F, 100.0F, false, InteractEffectCategory::social_ai, true, true, false, false},
    {InteractEffectId::frenzy, "frenzy", 1.0F, 100.0F, false, InteractEffectCategory::social_ai, true, true, false, false},
    // Equipment / Physical
    {InteractEffectId::disarm, "disarm", 0.0F, 1.0F, true, InteractEffectCategory::equipment, true, false, false, false},
    {InteractEffectId::unequip, "unequip", 1.0F, 100.0F, true, InteractEffectCategory::equipment, true, false, false, false},
    {InteractEffectId::push, "push", 1.0F, 10.0F, false, InteractEffectCategory::physical, true, false, true, false},
    {InteractEffectId::rotate, "rotate", -180.0F, 180.0F, false, InteractEffectCategory::physical, true, false, false, true},
    {InteractEffectId::move, "move", 1.0F, 256.0F, false, InteractEffectCategory::physical, true, false, true, false},
    {InteractEffectId::observe, "observe", 0.0F, 0.0F, true, InteractEffectCategory::physical, true, false, false, false},
}};

[[nodiscard]] constexpr const InteractEffectSpec* find_interact_effect(std::string_view name) noexcept {
    for (const auto& spec : kInteractEffects) {
        if (spec.name == name) return &spec;
    }
    return nullptr;
}

[[nodiscard]] constexpr const InteractEffectSpec* find_interact_effect(InteractEffectId id) noexcept {
    for (const auto& spec : kInteractEffects) {
        if (spec.id == id) return &spec;
    }
    return nullptr;
}

[[nodiscard]] inline bool valid_interact_value(const InteractEffectSpec& spec, double value) noexcept {
    if (!std::isfinite(value)) return false;
    if (value < static_cast<double>(spec.min_value) || value > static_cast<double>(spec.max_value)) return false;
    if (spec.whole && std::floor(value) != value) return false;
    return true;
}

[[nodiscard]] constexpr bool valid_interact_duration(const InteractEffectSpec& spec, std::uint32_t duration) noexcept {
    if (duration == 0U) return true;
    return spec.timed && duration <= kInteractMaxDuration;
}

[[nodiscard]] constexpr bool valid_interact_direction(const InteractEffectSpec& spec, std::string_view direction) noexcept {
    if (direction.empty()) return true;
    if (!spec.directional) return false;
    for (const auto allowed : kInteractDirections) {
        if (!allowed.empty() && allowed == direction) return true;
    }
    return false;
}

[[nodiscard]] constexpr bool valid_interact_axis(const InteractEffectSpec& spec, std::string_view axis) noexcept {
    if (axis.empty()) return true;
    if (!spec.axial) return false;
    for (const auto allowed : kInteractAxes) {
        if (!allowed.empty() && allowed == axis) return true;
    }
    return false;
}

enum class RuntimeActionStatus : unsigned char {
    succeeded,
    rejected,
    unavailable,
    failed,
    unsupported_runtime,
    timed_out,
};

struct RuntimeActorIdentity final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string playthrough_id;
};

enum class RuntimeSocialVisitStatus : unsigned char { pending, arrived, released, unavailable, failed };
struct RuntimeSocialVisitRequest final {
    std::string task_id, execution_id;
    RuntimeActorIdentity actor, listener;
    core::CancellationToken cancellation;
    core::SnapshotClock::time_point deadline{};
    bool release{};
    [[nodiscard]] bool valid_ids() const noexcept {
        const auto id=[](std::string_view value) {
            const auto alphanumeric=[](unsigned char ch) {
                return (ch>='a' && ch<='z') || (ch>='A' && ch<='Z') || (ch>='0' && ch<='9');
            };
            return !value.empty() && value.size()<=128 && alphanumeric(value.front()) && std::ranges::all_of(value,[&](unsigned char ch) {
                return alphanumeric(ch) || ch=='-' || ch=='_' || ch==':' || ch=='.';
            });
        };
        const auto actor_id=[](const RuntimeActorIdentity& value) {
            return value.form_id!=0 && value.form_id!=0x14 && !value.origin_plugin.empty() && value.origin_plugin.size()<=255 &&
                value.origin_plugin.find_first_of("/\\") == std::string::npos && !value.playthrough_id.empty() && value.playthrough_id.size()<=128;
        };
        return id(task_id) && id(execution_id) && actor_id(actor) && actor_id(listener) &&
            actor.form_id!=listener.form_id && actor.playthrough_id==listener.playthrough_id;
    }
    [[nodiscard]] bool same_execution(const RuntimeSocialVisitRequest& other) const noexcept {
        const auto same_actor=[](const RuntimeActorIdentity& a,const RuntimeActorIdentity& b) {
            const auto fold=[](unsigned char ch) {return ch>='A' && ch<='Z'?ch+('a'-'A'):ch;};
            return a.form_id==b.form_id && a.playthrough_id==b.playthrough_id &&
                std::ranges::equal(a.origin_plugin,b.origin_plugin,[&](auto x,auto y){return fold(x)==fold(y);});
        };
        return valid_ids() && other.valid_ids() && task_id==other.task_id && execution_id==other.execution_id &&
            same_actor(actor,other.actor) && same_actor(listener,other.listener) && cancellation.generation()==other.cancellation.generation();
    }

};
struct RuntimeSocialVisitResult final {
    RuntimeSocialVisitStatus status{RuntimeSocialVisitStatus::unavailable};
    std::string task_id, execution_id, detail_code;
    double distance{};
};

// Immutable preparation for the future multi-frame pickup adapter; not a capability or dispatch authorization.
struct RuntimePickupRequest final {
    RuntimeActorIdentity actor;
    core::NearbyItemSnapshot item;
    core::CancellationToken cancellation;
    core::SnapshotClock::time_point deadline{}, captured_at{};
    std::uint64_t context_sequence{};
    std::string action_id;
};

struct RuntimeActionRequest final {
    RuntimeActionName name{};
    // For paired transfers this is the inventory donor, not necessarily the dialogue performer.
    RuntimeActorIdentity actor;
    std::optional<core::InventoryItemSnapshot> item;
    core::CancellationToken cancellation;
    core::SnapshotClock::time_point deadline{};
    std::string action_id;
    std::optional<RuntimeActorIdentity> recipient;
    std::uint32_t amount{1};
    // Wait execution is turn-owned; an accepted hold survives later input until Stop/load or its existing timeout.
    std::optional<core::CancellationToken> wait_session;
    // Player-confirmed actions only: the base item to create (spawn_item) or the destination form (teleport_actor).
    // Go_To_Place and a routine's sleep: the place's BGSLocation, with the plugin that must define it.
    std::uint32_t form{};
    std::string form_plugin;
    // set_pace only: 0 default, 1 walk, 2 jog, 3 run.
    std::uint8_t pace{};
    // Local schedule sample. Never issue movement for this request.
    bool observe_place{};
    // Internal work hold only. A schedule may never renew another owner's Wait.
    bool schedule_hold{};
    // Nonzero only for a player-confirmed wheel exchange. Stop or save retires a queued script ticket.
    std::uint64_t exchange_epoch{};
    bool worn_batch{};
    // Local only. An unloaded schedule may request a package for this exact sampled marker.
    std::uint32_t schedule_marker{};
    bool schedule_activity{};
    struct SelectedStack {
        std::uint32_t base;
        std::uint16_t unique;
        std::uint64_t lifetime;
        bool recipient_teammate;
    };
    std::optional<SelectedStack> selected_stack{};
    // interact_recipe only: 1 to 5 validated Fallout 4 steps in order. A step runs only when every earlier step it needs applied.
    struct RecipeStep {
        using Effect = InteractEffectId;
        InteractEffectId effect{InteractEffectId::observe};
        float value{};
        std::vector<std::size_t> needs{};
        std::uint32_t duration{};
        std::string direction{};
        std::string axis{};
    };
    std::vector<RecipeStep> recipe_steps{};
    // go_through / travel_to: chosen door name or destination label, and travel_to anywhere flag.
    std::string target_name{};
    bool anywhere{};
};

// Copied after action execution, never an engine pointer or a replacement for the original scene snapshot.
struct RuntimeInventoryObservation final {
    core::RuntimeGeneration generation;
    RuntimeActorIdentity actor;
    std::vector<core::InventoryItemSnapshot> items;
    std::string observation{"unavailable"};
    std::string action_id;

    [[nodiscard]] bool valid() const noexcept {
        return generation.valid() && !action_id.empty() && action_id.size() <= 128 &&
            actor.form_id != 0 && !actor.origin_plugin.empty() &&
            actor.origin_plugin.size() <= 255 && actor.origin_plugin.find_first_of("/\\") == std::string::npos &&
            (actor.origin_plugin.ends_with(".esm") || actor.origin_plugin.ends_with(".esp") || actor.origin_plugin.ends_with(".esl")) &&
            !actor.playthrough_id.empty() && actor.playthrough_id.size() <= 128 && items.size() <= 512 &&
            std::ranges::all_of(items, &core::InventoryItemSnapshot::valid) &&
            (observation == "complete" || observation == "partial" || observation == "unavailable") &&
            (observation != "unavailable" || items.empty());
    }

    [[nodiscard]] bool valid_for(const RuntimeActionRequest& request) const noexcept {
        return valid_for(request, request.actor);
    }

    [[nodiscard]] bool valid_for(const RuntimeActionRequest& request, const RuntimeActorIdentity& owner) const noexcept {
        return valid() && action_id == request.action_id && !request.cancellation.is_cancelled() &&
            generation == request.cancellation.generation() && actor.form_id == owner.form_id &&
            actor.origin_plugin == owner.origin_plugin && actor.playthrough_id == owner.playthrough_id;
    }
};

// Two inventory observations travel together; neither may be attributed to a different actor or turn.
struct RuntimeTransferObservation final {
    RuntimeInventoryObservation donor;
    RuntimeInventoryObservation recipient;

    [[nodiscard]] bool valid_for(const RuntimeActionRequest& request) const noexcept {
        const bool gift_menu = request.name == RuntimeActionName::open_inventory;
        const bool player_donates = gift_menu || request.name == RuntimeActionName::take_caps ||
            request.name == RuntimeActionName::take_item;
        if ((!player_donates && request.name != RuntimeActionName::give_item &&
             request.name != RuntimeActionName::give_caps) || !request.recipient) return false;
        // The NPC operates the gift menu. Its inventory receives items from the player.
        const auto& donor_owner = gift_menu ? *request.recipient : request.actor;
        const auto& recipient_owner = gift_menu ? request.actor : *request.recipient;
        return (donor_owner.form_id == 0x14) == player_donates &&
            donor_owner.form_id != recipient_owner.form_id &&
            donor_owner.playthrough_id == recipient_owner.playthrough_id &&
            donor.valid_for(request, donor_owner) && recipient.valid_for(request, recipient_owner);
    }
};

// Current physical wait evidence. Queue admission or an unowned restraint is never a successful hold.
struct RuntimeWaitObservation final {
    core::RuntimeGeneration generation;
    RuntimeActorIdentity actor;
    std::string action_id;
    RuntimeActionName name{};
    bool owned_hold{}, restrained{};
    std::uint32_t owned_package{};
    bool stationary{};
    [[nodiscard]] bool valid_for(const RuntimeActionRequest& request) const noexcept {
        const auto same_plugin=[](std::string_view a,std::string_view b) {
            return std::ranges::equal(a,b,[](unsigned char x,unsigned char y) {
                const auto fold=[](unsigned char c){return c>='A'&&c<='Z'?c+('a'-'A'):c;};
                return fold(x)==fold(y);
            });
        };
        return (name==RuntimeActionName::wait_here || name==RuntimeActionName::release_wait) && name==request.name &&
            generation.valid() && generation==request.cancellation.generation() && !request.cancellation.is_cancelled() && !action_id.empty() && action_id.size()<=128 &&
            action_id==request.action_id && actor.form_id!=0 && actor.form_id!=0x14 && actor.form_id==request.actor.form_id &&
            !actor.origin_plugin.empty() && same_plugin(actor.origin_plugin,request.actor.origin_plugin) &&
            !actor.playthrough_id.empty() && actor.playthrough_id==request.actor.playthrough_id;
    }
    [[nodiscard]] bool confirms_success(const RuntimeActionRequest& request) const noexcept {
        return valid_for(request) && (name==RuntimeActionName::wait_here ? owned_hold && owned_package!=0 && stationary : !owned_hold && owned_package==0);
    }
};

// Current physical companion-order evidence. Queue admission is never a successful order.
struct RuntimeOrderObservation final {
    core::RuntimeGeneration generation;
    RuntimeActorIdentity actor;
    std::string action_id;
    RuntimeActionName name{};
    // Game-owned AI state read after the order was applied; the server never supplies any of it.
    bool follows_player{}, seated{}, released{};
    std::uint32_t owned_package{}, seat_form{};
    // set_pace only: the pace the slot's running follow package now has (0 default, 1 walk, 2 jog, 3 run).
    std::uint8_t pace{};
    // follow_actor only: the slot's follow-actor package runs, and the actor it follows.
    bool follows_actor{};
    std::uint32_t target_form{};
    // go_through / travel_to: confirmed door crossing or travel start.
    bool went_through{};
    bool traveled{};
    std::string destination{};
    // enter_power_armor / exit_power_armor: the NPC's power armor state read after the order, and the frame it entered.
    bool in_power_armor{};
    std::uint32_t frame_form{};
    [[nodiscard]] static bool order_name(RuntimeActionName value) noexcept {
        return value==RuntimeActionName::follow_player || value==RuntimeActionName::stop_following ||
            value==RuntimeActionName::take_a_seat || value==RuntimeActionName::set_pace ||
            value==RuntimeActionName::follow_actor || value==RuntimeActionName::end_order ||
            value==RuntimeActionName::go_through || value==RuntimeActionName::travel_to ||
            value==RuntimeActionName::enter_power_armor || value==RuntimeActionName::exit_power_armor;
    }
    [[nodiscard]] bool valid_for(const RuntimeActionRequest& request) const noexcept;
    [[nodiscard]] bool confirms_success(const RuntimeActionRequest& request) const noexcept;
};

struct RuntimeActionResult final {
    RuntimeActionStatus status{RuntimeActionStatus::failed};
    std::string detail;
    std::optional<RuntimeInventoryObservation> inventory;
    std::optional<RuntimeTransferObservation> transfer;
    // Async script admission is not completion; the worker polls again off the game thread.
    bool pending{};
    std::optional<RuntimeWaitObservation> wait{};
    std::optional<RuntimeOrderObservation> order{};
    // Go To Place only: the game saw the NPC at the place's marker (a routine meeting's arrival evidence).
    bool at_place{};
    // Exact world marker resolved for a read-only schedule sample.
    std::uint32_t observed_marker{};
    bool schedule_loaded{}, schedule_held{}, schedule_draining{};
    // Comparable, unloaded references only. Never publish the simulated position as an actor sample.
    struct ScheduleLeg {
        core::Vec3 from, to;
        double radius{};
        bool operator==(const ScheduleLeg&) const = default;
    };
    std::optional<ScheduleLeg> schedule_leg{};
    [[nodiscard]] bool verified_wait_for(const RuntimeActionRequest& request) const noexcept {
        return !pending && status==RuntimeActionStatus::succeeded && wait && wait->confirms_success(request);
    }
    [[nodiscard]] bool verified_order_for(const RuntimeActionRequest& request) const noexcept {
        return !pending && status==RuntimeActionStatus::succeeded && order && order->confirms_success(request);
    }
};

inline bool RuntimeOrderObservation::valid_for(const RuntimeActionRequest& request) const noexcept {
    const auto same_plugin=[](std::string_view a,std::string_view b) {
        return std::ranges::equal(a,b,[](unsigned char x,unsigned char y) {
            const auto fold=[](unsigned char c){return c>='A'&&c<='Z'?c+('a'-'A'):c;};
            return fold(x)==fold(y);
        });
    };
    return order_name(name) && name==request.name && generation.valid() && generation==request.cancellation.generation() &&
        !request.cancellation.is_cancelled() && !action_id.empty() && action_id.size()<=128 && action_id==request.action_id &&
        actor.form_id!=0 && actor.form_id!=0x14 && actor.form_id==request.actor.form_id &&
        !actor.origin_plugin.empty() && same_plugin(actor.origin_plugin,request.actor.origin_plugin) &&
        !actor.playthrough_id.empty() && actor.playthrough_id==request.actor.playthrough_id;
}

// Follow, Follow Actor, Set Pace and Sit succeed only on an owned game package; Stop only once no owned package remains.
inline bool RuntimeOrderObservation::confirms_success(const RuntimeActionRequest& request) const noexcept {
    if(!valid_for(request)) return false;
    switch(name) {
    case RuntimeActionName::follow_player: return follows_player && !follows_actor && !seated && !released && owned_package!=0;
    case RuntimeActionName::follow_actor: return follows_actor && !follows_player && !seated && !released && owned_package!=0 && seat_form==0 &&
        target_form!=0 && target_form!=0x14 && target_form==request.form && target_form!=request.actor.form_id;
    case RuntimeActionName::set_pace: return follows_player && !follows_actor && !seated && !released && owned_package!=0 && seat_form==0 && pace==request.pace;
    case RuntimeActionName::take_a_seat: return seated && !follows_player && !follows_actor && !released && owned_package!=0 && seat_form!=0;
    case RuntimeActionName::stop_following:
    case RuntimeActionName::end_order:
        return released && !follows_player && !follows_actor && !seated && owned_package==0 && seat_form==0;
    case RuntimeActionName::go_through:
        return went_through && !follows_player && !follows_actor && !seated;
    case RuntimeActionName::travel_to:
        return traveled && !follows_player && !follows_actor && !seated;
    case RuntimeActionName::enter_power_armor:
        return in_power_armor && frame_form!=0 && !follows_player && !follows_actor && !seated &&
            owned_package==0;
    case RuntimeActionName::exit_power_armor:
        return !in_power_armor && frame_form==0 && !follows_player && !follows_actor && !seated && owned_package==0;
    default: return false;
    }
}

// Immutable, response-owned identities; no engine pointers or mutable target lookup.
struct RuntimeFacingRequest final {
    std::uint64_t generation{}, context_sequence{};
    std::string request_id, turn_id, utterance_id;
    RuntimeActorIdentity speaker, listener;
    core::CancellationToken cancellation;
};

// A temporary conversation participant, owned by the exact dialogue cancellation token.
struct RuntimeConversationHold final {
    RuntimeActorIdentity actor;
    core::CancellationToken cancellation;
    // Only explicit player input may temporarily bring a calm NPC toward the player.
    bool approach_player{};
};

// Copied speech performance for the currently audible utterance; never an engine address.
struct RuntimeSpeechFrame final {
    std::uint64_t generation{};
    std::uint32_t actor_id{};
    std::string utterance_id;
    core::CancellationToken cancellation;
    std::array<float, 7> mouth{};
};

// Copied actor ownership for a complete local audio clip, including its paused frames.
struct RuntimeSpeechOwner final {
    std::uint64_t generation{};
    std::string request_id, turn_id, utterance_id;
    RuntimeActorIdentity speaker;
    core::CancellationToken cancellation;
    // The NPC the line addresses, when it is an NPC; never part of ownership identity.
    std::optional<RuntimeActorIdentity> listener{};
    // SYNTH voices a silent game line (Voice Silent Game Lines): the NPC's own next line is never stopped for it.
    bool game_line{};
    // Item NPC (npc.object.v1): 3D spatial voice originates from object_location_form_id (or player when carried),
    // never reserving an actor voice/mouth slot.
    bool object_speaker{};
    std::uint32_t object_location_form_id{};
    bool object_carried{};
};

// Fresh immutable coordinates for one owning clip, copied only on the game thread.
struct RuntimeSpeechSpatial final {
    core::Vec3 speaker_position;
    core::WorldPose listener_pose;
    bool interior{};
    float muffle{};
};

// Exact retained conversation actor. Unavailable (missing prerequisites, unresolved actor, identity mismatch,
// generation/epoch/frame race) never implies departure; departed is only a current-frame observation that the
// exact actor is dead, disabled, deleted or outside the player's conversation area.
enum class RuntimeConversationActorStatus : unsigned char { unavailable, present, departed };
struct RuntimeConversationActorRequest final {
    core::RuntimeGeneration generation;
    std::uint32_t form_id{}, base_form_id{};
    std::string origin_plugin, base_origin_plugin, playthrough_id;
};
struct RuntimeConversationActorObservation final {
    RuntimeConversationActorStatus status{RuntimeConversationActorStatus::unavailable};
    core::RuntimeGeneration generation;
    std::uint64_t frame{};
    core::SnapshotClock::time_point captured_at{};
};

class IFalloutRuntime {
public:
    virtual ~IFalloutRuntime() = default;

    // Optional read-only stock rental observation. VR keeps the Talk referral.
    virtual void observe_room(std::uint32_t, const core::CancellationToken&) {}

    [[nodiscard]] virtual core::Game game() const noexcept = 0;
    [[nodiscard]] virtual core::RuntimeVariant variant() const noexcept = 0;
    [[nodiscard]] virtual core::RuntimeGeneration generation() const noexcept = 0;
    [[nodiscard]] virtual bool is_game_thread() const noexcept = 0;
    virtual void assert_game_thread() const = 0;

    [[nodiscard]] virtual std::span<const core::RuntimeCapability> capabilities() const noexcept = 0;
    [[nodiscard]] virtual std::shared_ptr<const core::RuntimeSnapshot> capture_snapshot(
        core::SnapshotClock::time_point now,
        RuntimeCapturePurpose purpose = RuntimeCapturePurpose::dialogue) = 0;
    [[nodiscard]] virtual RuntimeActionResult execute_action(
        const RuntimeActionRequest& request) = 0;
    [[nodiscard]] virtual RuntimeSocialVisitResult social_visit(const RuntimeSocialVisitRequest& request) {
        assert_game_thread();
        return {RuntimeSocialVisitStatus::unavailable,request.task_id,request.execution_id,"unsupported_runtime",0};
    }
    [[nodiscard]] virtual RuntimeActionResult face_speech_listener(
        const RuntimeFacingRequest& request) = 0;
    [[nodiscard]] virtual std::shared_ptr<const core::RuntimeSnapshot> capture_actor_snapshot(
        core::SnapshotClock::time_point now, std::uint32_t actor_form_id) = 0;
    // Status-bearing companion to capture_actor_snapshot; adapters without the seam report unavailable.
    [[nodiscard]] virtual RuntimeConversationActorObservation observe_conversation_actor(
        core::SnapshotClock::time_point, const RuntimeConversationActorRequest&) {
        assert_game_thread();
        return {RuntimeConversationActorStatus::unavailable, generation()};
    }
    [[nodiscard]] virtual std::shared_ptr<const core::RuntimeSnapshot> enrich_actor_snapshot(
        const std::shared_ptr<const core::RuntimeSnapshot>& snapshot, std::uint32_t actor_form_id) = 0;
    virtual void present_notification(std::string_view message) = 0;
    // discard=true invalidates ownership without accessing possibly unloaded game objects.
    virtual void animate_speech(const std::optional<RuntimeSpeechFrame>&, bool = false) {}
    // Non-null admits/maintains exclusive actor speech. Empty restores; discard forgets stale state.
    [[nodiscard]] virtual bool set_speech_owner(const std::optional<RuntimeSpeechOwner>& owner, bool = false) {
        assert_game_thread();
        return !owner;
    }
    // A separate native reservation for a short, concurrent Rechat voice. Unsupported adapters decline.
    [[nodiscard]] virtual bool set_rechat_owner(const std::optional<RuntimeSpeechOwner>& owner, bool = false) {
        assert_game_thread();
        return !owner;
    }
    // Adapters without verified sound categories keep the local voice mix.
    virtual float speech_gain() { assert_game_thread(); return 1.0F; }
    virtual void duck_music(bool) { assert_game_thread(); }
    // Music recovery must never interrupt session retirement or callback error handling.
    void restore_music_safely() noexcept {
        if (!is_game_thread()) return;
        try {
            duck_music(false);
        } catch (...) {
            // Leave restoration to the next game-thread update.
        }
    }
    [[nodiscard]] virtual std::optional<RuntimeSpeechSpatial> capture_speech_spatial(const RuntimeSpeechOwner&) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread (flat only): apply or restore an Item NPC's display name on a loaded world reference.
    // Returns true when the reference already carries wanted_name or was updated to it.
    [[nodiscard]] virtual bool apply_object_display_name(std::uint32_t, std::string_view, std::string* = nullptr) {
        assert_game_thread();
        return false;
    }
    virtual void update_conversation_holds(std::span<const RuntimeConversationHold>, bool = false) {
        assert_game_thread();
    }
    [[nodiscard]] virtual bool conversation_actions_ready() { assert_game_thread(); return true; }
    // A87-1 end_conversation: lets the NPC's own AI choose its package again (flat only). Returns the receipt outcome
    // word: conversation_ended, or ended_scene, ended_combat or ended_quest_package when that AI was left untouched.
    // VR and every other adapter touch nothing.
    [[nodiscard]] virtual std::string resume_after_conversation(const RuntimeActorIdentity&) {
        assert_game_thread();
        return "conversation_ended";
    }
    // True only for an adapter that applies Follow/Sit orders through original game packages and observes them.
    [[nodiscard]] virtual bool orders_ready() const noexcept { return false; }
    // Optional original native-radio diagnostic seam; VR and other adapters fail closed.
    [[nodiscard]] virtual radio::ProbeObservation capture_radio_probe() {
        assert_game_thread();
        return {generation()};
    }
    [[nodiscard]] virtual radio::ProbeResult execute_radio_probe(const radio::ProbeRequest&) {
        assert_game_thread();
        return {};
    }
    // Location catalog export (docs/design/LOCATION-CATALOG.md). Only an adapter that can read the BGSLocation set says
    // true here; VR and every other adapter fail closed, list nothing and read nothing, and never advertise the export.
    [[nodiscard]] virtual bool location_catalog_available() const noexcept { return false; }
    // Game thread: the named, plugin-local locations the game has loaded, in load order. Runtime-created forms are left out.
    [[nodiscard]] virtual std::vector<core::PluginForm> list_catalog_locations() {
        assert_game_thread();
        return {};
    }
    // Game thread: one location as the catalog sends it, or empty when it is gone, unnamed or unreadable.
    [[nodiscard]] virtual std::optional<core::CatalogLocation> read_catalog_location(const core::PluginForm&) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread: the game's own text and stats of one base item (automatic item descriptions), or empty when the form is
    // gone, not an item, or the adapter has no reader.
    [[nodiscard]] virtual std::optional<core::ItemTextSnapshot> read_item_text(std::uint32_t) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread: what one loaded NPC has in front of its eyes (game RPC actor.perception). Only the flat adapter has a
    // reader; every other adapter returns nothing and the method is never advertised there.
    [[nodiscard]] virtual std::optional<NpcPerception::Scan> scan_perception(std::uint32_t) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread: where the asked-for Background Life NPCs are (game RPC actors.positions). Only the flat adapter has a
    // reader; every other adapter returns nothing and the method is never advertised there.
    [[nodiscard]] virtual std::optional<BglPositions::Read> read_actor_positions(std::span<const BglPositions::Target>) {
        assert_game_thread();
        return std::nullopt;
    }
    // Separate provenance requirement. Never substitute the legacy map read.
    [[nodiscard]] virtual std::optional<BglPositions::Read> read_position_snapshot(std::span<const BglPositions::Target>) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread: Create Character (game RPC character.spawn). The first step checks the request and starts the placement
    // script, the second names the placed actor and gives its items. Only the flat adapter places anyone; every other adapter
    // refuses and the method is never advertised there.
    [[nodiscard]] virtual CharacterPlacement::Start start_character_spawn(const CharacterPlacement::Request&) {
        assert_game_thread();
        return {0, {}, "failed"};
    }
    [[nodiscard]] virtual std::optional<CharacterPlacement::Receipt> finish_character_spawn(const CharacterPlacement::Request&,
                                                                                           std::uint32_t, bool) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread: starts one NPC editor move (game RPC npc.travel). Only the flat adapter moves anyone; every other adapter
    // returns nothing and the method is never advertised there.
    [[nodiscard]] virtual std::optional<NpcTravel::Start> start_npc_travel(const NpcTravel::Request&) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread: hands one fixed line to the NPC's exact-speech path (game RPC npc.say); true when the game took it. Flat
    // only, like start_npc_travel.
    [[nodiscard]] virtual bool npc_say(const NpcTravel::Request&, std::string_view) {
        assert_game_thread();
        return false;
    }
    // Game thread (music.performance.v1): live Fallout 4 Option B performer role ("musician" | "other", or nullopt if unsafe).
    [[nodiscard]] virtual std::optional<std::string> probe_performer_role(std::uint32_t) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread (music.performance.v1): live continuity check during spatial song playback ticks.
    [[nodiscard]] virtual bool can_continue_performance(std::uint32_t) {
        assert_game_thread();
        return true;
    }
    // Game thread: whether an NPC can play each IDLE of a plugin (local FormIDs) as an imported gesture (game RPC
    // gesture.check), one state per id. Flat only, like start_npc_travel.
    [[nodiscard]] virtual std::optional<std::vector<std::string_view>> check_gestures(std::string_view, std::span<const std::uint32_t>) {
        assert_game_thread();
        return std::nullopt;
    }
    // Game thread: the clock, the player's fight and place and up to AutomationState::MAX_ACTORS NPCs (game RPC
    // automation.state). Flat only, like start_npc_travel.
    [[nodiscard]] virtual std::optional<AutomationState::Read> read_automation_state(std::span<const AutomationState::Target>) {
        assert_game_thread();
        return std::nullopt;
    }
#if !defined(SYNTH_WITH_F4SEVR)
    // Game thread (flat only): Background Life combat encounter observe/apply/loot (bgl.encounter.*).
    struct BglEncounterOutcome final {
        bool ok{};
        json::Value result{json::Value::Object{}};
        std::string error{"method_unavailable"};
    };
    [[nodiscard]] virtual std::optional<BglEncounterOutcome> run_bgl_encounter(std::string_view, const json::Value&) {
        assert_game_thread();
        return std::nullopt;
    }
#endif
};

}  // namespace synth::runtime
