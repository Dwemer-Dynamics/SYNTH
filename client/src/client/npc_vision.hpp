// Background NPC looks (vision.npc_background.v1, flat, [PipVision] BackgroundNpcs): the periodic world snapshots say who is
// in front of the player. Once the player has stood still in one scene for SETTLE, the nearest calm NPC in view that has no
// look yet (the init's npc_vision_known) and was not tried this session becomes due, at most one every SPACING. An NPC's
// first reply allows one more try, because the server may have had no character for it before. The session
// then takes one HUD-free npc_describe picture of it; the server describes it only while the NPC has no current look.
// Plain data only: nothing here touches the game. Game thread only.

#pragma once

#include "core/runtime_actors.hpp"
#include "core/snapshot.hpp"
#include "targeting/targeting.hpp"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <optional>
#include <string>
#include <unordered_set>
#include <utility>
#include <vector>

namespace synth::client {

class NpcVision final {
public:
    using Clock = core::SnapshotClock;
    static constexpr auto SETTLE = std::chrono::seconds{10};
    static constexpr auto SPACING = std::chrono::seconds{120};
    // The pause before another try when a wall hid the candidate.
    static constexpr auto BLOCKED_PAUSE = std::chrono::seconds{10};
    // A candidate older than this is not used: the periodic snapshots stopped.
    static constexpr auto CANDIDATE_AGE = std::chrono::seconds{5};
    // Farther than this an NPC is too small in the picture to describe.
    static constexpr double RANGE = 600.0;
    // cos(25 degrees) around the camera's view: well inside the default flat field of view.
    static constexpr double VIEW = 0.906;
    // From an NPC's feet to about its chest.
    static constexpr double CHEST = 80.0;
    // The camera may drift this far in game units and still count as standing still.
    static constexpr double STILL = 24.0;
    // At most this many NPCs are remembered as tried in one session; a longer session simply stops trying.
    static constexpr std::size_t MAX_TRIED = 512;

    // The init's NPCs that already have a look; they are never due. Replaces the previous init's list.
    void seed(const std::vector<std::string>& keys) {
        known_.clear();
        for (const auto& known : keys) known_.insert(lowercase(known));
    }

    // The NPC with this playthrough|plugin|form id replied: its first reply this session allows one more try.
    void replied(const std::string& actor) {
        if (replied_.size() < MAX_TRIED && replied_.insert(lowercase(actor)).second) tried_.erase(lowercase(actor));
    }

    // Follower equipment or Power Armor changed: clear both known_ and tried_ so BackgroundVision refreshes it.
    void invalidate(const std::string& actor) {
        const auto id = lowercase(actor);
        known_.erase(id);
        tried_.erase(id);
    }

    // Notes where the player stands and picks the candidate of this snapshot.
    void observe(const core::RuntimeSnapshot& snapshot, Clock::time_point now) {
        candidate_.reset();
        const auto& world = snapshot.world();
        if (snapshot.variant() != core::RuntimeVariant::flat || !world || !world->scene || snapshot.player().in_combat()) {
            scene_.reset();
            return;
        }
        const auto& position = snapshot.player_pose().position();
        if (scene_ != world->scene || targeting::distance(position, stood_) > STILL) {
            scene_ = world->scene;
            stood_ = position;
            since_ = now;
            return;
        }
        if (now - since_ < SETTLE || tried_.size() >= MAX_TRIED) return;
        double nearest = RANGE;
        for (const auto& actor : snapshot.actors()) {
            const auto away = visible_distance(snapshot, actor);
            if (!away || *away > nearest) continue;
            auto id = key(actor);
            if (known_.contains(id) || tried_.contains(id)) continue;
            nearest = *away;
            candidate_ = Candidate{actor.form_id(), std::move(id)};
        }
        seen_ = now;
    }

    // The form id of the NPC to picture now. The caller then calls chosen() or blocked().
    [[nodiscard]] std::optional<std::uint32_t> due(Clock::time_point now) const {
        if (!candidate_ || now < next_ || now - seen_ > CANDIDATE_AGE) return std::nullopt;
        return candidate_->form_id;
    }

    // The candidate's picture is being prepared.
    void chosen(Clock::time_point now) {
        chosen_ = candidate_;
        next_ = now + SPACING;
    }

    // Something solid stands between the player and the candidate.
    void blocked(Clock::time_point now) { next_ = now + BLOCKED_PAUSE; }

    // The chosen NPC in the picture's own snapshot, still calm and in view; it is then tried for this session, whatever the
    // capture's outcome. nullptr when it moved out of view: another NPC never takes its place.
    [[nodiscard]] const core::ActorSnapshot* take(const core::RuntimeSnapshot& snapshot) {
        const auto chosen = std::exchange(chosen_, std::nullopt);
        if (!chosen || snapshot.player().in_combat()) return nullptr;
        for (const auto& actor : snapshot.actors()) {
            if (actor.form_id() != chosen->form_id || key(actor) != chosen->key || !visible_distance(snapshot, actor)) continue;
            tried_.insert(chosen->key);
            return &actor;
        }
        return nullptr;
    }

private:
    struct Candidate final {
        std::uint32_t form_id{};
        std::string key;
    };

    // How far a calm, placed NPC of this playthrough is from the camera; empty when out of range or out of view.
    static std::optional<double> visible_distance(const core::RuntimeSnapshot& snapshot, const core::ActorSnapshot& actor) {
        if (actor.form_id() == 0x14 || core::runtime_form_id(actor.form_id()) || actor.origin_plugin().empty() ||
            actor.in_combat() || actor.hostile_to_player() || !targeting::dialogue_actor_available(actor) ||
            actor.playthrough_id() != snapshot.player().playthrough_id()) return std::nullopt;
        const auto& eye = snapshot.player_pose().position();
        const auto& forward = snapshot.player_pose().forward().value();
        const core::Vec3 to{actor.position().x - eye.x, actor.position().y - eye.y, actor.position().z + CHEST - eye.z};
        const auto away = std::hypot(to.x, to.y, to.z);
        if (!std::isfinite(away) || away < 1.0 || away > RANGE) return std::nullopt;
        if ((to.x * forward.x + to.y * forward.y + to.z * forward.z) / away < VIEW) return std::nullopt;
        return away;
    }

    // The server's NPC key: the lowercase playthrough, plugin and full form id.
    static std::string key(const core::ActorSnapshot& actor) {
        char form[16]{};
        std::snprintf(form, sizeof(form), "0x%08x", actor.form_id());
        return lowercase(actor.playthrough_id() + "|" + actor.origin_plugin() + "|" + form);
    }

    static std::string lowercase(std::string text) {
        std::ranges::transform(text, text.begin(), [](unsigned char c) { return static_cast<char>(c >= 'A' && c <= 'Z' ? c + 32 : c); });
        return text;
    }

    std::optional<core::SceneIdentity> scene_;
    core::Vec3 stood_{};
    Clock::time_point since_{};
    Clock::time_point seen_{};
    Clock::time_point next_{};
    std::optional<Candidate> candidate_;
    std::optional<Candidate> chosen_;
    std::unordered_set<std::string> known_;
    std::unordered_set<std::string> tried_;
    std::unordered_set<std::string> replied_;
};

}  // namespace synth::client
