#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/commonlib_capture.hpp"
#include "core/world_event.hpp"

#include <F4SE/F4SE.h>
#include <RE/B/BSTEvent.h>
#include <RE/I/ItemCrafted.h>
#include <RE/L/LocksPicked.h>
#include <RE/T/TESHarvestEvent.h>
#include <RE/T/TESLocationClearedEvent.h>
#include <RE/T/TerminalHacked.h>
#include <RE/W/Workshop.h>

#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <cstdint>
#include <map>
#include <mutex>
#include <optional>
#include <set>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters {

using namespace std::literals;

// Flat-only observers for the small deeds of context.world_events.detail.v1. Sinks copy IDs and return; names are read
// later in poll() on the game pump, like FlatWorldEvents.
//
// - lock_picked: the pinned LocksPicked source. Its event is empty and the lockpicking menu keeps no pinned target
//   reference, so the event carries no object and the server says "something locked".
// - terminal_hacked: the pinned TerminalHacked source; its handle names the terminal.
// - items_crafted: ItemCrafted fires once per item. One station visit becomes one event: up to 8 stacks with counts,
//   flushed once no crafting menu is open and nothing was crafted for craft_quiet.
// - location_cleared: the pinned TESLocationClearedEvent source. Kept only when the player stands in that location (or
//   one inside it) and only once per location per load, because a load can repeat old clears.
// - settlement_built (detail.v2): Workshop ItemPlaced, kept only while the workshop menu is open (settlers and scripts
//   place items too). One workshop visit becomes one event: up to 8 stacks with counts and the settlement's location,
//   flushed once the workshop menu is closed and nothing was placed for craft_quiet. Scrapping is not reported.
// - items_harvested (detail.v2): TESHarvestEvent, kept only when the player harvested. Harvests within harvest_window of
//   the first one become one event of up to 8 stacks.
class FlatDetailEvents final {
public:
    // Idempotent. Each source is optional; a missing one only leaves its kind silent.
    static void install() {
        if (installed_) return;
        installed_ = true;
        if (auto* locks = RE::LocksPicked::GetEventSource()) locks->RegisterSink(&lock_sink_);
        if (auto* terminals = RE::TerminalHacked::GetEventSource()) terminals->RegisterSink(&terminal_sink_);
        if (auto* cleared = RE::TESLocationClearedEvent::GetEventSource()) cleared->RegisterSink(&cleared_sink_);
        RE::ItemCrafted::RegisterSink(&craft_sink_);
        RE::Workshop::RegisterForItemPlaced(&placed_sink_);
        if (auto* harvest = RE::TESHarvestEvent::ItemHarvested::GetEventSource()) harvest->RegisterSink(&harvest_sink_);
        REX::INFO("SYNTH detail events: lock, terminal, crafting, cleared-location, workshop and harvest sinks installed");
    }

    // Not granted, turned off, a new save or session retirement: forget everything observed.
    static void reset() noexcept {
        {
            std::scoped_lock lock{mutex_};
            raw_count_ = 0;
        }
        craft_ = {};
        build_ = {};
        harvest_ = {};
        workshop_open_ = false;
        cleared_.clear();
    }

    // Game pump only. Appends at most the free room of the batch. `detail` and `detail_v2` are the server's grants; a kind
    // without its grant is dropped as observed.
    static void poll(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out, bool detail, bool detail_v2) {
        auto* ui = RE::UI::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!installed_ || !ui || !player) return;
        std::array<Raw, raw_capacity> raw{};
        std::size_t count = 0;
        {
            std::unique_lock lock{mutex_, std::try_to_lock};
            if (!lock.owns_lock()) return;
            count = raw_count_;
            std::copy_n(raw_.begin(), count, raw.begin());
            raw_count_ = 0;
        }
        // A placement counts while the workshop menu is open, or was on the previous poll (it may close in between).
        const bool workshop_open = ui->GetMenuOpen("WorkshopMenu"sv);
        const bool building = workshop_open || workshop_open_;
        workshop_open_ = workshop_open;
        for (std::size_t i = 0; i < count; ++i) {
            const auto& entry = raw[i];
            const bool v2 = entry.kind == RawKind::placed || entry.kind == RawKind::harvested;
            if (v2 ? !detail_v2 : !detail) continue;
            switch (entry.kind) {
                case RawKind::lock:
                    keep(base_event(core::WorldEventKind::lock_picked, now), out);
                    break;
                case RawKind::terminal: {
                    auto event = base_event(core::WorldEventKind::terminal_hacked, now);
                    if (const auto terminal = entry.terminal.get())
                        if (const auto* base = terminal->GetObjectReference()) event.object = named(*base, RE::TESFullName::GetFullName(*base));
                    keep(std::move(event), out);
                    break;
                }
                case RawKind::crafted: {
                    auto* recipe = RE::TESForm::GetFormByID<RE::BGSConstructibleObject>(entry.second);
                    const auto* item = recipe ? recipe->GetCreatedItem() : nullptr;
                    if (!item) break;
                    if (craft_.station != entry.first) flush_craft(now, out);
                    craft_.station = entry.first;
                    craft_.at = now;
                    craft_.items[item->GetFormID()] += std::max<std::uint32_t>(recipe->data.numConstructed, 1);
                    break;
                }
                case RawKind::cleared:
                    location_cleared(*player, entry.first, now, out);
                    break;
                case RawKind::placed: {
                    if (!building || !RE::TESForm::GetFormByID(entry.second)) break;
                    if (build_.workshop != entry.first) flush_build(now, out);
                    build_.workshop = entry.first;
                    build_.at = now;
                    auto& placed = build_.items[entry.second];
                    placed = std::min(placed + 1, core::world_count_limit);
                    break;
                }
                case RawKind::harvested: {
                    if (!RE::TESForm::GetFormByID(entry.second)) break;
                    if (harvest_.items.empty()) harvest_.at = now;
                    auto& gathered = harvest_.items[entry.second];
                    gathered = std::min(gathered + 1, core::world_count_limit);
                    break;
                }
            }
        }
        if (!detail_v2) {
            build_ = {};
            harvest_ = {};
        }
        if (!workshop_open && build_.workshop != 0 && now - build_.at >= craft_quiet) flush_build(now, out);
        if (!harvest_.items.empty() && now - harvest_.at >= harvest_window) flush_harvest(now, out);
        const bool crafting = ui->GetMenuOpen("ExamineMenu"sv) || ui->GetMenuOpen("CookingMenu"sv) ||
            ui->GetMenuOpen("PowerArmorModMenu"sv) || ui->GetMenuOpen("RobotModMenu"sv);
        if (!crafting && craft_.station != 0 && now - craft_.at >= craft_quiet) flush_craft(now, out);
    }

private:
    enum class RawKind : std::uint8_t { lock, terminal, crafted, cleared, placed, harvested };
    struct Raw final {
        RawKind kind{};
        // crafted: station base, recipe; cleared: location; placed: workshop reference, placed base; harvested: -, item
        std::uint32_t first{}, second{};
        RE::ObjectRefHandle terminal{};
    };
    struct Craft final {
        std::uint32_t station{};
        core::SnapshotClock::time_point at{};
        std::map<std::uint32_t, std::uint32_t> items;
    };
    // One workshop visit (settlement_built) or one gathering (items_harvested): base form ID to count.
    struct Batch final {
        std::uint32_t workshop{};
        core::SnapshotClock::time_point at{};
        std::map<std::uint32_t, std::uint32_t> items;
    };
    static constexpr std::size_t raw_capacity = 32;
    static constexpr auto craft_quiet = 3s;
    static constexpr auto harvest_window = 30s;

    static void record(const Raw& entry) noexcept {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock() || raw_count_ == raw_capacity) return;
        raw_[raw_count_++] = entry;
    }

    class LockSink final : public RE::BSTEventSink<RE::LocksPicked::Event> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::LocksPicked::Event&, RE::BSTEventSource<RE::LocksPicked::Event>*) override {
            record({RawKind::lock});
            return RE::BSEventNotifyControl::kContinue;
        }
    };
    class TerminalSink final : public RE::BSTEventSink<RE::TerminalHacked::Event> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::TerminalHacked::Event& event, RE::BSTEventSource<RE::TerminalHacked::Event>*) override {
            record({RawKind::terminal, 0, 0, event.terminal});
            return RE::BSEventNotifyControl::kContinue;
        }
    };
    class CraftSink final : public RE::BSTEventSink<RE::ItemCrafted::Event> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::ItemCrafted::Event& event, RE::BSTEventSource<RE::ItemCrafted::Event>*) override {
            if (event.workbench && event.recipe) record({RawKind::crafted, event.workbench->GetFormID(), event.recipe->GetFormID()});
            return RE::BSEventNotifyControl::kContinue;
        }
    };
    class ClearedSink final : public RE::BSTEventSink<RE::TESLocationClearedEvent> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::TESLocationClearedEvent& event, RE::BSTEventSource<RE::TESLocationClearedEvent>*) override {
            if (event.location) record({RawKind::cleared, event.location->GetFormID()});
            return RE::BSEventNotifyControl::kContinue;
        }
    };

    class PlacedSink final : public RE::BSTEventSink<RE::Workshop::ItemPlacedEvent> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::Workshop::ItemPlacedEvent& event,
                                              RE::BSTEventSource<RE::Workshop::ItemPlacedEvent>*) override {
            const auto* base = event.placedItem ? event.placedItem->GetObjectReference() : nullptr;
            if (event.workshop && base) record({RawKind::placed, event.workshop->GetFormID(), base->GetFormID()});
            return RE::BSEventNotifyControl::kContinue;
        }
    };
    class HarvestSink final : public RE::BSTEventSink<RE::TESHarvestEvent::ItemHarvested> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::TESHarvestEvent::ItemHarvested& event,
                                              RE::BSTEventSource<RE::TESHarvestEvent::ItemHarvested>*) override {
            // Settlers harvest workshop crops too; only the player's own gathering is kept.
            const auto* player = RE::PlayerCharacter::GetSingleton();
            if (player && event.harvestedBy == player && event.itemHarvested)
                record({RawKind::harvested, 0, event.itemHarvested->GetFormID()});
            return RE::BSEventNotifyControl::kContinue;
        }
    };

    // A name the wire accepts, or nothing.
    static std::optional<core::WorldForm> named(const RE::TESForm& form, std::string_view name) {
        core::WorldForm value{form.GetFormID(), commonlib::origin_plugin(form), core::bound_reading_title(name)};
        if (!value.valid()) return std::nullopt;
        return value;
    }
    static core::WorldEvent base_event(core::WorldEventKind kind, core::SnapshotClock::time_point now) {
        core::WorldEvent event;
        event.kind = kind;
        event.observed_at = now;
        return event;
    }
    // Keeps an event only when it passes the wire contract with a placeholder serial and the batch has room.
    static void keep(core::WorldEvent event, std::vector<core::WorldEvent>& out) {
        event.serial = 1;
        if (!event.valid() || out.size() >= core::world_event_capacity) return;
        event.serial = 0;
        out.push_back(std::move(event));
    }

    static void flush_craft(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto done = std::exchange(craft_, {});
        if (done.station == 0) return;
        auto event = base_event(core::WorldEventKind::items_crafted, now);
        if (const auto* station = RE::TESForm::GetFormByID(done.station))
            event.object = named(*station, RE::TESFullName::GetFullName(*station));
        for (const auto& [base, made] : done.items) {
            const auto* item = RE::TESForm::GetFormByID(base);
            auto form = item ? named(*item, RE::TESFullName::GetFullName(*item)) : std::nullopt;
            if (!form) continue;
            if (event.items.size() == core::world_stack_capacity) { event.truncated = true; continue; }
            event.items.push_back({std::move(*form), std::min(made, core::world_count_limit)});
        }
        keep(std::move(event), out);
    }

    // Stacks of a batch, named on the game thread; unnamed forms are skipped and more than 8 stacks set truncated.
    static void add_stacks(const std::map<std::uint32_t, std::uint32_t>& items, core::WorldEvent& event) {
        for (const auto& [base, count] : items) {
            const auto* item = RE::TESForm::GetFormByID(base);
            auto form = item ? named(*item, RE::TESFullName::GetFullName(*item)) : std::nullopt;
            if (!form) continue;
            if (event.items.size() == core::world_stack_capacity) { event.truncated = true; continue; }
            event.items.push_back({std::move(*form), std::min(count, core::world_count_limit)});
        }
    }

    static void flush_build(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto done = std::exchange(build_, {});
        if (done.workshop == 0) return;
        auto event = base_event(core::WorldEventKind::settlement_built, now);
        // The settlement is the workshop's current location; without a name the event says only what was built.
        if (const auto* workshop = RE::TESForm::GetFormByID<RE::TESObjectREFR>(done.workshop))
            if (const auto* location = workshop->GetCurrentLocation())
                event.object = named(*location, commonlib::bounded_label(location->GetFullName()));
        add_stacks(done.items, event);
        keep(std::move(event), out);
    }

    static void flush_harvest(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto done = std::exchange(harvest_, {});
        auto event = base_event(core::WorldEventKind::items_harvested, now);
        add_stacks(done.items, event);
        keep(std::move(event), out);
    }

    static void location_cleared(RE::PlayerCharacter& player, std::uint32_t id, core::SnapshotClock::time_point now,
                                 std::vector<core::WorldEvent>& out) {
        const auto* location = RE::TESForm::GetFormByID<RE::BGSLocation>(id);
        if (!location || !cleared_.insert(id).second) return;
        bool here = false;
        const auto* current = player.GetCurrentLocation();
        for (int depth = 0; current && depth < 16 && !here; ++depth, current = current->parentLoc) here = current == location;
        if (!here) return;
        auto event = base_event(core::WorldEventKind::location_cleared, now);
        event.object = named(*location, commonlib::bounded_label(location->GetFullName()));
        keep(std::move(event), out);
    }

    static inline LockSink lock_sink_;
    static inline TerminalSink terminal_sink_;
    static inline CraftSink craft_sink_;
    static inline ClearedSink cleared_sink_;
    static inline PlacedSink placed_sink_;
    static inline HarvestSink harvest_sink_;
    static inline std::atomic_bool installed_{};
    static inline std::mutex mutex_;
    static inline std::array<Raw, raw_capacity> raw_{};
    static inline std::size_t raw_count_{};
    static inline Craft craft_{};
    static inline Batch build_{};
    static inline Batch harvest_{};
    static inline bool workshop_open_{};
    static inline std::set<std::uint32_t> cleared_;
};

}  // namespace synth::adapters

#endif
