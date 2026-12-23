// Game-thread perception for one loaded flat NPC. Actor detection and object sight rays use the NPC as observer.
// VR does not include this file or offer this RPC.

#pragma once

#include "features/vision/NpcPerception.h"

#include <cstdint>
#include <optional>

namespace synth {

    class FlatPerceptionScan {
    public:
        // Game thread. Nothing when the NPC is not a loaded, enabled actor in the player's area, or the playthrough
        // identity is not ready.
        [[nodiscard]] static std::optional<NpcPerception::Scan> scan(std::uint32_t argFormId);

        // Game thread. Whether nothing solid stands between the player's head and this loaded NPC's, one ray.
        [[nodiscard]] static bool playerSees(std::uint32_t argFormId);

        // Game thread. Whether the game camera stands near this loaded NPC's eyes, with nothing solid between the player and
        // the NPC, and looks the same way: a picture of the screen then shows about what the NPC sees.
        [[nodiscard]] static bool sharesView(std::uint32_t argFormId);
    };

}
