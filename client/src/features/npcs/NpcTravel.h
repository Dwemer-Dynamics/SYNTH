// NPC editor moves (protocol v2 game RPC npc.travel; CHIM_4 #567's NpcTravel, for Fallout 4), flat only. Visit moves the
// player to an NPC, Bring here moves the NPC to the player and keeps a marker where it stood, and Send back moves it to that
// marker. The game thread checks the NPC and starts one owned SYNTHWait script call with a ticket; the script answers through
// finished(). This book keeps the one running move and the kept markers (at most MAX_SPOTS NPCs). A load or a new game forgets
// every marker: the marker references stay in the save they were placed in, so Send back of an NPC moved before that load
// answers no_return. Background Life sends an NPC to a discovered place through the same book (bgl.travel, PLACE), which keeps
// no marker. Plain data only, so it runs in the engine-free tests.

#pragma once

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_map>

namespace synth {

    class NpcTravel {
    public:
        using Clock = std::chrono::steady_clock;

        // Most NPCs with a kept marker at a time; Bring here of another NPC beyond this answers FULL.
        static constexpr std::size_t MAX_SPOTS = 16;
        // A script call that has not answered after this long no longer holds back the next move.
        static constexpr auto STALE_AFTER = std::chrono::seconds(30);

        enum class Action { VISIT, TELEPORT, RETURN, PLACE };
        // How a move ended: BLOCKED, the NPC or the player could not be moved now; NO_RETURN, no marker is kept for this NPC
        // (or it is gone); FULL, MAX_SPOTS NPCs already have one.
        enum class Outcome { DONE, BLOCKED, NO_RETURN, FULL };
        // The script's answer codes (SYNTHWait.TravelByFormIds).
        static constexpr std::int32_t SCRIPT_DONE = 0;
        static constexpr std::int32_t SCRIPT_BLOCKED = 1;
        static constexpr std::int32_t SCRIPT_LOST = 2;

        // One move the server asked for: the NPC's run-time form ID, the plugin that must define it and the playthrough.
        struct Request {
            std::uint32_t formId = 0;
            std::string   originPlugin;
            std::string   playthroughId;
            Action        action = Action::VISIT;
            std::uint64_t expectedGeneration = 0;  // Zero only for legacy editor calls.
            std::uint32_t locationForm = 0;        // PLACE only: the Location to move to and the plugin that defines it.
            std::string   locationPlugin;
            bool          dialogueTravel = false;  // True when agreed in dialogue (travel_to): replaces orders & allows teammates.
            bool          anywhere = false;        // True when travel_to starts from indoors/walled settlements.
        };

        // What the game thread answered: a final outcome, or the ticket of the script call that is still running.
        struct Start {
            std::optional<Outcome> outcome;
            std::string            ticket;
        };

        struct Result {
            Outcome outcome = Outcome::BLOCKED;
            bool    canReturn = false;
        };

        static NpcTravel& get();

        // Opens the one running move and returns its ticket; nullopt while another move has not answered.
        [[nodiscard]] std::optional<std::string> begin(std::uint32_t argNpc, Action argAction, Clock::time_point argNow = Clock::now());

        // Script guard: true while argTicket is the running move.
        [[nodiscard]] bool current(std::string_view argTicket) const;

        // The script's answer. A done Bring here keeps argMarker for the NPC, a done Send back forgets it, and a lost marker
        // is forgotten. A late answer of a move the caller stopped waiting for still updates the markers.
        void finished(std::string_view argTicket, std::int32_t argCode, std::uint32_t argMarker);

        // The outcome of a move once its script answered, or nullopt while it runs (or for an unknown ticket).
        [[nodiscard]] std::optional<Result> result(std::string_view argTicket) const;

        // The marker kept for argNpc, or 0.
        [[nodiscard]] std::uint32_t marker(std::uint32_t argNpc) const;
        [[nodiscard]] bool hasReturn(std::uint32_t argNpc) const;
        // Whether Bring here of argNpc would answer FULL.
        [[nodiscard]] bool full(std::uint32_t argNpc) const;

        // Forgets the running move and every kept marker: another game is about to load or start.
        void reset();

    private:
        struct Job {
            std::string       ticket;
            std::uint32_t     npc = 0;
            Action            action = Action::VISIT;
            Clock::time_point started;
            bool              done = false;
            Outcome           outcome = Outcome::BLOCKED;
        };

        mutable std::mutex                               mutex;
        std::optional<Job>                               job;
        std::unordered_map<std::uint32_t, std::uint32_t> spots;
        std::uint64_t                                    counter = 0;
    };

}
