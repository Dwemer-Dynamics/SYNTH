// Fence each Director handshake against replacement, disconnect and cancellation.
#pragma once

#include "client/director_submission.hpp"
#include "core/cancellation.hpp"

#include <atomic>

extern "C" long __stdcall BCryptGenRandom(void*, unsigned char*, unsigned long, unsigned long);

namespace synth::client::director {

struct Post {
    std::string target, mime, binding, body;
    std::chrono::steady_clock::time_point deadline;
    static constexpr unsigned response_limit = 768;
};

struct Reply {
    int status{};
    std::string body;
};

struct Admission {
    std::string scene_id;
    bool replay{};
};

// Mirror acknowledged state under this mutex. Clear ready during sync, failure or disconnect.
// Rotate serials even on identical replacements. Never reuse a selection serial.
struct Live {
    std::mutex mutex;
    Fence fence;
    core::CancellationToken session, turn, grant;
    std::string session_id, variant;
    std::vector<std::string> capabilities;
    Selection selection;
    bool ready{}, receipts_acknowledged{};
    std::uint64_t consumed{};
};

class Request final {
    using Clock = std::chrono::steady_clock;
public:
    // Worker only. Own the bytes before locking and capture the complete selection atomically.
    Request(Live& live, const std::optional<std::string>& audio, Clock::time_point deadline)
        : live_(live), audio_(audio), deadline_(deadline) {
        std::scoped_lock lock{live.mutex};
        if (!live.ready || !live.receipts_acknowledged) return;
        fence_ = live.fence;
        turn_ = live.turn;
        grant_ = live.grant;
        selection_ = live.selection;
    }

    Request(const Request&) = delete;
    Request& operator=(const Request&) = delete;

    // Worker only. begin accepts the immutable POST immediately under the lock, without blocking
    // or calling back. Its completion runs unlocked and must poll stopped before any deferred work.
    template<class Begin>
    [[nodiscard]] std::optional<Admission> run(const core::GenerationClock& generations,
                                               Begin&& begin) const noexcept {
        if (started_.test_and_set()) return {};
        auto& live = live_;
        try {
            const auto& ctx = selection_.context;
            const auto& f = fence_;
            const auto current = [&] {
                return live.ready && live.receipts_acknowledged && !grant_.same_owner(turn_) &&
                    f == live.fence && live.turn.same_owner(turn_) &&
                    live.grant.same_owner(grant_) && turn_.child_of(live.session) && grant_.child_of(live.session) &&
                    turn_.is_current(generations) && !grant_.is_cancelled() &&
                    ctx.generation == turn_.generation().value() && live.session_id == ctx.session_id &&
                    live.variant == ctx.runtime_variant && live.capabilities == ctx.capabilities;
            };
            {
                std::scoped_lock lock{live.mutex};
                if (!current() || !f.connection || !f.grant_serial || f.selection_serial <= live.consumed ||
                    !(f.applied & 1U) || f.applied > 999'999'999'999'999'999ULL ||
                    !media_fetch::is_sha256(f.binding) || Clock::now() >= deadline_) return {};
                live.consumed = f.selection_serial;
            }
            const auto epoch = protocol_native::spectator_epoch(f.epoch);
            const auto event = detail::event_bytes(selection_);
            const auto hash = detail::digest(event);
            auto body = R"({"epoch":")" + epoch + R"(","event":)" + event + R"(,"request_sha256":")" + hash +
                R"(","revision":")" + std::to_string(f.applied) + R"(","schema":"synth.director.scene.submit.v1"})";
            const auto* media = std::get_if<protocol_native::Media>(&selection_.input);
            if (body.size() > 1'048'576 || audio_.has_value() != (media != nullptr)) return {};
            if (media) {
                if (audio_->empty() || audio_->size() > 16U * 1024U * 1024U ||
                    audio_->size() != media->size || detail::digest(*audio_) != media->sha256) return {};
                body.push_back('\n');
                body.append(*audio_);
            }

            unsigned char random[16]{};
            if (BCryptGenRandom(nullptr, random, 16, 2) != 0) return {};
            std::string nonce;
            for (auto byte : random) {
                nonce += "0123456789abcdef"[byte >> 4];
                nonce += "0123456789abcdef"[byte & 15];
            }
            const auto fields = R"(","session_id":")" + ctx.session_id +
                R"(","generation":)" + std::to_string(ctx.generation) + R"(,"runtime_variant":")" + ctx.runtime_variant +
                R"(","epoch":")" + epoch + R"(","revision":")" + std::to_string(f.applied) +
                R"(","request_sha256":")" + hash + R"(","nonce":")" + nonce + '"';
            const auto probe = R"({"schema":"synth.director.scene.probe.v1)" + fields + "}";
            const auto proof = R"({"schema":"synth.director.scene.proof.v1)" + fields + R"(,"supported":true})";
            if (probe.size() > Post::response_limit || proof.size() > Post::response_limit) return {};
            const auto fresh = (std::min)(deadline_, Clock::now() + std::chrono::seconds{4});
            const auto exchange = [&](Post post) -> std::optional<std::string> {
                const auto limit = post.deadline;
                const auto valid = [&] {
                    return current() && live.consumed == f.selection_serial && Clock::now() < limit;
                };
                std::unique_lock lock{live.mutex};
                if (!valid()) return {};
                auto finish = begin(std::move(post));
                lock.unlock();
                const Reply reply = finish([&] {
                    std::scoped_lock guard{live.mutex};
                    return !valid();
                });
                lock.lock();
                if (!valid() || reply.status != 200 || reply.body.size() > Post::response_limit) return {};
                return reply.body;
            };
            if (exchange({"/api/v1/director/scene/probe", "application/json", f.binding, probe, fresh}) != proof)
                return {};
            const auto scene = detail::digest("director.v1\n" + hash);
            const auto prefix = R"({"schema":"synth.director.scene.admission.v1","scene_id":")" + scene + R"(","replay":)";
            const auto reply = exchange({"/api/v1/director/scene/submit",
                media ? "application/octet-stream" : "application/json", f.binding, std::move(body), fresh});
            if (!reply || (*reply != prefix + "true}" && *reply != prefix + "false}")) return {};
            std::scoped_lock lock{live.mutex};
            if (!current() || live.consumed != f.selection_serial || Clock::now() >= fresh) return {};
            return Admission{scene, *reply == prefix + "true}"};
        } catch (...) {
            return {};
        }
    }

private:
    Live& live_;
    mutable std::atomic_flag started_{};
    Fence fence_;
    core::CancellationToken turn_, grant_;
    Selection selection_;
    const std::optional<std::string> audio_;
    const Clock::time_point deadline_;
};

} // namespace synth::client::director
