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
              runtime::IFalloutRuntime& runtime, const DialogueCaptions::Caption& accent = {},
              std::uint32_t expression_hold_seconds = 0, const DialogueCaptions::Caption& active_caption = {}) {
        const auto gain = static_cast<float>(std::clamp(intensity, 0.0, 3.0));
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
            if (accent->expression && accent->expression->speaker_form_id == accent->gesture->speaker_form_id) {
                apply_expression(speech.mouth, accent->expression->emotion, accent->expression->strength);
                note_expression(accent->generation, accent->gesture->speaker_form_id, speech.utterance_id,
                                *accent->expression, accent->cancellation);
            } else {
                held_.reset();
            }
            for (auto& weight : speech.mouth) weight = std::clamp(weight * gain, 0.0F, 1.0F);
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
            if (pump_held_expression(resolution, gain, now, runtime, expression_hold_seconds)) return;
            reset(runtime, false);
            return;
        }
        if (now < next_update_ && utterance_ == frame->utterance_id) return;
        runtime::RuntimeSpeechFrame speech{frame->generation, *actor_id, frame->utterance_id, frame->cancellation};
        speech.mouth = frame->mouth;
        const auto& caption = frame->caption ? frame->caption : active_caption;
        if (accent && frame->caption == accent && accent->gesture && accent->generation == frame->generation &&
            accent->gesture->speaker_form_id == *actor_id && accent->cancellation.same_owner(frame->cancellation) &&
            accent->scene_ready(now) && accent->delivery->load(std::memory_order_acquire) == DialogueDelivery::playing)
            apply_accent(speech.mouth, accent->gesture->cue);
        if (caption && caption->expression && caption->generation == frame->generation &&
            caption->expression->speaker_form_id == *actor_id && caption->cancellation.same_owner(frame->cancellation)) {
            apply_expression(speech.mouth, caption->expression->emotion, caption->expression->strength);
            note_expression(frame->generation, *actor_id, frame->utterance_id, *caption->expression, frame->cancellation);
        } else {
            // A new line without a resolved expression (or for another speaker) drops any earlier held expression.
            held_.reset();
        }
        for (auto& weight : speech.mouth) weight = std::clamp(weight * gain, 0.0F, 1.0F);
        runtime.animate_speech(speech);
        utterance_ = frame->utterance_id;
        next_update_ = now + audio::speech_animation_interval(resolution);
    }

    void reset(runtime::IFalloutRuntime& runtime, bool discard = true) {
        reading_.reset();
        shapes_.reset();
        held_.reset();
        runtime.animate_speech(std::nullopt, discard);
        utterance_.clear();
        next_update_ = {};
    }

private:
    struct HeldExpression final {
        std::uint64_t generation{};
        std::uint32_t actor_id{};
        std::string utterance_id;
        std::string emotion;
        float strength{0.9F};
        bool clear_on_end{};
        core::CancellationToken cancellation;
        Clock::time_point hold_until{};
    };

    void note_expression(std::uint64_t generation, std::uint32_t actor_id, const std::string& utterance_id,
                         const DialogueCaption::Expression& expression, const core::CancellationToken& cancellation) {
        if (!expression.clear_on_end || expression.emotion.empty() || expression.emotion == "neutral") {
            held_.reset();
            return;
        }
        held_ = HeldExpression{generation, actor_id, utterance_id, expression.emotion,
                               std::clamp(expression.strength, 0.0F, 1.0F), true, cancellation, Clock::time_point{}};
    }

    // Hold the resolved expression briefly after the line ends (Mouth closed, gentle lower-face bias),
    // fading smoothly over the final 500 ms before releasing so the face closes cleanly.
    [[nodiscard]] bool pump_held_expression(std::uint32_t resolution, float gain, Clock::time_point now,
                                            runtime::IFalloutRuntime& runtime, std::uint32_t hold_seconds) {
        if (!held_ || !held_->clear_on_end || hold_seconds == 0 || gain <= 0.0F ||
            held_->generation != runtime.generation().value() || held_->cancellation.is_cancelled()) {
            held_.reset();
            return false;
        }
        if (held_->hold_until == Clock::time_point{}) {
            held_->hold_until = now + std::chrono::seconds{std::min<std::uint32_t>(hold_seconds, 60U)};
        }
        if (now >= held_->hold_until) {
            held_.reset();
            return false;
        }
        const auto hold_utterance = "hold/" + held_->utterance_id;
        if (now < next_update_ && utterance_ == hold_utterance) return true;
        const auto remaining_ms = std::chrono::duration<float, std::milli>(held_->hold_until - now).count();
        const float fade = remaining_ms < 500.0F ? std::clamp(remaining_ms / 500.0F, 0.0F, 1.0F) : 1.0F;
        runtime::RuntimeSpeechFrame speech{held_->generation, held_->actor_id, hold_utterance, held_->cancellation};
        apply_expression(speech.mouth, held_->emotion, held_->strength * fade);
        for (auto& weight : speech.mouth) weight = std::clamp(weight * gain, 0.0F, 1.0F);
        runtime.animate_speech(speech);
        utterance_ = hold_utterance;
        next_update_ = now + audio::speech_animation_interval(resolution);
        return true;
    }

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

    // Map server-resolved canonical emotions onto SYNTH's verified Fallout 4 lower-face speech channels,
    // scaled by server strength (0..1). Unknown/neutral emotions leave the mouth untouched.
    static void apply_expression(audio::MouthWeights& mouth, std::string_view emotion, float strength) noexcept {
        const float s = std::clamp(strength, 0.0F, 1.0F);
        if (s <= 0.0F || emotion.empty() || emotion == "neutral") return;
        const auto raise = [&](audio::MouthShape shape, float floor) {
            auto& weight = mouth[static_cast<std::size_t>(shape) - 1];
            weight = std::max(weight, floor * s);
        };
        if (emotion == "happy") raise(audio::MouthShape::wide, 0.28F);
        else if (emotion == "angry") { raise(audio::MouthShape::closed, 0.20F); raise(audio::MouthShape::teeth, 0.14F); }
        else if (emotion == "sad") raise(audio::MouthShape::closed, 0.18F);
        else if (emotion == "surprised") { raise(audio::MouthShape::open, 0.22F); raise(audio::MouthShape::round, 0.18F); }
        else if (emotion == "fearful") { raise(audio::MouthShape::open, 0.14F); raise(audio::MouthShape::wide, 0.14F); }
        else if (emotion == "disgusted") { raise(audio::MouthShape::teeth, 0.18F); raise(audio::MouthShape::closed, 0.12F); }
        else if (emotion == "puzzled") raise(audio::MouthShape::round, 0.16F);
    }

    std::weak_ptr<const DialogueCaption> reading_;
    std::optional<audio::SpeechAnimation> shapes_;
    std::optional<HeldExpression> held_;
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
