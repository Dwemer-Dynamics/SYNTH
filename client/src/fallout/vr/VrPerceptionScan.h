#pragma once

// Game-thread NPC eye-cone perception scan for Fallout 4 VR (actor.perception RPC behind [VRContext] PerceptionScan).
// Every VR Address Library v1.14.0 ID is verified via REL::Offset2ID at F4SE_PLUGIN_LOAD before any scan runs.

#include "features/vision/NpcPerception.h"

#include <atomic>
#include <cstdint>
#include <optional>

namespace synth::adapters {

class VrPerceptionScan final {
public:
    // Called once at F4SE_PLUGIN_LOAD. Confirms every direct and transitive VR Address Library ID is non-zero.
    static void check_mappings();

    [[nodiscard]] static bool mapped() noexcept { return mapped_.load(std::memory_order_acquire); }

    // Game thread. Returns nullopt when unmapped, or when the NPC is not a loaded, enabled actor in the player's area.
    [[nodiscard]] static std::optional<NpcPerception::Scan> scan(std::uint32_t argFormId);

private:
    static inline std::atomic_bool mapped_{};
};

}  // namespace synth::adapters
