// Spectator policy sync and reply withdrawal (dialogue.spectator.v1, protocol/v2/README.md "Spectator policy sync").
//
// Inert unless the init granted a binding at a policy revision above 0: reply_token() then returns its owner unchanged,
// pump() returns at once and nothing is sent. The server grants nothing while the policy has never been enabled.
//
// Bound, every reply works under a child of its owner token, made at its first line. A reply turns sensitive at its
// first player-directed line, which names the revision its request was admitted under. Once a newer revision is applied,
// cancelling that child stops the reply's captions, queued and playing clips, prepared media, continuations and actions
// through their own cleanup. The owner token, the turn and every other reply stay untouched. Words already heard, and
// effects that started first, stay as they are.
//
// Threads. reply_token() runs on the line callback's worker; pump() runs on the game thread and is the barrier where a
// fetched revision is applied, before speech and actions are pumped. One sync request at a time runs on the network
// lane: a read every few seconds that also acknowledges the applied revision. A revision is acknowledged only after the
// barrier applied it. A failed read backs off and keeps the last applied revision; it never assumes the policy is off.
// The session joins the network lane before this object is destroyed.
#pragma once

#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/task_lanes.hpp"

#include <algorithm>
#include <chrono>
#include <cstdint>
#include <deque>
#include <iterator>
#include <memory>
#include <mutex>
#include <optional>
#include <random>
#include <string>
#include <utility>
#include <variant>

namespace synth::client {

class SpectatorSync final {
public:
    using Clock = std::chrono::steady_clock;

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& network;
        core::CancellationToken session;
    };

    explicit SpectatorSync(Dependencies dependencies)
        : client_{dependencies.client}, network_{dependencies.network}, session_{std::move(dependencies.session)} {}

    SpectatorSync(const SpectatorSync&) = delete;
    SpectatorSync& operator=(const SpectatorSync&) = delete;

    // After every init. The grant's revision is applied at once: the new generation holds no replies yet.
    void grant(std::uint64_t generation, std::optional<protocol_native::SpectatorGrant> grant) {
        std::scoped_lock lock{mutex_};
        replies_.clear();
        fetched_.reset();
        failures_ = 0;
        busy_until_ = {};
        generation_ = generation;
        grant_ = grant && grant->revision > 0 ? std::move(grant) : std::nullopt;
        applied_ = grant_ ? grant_->revision : 0;
        next_sync_ = Clock::now();
    }

    // The token a reply's work runs under. Unbound, or for another generation, it is the owner itself.
    [[nodiscard]] core::CancellationToken reply_token(const protocol_native::Line& line, const core::CancellationToken& owner) {
        std::scoped_lock lock{mutex_};
        if (!grant_ || line.generation != generation_ || line.request_id.empty() || owner.is_cancelled()) return owner;
        auto reply = std::ranges::find_if(replies_, [&](const Reply& value) { return value.request_id == line.request_id; });
        if (reply == replies_.end()) {
            std::erase_if(replies_, [](const Reply& value) { return value.source->is_cancelled(); });
            if (replies_.size() >= 64) replies_.pop_front();
            replies_.push_back(Reply{line.request_id, std::make_shared<core::CancellationSource>(owner), std::nullopt});
            reply = std::prev(replies_.end());
        }
        if (const auto* dialogue = std::get_if<protocol_native::Dialogue>(&line.payload); dialogue && dialogue->spectator_revision)
            reply->admitted = std::min(reply->admitted.value_or(*dialogue->spectator_revision), *dialogue->spectator_revision);
        // A line that arrives after the barrier is checked here, under the same lock, so it cannot escape the sweep.
        if (reply->admitted && *reply->admitted < applied_) reply->source->cancel();
        return reply->source->token();
    }

    // Game thread, before speech and actions are pumped: applies a fetched revision, then schedules its acknowledgement.
    void pump() {
        std::scoped_lock lock{mutex_};
        if (!grant_) return;
        const auto now = Clock::now();
        if (fetched_ && *fetched_ > applied_) {
            applied_ = *fetched_;
            for (const auto& reply : replies_)
                if (reply.admitted && *reply.admitted < applied_) reply.source->cancel();
            next_sync_ = now;
        }
        fetched_.reset();
        // A queued sync that expires unrun is destroyed without running, so the busy window ends on its own.
        if (now < busy_until_ || now < next_sync_) return;
        busy_until_ = now + std::chrono::seconds{15};
        const auto accepted = network_.try_submit(
            "network", tasks::TaskClass::background, tasks::TaskLanes::Clock::now() + std::chrono::seconds{10}, session_,
            [this, generation = generation_, binding = grant_->binding, epoch = grant_->epoch, applied = applied_]
            (const core::CancellationToken& cancellation) {
                const auto state = client_.spectator_sync(generation, binding, epoch, applied,
                                                          [&cancellation] { return cancellation.is_cancelled(); });
                std::scoped_lock lock{mutex_};
                busy_until_ = {};
                if (!grant_ || generation != generation_) return;
                const auto now = Clock::now();
                if (!state || state->epoch != grant_->epoch) {
                    // An unreachable server or a refused binding: keep fencing at the last applied revision.
                    failures_ = std::min(failures_ + 1, 4U);
                    next_sync_ = now + std::chrono::seconds{5U << failures_};
                    return;
                }
                failures_ = 0;
                if (state->revision > applied_) fetched_ = state->revision;
                next_sync_ = state->revision > applied_ ? now : now + std::chrono::milliseconds{5'000 + jitter_(random_)};
            });
        if (accepted != tasks::SubmitResult::accepted) {
            busy_until_ = {};
            next_sync_ = now + std::chrono::seconds{1};
        }
    }

private:
    struct Reply final {
        std::string request_id;
        std::shared_ptr<core::CancellationSource> source;
        // The lowest admission revision named by the reply's player-directed lines; empty while it has none.
        std::optional<std::uint64_t> admitted;
    };

    SynthClient& client_;
    tasks::TaskLanes& network_;
    core::CancellationToken session_;
    std::mutex mutex_;
    std::optional<protocol_native::SpectatorGrant> grant_;
    std::uint64_t generation_{};
    std::uint64_t applied_{};
    std::optional<std::uint64_t> fetched_;
    Clock::time_point busy_until_{};
    unsigned failures_{};
    Clock::time_point next_sync_{};
    std::deque<Reply> replies_;
    std::minstd_rand random_{static_cast<std::minstd_rand::result_type>(Clock::now().time_since_epoch().count())};
    std::uniform_int_distribution<int> jitter_{0, 1'000};
};

}  // namespace synth::client
