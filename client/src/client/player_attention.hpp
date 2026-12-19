// A86-4 player attention: the NPC a player's typed or spoken line was sent to looks at the player from Send until
// its reply starts. One slot holds that NPC, the player and the turn that owns them; the flat pump hands it to
// HeadTracking as an NPC-to-player exchange while no SYNTH line plays. The slot ends when the turn's first line
// starts (the line's own facing pair takes over), when the turn is cancelled or replaced, when its request fails,
// on halt, or after HOLD with no reply. Plain data only: nothing here touches the game.

#pragma once

#include "core/cancellation.hpp"
#include "fallout/fallout_runtime.hpp"

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>

namespace synth::client {

class PlayerAttention final {
public:
    using Clock = std::chrono::steady_clock;
    static constexpr auto HOLD = std::chrono::seconds{20};

    struct Pair final {
        runtime::RuntimeActorIdentity npc, player;
    };

    // Game thread, after the turn was admitted.
    void attend(runtime::RuntimeActorIdentity npc, runtime::RuntimeActorIdentity player, core::CancellationToken turn,
                Clock::time_point now) {
        std::scoped_lock lock{mutex_};
        slot_ = Slot{{std::move(npc), std::move(player)}, std::move(turn), now + HOLD};
    }

    // Any thread: a failed request or a halt.
    void clear() noexcept {
        std::scoped_lock lock{mutex_};
        slot_.reset();
    }

    // Any thread: A87-1 end_conversation. Ends the slot only when that NPC owns it.
    void release(const runtime::RuntimeActorIdentity& npc) noexcept {
        std::scoped_lock lock{mutex_};
        if (slot_ && slot_->pair.npc.form_id == npc.form_id && slot_->pair.npc.origin_plugin == npc.origin_plugin &&
            slot_->pair.npc.playthrough_id == npc.playthrough_id)
            slot_.reset();
    }

    // Game thread, once per frame. `playing` is the turn owning the SYNTH line playing now, if any: once that is this
    // slot's turn the reply has started and the slot ends. Returns the pair to look while the slot is live.
    [[nodiscard]] std::optional<Pair> pump(const core::CancellationToken* playing, std::uint64_t generation,
                                           Clock::time_point now) {
        std::scoped_lock lock{mutex_};
        if (!slot_) return std::nullopt;
        if (slot_->turn.is_cancelled() || slot_->turn.generation().value() != generation || now >= slot_->deadline ||
            (playing && (playing->same_owner(slot_->turn) || playing->child_of(slot_->turn)))) {
            slot_.reset();
            return std::nullopt;
        }
        return slot_->pair;
    }

private:
    struct Slot final {
        Pair pair;
        core::CancellationToken turn;
        Clock::time_point deadline;
    };
    std::mutex mutex_;
    std::optional<Slot> slot_;
};

}  // namespace synth::client
