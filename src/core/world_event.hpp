#pragma once

#include "core/reading_event.hpp"
#include "core/snapshot.hpp"

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth::core {

// One thing that happened around the player, from the closed context.world_events list. Copied scalars and names only.
enum class WorldEventKind : std::uint8_t { crime_witnessed, fast_travel, furniture_used, item_picked_up, container_exchange, downed };
enum class WorldCrimeKind : std::uint8_t { murder, assault, theft, pickpocket };

[[nodiscard]] constexpr std::string_view world_event_kind_name(WorldEventKind kind) noexcept {
    switch (kind) {
        case WorldEventKind::crime_witnessed: return "crime_witnessed";
        case WorldEventKind::fast_travel: return "fast_travel";
        case WorldEventKind::furniture_used: return "furniture_used";
        case WorldEventKind::item_picked_up: return "item_picked_up";
        case WorldEventKind::container_exchange: return "container_exchange";
        case WorldEventKind::downed: return "downed";
    }
    return {};
}

[[nodiscard]] constexpr std::string_view world_crime_name(WorldCrimeKind kind) noexcept {
    switch (kind) {
        case WorldCrimeKind::murder: return "murder";
        case WorldCrimeKind::assault: return "assault";
        case WorldCrimeKind::theft: return "theft";
        case WorldCrimeKind::pickpocket: return "pickpocket";
    }
    return {};
}

inline constexpr std::size_t world_event_capacity = 8;     // events per context
inline constexpr std::size_t world_stack_capacity = 8;     // given or taken stacks per exchange
inline constexpr std::size_t world_witness_capacity = 4;
inline constexpr std::uint32_t world_count_limit = 65535;

// A named game form as the wire carries it: never 0 or 0xFFFFFFFF, a plain plugin file name, a bounded clean name.
struct WorldForm final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string display_name;

    [[nodiscard]] bool valid() const {
        if (form_id == 0 || form_id == UINT32_MAX) return false;
        if (origin_plugin.empty() || origin_plugin.size() > 255 || origin_plugin.find_first_of("/\\") != std::string::npos) return false;
        if (!origin_plugin.ends_with(".esm") && !origin_plugin.ends_with(".esp") && !origin_plugin.ends_with(".esl")) return false;
        return !display_name.empty() && display_name == bound_reading_title(display_name);
    }
};

struct WorldStack final {
    WorldForm item;
    std::uint32_t count{};
    [[nodiscard]] bool valid() const { return item.valid() && count >= 1 && count <= world_count_limit; }
};

struct WorldEvent final {
    std::uint64_t serial{};
    WorldEventKind kind{};
    std::optional<WorldForm> actor;   // furniture_used, container_exchange (the partner), downed
    std::optional<WorldForm> object;  // furniture_used (the furniture), item_picked_up (the item)
    std::uint32_t count{};            // item_picked_up
    std::vector<WorldStack> given, taken;
    bool truncated{};
    std::optional<WorldCrimeKind> crime;
    std::vector<WorldForm> witnesses;
    double game_hours{};              // fast_travel
    std::string destination;          // fast_travel, optional
    SnapshotClock::time_point observed_at{};

    [[nodiscard]] bool valid() const {
        if (serial == 0 || serial > RuntimeGeneration::maximum_wire_value) return false;
        if (actor && !actor->valid()) return false;
        if (object && !object->valid()) return false;
        const auto stacks_valid = [](const std::vector<WorldStack>& stacks) {
            if (stacks.size() > world_stack_capacity) return false;
            for (const auto& stack : stacks) if (!stack.valid()) return false;
            return true;
        };
        if (!stacks_valid(given) || !stacks_valid(taken) || witnesses.size() > world_witness_capacity) return false;
        for (const auto& witness : witnesses) if (!witness.valid()) return false;
        const bool no_items = given.empty() && taken.empty() && !truncated;
        const bool no_travel = game_hours == 0 && destination.empty();
        switch (kind) {
            case WorldEventKind::crime_witnessed:
                return crime && !witnesses.empty() && !actor && !object && count == 0 && no_items && no_travel;
            case WorldEventKind::fast_travel:
                return game_hours > 0 && game_hours <= 8760 && destination == bound_reading_title(destination) && !actor && !object &&
                    count == 0 && no_items && !crime && witnesses.empty();
            case WorldEventKind::furniture_used:
                return actor && object && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::item_picked_up:
                return object && !actor && count >= 1 && count <= world_count_limit && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::container_exchange:
                return actor && !object && count == 0 && (!given.empty() || !taken.empty()) && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::downed:
                return actor && !object && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
        }
        return false;
    }
};

}  // namespace synth::core
