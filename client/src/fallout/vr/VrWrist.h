// Controller-mounted SYNTH status panel: talk state, listener, microphone meter and server state.
#pragma once

#include "core/config.hpp"

#include <cstdint>
#include <string>

namespace synth::adapters {

// Game thread only. Uses the game's loaded OpenVR runtime; never starts one or claims input.
class VrWrist final {
public:
    // What the panel shows, read through one source at most four times a second.
    struct Talk {
        bool online{};
        bool recording{};          // Hold to Talk or open mic speech is being recorded.
        bool open_mic{};
        bool muted{};
        bool paused{};             // Dialogue is blocked by a menu, combat or unconfirmed settings.
        std::uint32_t peak{};      // Recent microphone sample peak.
        std::size_t replies{};     // Replies the server is still writing.
        std::string speaker;       // The NPC whose line is playing.
        std::string listener;      // The NPC the current recording is bound to.
    };
    using TalkSource = Talk (*)();

    // Verifies the VR menu-map IDs once at plugin load. Without them the Pip-Boy check is skipped.
    static void check_support();
    // A player line left for the server. Shows Transcribing or Waiting until a reply plays, or 45 seconds.
    static void sent(std::string argListener, bool argVoice);
    static void cancel() noexcept;
    static void poll(const config::VrWristConfig& argConfig, bool argLeftHanded, bool argHidden, TalkSource argTalk);
    static void hide() noexcept;
};

}  // namespace synth::adapters
