// Own one optional cache request and its handoff to the game thread.
#pragma once

#include "audio/FillerVoice.h"
#include "net/http.hpp"

#include <memory>
#include <string>
#include <string_view>
#include <utility>

namespace synth::client {

// Cancellation here never propagates to ordinary speech.
class FillerTurn final {
    using Clock = std::chrono::steady_clock;
    using Samples = audio::FillerSamples;
    core::CancellationSource stop;
    std::string key;
    Clock::time_point submitted{Clock::now()};
    Clock::time_point due{};
    std::atomic_bool attempted{}, ready{};
    Samples samples;

    FillerTurn(core::CancellationToken argParent, std::string argKey);
    bool decode(const HttpResult& argResult);
    bool stopped() const noexcept;
    HttpRequest request() const;
    bool waitForPull();
    void receive(const HttpResult& argResult);
    bool claim(const core::CancellationToken& argCurrent, std::uint64_t argGeneration, bool argEligible) noexcept;

public:
    const core::CancellationToken token{stop.token()};
    const Clock::time_point deadline{submitted + std::chrono::seconds{4}};

    static std::shared_ptr<FillerTurn> prepare(std::string_view argWire, std::string_view argSession,
        std::string_view argRequest, std::string_view argTurn, std::uint64_t argSequence,
        core::CancellationToken argParent) noexcept;

    void cancel() noexcept;

    // Keep the transport callable on its worker. Optional failures must leave ordinary speech alone.
    template<class Send>
    void pull(Send argSend) noexcept {
        try {
            if (waitForPull()) {
                const auto cancelled = [this] { return stopped(); };
                receive(argSend(request(), cancelled, deadline));
            }
        } catch (...) {}
    }

    // Only the game thread can transfer the claimed samples to playback.
    template<class Playback>
    bool play(Playback& argPlayback, const core::CancellationToken& argCurrent, std::uint64_t argGeneration,
              bool argEligible, float argVolume) noexcept {
        return claim(argCurrent, argGeneration, argEligible) &&
            argPlayback.start_filler(token, argGeneration, std::move(samples), argVolume);
    }
};

}  // namespace synth::client
