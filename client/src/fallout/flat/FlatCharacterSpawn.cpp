// Flat Create Character placement. See FlatCharacterSpawn.h.

#include "fallout/flat/FlatCharacterSpawn.h"

#include "core/runtime_actors.hpp"
#include "fallout/commonlib_actions.hpp"
#include "fallout/flat/flat_menu_pause.hpp"

#include <bit>
#include <string>

namespace synth {

    namespace {
        // SYNTH.esp's Create Character bases start here, three per catalog face (normal, protected, essential).
        constexpr std::uint32_t CREATOR_FIRST = 0xD00;
        constexpr std::uint32_t CREATOR_MOST = 3 * 128;

        // Papyrus guard: true only while argTicket is the running placement.
        bool currentCreation(std::monostate, std::string_view argTicket) {
            return CharacterPlacement::get().current(argTicket);
        }

        // The script's answer: the new actor's FormID, or 0.
        void finishedCreation(std::monostate, std::string_view argTicket, std::int32_t argActor) {
            CharacterPlacement::get().finished(argTicket, std::bit_cast<std::uint32_t>(argActor));
        }

        // The SYNTH.esp base that takes Traits from the Fallout4.esm donor with the requested protection; null when SYNTH.esp is
        // older than the catalog or overridden. The base itself states its donor, so no catalog order is assumed here.
        RE::TESNPC* creatorBase(RE::TESDataHandler& argData, const CharacterPlacement::Request& argRequest) {
            auto* donor = argData.LookupForm(argRequest.face, "Fallout4.esm");
            if (!donor) return nullptr;
            const bool wantProtected = argRequest.protection == CharacterPlacement::Protection::PROTECTED;
            const bool wantEssential = argRequest.protection == CharacterPlacement::Protection::ESSENTIAL;
            for (std::uint32_t local = CREATOR_FIRST; local < CREATOR_FIRST + CREATOR_MOST; ++local) {
                auto* base = argData.LookupForm<RE::TESNPC>(local, "SYNTH.esp");
                if (!base) break;
                if (base->baseTemplateForm == donor && base->IsProtected() == wantProtected && base->IsEssential() == wantEssential &&
                    base->IsFemale() == argRequest.female) {
                    return base;
                }
            }
            return nullptr;
        }

        // A recipe item: a Fallout4.esm apparel, weapon, ammunition, aid or misc record; worn items must be apparel.
        RE::TESBoundObject* recipeItem(RE::TESDataHandler& argData, const CharacterPlacement::Item& argItem) {
            auto* form = argData.LookupForm(argItem.local, "Fallout4.esm");
            if (!form || form->IsDeleted()) return nullptr;
            const auto type = form->GetFormType();
            if (argItem.equip ? type != RE::ENUM_FORM_ID::kARMO
                              : type != RE::ENUM_FORM_ID::kARMO && type != RE::ENUM_FORM_ID::kWEAP && type != RE::ENUM_FORM_ID::kAMMO &&
                                    type != RE::ENUM_FORM_ID::kALCH && type != RE::ENUM_FORM_ID::kMISC) {
                return nullptr;
            }
            return static_cast<RE::TESBoundObject*>(form);
        }

        // The placed actor when it is still there and comes from a SYNTH.esp Create Character base.
        RE::Actor* placedActor(std::uint32_t argActor) {
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(argActor);
            if (!actor || actor->IsDeleted()) return nullptr;
            auto* base = actor->GetObjectReference();
            return base && base->GetFormType() == RE::ENUM_FORM_ID::kNPC_ &&
                           adapters::commonlib::plugin_name_equal(adapters::commonlib::origin_plugin(*base), "SYNTH.esp")
                       ? actor : nullptr;
        }
    }

    bool FlatCharacterSpawn::available() {
        auto* data = RE::TESDataHandler::GetSingleton();
        return data && data->LookupForm<RE::TESNPC>(CREATOR_FIRST, "SYNTH.esp") != nullptr;
    }

    bool FlatCharacterSpawn::bind(RE::BSScript::IVirtualMachine& argVm) {
        return argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "CurrentCreation", currentCreation, false)) &&
               argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "FinishedCreation", finishedCreation, false));
    }

    CharacterPlacement::Start FlatCharacterSpawn::start(const CharacterPlacement::Request& argRequest) {
        try {
            if (argRequest.playthroughId != adapters::commonlib::playthrough_id()) return {0, {}, "invalid_params"};
        } catch (...) {
            return {0, {}, "failed"};  // No stable playthrough yet: nothing is placed.
        }
        auto& book = CharacterPlacement::get();
        if (const auto actor = book.placed(argRequest.creationKey); actor != 0 && placedActor(actor)) return {actor, {}, {}};
        if (book.running(argRequest.creationKey)) return {0, {}, "busy"};
        if (!argRequest.allowNew) return {0, {}, "failed"};
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!player || !data || !player->GetParentCell() || player->IsInCombat()) return {0, {}, "busy"};
        auto* base = creatorBase(*data, argRequest);
        if (!base) return {0, {}, "invalid_params"};
        for (const auto& item : argRequest.items) {
            if (!recipeItem(*data, item)) return {0, {}, "invalid_params"};
        }
        auto ticket = book.begin(argRequest.creationKey);
        if (!ticket) return {0, {}, "busy"};
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const std::int32_t disposition = argRequest.disposition == CharacterPlacement::Disposition::FRIENDLY  ? 1
                                         : argRequest.disposition == CharacterPlacement::Disposition::HOSTILE ? 2
                                                                                                              : 0;
        if (!vm || !vm->DispatchStaticCall("SYNTHWait", "CreateCharacterByFormIds", callback, *ticket,
                                           std::bit_cast<std::int32_t>(base->GetFormID()), disposition)) {
            book.finished(*ticket, 0);
            REX::WARN("SYNTH Create Character: DispatchStaticCall failed for base {:08X}", base->GetFormID());
            return {0, {}, "failed"};
        }
        // Release our own SYNTHPause immediately so Papyrus CreateCharacterByFormIds (PlaceAtMe) executes in live frames.
        adapters::FlatMenuPause::sync(false);
        REX::INFO("SYNTH Create Character: placement queued from base {:08X}", base->GetFormID());
        return {0, std::move(*ticket), {}};
    }

    std::optional<CharacterPlacement::Receipt> FlatCharacterSpawn::finish(const CharacterPlacement::Request& argRequest,
                                                                          std::uint32_t argActor, bool argRepeated) {
        auto* actor = placedActor(argActor);
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!actor || !data) return std::nullopt;
        bool complete = true;
        (void)argRepeated;
        auto& book = CharacterPlacement::get();
        if (!book.applied(argRequest.creationKey)) {
            try {
                if (!actor->extraList) actor->extraList = RE::make_smart<RE::ExtraDataList>();
                if (actor->extraList) actor->extraList->SetOverrideName(argRequest.name.c_str());
                const auto* shown = actor->GetDisplayFullName();
                complete = shown && argRequest.name == shown;
            } catch (...) {
                complete = false;
            }
            auto* equipment = RE::ActorEquipManager::GetSingleton();
            for (const auto& item : argRequest.items) {
                auto* object = recipeItem(*data, item);
                if (!object) {
                    complete = false;
                    continue;
                }
                try {
                    actor->AddObjectToContainer(object, RE::BSTSmartPointer<RE::ExtraDataList>{}, static_cast<std::int32_t>(item.count),
                                                nullptr, RE::ITEM_REMOVE_REASON::kNone);
                    if (item.equip) {
                        complete &= equipment &&
                                    equipment->EquipObject(actor, RE::BGSObjectInstance{object, nullptr}, 0, 1, nullptr, false, false,
                                                           false, true, false);
                    }
                } catch (...) {
                    complete = false;
                }
            }
            book.markApplied(argRequest.creationKey);
        }
        // Runtime actor registration names it next frame; the server links it to the created profile by its reference.
        (void)core::runtime_actor_store().want(actor->GetFormID());
        REX::INFO("SYNTH Create Character: actor {:08X} {} complete={}", actor->GetFormID(), argRepeated ? "repeated" : "placed",
                  complete);
        return CharacterPlacement::Receipt{actor->GetFormID(), complete};
    }

}
