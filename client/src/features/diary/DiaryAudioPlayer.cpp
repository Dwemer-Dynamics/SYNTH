#include "features/diary/DiaryAudioPlayer.h"

#if !defined(SYNTH_WITH_F4SEVR)

#include "protocol/json.hpp"

#include <algorithm>
#include <cctype>
#include <chrono>
#include <stdexcept>
#include <utility>

namespace synth::diary {
namespace {

[[nodiscard]] std::string map_error_message(int http_status, std::string_view code, std::string& out_state) {
    if (http_status == 429 || code == "voice_busy") {
        out_state = "busy";
        return "Voice service is busy. Try again.";
    }
    out_state = "error";
    if (http_status == 422 || code == "voice_unavailable" || code == "voice_not_spoken") {
        return "Voice unavailable for this diary author.";
    }
    if (http_status == 404 || code == "entry_unavailable") {
        return "Diary entry is no longer available.";
    }
    if (http_status == 409 || code == "no_loaded_game") {
        return "No active loaded game.";
    }
    return "Could not play diary audio.";
}

}  // namespace

DiaryAudioPlayer::DiaryAudioPlayer(Callbacks callbacks) : callbacks_{std::move(callbacks)} {
    if (!callbacks_.fetch || !callbacks_.play_wav || !callbacks_.is_playing || !callbacks_.stop_wav) {
        throw std::invalid_argument{"DiaryAudioPlayer requires fetch, play_wav, is_playing and stop_wav callbacks"};
    }
}

DiaryAudioPlayer::~DiaryAudioPlayer() {
    stop();
}

std::string DiaryAudioPlayer::encode_request_body(const PlayRequest& request, std::uint32_t part) {
    if (part >= max_parts || request.playthrough_id.empty() || request.session_id.empty() ||
        request.entry_id == 0 || (request.author_kind != "npc" && request.author_kind != "narrator")) {
        throw std::invalid_argument{"invalid diary audio request"};
    }
    json::Value::Object body{
        {"playthrough_id", request.playthrough_id},
        {"session_id", request.session_id},
        {"author_kind", request.author_kind},
        {"entry_id", request.entry_id},
        {"part", static_cast<std::uint64_t>(part)},
    };
    if (request.author_kind == "npc") {
        if (request.character_id == 0) {
            throw std::invalid_argument{"npc diary audio request requires character_id"};
        }
        body.emplace_back("character_id", request.character_id);
    } else {
        if (request.definition_id.empty()) {
            throw std::invalid_argument{"narrator diary audio request requires definition_id"};
        }
        body.emplace_back("definition_id", request.definition_id);
    }
    return json::write(std::move(body));
}

bool DiaryAudioPlayer::is_wav_content_type(std::string_view content_type) noexcept {
    while (!content_type.empty() && std::isspace(static_cast<unsigned char>(content_type.front()))) {
        content_type.remove_prefix(1);
    }
    const auto semi = content_type.find(';');
    if (semi != std::string_view::npos) {
        content_type = content_type.substr(0, semi);
    }
    while (!content_type.empty() && std::isspace(static_cast<unsigned char>(content_type.back()))) {
        content_type.remove_suffix(1);
    }
    constexpr std::string_view expected{"audio/wav"};
    if (content_type.size() != expected.size()) return false;
    for (std::size_t i = 0; i < expected.size(); ++i) {
        if (std::tolower(static_cast<unsigned char>(content_type[i])) != expected[i]) return false;
    }
    return true;
}

bool DiaryAudioPlayer::play(PlayRequest request) {
    if (request.entry_id == 0 || request.playthrough_id.empty() || request.session_id.empty() ||
        (request.author_kind != "npc" && request.author_kind != "narrator") ||
        (request.author_kind == "npc" && request.character_id == 0) ||
        (request.author_kind == "narrator" && request.definition_id.empty())) {
        return false;
    }
    stop();
    std::scoped_lock lock{lifecycle_mutex_};
    stop_source_ = std::stop_source{};
    auto token = stop_source_.get_token();
    active_.store(true, std::memory_order_release);
    publish_status(request, "loading", "Preparing audio...");
    try {
        worker_ = std::thread([this, req = std::move(request), tok = std::move(token)]() mutable {
            run(std::move(req), std::move(tok));
        });
        return true;
    } catch (...) {
        active_.store(false, std::memory_order_release);
        return false;
    }
}

void DiaryAudioPlayer::stop() noexcept {
    std::thread joining;
    {
        std::scoped_lock lock{lifecycle_mutex_};
        if (stop_source_.stop_possible()) {
            (void)stop_source_.request_stop();
        }
        try {
            callbacks_.stop_wav();
        } catch (...) {}
        if (worker_.joinable()) {
            joining = std::move(worker_);
        }
    }
    if (joining.joinable()) {
        try {
            joining.join();
        } catch (...) {}
    }
    active_.store(false, std::memory_order_release);
    try {
        std::scoped_lock status_lock{status_mutex_};
        latest_status_.reset();
    } catch (...) {}
}

bool DiaryAudioPlayer::active() const noexcept {
    return active_.load(std::memory_order_acquire);
}

std::optional<DiaryAudioPlayer::StatusUpdate> DiaryAudioPlayer::poll_status() {
    std::scoped_lock lock{status_mutex_};
    return std::exchange(latest_status_, std::nullopt);
}

void DiaryAudioPlayer::publish_status(const PlayRequest& request, std::string state, std::string message) {
    std::scoped_lock lock{status_mutex_};
    latest_status_ = StatusUpdate{
        request.generation,
        request.opening,
        request.request,
        request.entry_id,
        std::move(state),
        std::move(message),
    };
}

void DiaryAudioPlayer::run(PlayRequest request, std::stop_token stop_token) {
    try {
        for (std::uint32_t part = 0; part < max_parts && !stop_token.stop_requested(); ++part) {
            auto result = callbacks_.fetch(request, part, stop_token);
            if (stop_token.stop_requested()) break;
            if (!result.ok) {
                std::string state;
                auto message = map_error_message(result.http_status, result.error_code, state);
                publish_status(request, std::move(state), std::move(message));
                active_.store(false, std::memory_order_release);
                return;
            }
            if (!is_wav_content_type(result.content_type) || result.wav_bytes.empty() ||
                result.wav_bytes.size() > max_wav_bytes) {
                publish_status(request, "error", "Invalid diary audio response.");
                active_.store(false, std::memory_order_release);
                return;
            }
            auto wav = std::make_shared<const std::vector<std::byte>>(std::move(result.wav_bytes));
            if (stop_token.stop_requested()) break;
            if (!callbacks_.play_wav(std::move(wav))) {
                publish_status(request, "error", "Could not start diary audio playback.");
                active_.store(false, std::memory_order_release);
                return;
            }
            publish_status(request, "playing", "Playing...");
            while (!stop_token.stop_requested() && callbacks_.is_playing()) {
                std::this_thread::sleep_for(std::chrono::milliseconds{poll_interval_ms});
            }
            if (stop_token.stop_requested()) {
                try { callbacks_.stop_wav(); } catch (...) {}
                break;
            }
            if (!result.has_more) {
                publish_status(request, "ready", {});
                active_.store(false, std::memory_order_release);
                return;
            }
        }
        if (!stop_token.stop_requested()) {
            publish_status(request, "ready", {});
        }
    } catch (...) {
        if (!stop_token.stop_requested()) {
            publish_status(request, "error", "Could not play diary audio.");
        }
    }
    active_.store(false, std::memory_order_release);
}

}  // namespace synth::diary

#endif
