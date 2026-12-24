// Where the NPCs of Background Life are (protocol v2 game RPC method actors.positions). Ported from CHIM_4's
// ActorPosition read: the server keeps the roster and asks for up to MAX_ACTORS NPCs at a time; the flat adapter
// (fallout/flat/FlatActorPositions) looks each one up on the game thread and copies where it is. This file owns the plain
// data and the bounds, so it runs in the engine-free tests. A Read holds copied values only, never a game pointer.

#pragma once

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace synth {

    class BglPositions {
    public:
        static constexpr std::size_t MAX_ACTORS = 20;
        // Coordinates outside this range are not a real place in any Fallout 4 worldspace or cell.
        static constexpr double MAX_COORDINATE = 1'000'000.0;

        // One NPC the server asks for: its run-time form ID and the plugin that must define it.
        struct Target {
            std::uint32_t formId = 0;
            std::string   originPlugin;
            std::uint64_t merchantGeneration{};
            bool quantityDialog{};
            bool recentOffer{};
            bool merchantHistory{};
            bool selectedPrice{};
            bool restock{};
        };

        // A sampled stack in the faction chest. Its value is never a barter quote.
        struct Stack {
            std::string name;
            std::uint32_t count{};
            std::int32_t value{};
        };

        // A form the sample names (cell, worldspace or location): zero form ID when there is none. The name is cut like a
        // perception tag's (NpcPerception::cleanName) and may be empty.
        struct Form {
            std::uint32_t formId = 0;
            std::string   plugin;
            std::string   name;
        };

        // Where one asked-for NPC is. `loaded` is true while its 3D is in the world (near the player); an unloaded
        // persistent NPC keeps the cell and position the game last gave it.
        struct Sample {
            std::uint32_t formId = 0;
            std::string   originPlugin;
            bool          loaded = false;
            bool          interior = false;
            bool          dead = false;
            double        x = 0.0;
            double        y = 0.0;
            double        z = 0.0;
            Form          cell;
            Form          worldspace;
            Form          location;
            std::vector<Stack> merchantStacks{};
            std::optional<bool> restock{};
        };

        // One displayed lot, scoped to the sole requested vendor. No transferable inventory identity.
        struct Quote {
            std::string name;
            bool vendorSells{};
            std::uint32_t index{}, count{}, total{};
            std::optional<std::uint32_t> ageMs{};
            bool operator==(const Quote&) const = default;
        };

        struct Read {
            std::string              playthroughId;
            std::vector<Sample>      samples;
            // Indexes into the request of the NPCs this game does not have (gone, another plugin, not an actor).
            std::vector<std::size_t> missing;
            std::optional<Quote> quote{};
            std::vector<Quote> history{};
            std::optional<bool> restock{};
        };

        // Whether a sample's coordinates are finite and inside MAX_COORDINATE; a sample that is not is reported missing.
        [[nodiscard]] static bool validPosition(const Sample& argSample);
    };

}
