#pragma once

// Fallout 4 VR game-thread owner of optional standing drunk idles (npc.drunk_stumble.v1 behind
// [VRContext] DrunkStumble). Avoids forward-declared MiddleHighProcessData by using verified VR Address Library
// IDs (CanUseIdle 1223707, SetupSpecialIdle 1446774, GetOccupiedFurniture 1162965, ActorInPowerArmor 1176757)
// plus virtual Actor/ActorState/IMovementState checks.

#include "presentation/dialogue_presentation.hpp"

#include <atomic>
#include <cstdint>

namespace synth::adapters {

class VrDrunkStumble final {
public:
    // Called once at F4SE_PLUGIN_LOAD. Checks every VR Address Library ID used by the idle trigger.
    static void check_mappings();

    [[nodiscard]] static bool mapped() noexcept { return mapped_.load(std::memory_order_acquire); }

    // Poll once a second while tracking speakers, admitting short captions on their first presented frame.
    static void pump(const presentation::DialogueCaptions::Caption& caption, std::uint64_t generation,
                     bool enabled, bool paused, bool playing);

private:
    static inline std::atomic_bool mapped_{};
};

}  // namespace synth::adapters
