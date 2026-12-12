// The Background Life courier's letters. See BglLetterInbox.h.

#include "features/bgl/BglLetterInbox.h"

#include <algorithm>
#include <format>

namespace synth {

    namespace {

        // Text for the message box: control characters other than line breaks become spaces.
        std::string shown(std::string_view argText) {
            std::string text{argText};
            for (auto& c : text) {
                if (static_cast<unsigned char>(c) < 0x20 && c != '\n') c = ' ';
            }
            return text;
        }

    }

    BglLetterInbox& BglLetterInbox::get() {
        static BglLetterInbox instance;
        return instance;
    }

    void BglLetterInbox::bind(std::string_view argPlaythrough, std::uint64_t argGeneration) {
        std::scoped_lock lock{mutex};
        if (argGeneration == generation && argPlaythrough == playthrough) {
            return;
        }
        playthrough = argPlaythrough;
        generation = argGeneration;
        letters.clear();
        clearSince.reset();
        showingSince.reset();
        nextPage.reset();
    }

    BglLetterInbox::Answer BglLetterInbox::deliver(std::string_view argPlaythrough, std::uint64_t argId, std::string argFrom,
                                                   std::string argTitle, std::string argBody) {
        std::scoped_lock lock{mutex};
        if (generation == 0 || playthrough.empty() || argPlaythrough != playthrough) {
            return Answer::not_ready;
        }
        if (const auto* letter = find(argId)) {
            return answer(letter->state);
        }
        if (letters.size() >= MAX_LETTERS) {
            const auto read = std::ranges::find(letters, State::read, &Letter::state);
            if (read == letters.end()) {
                return Answer::full;
            }
            letters.erase(read);
        }
        letters.push_back({argId, std::move(argFrom), std::move(argTitle), std::move(argBody)});
        return Answer::queued;
    }

    BglLetterInbox::Answer BglLetterInbox::status(std::string_view argPlaythrough, std::uint64_t argId) {
        std::scoped_lock lock{mutex};
        if (generation == 0 || playthrough.empty() || argPlaythrough != playthrough) {
            return Answer::not_ready;
        }
        const auto* letter = find(argId);
        return letter == nullptr ? Answer::unknown : answer(letter->state);
    }

    std::optional<BglLetterInbox::Box> BglLetterInbox::poll(std::uint64_t argGeneration, bool argClear, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        if (generation == 0 || argGeneration != generation) {
            return std::nullopt;
        }
        if (showingSince) {
            // A box that never answered (closed by a load screen, say) stops holding the others back after a while.
            if (argNow - *showingSince < LATER_DELAY) {
                return std::nullopt;
            }
            showingSince.reset();
        }
        if (!argClear) {
            clearSince.reset();
            return std::nullopt;
        }
        if (nextPage) {
            const auto [id, page] = *nextPage;
            nextPage.reset();
            auto* letter = find(id);
            const auto parts = letter == nullptr ? std::vector<std::string>{} : pages(letter->body);
            if (page >= parts.size()) {
                return std::nullopt;
            }
            letter->state = State::read;
            showingSince = argNow;
            Box box{generation, id, false, page, shown(letter->title), {}, {}};
            if (parts.size() > 1) {
                box.header += std::format(" ({}/{})", page + 1, parts.size());
            }
            box.body = (page == 0 ? "From " + shown(letter->from) + "\n\n" : std::string{}) + shown(parts[page]);
            box.buttons = page + 1 < parts.size() ? std::vector<std::string>{"Next", "Close"} : std::vector<std::string>{"Close"};
            return box;
        }
        if (!clearSince) {
            clearSince = argNow;
            return std::nullopt;
        }
        if (argNow - *clearSince < SETTLE_TIME) {
            return std::nullopt;
        }
        for (auto& letter : letters) {
            if (letter.state == State::read || letter.offers >= MAX_OFFERS || argNow < letter.offerAfter) {
                continue;
            }
            letter.state = State::delivered;
            letter.offers++;
            letter.offerAfter = argNow + LATER_DELAY;
            showingSince = argNow;
            return Box{generation, letter.id, true, 0, "Courier",
                       std::format("A courier hands you a letter from {}.\n\n\"{}\"", shown(letter.from), shown(letter.title)),
                       {"Read", "Later"}};
        }
        return std::nullopt;
    }

    void BglLetterInbox::answered(const Box& argBox, std::uint8_t argButton) {
        std::scoped_lock lock{mutex};
        if (argBox.generation != generation) {
            return;
        }
        showingSince.reset();
        const auto* letter = find(argBox.letterId);
        if (letter == nullptr) {
            return;
        }
        if (argBox.courier) {
            // Later (or any other button) keeps the letter for the next offer.
            if (argButton == BUTTON_READ) nextPage = std::pair{argBox.letterId, std::size_t{0}};
            return;
        }
        if (argButton == BUTTON_NEXT && argBox.page + 1 < pages(letter->body).size()) {
            nextPage = std::pair{argBox.letterId, argBox.page + 1};
        }
    }

    std::vector<std::string> BglLetterInbox::pages(std::string_view argBody) {
        std::vector<std::string> parts;
        while (!argBody.empty()) {
            if (argBody.size() <= PAGE_BYTES) {
                parts.emplace_back(argBody);
                break;
            }
            auto cut = PAGE_BYTES;
            // Never inside a UTF-8 character: back up over continuation bytes.
            while (cut > 0 && (static_cast<unsigned char>(argBody[cut]) & 0xC0) == 0x80) {
                --cut;
            }
            // A line break or space in the last fifth of the page makes a cleaner cut.
            const auto space = argBody.substr(0, cut).find_last_of(" \n");
            if (space != std::string_view::npos && space >= PAGE_BYTES * 4 / 5) {
                cut = space + 1;
            }
            if (cut == 0) {
                cut = PAGE_BYTES;
            }
            parts.emplace_back(argBody.substr(0, cut));
            argBody.remove_prefix(cut);
        }
        return parts;
    }

    BglLetterInbox::Letter* BglLetterInbox::find(std::uint64_t argId) {
        const auto letter = std::ranges::find(letters, argId, &Letter::id);
        return letter == letters.end() ? nullptr : &*letter;
    }

    BglLetterInbox::Answer BglLetterInbox::answer(State argState) {
        switch (argState) {
            case State::queued: return Answer::queued;
            case State::delivered: return Answer::delivered;
            case State::read: return Answer::read;
        }
        return Answer::queued;
    }

}
