// Flat position read of Background Life NPCs. See FlatActorPositions.h.

#include "fallout/flat/FlatActorPositions.h"

#include "fallout/commonlib_capture.hpp"
#include "features/vision/NpcPerception.h"

#include <algorithm>
#include <exception>
#include <string_view>

namespace synth {

    namespace {
        namespace commonlib = adapters::commonlib;

        bool samePlugin(std::string_view argLeft, std::string_view argRight) {
            const auto fold = [](unsigned char argChar) { return argChar >= 'A' && argChar <= 'Z' ? argChar + ('a' - 'A') : argChar; };
            return std::ranges::equal(argLeft, argRight, [&](unsigned char argA, unsigned char argB) { return fold(argA) == fold(argB); });
        }

        // A form the sample can name: its run-time ID, the plugin that defines it and its name. A runtime-created form has
        // no plugin and is left out, since the server could not tell it from another save's.
        BglPositions::Form form(const RE::TESForm* argForm) {
            if (argForm == nullptr) return {};
            auto plugin = commonlib::origin_plugin(*argForm);
            if (plugin.empty()) return {};
            return {argForm->GetFormID(), std::move(plugin), NpcPerception::cleanName(std::string{RE::TESFullName::GetFullName(*argForm)})};
        }
    }

    std::optional<BglPositions::Read> FlatActorPositions::read(std::span<const BglPositions::Target> argTargets) {
        BglPositions::Read result;
        try {
            result.playthroughId = commonlib::playthrough_id();
        } catch (const std::exception&) {
            return std::nullopt;
        }
        for (std::size_t index = 0; index < argTargets.size() && index < BglPositions::MAX_ACTORS; ++index) {
            const auto& target = argTargets[index];
            // The player (0x00000014) is answered like any NPC: the server's map asks where the player is.
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(target.formId);
            if (actor == nullptr || actor->IsDeleted() || !samePlugin(commonlib::origin_plugin(*actor), target.originPlugin)) {
                result.missing.push_back(index);
                continue;
            }
            BglPositions::Sample sample;
            sample.formId = actor->GetFormID();
            sample.originPlugin = target.originPlugin;
            sample.loaded = actor->Get3D() != nullptr && !actor->IsDisabled();
            sample.dead = actor->IsDead(false);
            const auto position = actor->GetPosition();
            sample.x = position.x;
            sample.y = position.y;
            sample.z = position.z;
            // An unloaded persistent NPC keeps the cell the game last placed it in; a worldspace's persistent cell is an
            // exterior with its worldspace, so the server still gets the worldspace and the coordinates.
            if (const auto* cell = actor->GetParentCell(); cell != nullptr) {
                sample.interior = cell->IsInterior();
                sample.cell = form(cell);
                if (!sample.interior) sample.worldspace = form(cell->worldSpace);
            }
            sample.location = form(actor->GetCurrentLocation());
            if (!BglPositions::validPosition(sample)) {
                result.missing.push_back(index);
                continue;
            }
            result.samples.push_back(std::move(sample));
        }
        return result;
    }

    std::optional<BglPositions::Read> FlatActorPositions::snapshot(std::span<const BglPositions::Target> targets) {
        if (targets.empty() || targets.size() > BglPositions::MAX_ACTORS) return std::nullopt;
        BglPositions::Read result;
        const auto lifetime = commonlib::save_context_store.lifetime();
        if (!lifetime) return std::nullopt;
        result.playthroughId = commonlib::playthrough_id();
        for (std::size_t index = 0; index < targets.size(); ++index) {
            const auto& target = targets[index];
            if (!target.formId || target.formId == 0x14 || target.formId >= 0xFF000000u) return std::nullopt;
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(target.formId);
            if (!actor || actor->IsDeleted()) {
                result.missing.push_back(index);
                continue;
            }
            const auto* file = actor->GetFile(0);
            if (!file) {
                result.missing.push_back(index);
                continue;
            }
            BglPositions::Sample sample;
            sample.formId = actor->GetFormID();
            sample.originPlugin = std::string{file->GetFilename()};
            if (sample.formId != target.formId || sample.originPlugin != target.originPlugin) return std::nullopt;
            sample.loaded = actor->Get3D() != nullptr && !actor->IsDisabled();
            sample.dead = actor->IsDead(false);
            const auto position = actor->GetPosition();
            sample.x = position.x;
            sample.y = position.y;
            sample.z = position.z;
            // An unloaded persistent NPC keeps the cell the game last placed it in; a worldspace's persistent cell is an
            // exterior with its worldspace, so the server still gets the worldspace and the coordinates.
            if (const auto* cell = actor->GetParentCell(); cell != nullptr) {
                sample.interior = cell->IsInterior();
                sample.cell = form(cell);
                if (!sample.interior) sample.worldspace = form(cell->worldSpace);
            }
            sample.location = form(actor->GetCurrentLocation());
            if (!BglPositions::validPosition(sample)) return std::nullopt;
            result.samples.push_back(std::move(sample));
        }
        if (result.playthroughId != commonlib::playthrough_id() || lifetime != commonlib::save_context_store.lifetime()) return std::nullopt;
        return result;
    }

}
