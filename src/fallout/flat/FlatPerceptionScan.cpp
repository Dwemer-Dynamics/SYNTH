// Flat eye-cone scan of one NPC. See FlatPerceptionScan.h.

#include "fallout/flat/FlatPerceptionScan.h"

#include "adapters/commonlib_capture.hpp"

#include <array>
#include <exception>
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
        if (!player || !npc || npc == player || npc->IsDead(false) || npc->IsDisabled() || npc->IsDeleted() || !npc->Get3D())
            return std::nullopt;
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
        auto eye = point(npc->GetPosition());
        eye.z += NpcPerception::EYE_HEIGHT;
        const auto yaw = static_cast<double>(npc->data.angle.z);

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
        for (const auto& reference : references) {
            if (reference->GetFormID() == 0 || reference->IsDeleted() || reference->IsDisabled()) continue;
            const auto* base = reference->GetObjectReference();
            if (base == nullptr) continue;
            const auto kind = objectKind(base->GetFormType());
            if (kind.empty()) continue;
            const auto placement = NpcPerception::place(eye, yaw, point(reference->GetPosition()), result.fovDegrees, result.range);
            if (!placement) continue;
            auto name = NpcPerception::cleanName(commonlib::bounded_label(reference->GetDisplayFullName()));
            if (name.empty()) continue;
            NpcPerception::Tag tag{std::string{kind}, std::move(name), placement->bearing, placement->height, placement->distance,
                                   {}, 0, {}};
            if (kind == "door" || kind == "container" || kind == "terminal") {
                auto* lock = reference->GetLock();
                if (lock != nullptr && lock->GetLockLevel(reference.get()) != RE::LOCK_LEVEL::kUnlocked) tag.flags.emplace_back("locked");
            }
            if (placement->distance <= NpcPerception::REACH) tag.flags.emplace_back("in_reach");
            result.tags.push_back(std::move(tag));
        }
        NpcPerception::finish(result);
        return result;
    }

}
