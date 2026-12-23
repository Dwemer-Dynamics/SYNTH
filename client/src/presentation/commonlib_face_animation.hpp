#pragma once

#include "audio/native_playback.hpp"
#include "fallout/fallout_runtime.hpp"

#include <algorithm>
#include <charconv>
#include <chrono>
#include <optional>
#include <string_view>

namespace synth::presentation {

// Compatibility facade: all native face access is now behind IFalloutRuntime.
class CommonlibFaceAnimation final {
public:
    using Clock = std::chrono::steady_clock;

    void pump(const std::optional<audio::PlaybackFrame>& frame,
              std::uint32_t resolution, double intensity, Clock::time_point now,
              runtime::IFalloutRuntime& runtime, const DialogueCaptions::Caption& accent = {}) {
        // A fallback caption may animate, but it never creates playback or changes a receipt.
        if (!frame && accent && intensity > 0 && accent->generation == runtime.generation().value() &&
            accent->gesture && !accent->cancellation.is_cancelled() && accent->scene_ready(now) &&
            accent->delivery->load(std::memory_order_acquire) == DialogueDelivery::reading) {
            if (reading_.lock() != accent) {
                shapes_.emplace(accent->text);
                reading_ = accent;
            }
            runtime::RuntimeSpeechFrame speech{accent->generation, accent->gesture->speaker_form_id,
                "reading/" + accent->request_id + "/" + accent->line_id, accent->cancellation};
            speech.mouth = shapes_->sample(accent->reading_fraction, 1.0, 0.48F);
            apply_accent(speech.mouth, accent->gesture->cue);
            for (auto& weight : speech.mouth)
                weight = std::clamp(weight * static_cast<float>(std::clamp(intensity, 0.0, 3.0)), 0.0F, 1.0F);
            runtime.animate_speech(speech);
            utterance_.clear();
            next_update_ = {};
            return;
        }
        reading_.reset();
        shapes_.reset();
        const auto actor_id = frame ? parse_form_id(frame->speaker_id) : std::nullopt;
        if (frame && frame->generation != runtime.generation().value()) return;
        if (!frame || !actor_id || frame->object_speaker ||
            frame->cancellation.is_cancelled() || intensity <= 0) {
            reset(runtime, false);
            return;
        }
        if (now < next_update_ && utterance_ == frame->utterance_id) return;
        runtime::RuntimeSpeechFrame speech{frame->generation, *actor_id, frame->utterance_id, frame->cancellation};
        const auto gain = static_cast<float>(std::clamp(intensity, 0.0, 3.0));
        speech.mouth = frame->mouth;
        if (accent && frame->caption == accent && accent->gesture && accent->generation == frame->generation &&
            accent->gesture->speaker_form_id == *actor_id && accent->cancellation.same_owner(frame->cancellation) &&
            accent->scene_ready(now) && accent->delivery->load(std::memory_order_acquire) == DialogueDelivery::playing)
            apply_accent(speech.mouth, accent->gesture->cue);
        for (auto& weight : speech.mouth) weight = std::clamp(weight * gain, 0.0F, 1.0F);
        runtime.animate_speech(speech);
        utterance_ = frame->utterance_id;
        next_update_ = now + audio::speech_animation_interval(resolution);
    }

    void reset(runtime::IFalloutRuntime& runtime, bool discard = true) {
        reading_.reset();
        shapes_.reset();
        runtime.animate_speech(std::nullopt, discard);
        utterance_.clear();
        next_update_ = {};
    }

private:
    // Bias only the existing speech shapes. Native emotion, brows and eyes remain entirely engine-owned.
    static void apply_accent(audio::MouthWeights& mouth, std::string_view cue) noexcept {
        const auto raise = [&](audio::MouthShape shape, float floor) {
            auto& weight = mouth[static_cast<std::size_t>(shape) - 1];
            weight = std::max(weight, floor);
        };
        if (cue == "laugh" || cue == "applause") raise(audio::MouthShape::wide, 0.26F);
        else if (cue == "positive_response" || cue == "salute") raise(audio::MouthShape::wide, 0.14F);
        else if (cue == "negative_response" || cue == "point_far") raise(audio::MouthShape::closed, 0.16F);
        else if (cue == "hand_on_chin" || cue == "shrug") raise(audio::MouthShape::round, 0.12F);
    }

    std::weak_ptr<const DialogueCaption> reading_;
    std::optional<audio::SpeechAnimation> shapes_;
    [[nodiscard]] static std::optional<std::uint32_t> parse_form_id(std::string_view value) noexcept {
        if (value.starts_with("0x") || value.starts_with("0X")) value.remove_prefix(2);
        if (value.empty() || value.size() > 8) return std::nullopt;
        std::uint32_t id{};
        const auto [end, error] = std::from_chars(value.data(), value.data() + value.size(), id, 16);
        if (error != std::errc{} || end != value.data() + value.size() || id == 0) return std::nullopt;
        return id;
    }

    std::string utterance_;
    Clock::time_point next_update_{};
};

} // namespace synth::presentation
