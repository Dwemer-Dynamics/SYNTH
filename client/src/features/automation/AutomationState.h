// What the server's automations ask about the game every second or two (protocol v2 game RPC method automation.state): the
// game clock, the player's fight and place, and up to MAX_ACTORS named NPCs. The flat adapter
// (fallout/flat/FlatAutomationState) fills it on the game thread. A Read holds copied values only, never a game pointer.

#pragma once

#include "features/bgl/BglPositions.h"

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace synth {

    class AutomationState {
    public:
        static constexpr std::size_t MAX_ACTORS = 8;

        // One NPC the server asks about: its run-time form ID and the plugin that must define it.
        struct Target {
            std::uint32_t formId = 0;
            std::string   originPlugin;
        };

        // A named NPC's own state. `distance` (game units from the player) is empty outside the player's area;
        // `seesPlayer` is empty when the game's detection was not asked (unloaded, dead or outside sight range).
        struct Actor {
            std::uint32_t         formId = 0;
            std::string           originPlugin;
            bool                  loaded = false;
            bool                  alive = false;
            bool                  inCombat = false;
            bool                  hostile = false;
            bool                  teammate = false;
            std::optional<double> distance;
            std::optional<bool>   seesPlayer;
            BglPositions::Form    location;
        };

        struct Read {
            std::string        playthroughId;
            std::uint64_t      gameTimeTicks = 0;
            bool               menuOpen = false;
            bool               playerInCombat = false;
            bool               interior = false;
            BglPositions::Form cell;
            BglPositions::Form worldspace;
            BglPositions::Form location;
            std::vector<Actor> actors;
            // Indexes into the request of the NPCs this game does not have (gone, another plugin, not an actor).
            std::vector<std::size_t> missing;
        };
    };

}
