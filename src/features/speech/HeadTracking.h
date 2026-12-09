// Keeps an NPC's head on the person it talks to for a whole exchange, not just the first frame of a line.
// When a SYNTH line starts, the speaker looks at its listener, and an NPC listener looks back; the look
// is only renewed when the target changes, so sentences of one reply leave the head still. Each actor is
// released [Audio] HeadTrackingReleaseSeconds after its last line unless a new line names it first. The
// player is never turned. Ported from CHIM_4's HeadTracking.
//
// Plain data only: update() returns commands and the runtime adapter performs them on the game thread.
// Each command carries a token so a late look-at cannot turn a head that was released meanwhile.

#pragma once

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace synth {

    class HeadTracking {
    public:
        using Clock = std::chrono::steady_clock;

        // Most actors tracked at once; a new one past it is not turned, so the state stays bounded.
        static constexpr std::size_t MAX_TRACKED = 16;
        static constexpr std::uint32_t PLAYER_FORM_ID = 0x14;

        // An actor as SYNTH copied it from the game: run-time form ID plus the identity checks the adapter
        // repeats before touching it.
        struct Actor {
            std::uint32_t formId = 0;
            std::string   originPlugin;
            std::string   playthroughId;
            bool operator==(const Actor&) const = default;
        };

        // The pair speaking now: the NPC with the current SYNTH line and the actor it addresses.
        struct Exchange {
            Actor speaker;
            Actor listener;
        };

        struct Command {
            enum class Kind { LOOK_AT, RELEASE };
            Kind          kind = Kind::LOOK_AT;
            Actor         actor;
            Actor         target;
            std::int32_t  token = 0;
        };

        // The one tracker shared by the game-thread pump and the Papyrus guard.
        static HeadTracking& get();

        // argRelease: how long an actor keeps looking after its last line; zero releases at once.
        void configure(bool argEnabled, std::chrono::seconds argRelease) noexcept;

        // Game thread, once per frame. argExchange is the pair of the line playing now, if any.
        [[nodiscard]] std::vector<Command> update(Clock::time_point argNow, const std::optional<Exchange>& argExchange);

        // Releases every tracked actor at once (Halt, disabling the setting).
        [[nodiscard]] std::vector<Command> releaseAll();

        // Forgets every tracked actor without touching it: before a load or new game, when form IDs may
        // already name other actors.
        void forgetAll() noexcept;

        // Any thread. True while argToken is the latest command for argFormId; the Papyrus side asks before
        // it acts, so a late call never undoes a newer one.
        [[nodiscard]] bool isCurrent(std::uint32_t argFormId, std::int32_t argToken) const;

        // Number of actors currently held, for tests and the log.
        [[nodiscard]] std::size_t trackedCount() const noexcept { return tracked.size(); }

    private:
        struct Tracked {
            Actor                            actor;
            Actor                            target;
            std::int32_t                     token = 0;
            std::optional<Clock::time_point> releaseAt;
        };

        // Turns argActor toward argTarget unless it already looks there, and calls off a pending release.
        void lookAt(const Actor& argActor, const Actor& argTarget, std::vector<Command>& argOut);

        bool                  enabled = false;
        std::chrono::seconds  release{10};
        std::vector<Tracked>  tracked;
        std::int32_t          nextToken = 0;
        // Tokens of the latest command per actor, read by isCurrent from the Papyrus thread.
        mutable std::mutex    latestMutex;
        std::vector<std::pair<std::uint32_t, std::int32_t>> latest;

        // Records argToken as the latest command for argFormId.
        void setLatest(std::uint32_t argFormId, std::int32_t argToken);
    };

}
