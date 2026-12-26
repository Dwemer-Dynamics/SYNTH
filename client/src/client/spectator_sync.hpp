// Spectator policy sync and reply withdrawal (dialogue.spectator.v1, protocol/v2/README.md "Spectator policy sync").
//
// Inert unless the init granted a binding at a policy revision above 0: the reply keeps its owner unchanged,
// pump() returns at once and nothing is sent. The server grants nothing while the policy has never been enabled.
//
// Bound, every reply works under a child of its owner token, made before send. A reply turns sensitive at its
// first player-directed line, which names the revision its request was admitted under. Once a newer revision is applied,
// cancelling that child stops the reply's captions, queued and playing clips, prepared media, continuations and actions
// through their own cleanup. The owner token, the turn and every other reply stay untouched. Words already heard, and
// effects that started first, stay as they are.
//
// Threads. The response observer runs on the request worker; pump() runs on the game thread and is the barrier where a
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
#include <memory>
#include <mutex>
#include <optional>
#include <random>
#include <string>
#include <utility>
#include <variant>

namespace synth::client {

namespace director { class DirectorSceneRequest; }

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

    // The session joins the lane first. Copies of an acknowledgement must not outlive this owner.
    ~SpectatorSync() {
        if (poll_) poll_->cancel();
    }

    struct Acknowledgement final {
        std::uint64_t connection, grant_serial, applied;
        std::string epoch, binding;
        core::CancellationToken session, grant;
    };

    // Only a confirmed enabled policy is usable. The next poll invalidates even an identical snapshot.
    [[nodiscard]] std::optional<Acknowledgement> acknowledged() const {
        std::scoped_lock lock{mutex_};
        return acknowledged_locked();
    }

    // A reconnect can replace even a byte-identical grant while the previous read is in flight.
    void grant(std::uint64_t generation, std::optional<protocol_native::SpectatorGrant> grant) {
        std::scoped_lock lock{mutex_};
        if (generation != session_.generation().value()) return;
        ++connection_;
        invalidate_poll();
        for (const auto& reply : replies_) reply.source->cancel();
        replies_.clear();
        fetched_.reset();
        failures_ = 0;
        busy_until_ = {};
        generation_ = generation;
        const auto next_grant = grant && grant->revision > 0 && !session_.is_cancelled()
            ? std::move(grant) : std::nullopt;
        const bool withdraw_recent = !next_grant || !grant_ ||
            next_grant->epoch != grant_->epoch || next_grant->revision != applied_;
        if (withdraw_recent) {
            for (const auto& epoch : recent_epochs_) epoch.source->cancel();
            recent_epochs_.clear();
        }
        grant_ = next_grant;
        applied_ = grant_ ? grant_->revision : 0;
        next_sync_ = Clock::now();
    }

    // Bind a displayed Recent Context line to the right withdrawal lifetime:
    // - Unmarked/normal lines (nullopt spectator_revision) keep base_owner directly and survive all Spectator transitions.
    // - Spectator-marked lines bind to a child of base_owner tracked by admitted revision, withdrawn on the exact
    //   game-thread barrier frame whenever applied_ advances (odd OR even) or on Spectator revocation/epoch change.
    [[nodiscard]] core::CancellationToken recent_token(const core::CancellationToken& base_owner,
                                                       std::optional<std::uint64_t> spectator_revision) {
        if (!spectator_revision || base_owner.is_cancelled()) return base_owner;
        std::scoped_lock lock{mutex_};
        if (session_.is_cancelled() || base_owner.generation() != session_.generation() ||
            !grant_ || *spectator_revision < applied_) {
            return core::CancellationToken{};
        }
        std::erase_if(recent_epochs_, [](const Reply& epoch) {
            return epoch.source->is_cancelled() || !epoch.source->has_observers();
        });
        for (const auto& epoch : recent_epochs_) {
            if (epoch.admitted == *spectator_revision && epoch.source->token().child_of(base_owner)) {
                return epoch.source->token();
            }
        }
        auto source = std::make_shared<core::CancellationSource>(base_owner);
        const auto token = source->token();
        if (recent_epochs_.size() >= 64) {
            recent_epochs_.front().source->cancel();
            recent_epochs_.pop_front();
        }
        recent_epochs_.push_back({std::move(source), *spectator_revision});
        return token;
    }

    // The observer holds a token until delivery finishes. A refused or swept child stays cancelled
    // for the rest of this response even if another request immediately reuses its tracking slot.
    [[nodiscard]] ReplyObserver begin_reply(const core::CancellationToken& owner) {
        std::scoped_lock lock{mutex_};
        if (!grant_ || owner.is_cancelled()) return {};
        if (session_.is_cancelled() || owner.generation() != session_.generation())
            return [](const auto&) { return core::CancellationToken{}; };
        auto source = std::make_shared<core::CancellationSource>(owner);
        return [this, connection = connection_, source, token = source->token()](const protocol_native::Line& line) {
            const auto* dialogue = std::get_if<protocol_native::Dialogue>(&line.payload);
            if (!dialogue || !dialogue->spectator_revision || token.is_cancelled()) return token;
            const auto revision = *dialogue->spectator_revision;
            std::scoped_lock lock{mutex_};
            if (connection != connection_ || session_.is_cancelled() || revision < applied_) {
                source->cancel();
                return token;
            }
            // Only marked responses need a sweep slot. Unmarked work already shares this child
            // and can be withdrawn on a late marker, even when every slot is occupied.
            std::erase_if(replies_, [](const Reply& reply) {
                return reply.source->is_cancelled() || !reply.source->has_observers();
            });
            const auto reply = std::ranges::find(replies_, source, &Reply::source);
            if (reply != replies_.end()) reply->admitted = std::min(reply->admitted, revision);
            else if (replies_.size() < 64) replies_.push_back({source, revision});
            else source->cancel();
            return token;
        };
    }

    // Game thread, before speech and actions are pumped: applies a fetched revision, then schedules its acknowledgement.
    void pump() {
        std::scoped_lock lock{mutex_};
        if (!grant_ || session_.is_cancelled()) return;
        const auto now = Clock::now();
        if (fetched_ && *fetched_ > applied_) {
            applied_ = *fetched_;
            for (const auto& reply : replies_)
                if (reply.admitted < applied_) reply.source->cancel();
            for (const auto& epoch : recent_epochs_)
                if (epoch.admitted < applied_) epoch.source->cancel();
            std::erase_if(recent_epochs_, [](const Reply& epoch) {
                return epoch.source->is_cancelled() || !epoch.source->has_observers();
            });
            next_sync_ = now;
        }
        fetched_.reset();
        // A queued sync that expires unrun is destroyed without running, so the busy window ends on its own.
        if (now < busy_until_ || now < next_sync_) return;
        invalidate_poll();
        poll_.emplace(session_);
        busy_until_ = now + std::chrono::seconds{15};
        const auto accepted = network_.try_submit(
            "network", tasks::TaskClass::background, now + std::chrono::seconds{10}, poll_->token(),
            [this, serial = grant_serial_, generation = generation_, binding = grant_->binding, epoch = grant_->epoch,
             applied = applied_, deadline = busy_until_](const core::CancellationToken& cancellation) {
                const auto stopped = [&cancellation, deadline] { return cancellation.is_cancelled() || Clock::now() >= deadline; };
                if (stopped()) return;
                const auto state = client_.spectator_sync(generation, binding, epoch, applied, stopped);
                std::scoped_lock lock{mutex_};
                // Neither an old success nor its failure owns the replacement's timer or barrier.
                if (stopped() || serial != grant_serial_ || !poll_ || !cancellation.same_owner(poll_->token()) ||
                    !grant_ || generation != generation_ || binding != grant_->binding || epoch != grant_->epoch ||
                    applied != applied_) return;
                busy_until_ = {};
                const auto now = Clock::now();
                if (!state || state->epoch != epoch || state->revision < applied ||
                    (state->revision == applied && state->applied_revision != applied)) {
                    // An unreachable server or a refused binding: keep fencing at the last applied revision.
                    failures_ = std::min(failures_ + 1, 4U);
                    next_sync_ = now + std::chrono::seconds{5U << failures_};
                    return;
                }
                failures_ = 0;
                // A newer policy still needs the game-thread sweep and a separate exact acknowledgement.
                if (state->revision > applied_) fetched_ = state->revision;
                else acknowledged_ = true;
                next_sync_ = state->revision > applied_ ? now : now + std::chrono::milliseconds{5'000 + jitter_(random_)};
            });
        if (accepted != tasks::SubmitResult::accepted) {
            busy_until_ = {};
            next_sync_ = now + std::chrono::seconds{1};
        }
    }

private:
    // One session owns the selection serial and poll. No second lock or writable grant mirror.
    friend class director::DirectorSceneRequest;
    std::uint64_t director_selection_{};

    // Capture under the same lock as replacement and both nonblocking handoffs.
    [[nodiscard]] std::optional<Acknowledgement> acknowledged_locked() const {
        if (!acknowledged_ || !grant_ || !poll_ || poll_->is_cancelled() || applied_ % 2 == 0) return std::nullopt;
        return Acknowledgement{connection_, grant_serial_, applied_, grant_->epoch, grant_->binding, session_, poll_->token()};
    }

    // Revoke the child only. Session and unrelated turn owners stay live.
    void invalidate_poll() {
        if (poll_) poll_->cancel();
        poll_.reset();
        ++grant_serial_;
        acknowledged_ = false;
    }

    struct Reply final {
        std::shared_ptr<core::CancellationSource> source;
        std::uint64_t admitted;
    };

    SynthClient& client_;
    tasks::TaskLanes& network_;
    core::CancellationToken session_;
    mutable std::mutex mutex_;
    std::optional<core::CancellationSource> poll_;
    std::uint64_t connection_{};
    std::uint64_t grant_serial_{};
    bool acknowledged_{};
    std::optional<protocol_native::SpectatorGrant> grant_;
    std::uint64_t generation_{};
    std::uint64_t applied_{};
    std::optional<std::uint64_t> fetched_;
    Clock::time_point busy_until_{};
    unsigned failures_{};
    Clock::time_point next_sync_{};
    std::deque<Reply> replies_;
    std::deque<Reply> recent_epochs_;
    std::minstd_rand random_{static_cast<std::minstd_rand::result_type>(Clock::now().time_since_epoch().count())};
    std::uniform_int_distribution<int> jitter_{0, 1'000};
};

}  // namespace synth::client
