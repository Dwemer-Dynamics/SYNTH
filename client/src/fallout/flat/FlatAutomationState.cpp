// Flat read of the automations' game state. See FlatAutomationState.h.

#include "fallout/flat/FlatAutomationState.h"

#include "fallout/commonlib_capture.hpp"
#include "features/vision/NpcPerception.h"

#include <cmath>
#include <exception>
#include <limits>
#include <utility>

namespace synth {

    namespace {
        namespace commonlib = adapters::commonlib;

        // A form the server can name; a runtime-created form has no plugin and is left out.
        BglPositions::Form form(const RE::TESForm* argForm) {
            if (argForm == nullptr) return {};
            auto plugin = commonlib::origin_plugin(*argForm);
            if (plugin.empty()) return {};
            return {argForm->GetFormID(), std::move(plugin), NpcPerception::cleanName(std::string{RE::TESFullName::GetFullName(*argForm)})};
        }

        bool sameArea(const RE::TESObjectCELL* argLeft, const RE::TESObjectCELL* argRight) {
            return argLeft && argRight && (argLeft == argRight || (!argLeft->IsInterior() && !argRight->IsInterior() &&
                   argLeft->worldSpace && argLeft->worldSpace == argRight->worldSpace));
        }

        // The same test as actor.perception: the player is inside the NPC's eye cone and range, and its own detection has a
        // line of sight and a visual level. Nothing when the NPC's eyes cannot be read.
        std::optional<bool> seesPlayer(RE::Actor& argNpc, RE::Actor& argPlayer, double argRange) {
            const auto origin = argNpc.GetPosition();
            const auto unknown = std::numeric_limits<float>::quiet_NaN();
            RE::NiPoint3 start{unknown, unknown, unknown};
            RE::NiPoint3 look{unknown, unknown, unknown};
            argNpc.GetEyeVector(start, look, false);
            if (!commonlib::point(start).finite() || !commonlib::point(look).finite() || std::hypot(look.x, look.y) <= 0.001F ||
                std::hypot(start.x - origin.x, start.y - origin.y, start.z - origin.z) > 512.0F) return std::nullopt;
            const auto yaw = std::atan2(static_cast<double>(look.x), static_cast<double>(look.y));
            const auto feet = argPlayer.GetPosition();
            const NpcPerception::Point target{feet.x, feet.y, feet.z + NpcPerception::EYE_HEIGHT / 2.0};
            if (!NpcPerception::place({start.x, start.y, start.z}, yaw, target, NpcPerception::Scan{}.fovDegrees, argRange)) return false;
            RE::DetectionData detection{};
            argNpc.CalculateDetectionFormula(&argPlayer, &detection);
            return detection.LOS && detection.detectionLevel.visualLevel > 0 && !detection.targetInvisible;
        }
    }

    std::optional<AutomationState::Read> FlatAutomationState::read(std::span<const AutomationState::Target> argTargets) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !commonlib::world_ready_for_capture()) return std::nullopt;
        AutomationState::Read result;
        try {
            result.playthroughId = commonlib::playthrough_id();
        } catch (const std::exception&) {
            return std::nullopt;
        }
        result.gameTimeTicks = commonlib::game_time_ticks();
        result.menuOpen = commonlib::menu_mode_active();
        result.playerInCombat = player->IsInCombat();
        const auto* area = player->GetParentCell();
        if (area) {
            result.interior = area->IsInterior();
            result.cell = form(area);
            if (!result.interior) result.worldspace = form(area->worldSpace);
        }
        result.location = form(player->GetCurrentLocation());
        const auto range = result.interior ? NpcPerception::INTERIOR_RANGE : NpcPerception::EXTERIOR_RANGE;
        const auto here = player->GetPosition();
        for (std::size_t index = 0; index < argTargets.size() && index < AutomationState::MAX_ACTORS; ++index) {
            const auto& target = argTargets[index];
            auto* npc = RE::TESForm::GetFormByID<RE::Actor>(target.formId);
            if (!npc || npc == player || npc->IsDeleted() || commonlib::origin_plugin(*npc) != target.originPlugin) {
                result.missing.push_back(index);
                continue;
            }
            AutomationState::Actor actor;
            actor.formId = npc->GetFormID();
            actor.originPlugin = target.originPlugin;
            actor.loaded = npc->Get3D() != nullptr && !npc->IsDisabled();
            actor.alive = !npc->IsDead(false);
            // The same native player-teammate bit actor_snapshot copies.
            actor.teammate = (npc->niFlags.flags & (1u << 26)) != 0;
            actor.location = form(npc->GetCurrentLocation());
            const bool present = actor.loaded && actor.alive;
            if (present) {
                actor.inCombat = npc->IsInCombat();
                actor.hostile = npc->GetHostileToActor(player);
            }
            if (sameArea(area, npc->GetParentCell())) {
                const auto there = npc->GetPosition();
                const auto distance = std::hypot(static_cast<double>(there.x) - here.x, static_cast<double>(there.y) - here.y,
                                                 static_cast<double>(there.z) - here.z);
                if (std::isfinite(distance)) {
                    actor.distance = distance;
                    if (present && distance <= range) actor.seesPlayer = seesPlayer(*npc, *player, range);
                }
            }
            result.actors.push_back(std::move(actor));
        }
        return result;
    }

}
