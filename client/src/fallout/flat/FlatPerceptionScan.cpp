// Flat eye-cone scan of one NPC. See FlatPerceptionScan.h.

#include "fallout/flat/FlatPerceptionScan.h"

#include "fallout/commonlib_capture.hpp"

#include <RE/B/bhkUtilFunctions.h>
#include <RE/H/hknpBSWorld.h>

#include <algorithm>
#include <array>
#include <cmath>
#include <cstddef>
#include <exception>
#include <limits>
#include <stdexcept>
#include <string_view>
#include <vector>

namespace synth {

    namespace {
        namespace commonlib = adapters::commonlib;

        constexpr std::uint32_t PLAYER_FORM_ID = 0x14;

        // Fallout4.esm races that are people; any other race (robots, animals, monsters) is a creature.
        bool personRace(const RE::Actor& argActor) {
            if (argActor.GetFormID() == PLAYER_FORM_ID) return true;
            if (argActor.race == nullptr) return false;
            constexpr std::array<std::string_view, 8> PEOPLE{"HumanRace", "HumanChildRace", "GhoulRace", "GhoulChildRace",
                "SuperMutantRace", "SynthGen1Race", "SynthGen2Race", "SynthGen2RaceValentine"};
            const std::string_view race = argActor.race->formEditorID.c_str();
            return std::ranges::find(PEOPLE, race) != PEOPLE.end();
        }

        bool sameArea(const RE::TESObjectCELL* argLeft, const RE::TESObjectCELL* argRight) {
            return argLeft && argRight && (argLeft == argRight || (!argLeft->IsInterior() && !argRight->IsInterior() &&
                   argLeft->worldSpace && argLeft->worldSpace == argRight->worldSpace));
        }

        NpcPerception::Point point(const RE::NiPoint3& argValue) {
            return {argValue.x, argValue.y, argValue.z};
        }

        // CommonLibF4's ID::bhkPickData::GetNiAVObject (2277764) resolves the two-argument
        // overload expecting const hknpCollisionResult* in rdx and faults at +0x1878A02 reading
        // [rdx+0x40]. Resolve via bhkUtilFunctions::GetAVObjectFromBodyID (2278085), matching
        // the one-argument engine entry at ID 2277763 (+0x18789A0), with bounds validation on
        // the physics world's body array before indexing.
        RE::NiAVObject* pickHitObject(const RE::bhkPickData& argPick) noexcept {
            static_assert(offsetof(RE::bhkPickData, result) == 0x60);
            static_assert(offsetof(RE::bhkPickData, castWorld) == 0xC0);
            static_assert(offsetof(RE::hknpCollisionResult, hitBodyInfo) == 0x40);
            static_assert(offsetof(RE::hknpCollisionResult::BodyInfo, bodyId) == 0x00);
            static_assert(sizeof(RE::hknpBSWorld) == 0x730);
            static_assert(sizeof(RE::hknpBodyManager) == 0xC8);
            if (!argPick.HasHit()) return nullptr;
            const auto* world = argPick.castWorld.get();
            if (!world) return nullptr;
            const auto bodyId = argPick.result.hitBodyInfo.bodyId;
            const auto bodyCount = world->m_bodyManager.m_bodies.size();
            if (bodyId.m_value >= 0x7FFFFFFFu || bodyCount <= 0 ||
                !world->m_bodyManager.m_bodies.data() ||
                bodyId.m_value >= static_cast<std::uint32_t>(bodyCount)) {
                return nullptr;
            }
            return RE::bhkUtilFunctions::GetAVObjectFromBodyID(world, bodyId);
        }

        // A miss reaches the endpoint. A first hit must belong to this exact placed object's 3D tree.
        std::optional<bool> objectVisible(RE::TESObjectCELL& argCell, const RE::NiPoint3& argEye,
                                          const RE::NiPoint3& argTarget, RE::NiAVObject* argRoot,
                                          RE::NiAVObject* argObserver) {
            if (!argCell.GetbhkWorld()) return std::nullopt;
            RE::bhkPickData pick;
            pick.SetStartEnd(argEye, argTarget);
            RE::CFilter filter{};
            filter.SetCollisionLayer(RE::COL_LAYER::kLOS);
            pick.castQuery.m_filterData.m_collisionFilterInfo = filter.filter;
            (void)argCell.Pick(pick);
            if (pick.pickFailed) return std::nullopt;
            if (!pick.HasHit()) return true;
            const auto fraction = pick.GetHitFraction();
            if (!std::isfinite(fraction) || fraction < 0.0F || fraction > 1.0F) return std::nullopt;
            auto* hit = pickHitObject(pick);
            if (!hit) return std::nullopt;
            for (unsigned depth = 0; hit && depth < 64; ++depth, hit = hit->parent) {
                // A ray stopped by the observer cannot establish what lies beyond it.
                if (hit == argObserver) return std::nullopt;
                if (hit == argRoot) return true;
            }
            if (hit) return std::nullopt;
            return false;
        }

        // The tag kind of a base form the scan keeps, or empty for one it ignores.
        std::string_view objectKind(RE::ENUM_FORM_ID argType) {
            if (commonlib::is_nearby_item_type(argType)) return "item";
            switch (argType) {
                case RE::ENUM_FORM_ID::kCONT: return "container";
                case RE::ENUM_FORM_ID::kDOOR: return "door";
                case RE::ENUM_FORM_ID::kFURN: return "furniture";
                case RE::ENUM_FORM_ID::kTERM: return "terminal";
                case RE::ENUM_FORM_ID::kACTI: return "activator";
                default: return {};
            }
        }
    }

    std::optional<NpcPerception::Scan> FlatPerceptionScan::scan(std::uint32_t argFormId) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* npc = RE::TESForm::GetFormByID<RE::Actor>(argFormId);
        if (!player || !npc || npc == player || npc->IsDead(false) || npc->IsDisabled() || npc->IsDeleted())
            return std::nullopt;
        auto* observer = npc->Get3D();
        if (!observer) return std::nullopt;
        auto* cell = npc->GetParentCell();
        if (!sameArea(cell, player->GetParentCell())) return std::nullopt;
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
        // Reject unset or implausibly remote eyes. Keep the original actor text scan on a bad pose.
        const bool validEye = commonlib::point(start).finite() && commonlib::point(origin).finite() &&
                              std::hypot(start.x - origin.x, start.y - origin.y, start.z - origin.z) <= 512.0F;
        const bool validLook = commonlib::point(look).finite() && std::hypot(look.x, look.y) > 0.001F;
        auto eye = point(validEye ? start : origin);
        if (!validEye) eye.z += NpcPerception::EYE_HEIGHT;
        const auto yaw = validLook ? std::atan2(static_cast<double>(look.x), static_cast<double>(look.y))
                                   : static_cast<double>(npc->data.angle.z);
        result.partial = !validEye || !validLook;

        // People and creatures: the player, then the high-process actors, each in the cone and range and seen by this
        // NPC's own detection (a line of sight and a visual level, as enemy awareness requires).
        std::vector<RE::NiPointer<RE::Actor>> actors;
        actors.emplace_back(player);
        if (auto* lists = RE::ProcessLists::GetSingleton()) {
            for (const auto& handle : lists->highActorHandles) {
                if (actors.size() == NpcPerception::MAX_ACTORS) {
                    result.partial = true;
                    break;
                }
                if (auto actor = handle.get(); actor && actor.get() != npc && actor.get() != player) actors.push_back(actor);
            }
        }
        std::size_t sightChecks = 0;
        for (const auto& actor : actors) {
            if (actor->IsDisabled() || actor->IsDeleted() || !actor->Get3D() || !sameArea(cell, actor->GetParentCell())) continue;
            auto feet = point(actor->GetPosition());
            feet.z += NpcPerception::EYE_HEIGHT / 2.0;
            const auto placement = NpcPerception::place(eye, yaw, feet, result.fovDegrees, result.range);
            if (!placement) continue;
            if (sightChecks == NpcPerception::MAX_SIGHT_CHECKS) {
                result.partial = true;
                break;
            }
            ++sightChecks;
            RE::DetectionData detection{};
            npc->CalculateDetectionFormula(actor.get(), &detection);
            if (!detection.LOS || detection.detectionLevel.visualLevel <= 0 || detection.targetInvisible) continue;
            auto name = NpcPerception::cleanName(commonlib::bounded_label(actor->GetDisplayFullName()));
            auto plugin = commonlib::origin_plugin(*actor);
            if (plugin.empty() && actor->GetFormID() == PLAYER_FORM_ID) plugin = "Fallout4.esm";
            if (name.empty() || plugin.empty()) continue;
            NpcPerception::Tag tag{personRace(*actor) ? "person" : "creature", std::move(name), placement->bearing,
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
                // The same native player-teammate bit actor_snapshot copies.
                if ((actor->niFlags.flags & (1u << 26)) != 0) tag.flags.emplace_back("teammate");
            }
            if (placement->distance <= NpcPerception::REACH) tag.flags.emplace_back("in_reach");
            result.tags.push_back(std::move(tag));
        }

        if (!validEye || !validLook || !cell->GetbhkWorld()) {
            result.partial = true;
            NpcPerception::finish(result);
            return result;
        }

        // Named objects of the NPC's own cell, copied under the cell's try-lock like the nearby-items capture.
        std::vector<RE::NiPointer<RE::TESObjectREFR>> references;
        {
            const commonlib::TrySpinLock lock{cell->spinLock};
            if (!lock.owns_lock()) {
                result.partial = true;
            } else {
                references.reserve(std::min<std::size_t>(cell->references.size(), NpcPerception::MAX_REFERENCES));
                for (const auto& reference : cell->references) {
                    if (references.size() == NpcPerception::MAX_REFERENCES) {
                        result.partial = true;
                        break;
                    }
                    if (reference != nullptr) references.push_back(reference);
                }
            }
        }
        // Keep the strong references above alive through all picks. Spend the remaining checks nearest first.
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
            const auto kind = objectKind(base->GetFormType());
            if (kind.empty()) continue;
            auto* root = reference->Get3D();
            if (!root || reference->GetParentCell() != cell) continue;
            const auto target = root->worldBound.center;
            if (!commonlib::point(target).finite() || !std::isfinite(root->worldBound.fRadius) || root->worldBound.fRadius <= 0.0F) {
                result.partial = true;
                continue;
            }
            const auto placement = NpcPerception::place(eye, yaw, point(target), result.fovDegrees, result.range);
            if (placement && placement->distance > 0.0) candidates.push_back({reference.get(), root, target, kind, *placement});
        }
        std::ranges::stable_sort(candidates, {}, [](const Candidate& argItem) { return argItem.placement.distance; });
        for (const auto& [reference, root, target, kind, placement] : candidates) {
            if (sightChecks == NpcPerception::MAX_SIGHT_CHECKS) {
                result.partial = true;
                break;
            }
            auto name = NpcPerception::cleanName(commonlib::bounded_label(reference->GetDisplayFullName()));
            if (name.empty()) continue;
            ++sightChecks;
            const auto visible = objectVisible(*cell, start, target, root, observer);
            if (!visible) result.partial = true;
            if (!visible.value_or(false)) continue;
            NpcPerception::Tag tag{std::string{kind}, std::move(name), placement.bearing, placement.height, placement.distance,
                                   {}, 0, {}};
            if (kind == "door" || kind == "container" || kind == "terminal") {
                auto* lock = reference->GetLock();
                if (lock != nullptr && lock->GetLockLevel(reference) != RE::LOCK_LEVEL::kUnlocked) tag.flags.emplace_back("locked");
            }
            if (placement.distance <= NpcPerception::REACH) tag.flags.emplace_back("in_reach");
            result.tags.push_back(std::move(tag));
        }
        NpcPerception::finish(result);
        return result;
    }

    bool FlatPerceptionScan::playerSees(std::uint32_t argFormId) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* npc = RE::TESForm::GetFormByID<RE::Actor>(argFormId);
        if (!player || !npc || npc == player || npc->IsDead(false) || npc->IsDisabled() || npc->IsDeleted() || !npc->Get3D())
            return false;
        auto* cell = player->GetParentCell();
        return cell && cell->GetbhkWorld() && sameArea(cell, npc->GetParentCell()) &&
               commonlib::hearing_ray_clear(*cell, *player, *npc);
    }

    bool FlatPerceptionScan::sharesView(std::uint32_t argFormId) {
        // Third person puts the camera behind the player, so the distance leaves room for that.
        constexpr float NEAR_EYES = 400.0F;
        constexpr double SAME_WAY = 0.819;  // cos(35 degrees)
        const auto* camera = RE::PlayerCamera::GetSingleton();
        auto* npc = RE::TESForm::GetFormByID<RE::Actor>(argFormId);
        if (!camera || !camera->cameraRoot || !npc || !npc->Get3D()) return false;
        const auto origin = npc->GetPosition();
        const auto unknown = std::numeric_limits<float>::quiet_NaN();
        RE::NiPoint3 start{unknown, unknown, unknown};
        RE::NiPoint3 look{unknown, unknown, unknown};
        npc->GetEyeVector(start, look, false);
        if (!commonlib::point(start).finite() || !commonlib::point(origin).finite() || !commonlib::point(look).finite() ||
            std::hypot(start.x - origin.x, start.y - origin.y, start.z - origin.z) > 512.0F) return false;
        const auto level = std::hypot(static_cast<double>(look.x), static_cast<double>(look.y));
        if (level <= 0.001) return false;
        try {
            const auto view = commonlib::pose(camera->cameraRoot->world);
            const auto& eye = view.position();
            const auto& forward = view.forward().value();
            const auto viewLevel = std::hypot(forward.x, forward.y);
            if (std::hypot(eye.x - start.x, eye.y - start.y, eye.z - start.z) > NEAR_EYES || viewLevel <= 0.001 ||
                (forward.x * look.x + forward.y * look.y) / (viewLevel * level) < SAME_WAY) return false;
        } catch (const std::invalid_argument&) {
            return false;
        }
        return playerSees(argFormId);
    }

}
