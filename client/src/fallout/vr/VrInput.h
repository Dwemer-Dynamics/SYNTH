// Read [VRInput] controller bindings from the game's OpenVR runtime and publish the talk state.
#pragma once

#include "core/config.hpp"
#include "core/snapshot.hpp"

#include <array>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <string>
#include <string_view>

namespace synth::adapters {

enum class VrAction : unsigned char { push_to_talk, cancel, halt, continue_speaking, confirm, decline, count };
enum class VrHand : unsigned char { none, left, right };

// Stable talk state for other VR displays (wrist, haptics). Sent and cancelled end a recording, keep its hand and
// listener, and otherwise mean idle until the next change. Each change bumps revision. Game thread only.
enum class VrTalkState : unsigned char { idle, recording, sent, cancelled, paused };
struct VrTalkStatus {
    VrTalkState state{VrTalkState::idle};
    VrHand hand{VrHand::none};  // Controller that holds push-to-talk; none for keyboard and open mic.
    std::string listener;       // Listener name shown when the take started; empty when none was found.
    std::uint64_t revision{};
};

class VrInput final {
public:
    using Clock = core::SnapshotClock;
    static constexpr auto action_count = static_cast<std::size_t>(VrAction::count);

    struct Frame {
        std::array<bool, action_count> held{};
        std::array<bool, action_count> pressed{};
        bool talk_lost{};        // A controller push-to-talk hold was interrupted; discard the take.
        bool headset_removed{};  // Proximity sensor reads the headset off; only read when asked.
        [[nodiscard]] bool down(VrAction action) const noexcept { return held[static_cast<std::size_t>(action)]; }
        [[nodiscard]] bool edge(VrAction action) const noexcept { return pressed[static_cast<std::size_t>(action)]; }
    };

    // One poll per game frame. Every binding must read released once before it can press again.
    // While suppressed (e.g. FRIK wrist Pip-Boy open), controller bindings are cleared and must re-arm.
    [[nodiscard]] Frame sample(const config::VrInputConfig& bindings, bool read_proximity, Clock::time_point now,
                               bool suppressed = false);
    void reset() noexcept;
    [[nodiscard]] VrHand talk_hand() const noexcept;
    // "left Touch, right absent" from the last binding check; empty before the first one.
    [[nodiscard]] const std::string& controllers() const noexcept { return controllers_; }

    [[nodiscard]] static const VrTalkStatus& talk_status() noexcept;
    static void publish(VrTalkState state, VrHand hand = VrHand::none, std::string_view listener = {});
    // Called on the game thread after each change. Register once at plugin load.
    static void subscribe(std::function<void(const VrTalkStatus&)> listener);

private:
    std::array<bool, action_count> down_{};
    std::array<bool, action_count> armed_{};
    std::array<std::uint32_t, action_count> bound_{};
    std::uint32_t token_{};
    std::array<std::uint32_t, 2> devices_{};
    Clock::time_point last_{};
    Clock::time_point next_proximity_{};
    bool removed_{};
    int worn_samples_{};
    std::string controllers_;
};

}  // namespace synth::adapters
