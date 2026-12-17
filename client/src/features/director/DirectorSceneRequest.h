// Bind one disconnected Director handshake to the selection that scheduled it.
#pragma once

#include "client/synth_client.hpp"
#include "integration/prompt_target.hpp"
#include "protocol/v1_codec.hpp"

#include <atomic>
#include <chrono>
#include <functional>
#include <mutex>
#include <optional>
#include <string>
#include <variant>
#include <vector>

namespace synth::client { class SpectatorSync; class PluginSession; }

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

class DirectorSceneRequest final {
    using Clock = std::chrono::steady_clock;
public:
    using Stopped = std::function<bool()>;
    using Finish = std::function<Reply(Stopped)>;
    using Begin = std::function<Finish(Post)>;

    // A delayed loss notification retires only this selection, never its turn or successor.
    void cancel();

    DirectorSceneRequest(const DirectorSceneRequest&) = delete;
    DirectorSceneRequest& operator=(const DirectorSceneRequest&) = delete;

    // Begin accepts the immutable POST under the lock without blocking or calling back.
    // Finish runs unlocked and must poll stopped before deferred work. Neither callback may escape.
    [[nodiscard]] std::optional<Admission> run(const Begin& argBegin) const noexcept;

private:
    friend class synth::client::PluginSession;
    using Targets = std::vector<integration::PromptTarget>;
    static std::unique_ptr<DirectorSceneRequest> replace(
        SpectatorSync& argOwner, core::CancellationToken argTurn, SynthClient::ContextReceipt argReceipt,
        const Targets& argSelected, const Targets& argEligible, const protocol_native::ControlSelection& argControls,
        std::variant<std::string, protocol_native::Media> argInput, std::optional<std::string> argAudio,
        Clock::time_point argDeadline);

    DirectorSceneRequest(SpectatorSync& argOwner, SynthClient::ContextReceipt argReceipt, Selection argSelection,
                         std::optional<std::string> argAudio, Clock::time_point argDeadline);
    // Both the receipt and Spectator are locked. Session joins its workers before destruction.
    [[nodiscard]] bool current() const;

    SpectatorSync& owner;
    const SynthClient::ContextReceipt receipt;
    mutable std::atomic_flag started{};
    struct Fence {
        std::uint64_t connection{}, grantSerial{}, applied{}, selectionSerial{};
        std::string epoch, binding;
    } capturedFence;
    const core::CancellationToken capturedTurn;
    core::CancellationToken capturedGrant;
    const Selection capturedSelection;
    const std::optional<std::string> audio;
    Clock::time_point deadline;
};

} // namespace synth::client::director
