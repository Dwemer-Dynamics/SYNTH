#pragma once

#include "core/power_armor_detail.hpp"
#include "fallout/commonlib_capture.hpp"
#include "protocol/v1_codec.hpp"

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <cstring>
#include <optional>
#include <string>
#include <vector>

// Live player Power Armor telemetry reader (context.power_armor_detail.v1).
// Shared by Flat (CommonLibF4) and VR (CommonLibF4VR): every struct layout and offset used below is
// static_assert-verified identical across both pinned SDKs with zero PrismaUI / Flat-only dependencies.
namespace synth::adapters::commonlib {

class PowerArmorDetailScan final {
public:
    static constexpr auto refresh_interval = std::chrono::seconds{3};

    // Compile-time ABI parity checks verified on both Flat (CommonLibF4) and VR (CommonLibF4VR).
    static_assert(offsetof(RE::ActorValue, powerArmorBattery) == 0x190);
    static_assert(sizeof(RE::TESObjectARMO) == 0x2E0);
    static_assert(sizeof(RE::BGSBipedObjectForm) == 0x10);
    static_assert(sizeof(RE::BGSInventoryItem) == 0x10);
    static_assert(sizeof(RE::BGSInventoryItem::Stack) == 0x28);
    static_assert(sizeof(RE::ExtraDataList) == 0x28);
    static_assert(sizeof(RE::BaseExtraList) == 0x18);
    static_assert(sizeof(RE::ExtraHealth) == 0x20);
    static_assert(offsetof(RE::ExtraHealth, health) == 0x18);
    static_assert(sizeof(RE::BGSObjectInstanceExtra) == 0x28);
    static_assert(offsetof(RE::BGSObjectInstanceExtra, values) == 0x18);
    static_assert(sizeof(RE::BGSMod::ObjectIndexData) == 0x8);

    // Game thread: inspect the player's equipped Power Armor plates, durability, paint OMODs,
    // active Fusion Core charge, and spare carried Fusion Cores when power_armor_detail is granted.
    static void refresh(const core::RuntimeSnapshot& snapshot, core::SnapshotClock::time_point now) {
        if (!world_ready_for_capture() || menu_mode_active()) return;
        const auto lifetime = save_context_store.lifetime();
        if (lifetime == 0) return;
        const auto& pid = snapshot.player().playthrough_id();
        if (pid.empty()) return;

        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || player->IsDeleted() || player->IsDisabled()) return;

        if (!RE::PowerArmor::ActorInPowerArmor(*player)) {
            cache_.clear();
            return;
        }

        if (cache_.is_fresh(pid, lifetime, now, refresh_interval)) return;

        bool source_partial = false;
        std::optional<double> fusion_core_percent;
        if (const auto* av = RE::ActorValue::GetSingleton(); av && av->powerArmorBattery) {
            const auto charge = static_cast<double>(player->GetActorValue(*av->powerArmorBattery));
            if (std::isfinite(charge) && charge >= 0.0) {
                fusion_core_percent = std::clamp(charge, 0.0, 100.0);
            } else {
                source_partial = true;
            }
        } else {
            source_partial = true;
        }

        struct EquippedCopy final {
            RE::BGSInventoryItem item;
            RE::BSTSmartPointer<RE::ExtraDataList> extra;
        };
        std::vector<EquippedCopy> equipped_armor;
        equipped_armor.reserve(16);
        std::optional<std::uint32_t> fusion_cores_carried;

        if (player->inventoryList != nullptr) {
            const TryReadLock lock{player->inventoryList->rwLock};
            if (lock.owns_lock()) {
                std::uint64_t core_total{};
                std::size_t inspected{};
                for (const auto& entry : player->inventoryList->data) {
                    if (inspected++ >= maximum_inventory_entries) {
                        source_partial = true;
                        break;
                    }
                    if (!entry.object || !entry.stackData) continue;

                    const auto form_id = entry.object->GetFormID();
                    if (form_id == core::PowerArmorDetailLimits::fusion_core_form_id &&
                        core::ascii_contains_icase(origin_plugin(*entry.object), "fallout4.esm")) {
                        std::size_t stacks{};
                        for (auto stack = entry.stackData; stack != nullptr && stacks < 64;
                             stack = stack->nextStack, ++stacks) {
                            core_total += stack->GetCount();
                        }
                        continue;
                    }

                    if (!entry.object->Is(RE::ENUM_FORM_ID::kARMO)) continue;
                    std::size_t stacks{};
                    for (auto stack = entry.stackData; stack != nullptr && stacks < 64;
                         stack = stack->nextStack, ++stacks) {
                        if (!stack->IsEquipped() || stack->GetCount() == 0) continue;
                        if (equipped_armor.size() >= 32) {
                            source_partial = true;
                            break;
                        }
                        auto copy = entry;
                        copy.stackData = stack;
                        equipped_armor.push_back(EquippedCopy{std::move(copy), stack->extra});
                    }
                }
                fusion_cores_carried = static_cast<std::uint32_t>(
                    std::min<std::uint64_t>(core_total, core::PowerArmorDetailLimits::max_fusion_cores));
            } else {
                source_partial = true;
            }
        } else {
            source_partial = true;
        }

        auto* power_keyword = RE::TESForm::GetFormByID<RE::BGSKeyword>(
            core::PowerArmorDetailLimits::armor_type_power_keyword_id);
        std::vector<core::RawPowerArmorPiece> pieces;
        pieces.reserve(6);

        for (auto& copy : equipped_armor) {
            auto* armo = copy.item.object ? copy.item.object->As<RE::TESObjectARMO>() : nullptr;
            if (!armo || armo->IsDeleted()) continue;
            const auto form_id = armo->GetFormID();
            auto editor_id = bounded_label(armo->GetFormEditorID());

            const bool is_power_piece = power_keyword != nullptr
                ? static_cast<const RE::BGSKeywordForm*>(armo)->HasKeyword(power_keyword)
                : (core::ascii_contains_icase(editor_id, "power") ||
                   core::ascii_contains_icase(editor_id, "t45") ||
                   core::ascii_contains_icase(editor_id, "t51") ||
                   core::ascii_contains_icase(editor_id, "t60") ||
                   core::ascii_contains_icase(editor_id, "x01"));
            if (!is_power_piece) continue;

            std::string display_name;
#if !defined(SYNTH_WITH_F4SEVR)
            if (auto meta = inventory_metadata(*armo, copy.extra)) {
                display_name = std::move(meta->name);
            } else {
                source_partial = true;
                display_name = bounded_label(std::string{RE::TESFullName::GetFullName(*armo)}.c_str());
            }
#else
            if (vr_inventory_ready) {
                display_name = bounded_label(copy.item.GetDisplayFullName(0));
            } else {
                source_partial = true;
            }
            if (display_name.empty()) {
                display_name = bounded_label(std::string{RE::TESFullName::GetFullName(*armo)}.c_str());
            }
#endif
            if (display_name.empty()) display_name = form_fallback(*armo);

            std::optional<float> health;
            std::vector<std::uint32_t> mod_ids;
            if (copy.extra != nullptr) {
                if (!read_piece_extra(*copy.extra, health, mod_ids)) {
                    source_partial = true;
                }
            }

            std::vector<std::string> mod_labels;
            mod_labels.reserve(mod_ids.size());
            for (const auto mod_id : mod_ids) {
                auto* mod = RE::TESForm::GetFormByID<RE::BGSMod::Attachment::Mod>(mod_id);
                if (!mod || mod->IsDeleted()) continue;
                auto mod_name = bounded_label(std::string{RE::TESFullName::GetFullName(*mod)}.c_str());
                if (!mod_name.empty()) mod_labels.push_back(std::move(mod_name));
                auto mod_edid = bounded_label(mod->GetFormEditorID());
                if (!mod_edid.empty()) mod_labels.push_back(std::move(mod_edid));
            }

            pieces.push_back(core::RawPowerArmorPiece{
                form_id,
                armo->bipedModelData.bipedObjectSlots,
                std::move(display_name),
                std::move(editor_id),
                health,
                std::move(mod_labels)});
        }

        if (save_context_store.lifetime() != lifetime) return;
        auto built = core::build_power_armor_detail(
            pid, pieces, fusion_core_percent, fusion_cores_carried, source_partial);
        cache_.store(std::move(built), lifetime, now);
    }

    // Any thread: return cached Power Armor telemetry ONLY while the player is wearing Power Armor
    // in this playthrough and save lifetime.
    [[nodiscard]] static std::optional<protocol_native::PowerArmorDetail> power_armor_detail(
        const core::RuntimeSnapshot& snapshot) {
        if (!snapshot.player().in_power_armor()) return std::nullopt;
        const auto lifetime = save_context_store.lifetime();
        if (lifetime == 0) return std::nullopt;
        const auto cached = cache_.get_for_playthrough(snapshot.player().playthrough_id(), lifetime);
        if (!cached) return std::nullopt;

        protocol_native::PowerArmorDetail wire;
        wire.observation = cached->observation;
        wire.suit_model = cached->suit_model;
        wire.paint = cached->paint;
        wire.fusion_core_percent = cached->fusion_core_percent;
        wire.fusion_cores_carried = cached->fusion_cores_carried;
        wire.equipped_pieces = cached->equipped_pieces;
        wire.broken_pieces = cached->broken_pieces;
        wire.damaged_pieces = cached->damaged_pieces;
        return wire;
    }

    // Any thread: clear cached telemetry on save load / session invalidation so Save A never leaks into Save B.
    static void clear() {
        cache_.clear();
    }

private:
    // Non-blocking read of ExtraHealth and BGSObjectInstanceExtra under ExtraDataList::extraRWLock.
    // Returns false if the lock is contended or the extra list exceeds the safety cap.
    [[nodiscard]] static bool read_piece_extra(const RE::ExtraDataList& extra,
                                               std::optional<float>& health_out,
                                               std::vector<std::uint32_t>& mod_ids_out) {
        const TryReadLock lock{extra.extraRWLock};
        if (!lock.owns_lock()) return false;

        static_assert(sizeof(RE::BaseExtraList) == 3 * sizeof(void*));
        RE::BSExtraData* entry{};
        std::memcpy(&entry, &extra.extraData, sizeof(entry));

        const RE::ExtraHealth* health_node{};
        const RE::BGSObjectInstanceExtra* mods_node{};
        bool ambiguous_mods{};
        std::size_t inspected{};
        for (; entry != nullptr && inspected < maximum_extra_data_entries; entry = entry->next, ++inspected) {
            const auto type = entry->GetExtraType();
            if (type == RE::ExtraHealth::TYPE) {
                health_node = static_cast<const RE::ExtraHealth*>(entry);
            } else if (type == RE::BGSObjectInstanceExtra::TYPE) {
                ambiguous_mods = mods_node != nullptr;
                mods_node = static_cast<const RE::BGSObjectInstanceExtra*>(entry);
            }
        }
        if (entry != nullptr) return false;

        if (health_node != nullptr) {
            health_out = health_node->health;
        }
        if (mods_node != nullptr && !ambiguous_mods && mods_node->values != nullptr) {
            constexpr std::uint32_t row_size = sizeof(RE::BGSMod::ObjectIndexData);
            static_assert(row_size == 8);
            const auto* buffer = mods_node->values->buffer;
            const auto bytes = mods_node->values->size;
            if (buffer != nullptr && bytes != 0 && bytes <= 64U * row_size) {
                std::uint32_t header{};
                std::memcpy(&header, buffer + bytes, sizeof(header));
                const auto block_bytes = header & 0x00FFFFFFU;
                if ((header >> 24) == 0U && block_bytes <= bytes && block_bytes % row_size == 0U) {
                    for (std::uint32_t offset = 0; offset < block_bytes && mod_ids_out.size() < 32U;
                         offset += row_size) {
                        RE::BGSMod::ObjectIndexData row{};
                        std::memcpy(&row, buffer + offset, row_size);
                        if (row.objectID == 0U || row.disabled != 0U ||
                            std::ranges::find(mod_ids_out, row.objectID) != mod_ids_out.end()) {
                            continue;
                        }
                        mod_ids_out.push_back(row.objectID);
                    }
                }
            }
        }
        return true;
    }

    inline static core::PowerArmorDetailCache<core::SnapshotClock> cache_;
};

}  // namespace synth::adapters::commonlib
