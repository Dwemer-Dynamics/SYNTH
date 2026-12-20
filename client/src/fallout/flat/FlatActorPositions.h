// Flat Fallout 4 reader for BglPositions: where the Background Life NPCs are. Game thread only. It uses only engine calls
// the flat lane already relies on for the player's own world state (the parent cell and its worldspace, the current
// location, the reference position) and reads no offset of its own. VR does not include this file and never offers the RPC
// method.

#pragma once

#include "features/bgl/BglPositions.h"

#include <optional>
#include <span>

namespace synth {

    class FlatActorPositions {
    public:
        // Game thread only. Zero retires the previous session's observations.
        static void observeBarter(std::uint64_t argGeneration);

        // Game thread. Each target is looked up by its run-time form ID and must be an actor defined by its plugin; one
        // that is not is listed as missing. Nothing when the playthrough identity is not ready.
        [[nodiscard]] static std::optional<BglPositions::Read> read(std::span<const BglPositions::Target> argTargets);

        // Game thread only. Require the placed reference's own file and a stable playthrough.
        [[nodiscard]] static std::optional<BglPositions::Read> snapshot(std::span<const BglPositions::Target> targets);
    };

}
