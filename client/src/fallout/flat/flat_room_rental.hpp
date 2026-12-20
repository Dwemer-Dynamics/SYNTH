#pragma once

#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
#include <mutex>
#include <random>

namespace synth::adapters {

// A short observation window only. The in-game Talk choice owns the grant, charge and timer.
class FlatRoomRental final {
    struct Watch {
        std::string ticket;
        core::CancellationToken token;
        core::SnapshotClock::time_point deadline;
        int fee{};
        bool debit{};
        bool invalid{};
        bool monitoring{};
    };
    inline static std::mutex mutex_;
    inline static std::optional<Watch> watch_;

    // Zero polls, a fee arms once during Talk, its negative checks settlement.
    // A separate code resumes passive ownership checks only, never a payment result.
    static bool check(std::monostate, std::string_view ticket, std::int32_t amount) {
        std::scoped_lock lock{mutex_};
        if (!watch_ || ticket != watch_->ticket || watch_->token.is_cancelled() ||
            core::SnapshotClock::now() >= watch_->deadline) return false;
        if (amount == 0) return true;
        if (watch_->monitoring) return false;
        const bool resume = amount == 100001 && !watch_->fee;
        if (amount > 0 && amount <= 100000 && !watch_->fee) {
            watch_->fee = amount;
            return true;
        }
        const bool match = amount == -watch_->fee && watch_->debit && !watch_->invalid;
        // A new inquiry replaces passive monitoring. No arm or payment result can be reused.
        if (match || resume) {
            watch_->monitoring = true;
            watch_->deadline = core::SnapshotClock::now() + std::chrono::hours{12};
        } else {
            watch_.reset();
        }
        return match || resume;
    }

public:
    static bool bind(RE::BSScript::IVirtualMachine& vm) {
        return vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "RoomWatch", check, false));
    }

    static void retire() {
        std::scoped_lock lock{mutex_};
        watch_.reset();
    }

    // Reject transfers, refunds, split charges and additional caps movement in either direction.
    static void caps(std::uint32_t from, std::uint32_t to, std::int32_t count) {
        std::scoped_lock lock{mutex_};
        if (!watch_ || !watch_->fee || watch_->monitoring) return;
        if (from != 0x14 || to != 0 || count != watch_->fee || watch_->debit) watch_->invalid = true;
        watch_->debit = true;
    }

    static void observe(std::uint32_t host, const core::CancellationToken& token) {
        if ((host != 0x5FD2F && host != 0x226DD) || token.is_cancelled()) return;
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        if (!vm) return;
        std::random_device entropy;
        std::string ticket;
        for (int i = 0; i < 4; ++i) ticket += std::to_string(entropy()) + "-";
        {
            std::scoped_lock lock{mutex_};
            if (watch_ && !watch_->token.is_cancelled() && core::SnapshotClock::now() < watch_->deadline &&
                watch_->fee && !watch_->monitoring) return;
            watch_ = Watch{ticket, token, core::SnapshotClock::now() + std::chrono::minutes{2}};
        }
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        if (!vm->DispatchStaticCall("SYNTHWait", "ObserveRoom", callback, ticket, static_cast<std::int32_t>(host)))
            retire();
    }
};
}  // namespace synth::adapters
