#pragma once

#include <algorithm>
#include <array>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::core {

// Pure, engine-free Fallout 4 Pip-Boy career Misc Stats normalizer and playthrough-scoped TTL cache
// (context.player_stats.v1). Shared by Flat, VR, codec validation, and unit tests.
struct PlayerStatsLimits final {
    static constexpr std::uint32_t max_counter_value = 100'000'000U;
    static constexpr std::size_t max_counters = 23U;
};

struct PlayerStatDescriptor final {
    std::string_view wire_key;
    std::string_view fo4_name;
};

// Canonical 23 real Fallout 4 Pip-Boy Data -> Stats counters in deterministic wire order.
inline constexpr std::array<PlayerStatDescriptor, PlayerStatsLimits::max_counters> player_stat_descriptors{{
    {"locations_discovered", "Locations Discovered"},
    {"quests_completed", "Quests Completed"},
    {"days_passed", "Days Passed"},
    {"people_killed", "People Killed"},
    {"creatures_killed", "Creatures Killed"},
    {"synths_killed", "Synths Killed"},
    {"robots_killed", "Robots Killed"},
    {"legendary_enemies_killed", "Legendary Enemies Killed"},
    {"locks_picked", "Locks Picked"},
    {"computers_hacked", "Computers Hacked"},
    {"speech_successes", "Speech Successes"},
    {"pockets_picked", "Pockets Picked"},
    {"murders", "Murders"},
    {"items_stolen", "Items Stolen"},
    {"workshops_unlocked", "Workshops Unlocked"},
    {"objects_built", "Objects Built"},
    {"weapon_mods_crafted", "Weapon Mods Crafted"},
    {"chems_taken", "Chems Taken"},
    {"stimpaks_taken", "Stimpaks Taken"},
    {"radaway_taken", "RadAway Taken"},
    {"magazines_found", "Magazines Found"},
    {"bobbleheads_collected", "Bobbleheads Collected"},
    {"caps_found", "Caps Found"},
}};

struct PlayerStatsSnapshot final {
    std::string playthrough_id;
    std::string observation{"partial"};
    // Ordered list of (wire_key, value) pairs in canonical descriptor order.
    std::vector<std::pair<std::string, std::uint32_t>> counters;

    bool operator==(const PlayerStatsSnapshot&) const = default;
};

[[nodiscard]] inline bool player_stat_iequals(std::string_view left, std::string_view right) noexcept {
    if (left.size() != right.size()) return false;
    for (std::size_t i = 0; i < left.size(); ++i) {
        const auto a = static_cast<unsigned char>(left[i]);
        const auto b = static_cast<unsigned char>(right[i]);
        const auto la = (a >= 'A' && a <= 'Z') ? static_cast<unsigned char>(a + 32) : a;
        const auto lb = (b >= 'A' && b <= 'Z') ? static_cast<unsigned char>(b + 32) : b;
        if (la != lb) return false;
    }
    return true;
}

[[nodiscard]] inline bool is_valid_player_stat_key(std::string_view wire_key) noexcept {
    for (const auto& desc : player_stat_descriptors) {
        if (desc.wire_key == wire_key) return true;
    }
    return false;
}

// Map a Fallout 4 Pip-Boy stat display name (or canonical wire key) to its canonical wire key.
[[nodiscard]] inline std::optional<std::string_view> map_fo4_misc_stat_name(std::string_view game_stat_name) noexcept {
    for (const auto& desc : player_stat_descriptors) {
        if (player_stat_iequals(game_stat_name, desc.fo4_name) ||
            player_stat_iequals(game_stat_name, desc.wire_key)) {
            return desc.wire_key;
        }
    }
    return std::nullopt;
}

[[nodiscard]] inline std::optional<PlayerStatsSnapshot> build_player_stats(
    std::string playthrough_id,
    const std::vector<std::pair<std::string, std::int64_t>>& raw_entries,
    bool source_partial) {
    std::array<std::optional<std::uint32_t>, PlayerStatsLimits::max_counters> values{};
    bool partial = source_partial;
    std::size_t matched{};

    for (const auto& [name, raw_value] : raw_entries) {
        const auto wire_key = map_fo4_misc_stat_name(name);
        if (!wire_key) continue;
        if (raw_value < 0) {
            partial = true;
            continue;
        }
        const auto clamped = static_cast<std::uint32_t>(
            std::min<std::int64_t>(raw_value, static_cast<std::int64_t>(PlayerStatsLimits::max_counter_value)));
        for (std::size_t i = 0; i < player_stat_descriptors.size(); ++i) {
            if (player_stat_descriptors[i].wire_key == *wire_key) {
                if (!values[i].has_value()) ++matched;
                values[i] = clamped;
                break;
            }
        }
    }

    if (matched == 0) return std::nullopt;
    if (matched < player_stat_descriptors.size()) partial = true;

    PlayerStatsSnapshot result;
    result.playthrough_id = std::move(playthrough_id);
    result.observation = partial ? "partial" : "complete";
    result.counters.reserve(matched);
    for (std::size_t i = 0; i < player_stat_descriptors.size(); ++i) {
        if (values[i].has_value()) {
            result.counters.emplace_back(std::string{player_stat_descriptors[i].wire_key}, *values[i]);
        }
    }
    return result;
}

// Thread-safe, playthrough + lifetime scoped player career stats cache (30s TTL) with explicit clear().
template <class Clock = std::chrono::steady_clock>
class PlayerStatsCache final {
public:
    static constexpr auto default_ttl = std::chrono::seconds{30};

    void store(PlayerStatsSnapshot snapshot, std::uint64_t lifetime, typename Clock::time_point now) {
        std::scoped_lock lock{mutex_};
        cached_ = std::move(snapshot);
        lifetime_ = lifetime;
        captured_at_ = now;
    }

    [[nodiscard]] bool is_fresh(std::string_view playthrough_id, std::uint64_t lifetime,
                                typename Clock::time_point now,
                                std::chrono::seconds ttl = default_ttl) const {
        std::scoped_lock lock{mutex_};
        return cached_.has_value() && cached_->playthrough_id == playthrough_id &&
               lifetime_ == lifetime && now >= captured_at_ && (now - captured_at_) < ttl;
    }

    [[nodiscard]] std::optional<PlayerStatsSnapshot> get_for_playthrough(
        std::string_view playthrough_id, std::uint64_t lifetime) const {
        std::scoped_lock lock{mutex_};
        if (!cached_ || cached_->playthrough_id != playthrough_id || lifetime_ != lifetime) return std::nullopt;
        return cached_;
    }

    void clear() {
        std::scoped_lock lock{mutex_};
        cached_.reset();
        lifetime_ = 0;
        captured_at_ = {};
    }

private:
    mutable std::mutex mutex_;
    std::optional<PlayerStatsSnapshot> cached_;
    std::uint64_t lifetime_{};
    typename Clock::time_point captured_at_{};
};

}  // namespace synth::core
