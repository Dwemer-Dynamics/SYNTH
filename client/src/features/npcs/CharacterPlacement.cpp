// Create Character placements. See CharacterPlacement.h.

#include "features/npcs/CharacterPlacement.h"

#include <random>

namespace synth {

    CharacterPlacement& CharacterPlacement::get() {
        static CharacterPlacement instance;
        return instance;
    }

    void CharacterPlacement::grant(std::string argTicket, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        std::erase_if(tickets, [argNow](const auto& entry) { return argNow - entry.second >= TICKET_WAIT; });
        if (argTicket.empty() || tickets.size() >= MAX_TICKETS) {
            return;
        }
        tickets.insert_or_assign(std::move(argTicket), argNow);
    }

    bool CharacterPlacement::consume(std::string_view argTicket, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        const auto found = tickets.find(std::string{argTicket});
        if (found == tickets.end()) {
            return false;
        }
        const bool fresh = argNow - found->second < TICKET_WAIT;
        tickets.erase(found);
        return fresh;
    }

    std::optional<std::string> CharacterPlacement::begin(std::string argKey, Clock::time_point argNow) {
        // One placement at a time; an answered or stale one makes room. The ticket is random so a late script call of an
        // earlier placement can never pass for this one.
        std::scoped_lock lock{mutex};
        if ((job && !job->done && argNow - job->started < STALE_AFTER) || placements.size() >= MAX_PLACEMENTS) {
            return std::nullopt;
        }
        std::random_device entropy;
        std::string ticket = "creation-" + std::to_string(++counter);
        for (int part = 0; part < 4; ++part) {
            ticket += "-" + std::to_string(entropy());
        }
        job = Job{ticket, std::move(argKey), argNow};
        return ticket;
    }

    bool CharacterPlacement::current(std::string_view argTicket) const {
        std::scoped_lock lock{mutex};
        return job && !job->done && job->ticket == argTicket;
    }

    void CharacterPlacement::finished(std::string_view argTicket, std::uint32_t argActor) {
        // A late answer still records its actor, so a retry after the server stopped waiting finds it.
        std::scoped_lock lock{mutex};
        if (!job || job->done || job->ticket != argTicket) {
            return;
        }
        job->done = true;
        job->actor = argActor;
        if (argActor != 0) {
            placements.insert_or_assign(job->key, argActor);
        }
    }

    std::optional<std::uint32_t> CharacterPlacement::result(std::string_view argTicket) const {
        std::scoped_lock lock{mutex};
        if (!job || job->ticket != argTicket || !job->done) {
            return std::nullopt;
        }
        return job->actor;
    }

    std::uint32_t CharacterPlacement::placed(std::string_view argKey) const {
        std::scoped_lock lock{mutex};
        const auto found = placements.find(std::string{argKey});
        return found == placements.end() ? 0 : found->second;
    }

    bool CharacterPlacement::applied(std::string_view argKey) const {
        std::scoped_lock lock{mutex};
        const auto found = given.find(std::string{argKey});
        return found != given.end() && found->second;
    }

    void CharacterPlacement::markApplied(std::string_view argKey) {
        std::scoped_lock lock{mutex};
        if (placements.contains(std::string{argKey})) given.insert_or_assign(std::string{argKey}, true);
    }

    bool CharacterPlacement::running(std::string_view argKey, Clock::time_point argNow) const {
        std::scoped_lock lock{mutex};
        return job && !job->done && job->key == argKey && argNow - job->started < STALE_AFTER;
    }

    void CharacterPlacement::reset() {
        std::scoped_lock lock{mutex};
        job.reset();
        placements.clear();
        given.clear();
        tickets.clear();
    }

}
