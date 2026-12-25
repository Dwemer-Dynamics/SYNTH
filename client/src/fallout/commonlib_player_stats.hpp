#pragma once

#include "core/player_stats.hpp"
#include "fallout/commonlib_capture.hpp"
#include "protocol/v1_codec.hpp"

#include <chrono>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <cstring>
#include <optional>
#include <string>
#include <utility>
#include <vector>

// Live Fallout 4 Pip-Boy career Misc Stats reader (context.player_stats.v1).
// Flat (CommonLibF4 6266ecc9): reads RE::PipboyDataManager::GetSingleton()->logData.statMap under a
// non-blocking TryEnterCriticalSection lock with a 30s TTL cache, all offsets static_assert-verified.
// VR (CommonLibF4VR 1c7b4fc8): lacks a verified PipboyDataManager / MiscStatManager singleton relocation
// in the VR Address Library, so VR cleanly gates off context.player_stats.v1 and compiles this reader
// as a zero-relocation no-op stub (zero guessed offsets, zero PrismaUI / Flat-only headers).
namespace synth::adapters::commonlib {

class PlayerStatsScan final {
public:
    static constexpr auto refresh_interval = std::chrono::seconds{30};
    static constexpr std::size_t max_stat_map_entries = 512U;
    static constexpr std::size_t max_member_entries = 16U;

#if !defined(SYNTH_WITH_F4SEVR)
    // Compile-time ABI checks verified against pinned Flat CommonLibF4 (6266ecc9).
    static_assert(sizeof(RE::PipboyDataManager) == 0xD48);
    static_assert(offsetof(RE::PipboyDataManager, logData) == 0x718);
    static_assert(sizeof(RE::PipboyLogData) == 0xD8);
    static_assert(offsetof(RE::PipboyLogData, statMap) == 0xA8);
    static_assert(offsetof(RE::PipboyDataGroup, pipboyDataMutex) == 0x60);
    static_assert(sizeof(RE::PipboyValue) == 0x18);
    static_assert(sizeof(RE::PipboyObject) == 0x98);
    static_assert(offsetof(RE::PipboyObject, memberMap) == 0x18);
    static_assert(offsetof(RE::PipboyPrimitiveValue<std::uint32_t>, m_value) == 0x18);
#endif

    // Game thread: sample Fallout 4 Pip-Boy Data -> Stats counters at most once every 30 seconds.
    static void refresh([[maybe_unused]] const core::RuntimeSnapshot& snapshot,
                        [[maybe_unused]] core::SnapshotClock::time_point now) {
#if defined(SYNTH_WITH_F4SEVR)
        return;
#else
        if (!world_ready_for_capture() || menu_mode_active()) return;
        const auto lifetime = save_context_store.lifetime();
        if (lifetime == 0) return;
        const auto& pid = snapshot.player().playthrough_id();
        if (pid.empty()) return;
        if (cache_.is_fresh(pid, lifetime, now, refresh_interval)) return;

        auto* pipboy = RE::PipboyDataManager::GetSingleton();
        if (!pipboy) return;

        auto& log_data = pipboy->logData;
        if (!REX::W32::TryEnterCriticalSection(&log_data.pipboyDataMutex)) return;
        struct CriticalSectionGuard final {
            REX::W32::CRITICAL_SECTION* section{};
            ~CriticalSectionGuard() {
                if (section) REX::W32::LeaveCriticalSection(section);
            }
        } guard{&log_data.pipboyDataMutex};

        std::vector<std::pair<std::string, std::int64_t>> raw_entries;
        raw_entries.reserve(core::PlayerStatsLimits::max_counters);
        bool source_partial = false;
        std::size_t inspected{};

        for (const auto& [stat_name_key, stat_object] : log_data.statMap) {
            if (inspected++ >= max_stat_map_entries) {
                source_partial = true;
                break;
            }
            if (!stat_object) continue;
            const auto stat_name = inventory_label(stat_name_key);
            if (!stat_name || stat_name->empty()) continue;
            if (!core::map_fo4_misc_stat_name(*stat_name)) continue;

            const auto value = read_stat_object_value(*stat_object);
            if (value.has_value()) {
                raw_entries.emplace_back(*stat_name, *value);
            } else {
                source_partial = true;
            }
        }

        if (save_context_store.lifetime() != lifetime) return;
        auto built = core::build_player_stats(pid, raw_entries, source_partial);
        if (!built) return;
        cache_.store(std::move(*built), lifetime, now);
#endif
    }

    // Any thread: return cached career misc stats for this playthrough and save lifetime.
    [[nodiscard]] static std::optional<protocol_native::PlayerStats> player_stats(
        [[maybe_unused]] const core::RuntimeSnapshot& snapshot) {
#if defined(SYNTH_WITH_F4SEVR)
        return std::nullopt;
#else
        const auto lifetime = save_context_store.lifetime();
        if (lifetime == 0) return std::nullopt;
        const auto cached = cache_.get_for_playthrough(snapshot.player().playthrough_id(), lifetime);
        if (!cached) return std::nullopt;

        protocol_native::PlayerStats wire;
        wire.observation = cached->observation;
        wire.counters = cached->counters;
        return wire;
#endif
    }

    // Any thread: clear cached career stats on save load / session invalidation so Save A never leaks into Save B.
    static void clear() {
        cache_.clear();
    }

private:
#if !defined(SYNTH_WITH_F4SEVR)
    [[nodiscard]] static std::optional<std::int64_t> read_stat_object_value(const RE::PipboyObject& stat_object) {
        std::size_t inspected{};
        for (const auto& [member_key, member_value] : stat_object.memberMap) {
            if (inspected++ >= max_member_entries) break;
            if (!member_value) continue;
            const auto key_name = inventory_label(member_key);
            if (!key_name || !core::player_stat_iequals(*key_name, "value")) continue;

            const auto* payload_bytes = reinterpret_cast<const std::byte*>(member_value) + sizeof(RE::PipboyValue);
            switch (member_value->GetType()) {
                case RE::PipboyValue::SERIALIZATION_DATA_TYPE::kInt32: {
                    std::int32_t v{};
                    std::memcpy(&v, payload_bytes, sizeof(v));
                    return static_cast<std::int64_t>(v);
                }
                case RE::PipboyValue::SERIALIZATION_DATA_TYPE::kUint32: {
                    std::uint32_t v{};
                    std::memcpy(&v, payload_bytes, sizeof(v));
                    return static_cast<std::int64_t>(v);
                }
                case RE::PipboyValue::SERIALIZATION_DATA_TYPE::kInt8: {
                    std::int8_t v{};
                    std::memcpy(&v, payload_bytes, sizeof(v));
                    return static_cast<std::int64_t>(v);
                }
                case RE::PipboyValue::SERIALIZATION_DATA_TYPE::kUint8: {
                    std::uint8_t v{};
                    std::memcpy(&v, payload_bytes, sizeof(v));
                    return static_cast<std::int64_t>(v);
                }
                case RE::PipboyValue::SERIALIZATION_DATA_TYPE::kFloat: {
                    float v{};
                    std::memcpy(&v, payload_bytes, sizeof(v));
                    if (!std::isfinite(v) || v < 0.0F || v > static_cast<float>(core::PlayerStatsLimits::max_counter_value)) {
                        return std::nullopt;
                    }
                    return static_cast<std::int64_t>(std::llround(static_cast<double>(v)));
                }
                default:
                    return std::nullopt;
            }
        }
        return std::nullopt;
    }
#endif

    inline static core::PlayerStatsCache<core::SnapshotClock> cache_;
};

}  // namespace synth::adapters::commonlib
