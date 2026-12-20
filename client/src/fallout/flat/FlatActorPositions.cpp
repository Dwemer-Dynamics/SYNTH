// Flat position read of Background Life NPCs. See FlatActorPositions.h.

#include "fallout/flat/FlatActorPositions.h"

#include "fallout/commonlib_capture.hpp"
#include "features/vision/NpcPerception.h"

#include <algorithm>
#include <charconv>
#include <chrono>
#include <exception>
#include <string_view>

namespace synth {

    namespace {
        namespace commonlib = adapters::commonlib;

        using Clock = std::chrono::steady_clock;
        struct DisplayedOffer {
            std::uint64_t generation, lifetime;
            std::uint32_t vendor;
            std::string plugin, playthrough;
            Clock::time_point observed;
            BglPositions::Quote lot;
        };
        std::optional<DisplayedOffer> recent;
        bool inBarter{};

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

        using Flash = Scaleform::GFx::Value;

        // Scaleform can return ActionScript numbers in any of three numeric representations.
        std::optional<std::uint32_t> whole(const Flash& argObject, const char* argKey) {
            Flash value;
            if (!argObject.IsObject() || !argObject.GetMember(argKey, &value)) return {};
            const double number = value.IsUInt() ? static_cast<double>(value.GetUInt()) :
                value.IsInt() ? static_cast<double>(value.GetInt()) : value.IsNumber() ? value.GetNumber() : -1.0;
            if (!(number >= 0 && number <= 2147483647 && number == static_cast<std::uint32_t>(number))) return {};
            return static_cast<std::uint32_t>(number);
        }

        // Read the same list the quantity confirmation uses. Never map a sorted row to a chest slot.
        std::optional<BglPositions::Quote> displayedLot(const RE::BarterMenu& argMenu) {
            Flash dialog, opened, list, side, entry, name, pending, field, text;
            if (!argMenu.menuObj.IsObject() || !argMenu.menuObj.GetMember("QuantityMenu_mc", &dialog) || !dialog.IsObject() ||
                !dialog.GetMember("opened", &opened) || !opened.IsBoolean() || !opened.GetBoolean() ||
                !dialog.GetMember("prevFocus", &list) || !list.IsDisplayObject() ||
                !list.GetMember("name", &side) || !side.IsString() || !side.GetString() ||
                !list.GetMember("selectedEntry", &entry) || !entry.IsObject() ||
                !entry.GetMember("text", &name) || !name.IsString() || !name.GetString() ||
                !dialog.GetMember("TotalValue_tf", &field) || !field.IsObject() ||
                !field.GetMember("text", &text) || !text.IsString() || !text.GetString()) return {};
            const std::string_view source{side.GetString()};
            const bool vendor = source == "ContainerList_mc";
            if (!vendor && source != "PlayerList_mc") return {};
            const auto index = whole(list, "selectedIndex");
            const auto available = whole(entry, "count");
            const auto count = whole(dialog, "quantity");
            if (!index || *index > 65535 || !available || !count || !*count || *count > *available ||
                (entry.GetMember("barterCount", &pending) && !pending.IsUndefined() && whole(entry, "barterCount") != 0)) return {};
            const std::string_view label{name.GetString()}, digits{text.GetString()};
            if (label.empty() || label.size() > 96 || label.find_first_of("<>\r\n") != label.npos ||
                digits.empty() || digits.size() > 10) return {};
            std::uint32_t total{};
            const auto end = digits.data() + digits.size();
            const auto parsed = std::from_chars(digits.data(), end, total);
            if (parsed.ec != std::errc{} || parsed.ptr != end || !total || total > 2147483647 || total % *count) return {};
            return BglPositions::Quote{std::string{label}, vendor, *index, *count, total};
        }

        // Only the current vendor and a stable, uncommitted quantity dialog can supply a quote.
        std::optional<BglPositions::Quote> barterQuote(RE::Actor& argActor) {
            using namespace std::string_view_literals;
            auto* ui = RE::UI::GetSingleton();
            if (!ui || ui->GetMenuOpen("LoadingMenu"sv) || ui->GetMenuOpen("PauseMenu"sv)) return {};
            const auto menu = ui->GetMenu<RE::BarterMenu>();
            auto* faction = argActor.vendorFaction;
            if (!menu || !faction) return {};
            const auto chest = menu->vendorChestRef.get();
            const auto player = RE::PlayerCharacter::GetSingleton();
            const auto owned = [&] {
                return menu->OnStack() && !menu->menuOpening && !menu->suppressed && !menu->confirmingTrade &&
                    menu->barteredItems.empty() && menu->vendorActor.get().get() == &argActor &&
                    argActor.vendorFaction == faction && chest && chest.get() == faction->vendorData.merchantContainer &&
                    !chest->IsDisabled() && !chest->IsDeleted() && menu->vendorChestRef.get().get() == chest.get() &&
                    menu->containerInv.inventoryRef.get().get() == chest.get() && player &&
                    menu->playerInv.inventoryRef.get().get() == player && !menu->containerInv.entriesInvalid &&
                    !menu->playerInv.entriesInvalid && menu->GetDisplayBarterValues();
            };
            if (!owned()) return {};
            const auto lot = displayedLot(*menu);
            if (!lot || lot != displayedLot(*menu) || !owned()) return {};
            return lot;
        }

        // Only a loaded vendor's effective faction chest. Do not initialize stock, read carried gear or open barter.
        void merchantStacks(RE::Actor& actor, BglPositions::Sample& sample) {
            auto* faction = actor.vendorFaction;
            if (!faction || !sample.loaded || sample.dead || commonlib::menu_mode_active()) return;
            const auto memberships = commonlib::faction_memberships(actor, actor.GetNPC());
            if (memberships.observation != "effective" || !std::ranges::any_of(memberships.factions, [&](const auto& member) {
                    return member.form_id == faction->GetFormID() && member.origin_plugin == commonlib::origin_plugin(*faction);
                })) return;
            auto* chest = faction->vendorData.merchantContainer;
            if (!chest || chest->IsDeleted() || chest->IsDisabled() || !chest->GetObjectReference() ||
                !chest->GetObjectReference()->Is(RE::ENUM_FORM_ID::kCONT) || commonlib::origin_plugin(*chest).empty() ||
                RE::TESForm::GetFormByID<RE::TESObjectREFR>(chest->GetFormID()) != chest) return;
            const auto inventory = commonlib::inventory_snapshot(*chest);
            if (actor.vendorFaction != faction || faction->vendorData.merchantContainer != chest) return;
            for (const auto& item : inventory.first) {
                if (item.equipped || item.form_id == 0x0000000F || item.form_id >= 0xFF000000 ||
                    item.display_name.starts_with("0x") || item.display_name.size() > 96) continue;
                sample.merchantStacks.push_back({item.display_name, item.count, item.value});
                if (sample.merchantStacks.size() == 6) break;
            }
        }
    }

    // Dialogue normally pauses here. Keep only a copied observation, never a menu or actor pointer.
    void FlatActorPositions::observeBarter(std::uint64_t argGeneration) {
        using namespace std::string_view_literals;
        const auto now = Clock::now();
        if (recent && (recent->generation != argGeneration || now - recent->observed >= std::chrono::seconds{30}))
            recent.reset();
        auto* ui = argGeneration ? RE::UI::GetSingleton() : nullptr;
        if (!ui || !ui->GetMenuOpen("BarterMenu"sv)) {
            inBarter = false;
            return;
        }
        if (!inBarter) recent.reset();
        inBarter = true;
        const auto menu = ui->GetMenu<RE::BarterMenu>();
        if (!menu || !commonlib::world_ready_for_capture()) {
            recent.reset();
            return;
        }
        const auto vendor = menu->vendorActor.get();
        const auto lifetime = commonlib::save_context_store.lifetime();
        if (!vendor || !lifetime) {
            recent.reset();
            return;
        }
        const auto id = vendor->GetFormID();
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(id);
        if (!actor || actor != vendor.get() || actor->IsDeleted() || actor->IsDisabled() || !actor->Get3D() || actor->IsDead(false)) {
            recent.reset();
            return;
        }
        if (recent && (recent->vendor != id || recent->lifetime != lifetime)) recent.reset();
        // Closing the quantity popup leaves the last observed offer as history only.
        if (auto lot = barterQuote(*actor)) {
            try {
                recent = DisplayedOffer{argGeneration, lifetime, id, commonlib::origin_plugin(*actor),
                    commonlib::playthrough_id(), now, *lot};
            } catch (const std::exception&) {
                recent.reset();
            }
        }
    }

    std::optional<BglPositions::Read> FlatActorPositions::read(std::span<const BglPositions::Target> argTargets) {
        BglPositions::Read result;
        const auto lifetime = commonlib::save_context_store.lifetime();
        const bool barter = argTargets.size() == 1 && argTargets.front().merchantGeneration && argTargets.front().quantityDialog;
        if (!argTargets.empty() && argTargets.front().merchantGeneration &&
            (!lifetime || !commonlib::world_ready_for_capture() || (!barter && commonlib::menu_mode_active()))) return std::nullopt;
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
            if (target.merchantGeneration && commonlib::origin_plugin(*actor) == target.originPlugin) {
                if (target.recentOffer) {
                    if (recent && sample.loaded && !sample.dead && recent->generation == target.merchantGeneration &&
                        recent->lifetime == lifetime && recent->vendor == target.formId &&
                        recent->plugin == target.originPlugin && recent->playthrough == result.playthroughId) {
                        const auto age = std::chrono::duration_cast<std::chrono::milliseconds>(Clock::now() - recent->observed);
                        if (age.count() >= 0 && age.count() < 30000) {
                            result.quote = recent->lot;
                            result.quote->ageMs = static_cast<std::uint32_t>(age.count());
                        }
                    }
                } else if (!barter) merchantStacks(*actor, sample);
                else if (sample.loaded && !sample.dead) result.quote = barterQuote(*actor);
            }
            result.samples.push_back(std::move(sample));
        }
        if (!argTargets.empty() && argTargets.front().merchantGeneration &&
            (lifetime != commonlib::save_context_store.lifetime() || result.playthroughId != commonlib::playthrough_id()))
            return std::nullopt;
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
