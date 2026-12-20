#pragma once

// Daily routines (npc.schedules, flat only). The server sends its whole list of sleep and work entries with every
// accepted context; this book keeps the newest one for the runtime generation it arrived in and, on the game thread,
// applies each entry on the game's own clock through the ordinary NPC actions: Go To Place sends the NPC to the entry's
// place and keeps it there (sent again when it wanders off), and sleep puts it in the nearest bed once it is at its
// place. Unloaded work and meeting routes use a separate cancellable package. A companion travelling with the player keeps no routine.
//
// A meet entry (a one-time meeting with the player, server setting NPC_MEETINGS_ENABLED) runs like work but only on its
// once_day. Read-only samples can see an unloaded reference at its marker. Only a meeting's first observed
// arrival goes to the server. A work stay is local and must cover its whole window in game minutes.

#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "fallout/fallout_runtime.hpp"
#include "fallout/social_task.hpp"
#include "protocol/v1_codec.hpp"

#include <algorithm>
#include <charconv>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <memory>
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

// Local transitions only. No counter participates in the meeting receipt.
struct ScheduleEvidence {
    std::size_t estimates_due{}, holds_verified{}, holds_finished{};
    std::uint64_t simulated_stay_minutes{};
    std::size_t walk_handoffs{};
};

class NpcScheduleBook final {
public:
    // Worker thread: the list of one accepted context, for the generation its snapshot belongs to. A changed list
    // forgets the progress of entries it no longer holds.
    void replace(const std::vector<protocol_native::NpcScheduleWire>& wire, core::RuntimeGeneration generation,
        const std::string& playthrough, std::uint64_t sequence) {
        std::scoped_lock lock{mutex_};
        if (generation < generation_ || (generation == generation_ && sequence <= sequence_)) return;
        if (generation != generation_) reset(generation);
        sequence_ = sequence;
        std::vector<Entry> entries;
        for (const auto& item : wire) {
            const auto actor = form_id(item.actor.form_id);
            const auto place = item.location_form_id.empty() ? std::optional<std::uint32_t>{0} : form_id(item.location_form_id);
            if (!actor || !place || item.actor.playthrough_id != playthrough ||
                std::ranges::count(wire, item.schedule_id, &protocol_native::NpcScheduleWire::schedule_id) != 1) continue;
            Entry entry{item.schedule_id + ":" + std::to_string(item.revision),
                {*actor, item.actor.origin_plugin, playthrough}, item.sleep, item.start_minute, item.end_minute,
                *place, item.location_origin_plugin, item.meet, item.once_day, item.schedule_id, item.revision};
            const auto old = std::ranges::find(entries_, entry.key, &Entry::key);
            if (old != entries_.end() && old->same_target(entry)) entry.progress = old->progress;
            else if (pending_ && pending_->key == entry.key) cancel_pending();
            entries.push_back(std::move(entry));
        }
        entries_ = std::move(entries);
        if (pending_ && std::ranges::find(entries_, pending_->key, &Entry::key) == entries_.end()) cancel_pending();
    }

    // A skipped sample must not shorten the next loaded walk's cooldown.
    void invalidate_handoffs() {
        std::scoped_lock lock{mutex_};
        for (auto& entry : entries_) {
            entry.progress.handoff_marker = 0;
            entry.progress.route.reset();
        }
    }

    // Game thread. Return newly completed work stays for the local log. Position checks cannot move actors. Only one ordinary action can be in flight.
    std::size_t pump(runtime::IFalloutRuntime& runtime, GameClock clock, core::SnapshotClock::time_point now,
        ScheduleEvidence* evidence = nullptr) {
        std::scoped_lock lock{mutex_};
        const auto generation = runtime.generation();
        if (generation < generation_ && generation.valid()) return 0;
        if (generation != generation_) reset(generation);
        if (!generation.valid() || entries_.empty()) return 0;
        const auto minute = std::uint64_t{clock.day} * 1440 + clock.minute;
        if (now < next_pump_ && minute == last_minute_) return 0;
        next_pump_ = now + std::chrono::seconds{1};
        if (!source_) source_.emplace(generation);
        std::size_t completed = 0;
        for (auto& entry : entries_) {
            const auto day = active_day(entry, clock);
            auto& progress = entry.progress;
            if (pending_ && pending_->key == entry.key && (!day || day != progress.day ||
                now >= pending_->request.deadline || minute < last_minute_)) {
                cancel_pending();
                source_.emplace(generation);
            }
            if (minute < last_minute_) {
                progress.route.reset();
                progress.trip.reset();
                progress.handoff_marker = 0;
                progress.hold.reset();
                progress.marker = 0;
            }
            if (day && day != progress.day) {
                progress = {};
                progress.day = day;
            }
            if (entry.sleep || progress.done || !progress.day) continue;
            const auto start = std::uint64_t{*progress.day} * 1440 + entry.start_minute;
            const auto end = start + (1440 + entry.end_minute - entry.start_minute) % 1440;
            const bool closing = !entry.meet && minute == end && !preempted(entry, clock);
            if (!day && !closing) {
                progress.route.reset();
                progress.marker = 0;
                progress.trip.reset();
                progress.handoff_marker = 0;
                progress.hold.reset();
                continue;
            }
            const bool first = !progress.sampled && minute == start;
            progress.sampled = true;
            runtime::RuntimeActionRequest sample{runtime::RuntimeActionName::go_to_place, entry.actor, {},
                source_->token(), now + std::chrono::seconds{1}, "schedule:observe:" + entry.key};
            sample.form = entry.location_form;
            sample.form_plugin = entry.location_plugin;
            sample.observe_place = true;
            if (progress.hold && !progress.hold->verified && now >= progress.hold->deadline)
                progress.hold.reset();
            if (progress.hold) sample.wait_session = progress.hold->owner.token();
            const auto result = runtime.execute_action(sample);
            const bool valid = !result.pending && result.status == runtime::RuntimeActionStatus::succeeded && result.observed_marker;
            const auto marker = valid && result.at_place ? result.observed_marker : 0U;
            progress.at_marker = marker;
            progress.loaded = valid && result.schedule_loaded;
            progress.draining = result.schedule_draining;
            if (!progress.loaded || marker || progress.handoff_marker != result.observed_marker)
                progress.handoff_marker = 0;
            // A real arrival retires navigation. Work may then claim a separate activity.
            // A missed sample, takeover or explicit cancellation never re-arms the same phase.
            const bool activity = marker && !entry.meet;
            progress.destination = day && valid && !progress.loaded && !progress.arrived &&
                (activity || (!marker && result.schedule_leg)) && runtime.conversation_actions_ready()
                ? result.observed_marker : 0U;
            if (progress.route && (progress.destination != progress.route->marker ||
                activity != progress.activity || now >= progress.route->deadline))
                progress.route.reset();
            progress.activity = activity;
            auto& trip = progress.trip;
            if (!closing && !progress.arrived && valid && !marker && !progress.loaded && result.schedule_leg) {
                // A changed physical reference supersedes the old projection, even at the same marker ID.
                if (!trip || trip->marker != result.observed_marker || trip->leg != *result.schedule_leg)
                    trip.emplace(result.observed_marker, *result.schedule_leg, minute);
                trip->advance(minute, evidence);
            } else {
                // A virtual stop cannot satisfy a visit. Reconcile against the loaded actor and let
                // the normal action path check ownership again, even if an earlier walk is cooling down.
                if (trip && trip->stopped && day && progress.loaded && !marker && trip->marker == result.observed_marker) {
                    if (progress.walk_started) progress.handoff_marker = result.observed_marker;
                    if (evidence) ++evidence->walk_handoffs;
                }
                trip.reset();
            }
            if (pending_ && pending_->key == entry.key && (marker || !progress.loaded)) {
                cancel_pending();
                source_.emplace(generation);
            }
            if (entry.meet) {
                progress.arrived |= marker != 0;
            } else {
                // Only a start sample can begin a full stay. A gap or marker change breaks it permanently for this day.
                if (first) progress.marker = marker;
                else if (minute < last_minute_ || minute > last_minute_ + 1 || marker != progress.marker) progress.marker = 0;
                if (progress.hold) {
                    if (!progress.loaded || marker != progress.hold->marker ||
                        (progress.hold->verified && !result.schedule_held)) {
                        progress.hold.reset();
                    } else if (progress.hold->verified) {
                        if (minute > last_minute_ + 1) progress.hold->continuous = false;
                        if (closing && evidence && progress.hold->continuous && minute > progress.hold->since)
                            ++evidence->holds_finished;
                    } else if (result.schedule_held) {
                        progress.hold->since = minute;
                        progress.hold->verified = true;
                        if (evidence) ++evidence->holds_verified;
                    }
                }
                if (closing) progress.hold.reset();
                if (closing && progress.marker) {
                    progress.done = true;
                    ++completed;
                }
            }
        }
        last_minute_ = minute;
        if (pending_) {
            const auto result = runtime.execute_action(pending_->request);
            if (result.pending) return completed;
            const auto entry = std::ranges::find(entries_, pending_->key, &Entry::key);
            if (entry != entries_.end()) settle(entry->progress, pending_->request.name, result, now);
            cancel_pending();
            return completed;
        }
        for (std::size_t checked = 0; checked < entries_.size(); ++checked) {
            auto& entry = entries_[cursor_++ % entries_.size()];
            const auto day = active_day(entry, clock);
            if (!day) continue;
            auto& progress = entry.progress;
            if (progress.done || now < progress.next_try) continue;
            if (!entry.sleep) {
                if (!progress.loaded) {
                    auto& attempted = progress.activity ? progress.work_requested : progress.route_requested;
                    if (!progress.destination || progress.route || attempted || now < progress.retry_route) continue;
                    const auto expiry = progress.activity ? core::SnapshotClock::time_point::max() :
                        now + std::chrono::seconds{120};
                    auto route = std::make_shared<Hold>(generation, progress.destination, expiry);
                    runtime::RuntimeActionRequest request{runtime::RuntimeActionName::go_to_place, entry.actor, {},
                        route->owner.token(), now + std::chrono::seconds{5}, "schedule:route:" + entry.key};
                    request.form = entry.location_form;
                    request.form_plugin = entry.location_plugin;
                    request.schedule_marker = progress.destination;
                    request.schedule_activity = progress.activity;
                    const auto result = runtime.execute_action(request);
                    if (!result.pending && result.status == runtime::RuntimeActionStatus::succeeded) {
                        attempted = true;
                        progress.route = std::move(route);
                    } else progress.retry_route = now + std::chrono::seconds{5};
                    return completed;
                }
                if (progress.draining) continue;
                if (progress.at_marker) {
                    if (entry.meet || progress.hold_attempted || !runtime.conversation_actions_ready()) continue;
                    // Submit once per occurrence. An interrupted or manually released hold stays released.
                    progress.hold_attempted = true;
                    const auto deadline = now + std::chrono::seconds{20};
                    progress.hold = std::make_shared<Hold>(generation, progress.at_marker, deadline);
                    runtime::RuntimeActionRequest stay{runtime::RuntimeActionName::wait_here, entry.actor, {},
                        progress.hold->owner.token(), deadline, "schedule:stay:" + entry.key + ":" + std::to_string(++serial_)};
                    stay.wait_session = stay.cancellation;
                    stay.schedule_hold = true;
                    const auto result = runtime.execute_action(stay);
                    if (!result.pending && !result.verified_wait_for(stay)) progress.hold.reset();
                    return completed;
                }
            }
            // Sleep is tried first; when the NPC is not at its place yet it is sent there, normally every 90 seconds. Work
            // sends it back after a departure. A completed offscreen leg can shorten the normal walk interval.
            const bool place = entry.location_form != 0;
            const bool travel = place && (now >= progress.next_travel || progress.handoff_marker) &&
                (!entry.sleep || progress.tried_sleep);
            if (!travel && !entry.sleep) continue;
            auto request = runtime::RuntimeActionRequest{travel ? runtime::RuntimeActionName::go_to_place : runtime::RuntimeActionName::sleep,
                entry.actor, {}, source_->token(), now + std::chrono::seconds{20},
                std::string{entry.meet ? "schedule:meet:" : "schedule:"} + entry.key + ":" + std::to_string(*day) + ":" +
                    std::to_string(++serial_)};
            if (travel) progress.handoff_marker = 0;
            request.form = entry.location_form;
            request.form_plugin = entry.location_plugin;
            const auto result = runtime.execute_action(request);
            if (result.pending) pending_ = Pending{entry.key, std::move(request)};
            else settle(progress, request.name, result, now);
            return completed;
        }
        return completed;
    }

    // Retry only while the same meeting remains in the accepted list for this load.
    [[nodiscard]] std::optional<protocol_native::ScheduleArrival> arrival(core::RuntimeGeneration generation,
        const std::string& playthrough) {
        std::scoped_lock lock{mutex_};
        for (const auto& entry : entries_)
            if (generation == generation_ && entry.actor.playthrough_id == playthrough &&
                entry.progress.arrived && !entry.progress.sent && entry.once_day)
                return protocol_native::ScheduleArrival{entry.schedule_id, entry.revision, *entry.once_day};
        return std::nullopt;
    }

    // A delayed acknowledgement must never retire a later load's observation.
    void arrival_sent(const protocol_native::ScheduleArrival& wire, core::RuntimeGeneration generation,
        const std::string& playthrough) {
        std::scoped_lock lock{mutex_};
        for (auto& entry : entries_)
            if (generation == generation_ && entry.actor.playthrough_id == playthrough && entry.progress.arrived &&
                entry.schedule_id == wire.schedule_id && entry.revision == wire.revision && entry.once_day == wire.day)
                entry.progress.sent = true;
    }

private:
    struct Trip {
        std::uint32_t marker;
        runtime::RuntimeActionResult::ScheduleLeg leg;
        std::uint64_t last;
        double remaining;
        bool stopped{};

        Trip(std::uint32_t target, runtime::RuntimeActionResult::ScheduleLeg route, std::uint64_t minute)
            : marker{target}, leg{route}, last{minute},
              remaining{std::hypot(leg.from.x - leg.to.x, leg.from.y - leg.to.y, leg.from.z - leg.to.z) - leg.radius} {}

        // One radius per game minute. Charge the final partial step before counting virtual time on site.
        void advance(std::uint64_t minute, ScheduleEvidence* evidence) {
            const auto elapsed = minute - last;
            last = minute;
            if (!elapsed) return;
            const auto walking = std::min<double>(static_cast<double>(elapsed), std::ceil(remaining / leg.radius));
            remaining = std::max(0.0, remaining - walking * leg.radius);
            if (remaining > 0) return;
            if (evidence) {
                if (!stopped) ++evidence->estimates_due;
                evidence->simulated_stay_minutes += elapsed - static_cast<std::uint64_t>(walking);
            }
            stopped = true;
        }
    };
    // Identical context refreshes share the lease. Dropping the last occurrence revokes only its own package.
    struct Hold {
        Hold(core::RuntimeGeneration generation, std::uint32_t target, core::SnapshotClock::time_point expiry)
            : owner{generation}, marker{target}, deadline{expiry} {}
        ~Hold() { owner.cancel(); }
        core::CancellationSource owner;
        std::uint32_t marker;
        core::SnapshotClock::time_point deadline;
        std::uint64_t since{};
        bool verified{}, continuous{true};
    };
    struct Progress {
        std::optional<Trip> trip;
        std::shared_ptr<Hold> hold, route;
        std::uint32_t destination{};
        bool activity{}, route_requested{}, work_requested{}, draining{};
        core::SnapshotClock::time_point retry_route{};
        std::uint32_t at_marker{}, handoff_marker{};
        bool loaded{}, hold_attempted{}, walk_started{};
        core::SnapshotClock::time_point next_try{}, next_travel{};
        bool tried_sleep{}, done{}, sampled{}, arrived{}, sent{};
        std::optional<std::uint32_t> day;
        std::uint32_t marker{};
    };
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
        Progress progress{};

        // Even a reused revision cannot transfer evidence between actors, destinations or windows.
        bool same_target(const Entry& other) const {
            return actor.form_id == other.actor.form_id && runtime::social_plugin_equal(actor.origin_plugin, other.actor.origin_plugin) &&
                actor.playthrough_id == other.actor.playthrough_id && location_form == other.location_form &&
                runtime::social_plugin_equal(location_plugin, other.location_plugin) && sleep == other.sleep && meet == other.meet &&
                start_minute == other.start_minute && end_minute == other.end_minute && once_day == other.once_day;
        }
    };
    struct Pending {
        std::string key;
        runtime::RuntimeActionRequest request;
    };

    // One outstanding action owns the token. Revoke it before a stale VM ticket can be used again.
    void cancel_pending() {
        if (source_) source_->cancel();
        source_.reset();
        pending_.reset();
    }

    void reset(core::RuntimeGeneration generation) {
        cancel_pending();
        entries_.clear();
        generation_ = generation;
        sequence_ = last_minute_ = 0;
        next_pump_ = {};
    }

    // Meetings take precedence over the same actor's daily work and sleep.
    bool preempted(const Entry& entry, GameClock clock) const {
        return !entry.meet && std::ranges::any_of(entries_, [&](const Entry& other) {
            return other.meet && other.once_day && other.once_day == routine_day(other.start_minute, other.end_minute, clock) &&
                other.actor.form_id == entry.actor.form_id && runtime::social_plugin_equal(other.actor.origin_plugin, entry.actor.origin_plugin);
        });
    }

    std::optional<std::uint32_t> active_day(const Entry& entry, GameClock clock) const {
        const auto day = routine_day(entry.start_minute, entry.end_minute, clock);
        if (!day || (entry.once_day && day != entry.once_day) || preempted(entry, clock)) return std::nullopt;
        return day;
    }

    [[nodiscard]] static std::optional<std::uint32_t> form_id(const std::string& text) {
        std::uint32_t value{};
        if (text.size() != 10 || !text.starts_with("0x")) return std::nullopt;
        const auto parsed = std::from_chars(text.data() + 2, text.data() + 10, value, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != text.data() + 10 || value == 0 || (value >> 24) == 0xFF) return std::nullopt;
        return value;
    }

    // What one answer means for the occurrence: a sleeping NPC is done for the night; a walk is not repeated for a
    // while. Only the independent position sample can certify arrival.
    static void settle(Progress& progress, runtime::RuntimeActionName name, const runtime::RuntimeActionResult& result,
        core::SnapshotClock::time_point now) {
        const bool succeeded = !result.pending && result.status == runtime::RuntimeActionStatus::succeeded;
        progress.next_try = now + std::chrono::seconds{15};
        if (name == runtime::RuntimeActionName::sleep) {
            progress.tried_sleep = true;
            progress.done = succeeded;
            return;
        }
        progress.walk_started = succeeded;
        progress.next_travel = now + std::chrono::seconds{succeeded ? 90 : 30};
    }

    std::mutex mutex_;
    core::RuntimeGeneration generation_{};
    std::vector<Entry> entries_;
    std::uint64_t sequence_{}, last_minute_{};
    std::optional<Pending> pending_;
    std::optional<core::CancellationSource> source_;
    core::SnapshotClock::time_point next_pump_{};
    std::size_t cursor_{};
    std::uint64_t serial_{};
};

}  // namespace synth::client
