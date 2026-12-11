// Eye-cone math and bounds of an NPC perception scan. See NpcPerception.h.

#include "features/vision/NpcPerception.h"

#include <algorithm>
#include <cmath>
#include <numbers>

namespace synth {

    std::optional<NpcPerception::Placement> NpcPerception::place(const Point& argEye, double argYaw, const Point& argTarget,
                                                                 int argFovDegrees, double argRange) {
        const auto dx = argTarget.x - argEye.x;
        const auto dy = argTarget.y - argEye.y;
        const auto dz = argTarget.z - argEye.z;
        const auto distance = std::sqrt(dx * dx + dy * dy + dz * dz);
        if (!std::isfinite(distance) || !std::isfinite(argYaw) || distance > argRange) return std::nullopt;
        // Signed angle from the heading to the target, positive to the right (game yaw turns clockwise from +y).
        double relative = 0.0;
        if (std::hypot(dx, dy) >= 1.0) {
            relative = std::atan2(dx, dy) - argYaw;
            relative = std::remainder(relative, 2.0 * std::numbers::pi);
        }
        const auto degrees = relative * 180.0 / std::numbers::pi;
        if (std::abs(degrees) > argFovDegrees / 2.0) return std::nullopt;
        Placement placement;
        placement.distance = distance;
        if (std::abs(degrees) <= 15.0) placement.bearing = "ahead";
        else if (std::abs(degrees) <= 35.0) placement.bearing = degrees > 0 ? "ahead_right" : "ahead_left";
        else placement.bearing = degrees > 0 ? "right" : "left";
        placement.height = dz > LEVEL_BAND ? "above" : dz < -LEVEL_BAND ? "below" : "level";
        return placement;
    }

    std::string NpcPerception::cleanName(const std::string& argName) {
        std::string result;
        std::size_t characters = 0;
        for (std::size_t index = 0; index < argName.size();) {
            const auto lead = static_cast<unsigned char>(argName[index]);
            const std::size_t width = lead < 0x80 ? 1 : (lead >> 5) == 0x06 ? 2 : (lead >> 4) == 0x0E ? 3 : (lead >> 3) == 0x1E ? 4 : 0;
            if (width == 0 || index + width > argName.size()) break;
            if (lead >= 0x20 && lead != 0x7F && lead != '<' && lead != '>') {
                if (characters == MAX_NAME) break;
                result.append(argName, index, width);
                ++characters;
            }
            index += width;
        }
        const auto first = result.find_first_not_of(' ');
        if (first == std::string::npos) return {};
        return result.substr(first, result.find_last_not_of(' ') - first + 1);
    }

    void NpcPerception::finish(Scan& argScan) {
        std::ranges::stable_sort(argScan.tags, {}, &Tag::distance);
        if (argScan.tags.size() > MAX_TAGS) {
            argScan.tags.resize(MAX_TAGS);
            argScan.truncated = true;
        }
    }

}
