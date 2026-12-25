// Open mic rules in force now: SYNTH.ini, the in-game menu and SYNTH_custom.ini decide them unless Settings >
// Conversations on the web sets one. Plain data only; the caller samples the microphone and starts turns.
// Open microphone guard rules: per-minute limit, NPC_TAIL echo guard, and loudness speech mode.

#pragma once

#include <array>
#include <chrono>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <cstring>
#include <optional>
#include <span>
#include <string_view>

namespace synth {

    // The defaults behave as SYNTH does without the web settings.
    struct OpenMicRules {
        // NPC audio counts as playing for this long after its line stops (room echo / speaker latency).
        static constexpr std::chrono::milliseconds NPC_TAIL{300};
        // Loudness speech mode: +-8 dB relative to calibrated speaking level classifies whisper / shout.
        static constexpr float LOUDNESS_STEP_DB = 8.0F;
        static constexpr float SILENCE_DBFS = -120.0F;

        bool                      enabled = false;
        bool                      ignoreWhileNpcSpeaks = false;
        bool                      pauseInCombat = false;
        bool                      loudnessSpeechMode = false;
        std::optional<float>      speechLevelDbfs{};
        double                    endDelaySeconds = 1.0;
        std::chrono::milliseconds shortestSpeech{0};
        std::chrono::milliseconds npcTail{NPC_TAIL};
        std::uint32_t             sensitivity = 1000;
        std::uint32_t             perMinute = 0;

        // Classifies one utterance's RMS dBFS relative to the calibrated normal speaking level.
        // Returns "WHISPER", "SHOUT", or "" (keep current speech mode).
        [[nodiscard]] static std::string_view classifyLoudnessSpeechMode(
            float argSpeechDbfs, std::optional<float> argCalibratedSpeechDbfs, bool argEnabled) noexcept {
            if (!argEnabled || !argCalibratedSpeechDbfs ||
                !std::isfinite(argSpeechDbfs) || !std::isfinite(*argCalibratedSpeechDbfs)) {
                return {};
            }
            if (argSpeechDbfs <= *argCalibratedSpeechDbfs - LOUDNESS_STEP_DB) return "WHISPER";
            if (argSpeechDbfs >= *argCalibratedSpeechDbfs + LOUDNESS_STEP_DB) return "SHOUT";
            return {};
        }

        // Computes RMS level in dBFS for a canonical 16-bit PCM WAV buffer (44-byte header).
        [[nodiscard]] static float waveRmsDbfs(std::span<const std::byte> argWave) noexcept {
            if (argWave.size() <= 44U) return SILENCE_DBFS;
            const std::size_t sampleCount = (argWave.size() - 44U) / sizeof(std::int16_t);
            if (sampleCount == 0) return SILENCE_DBFS;
            double sumSquares = 0.0;
            for (std::size_t i = 0; i < sampleCount; ++i) {
                std::int16_t sample{};
                std::memcpy(&sample, argWave.data() + 44U + i * sizeof(std::int16_t), sizeof(sample));
                const double normalized = static_cast<double>(sample) / 32768.0;
                sumSquares += normalized * normalized;
            }
            const double rms = std::sqrt(sumSquares / static_cast<double>(sampleCount));
            if (!(rms > 0.0) || !std::isfinite(rms)) return SILENCE_DBFS;
            const double dbfs = 20.0 * std::log10(rms);
            return static_cast<float>(dbfs < SILENCE_DBFS ? SILENCE_DBFS : (dbfs > 0.0 ? 0.0 : dbfs));
        }
    };

    // Counts the open mic lines started in the last minute. Game thread only.
    class OpenMicLimit {
    public:
        using Clock = std::chrono::steady_clock;

        enum class Answer { ALLOWED, REFUSED_FIRST, REFUSED };

        static constexpr std::size_t MOST = 60;

        // Asks to start one line now; zero is no limit. REFUSED_FIRST is the refusal worth telling the player about.
        [[nodiscard]] Answer take(Clock::time_point argNow, std::uint32_t argPerMinute) noexcept;

    private:
        std::array<Clock::time_point, MOST> starts{};
        std::size_t                         next = 0;
        bool                                told = false;
    };

}
