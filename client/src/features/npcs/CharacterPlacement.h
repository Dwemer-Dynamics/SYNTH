// Create Character placements (protocol v2 game RPC character.spawn; CHIM_4's CharacterCreator, for Fallout 4), flat only.
// The in-game menu grants a one-use spawn ticket for each spawn request it forwards; the server's character.spawn must
// name it. The game thread checks the request and starts one owned SYNTHWait script call (PlaceAtMe of a SYNTH.esp Create
// Character base); the script answers through finished(), then the game thread names the actor and gives the recipe's items.
// This book keeps the menu's tickets, the one running placement and, per load, which actor each creation key placed, so a
// retry answers the same actor instead of placing another. A load or a new game forgets every placement. Plain data only,
// so it runs in the engine-free tests.

#pragma once

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

namespace synth {

    class CharacterPlacement {
    public:
        using Clock = std::chrono::steady_clock;

        // A placement script that has not answered after this long no longer holds back the next one.
        static constexpr auto STALE_AFTER = std::chrono::seconds(30);
        // How long a menu spawn ticket waits for the server's character.spawn call.
        static constexpr auto TICKET_WAIT = std::chrono::seconds(25);
        // Most placements remembered per load, and most unused tickets kept.
        static constexpr std::size_t MAX_PLACEMENTS = 512;
        static constexpr std::size_t MAX_TICKETS = 16;
        static constexpr std::size_t MAX_ITEMS = 64;

        enum class Protection { NORMAL, PROTECTED, ESSENTIAL };
        enum class Disposition { NEUTRAL, FRIENDLY, HOSTILE };

        struct Item {
            std::uint32_t local = 0;  // Fallout4.esm local form ID
            std::uint32_t count = 0;
            bool          equip = false;
        };

        // Start location or travel destination: an exact plugin-local BGSLocation FormID.
        struct LocationTarget {
            std::string   plugin;
            std::uint32_t localFormId = 0;

            [[nodiscard]] bool isFormRef() const noexcept { return !plugin.empty() && localFormId != 0; }
            [[nodiscard]] bool operator==(const LocationTarget&) const = default;
        };

        // One placement the server asked for.
        struct Request {
            std::string                   playthroughId;
            std::string                   requestId;
            std::string                   creationKey;
            std::string                   name;
            bool                          allowNew = false;
            std::uint32_t                 face = 0;  // Fallout4.esm local form ID of the appearance donor
            bool                          female = false;
            bool                          ghoul = false;
            Protection                    protection = Protection::NORMAL;
            Disposition                   disposition = Disposition::NEUTRAL;
            std::vector<Item>             items;
            std::optional<LocationTarget> location;
            std::optional<LocationTarget> destination;
        };

        // What the game thread answered: an actor this key already placed in this load, the ticket of the running script,
        // or a refusal (`invalid_params` before anything was placed, `busy`, `failed`).
        struct Start {
            std::uint32_t existing = 0;
            std::string   ticket;
            std::string   error;
        };

        // What the second game-thread step reports: the actor, whether synchronous steps were verified, the disposition
        // ticket to await, and whether to request travel afterwards.
        struct Receipt {
            std::uint32_t actor = 0;
            bool          complete = false;
            std::string   dispositionTicket;
            bool          requestTravel = false;
            std::string   runtimeId{};
        };

        static CharacterPlacement& get();

        // The menu forwarded a spawn request with this ticket; it may be used once, for TICKET_WAIT.
        void grant(std::string argTicket, Clock::time_point argNow = Clock::now());
        // Only one RPC owns the script chain. Back and halt invalidate its work without forgetting a placed actor.
        enum class Admission { accepted, invalid, busy };
        [[nodiscard]] Admission acquire(const std::string& ticket, Clock::time_point deadline);
        [[nodiscard]] bool owns(std::string_view ticket) const;
        void revoke(const std::string& ticket);
        void cancelPending();
        [[nodiscard]] bool ownTravel(const std::string& ticket);
        [[nodiscard]] bool claimPlacement(std::string_view ticket);

        // Opens the one running placement for argKey and returns its script ticket; nullopt while another has not answered.
        [[nodiscard]] std::optional<std::string> begin(std::string argKey, Clock::time_point argNow = Clock::now());

        // Script guard: true while argTicket is the running placement.
        [[nodiscard]] bool current(std::string_view argTicket) const;
        [[nodiscard]] bool identify(const std::string& key, const std::string& runtimeId);

        // The script's answer: the placed actor, or 0 when nothing was placed. A placed actor is remembered for its key.
        void finished(std::string_view argTicket, std::uint32_t argActor);

        // The actor a running placement placed once the script answered (0: nothing), or nullopt while it runs.
        [[nodiscard]] std::optional<std::uint32_t> result(std::string_view argTicket) const;

        // Opens the disposition step and returns its ticket.
        [[nodiscard]] std::optional<std::string> beginStep(Clock::time_point argNow = Clock::now());
        [[nodiscard]] bool currentStep(std::string_view argTicket) const;
        void finishStep(std::string_view argTicket, bool argOk);
        [[nodiscard]] std::optional<bool> stepResult(std::string_view argTicket) const;

        // The actor this load placed for argKey, or 0.
        [[nodiscard]] std::uint32_t placed(std::string_view argKey) const;

        // Reserve before giving items. Only the first caller gets nullopt and may apply the recipe.
        [[nodiscard]] std::optional<bool> claimCompletion(std::string_view argKey);
        void recordCompletion(std::string_view argKey, std::uint32_t argActor, bool argComplete);

        // Whether a placement for argKey is still running.
        [[nodiscard]] bool running(std::string_view argKey, Clock::time_point argNow = Clock::now()) const;

        // Forgets every ticket, the running placement and every placement: another game is about to load or start.
        void reset();

    private:
        struct Job {
            std::string       ticket;
            std::string       key;
            Clock::time_point started;
            bool              done = false;
            std::uint32_t     actor = 0;
            bool              issued = false;
        };

        struct StepJob {
            std::string       ticket;
            Clock::time_point started;
            bool              done = false;
            bool              ok = false;
        };

        void retireOwner();
        std::string owner;
        std::string travel;
        Clock::time_point expires{};
        mutable std::mutex                                          mutex;
        std::optional<Job>                                          job;
        std::optional<StepJob>                                      step;
        std::unordered_map<std::string, std::uint32_t>              placements;
        std::unordered_map<std::string, bool>                       completions;
        std::unordered_map<std::string, std::string>                identities;
        std::unordered_map<std::string, Clock::time_point>          tickets;
        std::uint64_t                                               counter = 0;
    };

}
