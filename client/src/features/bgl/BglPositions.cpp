// Bounds of a Background Life position read. See BglPositions.h.

#include "features/bgl/BglPositions.h"

#include <cmath>
#include <initializer_list>

namespace synth {

    bool BglPositions::validPosition(const Sample& argSample) {
        // A NaN or an engine sentinel coordinate would put the NPC nowhere on any map.
        for (const auto value : {argSample.x, argSample.y, argSample.z}) {
            if (!std::isfinite(value) || std::abs(value) > MAX_COORDINATE) return false;
        }
        return true;
    }

}
