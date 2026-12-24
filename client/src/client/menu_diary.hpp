#pragma once

#include "client/menu_bridge_codec.hpp"

#include <atomic>
#include <chrono>
#include <memory>
#include <vector>

namespace synth::client {

// Owned by one flat wheel. Only the private result slots cross the network lane.
class MenuDiary final {
    using Clock = std::chrono::steady_clock;
    using Action = MenuBridgeCodec::DiaryAction;
    using Kind = DiaryBookRead::Kind;
    struct Result {
        std::optional<DiaryBook> book;
        std::atomic_bool done{};
    };
    struct Slot {
        std::shared_ptr<Result> result;
        Clock::time_point deadline{};
    };
    Slot pending_, portrait_;
    Action action_;
    core::MenuBridge::Opening wheel_{};
    // The rows of the last displayed diarist list and the list read that numbered them.
    std::vector<Diarist> diarists_;
    std::uint64_t list_{};
    std::size_t next_portrait_{};
    // The NPC whose book was read last, so a new list can say which row it moved to.
    std::uint64_t read_actor_{};
public:
    DiaryOpening opening;

    void back() {
        pending_ = portrait_ = {};
        action_ = {};
        wheel_ = {};
        diarists_.clear();
        list_ = 0;
        next_portrait_ = 0;
        read_actor_ = 0;
    }

    [[nodiscard]] bool active() const { return action_.request != 0; }
    [[nodiscard]] const std::string& current_role() const noexcept { return action_.role; }
    [[nodiscard]] std::uint64_t current_actor() const noexcept { return read_actor_; }

    [[nodiscard]] bool current(const DiaryOpening& now) const {
        return opening.receipt && opening.receipt == now.receipt && (!opening.player || now.player) &&
            (!opening.narrator || now.narrator) && (!opening.npc || now.npc);
    }

    template<class Owner>
    bool start(Owner& owner, const Action& action, core::MenuBridge::Opening argWheel) {
        if (action.role.empty()) {
            back();
            return true;
        }
        const bool list = action.role == "diarists", npc = action.role == "npc";
        if (pending_.result || !argWheel.serial || (active() && argWheel != wheel_) || !current(owner.diary_opening()) ||
            !(action.role == "player" ? opening.player : action.role == "narrator" ? opening.narrator : (list || npc) && opening.npc) ||
            (npc && action.diarist > diarists_.size()))
            return false;
        // The shown rows stay valid until a new list succeeds; only its pending portrait stops.
        if (list) portrait_ = {};
        if (npc) read_actor_ = diarists_[action.diarist - 1].actor;
        action_ = action;
        wheel_ = argWheel;
        auto slot = std::make_shared<Result>();
        pending_ = {slot, Clock::now() + std::chrono::seconds{18}};
        const DiaryBookRead read{list ? Kind::diarists : Kind::book, argWheel.generation.value(), action.request,
            list ? std::string{} : action.role, npc ? diarists_[action.diarist - 1].actor : 0, action.offset};
        if (!owner.read_diary_book(read, opening, [slot](std::optional<DiaryBook> argBook) {
                slot->book = std::move(argBook);
                slot->done.store(true, std::memory_order_release);
            }))
            slot->done.store(true, std::memory_order_release);
        return true;
    }

    // Recheck even a displayed page. A lost grant retires the view, including queued interop.
    template<class Owner>
    bool poll(Owner& owner, const MenuBridgeCodec& codec, std::string& reply) {
        if (!active()) return true;
        const auto now = owner.poll_diary();
        if (!now || !current(*now) || wheel_ != codec.opening()) {
            back();
            return false;
        }
        if (pending_.result) {
            const bool expired = Clock::now() >= pending_.deadline;
            if (!expired && !pending_.result->done.load(std::memory_order_acquire)) return true;
            auto result = std::exchange(pending_, {}).result;
            const auto* book = !expired && result->book ? &*result->book : nullptr;
            if (book && (book->read.ticket != action_.request || book->read.generation != wheel_.generation.value())) return false;
            std::uint64_t keep{};
            if (book && action_.role == "diarists")
                for (std::size_t i = 0; i < book->diarists.size(); ++i)
                    if (book->diarists[i].actor == read_actor_) keep = i + 1;
            reply = codec.diary_page(action_, book, keep);
            if (reply.empty()) reply = codec.diary_page(action_, nullptr);
            else if (book && action_.role == "diarists") {
                diarists_ = book->diarists;
                list_ = action_.request;
                next_portrait_ = 0;
            }
            return !reply.empty();
        }
        return portrait(owner, codec, reply);
    }

private:
    // One portrait at a time after the list is shown; each row is read at most once per list.
    template<class Owner>
    bool portrait(Owner& owner, const MenuBridgeCodec& codec, std::string& reply) {
        if (portrait_.result) {
            // A portrait finished while a book read was pending still counts; only an unfinished one expires.
            const bool done = portrait_.result->done.load(std::memory_order_acquire);
            if (!done && Clock::now() < portrait_.deadline) return true;
            auto result = std::exchange(portrait_, {}).result;
            const auto* book = done && result->book ? &*result->book : nullptr;
            if (!book || book->jpeg_base64.empty() || book->read.ticket != list_ || !list_ ||
                next_portrait_ > diarists_.size() || book->read.actor != diarists_[next_portrait_ - 1].actor) return true;
            reply = codec.diary_portrait(list_, next_portrait_, book->jpeg_base64);
            return true;
        }
        if (!list_ || next_portrait_ >= diarists_.size()) return true;
        const auto row = ++next_portrait_;
        auto slot = std::make_shared<Result>();
        portrait_ = {slot, Clock::now() + std::chrono::seconds{10}};
        // A new list replaces this slot, so a late portrait of older rows is never shown.
        const DiaryBookRead read{Kind::portrait, wheel_.generation.value(), list_, "npc", diarists_[row - 1].actor, 0};
        if (!owner.read_diary_book(read, opening, [slot](std::optional<DiaryBook> argBook) {
                slot->book = std::move(argBook);
                slot->done.store(true, std::memory_order_release);
            }))
            slot->done.store(true, std::memory_order_release);
        return true;
    }
};

}  // namespace synth::client
