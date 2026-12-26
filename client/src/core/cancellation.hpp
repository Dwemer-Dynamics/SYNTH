#pragma once

#include "generation.hpp"

#include <atomic>
#include <cstdint>
#include <functional>
#include <memory>
#include <mutex>
#include <utility>
#include <vector>

namespace synth::core {

namespace detail {
struct CancellationState final {
    explicit CancellationState(RuntimeGeneration generation_value) noexcept
        : generation{generation_value} {}

    RuntimeGeneration generation;
    std::atomic_bool cancelled{false};
    std::shared_ptr<const CancellationState> parent;
    mutable std::mutex callback_mutex;
    mutable std::uint64_t next_callback_id{0};
    mutable std::vector<std::pair<std::uint64_t, std::function<void()>>> callbacks;
};
}  // namespace detail

class CancellationToken;

// RAII unregistration for immediate cancellation wakeup hooks.
class CancellationRegistration final {
public:
    CancellationRegistration() noexcept = default;
    CancellationRegistration(const CancellationRegistration&) = delete;
    CancellationRegistration& operator=(const CancellationRegistration&) = delete;
    CancellationRegistration(CancellationRegistration&& other) noexcept
        : entries_{std::move(other.entries_)} {
        other.entries_.clear();
    }
    CancellationRegistration& operator=(CancellationRegistration&& other) noexcept {
        if (this != &other) {
            reset();
            entries_ = std::move(other.entries_);
            other.entries_.clear();
        }
        return *this;
    }
    ~CancellationRegistration() { reset(); }

    void reset() noexcept {
        for (auto& [weak_state, id] : entries_) {
            if (auto state = weak_state.lock()) {
                std::scoped_lock lock{state->callback_mutex};
                std::erase_if(state->callbacks, [id](const auto& item) { return item.first == id; });
            }
        }
        entries_.clear();
    }

private:
    friend class CancellationToken;
    explicit CancellationRegistration(
        std::vector<std::pair<std::weak_ptr<const detail::CancellationState>, std::uint64_t>> entries) noexcept
        : entries_{std::move(entries)} {}
    std::vector<std::pair<std::weak_ptr<const detail::CancellationState>, std::uint64_t>> entries_;
};

class CancellationToken final {
public:
    CancellationToken() noexcept = default;

    [[nodiscard]] RuntimeGeneration generation() const noexcept {
        return state_ ? state_->generation : RuntimeGeneration{};
    }

    [[nodiscard]] bool is_cancelled() const noexcept {
        if (!state_) return true;
        for (auto state = state_; state; state = state->parent) {
            if (state->cancelled.load(std::memory_order_acquire)) return true;
        }
        return false;
    }

    [[nodiscard]] bool child_of(const CancellationToken& parent) const noexcept {
        return state_ && parent.state_ && state_->parent == parent.state_;
    }

    [[nodiscard]] bool same_owner(const CancellationToken& other) const noexcept {
        return state_ && state_ == other.state_;
    }

    [[nodiscard]] bool is_current(const GenerationClock& clock) const noexcept {
        return !is_cancelled() && clock.is_current(generation());
    }

    // Registers an immediate cancellation callback invoked at most once when this token or any
    // ancestor is cancelled (or synchronously if already cancelled). Callbacks must be thread-safe
    // and never block or depend on stack objects that may outlive the registration.
    [[nodiscard]] CancellationRegistration on_cancel(std::function<void()> callback) const {
        if (!callback) return {};
        if (!state_) {
            try { callback(); } catch (...) {}
            return {};
        }
        auto shared_cb = std::make_shared<std::function<void()>>(std::move(callback));
        auto fired = std::make_shared<std::atomic_bool>(false);
        auto fire_once = [shared_cb = std::move(shared_cb), fired = std::move(fired)]() noexcept {
            if (!fired->exchange(true, std::memory_order_acq_rel)) {
                try { (*shared_cb)(); } catch (...) {}
            }
        };
        std::vector<std::pair<std::weak_ptr<const detail::CancellationState>, std::uint64_t>> entries;
        for (auto state = state_; state; state = state->parent) {
            std::unique_lock lock{state->callback_mutex};
            if (state->cancelled.load(std::memory_order_acquire)) {
                lock.unlock();
                CancellationRegistration cleanup{std::move(entries)};
                cleanup.reset();
                fire_once();
                return {};
            }
            const auto id = ++state->next_callback_id;
            state->callbacks.emplace_back(id, fire_once);
            entries.emplace_back(state, id);
        }
        return CancellationRegistration{std::move(entries)};
    }

private:
    friend class CancellationSource;
    explicit CancellationToken(std::shared_ptr<const detail::CancellationState> state) noexcept
        : state_{std::move(state)} {}

    std::shared_ptr<const detail::CancellationState> state_;
};

class CancellationSource final {
public:
    explicit CancellationSource(RuntimeGeneration generation)
        : state_{std::make_shared<detail::CancellationState>(generation)} {
        if (!generation.valid()) {
            throw std::invalid_argument{"cancellation source requires a valid generation"};
        }
    }

    // A turn can be cancelled independently; session cancellation invalidates all its turns.
    explicit CancellationSource(const CancellationToken& parent)
        : CancellationSource{parent.generation()} {
        state_->parent = parent.state_;
    }

    CancellationSource(const CancellationSource&) = default;
    CancellationSource& operator=(const CancellationSource&) = default;
    CancellationSource(CancellationSource&&) = delete;
    CancellationSource& operator=(CancellationSource&&) = delete;

    [[nodiscard]] CancellationToken token() const noexcept { return CancellationToken{state_}; }

    void cancel() noexcept {
        std::vector<std::pair<std::uint64_t, std::function<void()>>> callbacks;
        {
            std::scoped_lock lock{state_->callback_mutex};
            state_->cancelled.store(true, std::memory_order_release);
            callbacks.swap(state_->callbacks);
        }
        for (auto& [id, cb] : callbacks) {
            try { if (cb) cb(); } catch (...) {}
        }
    }

    // Call only while new token issuance is serialized. Descendants also retain their parent's state.
    [[nodiscard]] bool has_observers() const noexcept { return state_.use_count() > 1; }

    // Recognize speculative descendants without granting ownership to a sibling or the session ancestor.
    [[nodiscard]] bool contains(const CancellationToken& token) const noexcept {
        for (auto state = token.state_; state; state = state->parent) {
            if (state == state_) return true;
        }
        return false;
    }

    // Late worker failures must not cancel a replacement turn in the same runtime generation.
    [[nodiscard]] bool cancel_if_owner(const CancellationToken& owner) noexcept {
        if (state_ != owner.state_) return false;
        cancel();
        return true;
    }

    [[nodiscard]] bool is_cancelled() const noexcept {
        return token().is_cancelled();
    }

private:
    std::shared_ptr<detail::CancellationState> state_;
};

}  // namespace synth::core
