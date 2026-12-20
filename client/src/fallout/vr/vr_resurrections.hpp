#pragma once

#include "client/actor_event_binding.hpp"
#include <unordered_map>

namespace synth::adapters {

// Game pump only. Observe the existing periodic VR scene without a death hook or a second world scan.
class VrResurrections final {
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    struct Watch {
        std::uint32_t handle, base;
        std::string plugin, base_plugin;
        bool alive;
    };
    std::unordered_map<std::uint32_t, Watch> watches_;
    std::string session_, save_;
    std::uint64_t generation_{}, ticks_{}, frame_{};
    core::SnapshotClock::time_point last_{};

public:
    void reset() noexcept { *this = {}; }

    // Require consecutive dead, alive, alive samples. Any missing actor, ambiguous identity, menu, load,
    // sample gap or clock jump breaks continuity. A full delivery queue may retry only while still alive.
    template <class Submit>
    void observe(const Snapshot& scene, const std::string& session, Submit submit,
                 core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        using namespace std::chrono;
        if (!scene || scene->variant() != core::RuntimeVariant::vr || !scene->world() ||
            scene->player().form_id() != 0x14 || session.empty() || scene->player().playthrough_id() == "unknown" ||
            !scene->frame() || !scene->game_time_ticks() || now < scene->captured_at() ||
            now - scene->captured_at() > client::ActorEventSceneBinder::maximum_capture_delay) {
            reset();
            return;
        }
        const auto time = scene->captured_at();
        const auto ticks = scene->game_time_ticks();
        // The clock advances by ten million ticks per game day. Even one skipped game hour breaks the watch.
        if (session_ != session || generation_ != scene->generation().value() || save_ != scene->player().playthrough_id() ||
            frame_ >= scene->frame() || time - last_ < seconds{1} || time - last_ > seconds{5} ||
            ticks < ticks_ || ticks - ticks_ >= 10'000'000 / 24) watches_.clear();
        session_ = session;
        generation_ = scene->generation().value();
        save_ = scene->player().playthrough_id();
        last_ = time;
        frame_ = scene->frame();
        ticks_ = ticks;

        decltype(watches_) next;
        std::vector<core::ActorEvent> events;
        for (const auto& actor : scene->actors()) {
            const auto id = actor.form_id();
            if (id == 0x14 || (id >> 24) == 0xFF || !actor.observation_handle() || !actor.base_form_id() ||
                actor.disabled() || !actor.conversation_area_available() || actor.playthrough_id() != save_ ||
                std::ranges::count(scene->actors(), id, &core::ActorSnapshot::form_id) != 1) continue;
            if (!actor.alive() && actor.life_state() == "dead") {
                if (next.size() < core::ActorEventMailbox::capacity)
                    next.emplace(id, Watch{actor.observation_handle(), actor.base_form_id(), actor.origin_plugin(),
                                           actor.base_origin_plugin(), false});
                continue;
            }
            const auto found = watches_.find(id);
            if (!actor.alive() || actor.life_state() != "alive" || found == watches_.end()) continue;
            auto& watch = found->second;
            if (watch.handle != actor.observation_handle() || watch.base != actor.base_form_id() ||
                watch.plugin != actor.origin_plugin() || watch.base_plugin != actor.base_origin_plugin()) continue;
            if (watch.alive) events.push_back({core::ActorEventKind::resurrected, id, 0, 0, 0, 0, time});
            watch.alive = true;
            if (next.size() < core::ActorEventMailbox::capacity) next.emplace(id, std::move(watch));
        }
        watches_ = std::move(next);
        if (events.empty()) return;
        // VR binds synchronously to this one scene. Its generation owns the odd epoch, with no callback mailbox.
        const auto epoch = (generation_ << 1) | 1;
        client::ActorEventSceneBinder binder{session, epoch, scene};
        auto batch = binder.bind(session, epoch, scene, events, {scene, {}}, now);
        if (batch && !batch->events.empty() && submit(batch))
            for (const auto& record : batch->events) watches_.erase(record.evidence.actor);
    }
};

} // namespace synth::adapters
