// Exchange-long head tracking decisions. See HeadTracking.h.

#include "features/speech/HeadTracking.h"

#include <algorithm>

namespace synth {

    namespace {
        // Most remembered tokens; old ones only guard calls long since run.
        constexpr std::size_t MAX_TOKENS = 64;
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
        // Turns the current pair toward each other, schedules a release for everyone else who is still
        // looking, then releases those whose time has come.
        if (!enabled) return releaseAll();
        std::vector<Command> out;
        const auto inExchange = [&argExchange](const Actor& argActor) {
            return argExchange && (argExchange->speaker == argActor || argExchange->listener == argActor);
        };
        if (argExchange && argExchange->speaker.formId != 0 && argExchange->listener.formId != 0 &&
            argExchange->speaker.formId != argExchange->listener.formId) {
            lookAt(argExchange->speaker, argExchange->listener, out);
            lookAt(argExchange->listener, argExchange->speaker, out);
        }
        for (auto& entry : tracked) {
            if (inExchange(entry.actor)) entry.releaseAt.reset();
            else if (!entry.releaseAt) entry.releaseAt = argNow + release;
        }
        for (auto it = tracked.begin(); it != tracked.end();) {
            if (it->releaseAt && *it->releaseAt <= argNow) {
                const auto token = ++nextToken;
                setLatest(it->actor.formId, token);
                out.push_back({Command::Kind::RELEASE, it->actor, {}, token});
                it = tracked.erase(it);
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
        auto found = std::ranges::find(tracked, argActor, &Tracked::actor);
        if (found != tracked.end() && found->target == argTarget) return;
        if (found == tracked.end()) {
            if (tracked.size() >= MAX_TRACKED) return;
            found = tracked.insert(tracked.end(), Tracked{argActor, argTarget});
        }
        found->target = argTarget;
        found->releaseAt.reset();
        found->token = ++nextToken;
        setLatest(argActor.formId, found->token);
        argOut.push_back({Command::Kind::LOOK_AT, argActor, argTarget, found->token});
    }

    std::vector<HeadTracking::Command> HeadTracking::releaseAll() {
        // Every tracked actor gets one release now, whatever its schedule.
        std::vector<Command> out;
        for (const auto& entry : tracked) {
            const auto token = ++nextToken;
            setLatest(entry.actor.formId, token);
            out.push_back({Command::Kind::RELEASE, entry.actor, {}, token});
        }
        tracked.clear();
        return out;
    }

    void HeadTracking::forgetAll() noexcept {
        // No commands: the actors these IDs named are gone after a load.
        tracked.clear();
        std::scoped_lock lock{latestMutex};
        latest.clear();
    }

    bool HeadTracking::isCurrent(std::uint32_t argFormId, std::int32_t argToken) const {
        // Only the newest command for an actor may act; anything older lost its turn.
        std::scoped_lock lock{latestMutex};
        const auto found = std::ranges::find(latest, argFormId, &std::pair<std::uint32_t, std::int32_t>::first);
        return found != latest.end() && found->second == argToken;
    }

    void HeadTracking::setLatest(std::uint32_t argFormId, std::int32_t argToken) {
        // Keeps one token per actor; the oldest is dropped when the list is full.
        std::scoped_lock lock{latestMutex};
        auto found = std::ranges::find(latest, argFormId, &std::pair<std::uint32_t, std::int32_t>::first);
        if (found != latest.end()) {
            found->second = argToken;
            return;
        }
        if (latest.size() >= MAX_TOKENS) {
            latest.erase(std::ranges::min_element(latest, {}, &std::pair<std::uint32_t, std::int32_t>::second));
        }
        latest.emplace_back(argFormId, argToken);
    }

}
