#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "client/object_npcs.hpp"
#include "fallout/commonlib_capture.hpp"

#include <F4SE/F4SE.h>
#include <RE/B/BSContainer.h>
#include <RE/B/BSTSmartPointer.h>
#include <RE/E/ExtraDataList.h>
#include <RE/P/PlayerCharacter.h>
#include <RE/T/TESBoundObject.h>
#include <RE/T/TESDataHandler.h>
#include <RE/T/TESEffectShader.h>
#include <RE/T/TESForm.h>
#include <RE/T/TESObjectCELL.h>
#include <RE/T/TESObjectREFR.h>
#include <RE/T/TESWorldSpace.h>

#include <algorithm>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth::adapters::flat_object_npc_hooks {

// Vanilla Fallout4.esm TeleportInFXS (EFSH) — 2-second creation glow for new Item NPCs.
inline constexpr std::uint32_t creation_glow_shader_id = 0x000F62AEU;
inline constexpr float creation_glow_duration_seconds = 2.0f;
inline constexpr float drop_search_distance = 1024.0f;
inline constexpr std::size_t drop_candidate_limit = 32;

// Game thread only: apply a custom name or restore the previous display name on a loaded world reference.
// When previous_name_out is non-null and empty, captures the reference's original display name before overriding.
inline bool apply_or_restore_display_name(std::uint32_t ref_form_id, std::string_view wanted_name,
                                          std::string* previous_name_out = nullptr) noexcept {
    if (ref_form_id == 0 || wanted_name.empty()) return false;
    try {
        auto* ref = RE::TESForm::GetFormByID<RE::TESObjectREFR>(ref_form_id);
        if (!ref || ref->IsDeleted()) return false;
        const auto current = commonlib::bounded_label(ref->GetDisplayFullName());
        if (previous_name_out && previous_name_out->empty()) {
            if (!current.empty() && current != wanted_name) {
                *previous_name_out = current;
            } else if (const auto* base = ref->GetObjectReference()) {
                if (const auto* full = base->As<RE::TESFullName>()) {
                    const auto base_name = commonlib::bounded_label(full->GetFullName());
                    if (!base_name.empty()) *previous_name_out = base_name;
                }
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

// Game thread only: stamp the Item NPC's custom name onto the world reference so it travels into player
// inventory and back out on drop, and play a 2-second creation glow (silent no-op if the shader is missing).
inline bool apply_creation_name_and_glow(std::uint32_t ref_form_id, std::string_view name,
                                         std::string* previous_name_out = nullptr) noexcept {
    if (ref_form_id == 0 || name.empty()) return false;
    try {
        auto* ref = RE::TESForm::GetFormByID<RE::TESObjectREFR>(ref_form_id);
        if (!ref || ref->IsDeleted()) return false;
        (void)apply_or_restore_display_name(ref_form_id, name, previous_name_out);
        bool glow = false;
        if (auto* data = RE::TESDataHandler::GetSingleton()) {
            if (auto* shader = data->LookupForm<RE::TESEffectShader>(creation_glow_shader_id, "Fallout4.esm")) {
                glow = ref->ApplyEffectShader(shader, creation_glow_duration_seconds) != nullptr;
            }
        }
        REX::INFO("SYNTH object_npc_created reference={:08X} glow={}", ref_form_id, glow);
        return glow;
    } catch (...) {
        return false;
    }
}

// Game thread only: 1024-unit camera look ray + 5-second recentAimed memory for non-actor eligible world objects
// (loose items, terminals, radios/activators, containers, furniture, flora, named lights & movable statics).
[[nodiscard]] inline std::optional<std::uint32_t> looked_at_object(
    float max_distance = static_cast<float>(commonlib::object_look_ray_distance)) noexcept {
    try {
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* cell = player ? player->GetParentCell() : nullptr;
        const auto* camera = RE::PlayerCamera::GetSingleton();
        const auto* root = camera ? camera->cameraRoot.get() : nullptr;
        if (!player || !cell || !root) return std::nullopt;
        const auto now = core::SnapshotClock::now();
        if (const auto picked = FlatPickedReference::read(); picked && *picked != 0) {
            if (auto* ref = RE::TESForm::GetFormByID<RE::TESObjectREFR>(*picked);
                ref && ref != player && !ref->As<RE::Actor>() && !ref->IsDeleted() && !ref->IsDisabled()) {
                if (const auto* base = ref->GetObjectReference()) {
                    const auto type = base->GetFormType();
                    const auto poi = commonlib::is_carryable_nearby_item(*base, type)
                                         ? std::string{"item"}
                                         : commonlib::point_of_interest_kind(*ref, type);
                    if (!poi.empty() && poi != "door" && poi != "map_marker") {
                        commonlib::recent_aimed_object_cache().record(*picked, cell->GetFormID(), now);
                        return *picked;
                    }
                }
            }
        }

        const auto observer = commonlib::pose(root->world);
        const auto eye = observer.position();
        const auto fwd = observer.forward().value();
        std::vector<std::uint32_t> candidate_ids;
        candidate_ids.reserve(256);
        const auto collect = [&candidate_ids, player](RE::TESObjectREFR* candidate) {
            if (candidate && candidate != player && !candidate->As<RE::Actor>() &&
                !candidate->IsDeleted() && !candidate->IsDisabled()) {
                const auto* base = candidate->GetObjectReference();
                if (base && base->GetFormID() != 0) {
                    const auto type = base->GetFormType();
                    const auto poi = commonlib::is_carryable_nearby_item(*base, type)
                                         ? std::string{"item"}
                                         : commonlib::point_of_interest_kind(*candidate, type);
                    if (!poi.empty() && poi != "door" && poi != "map_marker") {
                        const auto id = candidate->GetFormID();
                        if (id != 0 && std::ranges::find(candidate_ids, id) == candidate_ids.end())
                            candidate_ids.push_back(id);
                    }
                }
            }
            return candidate_ids.size() < 4096 ? RE::BSContainer::ForEachResult::kContinue
                                               : RE::BSContainer::ForEachResult::kStop;
        };

        const auto origin = player->GetPosition();
        cell->ForEachReferenceInRange(origin, max_distance, collect);
        const auto* world = cell->IsInterior() ? nullptr : cell->worldSpace;
        if (world && world->persistentCell && world->persistentCell != cell) {
            world->persistentCell->ForEachReferenceInRange(origin, max_distance, collect);
        }

        std::uint32_t best_id{};
        double best_along = static_cast<double>(max_distance);
        for (const auto id : candidate_ids) {
            auto* candidate = RE::TESForm::GetFormByID<RE::TESObjectREFR>(id);
            if (!candidate || candidate->IsDeleted() || candidate->IsDisabled()) continue;
            core::Vec3 center = commonlib::point(candidate->GetPosition());
            double radius = 8.0;
            (void)commonlib::detail::read_world_bound_sphere(candidate->Get3D(), center, radius);
            const core::Vec3 to_center{center.x - eye.x, center.y - eye.y, center.z - eye.z};
            const double along = to_center.x * fwd.x + to_center.y * fwd.y + to_center.z * fwd.z;
            if (along <= 0.0 || along >= best_along) continue;
            const double dist_sq = to_center.x * to_center.x + to_center.y * to_center.y + to_center.z * to_center.z;
            const double perp = std::sqrt(std::max(0.0, dist_sq - along * along));
            if (perp <= radius) {
                best_along = along;
                best_id = id;
            }
        }
        if (best_id != 0) {
            commonlib::recent_aimed_object_cache().record(best_id, cell->GetFormID(), now);
            return best_id;
        }
        return commonlib::recent_aimed_object_cache().recent(cell->GetFormID(), now);
    } catch (...) {
        return std::nullopt;
    }
}

// Game thread only: resolve a player-dropped world item matching base_form_id and expected_name.
// Inspects ref_form_id directly when the container event supplied one; otherwise scans references within
// 1024 units of the player in the current cell (plus the outdoor worldspace persistent cell).
[[nodiscard]] inline std::optional<client::ObjectNpcs::DroppedItemCandidate> resolve_dropped_item(
    std::uint32_t ref_form_id, std::uint32_t base_form_id, std::string_view expected_name) noexcept {
    if (base_form_id == 0 || expected_name.empty()) return std::nullopt;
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

        // Collect only scalar FormIDs inside ForEachReferenceInRange (which holds the cell lock); resolve refs afterwards.
        std::vector<std::uint32_t> candidate_ids;
        candidate_ids.reserve(drop_candidate_limit);
        const auto collect = [&candidate_ids, base_form_id](RE::TESObjectREFR* candidate) {
            if (candidate && !candidate->IsDeleted() && !candidate->IsDisabled()) {
                const auto* base = candidate->GetObjectReference();
                if (base && base->GetFormID() == base_form_id) {
                    const auto id = candidate->GetFormID();
                    if (id != 0 && std::ranges::find(candidate_ids, id) == candidate_ids.end())
                        candidate_ids.push_back(id);
                }
            }
            return candidate_ids.size() < drop_candidate_limit ? RE::BSContainer::ForEachResult::kContinue
                                                               : RE::BSContainer::ForEachResult::kStop;
        };

        const auto origin = player->GetPosition();
        cell->ForEachReferenceInRange(origin, drop_search_distance, collect);
        const auto* world = cell->IsInterior() ? nullptr : cell->worldSpace;
        if (world && world->persistentCell && world->persistentCell != cell && candidate_ids.size() < drop_candidate_limit) {
            world->persistentCell->ForEachReferenceInRange(origin, drop_search_distance, collect);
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

}  // namespace synth::adapters::flat_object_npc_hooks

#endif  // !defined(SYNTH_WITH_F4SEVR)
