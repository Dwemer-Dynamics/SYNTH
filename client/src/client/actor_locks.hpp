// Scene locks another mod holds on an NPC while its own scene runs: animation-busy stops SYNTH from
// playing talking gestures, action idles or drunk stumbles on the actor; speech-locked stops the actor
// from starting new AI lines (a line already playing finishes). Mods set and clear locks through
// SYNTH_GetExternalAPI version 4 or Papyrus SYNTHNative.SetAnimationBusy / SYNTHNative.SetLocked.
// Locks belong to the runtime generation they were made in, reject the player (0x14), hold at most
// 256 actors per lock kind, and clear automatically on load or generation change.

#pragma once

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <unordered_map>
#include <vector>

namespace synth::client {

class ActorLocks final {
public:
    enum class Kind { animation, speech };

    // Status values match SYNTH_EXTERNAL_* in synth_external_api.h.
    static constexpr std::uint32_t accepted = 0;
    static constexpr std::uint32_t invalid = 1;
    static constexpr std::uint32_t unavailable = 2;
    static constexpr std::uint32_t busy = 4;
    static constexpr std::size_t capacity = 256;

    [[nodiscard]] static ActorLocks& get() noexcept {
        static ActorLocks instance;
        return instance;
    }

    // Game pump: the runtime generation new locks belong to, or 0 while no session runs.
    // Clears stale/teardown entries whenever the generation changes or closes to 0.
    void open(std::uint64_t generation) noexcept {
        if (generation_.exchange(generation, std::memory_order_acq_rel) != generation) {
            try { clear(); } catch (...) {}
        }
    }

    // Clears all lock entries (e.g. on save load / revert or in tests).
    void clear() {
        std::scoped_lock lock{mutex_};
        animation_.clear();
        speech_.clear();
    }

    [[nodiscard]] std::uint32_t set(Kind kind, std::uint32_t form_id, bool locked) {
        return set(kind, form_id, locked, generation_.load(std::memory_order_acquire));
    }

    [[nodiscard]] std::uint32_t set(Kind kind, std::uint32_t form_id, bool locked, std::uint64_t generation) {
        if (form_id == 0 || form_id == 0x14) return invalid;
        if (generation == 0) return unavailable;
        std::scoped_lock lock{mutex_};
        auto& marks = marks_of(kind);
        std::erase_if(marks, [generation](const auto& entry) { return entry.second < generation; });
        if (!locked) {
            marks.erase(form_id);
            return accepted;
        }
        const auto found = marks.find(form_id);
        if (found != marks.end() && found->second == generation) return accepted;
        if (found == marks.end() && marks.size() >= capacity) return busy;
        marks.insert_or_assign(form_id, generation);
        return accepted;
    }

    [[nodiscard]] bool is_locked(Kind kind, std::uint32_t form_id) {
        return is_locked(kind, form_id, generation_.load(std::memory_order_acquire));
    }

    [[nodiscard]] bool is_locked(Kind kind, std::uint32_t form_id, std::uint64_t generation) {
        if (form_id == 0 || generation == 0) return false;
        std::scoped_lock lock{mutex_};
        auto& marks = marks_of(kind);
        const auto found = marks.find(form_id);
        if (found == marks.end()) return false;
        if (found->second == generation) return true;
        if (found->second < generation) marks.erase(found);
        return false;
    }

    // Optional frame effects yield immediately if another thread is updating lock ownership.
    [[nodiscard]] bool locked_or_contended(Kind kind, std::uint32_t form_id, std::uint64_t generation) {
        if (form_id == 0 || generation == 0) return false;
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return true;
        const auto& marks = marks_of(kind);
        const auto found = marks.find(form_id);
        return found != marks.end() && found->second == generation;
    }

    [[nodiscard]] std::uint32_t set_animation_busy(std::uint32_t form_id, bool is_busy) {
        return set(Kind::animation, form_id, is_busy);
    }
    [[nodiscard]] bool is_animation_busy(std::uint32_t form_id) {
        return is_locked(Kind::animation, form_id);
    }
    [[nodiscard]] bool is_animation_busy(std::uint32_t form_id, std::uint64_t generation) {
        return is_locked(Kind::animation, form_id, generation);
    }
    [[nodiscard]] bool animation_busy_or_contended(std::uint32_t form_id, std::uint64_t generation) {
        return locked_or_contended(Kind::animation, form_id, generation);
    }

    [[nodiscard]] std::uint32_t set_speech_locked(std::uint32_t form_id, bool locked) {
        return set(Kind::speech, form_id, locked);
    }
    [[nodiscard]] bool is_speech_locked(std::uint32_t form_id) {
        return is_locked(Kind::speech, form_id);
    }
    [[nodiscard]] bool is_speech_locked(std::uint32_t form_id, std::uint64_t generation) {
        return is_locked(Kind::speech, form_id, generation);
    }

    [[nodiscard]] std::vector<std::uint32_t> speech_locked_actors(std::uint64_t generation) {
        std::vector<std::uint32_t> actors;
        if (generation == 0) return actors;
        std::scoped_lock lock{mutex_};
        for (const auto& [form_id, gen] : speech_) {
            if (gen == generation) actors.push_back(form_id);
        }
        return actors;
    }

private:
    ActorLocks() = default;

    using Marks = std::unordered_map<std::uint32_t, std::uint64_t>;
    [[nodiscard]] Marks& marks_of(Kind kind) noexcept {
        return kind == Kind::animation ? animation_ : speech_;
    }
    [[nodiscard]] const Marks& marks_of(Kind kind) const noexcept {
        return kind == Kind::animation ? animation_ : speech_;
    }

    std::atomic_uint64_t generation_{};
    std::mutex mutex_;
    Marks animation_;
    Marks speech_;
};

}  // namespace synth::client
