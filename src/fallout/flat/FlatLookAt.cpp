// Flat head tracking through Papyrus. See FlatLookAt.h.

#include "fallout/flat/FlatLookAt.h"

#include "adapters/commonlib_actions.hpp"

#include <bit>

namespace synth {

    namespace {
        // Papyrus guard: true only while argToken is the newest command for the actor, so a call that
        // runs late after a release (or a release that runs after a new look) does nothing.
        bool currentLookAt(std::monostate, std::int32_t argActorId, std::int32_t argToken) {
            return HeadTracking::get().isCurrent(std::bit_cast<std::uint32_t>(argActorId), argToken);
        }

        // The live actor for argActor, only when it is still the exact actor SYNTH copied this playthrough.
        RE::Actor* liveActor(const HeadTracking::Actor& argActor) {
            if (argActor.formId == 0 || argActor.playthroughId != adapters::commonlib::playthrough_id()) return nullptr;
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(argActor.formId);
            if (!actor || actor->IsDeleted()) return nullptr;
            auto plugin = adapters::commonlib::origin_plugin(*actor);
            if (plugin.empty() && actor->GetFormID() == HeadTracking::PLAYER_FORM_ID) plugin = "Fallout4.esm";
            return adapters::commonlib::plugin_name_equal(plugin, argActor.originPlugin) ? actor : nullptr;
        }
    }

    bool FlatLookAt::bind(RE::BSScript::IVirtualMachine& argVm) {
        // One native; the look-at itself is ordinary Papyrus in SYNTHWait.psc.
        return argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "CurrentLookAt", currentLookAt, false));
    }

    bool FlatLookAt::apply(const HeadTracking::Command& argCommand) {
        // A look-at needs a loaded, living NPC and a target in the same loaded area. A release only needs the
        // actor to still be the one SYNTH turned; an unloaded actor drops its look-at with its 3D anyway.
        auto* actor = liveActor(argCommand.actor);
        if (!actor || actor == RE::PlayerCharacter::GetSingleton()) return false;
        const auto actorId = std::bit_cast<std::int32_t>(actor->GetFormID());
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        if (!vm) return false;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        if (argCommand.kind == HeadTracking::Command::Kind::RELEASE) {
            return vm->DispatchStaticCall("SYNTHWait", "ClearLookAtByFormId", callback, actorId, argCommand.token);
        }
        auto* target = liveActor(argCommand.target);
        if (!target || target == actor || actor->IsDisabled() || actor->IsDead(false) || !actor->Get3D() ||
            target->IsDisabled() || !target->Get3D() || adapters::commonlib::menu_mode_active()) return false;
        const auto* source = actor->GetParentCell();
        const auto* other = target->GetParentCell();
        if (!source || !other || (source != other && (source->IsInterior() || other->IsInterior() ||
            !source->worldSpace || source->worldSpace != other->worldSpace))) return false;
        return vm->DispatchStaticCall("SYNTHWait", "LookAtByFormIds", callback, actorId,
            std::bit_cast<std::int32_t>(target->GetFormID()), argCommand.token);
    }

}
