#pragma once

// Flat PipVision scheduling. The game thread owns registration and framing. A worker may publish
// one availability result, never a game object. Session retirement cancels both reads and uploads.
#include "core/cancellation.hpp"
#include "core/menu_bridge.hpp"
#include "core/snapshot.hpp"
#include "targeting/targeting.hpp"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <utility>

namespace synth::client {

class AutoPortraits final {
public:
    using Clock = core::SnapshotClock;
    using Actor = core::MenuBridge::Actor;
    static constexpr auto pause = std::chrono::seconds{15};

    struct Check final {
        Actor actor;
        core::SceneIdentity scene;
        Clock::time_point deadline;
        std::string playthrough;
        std::atomic_bool missing{}, present{};
    };

    // Apply a settings reload without changing configuration borrowed by workers.
    void enable(bool value) {
        if (value == enabled_) return;
        cancel();
        entries_.clear();
        enabled_ = value;
    }

    [[nodiscard]] bool enabled() const noexcept { return enabled_; }

    // A manual operation or settings change retires even an already queued automatic upload.
    void cancel() noexcept {
        if (source_) source_->cancel();
        source_.reset();
        check_.reset();
    }

    // Manual portraits bypass the timers but still space out subsequent automatic work.
    void captured(Clock::time_point now) noexcept {
        next_ = now + pause;
        check_.reset();
    }

    // Give each placed actor its own settle time. Only a real crosshair pick can use a check slot.
    // A bounded current-scene set avoids a per-frame crowd scan and retires actors that have left.
    [[nodiscard]] std::shared_ptr<Check> observe(const core::RuntimeSnapshot& snapshot, Clock::time_point now,
                                                const core::CancellationToken& session) {
        if (!enabled_ || snapshot.player().in_combat() || session.is_cancelled() || snapshot.generation() != session.generation() ||
            snapshot.variant() != core::RuntimeVariant::flat || !snapshot.world() || !snapshot.world()->scene) return {};
        if (check_ && check_->present.load(std::memory_order_acquire)) {
            // Avoid polling an existing portrait while the actor remains in the scene.
            if (auto it = entries_.find(check_->actor.form); it != entries_.end() && it->second.actor == check_->actor)
                it->second.ready = Clock::time_point::max();
            cancel();
        }
        if (check_ && now >= check_->deadline) cancel();
        std::erase_if(entries_, [&](const auto& item) { return now - item.second.seen > std::chrono::minutes{1}; });
        Entry* picked = nullptr;
        for (const auto& actor : snapshot.actors()) {
            if (!eligible(actor) || actor.playthrough_id() != snapshot.player().playthrough_id()) continue;
            auto it = entries_.find(actor.form_id());
            if (it == entries_.end() && entries_.size() >= 256) continue;
            Actor id{actor.form_id(), actor.base_form_id(), actor.origin_plugin(), actor.base_origin_plugin(), {}};
            auto& entry = entries_[actor.form_id()];
            if (entry.actor != id) entry = Entry{std::move(id), now + pause, now};
            entry.seen = now;
            if (snapshot.picked_actor_form_id() == actor.form_id()) picked = &entry;
        }
        if (!picked || check_ || now < next_ || now < picked->ready || picked->attempts >= 3) return {};
        ++picked->attempts;
        picked->ready = now + pause;
        source_.emplace(session);
        check_ = std::make_shared<Check>();
        check_->actor = picked->actor;
        check_->scene = *snapshot.world()->scene;
        check_->playthrough = snapshot.player().playthrough_id();
        check_->deadline = now + std::chrono::seconds{8};
        return check_;
    }

    // The worker has no authority to capture. Its answer expires even when the pump is paused.
    [[nodiscard]] bool ready(Clock::time_point now) const noexcept {
        return enabled_ && check_ && now < check_->deadline && now >= next_ &&
               !source_->is_cancelled() && check_->missing.load(std::memory_order_acquire);
    }

    // Recheck the fresh pick and physical scene after hiding the HUD. Never substitute a nearby actor.
    [[nodiscard]] bool matches(const core::RuntimeSnapshot& snapshot, Clock::time_point now) const {
        if (!ready(now) || snapshot.player().in_combat() || snapshot.variant() != core::RuntimeVariant::flat ||
            snapshot.generation() != token().generation() || !snapshot.world() || snapshot.world()->scene != check_->scene ||
            snapshot.player().playthrough_id() != check_->playthrough || snapshot.picked_actor_form_id() != check_->actor.form ||
            std::ranges::count(snapshot.actors(), check_->actor.form, &core::ActorSnapshot::form_id) != 1) return false;
        return std::ranges::any_of(snapshot.actors(), [&](const auto& actor) {
            return eligible(actor) && actor.playthrough_id() == snapshot.player().playthrough_id() &&
                actor.form_id() == check_->actor.form && actor.base_form_id() == check_->actor.base &&
                actor.origin_plugin() == check_->actor.plugin && actor.base_origin_plugin() == check_->actor.base_plugin;
        });
    }

    [[nodiscard]] core::CancellationToken token() const noexcept {
        return source_ ? source_->token() : core::CancellationToken{};
    }

private:
    // Skip transient identities, hostiles and actors unavailable for a portrait.
    static bool eligible(const core::ActorSnapshot& actor) {
        return actor.form_id() != 0x14 && !core::runtime_form_id(actor.form_id()) &&
            !actor.in_combat() && !actor.hostile_to_player() && targeting::dialogue_actor_available(actor);
    }

    struct Entry final {
        Actor actor;
        Clock::time_point ready{}, seen{};
        unsigned attempts{};
    };
    bool enabled_{};
    Clock::time_point next_{};
    std::map<std::uint32_t, Entry> entries_;
    std::optional<core::CancellationSource> source_;
    std::shared_ptr<Check> check_;
};

}  // namespace synth::client
