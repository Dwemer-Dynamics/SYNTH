#pragma once

// Native Fallout 4 VR detail world events behind [VRContext] DetailEvents (context.world_events.vr_detail.v1):
// lock_picked, terminal_hacked, items_crafted, settlement_built and player_perk_gained.
//
// Every VR Address Library v1.14.0 ID is verified at F4SE_PLUGIN_LOAD via REL::Offset2ID before any sink is
// registered: Actor::GetPerkRank (1368313), TESDataHandler::GetSingleton (711558), LocksPicked::GetEventSource
// (594991), TerminalHacked::GetEventSource (425579), ItemCrafted::RegisterSink (1320496),
// ItemCrafted::UnregisterSink (1054567), Workshop::RegisterForItemPlaced (849008),
// TESObjectREFR::GetCurrentLocation (1135470), plus the already-verified player/UI/form-map/plugin IDs.

#include <RE/Fallout.h>
#include "core/world_event.hpp"

#include <array>
#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <map>
#include <mutex>
#include <optional>
#include <set>
#include <string_view>
#include <vector>

namespace synth::adapters {

class VrDetailEvents final {
    using Clock = core::SnapshotClock;

public:
    // Called once at F4SE_PLUGIN_LOAD. Checks every VR Address Library ID used by the sinks and perk diff.
    static void check_mappings();

    [[nodiscard]] static bool mapped() noexcept { return mapped_.load(std::memory_order_acquire); }

    // Game thread, before the first session. Idempotent; registers sinks only when mapped() passed.
    bool install();

    // Not granted, turned off, a new save or session retirement: forget everything observed and perk baselines.
    void reset() noexcept;

    // Game pump only, while vr_detail_events_ready() is true. Appends at most the free room of `out`.
    void poll(Clock::time_point now, std::vector<core::WorldEvent>& out);

private:
    enum class RawKind : std::uint8_t { lock, terminal, crafted, placed };

    struct Raw final {
        RawKind kind{};
        // crafted: station base, recipe; placed: workshop reference, placed base.
        std::uint32_t first{}, second{};
        RE::ObjectRefHandle terminal{};
    };

    struct Craft final {
        std::uint32_t station{};
        Clock::time_point at{};
        std::map<std::uint32_t, std::uint32_t> items;
    };

    struct Build final {
        std::uint32_t workshop{};
        Clock::time_point at{};
        std::map<std::uint32_t, std::uint32_t> items;
    };

    static constexpr std::size_t raw_capacity = 32;
    static constexpr std::size_t chain_limit = 32;
    static constexpr auto craft_quiet = std::chrono::seconds{3};
    static constexpr auto perk_settle = std::chrono::seconds{10};

    void record(const Raw& entry) noexcept;
    void poll_perks(RE::UI& ui, RE::PlayerCharacter& player, Clock::time_point now,
                    std::vector<core::WorldEvent>& out);
    void flush_craft(Clock::time_point now, std::vector<core::WorldEvent>& out);
    void flush_build(Clock::time_point now, std::vector<core::WorldEvent>& out);

    static const std::vector<RE::BGSPerk*>& perk_heads();
    static std::pair<std::uint32_t, RE::BGSPerk*> chain_rank(RE::PlayerCharacter& player, RE::BGSPerk& head);
    static std::optional<core::WorldForm> named(const RE::TESForm& form, std::string_view name);
    static core::WorldEvent base_event(core::WorldEventKind kind, Clock::time_point now);
    static void keep(core::WorldEvent event, std::vector<core::WorldEvent>& out);
    static void add_stacks(const std::map<std::uint32_t, std::uint32_t>& items, core::WorldEvent& event);

    class LockSink final : public RE::BSTEventSink<RE::LocksPicked::Event> {
    public:
        explicit LockSink(VrDetailEvents& owner) : owner_{owner} {}
        RE::BSEventNotifyControl ProcessEvent(const RE::LocksPicked::Event&,
                                              RE::BSTEventSource<RE::LocksPicked::Event>*) override;
    private:
        VrDetailEvents& owner_;
    };

    class TerminalSink final : public RE::BSTEventSink<RE::TerminalHacked::Event> {
    public:
        explicit TerminalSink(VrDetailEvents& owner) : owner_{owner} {}
        RE::BSEventNotifyControl ProcessEvent(const RE::TerminalHacked::Event& event,
                                              RE::BSTEventSource<RE::TerminalHacked::Event>*) override;
    private:
        VrDetailEvents& owner_;
    };

    class CraftSink final : public RE::BSTEventSink<RE::ItemCrafted::Event> {
    public:
        explicit CraftSink(VrDetailEvents& owner) : owner_{owner} {}
        RE::BSEventNotifyControl ProcessEvent(const RE::ItemCrafted::Event& event,
                                              RE::BSTEventSource<RE::ItemCrafted::Event>*) override;
    private:
        VrDetailEvents& owner_;
    };

    class PlacedSink final : public RE::BSTEventSink<RE::Workshop::ItemPlacedEvent> {
    public:
        explicit PlacedSink(VrDetailEvents& owner) : owner_{owner} {}
        RE::BSEventNotifyControl ProcessEvent(const RE::Workshop::ItemPlacedEvent& event,
                                              RE::BSTEventSource<RE::Workshop::ItemPlacedEvent>*) override;
    private:
        VrDetailEvents& owner_;
    };

    static inline std::atomic_bool mapped_{};
    static inline std::vector<RE::BGSPerk*> heads_;
    static inline bool heads_built_{};

    LockSink lock_sink_{*this};
    TerminalSink terminal_sink_{*this};
    CraftSink craft_sink_{*this};
    PlacedSink placed_sink_{*this};
    bool checked_{};
    bool installed_{};
    std::mutex mutex_;
    std::array<Raw, raw_capacity> raw_{};
    std::size_t raw_count_{};
    Craft craft_{};
    Build build_{};
    bool workshop_open_{};
    std::map<std::uint32_t, std::uint32_t> perk_baseline_;
    std::deque<core::WorldEvent> perk_pending_;
    bool perk_settled_{};
    bool perk_have_baseline_{};
    bool level_up_open_{};
    Clock::time_point perk_settle_until_{};
};

}  // namespace synth::adapters
