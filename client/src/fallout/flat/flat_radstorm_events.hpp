#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/commonlib_capture.hpp"
#include "core/world_event.hpp"

#include <RE/Fallout.h>

#include <chrono>
#include <optional>
#include <vector>

namespace synth::adapters {

using namespace std::literals;

// Flat-only observer for weather_radstorm_started / weather_radstorm_ended (context.world_events.radstorm.v1). No event
// reports a weather change, so the game pump reads the sky's current weather every interval and matches it against the
// radstorm list (core/radstorm_weather.hpp):
//
// - settle after a reset or a loading screen, the first outdoor read is only the baseline: a save loaded mid-storm
//   reports no start (the world block still says a radstorm is under way).
// - A change counts once two reads in a row agree, so one storm makes one start and one end.
// - Indoors the weather is not read and the state is held, so stepping through a door ends nothing.
//
// Never compiled for VR.
class FlatRadstormEvents final {
public:
    // Not granted, a new save or session retirement: forget the baseline.
    static void reset() noexcept {
        settled_ = false;
        storm_.reset();
        candidate_.reset();
    }

    // Game pump only, after the server's radstorm_events grant. Appends at most one event while the batch has room.
    static void poll(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto* ui = RE::UI::GetSingleton();
        if (!ui) return;
        if (!settled_ || ui->GetMenuOpen("LoadingMenu"sv)) {
            settled_ = true;
            storm_.reset();
            candidate_.reset();
            next_read_ = now + settle;
            return;
        }
        if (now < next_read_) return;
        next_read_ = now + interval;
        const auto current = outdoor_radstorm();
        if (!current) return;
        if (!storm_) {
            storm_ = *current;
            return;
        }
        if (*current == *storm_) {
            candidate_.reset();
            return;
        }
        if (candidate_ != current) {
            candidate_ = current;
            return;
        }
        if (out.size() >= core::world_event_capacity) return;  // Try again next read with the change still pending.
        storm_ = *current;
        candidate_.reset();
        core::WorldEvent event;
        event.kind = *current ? core::WorldEventKind::weather_radstorm_started : core::WorldEventKind::weather_radstorm_ended;
        event.observed_at = now;
        out.push_back(std::move(event));
        REX::INFO("SYNTH radstorm events: {}", core::world_event_kind_name(out.back().kind));
    }

private:
    static constexpr auto settle = 10s;
    static constexpr auto interval = 2s;

    // Whether a radstorm is the current weather where the player stands outdoors; nullopt indoors or with no sky.
    [[nodiscard]] static std::optional<bool> outdoor_radstorm() {
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* cell = player ? player->GetParentCell() : nullptr;
        if (!cell || cell->IsInterior()) return std::nullopt;
        const auto* sky = RE::Sky::GetSingleton();
        if (!sky || !sky->currentWeather) return std::nullopt;
        return commonlib::radstorm_weather(*sky->currentWeather);
    }

    static inline bool settled_{};
    static inline std::optional<bool> storm_;
    static inline std::optional<bool> candidate_;
    static inline core::SnapshotClock::time_point next_read_{};
};

}  // namespace synth::adapters

#endif
