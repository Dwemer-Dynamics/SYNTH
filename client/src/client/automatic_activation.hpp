#pragma once

#include "protocol/v1_codec.hpp"
#include "targeting/targeting.hpp"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <optional>
#include <ranges>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::client {

// The picked and nearest paths use the same physical automatic-hearing limit.
// Availability, actor classes and explicit user settings remain the caller's policy.
[[nodiscard]] inline targeting::TargetingResult select_flat_automatic_activation(
    const core::RuntimeSnapshot& snapshot,core::SnapshotClock::time_point now,
    core::RuntimeGeneration generation,double hearing_distance,
    const std::function<bool(const core::ActorSnapshot&)>& eligible = {}) {
    using targeting::TargetingStatus;
    if(snapshot.variant()!=core::RuntimeVariant::flat)
        return {TargetingStatus::unavailable_pose,{}};
    if(snapshot.generation()!=generation||snapshot.frame()==0||now<snapshot.captured_at()||
        now-snapshot.captured_at()>std::chrono::seconds{2})return {TargetingStatus::stale_pose,{}};
    if(!std::isfinite(hearing_distance)||hearing_distance<=0||!snapshot.player().alive()||snapshot.player().disabled()||
        (snapshot.actors_observation()!="complete"&&snapshot.actors_observation()!="partial"))return {};
    const context::PlaythroughIdentity playthrough{snapshot.player().playthrough_id()};
    const auto physical=[&](const core::ActorSnapshot& actor) {
        return actor.form_id()!=0x14&&actor.conversation_area_available()&&(!eligible||eligible(actor));
    };
    auto picked=targeting::select_flat_crosshair(snapshot,playthrough,{hearing_distance,75},physical);
    if(picked.target||picked.status==TargetingStatus::identity_mismatch)return picked;
    return targeting::select_nearest(snapshot,playthrough,snapshot.player_pose().position(),hearing_distance,physical);
}

// A suppressed greeting is a retryable policy decision, not a permanent actor
// blacklist. Admission is bounded while backend salutation/day cooldowns retain authority.
class AutomaticActivationCadence final {
public:
    static constexpr std::size_t capacity=128;
    static constexpr auto retry_interval=std::chrono::seconds{60};
    [[nodiscard]] bool due(std::string_view actor,core::SnapshotClock::time_point now) const noexcept {
        if(actor.empty()||actor.size()>512)return false;
        const auto found=std::ranges::find_if(entries_,[&](const auto& entry){return entry.actor==actor;});
        return found==entries_.end()||now>=found->next;
    }
    void admitted(std::string actor,core::SnapshotClock::time_point now) {
        if(actor.empty()||actor.size()>512)return;
        const auto found=std::ranges::find_if(entries_,[&](const auto& entry){return entry.actor==actor;});
        if(found!=entries_.end()) {found->next=now+retry_interval;return;}
        if(entries_.size()==capacity)entries_.erase(std::ranges::min_element(entries_,{},&Entry::next));
        entries_.push_back({std::move(actor),now+retry_interval});
    }
    void forget(std::string_view actor) {std::erase_if(entries_,[&](const auto& entry){return entry.actor==actor;});}
    void clear() noexcept {entries_.clear();}
    [[nodiscard]] std::size_t size() const noexcept {return entries_.size();}
private:
    struct Entry final {std::string actor;core::SnapshotClock::time_point next;};
    std::vector<Entry> entries_;
};

// Server-activated Return Greetings queue (Flat + VR, engine-free):
// Instead of periodically scanning all nearby actors, only NPCs the server activated are queued (up to 16).
// Each waits up to 60s to come within hearing distance and line of sight (accepting either side's LOS),
// records the exact last hold reason on expiry (too_far, out_of_sight, not_idle_speaker, fighting, not_loaded,
// game_busy), clears when the dialogue menu opens, and retries busy responses up to 4 times with 10s delay.
class ReturnGreetingQueue final {
public:
    using Clock = core::SnapshotClock;
    static constexpr std::size_t max_queued = 16;
    static constexpr auto wait_ttl = std::chrono::seconds{60};
    static constexpr auto retry_delay = std::chrono::seconds{10};
    static constexpr auto load_grace = std::chrono::seconds{5};
    static constexpr int max_attempts = 4;

    struct QueuedGreeting final {
        protocol_native::Identity actor;
        std::string key;
        std::uint64_t generation{};
        Clock::time_point not_before{};
        Clock::time_point until{};
        int attempts{};
        std::string last_hold_reason{"not_checked"};
    };

    struct ExpiredGreeting final {
        std::string key;
        std::string reason;      // "expired" or "session_changed"
        std::string hold_reason; // last check failed while waiting
    };

    void note_generation(std::uint64_t generation, Clock::time_point now) {
        if (generation == generation_) return;
        generation_ = generation;
        ready_since_ = now;
        entries_.clear();
    }

    // Enqueues an activated NPC once. Returns false when empty, invalid generation, duplicate, or full.
    [[nodiscard]] bool enqueue(protocol_native::Identity actor, std::string key,
                               std::uint64_t generation, Clock::time_point now) {
        if (key.empty() || key.size() > 512 || generation == 0) return false;
        if (generation_ != generation) note_generation(generation, now);
        if (std::ranges::any_of(entries_, [&](const auto& item) { return item.key == key; })) return false;
        if (entries_.size() >= max_queued) return false;
        const auto earliest = std::max(now, ready_since_ + load_grace);
        entries_.push_back(QueuedGreeting{
            std::move(actor), std::move(key), generation, earliest, now + wait_ttl, 0, "not_checked"});
        return true;
    }

    // Retries a busy or transient-failure greeting up to max_attempts times.
    [[nodiscard]] bool requeue(QueuedGreeting greeting, Clock::time_point now) {
        if (greeting.attempts >= max_attempts || greeting.key.empty() || greeting.generation == 0) return false;
        if (greeting.generation != generation_) return false;
        if (entries_.size() >= max_queued) return false;
        if (std::ranges::any_of(entries_, [&](const auto& item) { return item.key == greeting.key; })) return false;
        greeting.not_before = now + retry_delay;
        greeting.until = std::max(greeting.until, greeting.not_before + wait_ttl);
        entries_.push_back(std::move(greeting));
        return true;
    }

    // Dialogue menu opened: player is already talking, so drop all pending return greetings.
    std::vector<ExpiredGreeting> clear_for_dialogue_menu() {
        std::vector<ExpiredGreeting> dropped;
        dropped.reserve(entries_.size());
        for (const auto& item : entries_) {
            dropped.push_back({item.key, "in_dialogue", item.last_hold_reason});
        }
        entries_.clear();
        return dropped;
    }

    void forget(std::string_view key) {
        std::erase_if(entries_, [&](const auto& item) { return item.key == key; });
    }

    void clear() noexcept { entries_.clear(); }
    [[nodiscard]] std::size_t size() const noexcept { return entries_.size(); }
    [[nodiscard]] bool empty() const noexcept { return entries_.empty(); }

    // Drops stale-generation or expired entries, returning their final hold reasons for diagnostics.
    [[nodiscard]] std::vector<ExpiredGreeting> expire(std::uint64_t generation, Clock::time_point now) {
        std::vector<ExpiredGreeting> expired;
        std::erase_if(entries_, [&](const QueuedGreeting& item) {
            if (item.generation != generation) {
                expired.push_back({item.key, "session_changed", item.last_hold_reason});
                return true;
            }
            if (now >= item.until) {
                expired.push_back({item.key, "expired", item.last_hold_reason});
                return true;
            }
            return false;
        });
        return expired;
    }

    // Evaluates only the queued entries against `snapshot`. Accepts bidirectional LOS (actor.line_of_sight() != false
    // OR player_sees_actor(actor)). Pops and returns the first ready greeting (incrementing attempts), or nullopt.
    template <class KeyOf, class EligibleFn, class PlayerSeesFn>
    [[nodiscard]] std::optional<QueuedGreeting> take_ready(
        const core::RuntimeSnapshot& snapshot, Clock::time_point now, double hearing_distance,
        bool game_busy, KeyOf&& key_of, EligibleFn&& eligible, PlayerSeesFn&& player_sees_actor) {
        if (entries_.empty()) return std::nullopt;
        if (game_busy || snapshot.player().in_combat()) {
            for (auto& item : entries_) item.last_hold_reason = "game_busy";
            return std::nullopt;
        }
        for (auto it = entries_.begin(); it != entries_.end(); ++it) {
            if (now < it->not_before) continue;
            const auto found = std::ranges::find_if(snapshot.actors(), [&](const core::ActorSnapshot& actor) {
                return key_of(actor) == it->key;
            });
            if (found == snapshot.actors().end()) {
                it->last_hold_reason = "not_loaded";
                continue;
            }
            const auto& actor = *found;
            if (actor.in_combat() || actor.hostile_to_player()) {
                it->last_hold_reason = "fighting";
                continue;
            }
            const double dist = targeting::distance(snapshot.player_pose().position(), actor.position());
            if (!std::isfinite(hearing_distance) || hearing_distance <= 0.0 || dist > hearing_distance) {
                it->last_hold_reason = "too_far";
                continue;
            }
            const bool npc_sees_player = actor.line_of_sight() == true;
            const bool either_los = npc_sees_player || player_sees_actor(actor);
            if (!either_los) {
                it->last_hold_reason = "out_of_sight";
                continue;
            }
            if (!targeting::dialogue_actor_available(actor) || !eligible(actor)) {
                it->last_hold_reason = "not_idle_speaker";
                continue;
            }
            auto selected = std::move(*it);
            entries_.erase(it);
            ++selected.attempts;
            return selected;
        }
        return std::nullopt;
    }

private:
    std::uint64_t generation_{};
    Clock::time_point ready_since_{};
    std::vector<QueuedGreeting> entries_;
};

} // namespace synth::client
