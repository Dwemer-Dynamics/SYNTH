#pragma once

#include "fallout/fallout_runtime.hpp"

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
#include "fallout/commonlib_capture.hpp"
#endif

#include <algorithm>
#include <array>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <exception>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters::commonlib {

// Fallout 4 Interact recipe catalog and native executor.
// Restores the NPC's own Health, crippled limbs, or Rads on the game thread.
// Each step is judged by reading the actor value before and after; nothing is assumed.
// The effect table and bounds mirror server/managers/InteractManager/InteractEffects.php 1:1.
class FlatInteractRecipe final {
public:
    using EffectId = runtime::RuntimeActionRequest::RecipeStep::Effect;

    struct EffectSpec final {
        EffectId id;
        std::string_view name;
        float min_value;
        float max_value;
        bool whole;
    };

    struct NamedStep final {
        EffectId effect{EffectId::heal};
        float value{0.0F};
        std::vector<std::size_t> needs{};
    };

    enum class Outcome : unsigned char { applied, failed, refused, skipped };

    static constexpr std::array<EffectSpec, 3> kEffects{{
        {EffectId::heal, "heal", 1.0F, 100.0F, false},
        {EffectId::restore_limbs, "restore_limbs", 1.0F, 100.0F, false},
        {EffectId::cure_rads, "cure_rads", 1.0F, 100.0F, false},
    }};

    [[nodiscard]] static constexpr const EffectSpec* find_effect(std::string_view name) noexcept {
        for (const auto& spec : kEffects) {
            if (spec.name == name) return &spec;
        }
        return nullptr;
    }

    [[nodiscard]] static constexpr const EffectSpec* find_effect(EffectId id) noexcept {
        for (const auto& spec : kEffects) {
            if (spec.id == id) return &spec;
        }
        return nullptr;
    }

    [[nodiscard]] static bool valid_value(const EffectSpec& spec, double value) noexcept {
        if (!std::isfinite(value)) return false;
        if (value < static_cast<double>(spec.min_value) || value > static_cast<double>(spec.max_value)) return false;
        if (spec.whole && std::floor(value) != value) return false;
        return true;
    }

    [[nodiscard]] static bool valid_effect_step(std::string_view name, double value) noexcept {
        const auto* spec = find_effect(name);
        return spec != nullptr && valid_value(*spec, value);
    }

    [[nodiscard]] static std::optional<NamedStep> make_step(std::string_view name, double value,
                                                            std::vector<std::size_t> needs = {}) {
        const auto* spec = find_effect(name);
        if (!spec || !valid_value(*spec, value)) return std::nullopt;
        return NamedStep{spec->id, static_cast<float>(value), std::move(needs)};
    }

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
private:
    using Status = runtime::RuntimeActionStatus;
    using Step = runtime::RuntimeActionRequest::RecipeStep;

    // A smaller delta is floating-point rounding, not an observed game effect.
    static constexpr float kRise = 0.05F;

    static Outcome restore_av(RE::Actor& actor, const RE::ActorValueInfo& value, float amount) {
        if (!std::isfinite(amount) || amount <= 0.0F) return Outcome::refused;
        const auto before = actor.GetActorValue(value);
        if (!std::isfinite(before)) return Outcome::failed;
        actor.RestoreActorValue(value, amount);
        const auto after = actor.GetActorValue(value);
        return std::isfinite(after) && after - before >= kRise ? Outcome::applied : Outcome::failed;
    }

public:
    static Outcome execute_effect(RE::Actor& actor, const RE::ActorValue& values, const NamedStep& step) {
        const auto* spec = find_effect(step.effect);
        if (!spec || !valid_value(*spec, static_cast<double>(step.value))) return Outcome::refused;

        const float value = step.value;
        switch (step.effect) {
        case EffectId::heal: {
            if (!values.health) return Outcome::failed;
            const float current = actor.GetActorValue(*values.health);
            const float permanent = actor.GetPermanentActorValue(*values.health);
            if (!std::isfinite(current) || !std::isfinite(permanent)) return Outcome::failed;
            if (current >= permanent) return Outcome::refused;
            return restore_av(actor, *values.health, value);
        }
        case EffectId::restore_limbs: {
            // The same limbs and the same crippled test as actor_condition_snapshot.
            const std::array<const RE::ActorValueInfo*, 6> limbs{
                values.perceptionCondition, values.enduranceCondition,
                values.leftAttackCondition, values.rightAttackCondition,
                values.leftMobiltyCondition, values.rightMobilityCondition};
            auto outcome = Outcome::refused;
            for (const auto* limb : limbs) {
                if (!limb) continue;
                const float base = actor.GetBaseActorValue(*limb);
                const float cur = actor.GetActorValue(*limb);
                if (!std::isfinite(base) || !std::isfinite(cur) || !(base > 0.0F) || !(cur <= 0.0F)) continue;
                const auto one = restore_av(actor, *limb, value);
                if (outcome != Outcome::applied) outcome = one;
            }
            return outcome;
        }
        case EffectId::cure_rads: {
            if (!values.rads) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.rads);
            if (!std::isfinite(before)) return Outcome::failed;
            if (before < kRise) return Outcome::refused;
            const float delta = std::min(before, value);
            if (!std::isfinite(delta) || delta < kRise) return Outcome::refused;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, *values.rads, -delta);
            const auto after = actor.GetActorValue(*values.rads);
            return std::isfinite(after) && before - after >= kRise ? Outcome::applied : Outcome::failed;
        }
        }
        return Outcome::refused;
    }

    static runtime::RuntimeActionResult apply_steps(RE::Actor& actor, const runtime::RuntimeActionRequest& request,
                                                    std::span<const NamedStep> steps) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* values = RE::ActorValue::GetSingleton();
        if (!player || &actor == player || request.action_id.empty() || request.cancellation.is_cancelled() ||
            steps.empty() || steps.size() > 5)
            return {Status::rejected, "the recipe has no live owner or no steps"};
        if (core::SnapshotClock::now() >= request.deadline) return {Status::timed_out, "the recipe expired before it ran"};
        if (!values || actor.IsDead(false) || actor.IsDeleted() || actor.IsDisabled() || !actor.Get3D() || !actor.currentProcess)
            return {Status::unavailable, "the NPC is dead, gone or not loaded"};
        if (actor.GetHostileToActor(player)) return {Status::rejected, "the NPC is hostile"};

        std::vector<Outcome> outcomes;
        outcomes.reserve(steps.size());
        std::string detail{"recipe:"};
        bool any_applied{}, any_failed{};
        for (const auto& step : steps) {
            auto outcome = Outcome::skipped;
            const bool deps_ok = std::ranges::all_of(step.needs, [&](std::size_t index) {
                return index < outcomes.size() && outcomes[index] == Outcome::applied;
            });
            if (deps_ok) {
                const auto* spec = find_effect(step.effect);
                if (!spec) {
                    outcome = Outcome::refused;
                } else {
                    try {
                        outcome = execute_effect(actor, *values, step);
                    } catch (const std::exception& error) {
                        REX::WARN("SYNTH FlatInteractRecipe step threw actor={:08X} effect={} error={}",
                                  actor.GetFormID(), spec->name, error.what());
                        outcome = Outcome::failed;
                    } catch (...) {
                        REX::WARN("SYNTH FlatInteractRecipe step threw actor={:08X} effect={} error=unknown",
                                  actor.GetFormID(), spec->name);
                        outcome = Outcome::failed;
                    }
                }
            }
            any_applied |= outcome == Outcome::applied;
            any_failed |= outcome == Outcome::failed;
            if (!outcomes.empty()) detail += ',';
            detail += outcome == Outcome::applied ? "applied" : outcome == Outcome::failed ? "failed" : outcome == Outcome::refused ? "refused" : "skipped";
            outcomes.push_back(outcome);
        }
        return {any_applied ? Status::succeeded : any_failed ? Status::failed : Status::rejected, std::move(detail)};
    }

    static runtime::RuntimeActionResult apply(RE::Actor& actor, const runtime::RuntimeActionRequest& request) {
        std::vector<NamedStep> steps;
        steps.reserve(request.recipe_steps.size());
        for (const auto& step : request.recipe_steps) {
            steps.push_back(NamedStep{step.effect, step.value, step.needs});
        }
        return apply_steps(actor, request, steps);
    }
#endif
};

}  // namespace synth::adapters::commonlib
