// Flat head tracking through Papyrus. See FlatLookAt.h.

#include "fallout/flat/FlatLookAt.h"

#include "fallout/commonlib_actions.hpp"

#include <bit>
#include <exception>

namespace synth {

    namespace {
        // Papyrus guard: true only while argToken is the newest command for the actor, so a call that
        // runs late after a release (or a release that runs after a new look) does nothing.
        bool currentLookAt(std::monostate, std::int32_t argActorId, std::int32_t argToken) {
            return HeadTracking::get().isCurrent(std::bit_cast<std::uint32_t>(argActorId), argToken);
        }

        // Record ownership only after Papyrus resolved both forms and rechecked the subject.
        bool claimLookAt(std::monostate, std::int32_t argActorId, std::int32_t argToken) {
            return HeadTracking::get().claimLook(std::bit_cast<std::uint32_t>(argActorId), argToken);
        }

        void clearedLookAt(std::monostate, std::int32_t argActorId, std::int32_t argToken) {
            HeadTracking::get().cleared(std::bit_cast<std::uint32_t>(argActorId), argToken);
        }

        // The live actor for argActor, only when it is still the exact actor SYNTH copied this playthrough.
        RE::Actor* liveActor(const HeadTracking::Actor& argActor) {
            if (argActor.formId == 0) return nullptr;
            try {
                if (argActor.playthroughId != adapters::commonlib::playthrough_id()) return nullptr;
            } catch (const std::exception&) {
                return nullptr;
            }
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(argActor.formId);
            if (!actor || actor->IsDeleted()) return nullptr;
            auto plugin = adapters::commonlib::origin_plugin(*actor);
            if (plugin.empty() && actor->GetFormID() == HeadTracking::PLAYER_FORM_ID) plugin = "Fallout4.esm";
            return adapters::commonlib::plugin_name_equal(plugin, argActor.originPlugin) ? actor : nullptr;
        }
    }

    bool FlatLookAt::bind(RE::BSScript::IVirtualMachine& argVm) {
        return argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "CurrentLookAt", currentLookAt, false)) &&
               argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "ClaimLookAt", claimLookAt, false)) &&
               argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "ClearedLookAt", clearedLookAt, false));
    }

    HeadTracking::Result FlatLookAt::apply(const HeadTracking::Command& argCommand) {
        using Result = HeadTracking::Result;
        // Recheck identity and loaded 3D for clears and parked probes as well as turns.
        auto* actor = liveActor(argCommand.actor);
        if (!actor || actor == RE::PlayerCharacter::GetSingleton() || !actor->Get3D()) return Result::UNAVAILABLE;
        if (argCommand.kind == HeadTracking::Command::Kind::CHECK_LOADED) return Result::ACCEPTED;
        const auto actorId = std::bit_cast<std::int32_t>(actor->GetFormID());
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        if (!vm) return Result::REJECTED;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        if (argCommand.kind == HeadTracking::Command::Kind::RELEASE) {
            return vm->DispatchStaticCall("SYNTHWait", "ClearLookAtByFormId", callback, actorId, argCommand.token)
                ? Result::ACCEPTED : Result::REJECTED;
        }
        auto* target = liveActor(argCommand.target);
        if (!target || target == actor || actor->IsDisabled() || actor->IsDead(false) ||
            target->IsDisabled() || !target->Get3D() || adapters::commonlib::menu_mode_active()) return Result::REJECTED;
        const auto* source = actor->GetParentCell();
        const auto* other = target->GetParentCell();
        if (!source || !other || (source != other && (source->IsInterior() || other->IsInterior() ||
            !source->worldSpace || source->worldSpace != other->worldSpace))) return Result::REJECTED;
        return vm->DispatchStaticCall("SYNTHWait", "LookAtByFormIds", callback, actorId,
            std::bit_cast<std::int32_t>(target->GetFormID()), argCommand.token)
            ? Result::ACCEPTED : Result::REJECTED;
    }

}
