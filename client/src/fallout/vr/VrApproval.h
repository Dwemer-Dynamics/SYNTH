#pragma once

// The one VR approval flow. A VR inventory exchange, a player-confirmed action (action.player_confirm) and a confirmed
// sale (action.barter) all ask here: the HUD shows the question and the dashboard input answers it (hold to review,
// hold again to approve, tap to decline). The boxes themselves stay the engine-free mailboxes the flat confirmation
// windows draw (actions/player_confirm.hpp, trade/confirmed_trade.hpp); this file is only their VR view.
//
// Other VR input and feedback hook only `question()` and `answer()`: a semantic Confirm/Decline binding calls
// answer(), and a cue fires when question() changes to a new nonzero value. Game thread only.

#include "actions/player_confirm.hpp"
#include "fallout/vr/VrInventory.h"
#include "trade/confirmed_trade.hpp"

#include <cstdint>
#include <optional>
#include <string>
#include <utility>

namespace synth::adapters::commonlib {

class VrApproval final {
    enum class Kind : unsigned char { inventory, confirm, trade };
    struct Open {
        Kind kind{};
        std::uint64_t token{};
        std::string body, actionId;
        [[nodiscard]] bool same(const Open& other) const noexcept { return kind == other.kind && token == other.token; }
    };
    inline static std::optional<Open> last;  // the question question() last counted
    inline static bool shown{}, reviewed{};
    inline static std::uint64_t asked{};

    // The question on screen now. An exchange owns the controller first, then a confirm box, then a sale.
    static std::optional<Open> current() {
        if (VrInventory::prompting()) return Open{Kind::inventory, 0, {}, {}};
        if (auto box = actions::confirm::prompt().view()) return Open{Kind::confirm, box->token, std::move(box->body), {}};
        if (auto box = trade::prompt().view())
            return Open{Kind::trade, box->token, box->title + " " + box->body, std::move(box->actionId)};
        return std::nullopt;
    }

    static void answerOpen(const Open& open, bool yes) {
        if (open.kind == Kind::inventory) VrInventory::answer(yes);
        else if (open.kind == Kind::confirm) (void)actions::confirm::prompt().answer(open.token, yes);
        else {
            // The sale's paired exchange steps reuse this one approval; the sale still re-checks every stack and price.
            if (yes) VrInventory::preapprove(open.actionId);
            (void)trade::prompt().answer(open.token, yes ? trade::Answer::yes : trade::Answer::cancel);
        }
        shown = reviewed = false;
    }

public:
    [[nodiscard]] static bool pending() { return current().has_value(); }

    // Nonzero while a question is open; a new question gets a new value.
    [[nodiscard]] static std::uint64_t question() {
        const auto open = current();
        if (!open) {
            last.reset();
            return 0;
        }
        if (!last || !last->same(*open)) {
            last = *open;
            shown = reviewed = false;
            ++asked;
        }
        return asked;
    }

    // One deliberate answer to the open question. False when nothing is open.
    static bool answer(bool yes) {
        const auto open = current();
        if (!open) return false;
        answerOpen(*open, yes);
        return true;
    }

    // Show the question again from the start (the dashboard left gameplay focus).
    static void restartReview() {
        VrInventory::restartReview();
        shown = reviewed = false;
    }

    // Consume two separate dashboard holds, each starting after a neutral sample. The HUD line to show, or empty.
    static std::string prompt(bool hold, bool decline, bool& reset) {
        if (VrInventory::prompting()) return VrInventory::prompt(hold, decline, reset);
        const auto open = current();
        if (!open) return {};
        auto body = open->body;
        for (auto& c : body)
            if (c == '\r' || c == '\n' || c == '<' || c == '>') c = ' ';
        (void)question();
        if (!std::exchange(shown, true)) {
            reset = true;
            return "SYNTH | Hold dashboard to review, tap to decline | " + body;
        }
        if (decline) {
            reset = true;
            answerOpen(*open, false);
            return "SYNTH | Declined";
        }
        if (!hold) return {};
        reset = true;
        if (!std::exchange(reviewed, true)) return "Hold again to approve | " + body;
        answerOpen(*open, true);
        return "SYNTH | Approved";
    }
};

}  // namespace synth::adapters::commonlib
