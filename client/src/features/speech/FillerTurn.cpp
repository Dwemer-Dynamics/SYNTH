// Validate the submitted request and cached audio before publishing samples to playback.
#include "features/speech/FillerTurn.h"

#include "media_fetch/media_fetch.hpp"
#include "protocol/json.hpp"

#include <algorithm>
#include <cstring>
#include <mutex>
#include <random>
#include <thread>

namespace synth::client {
namespace {

std::chrono::milliseconds pick_turn_delay() noexcept {
    try {
        static std::mutex rng_mutex;
        static std::mt19937 rng{std::random_device{}()};
        std::scoped_lock lock{rng_mutex};
        return std::chrono::milliseconds{std::uniform_int_distribution<int>{2000, 3000}(rng)};
    } catch (...) {
        return std::chrono::milliseconds{2500};
    }
}

// Hash the exact wire bytes, including embedded zeros in binary digests.
media_fetch::Bytes bytes(std::string_view argValue) {
    const auto* data = reinterpret_cast<const std::byte*>(argValue.data());
    return {data, data + argValue.size()};
}

}  // namespace

// Give filler its own cancellation source under the submitting turn.
FillerTurn::FillerTurn(core::CancellationToken argParent, std::string argKey)
    : stop(argParent), key(std::move(argKey)), due(submitted + pick_turn_delay()) {}

// Verify both request ownership and audio integrity before copying any samples.
// Only canonical mono PCM16 can go straight to playback without conversion.
bool FillerTurn::decode(const HttpResult& argResult) {
    const auto& response = argResult.response;
    const std::string_view packet = response.body;
    if (!argResult.delivered() || response.status != 200 || response.content_type != "application/octet-stream" ||
        packet.size() < 146 || packet.size() > 32144 || packet.size() % 2 || !packet.starts_with("SF01")) return false;
    const auto wav = packet.substr(100);
    const auto owner = media_fetch::detail::sha256(bytes(key + std::string{packet.substr(36,64)}));
    const auto audio = media_fetch::detail::sha256(bytes(wav));
    if (std::memcmp(packet.data()+4, owner.data(), 32) || std::memcmp(packet.data()+68, audio.data(), 32)) return false;
    const auto u32 = [&](unsigned argOffset) {
        std::uint32_t n{};
        for (unsigned k = 0; k < 4; ++k) n |= std::uint32_t(static_cast<unsigned char>(wav[argOffset+k])) << (8*k);
        return n;
    };
    if (wav.substr(0,4) != "RIFF" || u32(4) != wav.size()-8 || wav.substr(8,8) != "WAVEfmt " ||
        u32(16) != 16 || u32(20) != 0x00010001 || u32(24) != 16000 || u32(28) != 32000 ||
        u32(32) != 0x00100002 || wav.substr(36,4) != "data" || u32(40) != wav.size()-44) return false;
    std::memcpy(samples.textHash.data(), packet.data()+36, 32);
    std::memcpy(samples.audioHash.data(), audio.data(), 32);
    samples.mono16k.resize((wav.size()-44)/2);
    std::memcpy(samples.mono16k.data(), wav.data()+44, wav.size()-44);
    return samples.textHash != Samples::Digest{};
}

// Only a direct conversation matching the submitting worker can offer filler.
// Bind the lookup to the final encoded body so a different request cannot reuse it.
std::shared_ptr<FillerTurn> FillerTurn::prepare(std::string_view argWire, std::string_view argSession,
        std::string_view argRequest, std::string_view argTurn, std::uint64_t argSequence, core::CancellationToken argParent) noexcept {
    try {
        if (argParent.is_cancelled() || !argSequence || argSession.empty() || argRequest.empty() || argTurn.empty()) return {};
        const auto event = json::parse(argWire);
        const auto matches = [](const auto& argObject, auto argName, const auto& argExpected) {
            const auto* value = argObject.find(argName);
            return value && *value == json::Value{argExpected};
        };
        const auto* payload = event.find("payload");
        const auto* caps = event.find("capabilities");
        const bool is_text = matches(event, "type", "input_text");
        const bool is_voice = matches(event, "type", "input_audio");
        if (!payload || !caps || (!is_text && !is_voice) || !matches(event, "protocol_version", std::uint64_t{2}) ||
            !matches(event, "session_id", std::string{argSession}) || !matches(event, "request_id", std::string{argRequest}) ||
            !matches(event, "turn_id", std::string{argTurn}) || !matches(event, "generation", std::uint64_t{argParent.generation().value()}) ||
            !matches(event, "context_sequence", argSequence)) return {};
        if (const auto* intent = payload->find("intent");
            intent && (!intent->is_string() || (intent->as_string() != "conversation" && intent->as_string() != "unmarked"))) {
            return {};
        }
        const auto ordinary_mode = [](std::string_view mode) {
            return mode == "STANDARD" || mode == "WHISPER" || mode == "CLOSE" || mode == "SHOUT";
        };
        if (const auto* ctrl = payload->find("control"); ctrl && ctrl->is_object()) {
            if (const auto* mode = ctrl->find("mode"); !mode || !mode->is_string() || !ordinary_mode(mode->as_string())) {
                return {};
            }
            if (const auto* audience = ctrl->find("audience"); audience && audience->is_string() && audience->as_string() != "normal") {
                return {};
            }
        }
        for (const auto* cap : {"dialogue.native_turn","dialogue.turn_ownership","dialogue.filler.v1"})
            if (std::ranges::find(caps->as_array(), json::Value{cap}) == caps->as_array().end()) return {};
        return std::shared_ptr<FillerTurn>(new FillerTurn(argParent, media_fetch::sha256_hex(bytes(argWire))));
    } catch (...) { return {}; }
}

// Withdraw optional work without cancelling the parent.
void FillerTurn::cancel() noexcept {
    stop.cancel();
}

// Apply the same cutoff during the wait, transfer and decode.
bool FillerTurn::stopped() const noexcept {
    return token.is_cancelled() || Clock::now() >= deadline;
}

// Bound the worker transfer to one second of audio plus the envelope.
HttpRequest FillerTurn::request() const {
    return HttpRequest{.method=HttpMethod::post, .target="/media.php/filler/v1",
        .content_type="application/octet-stream", .body=key, .timeout_ms=650,
        .accept="application/octet-stream", .maximum_response_bytes=32144, .binding={}, .response_chunk={}};
}

// Pull filler at 1200ms so the WAV is pre-decoded and ready when the 2000-3000ms playback due mark arrives.
bool FillerTurn::waitForPull() {
    using namespace std::chrono_literals;
    if (attempted.exchange(true)) return false;
    while (!stopped() && Clock::now() < submitted + 1200ms) std::this_thread::sleep_for(10ms);
    return !stopped();
}

// Cancellation during decoding must suppress publication too.
void FillerTurn::receive(const HttpResult& argResult) {
    if (!stopped() && decode(argResult) && !stopped()) ready.store(true);
}

// Recheck the exact live owner before spending the slot.
// A failed eligibility check permanently retires this offer.
// Wait until the randomized 2000-3000ms fillerDue time BEFORE claiming so samples are never dropped early.
bool FillerTurn::claim(const core::CancellationToken& argCurrent, std::uint64_t argGeneration, bool argEligible) noexcept {
    if (!argEligible || !token.child_of(argCurrent) || token.is_cancelled() || token.generation().value() != argGeneration) {
        cancel();
        return false;
    }
    const auto now = Clock::now();
    if (now < due) return false;
    return now < deadline && ready.exchange(false);
}

}  // namespace synth::client
