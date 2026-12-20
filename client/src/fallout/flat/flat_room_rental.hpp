#pragma once

#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
#include <map>
#include <mutex>
#include <random>

namespace synth::adapters {

// A short observation window only. The in-game Talk choice owns the grant, charge and timer.
class FlatRoomRental final {
    struct Watch {
        std::string ticket;
        core::CancellationToken token;
        core::SnapshotClock::time_point deadline;
        std::uint32_t host{};
        int fee{};
        bool debit{};
        bool invalid{};
        bool credit{};
    };
    inline static std::mutex mutex_;
    inline static std::optional<Watch> watch_;

    // A competing inquiry cannot replace a live ticket until the VM accepts it.
    inline static std::optional<Watch> dispatching_;

    // Called under mutex_ on dispatch success or an early VM callback.
    static void accept_dispatch(std::string_view ticket) {
        if (!dispatching_ || dispatching_->ticket != ticket) return;
        const auto now = core::SnapshotClock::now();
        if (!dispatching_->token.is_cancelled() && now < dispatching_->deadline &&
            !(watch_ && watch_->fee && !watch_->token.is_cancelled() && now < watch_->deadline))
            watch_ = std::move(*dispatching_);
        dispatching_.reset();
    }

    // One active caps window across all rooms. Independent return watches never receive caps.
    inline static std::map<std::uint32_t, Watch> returns_;

    // Zero polls, a fee arms once during Talk, its negative checks settlement.
    // A separate code resumes passive ownership checks only, never a payment result.
    static bool check(std::monostate, std::string_view ticket, std::int32_t amount) {
        std::scoped_lock lock{mutex_};
        accept_dispatch(ticket);
        if (amount == 0) {
            for (const auto& [host, stay] : returns_) {
                if (stay.ticket == ticket)
                    return !stay.token.is_cancelled() && core::SnapshotClock::now() < stay.deadline;
            }
        }
        if (!watch_ || ticket != watch_->ticket || watch_->token.is_cancelled() ||
            core::SnapshotClock::now() >= watch_->deadline) return false;
        if (amount == 0) return true;
        const bool resume = amount == 100001 && !watch_->fee;
        if (amount > 0 && amount <= 100000 && !watch_->fee) {
            returns_.erase(watch_->host);
            watch_->fee = amount;
            return true;
        }
        // -100001 checks a matching removal and credit only. Their cause is unknown.
        const bool exact = watch_->debit && !watch_->invalid &&
            (watch_->credit ? amount == -100001 : amount == -watch_->fee);
        // Retain ownership polling even when the balance and events disagree.
        const bool closed = watch_->fee && (amount == -watch_->fee || amount == -100001 || amount == 100002);
        if (closed || resume) {
            watch_->deadline = core::SnapshotClock::now() + std::chrono::hours{12};
            returns_.insert_or_assign(watch_->host, *watch_);
        }
        watch_.reset();
        return exact || resume;
    }

public:
    static bool bind(RE::BSScript::IVirtualMachine& vm) {
        return vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "RoomWatch", check, false));
    }

    static void retire() {
        std::scoped_lock lock{mutex_};
        watch_.reset();
        dispatching_.reset();
        returns_.clear();
    }

    // Accept one exact removal followed by at most one matching credit from no container.
    static void caps(std::uint32_t from, std::uint32_t to, std::int32_t count) {
        std::scoped_lock lock{mutex_};
        if (!watch_ || !watch_->fee) return;
        if (count == watch_->fee && !watch_->debit && from == 0x14 && to == 0)
            watch_->debit = true;
        else if (count == watch_->fee && watch_->debit && !watch_->credit && from == 0 && to == 0x14)
            watch_->credit = true;
        else
            watch_->invalid = true;
    }

    static void observe(std::uint32_t host, const core::CancellationToken& token) {
        if ((host != 0x5FD2F && host != 0x226DD && host != 0x2EFF) || token.is_cancelled()) return;
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        if (!vm) return;
        std::random_device entropy;
        std::string ticket;
        for (int i = 0; i < 4; ++i) ticket += std::to_string(entropy()) + "-";
        {
            std::scoped_lock lock{mutex_};
            if (watch_ && !watch_->token.is_cancelled() && core::SnapshotClock::now() < watch_->deadline &&
                watch_->fee) return;
            if (dispatching_) return;
            dispatching_ = Watch{ticket, token, core::SnapshotClock::now() + std::chrono::minutes{2}, host};
        }
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const bool queued = vm->DispatchStaticCall("SYNTHWait", "ObserveRoom", callback, ticket, static_cast<std::int32_t>(host));
        std::scoped_lock lock{mutex_};
        if (queued) accept_dispatch(ticket);
        else if (dispatching_ && dispatching_->ticket == ticket) dispatching_.reset();
    }
};
}  // namespace synth::adapters
