#if !defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)
#error "Interact inventory inspection is flat only"
#endif

#include "fallout/flat/FlatInteractInspection.h"
#include "fallout/flat/flat_fallout_runtime.hpp"
#include "fallout/commonlib_capture.hpp"
#include <RE/M/Main.h>

namespace synth::adapters::commonlib {

// A player-controlled exchange never acquires a pause or reads a selected stack.
std::uint64_t FlatInteractInspection::exchangeLifetime(std::string_view playthrough) {
    const auto lifetime = save_context_store.lifetime();
    const auto* ui = RE::UI::GetSingleton();
    const auto* main = RE::Main::GetSingleton();
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    if (REX::FModule::GetExecutingModule().GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) return 0;
    if (!ui || ui->menuMode || ui->freezeFramePause || !main || main->inMenuMode || main->freezeTime ||
        main->freezeNextFrame || !manager || !manager->currentPlayerID ||
        save_context_store.playthrough_id() != playthrough || save_context_store.lifetime() != lifetime) return 0;
    return lifetime;
}

FlatInteractInspection::Bridge::InteractEvidence FlatInteractInspection::inspect(
    const FlatFalloutRuntime& argRuntime, const core::RuntimeSnapshot& argNow,
    const Bridge::Actor& argTarget, std::span<const core::InventoryItemSnapshot> argRows) {
    if (!argRuntime.current_native_capture(argNow)) return {};
    const auto deadline = core::SnapshotClock::now() + std::chrono::milliseconds{2};
    if (REX::FModule::GetExecutingModule().GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack() ||
        argRows.empty() || argRows.size() > maximum_inventory_items) return {};
    // Reject visible interruptions on either side of the read. Clear samples cannot prove a simulation step.
    const auto lifetime = save_context_store.lifetime();
    const auto available = [&] {
        const auto* ui = RE::UI::GetSingleton();
        const auto* main = RE::Main::GetSingleton();
        const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
        return ui && !ui->menuMode && !ui->freezeFramePause && main && !main->inMenuMode &&
               !main->freezeTime && !main->freezeNextFrame && manager && manager->currentPlayerID &&
               lifetime && save_context_store.playthrough_id() == argNow.player().playthrough_id() &&
               save_context_store.lifetime() == lifetime;
    };
    if (!available()) return {};
    auto* player = RE::PlayerCharacter::GetSingleton();
    RE::NiPointer<RE::Actor> actor{RE::TESForm::GetFormByID<RE::Actor>(argTarget.form)};
    if (!player || !actor || player == actor.get() || player->GetFormID() != argNow.player().form_id() ||
        !player->GetParentCell() || actor->GetParentCell() != player->GetParentCell()) return {};
    for (auto* participant : {static_cast<RE::Actor*>(player), actor.get()}) {
        if (participant->IsDeleted() || participant->IsDisabled() || participant->IsDead(false) ||
            participant->IsInCombat() || !participant->Get3D() || !participant->currentProcess ||
            !participant->inventoryList) return {};
    }
    auto* npc = actor->GetNPC();
    auto* donor = player->GetNPC();
    if (!npc || npc->GetFormID() != argTarget.base || origin_plugin(*npc) != argTarget.base_plugin ||
        origin_plugin(*actor) != argTarget.plugin || !donor || donor->GetFormID() != argNow.player().base_form_id() ||
        origin_plugin(*donor) != argNow.player().base_origin_plugin()) return {};

    // Only one native entry with one stack can match. Index zero is positional, never an identity.
    std::map<std::uint32_t, const core::InventoryItemSnapshot*> wanted;
    for (const auto& row : argRows) if (!wanted.emplace(row.form_id, &row).second) return {};
    struct Candidate final {
        RE::BGSInventoryItem item;
        RE::BSTSmartPointer<RE::ExtraDataList> extra;
        const core::InventoryItemSnapshot* row;
    };
    std::vector<Candidate> entries;
    entries.reserve(argRows.size());
    using Flag = RE::BGSInventoryItem::Stack::Flag;
    {
        const auto limit = core::SnapshotClock::now() + std::chrono::microseconds{500};
        const TryReadLock lock{player->inventoryList->rwLock};
        if (!lock.owns_lock()) return {};
        std::size_t inspected{};
        for (const auto& entry : player->inventoryList->data) {
            if (!entry.object || !entry.stackData || ++inspected > maximum_inventory_entries ||
                core::SnapshotClock::now() >= limit) return {};
            auto found = wanted.find(entry.object->GetFormID());
            if (found == wanted.end()) continue;
            const auto* row = std::exchange(found->second, nullptr);
            if (!row) return {};
            const auto& stack = *entry.stackData;
            if (stack.nextStack || !stack.extra || stack.GetCount() != row->count ||
                stack.flags.any(Flag::kSlotMask, Flag::kEquipStateLocked, Flag::kInvShouldEquip, Flag::kTemporary))
                continue;
            entries.push_back({entry, stack.extra, row});
        }
    }

    Bridge::InteractEvidence result;
    using Type = RE::EXTRA_DATA_TYPE;
    for (auto& [entry, extra, row] : entries) {
        if (core::SnapshotClock::now() >= deadline) return {};
        auto& object = *entry.object;
        if (origin_plugin(object) != row->origin_plugin ||
            static_cast<std::uint16_t>(object.GetFormType()) != row->form_type) continue;

        // Admit only a lone unique ID. Reject ownership overrides, aliases, locks, instance
        // modifiers and unknown extras. Absence of an override cannot establish legal title.
        Bridge::InteractStack key{};
        {
            const TryReadLock lock{extra->extraRWLock};
            if (!lock.owns_lock()) return {};
            const auto& data = extra->extraData;
            if (!data.HasType(Type::kUniqueID) || data.HasType(Type::kAliasInstanceArray) ||
                data.HasType(Type::kOwnership) || data.HasType(Type::kLock) || data.HasType(Type::kLockList)) continue;
            // Same pinned BaseExtraList head layout as inventory_metadata. Avoid an unbounded list walk.
            const RE::BSExtraData* head{};
            std::memcpy(&head, &data, sizeof(head));
            if (!head || head->next || head->GetExtraType() != RE::ExtraUniqueID::TYPE) continue;
            const auto* id = static_cast<const RE::ExtraUniqueID*>(head);
            if (!id->baseID || !id->uniqueID) continue;
            key = {id->baseID, id->uniqueID, lifetime};
        }
        const auto metadata = inventory_metadata(object, extra);
        const auto* instance = object.GetBaseInstanceData();
        if (!metadata || metadata->instance || metadata->name != row->display_name ||
            !object.GetPlayable(instance) || entry.IsQuestObject(0)) continue;
        const auto stats = inventory_statistics(object, instance);
        if (!stats || stats->weight != row->weight || stats->value != row->value) continue;
        result.emplace(row->form_id, key);
    }
    if (!available() || !argRuntime.current_native_capture(argNow) || core::SnapshotClock::now() >= deadline) return {};
    return result;
}

}  // namespace synth::adapters::commonlib
