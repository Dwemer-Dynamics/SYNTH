// Flat Fallout 4 reader for NpcPerception: what one loaded NPC has in front of its eyes. Game thread only. It uses only
// engine calls the flat lane already relies on (the NPC's own detection for a line of sight to an actor, the cell
// reference walk under its try-lock, lock level and sit/sleep state) and reads no offset of its own. Objects get no sight
// ray: an object inside the cone and range is kept. VR does not include this file and never offers the RPC method.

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
    };

}
