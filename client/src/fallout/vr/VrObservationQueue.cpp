#include "fallout/vr/VrObservationQueue.h"

namespace synth::core {

void VrObservationQueue::enable(bool argReading, bool argRest) {
    std::scoped_lock lock{mutex_};
    if (argReading == reading_ && argRest == rest_) return;
    reading_ = argReading;
    rest_ = argRest;
    head_ = count_ = 0;
    pending_ = 0;
    epoch_ = epoch_ == INT32_MAX ? 1 : epoch_ + 1;
}

int VrObservationQueue::epoch() {
    std::scoped_lock lock{mutex_};
    return reading_ ? epoch_ : (rest_ ? -epoch_ : 0);
}

void VrObservationQueue::observe(int argOwner, int argSignal, std::uint32_t argBook) {
    std::scoped_lock lock{mutex_};
    if (argOwner == 0 || argOwner != epoch_) return;
    if (argSignal == 5) {
        if (!reading_ || !argBook || (argBook >> 24) == 0xff) return;
    } else {
        if (!rest_ || argBook) return;
        if (argSignal == 1 || argSignal == 3) {
            // Overlapping starts have no unambiguous stop.
            pending_ = pending_ ? 0 : argSignal;
            return;
        }
        const int start = std::exchange(pending_, 0);
        if (!start || (argSignal != -start && argSignal != start + 1)) return;
    }
    // Reserve an independent budget for each feed while retaining arrival order.
    std::size_t used = 0;
    for (std::size_t i = 0; i < count_; ++i) {
        const auto book = queue_[(head_ + i) % queue_.size()].book;
        if (argBook && book == argBook) return;
        if ((book != 0) == (argBook != 0)) ++used;
    }
    if (used >= kPerFeed) return;
    queue_[(head_ + count_) % queue_.size()] = {argSignal, argBook, SnapshotClock::now()};
    ++count_;
}

std::optional<VrObservationQueue::Sample> VrObservationQueue::take(bool argReading, bool argRest, SnapshotClock::time_point argNow) {
    std::scoped_lock lock{mutex_};
    // A full destination must not stall the other feed. Preserve FIFO within each.
    for (std::size_t i = 0; i < count_;) {
        const auto sample = queue_[(head_ + i) % queue_.size()];
        if (sample.at > argNow) break;
        const bool fresh = argNow - sample.at <= std::chrono::seconds{30};
        if (fresh && !(sample.book ? argReading : argRest)) {
            ++i;
            continue;
        }
        for (auto j = i; j > 0; --j)
            queue_[(head_ + j) % queue_.size()] = queue_[(head_ + j - 1) % queue_.size()];
        head_ = (head_ + 1) % queue_.size();
        --count_;
        if (fresh) return sample;
    }
    return {};
}

}  // namespace synth::core
