// Session-local optional audio. The playback mutex protects the slot and its sample lifetime.
#pragma once

#include "core/cancellation.hpp"

#include <array>
#include <atomic>
#include <chrono>
#include <cstdint>
#include <vector>

struct IXAudio2SourceVoice;

namespace synth::audio {

// Prepared off-thread. Digests identify exact text and cache audio before PCM conversion.
struct FillerSamples final {
    using Digest = std::array<std::uint8_t, 32>;
    Digest textHash{};
    Digest audioHash{};
    std::vector<std::int16_t> mono16k;
};

class FillerVoice final {
    friend class NativeAudioPlayback;
    using Clock = std::chrono::steady_clock;

    // Destroy the voice before releasing the buffer XAudio2 borrows.
    void clear() noexcept;
    // Drop stale waits and finished or invalidated voices on the normal playback pump.
    void retire(std::uint64_t argGeneration, Clock::time_point argNow) noexcept;

    // Keep the last turn after retirement so a duplicate submission cannot restart its clock.
    core::CancellationToken turn;
    std::atomic_bool armed{};
    Clock::time_point submitted{};
    Clock::time_point nextAllowed{};
    FillerSamples::Digest lastText{};
    FillerSamples::Digest lastAudio{};
    IXAudio2SourceVoice* voice{};
    std::vector<std::int16_t> samples;
};

}  // namespace synth::audio
