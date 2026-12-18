// One flat menu opening owns the roster, displayed page and cancellable worker result.
#pragma once

#include "client/menu_bridge_codec.hpp"
#include "features/bgl/BglPage.h"

#include <atomic>
#include <chrono>
#include <memory>
#include <optional>
#include <utility>

namespace synth::client {

class MenuLife final {
    using Clock = std::chrono::steady_clock;
    using Action = MenuBridgeCodec::BglAction;
    struct Result {
        std::optional<BglPage> page;
        std::atomic_bool done{};
    };
    std::shared_ptr<Result> pending;
    std::unique_ptr<core::CancellationSource> child;
    Clock::time_point deadline{};
    Action currentAction;
    BglRead currentRead;
    std::vector<std::string> actors;
    std::string revision;
    bool more{};

    void cancel();
    bool prepare(const Action& argAction, const core::CancellationToken& argSession, std::uint64_t argOpening);

public:
    std::shared_ptr<const void> receipt;
    ~MenuLife();
    void back();

    // A dashboard command must belong to the currently displayed tab, even during a read.
    bool ownsTab(std::uint64_t argOpening, bool argHistory) const {
        return currentAction.request && currentRead.opening == argOpening && (currentAction.slot != 0) == argHistory;
    }

    // A slot selects only a displayed actor. Only the immediately adjacent pages are reachable.
    template<class Owner>
    bool start(Owner& argOwner, const Action& argAction, const core::CancellationToken& argSession, std::uint64_t argOpening) {
        if (argAction.direction == "back") {
            back();
            return true;
        }
        if (!receipt || argSession.is_cancelled() || !argOwner.background_life_allowed() ||
            argOwner.diary_receipt(argSession) != receipt || argAction.slot > actors.size()) return false;
        if (!prepare(argAction, argSession, argOpening)) return false;
        if (!argOwner.read_life(currentRead, receipt, child->token(), [slot = pending](std::optional<BglPage> argPage) {
                slot->page = std::move(argPage);
                slot->done.store(true, std::memory_order_release);
            })) pending->done.store(true, std::memory_order_release);
        return true;
    }

    // A busy receipt lock postpones publication. A revoked grant retires even an idle displayed page.
    template<class Owner, class Codec>
    bool poll(Owner& argOwner, const core::CancellationToken& argSession, const Codec& argCodec, std::string& argReply) {
        if (!currentAction.request) return true;
        if (argSession.is_cancelled() || !argOwner.background_life_allowed() || argCodec.opening().serial != currentRead.opening ||
            argCodec.opening().generation != argSession.generation()) return false;
        const auto current = argOwner.diary_receipt(argSession);
        if (!current) return !pending || Clock::now() < deadline;
        if (*current != receipt) return false;
        if (!pending) return true;
        const bool expired = Clock::now() >= deadline;
        if (!expired && !pending->done.load(std::memory_order_acquire)) return true;
        auto result = pending;
        cancel();
        if (!expired && result->page) {
            auto& page = *result->page;
            // The bridge never reuses a ticket within an opening. History keeps this roster binding.
            if (!currentAction.slot)
                currentAction.roster = std::to_string(currentRead.opening) + "/" + std::to_string(currentAction.request);
            argReply = argCodec.life_page(currentAction, true, std::move(page.rows), currentRead.page, page.more);
            if (!argReply.empty()) {
                if (!currentAction.slot) actors = std::move(page.actors);
                revision = std::move(page.revision);
                more = page.more;
            }
        }
        if (argReply.empty()) argReply = argCodec.life_page(currentAction, false, {}, 0, false);
        return !argReply.empty();
    }
};

}  // namespace synth::client
