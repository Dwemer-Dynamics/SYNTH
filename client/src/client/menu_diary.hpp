#pragma once

#include "client/menu_bridge_codec.hpp"

#include <atomic>
#include <chrono>
#include <memory>

namespace synth::client {

// Owned by one flat wheel. Only the private result slot crosses the network lane.
class MenuDiary final {
    using Clock = std::chrono::steady_clock;
    using Action = MenuBridgeCodec::DiaryAction;
    struct Result {
        std::optional<DiaryPage> page;
        std::atomic_bool done{};
    };
    std::shared_ptr<Result> pending_;
    Clock::time_point deadline_{};
    Action action_;
    std::uint64_t older_{}, newer_{};
public:
    DiaryOpening opening;

    void back() {
        pending_.reset();
        action_ = {};
        older_ = newer_ = 0;
    }

    [[nodiscard]] bool active() const { return action_.request != 0; }

    [[nodiscard]] bool current(const DiaryOpening& now) const {
        return opening.receipt && opening.receipt == now.receipt &&
            (!opening.player || now.player) && (!opening.narrator || now.narrator);
    }

    template<class Owner>
    bool start(Owner& owner, const Action& action, std::uint64_t generation) {
        if (action.role.empty()) {
            back();
            return true;
        }
        if (pending_ || !current(owner.diary_opening()) ||
            !(action.role == "player" ? opening.player : action.role == "narrator" && opening.narrator))
            return false;
        std::uint64_t cursor{};
        if (action.direction != "latest") {
            if (action.role != action_.role) return false;
            cursor = action.direction == "older" ? older_ : action.direction == "newer" ? newer_ : 0;
            if (!cursor) return false;
        }
        action_ = action;
        older_ = newer_ = 0;
        deadline_ = Clock::now() + std::chrono::seconds{18};
        pending_ = std::make_shared<Result>();
        if (!owner.read_diary(DiaryRead{generation, action.request, action.role, cursor}, opening,
                [slot = pending_](std::optional<DiaryPage> page) {
                    slot->page = std::move(page);
                    slot->done.store(true, std::memory_order_release);
                })) pending_->done.store(true, std::memory_order_release);
        return true;
    }

    // Recheck even a displayed page. A lost grant retires the view, including queued interop.
    template<class Owner>
    bool poll(Owner& owner, const MenuBridgeCodec& codec, std::string& reply) {
        if (!active()) return true;
        const auto now = owner.poll_diary();
        if (!now || !current(*now)) return false;
        if (!pending_) return true;
        const bool expired = Clock::now() >= deadline_;
        if (!expired && !pending_->done.load(std::memory_order_acquire)) return true;
        auto result = std::move(pending_);
        const auto* page = !expired && result->page ? &*result->page : nullptr;
        if (page && (page->read.ticket != action_.request || page->read.role != action_.role ||
                     page->read.generation != codec.opening().generation.value())) return false;
        reply = codec.diary_page(action_, page);
        if (reply.empty()) reply = codec.diary_page(action_, nullptr);
        else if (page) {
            older_ = page->older;
            newer_ = page->newer;
        }
        return !reply.empty();
    }
};

}  // namespace synth::client
