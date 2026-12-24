// Flat Fallout 4 CommonLibF4 implementation for Background Life combat encounters and plain-stack loot.
// Strictly excluded from SYNTHVR (SYNTH_WITH_F4SEVR). See FlatBglEncounters.h.

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/flat/FlatBglEncounters.h"

#include "fallout/commonlib_capture.hpp"

#include <RE/A/ACTOR_VALUE_MODIFIER.h>
#include <RE/A/Actor.h>
#include <RE/A/ActorValue.h>
#include <RE/B/BGSInventoryItem.h>
#include <RE/B/BGSInventoryList.h>
#include <RE/E/ENUM_FORM_ID.h>
#include <RE/E/EXTRA_DATA_TYPE.h>
#include <RE/E/ExtraDataList.h>
#include <RE/I/ITEM_REMOVE_REASON.h>
#include <RE/T/TESBoundObject.h>
#include <RE/T/TESDataHandler.h>
#include <RE/T/TESFile.h>
#include <RE/T/TESForm.h>
#include <RE/T/TESFullName.h>
#include <RE/T/TESNPC.h>
#include <RE/T/TESObjectCELL.h>
#include <RE/T/TESObjectREFR.h>

#include <climits>
#include <cmath>
#include <cstring>
#include <exception>

namespace synth {

namespace {

namespace commonlib = adapters::commonlib;
namespace enc = bgl_encounters;

[[nodiscard]] std::uint32_t local_form_id_of(const RE::TESForm& form, const RE::TESFile& file) noexcept {
    const auto id = form.GetFormID();
    return file.IsLight() ? (id & 0x00000FFFU) : (id & 0x00FFFFFFU);
}

// Resolve a stable form strictly in both directions, rejecting runtime 0xFF...... forms,
// deleted forms, ESL local-id overflows, and plugin mismatches.
[[nodiscard]] RE::TESForm* resolve_stable_form(std::string_view plugin, std::uint32_t local_id) noexcept {
    if (plugin.empty() || local_id == 0 || local_id > 0x00FFFFFFU) return nullptr;
    auto* data = RE::TESDataHandler::GetSingleton();
    if (!data) return nullptr;
    const auto* mod = data->LookupModByName(plugin);
    if (!mod || !mod->IsActive()) return nullptr;
    if (mod->IsLight() && local_id > 0x00000FFFU) return nullptr;
    auto* form = data->LookupForm(local_id, plugin);
    if (!form || form->IsDeleted() || form->IsCreated()) return nullptr;
    const auto* owner = form->GetFile(0);
    if (!owner || !enc::same_plugin(owner->GetFilename(), plugin)) return nullptr;
    if (local_form_id_of(*form, *owner) != local_id) return nullptr;
    return form;
}

// Inspect one stack's ExtraDataList under a non-blocking TryReadLock.
struct StackExtraCheck final {
    bool locked{};
    bool has_non_count_extra{};
    bool quest_object{};
};

[[nodiscard]] StackExtraCheck inspect_stack_extra(const RE::BSTSmartPointer<RE::ExtraDataList>& extra) noexcept {
    if (!extra) return {true, false, false};
    const commonlib::TryReadLock lock{extra->extraRWLock};
    if (!lock.owns_lock()) return {false, true, false};

    static_assert(std::is_standard_layout_v<RE::BaseExtraList> &&
                  std::is_trivially_copyable_v<RE::BaseExtraList>);
    static_assert(sizeof(RE::BaseExtraList) == 3 * sizeof(void*));
    RE::BSExtraData* entry{};
    std::memcpy(&entry, &extra->extraData, sizeof(entry));

    bool non_count = false;
    bool quest = extra->extraData.HasType(RE::EXTRA_DATA_TYPE::kAliasInstanceArray) ||
                 extra->extraData.HasType(RE::EXTRA_DATA_TYPE::kFromAlias);
    std::size_t inspected = 0;
    for (; entry != nullptr && inspected < commonlib::maximum_extra_data_entries;
         entry = entry->next, ++inspected) {
        const auto type = entry->GetExtraType();
        if (type == RE::EXTRA_DATA_TYPE::kAliasInstanceArray || type == RE::EXTRA_DATA_TYPE::kFromAlias) {
            quest = true;
        }
        if (type != RE::EXTRA_DATA_TYPE::kCount) {
            non_count = true;
        }
    }
    if (entry != nullptr) {
        non_count = true;
    }
    return {true, non_count, quest};
}

class FalloutEncounterWorld final : public enc::WorldAdapter {
public:
    [[nodiscard]] std::optional<std::string> current_playthrough() override {
        if (!commonlib::world_ready_for_capture()) return std::nullopt;
        try {
            return commonlib::playthrough_id();
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    [[nodiscard]] std::optional<std::int64_t> current_gamets() override {
        const auto ticks = commonlib::game_time_ticks();
        if (ticks == 0 || ticks > 9'007'199'254'740'991ULL) return std::nullopt;
        return static_cast<std::int64_t>(ticks);
    }

    [[nodiscard]] std::optional<enc::ResolvedActor> resolve_participant(const enc::ActorRef& ref) override {
        auto* form = resolve_stable_form(ref.plugin, ref.local_id);
        auto* actor = form ? form->As<RE::Actor>() : nullptr;
        if (!actor) return std::nullopt;
        auto* base = actor->GetNPC();

        bool has_alias = false;
        if (actor->extraList) {
            const commonlib::TryReadLock lock{actor->extraList->extraRWLock};
            if (!lock.owns_lock()) return std::nullopt;
            has_alias = actor->extraList->extraData.HasType(RE::EXTRA_DATA_TYPE::kAliasInstanceArray);
        }

        const enc::ActorEligibilityTraits traits{
            .has_base = base != nullptr,
            .enrolled_in_bgl = true,  // Server-owned BGL roster; only enrolled actors are dispatched on authenticated RPC.
            .is_player = actor->IsPlayerRef(),
            .is_child = actor->IsChild(),
            .is_disabled = actor->IsDisabled(),
            .is_deleted = actor->IsDeleted(),
            .has_3d = actor->Get3D() != nullptr,
            .has_parent_cell = actor->GetParentCell() != nullptr,
            .is_in_combat = actor->IsInCombat(),
            .has_current_scene = actor->GetCurrentScene() != nullptr,
            .is_player_teammate = (actor->niFlags.flags & (1U << 26)) != 0,
            .is_commanded = actor->boolFlags.all(RE::Actor::BOOL_FLAGS::kIsCommandedActor),
            .actor_essential = actor->boolFlags.all(RE::Actor::BOOL_FLAGS::kEssential),
            .actor_protected = actor->boolFlags.all(RE::Actor::BOOL_FLAGS::kProtected),
            .base_essential = base != nullptr && base->IsEssential(),
            .base_protected = base != nullptr && base->IsProtected(),
            .has_alias_instance_array = has_alias,
        };
        if (!enc::is_eligible_participant(traits)) return std::nullopt;

        return enc::ResolvedActor{
            .form_id = actor->GetFormID(),
            .is_dead = actor->IsDead(false),
            .level = static_cast<int>(actor->GetLevel()),
        };
    }

    [[nodiscard]] std::optional<enc::ResolvedItem> resolve_item(const enc::ItemRef& ref) override {
        auto* form = resolve_stable_form(ref.plugin, ref.local_id);
        auto* item = form ? form->As<RE::TESBoundObject>() : nullptr;
        if (!item) return std::nullopt;
        return enc::ResolvedItem{.form_id = item->GetFormID()};
    }

    [[nodiscard]] bool are_nearby(std::uint32_t first_form_id, std::uint32_t second_form_id) override {
        auto* first = RE::TESForm::GetFormByID<RE::Actor>(first_form_id);
        auto* second = RE::TESForm::GetFormByID<RE::Actor>(second_form_id);
        if (!first || !second) return false;
        const auto* c1 = first->GetParentCell();
        const auto* c2 = second->GetParentCell();
        if (!c1 || !c2) return false;
        const bool same_cell = c1 == c2;
        const bool same_world = !c1->IsInterior() && !c2->IsInterior() &&
                                c1->worldSpace != nullptr && c1->worldSpace == c2->worldSpace;
        const auto dist = distance_between(first_form_id, second_form_id);
        return dist && enc::are_nearby_coords(same_cell, same_world, *dist);
    }

    [[nodiscard]] std::optional<float> distance_between(std::uint32_t first_form_id, std::uint32_t second_form_id) override {
        auto* first = RE::TESForm::GetFormByID<RE::Actor>(first_form_id);
        auto* second = RE::TESForm::GetFormByID<RE::Actor>(second_form_id);
        if (!first || !second) return std::nullopt;
        const auto p1 = first->GetPosition();
        const auto p2 = second->GetPosition();
        const float dx = p1.x - p2.x;
        const float dy = p1.y - p2.y;
        const float dz = p1.z - p2.z;
        const float dist = std::sqrt(dx * dx + dy * dy + dz * dz);
        if (!std::isfinite(dist)) return std::nullopt;
        return dist;
    }

    [[nodiscard]] std::optional<enc::ActorHealth> read_health(std::uint32_t actor_form_id) override {
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(actor_form_id);
        const auto* av = RE::ActorValue::GetSingleton();
        if (!actor || !av || !av->health) return std::nullopt;
        const float current = actor->GetActorValue(*av->health);
        const float maximum = actor->GetPermanentActorValue(*av->health);
        if (!std::isfinite(current) || !std::isfinite(maximum)) return std::nullopt;
        return enc::ActorHealth{.current = current, .maximum = maximum};
    }

    [[nodiscard]] bool is_dead(std::uint32_t actor_form_id) override {
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(actor_form_id);
        return actor != nullptr && actor->IsDead(false);
    }

    [[nodiscard]] enc::InventoryScan scan_inventory(std::uint32_t actor_form_id) override {
        enc::InventoryScan scan;
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(actor_form_id);
        if (!actor || !actor->inventoryList) {
            scan.truncated = true;
            return scan;
        }
        const commonlib::TryReadLock inv_lock{actor->inventoryList->rwLock};
        if (!inv_lock.owns_lock()) {
            scan.truncated = true;
            return scan;
        }

        std::size_t inspected_entries = 0;
        for (const auto& item : actor->inventoryList->data) {
            if (inspected_entries++ >= commonlib::maximum_inventory_entries) {
                scan.truncated = true;
                break;
            }
            auto* object = item.object;
            if (!object || !item.stackData) continue;

            const auto form_id = object->GetFormID();
            const auto* owner = object->GetFile(0);

            int total_count = 0;
            bool overflow = false;
            bool any_equipped = false;
            bool any_quest = false;
            bool any_non_count_extra = false;
            std::size_t stacks = 0;
            auto stack = item.stackData;
            for (; stack != nullptr && stacks < 64; stack = stack->nextStack, ++stacks) {
                const auto c = stack->GetCount();
                if (c == 0) continue;
                if (c > static_cast<std::uint32_t>(INT_MAX - total_count)) {
                    overflow = true;
                    break;
                }
                total_count += static_cast<int>(c);
                if (stack->IsEquipped()) any_equipped = true;
                const auto extra = inspect_stack_extra(stack->extra);
                if (!extra.locked || extra.has_non_count_extra) any_non_count_extra = true;
                if (extra.quest_object) any_quest = true;
            }
            if (stack != nullptr || overflow) {
                scan.truncated = true;
                continue;
            }
            if (total_count <= 0) continue;

            if (form_id == enc::CAPS_FORM_ID) {
                if (total_count <= INT_MAX - scan.caps) scan.caps += total_count;
                else scan.caps = INT_MAX;
                continue;
            }

            if (!owner || object->IsCreated()) {
                scan.truncated = true;
                continue;
            }

            const enc::PlainStackTraits traits{
                .playable = object->GetPlayable(nullptr),
                .deleted = object->IsDeleted(),
                .form_id = form_id,
                .is_key = object->Is(RE::ENUM_FORM_ID::kKEYM),
                .is_leveled_item = object->Is(RE::ENUM_FORM_ID::kLVLI),
                .equipped = any_equipped,
                .quest_object = any_quest,
                .has_non_count_extra = any_non_count_extra,
            };
            const bool plain_ok = enc::is_plain_lootable_stack(traits);
            const auto name_sv = RE::TESFullName::GetFullName(*object);
            scan.items.push_back(enc::ScannedItem{
                .form_id = form_id,
                .local_id = local_form_id_of(*object, *owner),
                .plugin = std::string{owner->GetFilename()},
                .name = std::string{name_sv},
                .count = total_count,
                .equipped = any_equipped,
                .quest_item = any_quest,
                .plain_eligible = plain_ok,
            });
        }
        return scan;
    }

    void kill_actor(std::uint32_t actor_form_id, float damage) override {
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(actor_form_id);
        if (!actor) return;
        actor->KillImpl(nullptr, damage, true, false);
    }

    void damage_actor(std::uint32_t actor_form_id, float delta) override {
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(actor_form_id);
        const auto* av = RE::ActorValue::GetSingleton();
        if (!actor || !av || !av->health || !std::isfinite(delta)) return;
        actor->ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, *av->health, delta);
    }

    [[nodiscard]] int count_plain_item(std::uint32_t actor_form_id, std::uint32_t item_form_id) override {
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(actor_form_id);
        auto* target = RE::TESForm::GetFormByID<RE::TESBoundObject>(item_form_id);
        if (!actor || !target || !actor->inventoryList) return -1;
        const commonlib::TryReadLock inv_lock{actor->inventoryList->rwLock};
        if (!inv_lock.owns_lock()) return -1;

        for (const auto& item : actor->inventoryList->data) {
            if (item.object != target) continue;
            int total = 0;
            bool any_equipped = false;
            bool any_quest = false;
            bool any_non_count_extra = false;
            std::size_t stacks = 0;
            auto stack = item.stackData;
            for (; stack != nullptr && stacks < 64; stack = stack->nextStack, ++stacks) {
                const auto c = stack->GetCount();
                if (c == 0) continue;
                if (c > static_cast<std::uint32_t>(INT_MAX - total)) return -1;
                total += static_cast<int>(c);
                if (stack->IsEquipped()) any_equipped = true;
                const auto extra = inspect_stack_extra(stack->extra);
                if (!extra.locked || extra.has_non_count_extra) any_non_count_extra = true;
                if (extra.quest_object) any_quest = true;
            }
            if (stack != nullptr) return -1;
            if (total == 0) return 0;
            const enc::PlainStackTraits traits{
                .playable = target->GetPlayable(nullptr),
                .deleted = target->IsDeleted(),
                .form_id = target->GetFormID(),
                .is_key = target->Is(RE::ENUM_FORM_ID::kKEYM),
                .is_leveled_item = target->Is(RE::ENUM_FORM_ID::kLVLI),
                .equipped = any_equipped,
                .quest_object = any_quest,
                .has_non_count_extra = any_non_count_extra,
            };
            return enc::is_plain_lootable_stack(traits) ? total : -1;
        }
        return 0;
    }

    void transfer_item(std::uint32_t source_form_id, std::uint32_t recipient_form_id,
                       std::uint32_t item_form_id, int count) override {
        auto* source = RE::TESForm::GetFormByID<RE::Actor>(source_form_id);
        auto* recipient = RE::TESForm::GetFormByID<RE::Actor>(recipient_form_id);
        auto* item = RE::TESForm::GetFormByID<RE::TESBoundObject>(item_form_id);
        if (!source || !recipient || !item || count < 1) return;
        RE::TESObjectREFR::RemoveItemData data{item, static_cast<std::int32_t>(count)};
        data.reason = RE::ITEM_REMOVE_REASON::kStoreContainer;
        data.otherContainer = recipient;
        static_cast<void>(source->RemoveItem(data));
    }
};

enc::EncounterEngine& encounter_engine() {
    static enc::EncounterEngine instance;
    return instance;
}

}  // namespace

enc::Outcome FlatBglEncounters::handle(std::string_view method, const json::Value& params) {
    FalloutEncounterWorld world;
    const auto outcome = encounter_engine().handle(method, params, world);
    if (outcome.ok) {
        const auto* status = outcome.result.find("status");
        const auto* op = outcome.result.find("operation_id");
        if (op && op->is_string() && status && status->is_string()) {
            REX::INFO("SYNTH bgl_encounter method={} operation={} status={}",
                      method, op->as_string(), status->as_string());
        }
    }
    return outcome;
}

void FlatBglEncounters::reset() noexcept {
    encounter_engine().reset();
}

}  // namespace synth

#endif  // !defined(SYNTH_WITH_F4SEVR)
