// Asks the player Keep or Delete when a loaded save is older than the latest conversation history (session.save_rollback).
// After a load, the first acknowledged context that carries the save's anchor sends one `check`; when the server reports
// history recorded after that save in another generation, the offer waits here. It is shown only once the player has been
// out of combat and out of every menu for SETTLE_TIME, in PrismaUI's shared confirmation dialog (falling back to the
// game's own message box when PrismaUI is unavailable or on VR), and answered once.
// Timeline Warning offers Decide Later, Delete History and Keep History, and Delete History asks again in a second step
// (Delete History?: Cancel / Delete) before anything is deleted. Keep or a confirmed Delete goes back to the server with
// the offer's `through`; Decide Later and Cancel answer nothing. A load, new game or main menu drops it unanswered;
// unanswered history stays hidden from this save and can also be answered in Control Panel > Manage Saves > Other Timelines.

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

        // The free time the player needs before the dialog opens, so it never lands on the first frames after a load screen.
        static constexpr auto SETTLE_TIME = std::chrono::seconds(3);
        // An offer still unshown after this long is dropped; the history stays hidden and is offered again on a later load.
        static constexpr auto GIVE_UP_AFTER = std::chrono::minutes(30);
        // A question interrupted by a game menu is asked again once the world is clear, at most this many times in all.
        static constexpr int MAX_OPENINGS = 3;
        // Message box buttons, with the harmless answer first. The warning: Decide Later, Delete History,
        // Keep History. The second box: Cancel, Delete, Decide Later. Delete sits in the middle of both, so neither the default
        // button nor a cancel that picks the first or last button can delete anything; only the second box's Delete does.
        static constexpr std::uint8_t BUTTON_LATER = 0;
        static constexpr std::uint8_t BUTTON_DELETE = 1;
        static constexpr std::uint8_t BUTTON_KEEP = 2;

        enum class Stage { WAITING, IN_VIEW, IN_BOX };
        enum class Decision { keep, discard };

        // One server offer of the runtime generation it was checked in. confirming: the offer is back for the second
        // (Delete History?) step after Delete History was pressed.
        struct Offer {
            std::uint64_t generation{};
            std::uint64_t events{};
            std::uint64_t through{};
            bool          confirming{};
            double        days{0.0};
            std::uint64_t memories{0};
        };

        struct Answer {
            Offer    offer;
            Decision decision{Decision::keep};
        };

        // Process-wide: the session fills it from a network worker, the game thread shows it, the dialog answers into it.
        static RollbackPrompt& get();

        // Any thread. A newer offer replaces one that was not shown yet.
        void offer(Offer argOffer, Clock::time_point argNow);

        // Current presentation stage and opening count (for callers and tests).
        [[nodiscard]] Stage stage() const;
        [[nodiscard]] int openings_count() const;

        // Game thread, every frame. argClear: no menu/overlay is open and the player is not in combat/dead. Returns the
        // offer to show now, exactly once per opening; drops an offer of another generation or one that waited too long.
        // The second confirmation step waits only for one clear frame so the first dialog has closed.
        [[nodiscard]] std::optional<Offer> poll(std::uint64_t argGeneration, bool argClear, Clock::time_point argNow);

        // Game thread. Records whether the active opening is shown in PrismaUI (IN_VIEW) or vanilla message box (IN_BOX).
        void mark_shown(Stage argStage);

        // Game thread. Clears an active opening when neither PrismaUI nor the vanilla message box could show it.
        void mark_failed();

        // Game thread. Withdraws an active IN_VIEW prompt cleanly on combat/death without spending an opening retry,
        // resetting step-2 (confirming) back to step-1 (rollback). Returns true when an IN_VIEW prompt was withdrawn.
        bool withdraw_busy(std::uint64_t argGeneration);

        // Game thread. Called when PrismaUI's dialog was interrupted (menu opened, focus lost, load failed) before the
        // player answered. Resets step-2 back to step-1 and re-queues while openings < MAX_OPENINGS, else drops.
        void interrupted(const Offer& argOffer);

        // Game thread, from PrismaUI or the message box: the pressed button of the prompt that showed argOffer.
        // Delete History in the warning queues the second step; Keep History, or Delete in the second step, is the answer.
        // Decide Later / Cancel / any other button dismisses without answering.
        void answered(const Offer& argOffer, std::uint8_t argButton);

        // Game thread. The answer to send for argGeneration, once; an answer of another generation is dropped.
        [[nodiscard]] std::optional<Answer> take_answer(std::uint64_t argGeneration);

        // The title, text and fallback message-box buttons for argOffer.
        [[nodiscard]] static std::string title(const Offer& argOffer);
        [[nodiscard]] static std::string message(const Offer& argOffer);
        [[nodiscard]] static std::vector<std::string> buttons(const Offer& argOffer);

    private:
        mutable std::mutex               mutex;
        std::optional<Offer>             pending;
        std::optional<Offer>             active;
        Stage                            stage_{Stage::WAITING};
        int                              openings_{0};
        Clock::time_point                offeredAt{};
        std::optional<Clock::time_point> clearSince;
        std::optional<Answer>            answer;
    };

}
