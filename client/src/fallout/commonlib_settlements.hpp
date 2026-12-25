#pragma once

#include "fallout/commonlib_capture.hpp"
#include "protocol/v1_codec.hpp"

#include <array>
#include <chrono>
#include <cmath>
#include <cstdio>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

// The player's settlements for context.settlements.v1, read on the game thread from the game's own records with no
// script and no address, so flat and VR share it. A settlement is a BGSLocation with the Fallout4.esm keyword
// LocTypeWorkshopSettlement (00083C9A); its workbench is the location's WorkshopRefType (000234E9) special reference. The
// workbench carries the actor values WorkshopScript keeps: WorkshopPlayerOwnership (0000033C, 1 while the player owns it)
// and the ratings the workshop menu shows. The rating forms are the WorkshopParent quest's (0002058E) WorkshopRatings
// array in Fallout4.esm: Food 00000331, Happiness 00129157, Population 0012723E, Safety (defense) 00000333, Water
// 00000332, Beds 00000334.
namespace synth::adapters::commonlib {

class SettlementScan final {
public:
    static constexpr std::uint32_t settlement_keyword = 0x00083C9A;
    static constexpr std::uint32_t workshop_ref_type = 0x000234E9;
    static constexpr std::uint32_t player_ownership = 0x0000033C;
    // Population, happiness, food, water, defense (Safety), beds: the wire order.
    static constexpr std::array<std::uint32_t, 6> ratings{0x0012723E, 0x00129157, 0x00000331, 0x00000332, 0x00000333, 0x00000334};
    static constexpr std::array<std::uint32_t, 6> rating_limits{1000, 100, 10000, 10000, 10000, 1000};
    static constexpr auto refresh_interval = std::chrono::seconds{20};
    static constexpr std::size_t maximum_owned = 64;

    // Game thread: rescans owned settlements and their ratings at most every refresh_interval.
    static void refresh(core::SnapshotClock::time_point now) {
        {
            std::scoped_lock lock{mutex_};
            if (scanned_ && now < next_scan_) return;
            next_scan_ = now + refresh_interval;
        }
        std::vector<Entry> owned;
        auto* handler = RE::TESDataHandler::GetSingleton();
        auto* ownership = RE::TESForm::GetFormByID<RE::ActorValueInfo>(player_ownership);
        std::array<RE::ActorValueInfo*, 6> values{};
        bool values_found = ownership != nullptr;
        for (std::size_t index = 0; index < ratings.size(); ++index) {
            values[index] = RE::TESForm::GetFormByID<RE::ActorValueInfo>(ratings[index]);
            values_found = values_found && values[index] != nullptr;
        }
        if (handler && values_found) {
            for (auto* location : handler->GetFormArray<RE::BGSLocation>()) {
                if (!location || location->IsDeleted() || !settlement(*location)) continue;
                auto* workbench = workbench_of(*location);
                if (!workbench || workbench->IsDeleted() || !(workbench->GetActorValue(*ownership) > 0.0F)) continue;
                const auto* name = location->GetFullName();
                auto plugin = origin_plugin(*location);
                if (!name || *name == '\0' || plugin.empty()) continue;
                Entry entry{location->GetFormID(), workbench->GetFormID(), {bounded_label(name), form_text(location->GetFormID()), std::move(plugin)}, {}};
                for (std::size_t index = 0; index < ratings.size(); ++index) {
                    const auto value = workbench->GetActorValue(*values[index]);
                    entry.values[index] = std::isfinite(value) && value > 0.0F
                        ? std::min<std::uint32_t>(static_cast<std::uint32_t>(std::lround(value)), rating_limits[index]) : 0U;
                }
                if (entry.place.name.empty()) continue;
                owned.push_back(std::move(entry));
                if (owned.size() == maximum_owned) break;
            }
        }
        std::scoped_lock lock{mutex_};
        owned_ = std::move(owned);
        scanned_ = handler && values_found;
    }

    // Any thread: the last scan, with the ratings of the owned settlement the snapshot's location is in (or under).
    [[nodiscard]] static std::optional<protocol_native::Settlements> settlements(const core::RuntimeSnapshot& snapshot) {
        std::scoped_lock lock{mutex_};
        if (!scanned_) return std::nullopt;
        protocol_native::Settlements result;
        for (const auto& entry : owned_) {
            result.owned.push_back(entry.place);
            if (!result.current && inside(snapshot, entry))
                result.current = protocol_native::SettlementRatings{entry.place, entry.values[0], entry.values[1], entry.values[2],
                    entry.values[3], entry.values[4], entry.values[5]};
        }
        return result;
    }

    // Any thread: the owned settlement with this BGSLocation, for Send To Settlement's check before its script runs.
    [[nodiscard]] static bool owned(std::uint32_t location_form_id) {
        std::scoped_lock lock{mutex_};
        return std::ranges::any_of(owned_, [&](const Entry& entry) { return entry.location == location_form_id; });
    }

    // Game thread: the workbench of a settlement location, or null.
    [[nodiscard]] static RE::TESObjectREFR* workbench_of(const RE::BGSLocation& location) {
        for (const auto& special : location.specialRefs) {
            if (!special.type || special.type->GetFormID() != workshop_ref_type || special.refData.refID == 0) continue;
            return RE::TESForm::GetFormByID<RE::TESObjectREFR>(special.refData.refID);
        }
        return nullptr;
    }

    // Any thread: a new session or a load forgets the previous playthrough's settlements.
    static void clear() {
        std::scoped_lock lock{mutex_};
        owned_.clear();
        scanned_ = false;
        next_scan_ = {};
    }

private:
    struct Entry {
        std::uint32_t location{}, workbench{};
        protocol_native::SettlementRef place;
        std::array<std::uint32_t, 6> values{};
    };

    [[nodiscard]] static bool settlement(const RE::BGSLocation& location) {
        if (!location.keywords) return false;
        for (std::uint32_t index = 0; index < location.numKeywords; ++index)
            if (location.keywords[index] && location.keywords[index]->GetFormID() == settlement_keyword) return true;
        return false;
    }

    [[nodiscard]] static std::string form_text(std::uint32_t form_id) {
        char text[11]{};
        std::snprintf(text, sizeof(text), "0x%08X", form_id);
        return text;
    }

    [[nodiscard]] static std::string bounded_label(const char* name) {
        std::string text{name};
        if (text.size() > 128) text.resize(128);
        while (!text.empty() && (static_cast<unsigned char>(text.back()) & 0xC0U) == 0x80U) text.pop_back();
        if (!text.empty() && (static_cast<unsigned char>(text.back()) & 0x80U) != 0U) text.pop_back();
        return text;
    }

    // The player's location is the settlement, or the settlement is one of its parents (a house in Sanctuary).
    [[nodiscard]] static bool inside(const core::RuntimeSnapshot& snapshot, const Entry& entry) {
        const auto& world = snapshot.world();
        if (!world) return false;
        if (world->location_ref && world->location_ref->form_id == entry.location) return true;
        if (!world->location_ancestry || (entry.location >> 24) == 0xFFU) return false;
        const auto local = (entry.location >> 24) == 0xFEU ? entry.location & 0x0FFFU : entry.location & 0x00FFFFFFU;
        const core::LocalLocationIdentity wanted{entry.place.origin_plugin, local, {}};
        return std::ranges::any_of(world->location_ancestry->chain, [&](const auto& link) { return link.same_form(wanted); });
    }

    inline static std::mutex mutex_;
    inline static std::vector<Entry> owned_;
    inline static bool scanned_{};
    inline static core::SnapshotClock::time_point next_scan_{};
};

}  // namespace synth::adapters::commonlib
