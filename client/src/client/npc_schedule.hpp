#pragma once

// Daily routines (npc.schedules, flat only). The server sends its whole list of sleep and work entries with every
// accepted context; this book keeps the newest one for the runtime generation it arrived in and, on the game thread,
// applies each entry on the game's own clock through the ordinary NPC actions: Go To Place sends the NPC to the entry's
// place and keeps it there (sent again when it wanders off), and sleep puts it in the nearest bed once it is at its
// place. Only loaded NPCs are touched; a companion travelling with the player keeps no routine (FlatNpcAction). Nothing
// is reported back: the server keeps the routine and the prompt, the game only follows it.
//
// A meet entry (a one-time meeting with the player, server setting NPC_MEETINGS_ENABLED) runs like work but only on its
// once_day, and while it runs it takes precedence over that NPC's sleep and work. While its NPC is unloaded and the
// place is too, FlatNpcAction moves it there once instead of walking. The first time the game sees it at the place, the
// next context carries that arrival once (schedule_arrival).

#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "fallout/fallout_runtime.hpp"
#include "protocol/v1_codec.hpp"

#include <algorithm>
#include <charconv>
#include <chrono>
#include <cstdint>
#include <map>
#include <mutex>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace synth::client {

// The game clock as the flat adapter reads it: whole game days passed and the minute of the game day.
struct GameClock final {
    std::uint32_t day{};
    std::uint16_t minute{};
};

// The day an entry's running window started on, or nothing when the window is not running at this minute.
[[nodiscard]] inline std::optional<std::uint32_t> routine_day(std::uint16_t start, std::uint16_t end, GameClock clock) noexcept {
    if (start < end) return clock.minute >= start && clock.minute < end ? std::optional{clock.day} : std::nullopt;
    if (clock.minute >= start) return clock.day;
    if (clock.minute < end && clock.day > 0) return clock.day - 1;
    return std::nullopt;
}

class NpcScheduleBook final {
public:
    // Worker thread: the list of one accepted context, for the generation its snapshot belongs to. A changed list
    // forgets the progress of entries it no longer holds.
    void replace(const std::vector<protocol_native::NpcScheduleWire>& wire, core::RuntimeGeneration generation) {
        std::vector<Entry> entries;
        for (const auto& item : wire) {
            const auto actor = form_id(item.actor.form_id);
            const auto place = item.location_form_id.empty() ? std::optional<std::uint32_t>{0} : form_id(item.location_form_id);
            if (!actor || !place) continue;
            entries.push_back(Entry{item.schedule_id + ":" + std::to_string(item.revision),
                {*actor, item.actor.origin_plugin, item.actor.playthrough_id}, item.sleep, item.start_minute, item.end_minute,
                *place, item.location_origin_plugin, item.meet, item.once_day, item.schedule_id, item.revision});
        }
        std::scoped_lock lock{mutex_};
        if (generation != generation_) progress_.clear();
        generation_ = generation;
        entries_ = std::move(entries);
    }

    // Game thread, every frame; does work at most once a second. A new generation drops the list and any pending
    // request until the next context of that generation brings it again.
    void pump(runtime::IFalloutRuntime& runtime, GameClock clock, core::SnapshotClock::time_point now) {
        std::scoped_lock lock{mutex_};
        const auto generation = runtime.generation();
        if (generation != generation_) {
            entries_.clear();
            progress_.clear();
            pending_.reset();
            source_.reset();
            arrivals_.clear();
            generation_ = generation;
        }
        if (now < next_pump_ || !generation.valid()) return;
        next_pump_ = now + std::chrono::seconds{1};
        if (pending_) {
            const auto result = runtime.execute_action(pending_->request);
            if (result.pending && now < pending_->request.deadline) return;
            settle(pending_->key, pending_->request.name, result, now, pending_->arrival);
            pending_.reset();
            return;
        }
        if (!source_) source_.emplace(generation);
        for (std::size_t checked = 0; checked < entries_.size(); ++checked) {
            const auto& entry = entries_[cursor_++ % entries_.size()];
            const auto day = routine_day(entry.start_minute, entry.end_minute, clock);
            // A meeting runs only on its own game day.
            if (!day || (entry.once_day && *day != *entry.once_day)) continue;
            // A meeting running now takes precedence over the same NPC's sleep and work.
            if (!entry.meet && std::ranges::any_of(entries_, [&](const Entry& other) {
                    const auto meet_day = other.meet ? routine_day(other.start_minute, other.end_minute, clock) : std::nullopt;
                    return meet_day && other.once_day && *meet_day == *other.once_day && other.actor.form_id == entry.actor.form_id
                        && other.actor.origin_plugin == entry.actor.origin_plugin;
                }))
                continue;
            auto& progress = progress_[entry.key + ":" + std::to_string(*day)];
            if (progress.done || now < progress.next_try) continue;
            // Sleep is tried first; when the NPC is not at its place yet it is sent there, at most every 90 seconds. Work
            // only sends it there, which also brings it back when it wandered off.
            const bool place = entry.location_form != 0;
            const bool travel = place && now >= progress.next_travel && (!entry.sleep || progress.tried_sleep);
            if (!travel && !entry.sleep) continue;
            auto request = runtime::RuntimeActionRequest{travel ? runtime::RuntimeActionName::go_to_place : runtime::RuntimeActionName::sleep,
                entry.actor, {}, source_->token(), now + std::chrono::seconds{20},
                std::string{entry.meet ? "schedule:meet:" : "schedule:"} + entry.key + ":" + std::to_string(*day) + ":" +
                    std::to_string(++serial_)};
            request.form = entry.location_form;
            request.form_plugin = entry.location_plugin;
            std::optional<Arrival> arrival;
            if (entry.meet) arrival = Arrival{{entry.schedule_id, entry.revision, *day}, entry.actor.playthrough_id, generation};
            const auto result = runtime.execute_action(request);
            if (result.pending) {
                pending_ = Pending{entry.key + ":" + std::to_string(*day), std::move(request), std::move(arrival)};
                return;
            }
            settle(entry.key + ":" + std::to_string(*day), request.name, result, now, arrival);
            return;
        }
    }

    // Worker thread: the first meeting arrival of this generation and playthrough not yet carried by an accepted context.
    [[nodiscard]] std::optional<protocol_native::ScheduleArrival> arrival(core::RuntimeGeneration generation,
        const std::string& playthrough) {
        std::scoped_lock lock{mutex_};
        for (const auto& item : arrivals_)
            if (!item.sent && item.generation == generation && item.playthrough == playthrough) return item.wire;
        return std::nullopt;
    }

    // Worker thread: an accepted context carried this arrival; it is not sent again.
    void arrival_sent(const protocol_native::ScheduleArrival& wire) {
        std::scoped_lock lock{mutex_};
        for (auto& item : arrivals_)
            if (item.wire.schedule_id == wire.schedule_id && item.wire.revision == wire.revision && item.wire.day == wire.day)
                item.sent = true;
    }

private:
    struct Entry {
        std::string key;
        runtime::RuntimeActorIdentity actor;
        bool sleep{};
        std::uint16_t start_minute{}, end_minute{};
        std::uint32_t location_form{};
        std::string location_plugin;
        bool meet{};
        std::optional<std::uint32_t> once_day;
        std::string schedule_id;
        std::uint64_t revision{};
    };
    struct Arrival {
        protocol_native::ScheduleArrival wire;
        std::string playthrough;
        core::RuntimeGeneration generation;
        bool sent{};
    };
    struct Progress {
        core::SnapshotClock::time_point next_try{}, next_travel{};
        bool tried_sleep{}, done{};
    };
    struct Pending {
        std::string key;
        runtime::RuntimeActionRequest request;
        std::optional<Arrival> arrival;
    };

    [[nodiscard]] static std::optional<std::uint32_t> form_id(const std::string& text) {
        std::uint32_t value{};
        if (text.size() != 10 || !text.starts_with("0x")) return std::nullopt;
        const auto parsed = std::from_chars(text.data() + 2, text.data() + 10, value, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != text.data() + 10 || value == 0 || (value >> 24) == 0xFF) return std::nullopt;
        return value;
    }

    // What one answer means for the occurrence: a sleeping NPC is done for the night; a walk is not repeated for a
    // while, and a refusal (not loaded, busy, no bed yet) is tried again later. A meeting's NPC seen at its place is
    // kept once as that meeting's arrival.
    void settle(const std::string& key, runtime::RuntimeActionName name, const runtime::RuntimeActionResult& result,
        core::SnapshotClock::time_point now, const std::optional<Arrival>& arrival) {
        auto& progress = progress_[key];
        const bool succeeded = !result.pending && result.status == runtime::RuntimeActionStatus::succeeded;
        if (arrival && succeeded && result.at_place && std::ranges::none_of(arrivals_, [&](const Arrival& item) {
                return item.wire.schedule_id == arrival->wire.schedule_id && item.wire.revision == arrival->wire.revision &&
                    item.wire.day == arrival->wire.day; }) && arrivals_.size() < 32)
            arrivals_.push_back(*arrival);
        progress.next_try = now + std::chrono::seconds{15};
        if (name == runtime::RuntimeActionName::sleep) {
            progress.tried_sleep = true;
            progress.done = succeeded;
            return;
        }
        progress.next_travel = now + std::chrono::seconds{succeeded ? 90 : 30};
    }

    std::mutex mutex_;
    core::RuntimeGeneration generation_{};
    std::vector<Entry> entries_;
    std::map<std::string, Progress> progress_;
    std::vector<Arrival> arrivals_;
    std::optional<Pending> pending_;
    std::optional<core::CancellationSource> source_;
    core::SnapshotClock::time_point next_pump_{};
    std::size_t cursor_{};
    std::uint64_t serial_{};
};

}  // namespace synth::client
