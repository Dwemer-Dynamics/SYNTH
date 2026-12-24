#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>
#include <thread>
#include <vector>

namespace synth::diary {

// Flat-only background diary audio playback controller (#712).
// Fetches bounded WAV chunks (part 0..31, <= 8 MiB each, 60 s timeout) from POST /api/v1/diary/audio
// and plays them sequentially through the dedicated centered diary XAudio2 voice without touching
// NPC dialogue queues. Cancels immediately on Stop, panel close, page/book switch, or game load.
class DiaryAudioPlayer final {
public:
    static constexpr std::uint32_t max_parts = 32;
    static constexpr std::size_t max_wav_bytes = 8U * 1024U * 1024U;
    static constexpr std::uint32_t request_timeout_ms = 60'000U;
    static constexpr std::uint32_t poll_interval_ms = 20U;

    struct PlayRequest final {
        std::uint64_t generation{};
        std::uint64_t opening{};
        std::uint64_t request{};
        std::string playthrough_id;
        std::string session_id;
        std::string author_kind;  // "npc" or "narrator"
        std::uint64_t character_id{};
        std::string definition_id;
        std::uint64_t entry_id{};
    };

    struct FetchResult final {
        bool ok{};
        int http_status{};
        std::string error_code;
        std::string content_type;
        bool has_more{};
        std::vector<std::byte> wav_bytes;
    };

    struct StatusUpdate final {
        std::uint64_t generation{};
        std::uint64_t opening{};
        std::uint64_t request{};
        std::uint64_t entry_id{};
        std::string state;    // "loading", "playing", "busy", "ready", "error"
        std::string message;
    };

    using FetchFn = std::function<FetchResult(const PlayRequest&, std::uint32_t part, std::stop_token)>;
    using PlayWavFn = std::function<bool(std::shared_ptr<const std::vector<std::byte>>)>;
    using IsPlayingFn = std::function<bool()>;
    using StopWavFn = std::function<void()>;

    struct Callbacks final {
        FetchFn fetch;
        PlayWavFn play_wav;
        IsPlayingFn is_playing;
        StopWavFn stop_wav;
    };

    explicit DiaryAudioPlayer(Callbacks callbacks);
    ~DiaryAudioPlayer();

    DiaryAudioPlayer(const DiaryAudioPlayer&) = delete;
    DiaryAudioPlayer& operator=(const DiaryAudioPlayer&) = delete;

    // Encodes the bounded POST /api/v1/diary/audio JSON body for one part (0..31).
    [[nodiscard]] static std::string encode_request_body(const PlayRequest& request, std::uint32_t part);

    // Validates that a Content-Type header designates audio/wav (optional parameters permitted).
    [[nodiscard]] static bool is_wav_content_type(std::string_view content_type) noexcept;

    // Cancels any running playback and starts a fresh worker for `request`.
    [[nodiscard]] bool play(PlayRequest request);

    // Immediately signals cancellation, stops the diary voice, and retires the worker.
    void stop() noexcept;

    [[nodiscard]] bool active() const noexcept;

    // Game thread: drains the newest status update published by the worker, if any.
    [[nodiscard]] std::optional<StatusUpdate> poll_status();

private:
    void run(PlayRequest request, std::stop_token stop_token);
    void publish_status(const PlayRequest& request, std::string state, std::string message);

    Callbacks callbacks_;
    mutable std::mutex lifecycle_mutex_;
    std::stop_source stop_source_{std::nostopstate};
    std::thread worker_;
    std::atomic_bool active_{false};

    mutable std::mutex status_mutex_;
    std::optional<StatusUpdate> latest_status_;
};

}  // namespace synth::diary

#endif
