// Retain a typed turn and its exact actor across the asynchronous cache request.
#pragma once

#include "presentation/scene_admission.hpp"
#include "protocol/v1_codec.hpp"

#include <atomic>
#include <memory>
#include <string>

namespace synth::client {

class FillerTurn;

struct FillerAdmission final {
    presentation::SceneAdmission scene;
    std::string actor;
    bool drainedSubmission{};
    // Dispatch publishes the child for the game thread after retaining the scene.
    std::atomic<std::shared_ptr<FillerTurn>> request{};

    [[nodiscard]] static bool available(core::RuntimeVariant argVariant) noexcept;
    [[nodiscard]] static std::shared_ptr<FillerAdmission> retain(
        const std::shared_ptr<const core::RuntimeSnapshot>& argSnapshot, const protocol_native::Identity& argTarget,
        const core::CancellationToken& argOwner, core::RuntimeVariant argVariant);
    [[nodiscard]] bool eligible(const core::RuntimeSnapshot* argLive, core::SnapshotClock::time_point argNow) const;
};

}  // namespace synth::client
