// Asks the player Keep or Delete when a loaded save is older than the latest conversation history (session.save_rollback).
// After a load, the first acknowledged context that carries the save's anchor sends one `check`; when the server reports
// history recorded after that save in another generation, the offer waits here. It is shown only once the player has been
// out of combat and out of every menu for SETTLE_TIME, in the game's own message box (VR: [VRContext] SaveRollback), and answered once.
// As in CHIM 4, Timeline Warning offers Decide Later, Delete History and Keep History, and Delete History asks again in a
// second box (Delete History?: Cancel, Delete or Decide Later) before anything is deleted. Keep or a confirmed Delete goes back to the
// server with the offer's `through`; Decide Later and Cancel answer nothing. A load, new game or main menu drops it
// unanswered; unanswered history stays hidden from this save and is offered again on a later load. Plain data only: this
// keeps the offer, the settle timer and the answer mailbox; the caller shows the box and sends the answer.

#pragma once

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace synth {

    class RollbackPrompt {
    public:
        using Clock = std::chrono::steady_clock;

        // The free time the player needs before the box opens, so it never lands on the first frames after a load screen.
        static constexpr auto SETTLE_TIME = std::chrono::seconds(3);
        // An offer still unshown after this long is dropped; the history stays hidden and is offered again on a later load.
        static constexpr auto GIVE_UP_AFTER = std::chrono::minutes(30);
        // Message box buttons, in CHIM 4's order with the harmless answer first. The warning: Decide Later, Delete History,
        // Keep History. The second box: Cancel, Delete, Decide Later. Delete sits in the middle of both, so neither the default
        // button nor a cancel that picks the first or last button can delete anything; only the second box's Delete does.
        static constexpr std::uint8_t BUTTON_LATER = 0;
        static constexpr std::uint8_t BUTTON_DELETE = 1;
        static constexpr std::uint8_t BUTTON_KEEP = 2;

        enum class Decision { keep, discard };

        // One server offer of the runtime generation it was checked in. confirming: the offer is back for the second
        // (Delete History?) box after Delete History was pressed.
        struct Offer {
            std::uint64_t generation{};
            std::uint64_t events{};
            std::uint64_t through{};
            bool          confirming{};
        };

        struct Answer {
            Offer    offer;
            Decision decision{Decision::keep};
        };

        // Process-wide: the session fills it from a network worker, the game thread shows it, the box answers into it.
        static RollbackPrompt& get();

        // Any thread. A newer offer replaces one that was not shown yet.
        void offer(Offer argOffer, Clock::time_point argNow);

        // Game thread, every frame. argClear: no menu is open and the player is not in combat. Returns the offer to show
        // now, exactly once; drops an offer of another generation or one that waited too long. The second box waits only
        // for one clear frame, so the first box has closed.
        [[nodiscard]] std::optional<Offer> poll(std::uint64_t argGeneration, bool argClear, Clock::time_point argNow);

        // Game thread, from the message box: the pressed button of the box that showed argOffer. Delete History in the warning
        // queues the second box; Keep History, or Delete in the second box, is the answer. Any other button answers nothing.
        void answered(const Offer& argOffer, std::uint8_t argButton);

        // Game thread. The answer to send for argGeneration, once; an answer of another generation is dropped.
        [[nodiscard]] std::optional<Answer> take_answer(std::uint64_t argGeneration);

        // The title, text and buttons of the box that shows argOffer.
        [[nodiscard]] static std::string title(const Offer& argOffer);
        [[nodiscard]] static std::string message(const Offer& argOffer);
        [[nodiscard]] static std::vector<std::string> buttons(const Offer& argOffer);

    private:
        std::mutex                       mutex;
        std::optional<Offer>             pending;
        Clock::time_point                offeredAt{};
        std::optional<Clock::time_point> clearSince;
        std::optional<Answer>            answer;
    };

}
