#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/commonlib_capture.hpp"
#include "core/world_event.hpp"

#include <F4SE/F4SE.h>
#include <RE/B/BSTEvent.h>
#include <RE/I/ItemCrafted.h>
#include <RE/L/LocksPicked.h>
#include <RE/T/TESLocationClearedEvent.h>
#include <RE/T/TerminalHacked.h>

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
        REX::INFO("SYNTH detail events: lock, terminal, crafting and cleared-location sinks installed");
    }

    // Not granted, turned off, a new save or session retirement: forget everything observed.
    static void reset() noexcept {
        {
            std::scoped_lock lock{mutex_};
            raw_count_ = 0;
        }
        craft_ = {};
        cleared_.clear();
    }

    // Game pump only. Appends at most the free room of the batch.
    static void poll(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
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
        for (std::size_t i = 0; i < count; ++i) {
            const auto& entry = raw[i];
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
            }
        }
        const bool crafting = ui->GetMenuOpen("ExamineMenu"sv) || ui->GetMenuOpen("CookingMenu"sv) ||
            ui->GetMenuOpen("PowerArmorModMenu"sv) || ui->GetMenuOpen("RobotModMenu"sv);
        if (!crafting && craft_.station != 0 && now - craft_.at >= craft_quiet) flush_craft(now, out);
    }

private:
    enum class RawKind : std::uint8_t { lock, terminal, crafted, cleared };
    struct Raw final {
        RawKind kind{};
        std::uint32_t first{}, second{};  // crafted: station base, recipe; cleared: location
        RE::ObjectRefHandle terminal{};
    };
    struct Craft final {
        std::uint32_t station{};
        core::SnapshotClock::time_point at{};
        std::map<std::uint32_t, std::uint32_t> items;
    };
    static constexpr std::size_t raw_capacity = 32;
    static constexpr auto craft_quiet = 3s;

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
    static inline std::atomic_bool installed_{};
    static inline std::mutex mutex_;
    static inline std::array<Raw, raw_capacity> raw_{};
    static inline std::size_t raw_count_{};
    static inline Craft craft_{};
    static inline std::set<std::uint32_t> cleared_;
};

}  // namespace synth::adapters

#endif
