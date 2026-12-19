// Exchange-long head tracking decisions. See HeadTracking.h.

#include "features/speech/HeadTracking.h"

#include <algorithm>
#include <limits>

namespace synth {

    namespace {
        constexpr unsigned MAX_ATTEMPTS = 11; // Initial clear and ten retries.
    }

    std::int32_t HeadTracking::freshToken() noexcept {
        if (nextToken == std::numeric_limits<std::int32_t>::max()) nextToken = 0;
        return ++nextToken;
    }

    HeadTracking& HeadTracking::get() {
        // Function-local static: created on first use, after the plugin has loaded.
        static HeadTracking instance;
        return instance;
    }

    void HeadTracking::configure(bool argEnabled, std::chrono::seconds argRelease) noexcept {
        // Takes effect on the next update(); turning the setting off releases everyone there.
        enabled = argEnabled;
        release = std::max(argRelease, std::chrono::seconds{0});
    }

    std::vector<HeadTracking::Command> HeadTracking::update(Clock::time_point argNow, const std::optional<Exchange>& argExchange) {
        std::scoped_lock lock{mutex};
        std::vector<Command> out;
        bool active = false;
        // A queued look belongs to one line. A prior claimed look may still need a delayed clear.
        if (lastLine != argExchange) {
            for (auto& entry : tracked) {
                if (!entry.claimPending) continue;
                entry.claimPending = false;
                entry.token = 0;
            }
        }
        // A frame, pause or caption fallback for the same line cannot renew its hard deadline.
        if (enabled && argExchange && argExchange->speaker.formId && argExchange->listener.formId &&
            argExchange->speaker.formId != argExchange->listener.formId) {
            if (lastLine != argExchange) {
                // A rejected turn may try again on the next line, never on every frame.
                for (auto& entry : tracked) {
                    if (!entry.token && (entry.actor == argExchange->speaker || entry.actor == argExchange->listener))
                        entry.target = {};
                }
                lastLine = argExchange;
                lineDeadline = argNow + std::chrono::minutes{3};
            }
            active = argNow < lineDeadline;
            if (active) {
                lookAt(argExchange->speaker, argExchange->listener, out);
                lookAt(argExchange->listener, argExchange->speaker, out);
            }
        }
        for (auto& entry : tracked) {
            if (!entry.target.formId) continue;
            if (!enabled) entry.releaseAt = argNow;
            else if (active && (argExchange->speaker == entry.actor || argExchange->listener == entry.actor)) {
                entry.forceAt = lineDeadline;
                entry.releaseAt.reset();
            } else if (!entry.releaseAt) {
                entry.releaseAt = std::min(entry.forceAt, argNow + release);
            }
        }
        for (auto it = tracked.begin(); it != tracked.end();) {
            if (it->releaseAt && *it->releaseAt <= argNow) {
                if (!it->owned && !it->awaitingDispatch) {
                    it = tracked.erase(it);
                    continue;
                }
                // Empty target lets a new turn supersede even a clear for the same listener.
                it->claimPending = false;
                it->target = {};
                if (it->attempts == MAX_ATTEMPTS) {
                    // Only probe the exact parked actor. No further VM calls until a reload.
                    it->token = freshToken();
                    out.push_back({Command::Kind::CHECK_LOADED, it->actor, {}, it->token});
                    it->releaseAt = argNow + std::chrono::seconds{5};
                } else {
                    ++it->attempts;
                    it->token = freshToken();
                    // Give a queued stack time to finish. Explicit rejection shortens the wait.
                    it->releaseAt = argNow + std::chrono::seconds{3};
                    out.push_back({Command::Kind::RELEASE, it->actor, {}, it->token});
                }
                ++it;
            } else {
                ++it;
            }
        }
        return out;
    }

    void HeadTracking::lookAt(const Actor& argActor, const Actor& argTarget, std::vector<Command>& argOut) {
        // The player is never turned. An actor already looking at this target is left alone, so the
        // neck does not move between the sentences of one reply.
        if (argActor.formId == 0 || argActor.formId == PLAYER_FORM_ID) return;
        auto found = std::ranges::find_if(tracked, [&](const auto& entry) {
            return entry.actor.formId == argActor.formId;
        });
        if (found == tracked.end()) {
            if (tracked.size() >= MAX_TRACKED) return;
            found = tracked.emplace(tracked.end());
            found->actor = argActor;
        } else if (found->actor != argActor) {
            // A reused form ID must never inherit an earlier identity's clear.
            *found = {};
            found->actor = argActor;
        } else if (found->target == argTarget && (found->token || !found->releaseAt)) {
            return;
        }
        found->target = argTarget;
        found->attempts = 0;
        found->sawUnloaded = false;
        found->releaseAt.reset();
        found->token = freshToken();
        found->awaitingDispatch = true;
        found->claimPending = true;
        argOut.push_back({Command::Kind::LOOK_AT, argActor, argTarget, found->token});
    }

    void HeadTracking::dispatched(const Command& argCommand, Result argResult, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        auto found = std::ranges::find(tracked, argCommand.actor, &Tracked::actor);
        if (found == tracked.end() || found->token != argCommand.token) return;
        if (argCommand.kind == Command::Kind::LOOK_AT) {
            // Queuing is not ownership. Only the script can claim it. Preserve any previous claim.
            found->awaitingDispatch = false;
            if (argResult != Result::ACCEPTED) {
                found->claimPending = false;
                found->token = 0;
            }
        } else if (argCommand.kind == Command::Kind::CHECK_LOADED) {
            if (argResult == Result::UNAVAILABLE) found->sawUnloaded = true;
            else if (found->sawUnloaded) {
                found->attempts = 0;
                found->sawUnloaded = false;
                found->releaseAt = Clock::time_point::min();
            }
        } else {
            found->sawUnloaded = argResult == Result::UNAVAILABLE;
            if (argResult != Result::ACCEPTED)
                found->releaseAt = argNow + std::chrono::seconds{1};
        }
    }

    void HeadTracking::releaseNow(const Actor& argActor, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        auto found = std::ranges::find(tracked, argActor, &Tracked::actor);
        if (found != tracked.end() && found->target.formId) found->releaseAt = argNow;
    }

    bool HeadTracking::claimLook(std::uint32_t argFormId, std::int32_t argToken) {
        std::scoped_lock lock{mutex};
        auto found = std::ranges::find(tracked, argToken, &Tracked::token);
        if (argToken <= 0 || found == tracked.end() || found->actor.formId != argFormId || !found->claimPending) return false;
        found->claimPending = false;
        found->owned = true;
        return true;
    }

    void HeadTracking::cleared(std::uint32_t argFormId, std::int32_t argToken) {
        std::scoped_lock lock{mutex};
        auto found = std::ranges::find(tracked, argToken, &Tracked::token);
        if (found != tracked.end() && found->actor.formId == argFormId && found->attempts)
            tracked.erase(found);
    }

    void HeadTracking::forgetAll() noexcept {
        std::scoped_lock lock{mutex};
        tracked.clear();
        lastLine.reset();
    }

    bool HeadTracking::isCurrent(std::uint32_t argFormId, std::int32_t argToken) const {
        std::scoped_lock lock{mutex};
        auto found = std::ranges::find(tracked, argToken, &Tracked::token);
        return argToken > 0 && found != tracked.end() && found->actor.formId == argFormId;
    }

    std::size_t HeadTracking::trackedCount() const {
        std::scoped_lock lock{mutex};
        return std::ranges::count_if(tracked, [](const auto& entry) { return entry.target.formId != 0; });
    }

}
