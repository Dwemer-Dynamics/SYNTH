// Flat Create Character placement. See FlatCharacterSpawn.h.

#include "fallout/flat/FlatCharacterSpawn.h"

#include "core/runtime_actors.hpp"
#include "fallout/commonlib_actions.hpp"
#include "fallout/commonlib_runtime_actors.hpp"
#include "fallout/flat/flat_menu.hpp"
#include "fallout/flat/flat_menu_pause.hpp"
#include "features/npcs/NpcTravel.h"

#include <bit>
#include <cmath>
#include <string>
#include <string_view>

namespace synth {

    namespace {
        // SYNTH.esp's Create Character bases start here, three per catalog face (normal, protected, essential).
        constexpr std::uint32_t CREATOR_FIRST = 0xD00;
        constexpr std::uint32_t CREATOR_MOST = 3 * 128;

        // Papyrus guard: true only while argTicket is the running placement.
        bool currentCreation(std::monostate, std::string_view argTicket) {
            return adapters::flat_menu::creator_focused() && CharacterPlacement::get().claimPlacement(argTicket);
        }

        // The script's answer: the new actor's FormID, or 0.
        void finishedCreation(std::monostate, std::string_view argTicket, std::int32_t argActor) {
            CharacterPlacement::get().finished(argTicket, std::bit_cast<std::uint32_t>(argActor));
        }

        // Papyrus guard: true only while argTicket is the running post-placement step.
        bool currentCreationStep(std::monostate, std::string_view argTicket) {
            return adapters::flat_menu::creator_focused() && CharacterPlacement::get().currentStep(argTicket);
        }

        // Post-placement step answer: whether the step succeeded.
        void finishedCreationStep(std::monostate, std::string_view argTicket, bool argOk) {
            CharacterPlacement::get().finishStep(argTicket, argOk);
        }

        // Resolves a BGSLocation strictly by exact plugin + local FormID.
        RE::BGSLocation* resolveLocation(RE::TESDataHandler& argData, const CharacterPlacement::LocationTarget& argTarget) {
            if (!argTarget.isFormRef()) return nullptr;
            auto* location = argData.LookupForm<RE::BGSLocation>(argTarget.localFormId, argTarget.plugin);
            return location && !location->IsDeleted() && !location->IsCreated() ? location : nullptr;
        }

        // The reference a Fallout 4 location is reached at: center marker, else world marker, else map marker.
        RE::TESObjectREFR* markerOf(RE::BGSLocation& argLocation) {
            const auto usable = [](RE::TESObjectREFR* ref) -> RE::TESObjectREFR* {
                return ref && !ref->IsDeleted() && !ref->IsDisabled() && ref->GetParentCell() != nullptr ? ref : nullptr;
            };
            const auto special = [&](std::string_view refTypeName) -> RE::TESObjectREFR* {
                for (const auto& entry : argLocation.specialRefs) {
                    if (entry.type && std::string_view{entry.type->formEditorID.c_str()} == refTypeName) {
                        if (auto* ref = usable(RE::TESForm::GetFormByID<RE::TESObjectREFR>(entry.refData.refID))) {
                            return ref;
                        }
                    }
                }
                return nullptr;
            };
            if (auto* center = special("LocationCenterMarker")) return center;
            if (const auto world = argLocation.worldLocMarker.get()) {
                if (auto* ref = usable(world.get())) return ref;
            }
            return special("MapMarkerRefType");
        }

        RE::TESObjectREFR* creationMarker(RE::TESDataHandler& argData, const CharacterPlacement::LocationTarget& argTarget) {
            auto* location = resolveLocation(argData, argTarget);
            return location ? markerOf(*location) : nullptr;
        }

        // PlaceAtMe can adjust a spawn to nearby free space. Cell identity alone cannot prove placement.
        bool atStartMarker(const RE::Actor& argActor, const RE::TESObjectREFR& argMarker) {
            const auto* actorCell = argActor.GetParentCell();
            const auto* markerCell = argMarker.GetParentCell();
            if (!actorCell || !markerCell) return false;
            if (actorCell != markerCell && (actorCell->IsInterior() || markerCell->IsInterior() ||
                !actorCell->worldSpace || actorCell->worldSpace != markerCell->worldSpace)) return false;
            const float distance = argActor.GetPosition().GetDistance(argMarker.GetPosition());
            return std::isfinite(distance) && distance <= 256.0f;
        }

        // Use the existing travel ticket, but wait for pathing before reporting an outcome.
        std::optional<std::string> startDestinationTravel(RE::Actor& argActor, RE::TESObjectREFR& argMarker) {
            try {
                auto ticket = NpcTravel::get().begin(argActor.GetFormID(), NpcTravel::Action::PLACE);
                if (!ticket) return std::nullopt;
                auto* game = RE::GameVM::GetSingleton();
                const auto vm = game ? game->GetVM() : nullptr;
                const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
                if (!vm || !CharacterPlacement::get().ownTravel(*ticket) ||
                    !vm->DispatchStaticCall("SYNTHWait", "TravelCreatedCharacter", callback, *ticket,
                                                   std::bit_cast<std::int32_t>(argActor.GetFormID()),
                                                   std::bit_cast<std::int32_t>(argMarker.GetFormID()))) {
                    NpcTravel::get().finished(*ticket, NpcTravel::SCRIPT_BLOCKED, 0);
                    return std::nullopt;
                }
                return ticket;
            } catch (...) {
                return std::nullopt;
            }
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

        // Use the same bounded inventory read as the native give-item action. A missing read is unverified.
        std::optional<std::uint64_t> itemCount(RE::Actor& actor, RE::TESBoundObject& object, bool requireWorn) {
            const auto stacks = adapters::commonlib::equipment_inventory(actor, object);
            if (!stacks) return std::nullopt;
            std::uint64_t count = 0;
            bool worn = false;
            for (const auto& item : stacks->items) {
                count += item.count;
                worn |= item.equipped;
            }
            if (requireWorn && !worn) return std::nullopt;
            return count;
        }

        // The placed actor when it is still there and comes from a SYNTH.esp Create Character base.
        RE::Actor* placedActor(std::uint32_t argActor) {
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(argActor);
            if (!core::runtime_form_id(argActor) || !actor || actor->IsDeleted()) return nullptr;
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
               argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "FinishedCreation", finishedCreation, false)) &&
               argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "CurrentCreationStep", currentCreationStep, false)) &&
               argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "FinishedCreationStep", finishedCreationStep, false));
    }

    CharacterPlacement::Start FlatCharacterSpawn::start(const CharacterPlacement::Request& argRequest) {
        try {
            if (argRequest.playthroughId != adapters::commonlib::playthrough_id()) return {0, {}, "invalid_params"};
        } catch (...) {
            return {0, {}, "failed"};  // No stable playthrough yet: nothing is placed.
        }
        auto& book = CharacterPlacement::get();
        if (!adapters::flat_menu::creator_focused() || !book.owns(argRequest.requestId)) return {0, {}, "failed"};
        if (const auto actor = book.placed(argRequest.creationKey)) {
            if (!placedActor(actor)) return {0, {}, "failed"};
            return {actor, {}, {}};
        }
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
        RE::TESObjectREFR* startMarker = nullptr;
        if (argRequest.location) {
            startMarker = creationMarker(*data, *argRequest.location);
            if (!startMarker) {
                REX::INFO("SYNTH Create Character: placement refused, start location has no usable marker");
                return {0, {}, "invalid_params"};
            }
        }
        if (argRequest.destination && !creationMarker(*data, *argRequest.destination)) {
            REX::INFO("SYNTH Create Character: placement refused, destination has no usable marker");
            return {0, {}, "invalid_params"};
        }
        auto ticket = book.begin(argRequest.creationKey);
        if (!ticket) return {0, {}, "busy"};
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const std::uint32_t startMarkerId = startMarker ? startMarker->GetFormID() : 0;
        if (!vm || !book.current(*ticket) || !vm->DispatchStaticCall("SYNTHWait", "CreateCharacterAtMarker", callback, *ticket,
                                           std::bit_cast<std::int32_t>(base->GetFormID()),
                                           std::bit_cast<std::int32_t>(startMarkerId))) {
            book.finished(*ticket, 0);
            REX::WARN("SYNTH Create Character: DispatchStaticCall failed for base {:08X}", base->GetFormID());
            return {0, {}, "failed"};
        }
        // Release our own SYNTHPause immediately so Papyrus CreateCharacterAtMarker (PlaceAtMe) executes in live frames.
        adapters::FlatMenuPause::sync(false);
        REX::INFO("SYNTH Create Character: placement queued from base {:08X} startMarker={:08X}", base->GetFormID(), startMarkerId);
        return {0, std::move(*ticket), {}};
    }

    std::optional<CharacterPlacement::Receipt> FlatCharacterSpawn::finish(const CharacterPlacement::Request& argRequest,
                                                                          std::uint32_t argActor, bool argRepeated) {
        auto* actor = placedActor(argActor);
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!actor || !data) return std::nullopt;
        auto& book = CharacterPlacement::get();
        if (!adapters::flat_menu::creator_focused() || !book.owns(argRequest.requestId) ||
            book.placed(argRequest.creationKey) != argActor || actor->GetObjectReference() != creatorBase(*data, argRequest)) {
            return std::nullopt;
        }
        // Mint through the normal runtime registry before answering, so both arrival orders carry the same actor UUID.
        auto& store = core::runtime_actor_store();
        if (!store.known(argActor)) {
            auto details = adapters::commonlib::runtime_actor_details(*actor);
            if (details) details->name = argRequest.name;
            const auto random = adapters::commonlib::system_random_identity();
            if (!details || !random || !store.mint(std::move(*details), *random)) return std::nullopt;
        }
        const auto runtimeId = store.id_for(argActor);
        if (!book.identify(argRequest.creationKey, runtimeId)) return std::nullopt;
        if (const auto recorded = book.claimCompletion(argRequest.creationKey)) {
            REX::INFO("SYNTH Create Character: actor {:08X} repeated complete={}", actor->GetFormID(), *recorded);
            return CharacterPlacement::Receipt{actor->GetFormID(), *recorded, {}, false, runtimeId};
        }
        bool complete = true;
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
            if (!book.owns(argRequest.requestId)) return std::nullopt;
            auto* object = recipeItem(*data, item);
            if (!object) {
                complete = false;
                continue;
            }
            try {
                const auto before = itemCount(*actor, *object, false);
                actor->AddObjectToContainer(object, RE::BSTSmartPointer<RE::ExtraDataList>{}, static_cast<std::int32_t>(item.count),
                                            nullptr, RE::ITEM_REMOVE_REASON::kNone);
                if (item.equip) {
                    complete &= equipment &&
                                equipment->EquipObject(actor, RE::BGSObjectInstance{object, nullptr}, 0, 1, nullptr, false, false,
                                                       false, true, false);
                }
                const auto after = itemCount(*actor, *object, item.equip);
                complete &= before && after && *after == *before + item.count;
            } catch (...) {
                complete = false;
            }
        }
        if (argRequest.location) {
            auto* startMarker = creationMarker(*data, *argRequest.location);
            complete &= startMarker != nullptr && atStartMarker(*actor, *startMarker);
        }
        std::string dispositionTicket;
        if (argRequest.disposition != CharacterPlacement::Disposition::NEUTRAL) {
            auto started = applyDisposition(argActor, argRequest.disposition);
            if (started) dispositionTicket = std::move(*started);
            else complete = false;
        }
        const bool requestTravel = argRequest.destination.has_value();
        if (dispositionTicket.empty() && !requestTravel) {
            book.recordCompletion(argRequest.creationKey, argActor, complete);
        }
        REX::INFO("SYNTH Create Character: actor {:08X} {} syncComplete={} dispositionPending={} travelPending={}",
                  actor->GetFormID(), argRepeated ? "repeated" : "placed", complete, !dispositionTicket.empty(), requestTravel);
        return CharacterPlacement::Receipt{actor->GetFormID(), complete, std::move(dispositionTicket), requestTravel, runtimeId};
    }

    std::optional<std::string> FlatCharacterSpawn::startTravel(std::uint32_t argActor,
                                                               const CharacterPlacement::LocationTarget& argTarget) {
        auto* actor = placedActor(argActor);
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!adapters::flat_menu::creator_focused() || !actor || !data || actor->IsInCombat()) return std::nullopt;
        auto* marker = creationMarker(*data, argTarget);
        return marker ? startDestinationTravel(*actor, *marker) : std::nullopt;
    }

    std::optional<std::string> FlatCharacterSpawn::applyDisposition(std::uint32_t argActor,
                                                                    CharacterPlacement::Disposition argDisposition) {
        if (argDisposition == CharacterPlacement::Disposition::NEUTRAL) return std::nullopt;
        auto* actor = placedActor(argActor);
        if (!actor) return std::nullopt;
        auto& book = CharacterPlacement::get();
        auto ticket = book.beginStep();
        if (!ticket) return std::nullopt;
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const std::int32_t code = argDisposition == CharacterPlacement::Disposition::FRIENDLY ? 1 : 2;
        if (!vm || !vm->DispatchStaticCall("SYNTHWait", "SetCharacterDispositionByFormIds", callback, *ticket,
                                           std::bit_cast<std::int32_t>(actor->GetFormID()), code)) {
            book.finishStep(*ticket, false);
            return std::nullopt;
        }
        return ticket;
    }

}
