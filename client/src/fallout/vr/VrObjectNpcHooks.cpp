#include "fallout/vr/VrObjectNpcHooks.h"

#include "core/vr_native_context.hpp"
#include "fallout/commonlib_capture.hpp"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <cmath>
#include <utility>

namespace synth::adapters {

void VrObjectNpcHooks::check_mappings() {
    const REL::Offset2ID mappings{};
    const auto has_id = [&](std::uint64_t id) {
        return std::ranges::any_of(mappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; });
    };
    // Verified VR Address Library v1.14.0 IDs:
    // 222303 ExtraDataList::SetOverrideName, 1212056 TESObjectREFR::GetDisplayFullName,
    // 242538 TESContainerChangedEvent::GetEventSource, 711558 TESDataHandler::GetSingleton,
    // 303410 PlayerCharacter::GetSingleton, 422985/691815/1573164 TESForm map/lock,
    // 226372 TESFullName sparse map, 267930 BSSpinLock::try_lock.
    constexpr std::array<std::uint64_t, 10> required_ids{
        222303u, 1212056u, 242538u, 711558u, 303410u, 422985u, 691815u, 1573164u, 226372u, 267930u};
    const bool ok = std::ranges::all_of(required_ids, has_id);
    const bool glow = ok && has_id(652173u);  // Optional TESObjectREFR::ApplyEffectShader
    mapped_.store(ok, std::memory_order_release);
    glow_mapped_.store(glow, std::memory_order_release);
    if (!ok) {
        core::vr_native_context::object_npcs.store(false, std::memory_order_release);
        spdlog::warn("SYNTHVR object NPCs unavailable: VR Address Library lacks a required ID");
    }
}

bool VrObjectNpcHooks::install() {
    if (checked_) return installed_;
    checked_ = true;
    if (!mapped()) {
        core::vr_native_context::object_npcs.store(false, std::memory_order_release);
        return false;
    }
    auto* containers = RE::TESContainerChangedEvent::GetEventSource();
    if (!containers) {
        core::vr_native_context::object_npcs.store(false, std::memory_order_release);
        return false;
    }
    containers->RegisterSink(&container_sink_);
    installed_ = true;
    core::vr_native_context::object_npcs.store(true, std::memory_order_release);
    spdlog::info("SYNTHVR object NPC hooks installed (glow={})", glow_mapped());
    return true;
}

void VrObjectNpcHooks::reset() noexcept {
    std::scoped_lock lock{mutex_};
    raw_count_ = 0;
}

void VrObjectNpcHooks::record(const RawMove& entry) noexcept {
    std::unique_lock lock{mutex_, std::try_to_lock};
    if (!lock.owns_lock() || raw_count_ == raw_capacity) return;
    raw_[raw_count_++] = entry;
}

RE::BSEventNotifyControl VrObjectNpcHooks::ContainerSink::ProcessEvent(
    const RE::TESContainerChangedEvent& event, RE::BSTEventSource<RE::TESContainerChangedEvent>*) {
    if (event.itemCount > 0 && event.baseObjectFormID != 0) {
        const bool player_move = event.newContainerFormID == 0x14u || event.oldContainerFormID == 0x14u;
        const bool world_pickup = event.oldContainerFormID == 0 && event.newContainerFormID != 0 &&
                                  event.referenceFormID != 0;
        if (player_move || world_pickup) {
            owner_.record({event.oldContainerFormID, event.newContainerFormID,
                           event.baseObjectFormID, event.referenceFormID});
        }
    }
    return RE::BSEventNotifyControl::kContinue;
}

VrObjectNpcHooks::Events VrObjectNpcHooks::take_events() {
    Events out;
    if (!installed_) return out;
    std::array<RawMove, raw_capacity> copy{};
    std::size_t count = 0;
    {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock() || raw_count_ == 0) return out;
        count = raw_count_;
        std::copy_n(raw_.begin(), count, copy.begin());
        raw_count_ = 0;
    }
    out.container_changes.reserve(count);
    for (std::size_t i = 0; i < count; ++i) {
        const auto& move = copy[i];
        out.container_changes.push_back({move.reference_form_id, move.base_form_id});
        if (move.old_container == 0x14u && move.new_container == 0) {
            out.dropped_items.push_back({move.base_form_id, move.reference_form_id});
        }
    }
    return out;
}

bool VrObjectNpcHooks::apply_or_restore_display_name(
    std::uint32_t ref_form_id, std::string_view wanted_name, std::string* previous_name_out) noexcept {
    if (!mapped() || ref_form_id == 0 || wanted_name.empty()) return false;
    try {
        auto* ref = RE::TESForm::GetFormByID<RE::TESObjectREFR>(ref_form_id);
        if (!ref || ref->IsDeleted()) return false;
        const auto current = commonlib::bounded_label(ref->GetDisplayFullName());
        if (previous_name_out && previous_name_out->empty()) {
            if (!current.empty() && current != wanted_name) {
                *previous_name_out = current;
            } else if (const auto* base = ref->GetObjectReference()) {
                const auto base_name = commonlib::bounded_label(RE::TESFullName::GetFullName(*base, true).data());
                if (!base_name.empty()) *previous_name_out = base_name;
            }
        }
        if (current == wanted_name) return true;
        if (!ref->extraList) ref->extraList = RE::make_smart<RE::ExtraDataList>();
        if (!ref->extraList) return false;
        const std::string owned{wanted_name};
        ref->extraList->SetOverrideName(owned.c_str());
        return true;
    } catch (...) {
        return false;
    }
}

bool VrObjectNpcHooks::apply_creation_name_and_glow(
    std::uint32_t ref_form_id, std::string_view name, std::string* previous_name_out) noexcept {
    if (!mapped() || ref_form_id == 0 || name.empty()) return false;
    try {
        auto* ref = RE::TESForm::GetFormByID<RE::TESObjectREFR>(ref_form_id);
        if (!ref || ref->IsDeleted()) return false;
        (void)apply_or_restore_display_name(ref_form_id, name, previous_name_out);
        bool glow = false;
        if (glow_mapped()) {
            if (auto* data = RE::TESDataHandler::GetSingleton()) {
                if (auto* shader = data->LookupForm<RE::TESEffectShader>(creation_glow_shader_id, "Fallout4.esm")) {
                    glow = ref->ApplyEffectShader(shader, creation_glow_duration_seconds) != nullptr;
                }
            }
        }
        spdlog::info("SYNTHVR object_npc_created reference={:08X} glow={}", ref_form_id, glow);
        return true;
    } catch (...) {
        return false;
    }
}

std::optional<client::ObjectNpcs::DroppedItemCandidate> VrObjectNpcHooks::resolve_dropped_item(
    std::uint32_t ref_form_id, std::uint32_t base_form_id, std::string_view expected_name) noexcept {
    if (!mapped() || base_form_id == 0 || expected_name.empty()) return std::nullopt;
    try {
        if (ref_form_id != 0) {
            if (auto* dropped = RE::TESForm::GetFormByID<RE::TESObjectREFR>(ref_form_id);
                dropped && !dropped->IsDeleted() && !dropped->IsDisabled()) {
                const auto* base = dropped->GetObjectReference();
                if (base && base->GetFormID() == base_form_id) {
                    const auto display = commonlib::bounded_label(dropped->GetDisplayFullName());
                    if (display == expected_name) {
                        return client::ObjectNpcs::DroppedItemCandidate{
                            dropped->GetFormID(), base_form_id, std::string{display}};
                    }
                    return std::nullopt;
                }
            }
        }

        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* cell = player ? player->GetParentCell() : nullptr;
        if (!player || !cell) return std::nullopt;

        const auto origin = player->GetPosition();
        const float max_dist_sq = drop_search_distance * drop_search_distance;
        std::vector<std::uint32_t> candidate_ids;
        candidate_ids.reserve(drop_candidate_limit);

        const auto collect_cell = [&](RE::TESObjectCELL* target_cell) {
            if (!target_cell || candidate_ids.size() >= drop_candidate_limit) return;
            const commonlib::TrySpinLock lock{target_cell->spinLock};
            if (!lock.owns_lock()) return;
            for (const auto& reference : target_cell->references) {
                if (candidate_ids.size() >= drop_candidate_limit) break;
                if (!reference || reference->IsDeleted() || reference->IsDisabled()) continue;
                const auto* base = reference->GetObjectReference();
                if (!base || base->GetFormID() != base_form_id) continue;
                const auto pos = reference->GetPosition();
                const float dx = pos.x - origin.x;
                const float dy = pos.y - origin.y;
                const float dz = pos.z - origin.z;
                const float dist_sq = dx * dx + dy * dy + dz * dz;
                if (!std::isfinite(dist_sq) || dist_sq > max_dist_sq) continue;
                const auto id = reference->GetFormID();
                if (id != 0 && std::ranges::find(candidate_ids, id) == candidate_ids.end())
                    candidate_ids.push_back(id);
            }
        };

        collect_cell(cell);
        const auto* world = cell->IsInterior() ? nullptr : cell->worldSpace;
        if (world && world->persistentCell && world->persistentCell != cell) {
            collect_cell(world->persistentCell);
        }

        for (const auto id : candidate_ids) {
            auto* candidate = RE::TESForm::GetFormByID<RE::TESObjectREFR>(id);
            if (!candidate || candidate->IsDeleted() || candidate->IsDisabled()) continue;
            const auto display = commonlib::bounded_label(candidate->GetDisplayFullName());
            if (display == expected_name) {
                return client::ObjectNpcs::DroppedItemCandidate{
                    candidate->GetFormID(), base_form_id, std::string{display}};
            }
        }
    } catch (...) {
    }
    return std::nullopt;
}

}  // namespace synth::adapters
