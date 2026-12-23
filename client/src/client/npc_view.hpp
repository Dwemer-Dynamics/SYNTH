// NPC view pictures (vision.npc_view.v1, flat, [PipVision] NpcViews): when an NPC looks around for a reply (its perception
// scan), it becomes the candidate for one HUD-free picture of its own view. The picture is the player's camera, so it is
// taken only while the camera stands near that NPC's eyes and looks the same way, within WINDOW of the scan. The server
// has its own cooldown and hourly limit; an answer that names one of them pauses the pictures here too, so the HUD does
// not blink for nothing. Plain data only: nothing here touches the game. Game thread only.

#pragma once

#include "core/runtime_actors.hpp"
#include "core/snapshot.hpp"

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <unordered_map>
#include <utility>

namespace synth::client {

class NpcView final {
public:
    using Clock = core::SnapshotClock;
    // How long after its scan an NPC stays the candidate: the reply it is about plays first.
    static constexpr auto WINDOW = std::chrono::seconds{60};
    // The pause between two looks at the poses.
    static constexpr auto CHECK = std::chrono::milliseconds{500};
    // The least time between two pictures for the same NPC.
    static constexpr auto SPACING = std::chrono::seconds{90};
    // The pause after the server answered view_fresh (that NPC) or view_limit (every NPC).
    static constexpr auto REFUSED = std::chrono::minutes{5};
    static constexpr std::size_t MAX_REMEMBERED = 256;

    // This NPC was just scanned. The newest scan replaces an earlier candidate.
    void scanned(std::uint32_t form_id, std::uint64_t generation, Clock::time_point now) {
        if (form_id == 0x14 || core::runtime_form_id(form_id)) return;
        if (const auto found = next_.find(form_id); now < all_next_ || (found != next_.end() && now < found->second)) return;
        candidate_ = Candidate{form_id, generation, now + WINDOW};
    }

    // True once when the candidate's view is the camera's now. `shares` compares the two poses for its form id.
    template <class Shares>
    [[nodiscard]] bool due(std::uint64_t generation, Clock::time_point now, Shares&& shares) {
        if (!candidate_) return false;
        if (candidate_->generation != generation || now >= candidate_->until) {
            candidate_.reset();
            return false;
        }
        if (now < check_) return false;
        check_ = now + CHECK;
        if (!std::forward<Shares>(shares)(candidate_->form_id)) return false;
        chosen_ = std::exchange(candidate_, std::nullopt)->form_id;
        pause(chosen_, now + SPACING);
        return true;
    }

    // The NPC whose picture is taken now; 0 without one.
    [[nodiscard]] std::uint32_t take() { return std::exchange(chosen_, 0U); }

    // The server's answer to the picture of this NPC, when it was not described.
    void answered(std::uint32_t form_id, bool every_npc, Clock::time_point now) {
        if (every_npc) all_next_ = now + REFUSED;
        else pause(form_id, now + REFUSED);
    }

private:
    struct Candidate final {
        std::uint32_t form_id{};
        std::uint64_t generation{};
        Clock::time_point until{};
    };

    void pause(std::uint32_t form_id, Clock::time_point until) {
        if (next_.size() >= MAX_REMEMBERED) next_.clear();
        next_.insert_or_assign(form_id, until);
    }

    std::optional<Candidate> candidate_;
    std::uint32_t chosen_{};
    Clock::time_point check_{};
    Clock::time_point all_next_{};
    std::unordered_map<std::uint32_t, Clock::time_point> next_;
};

}  // namespace synth::client
