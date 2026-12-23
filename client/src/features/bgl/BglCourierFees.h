// The Background Life courier's fee (protocol v2 game RPC method bgl.letter.collect; CHIM_4's courier takes gold, for Fallout 4).
// The server asks for the caps of a letter the player wrote; the question waits here until the player has been out of combat
// and out of every menu for SETTLE_TIME, then the game's own message box asks for them (flat only). Pay marks the fee agreed,
// and the next clear frame takes the caps. The server asks the state back with the same method, and `release` ends a question
// that is still open. A letter is charged at most once per load; a load, new game or main menu forgets every fee together with
// the caps it took. Plain data only: the caller shows the box, takes the caps and reports what happened.

#pragma once

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth {

    class BglCourierFees {
    public:
        using Clock = std::chrono::steady_clock;

        // The free time the player needs before the courier asks, as for a letter the courier brings.
        static constexpr auto SETTLE_TIME = std::chrono::seconds(5);
        // A question that was not shown is tried again this much later; one that never answered stops holding the others back.
        static constexpr auto RETRY_DELAY = std::chrono::seconds(30);
        static constexpr auto ANSWER_TIMEOUT = std::chrono::minutes(10);
        // Fees remembered per load; the oldest settled one makes room first.
        static constexpr std::size_t MAX_FEES = 64;
        // Bounds of one request (the protocol's).
        static constexpr std::size_t MAX_TO = 128;
        static constexpr std::uint32_t MAX_FEE = 10000;
        // Message box buttons, in order.
        static constexpr std::uint8_t BUTTON_PAY = 0;
        static constexpr std::uint8_t BUTTON_DECLINE = 1;
        static constexpr std::uint8_t NOT_SHOWN = 0xFF;

        // `waiting` for the player, `agreed` until the caps are taken, `charging` while they are; the others are final.
        enum class State { waiting, agreed, charging, paid, free, declined, unknown };

        struct Fee {
            std::uint64_t     letterId{};
            std::string       to;
            std::uint32_t     fee{};      // What the server asked for.
            std::uint32_t     agreed{};   // What the box named: the fee, or less when the player carried less.
            std::uint32_t     charged{};  // Caps taken; zero unless paid.
            State             state{State::waiting};
            Clock::time_point askAfter{};
        };

        // The answer to the server: the fee as it stands, or why there is none.
        enum class Refusal { none, not_ready, full };
        struct Answer {
            Refusal       refusal{};
            State         state{};
            std::uint32_t charged{};
        };

        // The message box to show.
        struct Box {
            std::uint64_t            generation{};
            std::uint64_t            letterId{};
            std::string              header;
            std::string              body;
            std::vector<std::string> buttons;
        };

        // Caps to take now, at most `caps`.
        struct Charge {
            std::uint64_t generation{};
            std::uint64_t letterId{};
            std::uint32_t caps{};
        };

        // Process-wide: the RPC thread fills it, the game thread shows it, the box answers into it.
        static BglCourierFees& get();

        // Game thread, every frame: the loaded playthrough and runtime generation. Another one forgets every fee.
        void bind(std::string_view argPlaythrough, std::uint64_t argGeneration);

        // Any thread. Keeps a new fee, or answers a known one; argRelease ends one the player has not paid yet as free, and
        // keeps an unknown letter as free so that a late question cannot charge it.
        [[nodiscard]] Answer collect(std::string_view argPlaythrough, std::uint64_t argGeneration, std::uint64_t argId,
                                     bool argRelease, std::string argTo, std::uint32_t argFee);

        // Game thread, every frame. argClear: no menu is open and the player is not in combat. argCarried reads the player's
        // caps (nothing when they cannot be read now). Returns the box to show now, at most one at a time.
        [[nodiscard]] std::optional<Box> poll(std::uint64_t argGeneration, bool argClear, Clock::time_point argNow,
                                              const std::function<std::optional<std::uint32_t>()>& argCarried);

        // Game thread, from the message box that showed argBox, or NOT_SHOWN.
        void answered(const Box& argBox, std::uint8_t argButton);

        // Game thread, every clear frame: the agreed fee to take now, marked `charging`. Every one is followed by finish().
        [[nodiscard]] std::optional<Charge> beginCharge(std::uint64_t argGeneration, bool argClear);

        // Game thread: how the charge ended. `agreed` when nothing was touched and it may be tried again.
        void finish(const Charge& argCharge, State argState, std::uint32_t argCharged);

    private:
        [[nodiscard]] Fee* find(std::uint64_t argId);
        [[nodiscard]] static bool settled(State argState);

        std::mutex                       mutex;
        std::string                      playthrough;
        std::uint64_t                    generation{};
        std::vector<Fee>                 fees;
        std::optional<Clock::time_point> clearSince;
        std::optional<Clock::time_point> showingSince;
    };

}
