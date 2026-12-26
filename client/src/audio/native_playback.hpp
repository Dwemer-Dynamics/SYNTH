#pragma once

#include "core/cancellation.hpp"
#include "audio/speech_animation.hpp"
#include "audio/speech_lease.hpp"
#include "audio/active_spatial.hpp"
#include "fallout/fallout_runtime.hpp"
#include "presentation/dialogue_presentation.hpp"

#if !defined(_WIN32)
#error "NativeAudioPlayback is available only in Windows plugin builds"
#endif

#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#if _WIN32_WINNT < 0x0602
#undef _WIN32_WINNT
#define _WIN32_WINNT 0x0602
#endif
#include <xaudio2.h>

#include "audio/FillerVoice.h"

#include <algorithm>
#include <atomic>
#include <cmath>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <cstring>
#include <deque>
#include <functional>
#include <limits>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <thread>
#include <utility>
#include <vector>

namespace synth::audio {

// Playback admission for a queued clip whose speaker another mod holds (see client/mouth_busy.hpp / actor_locks.hpp).
enum class PlaybackHold : unsigned char { none, wait, skip, skip_locked };

struct NativeClip final {
    std::uint64_t generation{};
    std::string request_id;
    std::string turn_id;
    std::string utterance_id;
    std::string speaker_id;
    std::shared_ptr<const std::vector<std::byte>> bytes;
    float volume{1.0F};
    float pan{};
    std::uint32_t skip_begin_ms{};
    std::uint32_t skip_end_ms{};
    core::CancellationToken cancellation;
    std::shared_ptr<const runtime::RuntimeFacingRequest> facing;
    presentation::DialogueCaptions::Caption caption;
    std::shared_ptr<const SpeechAnimation> lip_animation;
    std::optional<runtime::RuntimeSpeechOwner> speech_owner;
    std::optional<SpatialPlaybackSettings> spatial;
    // Asked on the game thread while the clip heads the queue: wait keeps it (and the clips behind it) queued,
    // skip discards it. Empty means always none.
    std::function<PlaybackHold()> hold;
    presentation::DialogueCaptions::Caption timed_parent{};
    bool cut_parent{};
    std::function<PlaybackHold()> parent_receipt{};
    bool music_song_intro{};
    bool music_song{};

    // A failed parent cannot turn a prepared response into an independent line.
    [[nodiscard]] bool parent_lost() const noexcept {
        if (!timed_parent) return false;
        const auto state = timed_parent->delivery->load(std::memory_order_acquire);
        return (parent_receipt && (parent_receipt() == PlaybackHold::skip || parent_receipt() == PlaybackHold::skip_locked)) ||
            timed_parent->cancellation.is_cancelled() || timed_parent->scene_rejected() ||
            (state != presentation::DialogueDelivery::playing && state != presentation::DialogueDelivery::spoken);
    }
};

struct PlaybackFrame final {
    std::uint64_t generation{};
    std::string speaker_id;
    float normalized_level{};
    std::shared_ptr<const runtime::RuntimeFacingRequest> facing;
    presentation::DialogueCaptions::Caption caption;
    MouthWeights mouth{};
    std::string utterance_id;
    core::CancellationToken cancellation;
    bool object_speaker{};
};

class NativeAudioPlayback final {
public:
    explicit NativeAudioPlayback(std::size_t capacity = 16) : capacity_{capacity} {
        if (capacity == 0) throw std::invalid_argument{"audio playback capacity is zero"};
    }

    NativeAudioPlayback(const NativeAudioPlayback&) = delete;
    NativeAudioPlayback& operator=(const NativeAudioPlayback&) = delete;

    ~NativeAudioPlayback() {
        halt();
        if (engine_thread_.joinable()) engine_thread_.join();
    }

    // Arm synchronously at submission. Only the matching turn can spend the slot on the game thread.
    [[nodiscard]] bool arm_filler(const core::CancellationToken& turn, bool drained_submission = false) noexcept;
    [[nodiscard]] bool start_filler(const core::CancellationToken& turn, std::uint64_t generation,
                                    FillerSamples samples, float volume) noexcept;
    void cancel_filler() noexcept;
    void warm_engine() noexcept {
        std::scoped_lock lock{mutex_};
        if (!terminal_ && engine_state_ == EngineState::idle) start_engine_locked();
    }
    void prepare_dubs() noexcept { warm_engine(); }
    void stop_dub() noexcept {
        if (!dub_.armed.load()) return;
        std::scoped_lock lock{mutex_};
        dub_.clear();
    }
    void start_dub(const core::CancellationToken& owner, const std::vector<std::int16_t>& samples, float volume);

    // Dedicated centered diary output voice: independent of NPC dialogue queues, scales with VoiceVolume,
    // and visible to any_playing()/idle() so open-mic remains gated while listening.
    [[nodiscard]] bool play_diary_wav(std::shared_ptr<const std::vector<std::byte>> wav_bytes, float volume) noexcept {
        if (!wav_bytes || wav_bytes->empty()) return false;
        try {
            auto wave = parse_wave(*wav_bytes);
            auto* format = reinterpret_cast<const WAVEFORMATEX*>(wave.format.data());
            std::unique_lock lock{mutex_};
            if (terminal_ || engine_state_ == EngineState::failed) return false;
            if (engine_state_ == EngineState::idle) start_engine_locked();
            if (engine_state_ == EngineState::initializing) {
                engine_condition_.wait_for(lock, std::chrono::seconds{2}, [this] {
                    return terminal_ || engine_state_ == EngineState::ready || engine_state_ == EngineState::failed;
                });
            }
            if (terminal_ || engine_state_ != EngineState::ready || engine_ == nullptr) return false;
            destroy_diary_locked();
            IXAudio2SourceVoice* voice{};
            if (FAILED(engine_->CreateSourceVoice(&voice, format)) || voice == nullptr) return false;
            const auto clamped_volume = std::clamp(volume, 0.0F, 2.0F);
            if (FAILED(voice->SetVolume(clamped_volume * duck_))) {
                voice->DestroyVoice();
                return false;
            }
            if (format->nChannels == 1 && destination_channels_ >= 2) {
                std::vector<float> matrix(destination_channels_, 0.0F);
                const float center = std::sqrt(0.5F);
                matrix[0] = center;
                matrix[1] = center;
                (void)voice->SetOutputMatrix(mastering_, 1, destination_channels_, matrix.data());
            }
            XAUDIO2_BUFFER buffer{};
            buffer.Flags = XAUDIO2_END_OF_STREAM;
            buffer.AudioBytes = wave.audio_bytes;
            buffer.pAudioData = reinterpret_cast<const BYTE*>(wave.audio);
            if (FAILED(voice->SubmitSourceBuffer(&buffer)) || FAILED(voice->Start())) {
                (void)voice->Stop();
                (void)voice->FlushSourceBuffers();
                voice->DestroyVoice();
                return false;
            }
            diary_voice_ = voice;
            diary_bytes_ = std::move(wav_bytes);
            diary_volume_ = clamped_volume;
            return true;
        } catch (...) {
            return false;
        }
    }

    void stop_diary_wav() noexcept {
        std::scoped_lock lock{mutex_};
        destroy_diary_locked();
    }

    [[nodiscard]] bool diary_playing() const noexcept {
        std::scoped_lock lock{mutex_};
        return diary_playing_locked();
    }

    [[nodiscard]] bool enqueue(NativeClip clip) {
        if (!clip.bytes || clip.bytes->empty() || clip.generation == 0 || clip.request_id.empty() ||
            clip.turn_id.empty() || clip.utterance_id.empty()) {
            return false;
        }
        // enqueue runs on the existing speech worker, before taking the playback lock.
        // Animation is optional: an allocation failure must not discard valid audio.
        if (clip.caption && !clip.lip_animation && !(clip.speech_owner && clip.speech_owner->object_speaker)) {
            try { clip.lip_animation = std::make_shared<const SpeechAnimation>(clip.caption->text); }
            catch (...) {}
        }
        std::scoped_lock lock{mutex_};
        if (clip.cancellation.generation().valid() && clip.cancellation.is_cancelled()) return true;
        if (terminal_ || engine_state_ == EngineState::failed ||
            queued_.size() + (active_ ? 1U : 0U) >= capacity_) return false;
        dub_.clear();
        filler_.clear();
        queued_.push_back(std::move(clip));
        if (engine_state_ == EngineState::idle) start_engine_locked();
        return engine_state_ != EngineState::failed;
    }

    // One mastering voice covers NPCs, head voices and fillers without changing their relative mix.
    void set_game_mix(float gain, bool menu_open, bool muffle) noexcept {
        std::scoped_lock lock{mutex_};
        if (terminal_) return;
        menu_open_ = menu_open;
        muffle_ = muffle;
        if (gain == game_gain_ || !std::isfinite(gain) || gain < 0.0F || gain > 1.0F) return;
        // A borrowed slot shares the primary mastering voice. Only its owner writes master gain.
        if (!mastering_ || borrowed_ || SUCCEEDED(mastering_->SetVolume(gain))) game_gain_ = gain;
    }

    // Filler playback never owns music. Check the live voice after admission and pose updates.
    [[nodiscard]] bool audible_foreground(std::uint64_t generation) const noexcept {
        std::scoped_lock lock{mutex_};
        if (!active_ || !active_->running || paused_ || terminal_ || active_->mix_failed ||
            active_->clip.generation != generation || active_->clip.cancellation.is_cancelled() ||
            game_gain_ <= 0.0F || duck_ <= 0.0F) return false;
        float volume{};
        active_->voice->GetVolume(&volume);
        XAUDIO2_VOICE_STATE state{};
        active_->voice->GetState(&state, XAUDIO2_VOICE_NOSAMPLESPLAYED);
        return state.BuffersQueued && volume > 0.0F;
    }

    // music.performance.v1: true while an uncancelled song clip is active (drives background music ducking).
    [[nodiscard]] bool playing_music_song(std::uint64_t generation) const noexcept {
        std::scoped_lock lock{mutex_};
        return active_ && active_->running && !paused_ && !terminal_ && !active_->mix_failed &&
               active_->clip.generation == generation && active_->clip.music_song &&
               !active_->clip.cancellation.is_cancelled();
    }

    // music.performance.v1: speaker FormID of an active song clip for game-thread continuity checks.
    [[nodiscard]] std::optional<std::uint32_t> active_music_song_speaker(std::uint64_t generation) const noexcept {
        std::scoped_lock lock{mutex_};
        if (!active_ || terminal_ || active_->clip.generation != generation || !active_->clip.music_song ||
            active_->clip.cancellation.is_cancelled() || !active_->clip.speech_owner) return std::nullopt;
        return active_->clip.speech_owner->speaker.form_id;
    }

    // music.performance.v1: immediately halt an active/queued song on safety interruption (death/combat/cell-change/unload).
    void interrupt_music_song(std::uint64_t generation) noexcept {
        std::scoped_lock lock{mutex_};
        if (active_ && active_->clip.generation == generation && active_->clip.music_song) {
            destroy_active(VoiceEnd::interrupted);
        }
        std::erase_if(queued_, [&](const NativeClip& clip) {
            if (clip.generation != generation || !clip.music_song) return false;
            if (clip.caption) clip.caption->mark_delivery(presentation::DialogueDelivery::discarded, true);
            return true;
        });
    }

    // Game thread only. Move exactly the FIFO head and borrow this engine, never a second device.
    // The owning session halts the borrower first, before this engine can leave its wait.
    // overlap_ms is how long before the parent ends an ordinary reply may start, zero for not at all. A reply that cuts
    // its parent off keeps its own fixed window.
    void offer_rechat(NativeAudioPlayback& next, std::uint64_t generation, std::uint32_t overlap_ms = 400) {
        if (this == &next) return;
        std::scoped_lock lock{mutex_, next.mutex_};
        if (terminal_ || next.terminal_ || paused_ || next.paused_ || menu_open_ || !active_ ||
            !active_->running || active_->mix_failed || !active_->clip.speech_owner || queued_.empty() ||
            active_->clip.music_song || queued_.front().music_song ||
            active_->reply_offered || next.active_ || !next.queued_.empty() || next.engine_thread_.joinable() ||
            game_gain_ <= 0 || duck_ <= 0) return;
        const auto& parent = active_->clip;
        const auto& child = queued_.front();
        const auto now = core::SnapshotClock::now();
        if (!child.timed_parent || child.timed_parent != parent.caption ||
            (parent.caption->on_terminal && (!parent.caption->prepare_rechat || child.cut_parent)) ||
            child.parent_lost() || parent.generation != generation || child.generation != generation ||
            parent.turn_id != child.turn_id || parent.request_id == child.request_id ||
            !child.speech_owner || !npc_clip(child) || !npc_clip(parent) ||
            parent.speech_owner->speaker.form_id == child.speech_owner->speaker.form_id ||
            !child.caption || child.caption->context_sequence != parent.caption->context_sequence ||
            !child.caption->on_terminal || !child.caption->scene_ready(now) ||
            !parent.caption->scene_ready(now) || child.cancellation.is_cancelled() ||
            (child.hold && child.hold() != PlaybackHold::none)) return;
        XAUDIO2_VOICE_STATE state{};
        active_->voice->GetState(&state);
        float volume{};
        active_->voice->GetVolume(&volume);
        const auto& signal = active_->signal;
        if (volume <= 0 || !state.BuffersQueued || !signal.sample_rate || state.SamplesPlayed < signal.sample_rate / 5U ||
            state.SamplesPlayed >= signal.play_length ||
            (signal.play_length - state.SamplesPlayed) * 1000ULL >
                (child.cut_parent ? 400ULL : std::uint64_t{overlap_ms}) * signal.sample_rate) return;
        next.queued_.push_back(std::move(queued_.front()));
        queued_.pop_front();
        active_->reply_offered = parent.caption->prepare_rechat;
        next.borrowed_ = true;
        next.engine_ = engine_;
        next.mastering_ = mastering_;
        next.destination_channels_ = destination_channels_;
        next.destination_channel_mask_ = destination_channel_mask_;
        next.engine_state_ = EngineState::ready;
        next.muffle_ = muffle_;
        next.game_gain_ = game_gain_;
        next.duck_ = duck_;
    }

    // Commit a cut only after actual Start, including fresh spatial admission. Never clear the turn.
    std::pair<presentation::DialogueCaptions::Caption, presentation::DialogueCaptions::Caption>
    commit_rechat(NativeAudioPlayback& next) noexcept {
        if (this == &next) return {};
        std::scoped_lock lock{mutex_, next.mutex_};
        if (!active_ || !next.active_ || !next.active_->running || paused_ || next.paused_ ||
            !next.active_->clip.timed_parent || next.active_->clip.timed_parent != active_->clip.caption ||
            next.active_->clip.parent_lost() ||
            next.active_->clip.cancellation.is_cancelled() || !next.active_->clip.cut_parent) return {};
        XAUDIO2_VOICE_STATE state{};
        next.active_->voice->GetState(&state, XAUDIO2_VOICE_NOSAMPLESPLAYED);
        float gain{};
        next.active_->voice->GetVolume(&gain);
        if (!state.BuffersQueued || gain <= 0 || game_gain_ <= 0) return {};
        active_->voice->GetState(&state, XAUDIO2_VOICE_NOSAMPLESPLAYED);
        auto original = std::move(next.active_->clip.timed_parent);
        destroy_active(state.BuffersQueued ? VoiceEnd::interrupted : VoiceEnd::completed);
        if (state.BuffersQueued) return {next.active_->clip.caption, std::move(original)};
        return {};
    }

    // Called on the game thread to retire completed voices and begin the next clip.
    // gap_wait holds the next line back for the line start gap; the player's own lines never wait for it.
    [[nodiscard]] bool pump(std::uint64_t current_generation, const SpeechOwnerPump& owner_pump,
                            presentation::DialogueCaptions::Caption* failed_caption = nullptr,
                            core::SnapshotClock::time_point now = core::SnapshotClock::now(), bool block_start = false,
                            bool gap_wait = false) noexcept {
        // The text queue cannot enforce a timed parent dependency. Retire failed replies
        // under the lane lock, even before Start has installed an active voice.
        const auto fail_pending = [&](const NativeClip& clip) noexcept {
            if (clip.timed_parent || clip.music_song) {
                if (clip.caption) clip.caption->mark_delivery(presentation::DialogueDelivery::discarded);
            } else if (failed_caption) *failed_caption = clip.caption;
        };
        const auto fail_active = [&]() noexcept {
            if (active_ && failed_caption && !borrowed_ && !active_->clip.timed_parent && !active_->clip.music_song)
                *failed_caption = active_->clip.caption;
            destroy_active();
        };
        try {
            std::optional<NativeClip> playing;
            std::optional<NativeClip> pending;
            bool report_failure{};
            {
                std::scoped_lock lock{mutex_};
                dub_.retire(current_generation, now);
                filler_.retire(current_generation, now);
                if (diary_voice_ && !diary_playing_locked()) destroy_diary_locked();
                if (engine_state_ == EngineState::failed && !terminal_) {
                    // Drain one failed clip per frame instead of discarding its dialogue text.
                    if (!queued_.empty()) {
                        fail_pending(queued_.front());
                        queued_.pop_front();
                    }
                    if (!engine_failure_reported_) {
                        engine_failure_reported_ = true;
                        report_failure = true;
                    }
                } else if (engine_state_ == EngineState::ready && !terminal_) {
                    if (active_ && active_->clip.generation == current_generation && enrolled_voice_drained())
                        destroy_active(VoiceEnd::completed);
                    if (active_ && (active_->clip.generation != current_generation || active_->clip.parent_lost() ||
                        (active_->clip.caption && active_->clip.caption->scene_rejected()) ||
                        (active_->clip.cancellation.generation().valid() && active_->clip.cancellation.is_cancelled()))) {
                        destroy_active();
                    }
                    if (active_) {
                        if (active_->mix_failed) {
                            fail_active();
                            report_failure = true;
                        }
                    }
                    if (active_) {
                        if (active_->clip.caption && !active_->clip.caption->scene_ready(core::SnapshotClock::now())) {
                            if (active_->running) (void)active_->voice->Stop();
                            active_->running = false;
                            if (active_->clip.spatial) begin_spatial_wait(now);
                            active_->scene_paused = true;
                        } else {
                            XAUDIO2_VOICE_STATE state{};
                            active_->voice->GetState(&state, XAUDIO2_VOICE_NOSAMPLESPLAYED);
                            if (state.BuffersQueued == 0)
                                destroy_active(active_->ever_started ? VoiceEnd::completed : VoiceEnd::discarded);
                        }
                    }
                    if (active_ && active_->awaiting_pose) {
                        if (!paused_ && !menu_open_ && !active_->scene_paused && now > active_->wait_sample)
                            active_->pose_wait_elapsed += now - active_->wait_sample;
                        active_->wait_sample = now;
                        if (active_->pose_wait_elapsed >= std::chrono::seconds{2}) {
                            fail_active();
                            report_failure = true;
                        }
                    }
                    while (!queued_.empty() && (queued_.front().generation != current_generation || queued_.front().parent_lost() ||
                        (queued_.front().caption && queued_.front().caption->scene_rejected()) ||
                        (queued_.front().cancellation.generation().valid() && queued_.front().cancellation.is_cancelled()))) {
                        if (queued_.front().caption)
                            queued_.front().caption->mark_delivery(presentation::DialogueDelivery::discarded);
                        queued_.pop_front();
                    }
                    if (active_) playing = active_->clip;
                    else if (!block_start && !paused_ && !queued_.empty() && !(menu_open_ && queued_.front().spatial) &&
                             !(gap_wait && !player_clip(queued_.front())) &&
                             (!queued_.front().caption || queued_.front().caption->scene_ready(core::SnapshotClock::now()))) {
                        const auto& front = queued_.front();
                        auto hold = front.parent_receipt ? front.parent_receipt() : PlaybackHold::none;
                        if (hold == PlaybackHold::none && front.hold) hold = front.hold();
                        if (hold == PlaybackHold::skip || hold == PlaybackHold::skip_locked) {
                            if (queued_.front().caption)
                                queued_.front().caption->mark_delivery(presentation::DialogueDelivery::discarded);
                            queued_.pop_front();
                            if (hold == PlaybackHold::skip_locked) lock_skipped_ = true;
                            else hold_skipped_ = true;
                        } else if (hold == PlaybackHold::none) pending = queued_.front();
                    }
                }
            }
            // Actor access is outside the playback mutex, and always precedes audio start/resume.
            if (playing) {
                if (npc_clip(*playing) && playing->speech_owner &&
                    !speech_lease_.maintain(*playing->speech_owner, owner_pump)) {
                    {
                        std::scoped_lock lock{mutex_};
                        if (active_ && same_clip(active_->clip, *playing)) {
                            fail_active();
                        }
                    }
                    (void)speech_lease_.release(owner_pump);
                    return false;
                }
                bool still_playing{};
                {
                    std::scoped_lock lock{mutex_};
                    still_playing = active_ && same_clip(active_->clip, *playing);
                    if (still_playing && !paused_ && active_->scene_paused &&
                        (!active_->clip.caption || active_->clip.caption->scene_ready(core::SnapshotClock::now()))) {
                        if (active_->clip.spatial) {
                            // A fresh current pose, applied after this pump, owns every spatial resume.
                            active_->scene_paused = false;
                            begin_spatial_wait(now);
                        } else if (active_->clip.cancellation.is_cancelled()) {
                            destroy_active();
                            still_playing = false;
                        } else if (FAILED(active_->voice->Start())) {
                            fail_active();
                            report_failure = true;
                        } else { active_->scene_paused = false; active_->running = true; }
                    }
                }
                if (still_playing && !report_failure) return true;
            }
            if (!speech_lease_.release(owner_pump)) return false;
            if (report_failure) return false;
            if (!pending) return true;
            if (npc_clip(*pending) && (!pending->speech_owner ||
                !speech_lease_.maintain(*pending->speech_owner, owner_pump))) {
                {
                    std::scoped_lock lock{mutex_};
                    if (!queued_.empty() && same_clip(queued_.front(), *pending)) {
                        fail_pending(queued_.front());
                        queued_.pop_front();
                    }
                }
                (void)speech_lease_.release(owner_pump);
                return false;
            }
            bool started{};
            {
                std::scoped_lock lock{mutex_};
                // Admission can invalidate or replace a session; commit only the exact copied candidate.
                if (!terminal_ && !paused_ && !active_ && !queued_.empty() &&
                    same_clip(queued_.front(), *pending) && queued_.front().generation == current_generation &&
                    !queued_.front().cancellation.is_cancelled() && !queued_.front().parent_lost() && (!queued_.front().caption ||
                    queued_.front().caption->scene_ready(core::SnapshotClock::now()))) {
                    auto clip = std::move(queued_.front());
                    queued_.pop_front();
                    try { started = start(std::move(clip), now); }
                    catch (...) {
                        destroy_active();
                        fail_pending(*pending);
                        report_failure = true;
                    }
                }
            }
            if (!started && !speech_lease_.release(owner_pump)) return false;
            return !report_failure;
        } catch (...) {
            {
                std::scoped_lock lock{mutex_};
                fail_active();
            }
            (void)speech_lease_.release(owner_pump);
            return false;
        }
    }

    // Must run before transferring a session to its coordinator. Destructors never touch actors.
    [[nodiscard]] bool stop_on_game_thread(const SpeechOwnerPump& owner_pump, bool discard = false) noexcept {
        if (ownership_retired_) return true;
        // Close admission before retirement: late workers/old pumps cannot acquire or clear a replacement.
        halt();
        if (!speech_lease_.release(owner_pump, discard)) return false;
        ownership_retired_ = true;
        return true;
    }

    void halt() noexcept {
        {
            std::scoped_lock lock{mutex_};
            for (const auto& clip : queued_) if (clip.caption)
                clip.caption->mark_delivery(presentation::DialogueDelivery::discarded);
            dub_.clear();
            filler_.clear();
            destroy_diary_locked();
            queued_.clear();
            // Retire the borrowed voice before its engine, while keeping the parent receipt first.
            const bool enrolled = started_enrolled_voice();
            destroy_active(enrolled_voice_drained() ? VoiceEnd::completed :
                enrolled ? VoiceEnd::interrupted : VoiceEnd::discarded, enrolled);
            terminal_ = true;
            if (borrowed_) { engine_ = nullptr; mastering_ = nullptr; }
        }
        engine_condition_.notify_all();
    }

    void interrupt() noexcept {
        std::scoped_lock lock{mutex_};
        for (const auto& clip : queued_) if (clip.caption)
            clip.caption->mark_delivery(presentation::DialogueDelivery::discarded, true);
        dub_.clear();
        filler_.clear();
        destroy_diary_locked();
        queued_.clear();
        destroy_active(enrolled_voice_drained() ? VoiceEnd::completed : VoiceEnd::interrupted);
    }

    // Stops both active (including menu-paused or scene-paused) and queued clips owned by `speaker_id`.
    [[nodiscard]] bool stop_speaker(std::string_view speaker_id) noexcept {
        if (speaker_id.empty()) return false;
        std::scoped_lock lock{mutex_};
        bool stopped{};
        for (auto it = queued_.begin(); it != queued_.end();) {
            if (it->speaker_id == speaker_id) {
                if (it->caption) it->caption->mark_delivery(presentation::DialogueDelivery::discarded, true);
                it = queued_.erase(it);
                stopped = true;
            } else {
                ++it;
            }
        }
        if (active_ && active_->clip.speaker_id == speaker_id) {
            destroy_active(enrolled_voice_drained() ? VoiceEnd::completed : VoiceEnd::interrupted);
            stopped = true;
        }
        return stopped;
    }

    void set_paused(bool paused, core::SnapshotClock::time_point now = core::SnapshotClock::now()) noexcept {
        std::scoped_lock lock{mutex_};
        if (terminal_ || paused_ == paused) return;
        if (paused) { dub_.clear(); filler_.clear(); }
        paused_ = paused;
        if (!active_) return;
        if (paused_) {
            if (active_->running) (void)active_->voice->Stop();
            active_->running = false;
            if (active_->clip.spatial) begin_spatial_wait(now);
        } else {
            // Resume belongs to pump, after current native speech ownership has been maintained.
            active_->scene_paused = true;
        }
        if (active_->awaiting_pose) active_->wait_sample = now;
    }

    // Apply barge-in immediately, including when a menu holds the last spatial mix.
    void set_duck(float factor) noexcept {
        std::scoped_lock lock{mutex_};
        factor = std::clamp(factor, 0.0F, 1.0F);
        if (terminal_ || factor == duck_) return;
        if (factor < 1.0F) { dub_.clear(); filler_.clear(); }
        duck_ = factor;
        if (active_) {
            const auto volume = active_->clip.spatial ? active_->spatial_volume : std::clamp(active_->clip.volume, 0.0F, 2.0F);
            (void)active_->voice->SetVolume(volume * duck_);
        }
        if (diary_voice_) {
            (void)diary_voice_->SetVolume(diary_volume_ * duck_);
        }
    }

    // True once after pump skipped a mouth-busy held clip, for the host's notification.
    [[nodiscard]] bool take_hold_skipped() noexcept {
        std::scoped_lock lock{mutex_};
        return std::exchange(hold_skipped_, false);
    }

    // True once after pump skipped a speech-locked clip (External API V4 SetLocked), for the host's notification.
    [[nodiscard]] bool take_lock_skipped() noexcept {
        std::scoped_lock lock{mutex_};
        return std::exchange(lock_skipped_, false);
    }

    [[nodiscard]] bool paused() const noexcept {
        std::scoped_lock lock{mutex_};
        return paused_;
    }

    [[nodiscard]] bool idle() const noexcept {
        std::scoped_lock lock{mutex_};
        return queued_.empty() && !active_ && !dub_.voice && !diary_playing_locked();
    }

    // The token of the current line once it has really started, zero before that and between lines.
    [[nodiscard]] std::uint64_t started_token() const noexcept {
        std::scoped_lock lock{mutex_};
        return active_ && active_->ever_started ? active_->playback_token : 0;
    }

    // Capture is performed by the host after this bounded queue inspection releases its lock.
    [[nodiscard]] presentation::DialogueCaptions::Caption validation_candidate(core::SnapshotClock::time_point now) const {
        std::unique_lock lock{mutex_,std::try_to_lock};
        if (!lock.owns_lock()) return {};
        const auto due = [now](const auto& value) {
            return value && value->admission && !value->cancellation.is_cancelled() &&
                !value->scene_rejected() && !value->scene_ready(now);
        };
        if (active_ && due(active_->clip.caption)) return active_->clip.caption;
        return !queued_.empty() && due(queued_.front().caption) ? queued_.front().caption : nullptr;
    }

    // Returns the current native voice envelope for game-thread facial animation.
    [[nodiscard]] std::optional<PlaybackFrame> active_frame() const noexcept {
        std::scoped_lock lock{mutex_};
        if (!active_ || !active_->running || paused_ || active_->scene_paused || terminal_ || active_->clip.cancellation.is_cancelled() || (active_->clip.caption &&
            !active_->clip.caption->scene_ready(core::SnapshotClock::now()))) return std::nullopt;
        XAUDIO2_VOICE_STATE state{};
        active_->voice->GetState(&state);
        const auto& signal = active_->signal;
        // A drained reply may still owe a terminal receipt. Return presentation to the audible parent.
        if (!state.BuffersQueued && active_->clip.timed_parent && active_->clip.timed_parent->prepare_rechat)
            return std::nullopt;
        const auto level = signal_level(signal, state.SamplesPlayed);
        MouthWeights mouth{};
        if (active_->clip.lip_animation && signal.sample_rate != 0) {
            mouth = active_->clip.lip_animation->sample(
                static_cast<double>(state.SamplesPlayed) / signal.sample_rate,
                static_cast<double>(signal.play_length) / signal.sample_rate, level);
        }
        return PlaybackFrame{active_->clip.generation, active_->clip.speaker_id, level, active_->clip.facing,
                             active_->clip.caption, mouth, active_->clip.utterance_id, active_->clip.cancellation,
                             active_->clip.speech_owner && active_->clip.speech_owner->object_speaker};
    }

    // No game objects leave the adapter. Capture the exact speaker after releasing this lock.
    [[nodiscard]] std::optional<ActiveSpatialRequest> active_spatial_request(std::uint64_t generation) const {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock() || !spatial_ready(generation)) return std::nullopt;
        return ActiveSpatialRequest{playback_session_, active_->playback_token,
                                    *active_->clip.speech_owner, *active_->clip.spatial};
    }

    // Missing/stale poses stop sample consumption. A fresh fenced pose owns initial Start and every resume.
    [[nodiscard]] bool set_spatial_mix(const ActiveSpatialRequest& request,
                                      const std::optional<SpatialMix>& mix, std::uint64_t generation,
                                      core::SnapshotClock::time_point now = core::SnapshotClock::now()) noexcept {
        try {
            std::unique_lock lock{mutex_, std::try_to_lock};
            if (!lock.owns_lock() || !spatial_ready(generation) ||
                request.playback_session != playback_session_ || request.playback_token != active_->playback_token ||
                !same_speech_owner(request.owner, *active_->clip.speech_owner) ||
                request.settings != *active_->clip.spatial || request.owner.cancellation.is_cancelled() ||
                (mix && !mix->valid())) return false;
            XAUDIO2_VOICE_STATE state{};
            active_->voice->GetState(&state, XAUDIO2_VOICE_NOSAMPLESPLAYED);
            if (state.BuffersQueued == 0) return false;
            if (active_->awaiting_pose && now >= active_->wait_sample &&
                active_->pose_wait_elapsed + (now - active_->wait_sample) >= std::chrono::seconds{2}) {
                (void)active_->voice->Stop();
                active_->running = false;
                active_->mix_failed = true;
                return false;
            }
            if (!mix) {
                if (active_->running && FAILED(active_->voice->Stop())) {
                    active_->running = false;
                    active_->mix_failed = true;
                    return false;
                }
                active_->running = false;
                begin_spatial_wait(now);
                return true;
            }
            // Pose acquisition may outlast the parent's audio. Recheck before the first real Start.
            if (!active_->ever_started && active_->clip.parent_receipt &&
                active_->clip.parent_receipt() != PlaybackHold::none) return false;
            auto next = *mix;
            if (active_->filter && active_->muffle != next.muffle) {
                const float step = std::max(0.0F, std::chrono::duration<float>(now - active_->filter_time).count()) / 0.08F;
                const float amount = active_->muffle + std::clamp(next.muffle - active_->muffle, -step, step);
                const float rate = static_cast<float>(active_->signal.sample_rate);
                const float cutoff = amount <= 0.5F ? std::lerp(rate / 6.0F, 2400.0F, amount * 2.0F)
                                                    : std::lerp(2400.0F, 650.0F, amount * 2.0F - 1.0F);
                // XAudio2 normalizes cutoff to 2 sin(pi f / rate), capped at the transparent setting.
                const float frequency = cutoff >= rate / 6.0F ? 1.0F : 2.0F * std::sin(3.14159265F * cutoff / rate);
                const XAUDIO2_FILTER_PARAMETERS filter{LowPassFilter, frequency, 1.0F};
                if (SUCCEEDED(active_->voice->SetFilterParameters(&filter))) active_->muffle = amount;
            }
            active_->filter_time = now;
            next.volume *= 1.0F - 0.292F * std::min(1.0F, 2.0F * active_->muffle);
            const auto matrix = point_source_matrix(active_->signal.channels, destination_channels_,
                                                    destination_channel_mask_, next.pan);
            if (!matrix || FAILED(active_->voice->SetOutputMatrix(mastering_, active_->signal.channels,
                    destination_channels_, matrix->data())) || FAILED(active_->voice->SetVolume(next.volume * duck_))) {
                (void)active_->voice->Stop();
                active_->running = false;
                active_->mix_failed = true; // pump retires ownership and enqueues truthful text fallback.
                return false;
            }
            active_->spatial_volume = next.volume;
            if (!active_->running) {
                if (active_->clip.cancellation.is_cancelled()) {
                    destroy_active();
                    return false;
                }
                if (FAILED(active_->voice->Start())) {
                    (void)active_->voice->Stop();
                    active_->mix_failed = true;
                    return false;
                }
                active_->running = true;
                active_->ever_started = true;
                if (active_->clip.caption) active_->clip.caption->mark_delivery(presentation::DialogueDelivery::playing);
            }
            active_->awaiting_pose = false;
            active_->pose_wait_elapsed = core::SnapshotClock::duration{};
            return true;
        } catch (...) {
            // An allocation/API exception must not leave a previous spatial mix consuming speech.
            try {
                std::scoped_lock lock{mutex_};
                if (active_ && request.playback_session == playback_session_ &&
                    request.playback_token == active_->playback_token && active_->clip.speech_owner &&
                    same_speech_owner(request.owner, *active_->clip.speech_owner)) {
                    (void)active_->voice->Stop();
                    active_->running = false;
                    active_->mix_failed = true;
                }
            } catch (...) {}
            return false;
        }
    }

private:
    void begin_spatial_wait(core::SnapshotClock::time_point now) noexcept {
        if (active_->awaiting_pose) return;
        active_->awaiting_pose = true;
        active_->pose_wait_elapsed = core::SnapshotClock::duration{};
        active_->wait_sample = now;
    }

    [[nodiscard]] bool spatial_ready(std::uint64_t generation) const noexcept {
        return active_ && !terminal_ && !paused_ && !active_->scene_paused && !active_->mix_failed && active_->clip.spatial &&
            active_->clip.speech_owner && npc_clip(active_->clip) && active_->clip.generation == generation &&
            !active_->clip.cancellation.is_cancelled() && !active_->clip.parent_lost() &&
            (!active_->clip.caption || active_->clip.caption->scene_ready(core::SnapshotClock::now()));
    }

    [[nodiscard]] static std::uint64_t next_playback_session() {
        static std::atomic<std::uint64_t> next{1};
        auto value = next.load(std::memory_order_relaxed);
        do {
            if (value == std::numeric_limits<std::uint64_t>::max())
                throw std::overflow_error{"audio playback session exhausted"};
        } while (!next.compare_exchange_weak(value, value + 1, std::memory_order_relaxed));
        return value;
    }
    [[nodiscard]] static bool npc_clip(const NativeClip& clip) noexcept {
        return clip.speaker_id != "narrator" && (!clip.speech_owner || clip.speech_owner->speaker.form_id != 0x14);
    }

    [[nodiscard]] static bool player_clip(const NativeClip& clip) noexcept {
        return clip.speaker_id == "player" || (clip.speech_owner && clip.speech_owner->speaker.form_id == 0x14);
    }

    [[nodiscard]] static bool same_clip(const NativeClip& left, const NativeClip& right) noexcept {
        return left.generation == right.generation && left.request_id == right.request_id &&
            left.turn_id == right.turn_id && left.utterance_id == right.utterance_id &&
            left.speaker_id == right.speaker_id && left.bytes == right.bytes && left.caption == right.caption;
    }
    enum class EngineState : unsigned char { idle, initializing, ready, failed };

    struct WaveView final {
        std::vector<std::byte> format;
        const std::byte* audio{};
        std::uint32_t audio_bytes{};
    };

    enum class SampleEncoding : unsigned char { unsupported, unsigned_pcm8, signed_pcm, ieee_float };

    struct WaveSignal final {
        const std::byte* data{};
        std::size_t data_offset{};
        std::uint32_t audio_bytes{};
        std::uint32_t sample_rate{};
        std::uint16_t channels{};
        std::uint16_t block_align{};
        std::uint16_t bits_per_sample{};
        SampleEncoding encoding{SampleEncoding::unsupported};
        std::uint32_t play_begin{};
        std::uint32_t play_length{};
    };

    struct Active final {
        NativeClip clip;
        IXAudio2SourceVoice* voice{};
        WaveSignal signal;
        bool scene_paused{};
        std::uint64_t playback_token{};
        bool running{}, ever_started{}, awaiting_pose{}, mix_failed{};
        core::SnapshotClock::time_point wait_sample{};
        core::SnapshotClock::duration pose_wait_elapsed{};
        bool reply_offered{};
        bool filter{};
        float muffle{}, spatial_volume{};
        core::SnapshotClock::time_point filter_time{};
    };

    // Owns COM and XAudio2 off the game thread. A valid opted-in dub pack can
    // warm the device at session creation. Otherwise the first queued clip starts it.
    void engine_loop() noexcept {
        const auto com_result = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
        const auto com_ready = SUCCEEDED(com_result);
        IXAudio2* engine{};
        IXAudio2MasteringVoice* mastering{};
        std::uint32_t destination_channels{};
        DWORD destination_channel_mask{};

        if (com_ready && SUCCEEDED(XAudio2Create(&engine)) && engine != nullptr &&
            SUCCEEDED(engine->CreateMasteringVoice(&mastering)) && mastering != nullptr) {
            XAUDIO2_VOICE_DETAILS details{};
            mastering->GetVoiceDetails(&details);
            destination_channels = details.InputChannels;
            (void)mastering->GetChannelMask(&destination_channel_mask);
        }

        if (engine == nullptr || mastering == nullptr || destination_channels == 0) {
            if (mastering != nullptr) mastering->DestroyVoice();
            if (engine != nullptr) engine->Release();
            if (com_ready) CoUninitialize();
            {
                std::scoped_lock lock{mutex_};
                engine_state_ = EngineState::failed;
            }
            engine_condition_.notify_all();
            return;
        }

        {
            std::unique_lock lock{mutex_};
            if (!terminal_) {
                engine_ = engine;
                mastering_ = mastering;
                if (FAILED(mastering_->SetVolume(game_gain_))) game_gain_ = 1.0F;
                destination_channels_ = destination_channels;
                destination_channel_mask_ = destination_channel_mask;
                engine_state_ = EngineState::ready;
                engine_condition_.notify_all();
                engine_condition_.wait(lock, [this] { return terminal_; });
                engine_ = nullptr;
                mastering_ = nullptr;
                destination_channels_ = 0;
                destination_channel_mask_ = 0;
            }
        }

        mastering->DestroyVoice();
        engine->Release();
        if (com_ready) CoUninitialize();
    }

    [[nodiscard]] static std::uint32_t u32(const std::byte* value) noexcept {
        return std::to_integer<std::uint32_t>(value[0]) |
               (std::to_integer<std::uint32_t>(value[1]) << 8U) |
               (std::to_integer<std::uint32_t>(value[2]) << 16U) |
               (std::to_integer<std::uint32_t>(value[3]) << 24U);
    }

    [[nodiscard]] static WaveView parse_wave(const std::vector<std::byte>& bytes) {
        const auto tag = [&](std::size_t offset, const char* expected) {
            return offset + 4 <= bytes.size() &&
                   std::equal(bytes.begin() + static_cast<std::ptrdiff_t>(offset),
                              bytes.begin() + static_cast<std::ptrdiff_t>(offset + 4),
                              reinterpret_cast<const std::byte*>(expected));
        };
        if (bytes.size() < 44 || !tag(0, "RIFF") || !tag(8, "WAVE"))
            throw std::invalid_argument{"TTS media is not RIFF/WAVE"};
        WaveView result;
        for (std::size_t offset = 12; offset + 8 <= bytes.size();) {
            const auto size = static_cast<std::size_t>(u32(bytes.data() + offset + 4));
            const auto start = offset + 8;
            if (size > bytes.size() - start) throw std::invalid_argument{"truncated WAVE chunk"};
            if (tag(offset, "fmt ")) {
                if (size < 16 || size > sizeof(WAVEFORMATEXTENSIBLE))
                    throw std::invalid_argument{"unsupported WAVE format chunk"};
                result.format.assign(bytes.begin() + static_cast<std::ptrdiff_t>(start),
                                     bytes.begin() + static_cast<std::ptrdiff_t>(start + size));
                if (result.format.size() == 16) {
                    result.format.resize(18);
                    result.format[16] = std::byte{0};
                    result.format[17] = std::byte{0};
                }
            } else if (tag(offset, "data")) {
                if (size == 0 || size > std::numeric_limits<std::uint32_t>::max())
                    throw std::invalid_argument{"invalid WAVE data chunk"};
                result.audio = bytes.data() + start;
                result.audio_bytes = static_cast<std::uint32_t>(size);
            }
            const auto padded = size + (size & 1U);
            if (padded > bytes.size() - start) break;
            offset = start + padded;
        }
        if (result.format.empty() || result.audio == nullptr)
            throw std::invalid_argument{"WAVE is missing format or audio data"};
        const auto* format = reinterpret_cast<const WAVEFORMATEX*>(result.format.data());
        if ((format->wFormatTag != WAVE_FORMAT_PCM && format->wFormatTag != WAVE_FORMAT_IEEE_FLOAT &&
             format->wFormatTag != WAVE_FORMAT_EXTENSIBLE) ||
            format->nChannels == 0 || format->nSamplesPerSec == 0 || format->nBlockAlign == 0 ||
            result.audio_bytes % format->nBlockAlign != 0) {
            throw std::invalid_argument{"unsupported WAVE encoding"};
        }
        return result;
    }

    [[nodiscard]] static float sample_value(const std::byte* sample,
                                            std::uint16_t bits,
                                            SampleEncoding encoding) noexcept {
        if (encoding == SampleEncoding::unsigned_pcm8 && bits == 8) {
            return (static_cast<float>(std::to_integer<unsigned char>(*sample)) - 128.0F) / 128.0F;
        }
        if (encoding == SampleEncoding::ieee_float && bits == 32) {
            float value{};
            std::memcpy(&value, sample, sizeof(value));
            return std::isfinite(value) ? std::clamp(value, -1.0F, 1.0F) : 0.0F;
        }
        if (encoding != SampleEncoding::signed_pcm) return 0.0F;
        if (bits == 16) {
            std::int16_t value{};
            std::memcpy(&value, sample, sizeof(value));
            return static_cast<float>(value) / 32768.0F;
        }
        if (bits == 24) {
            auto value = static_cast<std::int32_t>(std::to_integer<unsigned char>(sample[0])) |
                         (static_cast<std::int32_t>(std::to_integer<unsigned char>(sample[1])) << 8) |
                         (static_cast<std::int32_t>(std::to_integer<unsigned char>(sample[2])) << 16);
            if ((value & 0x00800000) != 0) value |= ~0x00FFFFFF;
            return static_cast<float>(value) / 8388608.0F;
        }
        if (bits == 32) {
            std::int32_t value{};
            std::memcpy(&value, sample, sizeof(value));
            return static_cast<float>(value) / 2147483648.0F;
        }
        return 0.0F;
    }

    [[nodiscard]] static float signal_level(const WaveSignal& signal,
                                            std::uint64_t samples_played) noexcept {
        if (signal.encoding == SampleEncoding::unsupported || signal.play_length == 0 ||
            signal.block_align == 0 || signal.sample_rate == 0) {
            return 0.0F;
        }
        if (samples_played >= signal.play_length) return 0.0F;
        const auto relative = samples_played;
        const auto frame = static_cast<std::uint64_t>(signal.play_begin) + relative;
        const auto available_frames = signal.audio_bytes / signal.block_align;
        if (frame >= available_frames) return 0.0F;
        const auto window = std::min<std::uint64_t>(signal.sample_rate / 50U,
                                                    signal.play_length - relative);
        const auto stride = std::max<std::uint64_t>(1, window / 64U);
        const auto bytes_per_sample = signal.bits_per_sample / 8U;
        if (window == 0 || bytes_per_sample == 0) return 0.0F;
        if (signal.channels == 0 || signal.channels > 8 ||
            signal.block_align < static_cast<std::uint32_t>(signal.channels) * bytes_per_sample) return 0.0F;
        if (signal.data == nullptr) return 0.0F;
        const auto* data = signal.data + signal.data_offset;
        double total{};
        std::size_t count{};
        for (std::uint64_t index = 0; index < window; index += stride) {
            const auto* sample = data + (frame + index) * signal.block_align;
            float peak{};
            for (std::uint16_t channel = 0; channel < signal.channels; ++channel) {
                const auto value = sample_value(sample + channel * bytes_per_sample, signal.bits_per_sample, signal.encoding);
                if (std::isfinite(value)) peak = std::max(peak, std::abs(value));
            }
            total += peak;
            ++count;
        }
        if (count == 0) return 0.0F;
        const auto average = static_cast<float>(total / static_cast<double>(count));
        return std::sqrt(std::clamp((average - 0.008F) * 5.0F, 0.0F, 1.0F));
    }

    // A cancelled submission skips playback without reporting a device failure to the pump.
    [[nodiscard]] bool start(NativeClip clip, core::SnapshotClock::time_point now) {
        if (clip.spatial && (!clip.spatial->valid() || !clip.speech_owner || !npc_clip(clip) ||
            clip.speech_owner->generation != clip.generation || clip.speech_owner->request_id != clip.request_id ||
            clip.speech_owner->turn_id != clip.turn_id || clip.speech_owner->utterance_id != clip.utterance_id))
            throw std::invalid_argument{"invalid spatial speech owner or settings"};
        if (next_playback_token_ == std::numeric_limits<std::uint64_t>::max())
            throw std::overflow_error{"audio playback token exhausted"};
        auto wave = parse_wave(*clip.bytes);
        auto* format = reinterpret_cast<const WAVEFORMATEX*>(wave.format.data());
        IXAudio2SourceVoice* voice{};
        // Optional filtering must never cost a line on devices that reject the flag.
        const bool filter = clip.spatial && muffle_ &&
            SUCCEEDED(engine_->CreateSourceVoice(&voice, format, XAUDIO2_VOICE_USEFILTER)) && voice;
        if (!filter && (FAILED(engine_->CreateSourceVoice(&voice, format)) || !voice))
            throw std::runtime_error{"XAudio2 source voice creation failed"};
        const auto destroy_voice = [](IXAudio2SourceVoice* owned) { if (owned) owned->DestroyVoice(); };
        std::unique_ptr<IXAudio2SourceVoice, decltype(destroy_voice)> voice_guard{voice, destroy_voice};
        // Spatial speech is submitted without Start until the host supplies current fenced poses.
        const auto volume = clip.spatial ? 0.0F : std::clamp(clip.volume, 0.0F, 2.0F) * duck_;
        const auto volume_result = voice->SetVolume(volume);
        if (clip.spatial && FAILED(volume_result))
            throw std::runtime_error{"spatial speech volume initialization failed"};
        if (clip.spatial) {
            const auto matrix = point_source_matrix(format->nChannels, destination_channels_, destination_channel_mask_, 0.0F);
            if (!matrix || FAILED(voice->SetOutputMatrix(mastering_, format->nChannels, destination_channels_, matrix->data())))
                throw std::runtime_error{"spatial speech channel layout is unsupported"};
        } else if (format->nChannels == 1 && destination_channels_ >= 2) {
            std::vector<float> matrix(destination_channels_, 0.0F);
            const auto pan = std::clamp(clip.pan, -1.0F, 1.0F);
            matrix[0] = std::sqrt((1.0F - pan) * 0.5F);
            matrix[1] = std::sqrt((1.0F + pan) * 0.5F);
            (void)voice->SetOutputMatrix(mastering_, 1, destination_channels_, matrix.data());
        }
        XAUDIO2_BUFFER buffer{};
        buffer.Flags = XAUDIO2_END_OF_STREAM;
        buffer.AudioBytes = wave.audio_bytes;
        buffer.pAudioData = reinterpret_cast<const BYTE*>(wave.audio);
        const auto total_samples = wave.audio_bytes / format->nBlockAlign;
        // Full-duration song playback never trims leading or trailing audio.
        const std::uint32_t effective_skip_begin_ms = clip.music_song ? 0U : clip.skip_begin_ms;
        const std::uint32_t effective_skip_end_ms = clip.music_song ? 0U : clip.skip_end_ms;
        const auto begin_samples = std::min<std::uint64_t>(
            total_samples,
            static_cast<std::uint64_t>(format->nSamplesPerSec) * effective_skip_begin_ms / 1000ULL);
        const auto end_samples = std::min<std::uint64_t>(
            total_samples - begin_samples,
            static_cast<std::uint64_t>(format->nSamplesPerSec) * effective_skip_end_ms / 1000ULL);
        if (begin_samples + end_samples >= total_samples) {
            throw std::invalid_argument{"configured TTS clip trim removes all audio"};
        }
        buffer.PlayBegin = static_cast<UINT32>(begin_samples);
        buffer.PlayLength = static_cast<UINT32>(total_samples - begin_samples - end_samples);
        WaveSignal signal;
        signal.data = clip.bytes->data();
        signal.data_offset = static_cast<std::size_t>(wave.audio - clip.bytes->data());
        signal.audio_bytes = wave.audio_bytes;
        signal.sample_rate = format->nSamplesPerSec;
        signal.channels = format->nChannels;
        signal.block_align = format->nBlockAlign;
        signal.bits_per_sample = format->wBitsPerSample;
        signal.play_begin = buffer.PlayBegin;
        signal.play_length = buffer.PlayLength;
        if (format->wFormatTag == WAVE_FORMAT_PCM) {
            signal.encoding = format->wBitsPerSample == 8 ? SampleEncoding::unsigned_pcm8
                                                          : SampleEncoding::signed_pcm;
        } else if (format->wFormatTag == WAVE_FORMAT_IEEE_FLOAT) {
            signal.encoding = SampleEncoding::ieee_float;
        } else if (format->wFormatTag == WAVE_FORMAT_EXTENSIBLE &&
                   wave.format.size() >= sizeof(WAVEFORMATEXTENSIBLE)) {
            const auto* extensible = reinterpret_cast<const WAVEFORMATEXTENSIBLE*>(wave.format.data());
            signal.encoding = extensible->SubFormat.Data1 == WAVE_FORMAT_IEEE_FLOAT
                                  ? SampleEncoding::ieee_float
                                  : extensible->SubFormat.Data1 == WAVE_FORMAT_PCM
                                        ? (format->wBitsPerSample == 8 ? SampleEncoding::unsigned_pcm8
                                                                       : SampleEncoding::signed_pcm)
                                        : SampleEncoding::unsupported;
        }
        auto active = std::make_unique<Active>(Active{std::move(clip), voice, signal, false, ++next_playback_token_});
        const auto submitted = voice->SubmitSourceBuffer(&buffer);
        if (active->clip.cancellation.is_cancelled()) {
            if (active->clip.caption) active->clip.caption->mark_delivery(presentation::DialogueDelivery::discarded);
            return false;
        }
        if (FAILED(submitted))
            throw std::runtime_error{"XAudio2 playback submit failed"};
        if (!active->clip.spatial && FAILED(voice->Start()))
            throw std::runtime_error{"XAudio2 playback start failed"};
        active->filter = filter;
        active->filter_time = now - std::chrono::milliseconds{80}; // Set the initial filter before Start.
        active->running = !active->clip.spatial;
        active->ever_started = active->running;
        active->awaiting_pose = active->clip.spatial.has_value();
        active->wait_sample = now;
        active_ = std::move(active);
        (void)voice_guard.release();
        if (active_->running && active_->clip.caption)
            active_->clip.caption->mark_delivery(presentation::DialogueDelivery::playing);
        return true;
    }

    enum class VoiceEnd { discarded, completed, interrupted };

    // A replacement turn can arrive after the last buffer drains but before the next pump.
    [[nodiscard]] bool started_enrolled_voice() const noexcept {
        if (!active_ || !active_->ever_started || !active_->clip.caption) return false;
        const auto& clip = active_->clip;
        return clip.caption->prepare_rechat || (clip.timed_parent && clip.timed_parent->prepare_rechat);
    }

    [[nodiscard]] bool enrolled_voice_drained() const noexcept {
        if (!started_enrolled_voice()) return false;
        XAUDIO2_VOICE_STATE state{};
        active_->voice->GetState(&state, XAUDIO2_VOICE_NOSAMPLESPLAYED);
        return !state.BuffersQueued;
    }

    void destroy_active(VoiceEnd end = VoiceEnd::discarded, bool ordered_halt = false) noexcept {
        if (!active_) return;
        const auto& clip = active_->clip;
        if ((end == VoiceEnd::completed || ordered_halt) && clip.caption && clip.timed_parent && clip.timed_parent->prepare_rechat)
            clip.timed_parent->finish_reply(clip.caption, end == VoiceEnd::interrupted);
        else if (clip.caption) clip.caption->mark_delivery(
            end == VoiceEnd::completed ? presentation::DialogueDelivery::spoken : presentation::DialogueDelivery::discarded,
            end == VoiceEnd::interrupted);
        (void)active_->voice->Stop();
        (void)active_->voice->FlushSourceBuffers();
        active_->voice->DestroyVoice();
        active_.reset();
    }

    [[nodiscard]] bool diary_playing_locked() const noexcept {
        if (!diary_voice_ || terminal_) return false;
        XAUDIO2_VOICE_STATE state{};
        diary_voice_->GetState(&state, XAUDIO2_VOICE_NOSAMPLESPLAYED);
        return state.BuffersQueued > 0;
    }

    void destroy_diary_locked() noexcept {
        if (!diary_voice_) return;
        (void)diary_voice_->Stop();
        (void)diary_voice_->FlushSourceBuffers();
        diary_voice_->DestroyVoice();
        diary_voice_ = nullptr;
        diary_bytes_.reset();
        diary_volume_ = 1.0F;
    }

    std::size_t capacity_{};
    IXAudio2* engine_{};
    IXAudio2MasteringVoice* mastering_{};
    std::uint32_t destination_channels_{};
    std::uint32_t destination_channel_mask_{};
    const std::uint64_t playback_session_{next_playback_session()};
    std::uint64_t next_playback_token_{};
    mutable std::mutex mutex_;
    std::condition_variable engine_condition_;
    std::thread engine_thread_;
    // The session coordinator can warm the same engine before the first authored response.
    void start_engine_locked() noexcept {
        engine_state_ = EngineState::initializing;
        try {
            engine_thread_ = std::thread{[this] { engine_loop(); }};
        } catch (...) {
            engine_state_ = EngineState::failed;
            queued_.clear();
        }
    }
    FillerVoice filler_;
    FillerVoice dub_;
    IXAudio2SourceVoice* diary_voice_{};
    std::shared_ptr<const std::vector<std::byte>> diary_bytes_;
    float diary_volume_{1.0F};
    std::deque<NativeClip> queued_;
    std::unique_ptr<Active> active_;
    EngineState engine_state_{EngineState::idle};
    bool engine_failure_reported_{};
    bool paused_{};
    bool hold_skipped_{};
    bool lock_skipped_{};
    bool menu_open_{}, muffle_{};
    float game_gain_{1.0F};
    float duck_{1.0F};
    bool terminal_{};
    bool borrowed_{};
    SpeechLease speech_lease_; // Game-thread only; never observed by speech/engine workers.
    bool ownership_retired_{}; // Game-thread retirement is idempotent, including discard replays.
};

}  // namespace synth::audio
