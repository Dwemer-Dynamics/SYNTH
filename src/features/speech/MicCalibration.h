// Open mic calibration: measures the room and the player's speaking level from microphone peaks and
// turns them into an open mic sensitivity. Plain data only; the caller owns the microphone, the
// notices and saving the result. Ported from CHIM_4's open mic calibration (quiet part, then a
// speaking part, the first half second of each ignored).

#pragma once

#include <chrono>
#include <cstdint>
#include <optional>
#include <vector>

namespace synth {

    class MicCalibration {
    public:
        using Clock = std::chrono::steady_clock;

        static constexpr auto QUIET_TIME = std::chrono::seconds(3);
        static constexpr auto SPEAK_TIME = std::chrono::seconds(4);
        // The start of each part is not measured, so the prompt and a key click do not count.
        static constexpr auto SETTLE_TIME = std::chrono::milliseconds(500);
        // The voice must be at least twice the room peak (6 dB) for a result to be saved.
        static constexpr double MIN_VOICE_TO_ROOM = 2.0;
        // The open mic sensitivity range, [OpenMic] Sensitivity.
        static constexpr std::uint32_t MIN_SENSITIVITY = 100;
        static constexpr std::uint32_t MAX_SENSITIVITY = 10000;

        enum class Phase { IDLE, QUIET, SPEAK, DONE, FAILED };

        // What one feed() call asks the caller to do.
        enum class Step { NONE, SPEAK_NOW, FINISHED, FAILED };

        // Starts a new calibration at argNow, forgetting any earlier one. The caller tells the player
        // to stay quiet.
        void start(Clock::time_point argNow);

        // Stops a calibration in progress without a result.
        void cancel() noexcept;

        // Adds one microphone peak (0 to 32768) sampled at argNow. Returns SPEAK_NOW once when the quiet
        // part ends, then FINISHED or FAILED once when the speaking part ends.
        [[nodiscard]] Step feed(Clock::time_point argNow, std::uint32_t argPeak);

        // Where the calibration is; active() is true while it still needs peaks.
        [[nodiscard]] Phase phase() const noexcept { return currentPhase; }
        [[nodiscard]] bool active() const noexcept { return currentPhase == Phase::QUIET || currentPhase == Phase::SPEAK; }

        // The sensitivity to save after FINISHED: the geometric middle of the room and voice peaks,
        // rounded to the settings step of 100.
        [[nodiscard]] std::optional<std::uint32_t> sensitivity() const noexcept { return result; }

        // Measured levels, for the log. Zero until measured.
        [[nodiscard]] double roomPeak() const noexcept { return room; }
        [[nodiscard]] double voicePeak() const noexcept { return voice; }

    private:
        // Ends the speaking part: computes the levels and the result.
        [[nodiscard]] Step finish();

        Phase                         currentPhase = Phase::IDLE;
        Clock::time_point             partStart{};
        std::vector<std::uint32_t>    quietPeaks;
        std::vector<std::uint32_t>    speakPeaks;
        double                        room = 0;
        double                        voice = 0;
        std::optional<std::uint32_t>  result;
    };

}
