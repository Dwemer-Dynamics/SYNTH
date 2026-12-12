// The Background Life courier (protocol v2 game RPC method bgl.letter.deliver; CHIM_4's BglLetterNotes, for Fallout 4).
// The server hands over a letter an NPC wrote to the player; it waits here until the player has been out of combat and out of
// every menu for SETTLE_TIME, then the game's own message box says a courier brings a letter from that NPC (flat only for
// now). Read opens the letter in pages, Later offers it again after LATER_DELAY, at most MAX_OFFERS times. The server asks the
// state back with the same method (`status`): `queued` until the courier's box was shown, `delivered` after it, `read` once the
// player opened the letter. A load, new game or main menu forgets every letter, so the server delivers again to the loaded
// save what it did not see delivered there. Plain data only: the caller shows the boxes and forwards the pressed buttons.

#pragma once

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth {

    class BglLetterInbox {
    public:
        using Clock = std::chrono::steady_clock;

        // The free time the player needs before the courier comes, so it never lands on the first frames after a load screen.
        static constexpr auto SETTLE_TIME = std::chrono::seconds(5);
        // After Later, or a courier box that never answered, the letter is offered again this much later.
        static constexpr auto LATER_DELAY = std::chrono::minutes(10);
        static constexpr std::size_t MAX_OFFERS = 3;
        // Letters remembered per load; a read letter makes room first.
        static constexpr std::size_t MAX_LETTERS = 16;
        // Bounds of one letter (the protocol's), and of one page of it in the message box.
        static constexpr std::size_t MAX_FROM = 128;
        static constexpr std::size_t MAX_TITLE = 120;
        static constexpr std::size_t MAX_BODY = 4000;
        static constexpr std::size_t MAX_BODY_BYTES = 8000;
        static constexpr std::size_t PAGE_BYTES = 900;
        // Message box buttons, in order: the courier's box, then a page of the letter.
        static constexpr std::uint8_t BUTTON_READ = 0;
        static constexpr std::uint8_t BUTTON_LATER = 1;
        static constexpr std::uint8_t BUTTON_NEXT = 0;

        enum class State { queued, delivered, read };
        // What the method answers: a letter's state, `unknown` (status of a letter this load does not hold), or a refusal:
        // `not_ready` (no save loaded, or another playthrough) and `full` (every remembered letter is unread).
        enum class Answer { queued, delivered, read, unknown, not_ready, full };

        // One message box to show.
        struct Box {
            std::uint64_t            generation{};
            std::uint64_t            letterId{};
            bool                     courier{};  // The courier's box (Read / Later); otherwise page `page` of the letter.
            std::size_t              page{};
            std::string              header;
            std::string              body;
            std::vector<std::string> buttons;
        };

        // Process-wide: the RPC thread fills it, the game thread shows it, the box answers into it.
        static BglLetterInbox& get();

        // Game thread, every frame: the loaded playthrough and runtime generation. Another one forgets every letter.
        void bind(std::string_view argPlaythrough, std::uint64_t argGeneration);

        // Any thread. Keeps a new letter (texts already checked against the bounds) or answers the state of a known one; never
        // shows a letter twice.
        [[nodiscard]] Answer deliver(std::string_view argPlaythrough, std::uint64_t argId, std::string argFrom, std::string argTitle,
                                     std::string argBody);

        // Any thread. The state of a letter, or `unknown`.
        [[nodiscard]] Answer status(std::string_view argPlaythrough, std::uint64_t argId);

        // Game thread, every frame. argClear: no menu is open and the player is not in combat. Returns the box to show now, at
        // most one at a time.
        [[nodiscard]] std::optional<Box> poll(std::uint64_t argGeneration, bool argClear, Clock::time_point argNow);

        // Game thread, from the message box that showed argBox.
        void answered(const Box& argBox, std::uint8_t argButton);

        // The letter cut into pages of at most PAGE_BYTES, at a space or line break where one is near, never inside a UTF-8
        // character.
        [[nodiscard]] static std::vector<std::string> pages(std::string_view argBody);

    private:
        struct Letter {
            std::uint64_t     id{};
            std::string       from;
            std::string       title;
            std::string       body;
            State             state{State::queued};
            std::size_t       offers{};
            Clock::time_point offerAfter{};
        };

        [[nodiscard]] Letter* find(std::uint64_t argId);
        [[nodiscard]] static Answer answer(State argState);

        std::mutex                       mutex;
        std::string                      playthrough;
        std::uint64_t                    generation{};
        std::vector<Letter>              letters;
        std::optional<Clock::time_point> clearSince;
        // A box is open (shown at that time) and not answered yet; nothing else is shown meanwhile.
        std::optional<Clock::time_point> showingSince;
        // The next page to show: letter id and page index.
        std::optional<std::pair<std::uint64_t, std::size_t>> nextPage;
    };

}
