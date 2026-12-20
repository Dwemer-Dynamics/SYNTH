// Validate VR mappings and confirm each equipment change against the live stack.
#include "fallout/vr/VrEquipment.h"

#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"

#include <tuple>

namespace synth::adapters::commonlib {

// The VR SDK resolves the first RelocationID argument. Check the loaded library before
// invoking any equipment relocation, since an absent mapping can terminate the game.
bool vr_equipment_ready{};
void check_vr_equipment_support() {
    const REL::Offset2ID mappings{};
    // Manager, equip, unequip, object instance, display name and instance data.
    constexpr std::uint64_t required[]{1174340, 988029, 1292493, 1095748, 277641, 491493};
    vr_equipment_ready = std::ranges::all_of(required, [&](auto id) {
        return std::ranges::any_of(mappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; });
    });
}

// Only index zero of a single, unambiguous stack is eligible. Retain its native
// identity through construction and check it again before releasing the game call.
struct VrEquipmentStack final {
    RE::BSTSmartPointer<RE::BGSInventoryItem::Stack> stack;
    RE::BSTSmartPointer<RE::ExtraDataList> extra;
    RE::BSTSmartPointer<RE::TBO_InstanceData> instance;
};

[[nodiscard]] static std::optional<VrEquipmentStack> vr_equipment_stack(
    RE::Actor& actor, RE::TESBoundObject& object, bool worn) {
    if (!actor.inventoryList) return {};
    VrEquipmentStack result;
    {
        const TryReadLock lock{actor.inventoryList->rwLock};
        if (!lock.owns_lock()) return {};
        std::size_t inspected{};
        for (const auto& entry : actor.inventoryList->data) {
            if (++inspected > maximum_inventory_entries) return {};
            if (entry.object != &object) continue;
            const auto& stack = entry.stackData;
            using Flag = RE::BGSInventoryItem::Stack::Flag;
            if (result.stack || !stack || stack->nextStack || stack->GetCount() != 1 ||
                stack->IsEquipped() != worn || stack->flags.any(Flag::kEquipStateLocked) ||
                stack->flags.any(Flag::kTemporary)) return {};
            result.stack = stack;
            result.extra = stack->extra;
        }
    }
    if (!result.stack) return {};
    if (result.extra) {
        const TryReadLock lock{result.extra->extraRWLock};
        if (!lock.owns_lock()) return {};
        const auto& data = result.extra->extraData;
        if (data.HasType(RE::ExtraAliasInstanceArray::TYPE)) return {};
        if (data.HasType(RE::ExtraInstanceData::TYPE)) {
            const auto* instance = static_cast<const RE::ExtraInstanceData*>(data.GetByType(RE::ExtraInstanceData::TYPE));
            if (!instance || instance->base != &object || !instance->data) return {};
            result.instance = instance->data;
        }
    }
    return result;
}

[[nodiscard]] runtime::RuntimeActionResult apply_vr_equipment(
    RE::Actor& actor, const runtime::RuntimeActionRequest& request) {
    using Status = runtime::RuntimeActionStatus;
    using Name = runtime::RuntimeActionName;
    const bool equip = request.name == Name::equip_item;
    if (!vr_equipment_ready || (!equip && request.name != Name::unequip_item))
        return {Status::unsupported_runtime, "VR inventory operation unavailable"};
    if (!request.item || !request.item->valid() || request.item->count != 1 || request.amount != 1 ||
        request.recipient || request.action_id.empty() || request.action_id.size() > 128)
        return {Status::rejected, "VR equipment needs one observed item and its action owner"};

    if (request.worn_batch && (equip || !request.item->equipped || request.item->form_type != 0x1D))
        return {Status::rejected, "VR gear removal requires worn armor"};

    const auto epoch = save_context_store.lifetime();
    const auto current = [&] {
        if (request.cancellation.is_cancelled() || epoch != save_context_store.lifetime() ||
            core::SnapshotClock::now() >= request.deadline || !world_ready_for_capture() ||
            !RE::UI::GetSingleton() || menu_mode_active() || request.actor.playthrough_id != playthrough_id() ||
            RE::TESForm::GetFormByID<RE::Actor>(request.actor.form_id) != &actor) return false;
        auto* player = RE::PlayerCharacter::GetSingleton();
        return player && &actor != player && (!request.worn_batch || !player->IsInCombat()) &&
            actor.GetParentCell() == player->GetParentCell() &&
            origin_plugin(actor) == request.actor.origin_plugin && actor.Get3D() && actor.currentProcess &&
            !actor.IsDeleted() && !actor.IsDisabled() && !actor.IsDead(false) && !actor.IsInCombat() &&
            !actor.lifeState && !actor.knockState && !actor.inSyncAnim &&
            actor.DoGetSitSleepState() == RE::SIT_SLEEP_STATE::kNormal &&
            !(actor.niFlags.flags & static_cast<std::uint32_t>(RE::Actor::BOOL_FLAGS::kScenePackage));
    };
    if (!current()) return {Status::unavailable, "VR equipment actor or turn is unavailable"};
    const auto& item = *request.item;
    auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(item.form_id);
    if (!object || origin_plugin(*object) != item.origin_plugin ||
        !(object->Is(RE::ENUM_FORM_ID::kWEAP) || object->Is(RE::ENUM_FORM_ID::kARMO)) ||
        static_cast<std::uint16_t>(object->GetFormType()) != item.form_type)
        return {Status::rejected, "VR equipment base form changed"};
    const auto exact = [&](const auto& rows, bool worn) {
        const auto match = std::ranges::find(rows, item.form_id, &core::InventoryItemSnapshot::form_id);
        return match != rows.end() && match->origin_plugin == item.origin_plugin && match->form_type == item.form_type &&
            match->display_name == item.display_name && match->count == 1 && match->equipped == worn &&
            std::ranges::count(rows, item.form_id, &core::InventoryItemSnapshot::form_id) == 1;
    };
    const auto selected = vr_equipment_stack(actor, *object, item.equipped);
    if (!selected || (!equip && !item.equipped)) return {Status::rejected, "VR equipment stack unavailable"};
    auto [rows, quality] = inventory_snapshot(actor);
    if (quality != "complete" || !exact(rows, item.equipped) || !current())
        return {Status::unavailable, "VR equipment could not verify the original inventory"};
    bool accepted = true;
    if (item.equipped != equip) {
        auto* manager = RE::ActorEquipManager::GetSingleton();
        if (!manager) return {Status::unavailable, "VR equipment manager unavailable"};
        // Never put an embedded base instance into an owning smart pointer.
        RE::BGSObjectInstance instance{object, selected->instance.get()};
        if (!current()) return {Status::unavailable, "VR equipment owner changed"};
        const auto live = vr_equipment_stack(actor, *object, item.equipped);
        if (!live || live->stack.get() != selected->stack.get() || live->extra.get() != selected->extra.get() ||
            live->instance.get() != selected->instance.get() || !current())
            return {Status::unavailable, "VR equipment stack changed"};
        accepted = equip
            ? manager->EquipObject(&actor, instance, 0, 1, nullptr, false, false, true, true, false)
            : manager->UnequipObject(&actor, &instance, 1, nullptr, 0, false, false, true, true, nullptr);
        if (!current()) return {Status::failed, "VR equipment owner changed during execution"};
        std::tie(rows, quality) = inventory_snapshot(actor);
    }
    runtime::RuntimeActionResult result{Status::failed, "VR equipment outcome unconfirmed"};
    if (!current()) return result;
    const auto verified = vr_equipment_stack(actor, *object, equip);
    if (!current()) return result;
    if (accepted && verified && verified->stack.get() == selected->stack.get() &&
        (!request.worn_batch || verified->extra.get() == selected->extra.get()) &&
        verified->instance.get() == selected->instance.get() && quality == "complete" && exact(rows, equip))
        result = {Status::succeeded, "VR equipment state and count verified"};
    result.inventory.emplace(runtime::RuntimeInventoryObservation{
        request.cancellation.generation(), request.actor, std::move(rows), std::move(quality), request.action_id});
    return result;
}

}  // namespace synth::adapters::commonlib
