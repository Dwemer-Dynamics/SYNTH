#pragma once

#include "core/snapshot.hpp"
#include "core/world_event.hpp"

#include <algorithm>
#include <array>
#include <atomic>
#include <memory>
#include <mutex>
#include <vector>

namespace synth::client {

// One generation's bounded world events, each batch with the immutable scene it was captured in. The game pump only
// attempts admission; the worker prepares, publishes and finishes. Overflow drops, never waits.
class WorldEventDelivery final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    static constexpr std::size_t capacity = 4;
    struct Capture final {
        Snapshot scene;
        std::vector<core::WorldEvent> events;
    };
    using Prepared = std::shared_ptr<const Capture>;

    explicit WorldEventDelivery(core::RuntimeGeneration generation, core::RuntimeVariant variant = core::RuntimeVariant::flat)
        : generation_{generation}, variant_{variant} {}
    void stop() noexcept { stopped_.store(true, std::memory_order_release); }
    [[nodiscard]] bool pending() const noexcept { return pending_.load(std::memory_order_acquire) != 0; }
    [[nodiscard]] bool full() const noexcept { return pending_.load(std::memory_order_acquire) >= capacity; }
    [[nodiscard]] std::uint64_t dropped() const noexcept { return dropped_.load(std::memory_order_relaxed); }

    [[nodiscard]] bool enqueue(Snapshot scene, std::vector<core::WorldEvent> events) {
        if (!scene || scene->variant() != variant_ || scene->generation() != generation_ ||
            events.empty() || events.size() > core::world_event_capacity || stopped_.load(std::memory_order_acquire)) return false;
        for (const auto& event : events) {
            if (!event.valid()) return false;
            if (variant_ == core::RuntimeVariant::vr && events.size() == 1 && core::vr_rest_event(event)) continue;
            if (variant_ == core::RuntimeVariant::vr && (!core::vr_world_event(event) ||
                std::ranges::count_if(events, [&](const auto& other) {
                    return other.object && other.object->form_id == event.object->form_id;
                }) != 1)) return false;
        }
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock() || pending_.load(std::memory_order_relaxed) == capacity) {
            dropped_.fetch_add(events.size(), std::memory_order_relaxed);
            return false;
        }
        if (stopped_.load(std::memory_order_acquire)) return false;
        auto capture = std::make_shared<Capture>();
        capture->scene = std::move(scene);
        capture->events = std::move(events);
        slots_[(head_ + pending_.load(std::memory_order_relaxed)) % capacity] = std::move(capture);
        pending_.fetch_add(1, std::memory_order_release);
        return true;
    }

    // Repeated calls return the same capture until finish(); a retry carries the original ids and scene.
    [[nodiscard]] Prepared prepare() {
        std::scoped_lock lock{mutex_};
        if (stopped_.load(std::memory_order_acquire) || pending_.load(std::memory_order_relaxed) == 0) return {};
        return slots_[head_];
    }

    [[nodiscard]] bool finish(const Prepared& capture, bool acknowledged) {
        std::scoped_lock lock{mutex_};
        if (stopped_.load(std::memory_order_acquire) || !capture || pending_.load(std::memory_order_relaxed) == 0 ||
            capture != slots_[head_]) return false;
        if (!acknowledged) dropped_.fetch_add(capture->events.size(), std::memory_order_relaxed);
        slots_[head_].reset();
        head_ = (head_ + 1) % capacity;
        pending_.fetch_sub(1, std::memory_order_release);
        return true;
    }

private:
    const core::RuntimeGeneration generation_;
    const core::RuntimeVariant variant_;
    std::atomic_bool stopped_{};
    std::atomic_size_t pending_{};
    std::atomic_uint64_t dropped_{};
    std::mutex mutex_;
    std::array<Prepared, capacity> slots_{};
    std::size_t head_{};
};

} // namespace synth::client
