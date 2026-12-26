// Flat Create Character placement. See FlatCharacterSpawn.h.

#include "fallout/flat/FlatCharacterSpawn.h"

#include "core/runtime_actors.hpp"
#include "fallout/commonlib_actions.hpp"
#include "fallout/flat/flat_menu_pause.hpp"
#include "features/npcs/NpcTravel.h"

#include <algorithm>
#include <array>
#include <bit>
#include <string>
#include <string_view>

namespace synth {

    namespace {
        // SYNTH.esp's Create Character bases start here, three per catalog face (normal, protected, essential).
        constexpr std::uint32_t CREATOR_FIRST = 0xD00;
        constexpr std::uint32_t CREATOR_MOST = 3 * 128;

        struct SlugMapping {
            std::string_view slug;
            std::string_view primaryName;
            std::string_view alternateName;
        };

        // Curated Commonwealth slugs from CharacterCreator::COMMONWEALTH_LOCATIONS mapped to Fallout4.esm BGSLocation names.
        constexpr std::array<SlugMapping, 31> COMMONWEALTH_SLUGS{{
            {"sanctuary_hills", "Sanctuary Hills", "SanctuaryLocation"},
            {"red_rocket", "Red Rocket Truck Stop", "Red Rocket"},
            {"abernathy_farm", "Abernathy Farm", "AbernathyFarmLocation"},
            {"diamond_city", "Diamond City Market", "Diamond City"},
            {"goodneighbor", "Goodneighbor", "GoodneighborLocation"},
            {"bunker_hill", "Bunker Hill", "BunkerHillLocation"},
            {"vault_81", "Vault 81", "Vault81Location"},
            {"covenant", "Covenant", "CovenantLocation"},
            {"the_castle", "The Castle", "TheCastleLocation"},
            {"starlight_drive_in", "Starlight Drive-In", "StarlightDriveInLocation"},
            {"tenpines_bluff", "Tenpines Bluff", "TenpinesBluffLocation"},
            {"graygarden", "Graygarden", "GraygardenLocation"},
            {"oberland_station", "Oberland Station", "OberlandStationLocation"},
            {"hangmans_alley", "Hangman's Alley", "Hangmans Alley"},
            {"the_slog", "The Slog", "TheSlogLocation"},
            {"finch_farm", "Finch Farm", "FinchFarmLocation"},
            {"county_crossing", "County Crossing", "CountyCrossingLocation"},
            {"nordhagen_beach", "Nordhagen Beach", "NordhagenBeachLocation"},
            {"taffington_boathouse", "Taffington Boathouse", "TaffingtonBoathouseLocation"},
            {"greentop_nursery", "Greentop Nursery", "GreentopNurseryLocation"},
            {"outpost_zimonja", "Outpost Zimonja", "OutpostZimonjaLocation"},
            {"sunshine_tidings", "Sunshine Tidings Co-op", "SunshineTidingsLocation"},
            {"egret_tours_marina", "Egret Tours Marina", "EgretToursMarinaLocation"},
            {"jamaica_plain", "Jamaica Plain", "JamaicaPlainLocation"},
            {"somerville_place", "Somerville Place", "SomervillePlaceLocation"},
            {"warwick_homestead", "Warwick Homestead", "WarwickHomesteadLocation"},
            {"spectacle_island", "Spectacle Island", "SpectacleIslandLocation"},
            {"kingsport_lighthouse", "Kingsport Lighthouse", "KingsportLighthouseLocation"},
            {"croup_manor", "Croup Manor", "CroupManorLocation"},
            {"coastal_cottage", "Coastal Cottage", "CoastalCottageLocation"},
            {"murkwater", "Murkwater Construction Site", "MurkwaterConstructionSiteLocation"},
        }};

        bool asciiEqualIgnoreCase(std::string_view argLeft, std::string_view argRight) noexcept {
            if (argLeft.size() != argRight.size()) return false;
            return std::equal(argLeft.begin(), argLeft.end(), argRight.begin(), [](char a, char b) {
                const auto lower = [](char c) { return c >= 'A' && c <= 'Z' ? static_cast<char>(c - 'A' + 'a') : c; };
                return lower(a) == lower(b);
            });
        }

        // Papyrus guard: true only while argTicket is the running placement.
        bool currentCreation(std::monostate, std::string_view argTicket) {
            return CharacterPlacement::get().current(argTicket);
        }

        // The script's answer: the new actor's FormID, or 0.
        void finishedCreation(std::monostate, std::string_view argTicket, std::int32_t argActor) {
            CharacterPlacement::get().finished(argTicket, std::bit_cast<std::uint32_t>(argActor));
        }

        // Resolves a BGSLocation by plugin-local FormID or curated Fallout4.esm slug.
        RE::BGSLocation* resolveLocation(RE::TESDataHandler& argData, const CharacterPlacement::LocationTarget& argTarget) {
            if (argTarget.isFormRef()) {
                auto* location = argData.LookupForm<RE::BGSLocation>(argTarget.localFormId, argTarget.plugin);
                return location && !location->IsDeleted() && !location->IsCreated() ? location : nullptr;
            }
            if (!argTarget.isSlug()) return nullptr;
            const auto found = std::ranges::find_if(COMMONWEALTH_SLUGS, [&](const SlugMapping& entry) {
                return entry.slug == argTarget.slug;
            });
            if (found == COMMONWEALTH_SLUGS.end()) return nullptr;
            for (auto* location : argData.GetFormArray<RE::BGSLocation>()) {
                if (!location || location->IsDeleted() || location->IsCreated()) continue;
                const auto* file = location->GetFile(0);
                if (!file || !adapters::commonlib::plugin_name_equal(file->GetFilename(), "Fallout4.esm")) continue;
                const char* fullName = location->GetFullName();
                const char* editorId = location->GetFormEditorID();
                if ((fullName && (asciiEqualIgnoreCase(fullName, found->primaryName) ||
                                  asciiEqualIgnoreCase(fullName, found->alternateName))) ||
                    (editorId && asciiEqualIgnoreCase(editorId, found->alternateName))) {
                    return location;
                }
            }
            return nullptr;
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

        // Moves the newly spawned actor to a validated Fallout 4 marker: directly in the same cell, or via
        // ObjectReference.MoveTo across cells. Never fabricates success when dispatch fails.
        bool moveActorToMarker(RE::Actor& argActor, RE::TESObjectREFR& argMarker) {
            try {
                if (argMarker.GetParentCell() && argMarker.GetParentCell() == argActor.GetParentCell()) {
                    argActor.SetPosition(argMarker.GetPosition(), true);
                    return true;
                }
                auto* game = RE::GameVM::GetSingleton();
                const auto vm = game ? game->GetVM() : nullptr;
                if (!vm) return false;
                const auto& handles = vm->GetObjectHandlePolicy();
                const auto actorHandle = handles.GetHandleForObject(RE::BSScript::GetVMTypeID<RE::Actor>(), static_cast<const void*>(&argActor));
                if (actorHandle == handles.EmptyHandle()) return false;
                const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
                return vm->DispatchMethodCall(actorHandle, "ObjectReference", "MoveTo", callback,
                                              static_cast<RE::TESObjectREFR*>(&argMarker), 0.0f, 0.0f, 0.0f, true);
            } catch (...) {
                return false;
            }
        }

        // Starts travel to a validated Fallout 4 destination marker through SYNTHWait.TravelByFormIds mode 4.
        bool startDestinationTravel(RE::Actor& argActor, RE::TESObjectREFR& argMarker) {
            try {
                auto ticket = NpcTravel::get().begin(argActor.GetFormID(), NpcTravel::Action::PLACE);
                if (!ticket) return false;
                auto* game = RE::GameVM::GetSingleton();
                const auto vm = game ? game->GetVM() : nullptr;
                const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
                if (!vm || !vm->DispatchStaticCall("SYNTHWait", "TravelByFormIds", callback, *ticket, std::int32_t{4},
                                                   std::bit_cast<std::int32_t>(argActor.GetFormID()),
                                                   std::bit_cast<std::int32_t>(argMarker.GetFormID()))) {
                    NpcTravel::get().finished(*ticket, NpcTravel::SCRIPT_BLOCKED, 0);
                    return false;
                }
                return true;
            } catch (...) {
                return false;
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
        if ((argRequest.location && !creationMarker(*data, *argRequest.location)) ||
            (argRequest.destination && !creationMarker(*data, *argRequest.destination))) {
            REX::INFO("SYNTH Create Character: placement refused, location or destination has no usable marker");
            return {0, {}, "invalid_params"};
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
            if (argRequest.location) {
                auto* marker = creationMarker(*data, *argRequest.location);
                complete &= marker != nullptr && moveActorToMarker(*actor, *marker);
            }
            if (argRequest.destination) {
                auto* destMarker = creationMarker(*data, *argRequest.destination);
                complete &= destMarker != nullptr && startDestinationTravel(*actor, *destMarker);
            }
            book.markApplied(argRequest.creationKey);
        }
        // Runtime actor registration names it next frame; the server links it to the created profile by its reference.
        (void)core::runtime_actor_store().want(actor->GetFormID());
        REX::INFO("SYNTH Create Character: actor {:08X} {} complete={} background={}", actor->GetFormID(),
                  argRepeated ? "repeated" : "placed", complete, argRequest.background);
        return CharacterPlacement::Receipt{actor->GetFormID(), complete};
    }

}
