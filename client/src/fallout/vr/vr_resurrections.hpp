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
    std::unordered_map<std::uint32_t, Watch> watches_, living_;
    std::optional<core::SceneIdentity> death_scene_;
    std::string session_, save_;
    std::uint64_t generation_{}, ticks_{}, frame_{};
    core::SnapshotClock::time_point last_{};

public:
    void reset() noexcept { *this = {}; }

    // Death requires alive then dead. A return requires dead then two living samples.
    // Missing actors, ambiguous identity, menus, loads and clock jumps break continuity.
    template <class Submit>
    void observe(const Snapshot& scene, const std::string& session, Submit submit, bool observe_deaths,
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
            ticks < ticks_ || ticks - ticks_ >= 10'000'000 / 24) {
            watches_.clear();
            living_.clear();
        }
        // Keep the location attached to a death within one continuously sampled cell.
        const auto& cell = scene->world()->scene;
        observe_deaths = observe_deaths && cell && cell->valid(scene->world()->interior);
        if (!observe_deaths || death_scene_ != cell) living_.clear();
        death_scene_ = cell;
        session_ = session;
        generation_ = scene->generation().value();
        save_ = scene->player().playthrough_id();
        last_ = time;
        frame_ = scene->frame();
        ticks_ = ticks;

        decltype(watches_) next, living;
        std::vector<core::ActorEvent> events;
        for (const auto& actor : scene->actors()) {
            const auto id = actor.form_id();
            if (id == 0x14 || (id >> 24) == 0xFF || !actor.observation_handle() || !actor.base_form_id() ||
                actor.disabled() || !actor.conversation_area_available() || actor.playthrough_id() != save_ ||
                std::ranges::count(scene->actors(), id, &core::ActorSnapshot::form_id) != 1) continue;
            const auto matches = [&](const Watch& watch) {
                return watch.handle == actor.observation_handle() && watch.base == actor.base_form_id() &&
                       watch.plugin == actor.origin_plugin() && watch.base_plugin == actor.base_origin_plugin();
            };
            if (!actor.alive() && actor.life_state() == "dead") {
                // Only the immediately preceding living sample can establish a death. Never adopt a corpse as a kill.
                const auto prior = living_.find(id);
                if (observe_deaths && prior != living_.end() && matches(prior->second) &&
                    events.size() < core::ActorEventMailbox::capacity)
                    events.push_back({core::ActorEventKind::death, id, 0, 0, 0, 0, time});
                if (next.size() < core::ActorEventMailbox::capacity)
                    next.emplace(id, Watch{actor.observation_handle(), actor.base_form_id(), actor.origin_plugin(),
                                           actor.base_origin_plugin(), false});
                continue;
            }
            if (!actor.alive() || actor.life_state() != "alive") continue;
            const auto found = watches_.find(id);
            if (found == watches_.end()) {
                if (observe_deaths && living.size() < core::ActorEventMailbox::capacity)
                    living.emplace(id, Watch{actor.observation_handle(), actor.base_form_id(), actor.origin_plugin(),
                                             actor.base_origin_plugin(), true});
                continue;
            }
            auto& watch = found->second;
            if (!matches(watch)) continue;
            if (watch.alive && events.size() < core::ActorEventMailbox::capacity)
                events.push_back({core::ActorEventKind::resurrected, id, 0, 0, 0, 0, time});
            watch.alive = true;
            if (next.size() < core::ActorEventMailbox::capacity) next.emplace(id, std::move(watch));
        }
        living_ = std::move(living);
        watches_ = std::move(next);
        if (events.empty()) return;
        // VR binds synchronously to this one scene. Its generation owns the odd epoch, with no callback mailbox.
        const auto epoch = (generation_ << 1) | 1;
        client::ActorEventSceneBinder binder{session, epoch, scene};
        auto batch = binder.bind(session, epoch, scene, events, {scene, {}}, now);
        if (!batch || batch->events.empty() || !submit(batch)) return;
        for (const auto& record : batch->events) {
            if (record.evidence.kind != core::ActorEventKind::resurrected) continue;
            // The accepted return is also the living sample for a death on the next tick.
            auto watch = watches_.extract(record.evidence.actor);
            if (observe_deaths && !watch.empty() && living_.size() < core::ActorEventMailbox::capacity)
                living_.insert(std::move(watch));
        }
    }
};

} // namespace synth::adapters
