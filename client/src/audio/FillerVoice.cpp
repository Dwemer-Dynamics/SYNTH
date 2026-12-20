// Borrow the already running engine without taking a speech queue slot or a presentation lease.
#include "audio/native_playback.hpp"

namespace synth::audio {

using namespace std::chrono_literals;

void FillerVoice::clear() noexcept {
    if (voice) {
        (void)voice->Stop();
        voice->DestroyVoice();
        voice = nullptr;
    }
    samples.clear();
    armed.store(false);
}

void FillerVoice::retire(std::uint64_t argGeneration, Clock::time_point argNow) noexcept {
    if (!armed.load()) return;
    XAUDIO2_VOICE_STATE state{};
    if (voice) voice->GetState(&state, XAUDIO2_VOICE_NOSAMPLESPLAYED);
    if (turn.is_cancelled() || turn.generation().value() != argGeneration ||
        argNow >= submitted + (voice ? 4s : 3s) || (voice && !state.BuffersQueued)) {
        clear();
    }
}

// One already prepared buffer, never queued. The native subtitle and mouth stay engine-owned.
void NativeAudioPlayback::start_dub(const core::CancellationToken& owner,
                                    const std::vector<std::int16_t>& samples, float volume) {
    std::scoped_lock lock{mutex_};
    dub_.clear();
    if (terminal_ || paused_ || duck_ < 1.0F || active_ || !queued_.empty() || filler_.armed.load() ||
        engine_state_ != EngineState::ready || owner.is_cancelled() || !std::isfinite(volume) ||
        volume <= 0 || volume > 1 || samples.empty() || samples.size() > 48000) return;
    dub_.samples = samples;
    dub_.turn = owner;
    dub_.submitted = core::SnapshotClock::now();
    dub_.armed.store(true);
    const WAVEFORMATEX format{WAVE_FORMAT_PCM, 1, 16000, 32000, 2, 16, 0};
    XAUDIO2_BUFFER buffer{};
    buffer.Flags = XAUDIO2_END_OF_STREAM;
    buffer.AudioBytes = static_cast<UINT32>(samples.size() * sizeof(std::int16_t));
    buffer.pAudioData = reinterpret_cast<const BYTE*>(dub_.samples.data());
    if (FAILED(engine_->CreateSourceVoice(&dub_.voice, &format)) || !dub_.voice ||
        FAILED(dub_.voice->SetVolume(volume)) || FAILED(dub_.voice->SubmitSourceBuffer(&buffer)) ||
        owner.is_cancelled() || FAILED(dub_.voice->Start())) dub_.clear();
}

// Submission owns the clock. A late cache result cannot open its own window.
bool NativeAudioPlayback::arm_filler(const core::CancellationToken& turn, bool drained_submission) noexcept {
    std::scoped_lock lock{mutex_};
    if (turn.is_cancelled() || filler_.turn.same_owner(turn)) return false;
    filler_.clear();
    const auto now = core::SnapshotClock::now();
    // Dispatch can beat the host's post-Send pause refresh. Starting a voice still requires unpaused playback.
    if (terminal_ || dub_.voice || (paused_ && !drained_submission) || duck_ < 1.0F || active_ || !queued_.empty() ||
        engine_state_ != EngineState::ready || now < filler_.nextAllowed) return false;
    filler_.turn = turn;
    filler_.submitted = now;
    filler_.armed.store(true);
    return true;
}

// Never wait for speech or engine initialization. The caller must first check live capture and scene state.
bool NativeAudioPlayback::start_filler(const core::CancellationToken& turn, std::uint64_t generation,
                                       FillerSamples samples, float volume) noexcept {
    std::unique_lock lock{mutex_, std::try_to_lock};
    if (!lock || !filler_.turn.same_owner(turn) || !generation || filler_.voice) return false;
    const auto now = core::SnapshotClock::now();
    filler_.retire(generation, now);
    if (!filler_.armed.load() || now < filler_.submitted + 2s) return false;
    if (terminal_ || paused_ || duck_ < 1.0F || active_ || !queued_.empty() ||
        engine_state_ != EngineState::ready || !std::isfinite(volume) || volume <= 0 || volume > 1 ||
        samples.mono16k.empty() || samples.mono16k.size() > 16000 ||
        samples.textHash == FillerSamples::Digest{} || samples.audioHash == FillerSamples::Digest{} ||
        samples.textHash == filler_.lastText || samples.audioHash == filler_.lastAudio) {
        filler_.clear();
        return false;
    }

    // A single non-looping second bounds output even if the game stops pumping.
    const WAVEFORMATEX format{WAVE_FORMAT_PCM, 1, 16000, 32000, 2, 16, 0};
    filler_.samples = std::move(samples.mono16k);
    XAUDIO2_BUFFER buffer{};
    buffer.Flags = XAUDIO2_END_OF_STREAM;
    buffer.AudioBytes = static_cast<UINT32>(filler_.samples.size() * sizeof(std::int16_t));
    buffer.pAudioData = reinterpret_cast<const BYTE*>(filler_.samples.data());
    if (FAILED(engine_->CreateSourceVoice(&filler_.voice, &format)) || !filler_.voice ||
        FAILED(filler_.voice->SetVolume(volume)) || FAILED(filler_.voice->SubmitSourceBuffer(&buffer)) ||
        turn.is_cancelled() || core::SnapshotClock::now() >= filler_.submitted + 3s ||
        FAILED(filler_.voice->Start())) {
        filler_.clear();
        return false;
    }
    filler_.lastText = samples.textHash;
    filler_.lastAudio = samples.audioHash;
    filler_.nextAllowed = core::SnapshotClock::now() + 30s;
    return true;
}

// Leave every ordinary clip, caption, cancellation source and receipt alone.
void NativeAudioPlayback::cancel_filler() noexcept {
    // Ordinary dialogue and microphone startup need no playback lock when the slot is unused.
    if (!filler_.armed.load()) return;
    std::scoped_lock lock{mutex_};
    filler_.clear();
}

}  // namespace synth::audio
