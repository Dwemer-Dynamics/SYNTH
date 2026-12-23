// The caps side of the Background Life courier's fee (BglCourierFees), flat only. The player's own caps are read and removed on
// the game thread; nothing is given to anyone, and nothing is taken that cannot be read back.

#pragma once

#include "features/bgl/BglCourierFees.h"

#include <cstdint>
#include <optional>
#include <utility>

namespace synth {

    class FlatCourierFee {
    public:
        // The caps the player carries, or nothing when they cannot be read exactly now.
        [[nodiscard]] static std::optional<std::uint32_t> carried();

        // Takes at most argCaps from the player and reads the inventory again: `paid` with the caps gone, `free` when none
        // went, `agreed` when nothing was tried and it may be tried again, `unknown` when the difference cannot be verified,
        // which also stops every later caps deal of this game run (trade::trading_stopped).
        [[nodiscard]] static std::pair<BglCourierFees::State, std::uint32_t> charge(std::uint32_t argCaps);
    };

}
