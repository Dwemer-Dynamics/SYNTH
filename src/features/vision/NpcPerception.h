// What one NPC has in front of its eyes, for the server's "in sight" prompt section (protocol v2 game RPC method
// actor.perception). Ported from CHIM_4's PerceptionScan: the flat adapter (fallout/flat/FlatPerceptionScan) walks the
// game on the game thread and fills a Scan; this file owns the plain data, the eye-cone math and the bounds, so it runs
// in the engine-free tests. A Scan holds copied values only, never a game pointer.

#pragma once

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace synth {

    class NpcPerception {
    public:
        static constexpr int FOV_DEGREES = 110;
        static constexpr double INTERIOR_RANGE = 2048.0;
        static constexpr double EXTERIOR_RANGE = 4096.0;
        // Game units from the NPC within which a tag is "in_reach".
        static constexpr double REACH = 150.0;
        // Eye height above an actor's feet; enough to tell "above" from "below" without a skeleton read.
        static constexpr double EYE_HEIGHT = 120.0;
        // A target this many units above or below the eye is "above" or "below".
        static constexpr double LEVEL_BAND = 100.0;
        static constexpr std::size_t MAX_TAGS = 24;
        static constexpr std::size_t MAX_ACTORS = 64;
        static constexpr std::size_t MAX_SIGHT_CHECKS = 48;
        static constexpr std::size_t MAX_REFERENCES = 512;
        static constexpr std::size_t MAX_NAME = 80;

        struct Point {
            double x = 0.0;
            double y = 0.0;
            double z = 0.0;
        };

        // Where a target sits as the NPC sees it.
        struct Placement {
            std::string bearing;
            std::string height;
            double      distance = 0.0;
        };

        struct Tag {
            std::string              kind;
            std::string              displayName;
            std::string              bearing;
            std::string              height;
            double                   distance = 0.0;
            std::vector<std::string> flags;
            // A person or creature only: its run-time form ID and plugin, so the server can use its own name.
            std::uint32_t            formId = 0;
            std::string              originPlugin;
        };

        struct Scan {
            std::uint32_t    formId = 0;
            std::string      originPlugin;
            std::string      playthroughId;
            std::string      displayName;
            std::vector<Tag> tags;
            bool             partial = false;
            bool             truncated = false;
            int              fovDegrees = FOV_DEGREES;
            double           range = INTERIOR_RANGE;
        };

        // Where argTarget is for an NPC whose eyes are at argEye facing argYaw (game radians: 0 is +y, clockwise),
        // or nothing when it is outside the cone, out of range or not a finite point.
        [[nodiscard]] static std::optional<Placement> place(const Point& argEye, double argYaw, const Point& argTarget,
                                                            int argFovDegrees, double argRange);

        // Game text as a tag name: control characters removed, cut to MAX_NAME characters on a UTF-8 boundary.
        [[nodiscard]] static std::string cleanName(const std::string& argName);

        // Orders the tags nearest first and keeps MAX_TAGS; marks the scan truncated when any was dropped.
        static void finish(Scan& argScan);
    };

}
