#pragma once
#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
#include <algorithm>
#include <array>
#include <cmath>
#include <optional>
#include <string>
#include <vector>

namespace synth::adapters::commonlib {
// Interact Recipe: restores the NPC's own Health or crippled limbs through ActorValueOwner::RestoreActorValue, one step
// after another on the game thread. Each step is judged by reading the value before and after; nothing is assumed.
class FlatInteractRecipe final {
    using Status = runtime::RuntimeActionStatus;
    using Step = runtime::RuntimeActionRequest::RecipeStep;
    enum class Outcome : unsigned char { applied, failed, refused, skipped };
    // A smaller rise is rounding, not healing.
    static constexpr float kRise = 0.05F;

    static Outcome restore(RE::Actor& actor, const RE::ActorValueInfo& value, float amount) {
        const auto before = actor.GetActorValue(value);
        if (!std::isfinite(before)) return Outcome::failed;
        actor.RestoreActorValue(value, amount);
        const auto after = actor.GetActorValue(value);
        return std::isfinite(after) && after - before >= kRise ? Outcome::applied : Outcome::failed;
    }
    static Outcome run(RE::Actor& actor, const RE::ActorValue& values, const Step& step) {
        if (step.effect == Step::Effect::heal) {
            if (!values.health) return Outcome::failed;
            if (actor.GetActorValue(*values.health) >= actor.GetPermanentActorValue(*values.health)) return Outcome::refused;
            return restore(actor, *values.health, step.value);
        }
        // The same limbs and the same crippled test as actor_condition_snapshot.
        const std::array<const RE::ActorValueInfo*, 6> limbs{values.perceptionCondition, values.enduranceCondition,
            values.leftAttackCondition, values.rightAttackCondition, values.leftMobiltyCondition, values.rightMobilityCondition};
        auto outcome = Outcome::refused;
        for (const auto* limb : limbs) {
            if (!limb || !(actor.GetBaseActorValue(*limb) > 0.0F) || !(actor.GetActorValue(*limb) <= 0.0F)) continue;
            const auto one = restore(actor, *limb, step.value);
            if (outcome != Outcome::applied) outcome = one;
        }
        return outcome;
    }

public:
    static runtime::RuntimeActionResult apply(RE::Actor& actor, const runtime::RuntimeActionRequest& request) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* values = RE::ActorValue::GetSingleton();
        if (!player || &actor == player || request.action_id.empty() || request.cancellation.is_cancelled() ||
            request.recipe_steps.empty() || request.recipe_steps.size() > 5)
            return {Status::rejected, "the recipe has no live owner or no steps"};
        if (core::SnapshotClock::now() >= request.deadline) return {Status::timed_out, "the recipe expired before it ran"};
        if (!values || actor.IsDead(false) || actor.IsDeleted() || actor.IsDisabled() || !actor.Get3D() || !actor.currentProcess)
            return {Status::unavailable, "the NPC is dead, gone or not loaded"};
        if (actor.GetHostileToActor(player)) return {Status::rejected, "the NPC is hostile"};
        std::vector<Outcome> outcomes;
        std::string detail{"recipe:"};
        bool applied{}, failed{};
        for (const auto& step : request.recipe_steps) {
            auto outcome = Outcome::skipped;
            if (std::ranges::all_of(step.needs, [&](std::size_t index) { return index < outcomes.size() && outcomes[index] == Outcome::applied; }))
                outcome = run(actor, *values, step);
            applied |= outcome == Outcome::applied;
            failed |= outcome == Outcome::failed;
            if (!outcomes.empty()) detail += ',';
            detail += outcome == Outcome::applied ? "applied" : outcome == Outcome::failed ? "failed" : outcome == Outcome::refused ? "refused" : "skipped";
            outcomes.push_back(outcome);
        }
        return {applied ? Status::succeeded : failed ? Status::failed : Status::rejected, std::move(detail)};
    }
};
} // namespace synth::adapters::commonlib
