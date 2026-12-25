// Revalidate the original player and NPC before allowing optional speech.
#include "features/speech/FillerAdmission.h"

#include "client/wire_identity.hpp"
#include "targeting/targeting.hpp"

namespace synth::client {

// Enable optional cached filler playback for both Flat and VR lanes (gated by session config and server capability).
bool FillerAdmission::available(core::RuntimeVariant argVariant) noexcept {
    switch (argVariant) {
    case core::RuntimeVariant::flat: return true;
    case core::RuntimeVariant::vr: return true;
    }
    return false;
}

// Reject ambiguous identities before publishing a scene to the worker.
std::shared_ptr<FillerAdmission> FillerAdmission::retain(
    const std::shared_ptr<const core::RuntimeSnapshot>& argSnapshot, const protocol_native::Identity& argTarget,
    const core::CancellationToken& argOwner, core::RuntimeVariant argVariant) {
    if (!argSnapshot || argSnapshot->variant() != argVariant || argSnapshot->generation() != argOwner.generation() ||
        argOwner.is_cancelled()) return {};
    const auto key = wire_actor_key(argTarget);
    auto result = std::make_shared<FillerAdmission>();
    for (const auto& npc : argSnapshot->actors()) {
        if (wire_actor_key(wire_identity(npc)) != key) continue;
        if (!result->scene.actors.empty() || !npc.form_id() || npc.form_id() == argSnapshot->player().form_id() ||
            (npc.form_id() >> 24) == 0xff || !npc.base_form_id() || npc.base_origin_plugin().empty()) return {};
        result->scene.actors.push_back({argOwner, npc.form_id(), npc.base_form_id(), npc.origin_plugin(),
            npc.base_origin_plugin(), npc.playthrough_id(), npc.name(), true, {}});
    }
    result->scene.original = argSnapshot;
    result->actor = key;
    return result->eligible(argSnapshot.get(), core::SnapshotClock::now()) ? result : nullptr;
}

// Fresh exact-actor capture only. Never reacquire a different crosshair or gaze target.
bool FillerAdmission::eligible(const core::RuntimeSnapshot* argLive, core::SnapshotClock::time_point argNow) const {
    if (scene.actors.size() != 1 || !argLive || !scene.matches(*argLive, argNow) ||
        !targeting::dialogue_actor_available(argLive->player()) || argLive->player().in_combat()) return false;
    if (argLive->variant() == core::RuntimeVariant::vr && (!argLive->hmd_pose() ||
        !argLive->hmd_pose()->fresh_at(argNow) || argLive->hmd_pose()->frame() != argLive->frame())) return false;
    unsigned matches{};
    for (const auto& npc : argLive->actors()) {
        if (npc.talking_to_player()) return false;
        if (npc.form_id() != scene.actors.front().form_id) continue;
        if (npc.in_combat() || npc.hostile_to_player()) return false;
        ++matches;
    }
    return matches == 1;
}

}  // namespace synth::client
