// Bind one disconnected Director handshake to the selection that scheduled it.
#pragma once

#include "core/cancellation.hpp"
#include "protocol/v1_codec.hpp"

#include <atomic>
#include <chrono>
#include <functional>
#include <mutex>
#include <optional>
#include <string>
#include <variant>
#include <vector>

namespace synth::client::director {

struct Actor {
    std::string formId, originPlugin, playthroughId;
};

struct Selection {
    protocol_native::EventContext context;
    std::vector<Actor> cast;
    std::variant<std::string, protocol_native::Media> input;
    std::uint64_t modelSlot{1};
    std::string modelMode;
};

struct Fence {
    std::uint64_t connection{}, grantSerial{}, applied{}, selectionSerial{};
    std::string epoch, binding;
    // Every acknowledged field belongs to the same selection.
    bool operator==(const Fence& argOther) const = default;
};

struct Post {
    std::string target, mime, binding, body;
    std::chrono::steady_clock::time_point deadline;
    static constexpr unsigned RESPONSE_LIMIT = 768;
};

struct Reply {
    int status{};
    std::string body;
};

struct Admission {
    std::string sceneId;
    bool replay{};
};

// Mirror acknowledged state under this mutex. Clear ready during sync, failure or disconnect.
// Rotate serials even on identical replacements. Never reuse a selection serial.
struct Live {
    std::mutex mutex;
    Fence fence;
    core::CancellationToken session, turn, grant;
    std::string sessionId, variant;
    std::vector<std::string> capabilities;
    Selection selection;
    bool ready{}, receiptsAcknowledged{};
    std::uint64_t consumed{};
};

class DirectorSceneRequest final {
    using Clock = std::chrono::steady_clock;
public:
    using Stopped = std::function<bool()>;
    using Finish = std::function<Reply(Stopped)>;
    using Begin = std::function<Finish(Post)>;

    // Pass the fence copied with the input at scheduling time. Never reread it on worker entry.
    // A replacement before construction leaves this request permanently invalid.
    DirectorSceneRequest(Live& argLive, Fence argExpected, std::optional<std::string> argAudio, Clock::time_point argDeadline);
    DirectorSceneRequest(const DirectorSceneRequest&) = delete;
    DirectorSceneRequest& operator=(const DirectorSceneRequest&) = delete;

    // Begin accepts the immutable POST under the lock without blocking or calling back.
    // Finish runs unlocked and must poll stopped before deferred work. Neither callback may escape.
    [[nodiscard]] std::optional<Admission> run(const core::GenerationClock& argGenerations,
                                               const Begin& argBegin) const noexcept;

private:
    Live& owner;
    mutable std::atomic_flag started{};
    const Fence capturedFence;
    core::CancellationToken capturedTurn, capturedGrant;
    Selection capturedSelection;
    const std::optional<std::string> audio;
    const Clock::time_point deadline;
};

} // namespace synth::client::director
