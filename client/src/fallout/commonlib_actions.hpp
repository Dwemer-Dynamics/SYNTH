#pragma once
#include "fallout/flat/flat_order_action.hpp"

#include "fallout/commonlib_capture.hpp"
#include "actions/equipment.hpp"
#include "fallout/flat/detail/flat_consumption_call.hpp"
#include "fallout/fallout_runtime.hpp"
#include "fallout/power_armor_order.hpp"
#if defined(SYNTH_WITH_F4SEVR)
#include "fallout/vr/VrConfirm.h"
#include "fallout/vr/VrEquipment.h"
#include "fallout/vr/VrInventory.h"
#include "fallout/vr/VrNpcAction.h"
#include "fallout/flat/flat_attack_action.hpp"
#else
#include "fallout/flat/FlatLoadDoors.h"
#include "fallout/flat/FlatNpcTravel.h"
#include "fallout/flat/flat_wait_package.hpp"
#include "fallout/flat/flat_attack_action.hpp"
#include "fallout/flat/flat_npc_action.hpp"
#include "fallout/flat/flat_interact_recipe.hpp"
#include "fallout/flat/flat_gift_menu.hpp"
#include "client/action_inventory.hpp"
#include "trade/confirmed_trade.hpp"
#endif

#include <algorithm>
#include <cctype>
#include <cstring>
#include <string_view>

namespace synth::adapters::commonlib {

#if !defined(SYNTH_WITH_F4SEVR)
struct EquipmentInventory final {
    struct Stack final {
        RE::BSTSmartPointer<RE::BGSInventoryItem::Stack> retained;
        RE::BSTSmartPointer<RE::ExtraDataList> extra;
        std::uint32_t index{};
    };
    std::vector<Stack> stacks;
    std::vector<core::InventoryItemSnapshot> items;
};

// Targeted complete base-item read: bounded list/stack traversal, no engine getters under the inventory lock.
[[nodiscard]] inline std::optional<EquipmentInventory> equipment_inventory(
    RE::Actor& actor, RE::TESBoundObject& object) {
    if (!actor.inventoryList) return std::nullopt;
    const auto started = core::SnapshotClock::now();
    EquipmentInventory result;
    result.stacks.reserve(64);
    result.items.reserve(64);
    {
        const TryReadLock lock{actor.inventoryList->rwLock};
        if (!lock.owns_lock()) return std::nullopt;
        std::size_t inspected{};
        bool found{};
        for (const auto& item : actor.inventoryList->data) {
            if (++inspected > maximum_inventory_entries ||
                core::SnapshotClock::now() - started >= std::chrono::microseconds{500}) return std::nullopt;
            if (item.object != &object) continue;
            if (found || !item.stackData) return std::nullopt;
            found = true;
            std::uint32_t index{};
            for (auto stack = item.stackData; stack; stack = stack->nextStack, ++index) {
                if (index >= 64 || core::SnapshotClock::now() - started >= std::chrono::microseconds{500}) return std::nullopt;
                const auto count = stack->GetCount();
                if (count > 2147483647U) return std::nullopt;
                if (count == 0) continue;
                result.stacks.push_back({stack, stack->extra, index});
                result.items.push_back({0, {}, {}, count, 0, 0.0, 0, stack->IsEquipped()});
            }
        }
    }
    const auto plugin = origin_plugin(object);
    if (plugin.empty()) return std::nullopt;
    for (std::size_t index = 0; index < result.stacks.size(); ++index) {
        if (core::SnapshotClock::now() - started >= std::chrono::milliseconds{2}) return std::nullopt;
        const auto metadata = inventory_metadata(object, result.stacks[index].extra);
        if (!metadata) return std::nullopt;
        auto& item = result.items[index];
        item.form_id = object.GetFormID();
        item.origin_plugin = plugin;
        item.display_name = metadata->name;
        item.form_type = static_cast<std::uint16_t>(object.GetFormType());
        if (!item.valid()) return std::nullopt;
    }
    return result;
}
#endif

[[nodiscard]] inline bool plugin_name_equal(std::string_view left,
                                            std::string_view right) noexcept {
    return std::ranges::equal(left, right, [](unsigned char lhs, unsigned char rhs) {
        return std::tolower(lhs) == std::tolower(rhs);
    });
}

#if !defined(SYNTH_WITH_F4SEVR)
// Why `object` may not be moved as caps, or nothing when it is the live Fallout currency.
[[nodiscard]] inline std::optional<runtime::RuntimeActionResult> currency_refusal(const RE::TESBoundObject& object) {
    using Status = runtime::RuntimeActionStatus;
    // Exact 1.11.240: CommonLib's getter signature and initialization-array offset are stale.
    // Read only the initialized currency slot; never invoke its lazy constructor. See CAPS-CURRENCY-AUDIT.md.
    const auto module = REX::FModule::GetExecutingModule();
    static REL::Relocation<std::uintptr_t> defaults{REL::ID(4796209)};
    if (module.GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack() ||
        defaults.address() != module.GetBaseAddress() + 0x30E78E0)
        return runtime::RuntimeActionResult{Status::unavailable, "currency observation is unsupported on this runtime"};
    const auto* bytes = reinterpret_cast<const unsigned char*>(defaults.address());
    std::uintptr_t vtable{};
    std::memcpy(&vtable, bytes, sizeof(vtable));
    if (vtable != module.GetBaseAddress() + 0x24AAF98 || bytes[0xC83] != 1)
        return runtime::RuntimeActionResult{Status::unavailable, "Fallout currency object is not initialized"};
    RE::TESForm* currency{};
    std::memcpy(&currency, bytes + 0x38, sizeof(currency));
    if (currency != &object || object.GetFormID() != 0x0000000F || !object.Is(RE::ENUM_FORM_ID::kMISC) ||
        !plugin_name_equal(origin_plugin(object), "Fallout4.esm"))
        return runtime::RuntimeActionResult{Status::rejected, "caps transfer does not match the live Fallout currency object"};
    return std::nullopt;
}

struct PendingDialogueTravel final {
    std::string action_id;
    std::string ticket;
    core::CancellationToken cancellation;
};
inline std::optional<PendingDialogueTravel> pending_dialogue_travel;

inline void clear_pending_travel_to() noexcept { pending_dialogue_travel.reset(); }

[[nodiscard]] inline actions::CapsStackObservation observe_caps_stacks(const EquipmentInventory& inv,
                                                                       std::string_view display_name) {
    actions::CapsStackObservation obs;
    obs.readable = true;
    for (std::size_t index = 0; index < inv.items.size(); ++index) {
        if (inv.items[index].display_name != display_name) continue;
        obs.total += inv.items[index].count;
        if (inv.items[index].equipped) obs.worn = true;
        const auto& extra = inv.stacks[index].extra;
        if (!extra) continue;
        const TryReadLock lock{extra->extraRWLock};
        if (!lock.owns_lock()) {
            obs.readable = false;
            return obs;
        }
        actions::CapsExtraList list;
        list.count = static_cast<std::int32_t>(inv.items[index].count);
        const RE::BSExtraData* node{};
        std::memcpy(&node, &extra->extraData, sizeof(node));
        for (; node != nullptr; node = node->next) {
            const auto type = node->GetExtraType();
            if (type == RE::ExtraAliasInstanceArray::TYPE) obs.quest_object = true;
            list.extra_types.push_back(static_cast<std::uint32_t>(type));
        }
        obs.lists.push_back(std::move(list));
    }
    return obs;
}
#endif

// Resolves and mutates only the exact live actor represented by the canonical protocol identity.
[[nodiscard]] inline runtime::RuntimeActionResult execute_action(
    const runtime::RuntimeActionRequest& request) {
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    if (manager == nullptr || manager->currentPlayerID == 0) {
        return {runtime::RuntimeActionStatus::unavailable,
                "Fallout 4 has not published a stable playthrough identity"};
    }
    if (request.actor.playthrough_id != playthrough_id()) {
        return {runtime::RuntimeActionStatus::unavailable,
                "action actor belongs to a different playthrough"};
    }

    auto* actor = RE::TESForm::GetFormByID<RE::Actor>(request.actor.form_id);
    if (actor == nullptr) {
        return {runtime::RuntimeActionStatus::unavailable,
                "canonical actor is not loaded"};
    }
    auto plugin = origin_plugin(*actor);
    if (plugin.empty() && actor->GetFormID() == 0x14) plugin = "Fallout4.esm";
    if (!plugin_name_equal(plugin, request.actor.origin_plugin)) {
        return {runtime::RuntimeActionStatus::unavailable,
                "loaded form does not match the canonical actor plugin"};
    }

    switch (request.name) {
    case runtime::RuntimeActionName::attack:
#if defined(SYNTH_WITH_F4SEVR)
        if (!VrCombatAwareness::ready())
            return {runtime::RuntimeActionStatus::unsupported_runtime,"Attack requires [VRContext] CombatAwareness on VR"};
        return FlatAttackAction::apply(*actor,request);
#else
        return FlatAttackAction::apply(*actor,request);
#endif

    case runtime::RuntimeActionName::wait_here:
    case runtime::RuntimeActionName::release_wait: {
#if defined(SYNTH_WITH_F4SEVR)
        return FlatOrderAction::apply(*actor,request);
#else
        if (request.schedule_hold && !FlatNpcAction::free_for_schedule(*actor))
            return {runtime::RuntimeActionStatus::unavailable, "the NPC has another owner"};
        return FlatWaitPackage::apply(*actor, request);
#endif
    }
    case runtime::RuntimeActionName::open_inventory: {
#if defined(SYNTH_WITH_F4SEVR)
        return VrInventory::apply(*actor, request);
#else
        return FlatGiftMenu::apply(*actor,request);
#endif
    }
    case runtime::RuntimeActionName::take_item:
    case runtime::RuntimeActionName::take_caps:
    case runtime::RuntimeActionName::give_caps:
    case runtime::RuntimeActionName::give_item: {
#if defined(SYNTH_WITH_F4SEVR)
        return VrInventory::apply(*actor, request);
#else
        using Status = runtime::RuntimeActionStatus;
        const auto epoch = FlatPickedReference::stamp();
        auto* player = RE::PlayerCharacter::GetSingleton();
        const bool taking_caps = request.name == runtime::RuntimeActionName::take_caps;
        const bool taking = taking_caps || request.name == runtime::RuntimeActionName::take_item;
        if (!player || (taking ? actor != player : actor == player) || !request.recipient || !request.item || !request.item->valid() ||
            request.action_id.empty() || request.action_id.size() > 128 || request.amount == 0 ||
            request.amount > 1000000 || request.amount > request.item->count ||
            request.recipient->playthrough_id != request.actor.playthrough_id ||
            (request.item->equipped && (request.name != runtime::RuntimeActionName::give_item ||
                (request.item->form_type != 0x2B && request.item->form_type != 0x1D))) ||
            request.cancellation.is_cancelled() || menu_mode_active())
            return {Status::unavailable, "transfer requires its exact donor role, item, amount and distinct recipient"};
        auto* recipient = RE::TESForm::GetFormByID<RE::Actor>(request.recipient->form_id);
        if (!recipient || recipient == actor)
            return {Status::rejected, "transfer recipient is missing or is the donor"};
        auto recipient_plugin = origin_plugin(*recipient);
        if (recipient_plugin.empty() && recipient == player) recipient_plugin = "Fallout4.esm";
        if (!plugin_name_equal(recipient_plugin, request.recipient->origin_plugin))
            return {Status::rejected, "transfer recipient does not match its canonical plugin"};
        const auto same_scene_area = [](const RE::TESObjectREFR& a, const RE::TESObjectREFR& b) {
            const auto* x = a.GetParentCell();
            const auto* y = b.GetParentCell();
            return x && y && (x == y || (!x->IsInterior() && !y->IsInterior() && x->worldSpace && x->worldSpace == y->worldSpace));
        };
        for (auto* participant : {actor, recipient}) {
            if (participant->IsDeleted() || participant->IsDisabled() || participant->IsDead(false) ||
                !participant->Get3D() || !participant->currentProcess || !participant->inventoryList ||
                !same_scene_area(*participant, *player))
                return {Status::unavailable, "both transfer actors must be loaded in the player's current area"};
            if (participant->lifeState != 0 || participant->knockState != 0 || participant->inSyncAnim ||
                participant->IsInCombat() || participant->DoGetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal ||
                participant->boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage))
                return {Status::rejected, "transfer actor is busy, incapacitated or in a scene"};
        }
        auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(request.item->form_id);
        if (!object || !plugin_name_equal(origin_plugin(*object), request.item->origin_plugin) ||
            static_cast<std::uint16_t>(object->GetFormType()) != request.item->form_type ||
            !(object->Is(RE::ENUM_FORM_ID::kWEAP) || object->Is(RE::ENUM_FORM_ID::kARMO) ||
              object->Is(RE::ENUM_FORM_ID::kAMMO) || object->Is(RE::ENUM_FORM_ID::kMISC) ||
              object->Is(RE::ENUM_FORM_ID::kALCH) || object->Is(RE::ENUM_FORM_ID::kBOOK) || object->Is(RE::ENUM_FORM_ID::kKEYM)))
            return {Status::rejected, "transfer requires an exact observed inventory base form"};
        if (request.name == runtime::RuntimeActionName::take_item && object->GetFormID() == 0xF &&
            plugin_name_equal(origin_plugin(*object), "Fallout4.esm"))
            return {Status::rejected, "currency requires the dedicated caps contract"};
        if (request.name == runtime::RuntimeActionName::give_caps || taking_caps) {
            if (auto refused = currency_refusal(*object)) return std::move(*refused);
        }
        auto before = equipment_inventory(*actor, *object);
        const auto recipient_before = equipment_inventory(*recipient, *object);
        if (!before || !recipient_before)
            return {Status::unavailable, "both transfer inventories must be completely readable without waiting"};
        // Once native unequip can run, every exit observes both owners, including partial failures.
        const auto finish = [&](runtime::RuntimeActionResult result) {
            result.transfer.emplace(runtime::RuntimeTransferObservation{
                {request.cancellation.generation(), request.actor, {}, "unavailable", request.action_id},
                {request.cancellation.generation(), *request.recipient, {}, "unavailable", request.action_id}});
            for (auto [participant, observation] : {
                    std::pair{actor, &result.transfer->donor}, std::pair{recipient, &result.transfer->recipient}}) {
                if (request.cancellation.is_cancelled() || epoch != FlatPickedReference::stamp() || menu_mode_active()) break;
                try {
                    auto [items, quality] = inventory_snapshot(*participant);
                    if (!request.cancellation.is_cancelled() && epoch == FlatPickedReference::stamp() && !menu_mode_active()) {
                        observation->items = std::move(items);
                        observation->observation = std::move(quality);
                    }
                } catch (...) {
                    // One actor's unavailable observation must not prevent an independent attempt for the other.
                }
            }
            return result;
        };
        const bool caps_transfer = taking_caps || request.name == runtime::RuntimeActionName::give_caps;
        std::optional<std::size_t> selected;
        if (caps_transfer) {
            const auto donor_obs = observe_caps_stacks(*before, request.item->display_name);
            const auto recipient_obs = observe_caps_stacks(*recipient_before, request.item->display_name);
            if (!donor_obs.readable) return {Status::unavailable, "caps extra data is busy"};
            if (!actions::can_give_caps_with_pickup_tags(donor_obs, static_cast<std::int64_t>(request.amount))) {
                const auto diag = trade::describe_caps_refusal(
                    taking_caps ? donor_obs : recipient_obs,
                    taking_caps ? recipient_obs : donor_obs,
                    request.amount);
                REX::WARN("SYNTH caps transfer refused: {}", diag);
                return {Status::rejected, "caps stack cannot satisfy transfer (" + diag + ")"};
            }
            for (std::size_t index = 0; index < before->items.size(); ++index) {
                if (before->items[index].display_name != request.item->display_name) continue;
                if (!before->stacks[index].extra && before->items[index].count >= request.amount) {
                    selected = index;
                    break;
                }
            }
        } else {
            for (std::size_t index = 0; index < before->items.size(); ++index) {
                if (before->items[index].display_name != request.item->display_name) continue;
                if (selected) return {Status::rejected, "transfer item matches multiple live instances"};
                selected = index;
            }
        }
        if (!selected) return {Status::rejected, "transfer item is no longer in the donor inventory"};
        auto item = before->items[*selected];
        auto stack = before->stacks[*selected];
        if (request.amount > item.count)
            return {Status::rejected, "transfer exceeds the live stack"};
        if (item.equipped && (request.name != runtime::RuntimeActionName::give_item ||
                (item.form_type != 0x2B && item.form_type != 0x1D)))
            return {Status::rejected, "only a selected weapon or armor can be unequipped for transfer"};
        const auto validate_owner = [&]() -> std::optional<runtime::RuntimeActionResult> {
            if (request.cancellation.is_cancelled() || epoch != FlatPickedReference::stamp() || menu_mode_active())
                return runtime::RuntimeActionResult{Status::unavailable, "transfer turn or native load boundary changed"};
            if (core::SnapshotClock::now() >= request.deadline)
                return runtime::RuntimeActionResult{Status::timed_out, "transfer expired before mutation"};
            for (auto* participant : {actor, recipient}) {
                if (participant->IsDeleted() || participant->IsDisabled() || participant->IsDead(false) ||
                    !participant->Get3D() || !participant->currentProcess || !participant->inventoryList ||
                    !same_scene_area(*participant, *player) || participant->lifeState != 0 ||
                    participant->knockState != 0 || participant->inSyncAnim || participant->IsInCombat() ||
                    participant->DoGetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal ||
                    participant->boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage))
                    return runtime::RuntimeActionResult{Status::unavailable, "transfer participant changed before mutation"};
            }
            return std::nullopt;
        };
        const auto validate_stack = [&]() -> std::optional<runtime::RuntimeActionResult> {
            if (const auto invalid = validate_owner()) return invalid;
            const auto metadata = inventory_metadata(*object, stack.extra);
            if (!metadata || metadata->name != item.display_name || !object->GetPlayable(metadata->instance.get()))
                return runtime::RuntimeActionResult{Status::rejected, "transfer instance is unavailable or not playable"};
            if (request.selected_stack && (!stack.extra || stack.index != 0 || before->items.size() != 1 ||
                request.name != runtime::RuntimeActionName::take_item || item.count != request.item->count))
                return runtime::RuntimeActionResult{Status::rejected, "selected stack became ambiguous"};
            if (stack.extra) {
                const TryReadLock lock{stack.extra->extraRWLock};
                if (!lock.owns_lock()) return runtime::RuntimeActionResult{Status::unavailable, "transfer extra data is busy"};
                if (request.selected_stack) {
                    // Apply the picker's lone ExtraUniqueID rule to the retained removal stack.
                    const RE::BSExtraData* head{};
                    std::memcpy(&head, &stack.extra->extraData, sizeof(head));
                    if (!head || head->next || head->GetExtraType() != RE::ExtraUniqueID::TYPE)
                        return runtime::RuntimeActionResult{Status::rejected, "selected stack metadata changed"};
                    const auto* id = static_cast<const RE::ExtraUniqueID*>(head);
                    if (id->baseID != request.selected_stack->base || id->uniqueID != request.selected_stack->unique)
                        return runtime::RuntimeActionResult{Status::rejected, "selected stack was replaced"};
                }
                if (stack.extra->extraData.HasType(RE::ExtraAliasInstanceArray::TYPE))
                    return runtime::RuntimeActionResult{Status::rejected, "quest-alias inventory cannot be transferred by SYNTH"};
            }
            {
                const TryReadLock lock{actor->inventoryList->rwLock};
                if (!lock.owns_lock()) return runtime::RuntimeActionResult{Status::unavailable, "transfer donor inventory became busy"};
                bool current{};
                std::size_t inspected{};
                for (const auto& entry : actor->inventoryList->data) {
                    if (++inspected > maximum_inventory_entries) break;
                    if (entry.object != object) continue;
                    auto candidate = entry.stackData;
                    for (std::uint32_t index = 0; candidate && index < stack.index; ++index) candidate = candidate->nextStack;
                    using Flag = RE::BGSInventoryItem::Stack::Flag;
                    current = candidate == stack.retained && candidate &&
                        (!request.selected_stack || (!candidate->nextStack && !candidate->flags.any(
                            Flag::kSlotMask, Flag::kEquipStateLocked, Flag::kInvShouldEquip, Flag::kTemporary))) &&
                        candidate->extra == stack.extra &&
                        candidate->GetCount() == item.count && candidate->IsEquipped() == item.equipped;
                    break;
                }
                if (!current) return runtime::RuntimeActionResult{Status::unavailable, "transfer stack changed before execution"};
            }
            return std::nullopt;
        };
        if (const auto invalid = validate_stack()) return *invalid;
        if (item.equipped) {
            auto* equipment = RE::ActorEquipManager::GetSingleton();
            const auto metadata = inventory_metadata(*object, stack.extra);
            if (!equipment || !metadata || metadata->name != item.display_name)
                return {Status::unavailable, "equipped transfer instance is unavailable"};
            const RE::BGSObjectInstance instance{object, metadata->instance.get()};
            if (const auto invalid = validate_stack()) return *invalid;
            try {
                // Immediate, non-forcing call on this same game-thread operation; no queued second command.
                (void)equipment->UnequipObject(actor, &instance, 1, nullptr, stack.index, false, false, true, true, nullptr);
                if (request.cancellation.is_cancelled() || epoch != FlatPickedReference::stamp() || menu_mode_active())
                    return finish({Status::unavailable, "transfer owner changed during unequip"});
                if (core::SnapshotClock::now() >= request.deadline)
                    return finish({Status::timed_out, "transfer expired during unequip"});
                if (const auto invalid = validate_owner()) return finish(*invalid);
                auto unequipped = equipment_inventory(*actor, *object);
                if (!unequipped || !actions::transfer_unequip_postcondition(before->items, unequipped->items, item))
                    return finish({Status::failed, "transfer could not verify unequip without inventory changes"});
                std::optional<std::size_t> refreshed;
                for (std::size_t index = 0; index < unequipped->items.size(); ++index) {
                    if (unequipped->items[index].display_name != item.display_name) continue;
                    if (refreshed) return finish({Status::failed, "transfer item became ambiguous after unequip"});
                    refreshed = index;
                }
                if (!refreshed || unequipped->stacks[*refreshed].extra != stack.extra)
                    return finish({Status::failed, "transfer instance changed during unequip"});
                before = std::move(unequipped);
                item = before->items[*refreshed];
                stack = before->stacks[*refreshed];
            } catch (...) {
                return finish({Status::failed, "transfer unequip outcome is unconfirmed"});
            }
        }
        // Re-resolve stack index/extra data and quest ownership after native callbacks.
        if (const auto invalid = validate_stack()) return finish(*invalid);
        // The normal RemoveItem virtual owns native notifications and preserves instance metadata.
        // Exactly one stack is selected; never emulate a transfer with separate remove/add calls.
        RE::TESObjectREFR::RemoveItemData remove{object, static_cast<std::int32_t>(request.amount)};
        remove.stackData.push_back(stack.index);
        remove.reason = RE::ITEM_REMOVE_REASON::kStoreContainer;
        remove.otherContainer = recipient;
        if (request.cancellation.is_cancelled() || epoch != FlatPickedReference::stamp() || menu_mode_active())
            return finish({Status::unavailable, "transfer turn or native load boundary changed"});
        if (core::SnapshotClock::now() >= request.deadline)
            return finish({Status::timed_out, "transfer expired before mutation"});
        if (request.selected_stack && (request.exchange_epoch != FlatInteractInspection::exchangeEpoch.load() ||
            !request.selected_stack->lifetime || request.selected_stack->lifetime !=
                FlatInteractInspection::exchangeLifetime(request.actor.playthrough_id)))
            return {Status::unavailable, "selected stack save changed"};
        // Native callbacks can change the permission class after the menu's final snapshot.
        if (request.selected_stack && ((recipient->niFlags.flags & (1u << 26)) != 0) != request.selected_stack->recipient_teammate)
            return {Status::unavailable, "selected recipient teammate status changed"};
        runtime::RuntimeActionResult result{Status::failed, "transfer outcome is unconfirmed"};
        try {
            (void)actor->RemoveItem(remove);
            // Native callbacks may cross a load/menu boundary. Recheck before each dereference and publication.
            const auto after = epoch == FlatPickedReference::stamp() && !menu_mode_active()
                ? equipment_inventory(*actor, *object) : std::nullopt;
            const auto recipient_after = epoch == FlatPickedReference::stamp() && !menu_mode_active()
                ? equipment_inventory(*recipient, *object) : std::nullopt;
            if (epoch == FlatPickedReference::stamp() && !menu_mode_active() &&
                after && recipient_after && !request.cancellation.is_cancelled() && actions::transfer_postcondition(before->items, after->items,
                    recipient_before->items, recipient_after->items, item, request.amount))
                result = {Status::succeeded, "exact item count transferred; donor and recipient inventories verified"};
        } catch (...) {
            // An engine exception or failed postcondition may follow a partial mutation; observe both actors.
        }
        return finish(std::move(result));
#endif
    }
    case runtime::RuntimeActionName::equip_item:
    case runtime::RuntimeActionName::unequip_item:
    case runtime::RuntimeActionName::consume: {
#if defined(SYNTH_WITH_F4SEVR)
        if (request.name == runtime::RuntimeActionName::consume) return VrInventory::apply(*actor, request);
        return apply_vr_equipment(*actor, request);
#else
        using Status = runtime::RuntimeActionStatus;
        const bool consume = request.name == runtime::RuntimeActionName::consume;
        const auto epoch = FlatPickedReference::stamp();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!request.item || !request.item->valid() || request.action_id.empty() || request.action_id.size() > 128 || !player || actor == player ||
            actor->IsDeleted() || actor->IsDisabled() || actor->IsDead(false) || !actor->Get3D() ||
            !actor->currentProcess || menu_mode_active() || request.cancellation.is_cancelled())
            return {Status::unavailable, "inventory action actor, item or turn is unavailable"};
        auto* actor_cell = actor->GetParentCell();
        auto* player_cell = player->GetParentCell();
        if (!actor_cell || !player_cell || (actor_cell != player_cell &&
            (actor_cell->IsInterior() || player_cell->IsInterior() || !actor_cell->worldSpace ||
             actor_cell->worldSpace != player_cell->worldSpace)))
            return {Status::unavailable, "inventory action actor has left the current scene"};
        if (actor->lifeState != 0 || actor->knockState != 0 || actor->inSyncAnim ||
            actor->IsInCombat() || actor->DoGetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal ||
            actor->boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage))
            return {Status::rejected, "inventory action actor is busy, incapacitated or in a scene"};
        auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(request.item->form_id);
        if (!object || !plugin_name_equal(origin_plugin(*object), request.item->origin_plugin))
            return {Status::rejected, "inventory item does not match the observed base form"};
        if (consume ? (!object->Is(RE::ENUM_FORM_ID::kALCH) || request.item->form_type != 0x30) :
            (!object->Is(RE::ENUM_FORM_ID::kWEAP) && !object->Is(RE::ENUM_FORM_ID::kARMO)))
            return {Status::rejected, consume ? "consumption requires an observed ALCH consumable" : "equipment requires a weapon or armor"};
        const auto before = equipment_inventory(*actor, *object);
        if (!before) return {Status::unavailable, "action inventory could not be read completely without waiting"};
        // Native actions can also affect other base items. Capture the whole inventory, not only the requested base.
        // Failure to observe is explicit and never changes the already determined execution outcome.
        const auto finish = [&](runtime::RuntimeActionResult result) {
            result.inventory.emplace(runtime::RuntimeInventoryObservation{
                request.cancellation.generation(), request.actor, {}, "unavailable", request.action_id});
            if (request.cancellation.is_cancelled() || epoch != FlatPickedReference::stamp() || menu_mode_active()) return result;
            try {
                auto [items, observation] = inventory_snapshot(*actor);
                if (!request.cancellation.is_cancelled() && epoch == FlatPickedReference::stamp() && !menu_mode_active()) {
                    result.inventory->items = std::move(items);
                    result.inventory->observation = std::move(observation);
                }
            } catch (...) {
                // The mutation's result must still be delivered if optional metadata capture fails.
            }
            return result;
        };
        std::optional<std::size_t> selected;
        for (std::size_t index = 0; index < before->items.size(); ++index) {
            if (before->items[index].display_name != request.item->display_name) continue;
            if (consume) {
                // Split-stack consume: copies of one ALCH base split over several extra-data lists are
                // one consumable. Prefer a plain (no extra-data) stack first, otherwise the first stack.
                if (!selected || (before->stacks[*selected].extra && !before->stacks[index].extra)) {
                    selected = index;
                }
                continue;
            }
            if (selected) return {Status::rejected, "inventory item matches multiple live instances"};
            selected = index;
        }
        if (!selected) return {Status::rejected, "observed item is no longer in the actor inventory"};
        auto item = before->items[*selected];
        const auto& stack = before->stacks[*selected];
        const bool equip = request.name == runtime::RuntimeActionName::equip_item;
        if (request.worn_batch) {
            if (equip || consume || player->IsInCombat() || !object->Is(RE::ENUM_FORM_ID::kARMO) ||
                before->items.size() != 1 || item.count != 1 || !item.equipped || !request.item->equipped ||
                request.item->count != 1 || request.item->form_type != 0x1D)
                return {Status::rejected, "worn armor is no longer eligible"};
            if (stack.extra) {
                const TryReadLock lock{stack.extra->extraRWLock};
                if (!lock.owns_lock() || stack.extra->extraData.HasType(RE::ExtraAliasInstanceArray::TYPE))
                    return {Status::rejected, "worn gear is busy or quest-bound"};
            }
        }
        if (consume && item.equipped) return {Status::rejected, "equipped items cannot be consumed"};
        if (!consume && item.equipped) {
            if (equip) return finish({Status::succeeded, "item is already equipped; live state verified"});
        } else if (!consume && !equip) return {Status::rejected, "item is not currently equipped"};
        const auto metadata = inventory_metadata(*object, stack.extra);
        if (!metadata || metadata->name != item.display_name)
            return {Status::unavailable, "inventory instance is unavailable"};
        RE::ActorEquipManager* equipment{};
        std::optional<RE::BGSObjectInstance> instance;
        RE::AlchemyItem* potion{};
        RE::MagicCaster* consumable_caster{};
        std::string_view consumable_kind{"item"};
        if (consume) {
            potion = object->As<RE::AlchemyItem>();
            if (!potion || metadata->instance || potion->listOfEffects.size() > 128 ||
                (!potion->listOfEffects.empty() && potion->listOfEffects.data() == nullptr))
                return {Status::unavailable, "consumable base effects are unavailable or unsupported"};
            std::vector<std::string_view> kw_editor_ids;
            if (potion->keywords && potion->numKeywords <= 64) {
                kw_editor_ids.reserve(potion->numKeywords);
                for (std::uint32_t i = 0; i < potion->numKeywords; ++i) {
                    if (const auto* kw = potion->keywords[i]) {
                        if (const char* edid = kw->GetFormEditorID(); edid && edid[0] != '\0') {
                            kw_editor_ids.emplace_back(edid);
                        }
                    }
                }
            }
            std::string_view sound_edid;
            if (potion->data.consumptionSound) {
                if (const char* edid = potion->data.consumptionSound->GetFormEditorID(); edid && edid[0] != '\0') {
                    sound_edid = edid;
                }
            }
            const bool drink = client::is_fallout_drink(kw_editor_ids, sound_edid);
            consumable_kind = client::classify_consumable_kind(potion->IsFood(), drink, potion->IsMedicine());
            for (const auto* effect : potion->listOfEffects) {
                if (!effect || !effect->effectSetting)
                    return {Status::unavailable, "consumable has an unavailable effect"};
            }
            // SYNTH's pump runs after Main::Update, outside the engine's temporary
            // task-drain thread marker. Use the same immediate cast as task 0x7E;
            // never enqueue a DrinkPotion call that could outlive this action.
            const auto* main = RE::Main::GetSingleton();
            if (!main || main->threadID == 0 || main->threadID != REX::W32::GetCurrentThreadId())
                return {Status::unavailable, "consumption requires the Fallout main thread"};
            consumable_caster = actor->GetMagicCaster(static_cast<RE::MagicSystem::CastingSource>(3));
            if (!consumable_caster)
                return {Status::unavailable, "actor's immediate consumable caster is unavailable"};
            // Do not apply effects before discovering that a quest-owned stack cannot safely be removed.
            if (stack.extra) {
                const TryReadLock lock{stack.extra->extraRWLock};
                if (!lock.owns_lock()) return {Status::unavailable, "consumable extra data became busy"};
                if (stack.extra->extraData.HasType(RE::ExtraAliasInstanceArray::TYPE))
                    return {Status::rejected, "quest-alias inventory cannot be consumed by SYNTH"};
            }
        } else {
            equipment = RE::ActorEquipManager::GetSingleton();
            if (!equipment) return {Status::unavailable, "equipment manager is unavailable"};
            // The native constructor owns its instance. Never smart-own an embedded base instance.
            instance.emplace(object, metadata->instance.get());
        }
        if (!actor->inventoryList || request.cancellation.is_cancelled() || epoch != FlatPickedReference::stamp())
            return {Status::unavailable, "inventory or load boundary changed during instance preparation"};
        {
            // Stack IDs are positions, not form IDs. Revalidate the retained stack before releasing this lock.
            const TryReadLock lock{actor->inventoryList->rwLock};
            if (!lock.owns_lock()) return {Status::unavailable, "action inventory became busy"};
            bool current{};
            std::size_t inspected{};
            for (const auto& entry : actor->inventoryList->data) {
                if (++inspected > maximum_inventory_entries) break;
                if (entry.object != object) continue;
                auto candidate = entry.stackData;
                for (std::uint32_t index = 0; candidate && index < stack.index; ++index) candidate = candidate->nextStack;
                current = candidate == stack.retained && candidate && candidate->extra == stack.extra &&
                    candidate->GetCount() == item.count && candidate->IsEquipped() == item.equipped;
                break;
            }
            if (!current) return {Status::unavailable, "inventory stack changed before execution"};
        }
        if (request.cancellation.is_cancelled() || epoch != FlatPickedReference::stamp())
            return {Status::unavailable, "inventory action turn or native load boundary changed"};
        if (core::SnapshotClock::now() >= request.deadline)
            return {Status::timed_out, "inventory action expired before mutation"};
        if (request.worn_batch && (actor->IsInCombat() || player->IsInCombat()))
            return {Status::rejected, "combat interrupted gear removal"};
        // No inventory/extra-data lock is held across mutation; equipment keeps its non-forcing native restrictions.
        runtime::RuntimeActionResult result{Status::failed, "inventory operation failed; runtime outcome is unconfirmed"};
        try {
            bool accepted{};
            if (consume) {
                using Cast = ::synth::adapters::detail::FlatConsumptionCall<RE::AlchemyItem, RE::TESObjectREFR>;
                // Exact 1.11.240 task-unpack path: instant cast applies effects,
                // then the native completion removes this exact inventory stack.
                static REL::Relocation<Cast::Finished> finished{REL::ID(2231345)};
                static REL::Relocation<void (*)(RE::MagicCaster*, const Cast*)> cast{REL::ID(2226295)};
                const Cast parameters{potion, actor, nullptr, finished.get(), stack.index, false};
                cast(consumable_caster, &parameters);
                // The immediate routine is void. Only the observed decrement below
                // establishes success; DrinkPotion's queued true was not acceptance.
                accepted = true;
            } else {
                accepted = equip
                    ? equipment->EquipObject(actor, *instance, stack.index, 1, nullptr, false, false, true, true, false)
                    : equipment->UnequipObject(actor, &*instance, 1, nullptr, stack.index, false, false, true, true, nullptr);
            }
            const auto after = epoch == FlatPickedReference::stamp() && !menu_mode_active()
                ? equipment_inventory(*actor, *object) : std::nullopt;
            if (consume) {
                std::uint64_t total_named{};
                for (const auto& candidate : before->items) {
                    if (candidate.display_name == item.display_name) total_named += candidate.count;
                }
                item.count = total_named <= 2147483647U ? static_cast<std::uint32_t>(total_named) : 0U;
            }
            const bool confirmed = epoch == FlatPickedReference::stamp() && !menu_mode_active() && after && (consume
                ? accepted && actions::consumption_postcondition(before->items, after->items, item)
                : actions::equipment_operation_confirmed(before->items, after->items, item, equip, accepted));
            if (confirmed) {
                result = {Status::succeeded, consume
                    ? "one " + std::string{consumable_kind} + " consumed; live inventory count verified"
                    : equip ? "item equipped; live state and count verified" : "item unequipped; live state and count verified"};
            } else if (!accepted) {
                result = {Status::rejected, "Fallout 4 rejected the inventory operation; success is unconfirmed"};
            } else {
                result = {Status::failed, "inventory operation ran but its expected state and count could not be confirmed"};
            }
        } catch (...) {
            // Even an exception after entering the engine may have changed inventory; retain an observation attempt.
        }
        return finish(std::move(result));
#endif
    }
    case runtime::RuntimeActionName::bring_npc:
        // The action worker runs Bring here through start_npc_travel (the NPC editor's move); nothing runs here.
        return {runtime::RuntimeActionStatus::unavailable, "bring_npc runs through the NPC move"};
    case runtime::RuntimeActionName::spawn_caps:
    case runtime::RuntimeActionName::spawn_item:
    case runtime::RuntimeActionName::teleport_actor:
    case runtime::RuntimeActionName::kill_target: {
#if defined(SYNTH_WITH_F4SEVR)
        if (request.name == runtime::RuntimeActionName::teleport_actor && !VrConfirm::travelReady())
            return {runtime::RuntimeActionStatus::unsupported_runtime, "fast travel is not mapped for this VR runtime"};
#endif
        // Player-confirmed actions (action.player_confirm). The worker only asks for one after the player pressed Yes and
        // the scene still matched; this call re-checks what it touches and reports only what it can observe.
        using Status = runtime::RuntimeActionStatus;
        if (request.action_id.empty() || request.action_id.size() > 128 || request.cancellation.is_cancelled() || menu_mode_active())
            return {Status::unavailable, "the confirmed action's turn ended or a menu is open"};
        if (core::SnapshotClock::now() >= request.deadline) return {Status::timed_out, "the confirmed action expired before it ran"};
        if (actor->IsDeleted() || actor->IsDisabled() || !actor->GetParentCell())
            return {Status::unavailable, "the confirmed action's actor is not loaded"};
        if (request.name == runtime::RuntimeActionName::kill_target) {
            if (actor->IsDead(false)) return {Status::rejected, "the target is already dead"};
            try {
                actor->KillImpl(nullptr, 0.0F, true, false);
            } catch (...) {
                return {Status::failed, "the kill could not be confirmed"};
            }
            return actor->IsDead(false) ? runtime::RuntimeActionResult{Status::succeeded, "the target is dead"}
                                        : runtime::RuntimeActionResult{Status::rejected, "the game kept the target alive (essential or protected)"};
        }
        if (request.name == runtime::RuntimeActionName::teleport_actor) {
            auto* destination = RE::TESForm::GetFormByID(request.form);
            RE::TESObjectREFR* marker{};
            RE::NiPointer<RE::TESObjectREFR> held;
            if (destination) {
                if (auto* location = destination->As<RE::BGSLocation>()) {
                    held = location->worldLocMarker.get();
                    marker = held.get();
                } else {
                    marker = destination->As<RE::TESObjectREFR>();
                }
            }
            if (!marker || marker->IsDeleted() || marker == actor)
                return {Status::rejected, "the destination has no reference the game can move to"};
            // Fast travel, as the Pip-Boy map would: the player only, outside combat, to a map marker the player has
            // discovered. Nothing else is moved, so a refused trip leaves the game exactly as it was.
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (actor != player) return {Status::rejected, "only the player can fast travel"};
            if (player->IsInCombat()) return {Status::rejected, "fast travel is not possible in combat"};
            const auto* extra = marker->extraList ? marker->extraList->GetByType<RE::ExtraMapMarker>() : nullptr;
            const auto* data = extra ? extra->mapMarkerData : nullptr;
            // MapMarkerData keeps its flags private at +0x10 (CommonLibF4 asserts the 0x18-byte layout); bit 1 is
            // "can travel to", which the game sets when the marker is discovered.
            constexpr std::uint8_t can_travel_to = 0x02;
            if (!data || (reinterpret_cast<const std::uint8_t*>(data)[0x10] & can_travel_to) == 0)
                return {Status::rejected, "the destination is not a discovered map marker"};
            try {
                // Address Library ID 2232918 resolves on flat 1.11.240 (RVA 0xD58CF0); VR uses ID 556824 (VrConfirm.h).
                player->QueueFastTravel(marker->GetHandle(), true);
            } catch (...) {
                return {Status::failed, "fast travel could not be queued"};
            }
            // The trip runs on a later frame (loading screen); queuing the game's own fast travel is the command run.
            return {Status::succeeded, "fast travel to the discovered marker was queued"};
        }
        const bool caps = request.name == runtime::RuntimeActionName::spawn_caps;
        auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(caps ? 0x0000000FU : request.form);
        if (!object || (caps && (!object->Is(RE::ENUM_FORM_ID::kMISC) || !plugin_name_equal(origin_plugin(*object), "Fallout4.esm"))) ||
            !(object->Is(RE::ENUM_FORM_ID::kWEAP) || object->Is(RE::ENUM_FORM_ID::kARMO) || object->Is(RE::ENUM_FORM_ID::kAMMO) ||
              object->Is(RE::ENUM_FORM_ID::kMISC) || object->Is(RE::ENUM_FORM_ID::kALCH) || object->Is(RE::ENUM_FORM_ID::kBOOK) ||
              object->Is(RE::ENUM_FORM_ID::kKEYM)))
            return {Status::rejected, caps ? "the Fallout currency object is unavailable" : "the item is not an inventory item"};
        if (request.amount == 0 || request.amount > (caps ? 1000000U : 100U) || !actor->inventoryList)
            return {Status::rejected, "the amount or the recipient's inventory is invalid"};
        const auto counted = [&]() -> std::optional<std::uint64_t> {
#if defined(SYNTH_WITH_F4SEVR)
            return VrConfirm::count(*actor, *object);
#else
            const auto stacks = equipment_inventory(*actor, *object);
            if (!stacks) return std::nullopt;
            std::uint64_t total{};
            for (const auto& item : stacks->items) total += item.count;
            return total;
#endif
        };
        const auto before = counted();
        try {
            actor->AddObjectToContainer(object, RE::BSTSmartPointer<RE::ExtraDataList>{}, static_cast<std::int32_t>(request.amount), nullptr,
                                        RE::ITEM_REMOVE_REASON::kNone);
        } catch (...) {
            return {Status::failed, "the item could not be added; the inventory is unconfirmed"};
        }
        const auto after = counted();
        if (before && after && *after == *before + request.amount)
            return {Status::succeeded, caps ? "caps added; the inventory count is verified" : "item added; the inventory count is verified"};
        return {Status::failed, "the item was added but its inventory count could not be verified"};
    }
    case runtime::RuntimeActionName::follow_player:
    case runtime::RuntimeActionName::stop_following:
    case runtime::RuntimeActionName::end_order:
    case runtime::RuntimeActionName::take_a_seat:
    case runtime::RuntimeActionName::set_pace:
    case runtime::RuntimeActionName::follow_actor:
        return FlatOrderAction::apply(*actor, request);
    case runtime::RuntimeActionName::enter_power_armor:
    case runtime::RuntimeActionName::exit_power_armor:
        return PowerArmorOrder::apply(*actor, request);
    case runtime::RuntimeActionName::go_through: {
#if defined(SYNTH_WITH_F4SEVR)
        return {runtime::RuntimeActionStatus::unsupported_runtime, "go_through requires the flat adapter"};
#else
        runtime::RuntimeActionRequest route{runtime::RuntimeActionName::go_through, request.actor, {},
            request.cancellation, request.deadline, request.action_id};
        route.target_name = request.target_name;
        if (!FlatNpcAction::has_pending(request.action_id)) {
            if (menu_mode_active() || request.cancellation.is_cancelled())
                return {runtime::RuntimeActionStatus::unavailable, "go_through paused by menu or cancelled"};
            if (actor->IsDead(false) || actor->IsDeleted() || actor->IsDisabled() || !actor->Get3D() || actor->IsInCombat() ||
                actor->boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage))
                return {runtime::RuntimeActionStatus::rejected, "actor cannot go through a door in the current state"};
            const auto door = FlatLoadDoors::resolve_door(*actor, request.form, request.form_plugin, request.target_name);
            if (!door || !door->door || !door->far_door)
                return {runtime::RuntimeActionStatus::rejected, "entrance_unavailable: load door is missing, locked or unlinked"};
            FlatOrderAction::end_for_travel(actor->GetFormID());
            route.form = door->far_door->GetFormID();
        }
        auto moved = FlatNpcAction::apply(*actor, route);
        if (moved.status == runtime::RuntimeActionStatus::succeeded && !moved.pending) {
            runtime::RuntimeOrderObservation obs;
            obs.generation = request.cancellation.generation();
            obs.actor = request.actor;
            obs.action_id = request.action_id;
            obs.name = runtime::RuntimeActionName::go_through;
            obs.went_through = true;
            obs.destination = request.target_name;
            moved.order = std::move(obs);
        }
        return moved;
#endif
    }
    case runtime::RuntimeActionName::travel_to: {
#if defined(SYNTH_WITH_F4SEVR)
        return {runtime::RuntimeActionStatus::unsupported_runtime, "travel_to requires the flat adapter"};
#else
        using Status = runtime::RuntimeActionStatus;
        if (request.cancellation.is_cancelled()) {
            if (pending_dialogue_travel && pending_dialogue_travel->action_id == request.action_id)
                pending_dialogue_travel.reset();
            return {Status::unavailable, "travel_to cancelled"};
        }
        if (core::SnapshotClock::now() >= request.deadline) {
            if (pending_dialogue_travel && pending_dialogue_travel->action_id == request.action_id)
                pending_dialogue_travel.reset();
            return {Status::timed_out, "travel_to expired before script confirmation"};
        }
        if (pending_dialogue_travel && pending_dialogue_travel->action_id == request.action_id) {
            const auto completed = NpcTravel::get().result(pending_dialogue_travel->ticket);
            if (!completed) {
                return {Status::unavailable, "travel_to queued via FlatNpcTravel; awaiting script result", {}, {}, true};
            }
            pending_dialogue_travel.reset();
            if (completed->outcome == NpcTravel::Outcome::DONE) {
                runtime::RuntimeActionResult moved{Status::succeeded, "the NPC started traveling to the destination"};
                runtime::RuntimeOrderObservation obs;
                obs.generation = request.cancellation.generation();
                obs.actor = request.actor;
                obs.action_id = request.action_id;
                obs.name = runtime::RuntimeActionName::travel_to;
                obs.traveled = true;
                obs.destination = request.target_name;
                moved.order = std::move(obs);
                return moved;
            }
            return {Status::rejected, "the game refused travel_to for this NPC or destination"};
        }
        if (menu_mode_active())
            return {Status::unavailable, "travel_to paused by menu"};
        if (actor->IsDead(false) || actor->IsDeleted() || actor->IsDisabled() || actor->IsInCombat() ||
            actor->boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage))
            return {Status::rejected, "actor cannot travel while incapacitated, in combat or in a scene"};
        if (request.form == 0 || request.form_plugin.empty())
            return {Status::rejected, "travel_to requires a resolved destination location"};
        if (request.anywhere && !FlatLoadDoors::outside_of(*actor))
            return {Status::rejected, "no_way_out: interior has no known exit to travel from"};
        NpcTravel::Request travel;
        travel.formId = request.actor.form_id;
        travel.originPlugin = request.actor.origin_plugin;
        travel.playthroughId = request.actor.playthrough_id;
        travel.action = NpcTravel::Action::PLACE;
        travel.locationForm = request.form;
        travel.locationPlugin = request.form_plugin;
        travel.dialogueTravel = true;
        travel.anywhere = request.anywhere;
        const auto started = FlatNpcTravel::start(travel);
        if (!started) {
            return {Status::unavailable, "the NPC is not loaded in this playthrough or travel is unavailable"};
        }
        if (started->outcome) {
            if (*started->outcome == NpcTravel::Outcome::DONE) {
                runtime::RuntimeActionResult moved{Status::succeeded, "the NPC started traveling to the destination"};
                runtime::RuntimeOrderObservation obs;
                obs.generation = request.cancellation.generation();
                obs.actor = request.actor;
                obs.action_id = request.action_id;
                obs.name = runtime::RuntimeActionName::travel_to;
                obs.traveled = true;
                obs.destination = request.target_name;
                moved.order = std::move(obs);
                return moved;
            }
            return {Status::rejected, "the game cannot start travel for this NPC now (combat, scene, location or menu)"};
        }
        pending_dialogue_travel = PendingDialogueTravel{request.action_id, started->ticket, request.cancellation};
        return {Status::unavailable, "travel_to queued via FlatNpcTravel; awaiting script result", {}, {}, true};
#endif
    }
    case runtime::RuntimeActionName::come_closer:
    case runtime::RuntimeActionName::surrender:
    case runtime::RuntimeActionName::return_home:
    case runtime::RuntimeActionName::sleep:
    case runtime::RuntimeActionName::make_follower:
    case runtime::RuntimeActionName::pickup_item:
    case runtime::RuntimeActionName::take_held_item:
    case runtime::RuntimeActionName::go_to_place:
    case runtime::RuntimeActionName::move_to:
#if defined(SYNTH_WITH_F4SEVR)
        return VrNpcAction::apply(*actor, request);
#else
        return FlatNpcAction::apply(*actor, request);
#endif
    case runtime::RuntimeActionName::send_to_settlement:
#if defined(SYNTH_WITH_F4SEVR)
        return {runtime::RuntimeActionStatus::unsupported_runtime, "Send To Settlement requires the flat adapter"};
#else
        return FlatNpcAction::apply(*actor, request);
#endif
    case runtime::RuntimeActionName::interact_recipe:
#if defined(SYNTH_WITH_F4SEVR)
        return {runtime::RuntimeActionStatus::unsupported_runtime, "Interact Recipe requires the flat adapter"};
#else
    {
        if (request.recipe_steps.empty() || request.recipe_steps.size() > 5) {
            return {runtime::RuntimeActionStatus::rejected, "Interact Recipe requires 1 to 5 steps"};
        }
        for (std::size_t idx = 0; idx < request.recipe_steps.size(); ++idx) {
            const auto& step = request.recipe_steps[idx];
            const auto* spec = runtime::find_interact_effect(step.effect);
            if (!spec || !runtime::valid_interact_value(*spec, static_cast<double>(step.value)) ||
                !runtime::valid_interact_duration(*spec, step.duration) ||
                !runtime::valid_interact_direction(*spec, step.direction) ||
                !runtime::valid_interact_axis(*spec, step.axis) ||
                std::ranges::any_of(step.needs, [idx](std::size_t dep) { return dep >= idx; })) {
                return {runtime::RuntimeActionStatus::rejected, "Interact Recipe step failed validation"};
            }
        }
        return FlatInteractRecipe::apply(*actor, request);
    }
#endif
    case runtime::RuntimeActionName::sheathe_weapon:
        if (actor->IsDead(false) || actor->IsDisabled()) {
            return {runtime::RuntimeActionStatus::rejected,
                    "actor cannot sheathe a weapon in the current state"};
        }
        if (!actor->GetWeaponMagicDrawn()) {
            return {runtime::RuntimeActionStatus::succeeded,
                    "weapon is already sheathed"};
        }
        (void)actor->SetWeaponMagicDrawn(false);
        if (!actor->GetWeaponMagicDrawn()) {
            return {runtime::RuntimeActionStatus::succeeded,
                    "weapon sheathed and runtime state verified"};
        }
        return {runtime::RuntimeActionStatus::rejected,
                "Fallout 4 did not confirm the sheathed weapon state"};
    }
    return {runtime::RuntimeActionStatus::unsupported_runtime,
            "action is not implemented by this Fallout runtime"};
}

}  // namespace synth::adapters::commonlib
