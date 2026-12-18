// NPC editor moves. See NpcTravel.h.

#include "features/npcs/NpcTravel.h"

#include <random>

namespace synth {

    NpcTravel& NpcTravel::get() {
        static NpcTravel instance;
        return instance;
    }

    std::optional<std::string> NpcTravel::begin(std::uint32_t argNpc, Action argAction, Clock::time_point argNow) {
        // One move at a time; an answered or stale move makes room. The ticket is random so a late script call of an
        // earlier move can never pass for this one.
        std::scoped_lock lock{mutex};
        if (job && !job->done && argNow - job->started < STALE_AFTER) {
            return std::nullopt;
        }
        std::random_device entropy;
        std::string ticket = "travel-" + std::to_string(++counter);
        for (int part = 0; part < 4; ++part) {
            ticket += "-" + std::to_string(entropy());
        }
        job = Job{ticket, argNpc, argAction, argNow};
        return ticket;
    }

    bool NpcTravel::current(std::string_view argTicket) const {
        std::scoped_lock lock{mutex};
        return job && !job->done && job->ticket == argTicket;
    }

    void NpcTravel::finished(std::string_view argTicket, std::int32_t argCode, std::uint32_t argMarker) {
        std::scoped_lock lock{mutex};
        if (!job || job->done || job->ticket != argTicket) {
            return;
        }
        job->done = true;
        if (argCode == SCRIPT_LOST) {
            spots.erase(job->npc);
            job->outcome = Outcome::NO_RETURN;
            return;
        }
        if (argCode != SCRIPT_DONE) {
            job->outcome = Outcome::BLOCKED;
            return;
        }
        job->outcome = Outcome::DONE;
        if (job->action == Action::TELEPORT && argMarker != 0) {
            spots[job->npc] = argMarker;
        } else if (job->action == Action::RETURN) {
            spots.erase(job->npc);
        }
    }

    std::optional<NpcTravel::Result> NpcTravel::result(std::string_view argTicket) const {
        std::scoped_lock lock{mutex};
        if (!job || !job->done || job->ticket != argTicket) {
            return std::nullopt;
        }
        return Result{job->outcome, spots.contains(job->npc)};
    }

    std::uint32_t NpcTravel::marker(std::uint32_t argNpc) const {
        std::scoped_lock lock{mutex};
        const auto found = spots.find(argNpc);
        return found == spots.end() ? 0 : found->second;
    }

    bool NpcTravel::hasReturn(std::uint32_t argNpc) const {
        std::scoped_lock lock{mutex};
        return spots.contains(argNpc);
    }

    bool NpcTravel::full(std::uint32_t argNpc) const {
        std::scoped_lock lock{mutex};
        return !spots.contains(argNpc) && spots.size() >= MAX_SPOTS;
    }

    void NpcTravel::reset() {
        std::scoped_lock lock{mutex};
        job.reset();
        spots.clear();
    }

}
