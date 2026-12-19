// Actors whose mouth another mod is using now, such as an animation framework during a kiss or an eating scene.
// Their SYNTH lines wait (up to [Audio] MouthBusyWaitSeconds) before they play, so the voice and lip sync do not
// play over the animation. Mods mark and clear an actor through SYNTH_GetExternalAPI version 3 or the Papyrus
// SYNTHNative.SetMouthBusy. A mark belongs to the runtime generation it was made in, so a later load starts clean
// and a mark a mod never cleared is dropped.

#pragma once

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <unordered_map>

namespace synth::client {

class MouthBusy final {
public:
    // Results; the values are the SYNTH_EXTERNAL_* status codes of the public header.
    static constexpr std::uint32_t accepted = 0;
    static constexpr std::uint32_t invalid = 1;
    static constexpr std::uint32_t unavailable = 2;
    static constexpr std::uint32_t busy = 4;
    static constexpr std::size_t capacity = 256;

    // Returns the process-wide set.
    [[nodiscard]] static MouthBusy& get() noexcept {
        static MouthBusy instance;
        return instance;
    }

    // Game pump: the runtime generation new marks belong to, or 0 while no session runs.
    void open(std::uint64_t generation) noexcept { generation_.store(generation, std::memory_order_release); }

    // Any thread: marks or clears an actor in the current generation. The player is never marked.
    [[nodiscard]] std::uint32_t set(std::uint32_t form_id, bool is_busy) {
        return set(form_id, is_busy, generation_.load(std::memory_order_acquire));
    }

    [[nodiscard]] std::uint32_t set(std::uint32_t form_id, bool is_busy, std::uint64_t generation) {
        if (form_id == 0 || form_id == 0x14) return invalid;
        if (generation == 0) return unavailable;
        std::scoped_lock lock{mutex_};
        std::erase_if(marks_, [generation](const auto& mark) { return mark.second < generation; });
        if (!is_busy) {
            marks_.erase(form_id);
            return accepted;
        }
        if (!marks_.contains(form_id) && marks_.size() >= capacity) return busy;
        marks_.insert_or_assign(form_id, generation);
        return accepted;
    }

    // Any thread: true while the actor is marked in the current generation.
    [[nodiscard]] bool is_busy(std::uint32_t form_id) {
        return is_busy(form_id, generation_.load(std::memory_order_acquire));
    }

    // True while the actor is marked in this generation; a mark of an older generation is dropped.
    [[nodiscard]] bool is_busy(std::uint32_t form_id, std::uint64_t generation) {
        if (generation == 0) return false;
        std::scoped_lock lock{mutex_};
        const auto found = marks_.find(form_id);
        if (found == marks_.end()) return false;
        if (found->second == generation) return true;
        // Generations only grow, so an older mark is stale; a newer one stays for its own lines.
        if (found->second < generation) marks_.erase(found);
        return false;
    }

private:
    MouthBusy() = default;

    std::atomic_uint64_t generation_{};
    std::mutex mutex_;
    // Actor form ID => runtime generation the mark was made in.
    std::unordered_map<std::uint32_t, std::uint64_t> marks_;
};

}  // namespace synth::client
