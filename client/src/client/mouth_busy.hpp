// Actors whose mouth another mod is using now, such as an animation framework during a kiss or an eating scene.
// Their SYNTH lines wait at the head of the playback queue until the mark clears, so the voice and lip sync do not
// play over the animation. Once a mark is [Audio] MouthBusyWaitSeconds old, that actor's lines are skipped at once,
// so one long mark holds the shared playback queue (every speaker) for at most that long. Mods mark and clear an
// actor through SYNTH_GetExternalAPI version 3 or the Papyrus
// SYNTHNative.SetMouthBusy. A mark belongs to the runtime generation it was made in, so a later load starts clean
// and a mark a mod never cleared is dropped.

#pragma once

#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <unordered_map>

namespace synth::client {

class MouthBusy final {
public:
    using Clock = std::chrono::steady_clock;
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
        std::erase_if(marks_, [generation](const auto& mark) { return mark.second.generation < generation; });
        if (!is_busy) {
            marks_.erase(form_id);
            return accepted;
        }
        const auto found = marks_.find(form_id);
        // Marking an actor already marked in this generation keeps the mark's original start.
        if (found != marks_.end() && found->second.generation == generation) return accepted;
        if (found == marks_.end() && marks_.size() >= capacity) return busy;
        marks_.insert_or_assign(form_id, Mark{generation, Clock::now()});
        return accepted;
    }

    // Optional frame effects yield immediately when another thread is updating mouth ownership.
    [[nodiscard]] bool busy_or_contended(std::uint32_t form_id, std::uint64_t generation) {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return true;
        const auto found = marks_.find(form_id);
        return found != marks_.end() && found->second.generation == generation;
    }

    // Any thread: true while the actor is marked in the current generation.
    [[nodiscard]] bool is_busy(std::uint32_t form_id) {
        return is_busy(form_id, generation_.load(std::memory_order_acquire));
    }

    // True while the actor is marked in this generation; a mark of an older generation is dropped.
    [[nodiscard]] bool is_busy(std::uint32_t form_id, std::uint64_t generation) {
        return marked_since(form_id, generation).has_value();
    }

    // When the actor's mark in this generation was made, or nullopt when it is not marked.
    [[nodiscard]] std::optional<Clock::time_point> marked_since(std::uint32_t form_id, std::uint64_t generation) {
        if (generation == 0) return std::nullopt;
        std::scoped_lock lock{mutex_};
        const auto found = marks_.find(form_id);
        if (found == marks_.end()) return std::nullopt;
        if (found->second.generation == generation) return found->second.since;
        // Generations only grow, so an older mark is stale; a newer one stays for its own lines.
        if (found->second.generation < generation) marks_.erase(found);
        return std::nullopt;
    }

private:
    MouthBusy() = default;

    std::atomic_uint64_t generation_{};
    std::mutex mutex_;
    struct Mark {
        std::uint64_t generation{};  // Runtime generation the mark was made in.
        Clock::time_point since;
    };
    std::unordered_map<std::uint32_t, Mark> marks_;
};

}  // namespace synth::client
