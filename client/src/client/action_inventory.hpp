#pragma once

#include "protocol/v1_codec.hpp"
#include "fallout/fallout_runtime.hpp"
#include "actions/equipment.hpp"
#include <algorithm>
#include <charconv>
#include <cstdio>
#include <memory>
#include <span>
#include <string_view>
#include <utility>

namespace synth::client {

// Fallout 4 drink detection (engine-free): checks Fallout 4 keywords (ObjectTypeDrink, ObjectTypeAlcohol, or
// keyword EditorIDs containing "drink" or "alcohol") or drink consumption sound descriptors.
[[nodiscard]] inline bool is_fallout_drink(std::span<const std::string_view> keyword_editor_ids,
                                           std::string_view consumption_sound_editor_id = {}) noexcept {
    const auto contains_ci = [](std::string_view haystack, std::string_view needle) noexcept {
        if (needle.empty() || haystack.size() < needle.size()) return false;
        const auto lower = [](char c) noexcept {
            return c >= 'A' && c <= 'Z' ? static_cast<char>(c + ('a' - 'A')) : c;
        };
        for (std::size_t i = 0; i + needle.size() <= haystack.size(); ++i) {
            bool match = true;
            for (std::size_t j = 0; j < needle.size(); ++j) {
                if (lower(haystack[i + j]) != lower(needle[j])) { match = false; break; }
            }
            if (match) return true;
        }
        return false;
    };
    if (contains_ci(consumption_sound_editor_id, "drink") ||
        contains_ci(consumption_sound_editor_id, "potionuse") ||
        contains_ci(consumption_sound_editor_id, "nukacola")) {
        return true;
    }
    for (const auto kw : keyword_editor_ids) {
        if (contains_ci(kw, "drink") || contains_ci(kw, "alcohol")) return true;
    }
    return false;
}

[[nodiscard]] inline std::string_view classify_consumable_kind(bool is_food, bool is_drink, bool is_medicine) noexcept {
    if (is_drink) return "drink";
    if (is_food) return "food";
    if (is_medicine) return "potion";
    return "food";
}

// Selects one consumable across split stacks (plain + extra-data copies of the same base ALCH item).
[[nodiscard]] inline std::optional<core::InventoryItemSnapshot> select_split_stack_consumable(
    std::span<const core::InventoryItemSnapshot> inventory, std::string_view observation,
    std::string_view selector) {
    return actions::select_consumable_item(inventory, observation, selector);
}

// Freeze the exact NPC and world reference from this turn; the native adapter must revalidate before approach/transfer.
[[nodiscard]] inline runtime::RuntimePickupRequest prepare_pickup_action(const core::RuntimeSnapshot& snapshot,
    const protocol_native::Action& action, const core::CancellationToken& cancellation, core::SnapshotClock::time_point deadline) {
    if (snapshot.game() != core::Game::fallout4 ||
        (snapshot.variant() != core::RuntimeVariant::flat && snapshot.variant() != core::RuntimeVariant::vr) ||
        cancellation.is_cancelled() || cancellation.generation() != snapshot.generation() || snapshot.frame() == 0 ||
        deadline <= snapshot.captured_at() || action.name != "pickup_item" || action.capability != "action.pickup_item" ||
        action.action_id.empty() || action.action_id.size() > 128 || action.target ||
        !action.arguments.is_object() || action.arguments.as_object().size() != 1)
        throw std::invalid_argument{"invalid pickup owner, deadline or arguments"};
    (void)protocol_native::identity(protocol_native::identity_value(action.actor));
    std::uint32_t form_id{};
    if (action.actor.form_id.size() != 10 || !action.actor.form_id.starts_with("0x"))
        throw std::invalid_argument{"invalid pickup actor FormID"};
    const auto parsed = std::from_chars(action.actor.form_id.data() + 2, action.actor.form_id.data() + 10, form_id, 16);
    if (parsed.ec != std::errc{} || parsed.ptr != action.actor.form_id.data() + 10 || form_id == 0 ||
        form_id == 0x14 || form_id == snapshot.player().form_id() ||
        action.actor.playthrough_id != snapshot.player().playthrough_id())
        throw std::invalid_argument{"pickup requires an NPC in this playthrough"};
    const core::ActorSnapshot* performer{};
    for (const auto& actor : snapshot.actors()) {
        if (actor.form_id() != form_id) continue;
        if (performer || actor.origin_plugin() != action.actor.origin_plugin || actor.playthrough_id() != action.actor.playthrough_id)
            throw std::invalid_argument{"ambiguous or mismatched pickup actor"};
        performer = &actor;
    }
    if (!performer) throw std::invalid_argument{"pickup actor is absent from the captured scene"};
    const auto* selector = action.arguments.find("item");
    const auto selected = selector && selector->is_string() ? actions::select_pickup_item(
        snapshot.nearby_items(), snapshot.nearby_items_observation(), selector->as_string()) : std::nullopt;
    if (!selected) throw std::invalid_argument{"pickup requires an exact freshly observed RefID:ItemName"};
    return {{performer->form_id(), performer->origin_plugin(), performer->playthrough_id()}, *selected,
        cancellation, deadline, snapshot.captured_at(), snapshot.frame(), action.action_id};
}

// Take Held Item: the one world item the player held with the grab key in this turn's captured scene, never a model
// selector. Unowned only in v1 (taking an owned item would count as theft). The adapter waits for the release.
[[nodiscard]] inline std::uint32_t held_item_reference(const core::RuntimeSnapshot& snapshot) {
    const auto& nearby = snapshot.nearby_items();
    const auto held = std::ranges::count_if(nearby, &core::NearbyItemSnapshot::held);
    const auto item = std::ranges::find_if(nearby, &core::NearbyItemSnapshot::held);
    if (held != 1 || !item->valid() || item->count > 2147483647U)
        throw std::invalid_argument{"rejected: the player is not holding exactly one item"};
    if (item->stealing) throw std::invalid_argument{"rejected: the held item belongs to someone"};
    return item->reference_id;
}

struct ActionInventoryContinuation final {
    std::shared_ptr<const core::RuntimeSnapshot> snapshot;
    protocol_native::ActionInventoryObservation inventory;
};

// Resolve only this captured scene; display labels, mutable targets and historical registries confer no ownership.
[[nodiscard]] inline std::pair<const core::ActorSnapshot*, const core::ActorSnapshot*> transfer_actors(
    const core::RuntimeSnapshot& snapshot, const protocol_native::Action& action, const core::CancellationToken& cancellation,
    bool vr_exchange = false) {
    if ((snapshot.variant()!=core::RuntimeVariant::flat && !(vr_exchange && snapshot.variant()==core::RuntimeVariant::vr)) || cancellation.is_cancelled() || snapshot.generation()!=cancellation.generation() ||
        !((action.name=="give_item_to" && action.capability=="action.give_item_to") ||
          (action.name=="give_caps_to" && action.capability=="action.give_caps_to") ||
          (action.name=="take_caps_from_player" && action.capability=="action.take_caps_from_player") ||
          (action.name=="take_item_from_player" && action.capability=="action.take_item_from_player") ||
          (action.name=="open_inventory" && action.capability=="action.open_inventory")) || !action.target || action.action_id.empty())
        throw std::invalid_argument{"invalid transfer continuation owner"};
    const auto resolve = [&](const protocol_native::Identity& identity) {
        (void)protocol_native::identity(protocol_native::identity_value(identity));
        std::uint32_t form_id{};
        if (identity.form_id.size()!=10 || !identity.form_id.starts_with("0x"))
            throw std::invalid_argument{"invalid transfer actor FormID"};
        const auto parsed=std::from_chars(identity.form_id.data()+2,identity.form_id.data()+10,form_id,16);
        if (parsed.ec!=std::errc{} || parsed.ptr!=identity.form_id.data()+10 || form_id==0 ||
            identity.playthrough_id!=snapshot.player().playthrough_id()) throw std::invalid_argument{"invalid transfer actor identity"};
        const core::ActorSnapshot* found=nullptr;
        const auto consider=[&](const core::ActorSnapshot& actor) {
            if (actor.form_id()!=form_id) return;
            if (found || actor.origin_plugin()!=identity.origin_plugin || actor.playthrough_id()!=identity.playthrough_id)
                throw std::invalid_argument{"ambiguous or mismatched transfer actor"};
            found=&actor;
        };
        consider(snapshot.player());
        for (const auto& actor:snapshot.actors()) consider(actor);
        if (!found) throw std::invalid_argument{"transfer actor is absent from the captured scene"};
        return found;
    };
    const auto* performer=resolve(action.actor);
    const auto* target=resolve(*action.target);
    const bool taking=action.name=="take_caps_from_player" || action.name=="take_item_from_player" || action.name=="open_inventory";
    if (performer==&snapshot.player() || performer->form_id()==target->form_id() ||
        (taking && (target!=&snapshot.player() || target->form_id()!=0x14)))
        throw std::invalid_argument{"transfer requires an NPC performer and the exact distinct inventory target"};
    return taking ? std::pair{target,performer} : std::pair{performer,target};
}

// Validate model arguments and select exactly one observed stack before scheduling any native work.
[[nodiscard]] inline runtime::RuntimeActionRequest prepare_transfer_action(const core::RuntimeSnapshot& snapshot,
    const protocol_native::Action& action, const core::CancellationToken& cancellation, core::SnapshotClock::time_point deadline,
    bool vr_exchange = false) {
    const auto [donor,recipient]=transfer_actors(snapshot,action,cancellation,vr_exchange);
    if (!action.arguments.is_object()) throw std::invalid_argument{"transfer arguments must be an object"};
    const auto* item=action.arguments.find("item");
    const auto* amount=action.arguments.find("amount");
    const bool taking=action.name=="take_caps_from_player" || action.name=="take_item_from_player" || action.name=="open_inventory";
    const bool caps=action.name=="take_caps_from_player" || action.name=="give_caps_to";
    if (caps ? (!amount || action.arguments.as_object().size()!=1) :
        (!item || !item->is_string() || action.arguments.as_object().size()!=(amount?2:1)))
        throw std::invalid_argument{"caps require only an integer amount; items require item and optional integer amount"};
    std::uint64_t quantity=1;
    if (amount) {
        if (const auto* value=std::get_if<std::uint64_t>(&amount->storage())) quantity=*value;
        else if (const auto* signed_value=std::get_if<std::int64_t>(&amount->storage()); signed_value && *signed_value>0) quantity=static_cast<std::uint64_t>(*signed_value);
        else throw std::invalid_argument{"transfer amount must be a positive integer"};
    }
    const auto selected=caps ? actions::select_caps_item(donor->inventory(),donor->inventory_observation()) :
        actions::select_equipment_item(donor->inventory(),donor->inventory_observation(),item->as_string());
    if (!selected || (selected->equipped && (taking || caps ||
        (selected->form_type!=0x2B && selected->form_type!=0x1D))) ||
        (!caps && selected->form_id==0xF && selected->origin_plugin=="Fallout4.esm") ||
        quantity==0 || quantity>1'000'000 || quantity>selected->count)
        throw std::invalid_argument{"transfer item or quantity is unavailable in the captured inventory"};
    return {taking ? (caps ? runtime::RuntimeActionName::take_caps : runtime::RuntimeActionName::take_item) : caps ? runtime::RuntimeActionName::give_caps : runtime::RuntimeActionName::give_item,
        {donor->form_id(),donor->origin_plugin(),donor->playthrough_id()},
        selected,cancellation,deadline,action.action_id,
        runtime::RuntimeActorIdentity{recipient->form_id(),recipient->origin_plugin(),recipient->playthrough_id()},static_cast<std::uint32_t>(quantity)};
}

// A general gift opens only the addressed NPC's exchange with the captured Player.
[[nodiscard]] inline runtime::RuntimeActionRequest prepare_gift_menu_action(const core::RuntimeSnapshot& snapshot,
    const protocol_native::Action& action,const core::CancellationToken& cancellation,core::SnapshotClock::time_point deadline,
    bool vr_exchange = false) {
    const auto [player,npc]=transfer_actors(snapshot,action,cancellation,vr_exchange);
    if(action.name!="open_inventory" || action.capability!="action.open_inventory" || !action.arguments.is_object() ||
        !action.arguments.as_object().empty() || deadline<=snapshot.captured_at())
        throw std::invalid_argument{"gift menu requires empty arguments and its owned deadline"};
    return {runtime::RuntimeActionName::open_inventory,{npc->form_id(),npc->origin_plugin(),npc->playthrough_id()},std::nullopt,
        cancellation,deadline,action.action_id,runtime::RuntimeActorIdentity{player->form_id(),player->origin_plugin(),player->playthrough_id()}};
}

struct ActionTransferContinuation final {
    std::shared_ptr<const core::RuntimeSnapshot> snapshot;
    protocol_native::ActionTransferObservation transfer;
};

// Prepare both owned observations before publishing either; wire and local continuations share exactly these rows.
[[nodiscard]] inline ActionTransferContinuation prepare_transfer_inventory(
    const std::shared_ptr<const core::RuntimeSnapshot>& snapshot, const protocol_native::Action& action,
    const core::CancellationToken& cancellation, const std::optional<runtime::RuntimeTransferObservation>& observed, bool extended,
    bool vr_exchange = false) {
    if (!snapshot) throw std::invalid_argument{"transfer snapshot is absent"};
    const auto [donor,recipient]=transfer_actors(*snapshot,action,cancellation,vr_exchange);
    const bool gift_menu=action.name=="open_inventory";
    const bool taking=action.name=="take_caps_from_player" || action.name=="take_item_from_player" || gift_menu;
    const auto* performer=gift_menu ? recipient : donor;
    const auto* other=gift_menu ? donor : recipient;
    runtime::RuntimeActionRequest owner{gift_menu ? runtime::RuntimeActionName::open_inventory : taking ? (action.name=="take_caps_from_player" ? runtime::RuntimeActionName::take_caps : runtime::RuntimeActionName::take_item) :
        action.name=="give_caps_to" ? runtime::RuntimeActionName::give_caps : runtime::RuntimeActionName::give_item,
        {performer->form_id(),performer->origin_plugin(),performer->playthrough_id()},std::nullopt,cancellation,{},action.action_id,
        runtime::RuntimeActorIdentity{other->form_id(),other->origin_plugin(),other->playthrough_id()}};
    const bool owned=observed && observed->valid_for(owner);
    std::vector<core::InventoryItemSnapshot> donor_items,recipient_items;
    ActionTransferContinuation prepared{snapshot,{{taking?*action.target:action.actor,{},"unavailable"},
        {taking?action.actor:*action.target,{},"unavailable"}}};
    const auto copy=[&](const runtime::RuntimeInventoryObservation* source, std::vector<core::InventoryItemSnapshot>& items,
                        protocol_native::ActionInventoryObservation& wire) {
        if (!source) return;
        items=source->items;wire.observation=source->observation;
        const std::size_t limit=extended?512:32;
        if (items.size()>limit) {items.resize(limit);wire.observation="partial";}
        for (const auto& item:items) {
            char id[11]{};std::snprintf(id,sizeof(id),"0x%08X",item.form_id);
            wire.items.push_back({id,item.origin_plugin,item.display_name,item.count,item.form_type,item.value,item.weight,item.equipped});
        }
        // A malformed native string must become unknown, not prevent delivery of the other actor's evidence.
        try { (void)json::write(protocol_native::action_inventory_value(wire,extended),json::Limits{.maximum_bytes=4*1024*1024}); }
        catch (const std::invalid_argument&) {items.clear();wire.items.clear();wire.observation="unavailable";}
        catch (const json::Error&) {items.clear();wire.items.clear();wire.observation="unavailable";}
    };
    copy(owned?&observed->donor:nullptr,donor_items,prepared.transfer.donor);
    copy(owned?&observed->recipient:nullptr,recipient_items,prepared.transfer.recipient);
    // Reserve 64KiB for the bounded event envelope, capabilities, IDs, status/detail and newline.
    // Halving the larger side bounds this loop to at most 20 reductions even at 512 rows per actor.
    for (;;) {
        if (cancellation.is_cancelled()) throw std::invalid_argument{"transfer continuation was cancelled"};
        try {
            (void)json::write(json::Value{protocol_native::object({
                {"inventory",protocol_native::action_inventory_value(prepared.transfer.donor,extended)},
                {"recipient_inventory",protocol_native::action_inventory_value(prepared.transfer.recipient,extended)}})},
                json::Limits{.maximum_bytes=960*1024});
            break;
        } catch (const json::ByteLimitError&) {
            auto& wire=prepared.transfer.donor.items.size()>=prepared.transfer.recipient.items.size()
                ? prepared.transfer.donor : prepared.transfer.recipient;
            if (wire.items.empty()) throw;
            wire.items.resize(wire.items.size()/2);wire.observation="partial";
        }
    }
    donor_items.resize(prepared.transfer.donor.items.size());recipient_items.resize(prepared.transfer.recipient.items.size());
    auto next=donor==&snapshot->player()
        ? snapshot->with_player_inventory(snapshot->player().with_inventory(std::move(donor_items),prepared.transfer.donor.observation))
        : snapshot->with_actor_inventory(donor->form_id(),donor->origin_plugin(),donor->playthrough_id(),
            std::move(donor_items),prepared.transfer.donor.observation);
    if (recipient==&snapshot->player()) next=next.with_player_inventory(snapshot->player().with_inventory(
        std::move(recipient_items),prepared.transfer.recipient.observation));
    else next=next.with_actor_inventory(recipient->form_id(),recipient->origin_plugin(),recipient->playthrough_id(),
        std::move(recipient_items),prepared.transfer.recipient.observation);
    if (cancellation.is_cancelled()) throw std::invalid_argument{"transfer continuation was cancelled"};
    prepared.snapshot=std::make_shared<const core::RuntimeSnapshot>(std::move(next));
    return prepared;
}

// The receipt and local continuation use the same copied rows; missing or mismatched evidence means unknown.
[[nodiscard]] inline ActionInventoryContinuation prepare_action_inventory(
    const std::shared_ptr<const core::RuntimeSnapshot>& snapshot, const protocol_native::Action& action,
    const core::CancellationToken& cancellation, const std::optional<runtime::RuntimeInventoryObservation>& observed,
    bool extended) {
    if (!snapshot || cancellation.is_cancelled() || snapshot->generation()!=cancellation.generation() ||
        (action.name!="equip_item" && action.name!="unequip_item" && action.name!="consume") || action.capability!="action."+action.name ||
        action.actor.form_id.size()!=10 || !action.actor.form_id.starts_with("0x"))
        throw std::invalid_argument{"invalid inventory continuation owner"};
    std::uint32_t form_id{};
    const auto parsed=std::from_chars(action.actor.form_id.data()+2,action.actor.form_id.data()+10,form_id,16);
    if (parsed.ec!=std::errc{} || parsed.ptr!=action.actor.form_id.data()+10 || form_id==0)
        throw std::invalid_argument{"invalid inventory continuation actor"};
    runtime::RuntimeActionRequest request{action.name=="consume" ? runtime::RuntimeActionName::consume :
        action.name=="equip_item" ? runtime::RuntimeActionName::equip_item : runtime::RuntimeActionName::unequip_item,
        {form_id,action.actor.origin_plugin,action.actor.playthrough_id},std::nullopt,cancellation,{},action.action_id};
    std::vector<core::InventoryItemSnapshot> items;
    std::string quality="unavailable";
    if (observed && observed->valid_for(request)) {items=observed->items;quality=observed->observation;}
    if (!std::ranges::all_of(items,[](const auto& item) {
        return item.count<=2147483647 && item.value>=0 &&
            item.display_name.find_first_not_of(" \t\r\n\v\f")!=std::string::npos;
    })) {items.clear();quality="unavailable";}
    const std::size_t limit=extended ? 512 : 32;
    if (items.size()>limit) {items.resize(limit);quality="partial";}
    ActionInventoryContinuation result{std::make_shared<const core::RuntimeSnapshot>(snapshot->with_actor_inventory(
        form_id,action.actor.origin_plugin,action.actor.playthrough_id,items,quality)),{action.actor,{},quality}};
    for (const auto& item:items) {
        char id[11]{};std::snprintf(id,sizeof(id),"0x%08X",item.form_id);
        result.inventory.items.push_back({id,item.origin_plugin,item.display_name,static_cast<std::uint64_t>(item.count),
            static_cast<std::uint64_t>(item.form_type),item.value,item.weight,item.equipped});
    }
    return result;
}

// Match only the first ten eligible, unique bases in the same order as the server's offer.
[[nodiscard]] inline std::vector<core::InventoryItemSnapshot> select_worn_gear(
    const core::ActorSnapshot& actor, const protocol_native::Action& action) {
    const auto* list = action.arguments.find("worn");
    if (!list || !list->is_array() || list->as_array().size() < 2 || list->as_array().size() > 10 ||
        action.target || action.arguments.as_object().size() != 1 || actor.in_combat() || !actor.alive() ||
        actor.disabled() || actor.inventory_observation() != "complete") return {};
    std::map<std::uint32_t, unsigned> counts;
    for (const auto& item : actor.inventory()) ++counts[item.form_id];
    std::map<std::string, core::InventoryItemSnapshot> offered;
    for (const auto& item : actor.inventory()) {
        if (!item.valid() || !item.equipped || item.form_type != 0x1D || item.count != 1 ||
            counts[item.form_id] != 1 || item.display_name.size() > 244 ||
            item.display_name.find_first_not_of(" \t\r\n\v\f") == std::string::npos) continue;
        char id[12]{};
        std::snprintf(id, sizeof(id), "0x%08X:", item.form_id);
        offered.emplace(id + item.display_name, item);
        if (offered.size() == 10) break;
    }
    std::vector<core::InventoryItemSnapshot> selected;
    for (const auto& selector : list->as_array()) {
        if (!selector.is_string()) return {};
        auto found = offered.extract(selector.as_string());
        if (!found) return {};
        selected.push_back(std::move(found.mapped()));
    }
    return selected;
}

// One game-thread dispatch, one receipt. Every call resolves the actor and live stack anew.
// Never reuse an earlier observation after a later call whose outcome is unknown.
[[nodiscard]] inline runtime::RuntimeActionResult remove_worn_gear(runtime::IFalloutRuntime& fallout,
    runtime::RuntimeActionRequest request, const std::vector<core::InventoryItemSnapshot>& pieces) {
    using Status = runtime::RuntimeActionStatus;
    runtime::RuntimeActionResult result;
    std::size_t confirmed{};
    if (!request.worn_batch || request.name != runtime::RuntimeActionName::unequip_item ||
        pieces.size() < 2 || pieces.size() > 10) return {Status::rejected, "invalid gear removal request"};
    for (const auto& piece : pieces) {
        if (request.cancellation.is_cancelled() || core::SnapshotClock::now() >= request.deadline) {
            result.status = Status::timed_out;
            result.detail = "gear removal stopped before the next piece";
            break;
        }
        request.item = piece;
        result = fallout.execute_action(request);
        if (result.status != Status::succeeded) break;
        if (!result.inventory || !result.inventory->valid_for(request) || result.inventory->observation != "complete") {
            result = {Status::failed, "final inventory unavailable", std::move(result.inventory)};
            break;
        }
        // A later change can put a previous piece back on. Require all earlier pieces still present and off.
        for (std::size_t i = 0; i <= confirmed; ++i) {
            const auto& expected = pieces[i];
            const auto& items = result.inventory->items;
            auto found = std::ranges::find(items, expected.form_id, &core::InventoryItemSnapshot::form_id);
            if (found == items.end() || found->equipped || found->count != 1 || found->form_type != expected.form_type ||
                found->origin_plugin != expected.origin_plugin || found->display_name != expected.display_name ||
                std::ranges::count(items, expected.form_id, &core::InventoryItemSnapshot::form_id) != 1) {
                result.status = Status::failed;
                result.detail = "final worn state or count unconfirmed";
                break;
            }
        }
        if (result.status != Status::succeeded) break;
        ++confirmed;
    }
    if (confirmed && confirmed != pieces.size()) result.status = Status::failed;
    result.detail = "Verified unequip transitions " + std::to_string(confirmed) + "/" +
        std::to_string(pieces.size()) + ". " + result.detail;
    return result;
}

} // namespace synth::client
