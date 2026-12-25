// Flat position read of Background Life NPCs. See FlatActorPositions.h.

#include "fallout/flat/FlatActorPositions.h"

#include "fallout/commonlib_capture.hpp"
#include "features/bgl/BglMerchantRestock.h"
#include "features/vision/NpcPerception.h"

#include <RE/S/Setting.h>
#include <RE/T/TESObjectCONT.h>

#include <algorithm>
#include <charconv>
#include <chrono>
#include <exception>
#include <string_view>

namespace synth {

    namespace {
        namespace commonlib = adapters::commonlib;

        using Clock = std::chrono::steady_clock;
        struct PastLot {
            Clock::time_point observed;
            BglPositions::Quote lot;
        };
        struct DisplayedOffer {
            std::uint64_t generation, lifetime;
            std::uint32_t vendor;
            std::string plugin, playthrough;
            Clock::time_point observed;
            BglPositions::Quote lot;
            std::vector<PastLot> previous{};
        };
        std::optional<DisplayedOffer> recent, selection, candidate;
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

        // Follow the stock list press arguments. A list row is never a chest index or an inventory token.
        std::optional<BglPositions::Quote> selectedUnit(RE::BarterMenu& menu) {
            Flash dialog, opened, stage, list, side, entries, entry, name, pending;
            if (!menu.menuObj.IsObject() || !menu.menuObj.GetMember("QuantityMenu_mc", &dialog) || !dialog.IsObject() ||
                !dialog.GetMember("opened", &opened) || !opened.IsBoolean() || opened.GetBoolean() ||
                !menu.menuObj.GetMember("stage", &stage) || !stage.IsDisplayObject() ||
                !stage.GetMember("focus", &list) || !list.IsDisplayObject() ||
                !list.GetMember("name", &side) || !side.IsString() || !side.GetString() ||
                !list.GetMember("entryList", &entries) || !entries.IsArray() ||
                !list.GetMember("selectedEntry", &entry) || !entry.IsObject() ||
                !entry.GetMember("text", &name) || !name.IsString() || !name.GetString()) return {};
            const std::string_view source{side.GetString()}, label{name.GetString()};
            const bool vendor = source == "ContainerList_mc";
            if ((!vendor && source != "PlayerList_mc") || label.empty() || label.size() > 96 ||
                label.find_first_of("<>\r\n") != label.npos) return {};
            const auto index = whole(list, "selectedIndex");
            const auto available = whole(entry, "count");
            const auto& inventory = vendor ? menu.containerInv : menu.playerInv;
            if (!index || *index > 65535 || *index >= entries.GetArraySize() || *index >= inventory.stackedEntries.size() ||
                whole(menu.menuObj, "selectedIndex") != index || !available || !*available ||
                (entry.GetMember("barterCount", &pending) && !pending.IsUndefined() && whole(entry, "barterCount") != 0) ||
                !menu.GetInventoryItemByListIndex(vendor, *index)) return {};
            const auto price = menu.GetItemValue(*index, vendor);
            if (!price || price > 2147483647) return {};
            return BglPositions::Quote{std::string{label}, vendor, *index, 1, price};
        }

        // Both reads must describe the same row while the same uncommitted menu owns the inventory.
        std::optional<BglPositions::Quote> barterQuote(RE::Actor& argActor, bool selected = false) {
            using namespace std::string_view_literals;
            auto* ui = RE::UI::GetSingleton();
            if (!ui || ui->GetMenuOpen("LoadingMenu"sv) || ui->GetMenuOpen("PauseMenu"sv) || ui->GetMenuOpen("MessageBoxMenu"sv)) return {};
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
            const auto read = [&] { return selected ? selectedUnit(*menu) : displayedLot(*menu); };
            const auto lot = read();
            if (!lot || !owned() || lot != read() || !owned()) return {};
            return lot;
        }

        // Only a loaded vendor's effective faction chest. When restock is requested, evaluate
        // BglMerchantRestock before reading the chest and call ResetInventory(false) only when due.
        void merchantStacks(RE::Actor& actor, BglPositions::Sample& sample, bool request_restock,
                            std::optional<bool>& top_restock) {
            using namespace std::string_view_literals;
            auto* faction = actor.vendorFaction;
            if (!faction || sample.dead) return;
            auto* ui = RE::UI::GetSingleton();
            const bool inv_menu = ui != nullptr && (ui->GetMenuOpen("BarterMenu"sv) ||
                ui->GetMenuOpen("ContainerMenu"sv) || ui->GetMenuOpen("GiftMenu"sv));
            if (inv_menu || commonlib::menu_mode_active()) {
                if (request_restock) {
                    sample.restock = false;
                    if (!top_restock.has_value()) top_restock = false;
                }
                return;
            }
            const auto memberships = commonlib::faction_memberships(actor, actor.GetNPC());
            if (memberships.observation != "effective" || !std::ranges::any_of(memberships.factions, [&](const auto& member) {
                    return member.form_id == faction->GetFormID() && member.origin_plugin == commonlib::origin_plugin(*faction);
                })) return;
            auto* chest = faction->vendorData.merchantContainer;
            if (!chest || chest->IsDeleted() || chest->IsDisabled() || !chest->GetObjectReference() ||
                !chest->GetObjectReference()->Is(RE::ENUM_FORM_ID::kCONT) || commonlib::origin_plugin(*chest).empty() ||
                RE::TESForm::GetFormByID<RE::TESObjectREFR>(chest->GetFormID()) != chest) return;
            if (request_restock) {
                const auto* cont_base = chest->GetObjectReference()->As<RE::TESObjectCONT>();
                const bool respawn = cont_base != nullptr &&
                    (cont_base->data.contFlags & static_cast<std::int8_t>(RE::TESObjectCONT::Flags::kRespawn)) != 0;
                const auto* cell = chest->GetParentCell();
                const bool cell_attached = cell != nullptr && cell->IsAttached();
                const auto* calendar = RE::Calendar::GetSingleton();
                const float today = calendar
                    ? (calendar->gameDaysPassed ? calendar->gameDaysPassed->value : calendar->rawDaysPassed)
                    : -1.0F;
                float refill_days = BglMerchantRestock::FALLBACK_DAYS;
                if (auto* gs = RE::GameSettingCollection::GetSingleton()) {
                    if (const auto* setting = gs->GetSetting("iDaysToRespawnVendor"sv);
                        setting && setting->GetType() == RE::Setting::SETTING_TYPE::kInt && setting->GetInt() > 0) {
                        refill_days = static_cast<float>(setting->GetInt());
                    }
                }
                const auto outcome = BglMerchantRestock::get().evaluate(
                    chest->GetFormID(), today, respawn, cell_attached, inv_menu, refill_days);
                const bool did_restock = outcome == BglMerchantRestock::Outcome::restocked;
                if (did_restock) {
                    chest->ResetInventory(false);
                    REX::INFO("SYNTH bgl_merchant_restocked container={:08X} day={:.2f}", chest->GetFormID(), today);
                }
                sample.restock = did_restock;
                if (!top_restock.has_value() || did_restock) top_restock = did_restock;
            }
            if (!sample.loaded && !request_restock) return;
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
        if (selection && (selection->generation != argGeneration || now - selection->observed >= std::chrono::seconds{30}))
            selection.reset();
        auto* ui = argGeneration ? RE::UI::GetSingleton() : nullptr;
        if (!ui || !ui->GetMenuOpen("BarterMenu"sv)) {
            candidate.reset();
            inBarter = false;
            return;
        }
        if (!inBarter) {
            recent.reset();
            selection.reset();
        }
        inBarter = true;
        auto previous = std::move(candidate);
        candidate.reset();
        selection.reset();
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
        // Require consecutive frames from the same vendor. Never expose a moving cursor or a stale selection.
        if (auto unit = barterQuote(*actor, true)) {
            try {
                candidate = DisplayedOffer{argGeneration, lifetime, id, commonlib::origin_plugin(*actor),
                    commonlib::playthrough_id(), now, *unit};
                if (previous && previous->generation == argGeneration && previous->lifetime == lifetime &&
                    previous->vendor == id && previous->plugin == candidate->plugin &&
                    previous->playthrough == candidate->playthrough && previous->lot == *unit)
                    selection = candidate;
            } catch (const std::exception&) {
                candidate.reset();
            }
            return;
        }
        // Closing the quantity popup leaves the last observed offer as history only.
        if (auto lot = barterQuote(*actor)) {
            try {
                const auto plugin = commonlib::origin_plugin(*actor);
                const auto playthrough = commonlib::playthrough_id();
                if (!recent || recent->plugin != plugin || recent->playthrough != playthrough) {
                    recent = DisplayedOffer{argGeneration, lifetime, id, plugin, playthrough, now, *lot};
                    return;
                }
                // Keep four distinct displays newest first. A held popup refreshes only its own timestamp.
                if (recent->lot != *lot) {
                    auto& prior = recent->previous;
                    std::erase_if(prior, [&](const PastLot& entry) { return entry.lot == *lot; });
                    if (prior.size() == 3) prior.pop_back();
                    prior.insert(prior.begin(), PastLot{recent->observed, recent->lot});
                    recent->lot = *lot;
                }
                recent->observed = now;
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
                if (target.merchantHistory) merchantStacks(*actor, sample, target.restock, result.restock);
                if (target.selectedPrice) {
                    if (selection && sample.loaded && !sample.dead && selection->generation == target.merchantGeneration &&
                        selection->lifetime == lifetime && selection->vendor == target.formId &&
                        selection->plugin == target.originPlugin && selection->playthrough == result.playthroughId) {
                        const auto age = std::chrono::duration_cast<std::chrono::milliseconds>(Clock::now() - selection->observed);
                        if (age.count() >= 0 && age.count() < 30000) {
                            result.quote = selection->lot;
                            result.quote->ageMs = static_cast<std::uint32_t>(age.count());
                        }
                    }
                } else if (target.recentOffer) {
                    if (recent && sample.loaded && !sample.dead && recent->generation == target.merchantGeneration &&
                        recent->lifetime == lifetime && recent->vendor == target.formId &&
                        recent->plugin == target.originPlugin && recent->playthrough == result.playthroughId) {
                        const auto now = Clock::now();
                        const auto append = [&](Clock::time_point observed, BglPositions::Quote lot) {
                            const auto age = std::chrono::duration_cast<std::chrono::milliseconds>(now - observed);
                            if (age.count() < 0 || age.count() >= 30000) return;
                            lot.ageMs = static_cast<std::uint32_t>(age.count());
                            if (target.merchantHistory) result.history.push_back(std::move(lot));
                            else result.quote = std::move(lot);
                        };
                        append(recent->observed, recent->lot);
                        if (target.merchantHistory) {
                            for (const auto& entry : recent->previous) append(entry.observed, entry.lot);
                        }
                    }
                } else if (!barter) merchantStacks(*actor, sample, target.restock, result.restock);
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
        try {
            result.playthroughId = commonlib::playthrough_id();
        } catch (const std::exception&) {
            return std::nullopt;
        }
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
        try {
            if (result.playthroughId != commonlib::playthrough_id() || lifetime != commonlib::save_context_store.lifetime())
                return std::nullopt;
        } catch (const std::exception&) {
            return std::nullopt;
        }
        return result;
    }

}
