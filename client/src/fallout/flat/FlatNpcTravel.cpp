// Flat NPC editor moves and lines. See FlatNpcTravel.h.

#include "fallout/flat/FlatNpcTravel.h"

#include "fallout/commonlib_actions.hpp"

#include <bit>
#include <charconv>

namespace synth {

    namespace {
        // Papyrus guard: true only while argTicket is the running move, so a late call of an earlier move does nothing.
        bool currentTravel(std::monostate, std::string_view argTicket) {
            return NpcTravel::get().current(argTicket);
        }

        // The script's answer, with the marker a Bring here placed (0 otherwise).
        void finishedTravel(std::monostate, std::string_view argTicket, std::int32_t argCode, std::int32_t argMarker) {
            NpcTravel::get().finished(argTicket, argCode, std::bit_cast<std::uint32_t>(argMarker));
        }

        // The named NPC when it is the actor of this playthrough that the plugin defines; never the player.
        RE::Actor* namedActor(const NpcTravel::Request& argRequest) {
            try {
                if (argRequest.playthroughId != adapters::commonlib::playthrough_id()) return nullptr;
            } catch (...) {
                return nullptr;  // No stable playthrough yet: nothing is moved.
            }
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(argRequest.formId);
            if (!actor || actor->IsDeleted() || actor == RE::PlayerCharacter::GetSingleton()) return nullptr;
            return adapters::commonlib::plugin_name_equal(adapters::commonlib::origin_plugin(*actor), argRequest.originPlugin)
                ? actor : nullptr;
        }

        // The game's teammate flag (bit 26 of the actor's boolean flags), as FlatNpcAction reads it.
        bool teammate(const RE::Actor& argActor) {
            return (argActor.niFlags.flags & (1u << 26)) != 0;
        }

        // Whether moving the NPC itself could break a quest, a scene, a wait or a companion: it is in a scene, held by a
        // quest alias, travelling with the player, waiting for the player, fighting or hostile. A busy lock counts as held.
        bool held(RE::Actor& argActor) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || argActor.IsInCombat() || argActor.GetHostileToActor(player) || teammate(argActor) ||
                (argActor.niFlags.flags & static_cast<std::uint32_t>(RE::Actor::BOOL_FLAGS::kScenePackage)) != 0 ||
                adapters::commonlib::FlatWaitPackage::explicit_wait_owned(argActor.GetFormID())) {
                return true;
            }
            if (const auto& extra = argActor.extraList) {
                const adapters::commonlib::TryReadLock lock{extra->extraRWLock};
                if (!lock.owns_lock() || extra->extraData.HasType(RE::ExtraAliasInstanceArray::TYPE)) return true;
            }
            return false;
        }
    }

    bool FlatNpcTravel::bind(RE::BSScript::IVirtualMachine& argVm) {
        return argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "CurrentTravel", currentTravel, false)) &&
               argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "FinishedTravel", finishedTravel, false));
    }

    std::optional<NpcTravel::Start> FlatNpcTravel::start(const NpcTravel::Request& argRequest) {
        using Outcome = NpcTravel::Outcome;
        using Action = NpcTravel::Action;
        auto* actor = namedActor(argRequest);
        if (!actor) return std::nullopt;
        const auto blocked = NpcTravel::Start{Outcome::BLOCKED, {}};
        auto* player = RE::PlayerCharacter::GetSingleton();
        // The game must be calm: no menu, the player in a cell and out of combat, the NPC placed, alive and enabled.
        if (!player || adapters::commonlib::menu_mode_active() || !player->GetParentCell() || player->IsInCombat() ||
            actor->IsDisabled() || actor->IsDead(false) || !actor->GetParentCell()) {
            return blocked;
        }
        auto& book = NpcTravel::get();
        const auto npc = actor->GetFormID();
        const auto marker = book.marker(npc);
        if (argRequest.action != Action::VISIT && held(*actor)) return blocked;
        if (argRequest.action == Action::RETURN && marker == 0) return NpcTravel::Start{Outcome::NO_RETURN, {}};
        if (argRequest.action == Action::TELEPORT && book.full(npc)) return NpcTravel::Start{Outcome::FULL, {}};
        auto ticket = book.begin(npc, argRequest.action);
        if (!ticket) return blocked;
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const std::int32_t mode = argRequest.action == Action::VISIT ? 0 : argRequest.action == Action::TELEPORT ? 1 : 2;
        if (!vm || !vm->DispatchStaticCall("SYNTHWait", "TravelByFormIds", callback, *ticket, mode,
                                           std::bit_cast<std::int32_t>(npc), std::bit_cast<std::int32_t>(marker))) {
            book.finished(*ticket, NpcTravel::SCRIPT_BLOCKED, 0);
            return blocked;
        }
        REX::INFO("SYNTH NPC editor: travel {} queued for {:08X}", mode, npc);
        return NpcTravel::Start{std::nullopt, std::move(*ticket)};
    }

    std::uint32_t FlatNpcTravel::placedForm(std::string_view argActor, std::string_view argPlugin) {
        const bool local = argActor.starts_with("local-");
        const auto digits = argActor.substr(local ? 6 : 2);
        std::uint32_t value{};
        if ((!local && !argActor.starts_with("0x")) ||
            std::from_chars(digits.data(), digits.data() + digits.size(), value, 16).ptr != digits.data() + digits.size())
            return 0;
        if (!local) return value;
        auto* data = RE::TESDataHandler::GetSingleton();
        return data ? data->LookupFormID(value, argPlugin) : 0;
    }

    RE::Actor* FlatNpcTravel::speaker(const NpcTravel::Request& argRequest) {
        // The dispatcher can run before this frame's cached menu flags refresh.
        if (adapters::commonlib::menu_mode_active()) return nullptr;
        auto* actor = namedActor(argRequest);
        if (!actor || actor->IsDisabled() || actor->IsDead(false) || !actor->Get3D()) return nullptr;
        return actor;
    }

}
