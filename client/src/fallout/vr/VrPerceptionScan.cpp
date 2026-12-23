// VR eye-cone perception scan of one loaded NPC. See VrPerceptionScan.h.

#include "fallout/vr/VrPerceptionScan.h"
#include "fallout/commonlib_capture.hpp"
#include "core/vr_native_context.hpp"

#include <F4SE/F4SE.h>
#include <RE/Fallout.h>
#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <cstring>
#include <exception>
#include <limits>
#include <string_view>
#include <vector>

namespace synth::adapters {

namespace {

constexpr std::uint32_t kPlayerFormId = 0x14u;

bool person_race(const RE::Actor& actor) {
    if (actor.GetFormID() == kPlayerFormId) return true;
    if (actor.race == nullptr) return false;
    constexpr std::array<std::string_view, 8> people{
        "HumanRace", "HumanChildRace", "GhoulRace", "GhoulChildRace",
        "SuperMutantRace", "SynthGen1Race", "SynthGen2Race", "SynthGen2RaceValentine"};
    const std::string_view race = actor.race->formEditorID.c_str();
    return std::ranges::find(people, race) != people.end();
}

bool same_area(const RE::TESObjectCELL* left, const RE::TESObjectCELL* right) {
    return left && right && (left == right || (!left->IsInterior() && !right->IsInterior() &&
           left->worldSpace && left->worldSpace == right->worldSpace));
}

NpcPerception::Point to_point(const RE::NiPoint3& value) {
    return {value.x, value.y, value.z};
}

// VR Actor::CalculateDetectionFormula (VR Address Library ID 589441, status 4) into a zeroed over-sized buffer.
bool vr_actor_sees(RE::Actor& observer, RE::Actor& target) {
    alignas(16) std::array<std::byte, 0x200> data{};
    using func_t = void (*)(RE::Actor*, RE::Actor*, void*);
    static REL::Relocation<func_t> calculate{REL::ID(589441)};
    calculate(&observer, &target, data.data());
    std::int16_t visual{};
    std::memcpy(&visual, data.data() + 0x80, sizeof(visual));
    return data[0x64] != std::byte{0} && visual > 0 && data[0x6D] == std::byte{0};
}

// Single LOS raycast through bhkWorld::PickObject (handles FO4VR world read-locking internally).
std::optional<bool> object_visible(RE::bhkWorld& world, const RE::NiPoint3& eye, const RE::NiPoint3& target,
                                   RE::NiAVObject* root, RE::NiAVObject* observer) {
    RE::bhkPickData pick;
    pick.SetStartEnd(eye, target);
    pick.collisionFilter.filter = static_cast<std::uint32_t>(RE::COL_LAYER::kLineOfSight);
    if (!world.PickObject(pick) || !pick.HasHit()) return true;
    const auto fraction = pick.GetHitFraction();
    if (!std::isfinite(fraction) || fraction < 0.0F || fraction > 1.0F) return std::nullopt;
    auto* hit = pick.GetNiAVObject();
    if (!hit) return std::nullopt;
    for (unsigned depth = 0; hit && depth < 64; ++depth, hit = hit->parent) {
        if (hit == observer) return std::nullopt;
        if (hit == root) return true;
    }
    if (hit) return std::nullopt;
    return false;
}

std::string_view object_kind(RE::ENUM_FORM_ID type) {
    if (commonlib::is_nearby_item_type(type)) return "item";
    switch (type) {
        case RE::ENUM_FORM_ID::kCONT: return "container";
        case RE::ENUM_FORM_ID::kDOOR: return "door";
        case RE::ENUM_FORM_ID::kFURN: return "furniture";
        case RE::ENUM_FORM_ID::kTERM: return "terminal";
        case RE::ENUM_FORM_ID::kACTI: return "activator";
        default: return {};
    }
}

}  // namespace

void VrPerceptionScan::check_mappings() {
    const REL::Offset2ID mappings{};
    // Verified VR Address Library v1.14.0 IDs:
    // 303410 PlayerCharacter, 422985/691815/1573164 TESForm map/lock, 1376557 TESForm::GetFile,
    // 1212056 TESObjectREFR::GetDisplayFullName, 1569706 ProcessLists, 589441 Actor::CalculateDetectionFormula,
    // 1148686 Actor::GetHostileToActor, 1326073 TESObjectCELL::GetbhkWorld, 526783 bhkPickData ctor,
    // 747470 bhkPickData::SetStartEnd, 547249 bhkWorld::PickObject, 1181584 bhkPickData::HasHit,
    // 476687 bhkPickData::GetHitFraction, 863406 bhkPickData::GetNiAVObject,
    // 930785 TESObjectREFR::GetLock, 782953 REFR_LOCK::GetLockLevel,
    // 967277 BSPointerHandleManagerInterface::GetSmartPointer, 267930 BSSpinLock::try_lock.
    constexpr std::array<std::uint64_t, 20> ids{
        303410u, 422985u, 691815u, 1573164u, 1376557u, 1212056u, 1569706u, 589441u, 1148686u,
        1326073u, 526783u, 747470u, 547249u, 1181584u, 476687u, 863406u, 930785u, 782953u,
        967277u, 267930u};
    const bool ok = std::ranges::all_of(ids, [&](std::uint64_t id) {
        return std::ranges::any_of(mappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; });
    });
    mapped_.store(ok, std::memory_order_release);
    core::vr_native_context::perception_scan.store(ok, std::memory_order_release);
    if (!ok) spdlog::warn("SYNTHVR perception scan unavailable: the VR address data lacks one of its IDs");
}

std::optional<NpcPerception::Scan> VrPerceptionScan::scan(std::uint32_t argFormId) {
    if (!mapped()) return std::nullopt;
    auto* player = RE::PlayerCharacter::GetSingleton();
    auto* npc = RE::TESForm::GetFormByID<RE::Actor>(argFormId);
    if (!player || !npc || npc == player || npc->IsDead(false) || npc->IsDisabled() || npc->IsDeleted())
        return std::nullopt;
    auto* observer = npc->Get3D();
    if (!observer) return std::nullopt;
    auto* cell = npc->GetParentCell();
    if (!same_area(cell, player->GetParentCell())) return std::nullopt;

    NpcPerception::Scan result;
    try {
        result.playthroughId = commonlib::playthrough_id();
    } catch (const std::exception&) {
        return std::nullopt;
    }
    result.formId = npc->GetFormID();
    result.originPlugin = commonlib::origin_plugin(*npc);
    if (result.originPlugin.empty()) return std::nullopt;
    result.displayName = commonlib::bounded_label(npc->GetDisplayFullName());
    result.range = cell->IsInterior() ? NpcPerception::INTERIOR_RANGE : NpcPerception::EXTERIOR_RANGE;

    const auto origin = npc->GetPosition();
    const auto unknown = std::numeric_limits<float>::quiet_NaN();
    RE::NiPoint3 start{unknown, unknown, unknown};
    RE::NiPoint3 look{unknown, unknown, unknown};
    npc->GetEyeVector(start, look, false);
    const bool valid_eye = commonlib::point(start).finite() && commonlib::point(origin).finite() &&
                           std::hypot(start.x - origin.x, start.y - origin.y, start.z - origin.z) <= 512.0F;
    const bool valid_look = commonlib::point(look).finite() && std::hypot(look.x, look.y) > 0.001F;
    auto eye = to_point(valid_eye ? start : origin);
    if (!valid_eye) eye.z += NpcPerception::EYE_HEIGHT;
    const auto yaw = valid_look ? std::atan2(static_cast<double>(look.x), static_cast<double>(look.y))
                                : static_cast<double>(npc->data.angle.z);
    result.partial = !valid_eye || !valid_look;

    std::vector<RE::NiPointer<RE::Actor>> actors;
    actors.emplace_back(player);
    if (auto* lists = RE::ProcessLists::GetSingleton()) {
        for (const auto& handle : lists->highActorHandles) {
            if (actors.size() == NpcPerception::MAX_ACTORS) {
                result.partial = true;
                break;
            }
            if (auto actor = handle.get(); actor && actor.get() != npc && actor.get() != player)
                actors.push_back(actor);
        }
    }

    std::size_t sight_checks = 0;
    for (const auto& actor : actors) {
        if (actor->IsDisabled() || actor->IsDeleted() || !actor->Get3D() || !same_area(cell, actor->GetParentCell()))
            continue;
        auto feet = to_point(actor->GetPosition());
        feet.z += NpcPerception::EYE_HEIGHT / 2.0;
        const auto placement = NpcPerception::place(eye, yaw, feet, result.fovDegrees, result.range);
        if (!placement) continue;
        if (sight_checks == NpcPerception::MAX_SIGHT_CHECKS) {
            result.partial = true;
            break;
        }
        ++sight_checks;
        if (!vr_actor_sees(*npc, *actor)) continue;
        auto name = NpcPerception::cleanName(commonlib::bounded_label(actor->GetDisplayFullName()));
        auto plugin = commonlib::origin_plugin(*actor);
        if (plugin.empty() && actor->GetFormID() == kPlayerFormId) plugin = "Fallout4.esm";
        if (name.empty() || plugin.empty()) continue;
        NpcPerception::Tag tag{person_race(*actor) ? "person" : "creature", std::move(name), placement->bearing,
                               placement->height, placement->distance, {}, actor->GetFormID(), std::move(plugin)};
        const auto dead = actor->IsDead(false);
        if (actor.get() == player) tag.flags.emplace_back("player");
        if (dead) tag.flags.emplace_back("dead");
        if (!dead) {
            if (actor->GetHostileToActor(npc) || npc->GetHostileToActor(actor.get())) tag.flags.emplace_back("hostile");
            if (actor->IsInCombat()) tag.flags.emplace_back("in_combat");
            const auto posture = commonlib::posture(*actor);
            if (posture == "sitting" || posture == "sleeping") tag.flags.push_back(posture);
            if (actor->GetWeaponMagicDrawn()) tag.flags.emplace_back("weapon_drawn");
            if ((actor->niFlags.flags & (1u << 26)) != 0) tag.flags.emplace_back("teammate");
        }
        if (placement->distance <= NpcPerception::REACH) tag.flags.emplace_back("in_reach");
        result.tags.push_back(std::move(tag));
    }

    auto* world = cell->GetbhkWorld();
    if (!valid_eye || !valid_look || !world) {
        result.partial = true;
        NpcPerception::finish(result);
        return result;
    }

    std::vector<RE::NiPointer<RE::TESObjectREFR>> references;
    {
        const commonlib::TrySpinLock lock{cell->spinLock};
        if (!lock.owns_lock()) {
            result.partial = true;
        } else {
            references.reserve((std::min)(static_cast<std::size_t>(cell->references.size()), NpcPerception::MAX_REFERENCES));
            for (const auto& reference : cell->references) {
                if (references.size() == NpcPerception::MAX_REFERENCES) {
                    result.partial = true;
                    break;
                }
                if (reference != nullptr) references.push_back(reference);
            }
        }
    }

    struct Candidate {
        RE::TESObjectREFR* reference;
        RE::NiAVObject* root;
        RE::NiPoint3 target;
        std::string_view kind;
        NpcPerception::Placement placement;
    };
    std::vector<Candidate> candidates;
    for (const auto& reference : references) {
        if (reference->GetFormID() == 0 || reference->IsDeleted() || reference->IsDisabled()) continue;
        const auto* base = reference->GetObjectReference();
        if (base == nullptr) continue;
        const auto kind = object_kind(base->GetFormType());
        if (kind.empty()) continue;
        auto* root = reference->Get3D();
        if (!root || reference->GetParentCell() != cell) continue;
        const auto target = root->worldBound.center;
        if (!commonlib::point(target).finite() || !std::isfinite(root->worldBound.fRadius) || root->worldBound.fRadius <= 0.0F) {
            result.partial = true;
            continue;
        }
        const auto placement = NpcPerception::place(eye, yaw, to_point(target), result.fovDegrees, result.range);
        if (placement && placement->distance > 0.0) candidates.push_back({reference.get(), root, target, kind, *placement});
    }
    std::ranges::stable_sort(candidates, {}, [](const Candidate& item) { return item.placement.distance; });
    for (const auto& [reference, root, target, kind, placement] : candidates) {
        if (sight_checks == NpcPerception::MAX_SIGHT_CHECKS) {
            result.partial = true;
            break;
        }
        auto name = NpcPerception::cleanName(commonlib::bounded_label(reference->GetDisplayFullName()));
        if (name.empty()) continue;
        ++sight_checks;
        const auto visible = object_visible(*world, start, target, root, observer);
        if (!visible) result.partial = true;
        if (!visible.value_or(false)) continue;
        NpcPerception::Tag tag{std::string{kind}, std::move(name), placement.bearing, placement.height, placement.distance,
                               {}, 0, {}};
        if (kind == "door" || kind == "container" || kind == "terminal") {
            auto* lock = reference->GetLock();
            if (lock != nullptr && lock->GetLockLevel(reference) != RE::LOCK_LEVEL::kUnlocked)
                tag.flags.emplace_back("locked");
        }
        if (placement.distance <= NpcPerception::REACH) tag.flags.emplace_back("in_reach");
        result.tags.push_back(std::move(tag));
    }

    NpcPerception::finish(result);
    return result;
}

}  // namespace synth::adapters
