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
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters::commonlib {

// Fallout 4 Interact effect catalog and native executor (CHIM 4 InteractEffects parity).
// Shares the single-source-of-truth 35-effect catalog in synth::runtime (mirrored 1:1 with
// server/managers/InteractManager/InteractEffects.php) and runs in both headless native tests
// and the Flat F4SE plugin build.
class FlatInteractRecipe final {
public:
    using EffectId = runtime::InteractEffectId;
    using Category = runtime::InteractEffectCategory;
    using EffectSpec = runtime::InteractEffectSpec;

    static constexpr const auto& kEffects = runtime::kInteractEffects;
    static constexpr std::uint32_t kMaxDuration = runtime::kInteractMaxDuration;

    struct NamedStep final {
        EffectId effect{EffectId::observe};
        float value{0.0F};
        std::vector<std::size_t> needs{};
        std::uint32_t duration{};
        std::string direction{};
        std::string axis{};
    };

    enum class Outcome : unsigned char { applied, failed, refused, skipped };

    [[nodiscard]] static constexpr const EffectSpec* find_effect(std::string_view name) noexcept {
        return runtime::find_interact_effect(name);
    }

    [[nodiscard]] static constexpr const EffectSpec* find_effect(EffectId id) noexcept {
        return runtime::find_interact_effect(id);
    }

    [[nodiscard]] static bool valid_value(const EffectSpec& spec, double value) noexcept {
        return runtime::valid_interact_value(spec, value);
    }

    [[nodiscard]] static constexpr bool valid_duration(const EffectSpec& spec, std::uint32_t duration) noexcept {
        return runtime::valid_interact_duration(spec, duration);
    }

    [[nodiscard]] static constexpr bool valid_direction(const EffectSpec& spec, std::string_view direction) noexcept {
        return runtime::valid_interact_direction(spec, direction);
    }

    [[nodiscard]] static constexpr bool valid_axis(const EffectSpec& spec, std::string_view axis) noexcept {
        return runtime::valid_interact_axis(spec, axis);
    }

    [[nodiscard]] static bool valid_effect_step(std::string_view name, double value, std::uint32_t duration = 0U,
                                                std::string_view direction = {}, std::string_view axis = {}) noexcept {
        const auto* spec = find_effect(name);
        return spec != nullptr && valid_value(*spec, value) && valid_duration(*spec, duration) &&
               valid_direction(*spec, direction) && valid_axis(*spec, axis);
    }

    [[nodiscard]] static std::optional<NamedStep> make_step(std::string_view name, double value,
                                                            std::vector<std::size_t> needs = {},
                                                            std::uint32_t duration = 0U,
                                                            std::string direction = {},
                                                            std::string axis = {}) {
        const auto* spec = find_effect(name);
        if (!spec || !valid_value(*spec, value) || !valid_duration(*spec, duration) ||
            !valid_direction(*spec, direction) || !valid_axis(*spec, axis))
            return std::nullopt;
        return NamedStep{spec->id, static_cast<float>(value), std::move(needs), duration,
                         std::move(direction), std::move(axis)};
    }

    // Computes a unit displacement vector for push/move relative to the player's heading (radians) and the actor-from-player
    // horizontal delta (target_dx, target_dy). Returns std::nullopt on non-finite inputs or unknown direction.
    [[nodiscard]] static std::optional<std::array<float, 3>> direction_vector(
        std::string_view direction, float heading, float target_dx, float target_dy, bool default_away) noexcept {
        if (!std::isfinite(heading) || !std::isfinite(target_dx) || !std::isfinite(target_dy)) return std::nullopt;
        const std::string_view effective = direction.empty() ? (default_away ? "away" : "forward") : direction;
        if (effective == "away" || effective == "toward") {
            const float sign = effective == "toward" ? -1.0F : 1.0F;
            const float len = std::hypot(target_dx, target_dy);
            if (std::isfinite(len) && len >= 0.01F) {
                return std::array<float, 3>{(target_dx / len) * sign, (target_dy / len) * sign, 0.0F};
            }
            return std::array<float, 3>{std::sin(heading) * sign, std::cos(heading) * sign, 0.0F};
        }
        if (effective == "forward") return std::array<float, 3>{std::sin(heading), std::cos(heading), 0.0F};
        if (effective == "back") return std::array<float, 3>{-std::sin(heading), -std::cos(heading), 0.0F};
        if (effective == "right") return std::array<float, 3>{std::cos(heading), -std::sin(heading), 0.0F};
        if (effective == "left") return std::array<float, 3>{-std::cos(heading), std::sin(heading), 0.0F};
        if (effective == "up") return std::array<float, 3>{0.0F, 0.0F, 1.0F};
        if (effective == "down") return std::array<float, 3>{0.0F, 0.0F, -1.0F};
        return std::nullopt;
    }

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
private:
    using Status = runtime::RuntimeActionStatus;
    using Step = runtime::RuntimeActionRequest::RecipeStep;

    // A smaller delta is floating-point rounding, not an observed game effect.
    static constexpr float kRise = 0.05F;
    static constexpr float kMultRise = 0.005F;
    static constexpr float kPi = 3.14159265358979323846F;
    static constexpr float kDegToRad = kPi / 180.0F;
    static constexpr float kMaxActorValueMagnitude = 1000000.0F;
    static constexpr float kMaxVerticalDisplacement = 64.0F;

    [[nodiscard]] static bool finite_point(const RE::NiPoint3& p) noexcept {
        return std::isfinite(p.x) && std::isfinite(p.y) && std::isfinite(p.z);
    }

    static Outcome restore_av(RE::Actor& actor, const RE::ActorValueInfo& value, float amount) {
        if (!std::isfinite(amount) || amount <= 0.0F) return Outcome::refused;
        const auto before = actor.GetActorValue(value);
        if (!std::isfinite(before)) return Outcome::failed;
        actor.RestoreActorValue(value, amount);
        const auto after = actor.GetActorValue(value);
        return std::isfinite(after) && after - before >= kRise ? Outcome::applied : Outcome::failed;
    }

    static Outcome damage_health_nonlethal(RE::Actor& actor, const RE::ActorValueInfo& health, float amount,
                                           float* actual_delta = nullptr) {
        if (!std::isfinite(amount) || amount <= 0.0F) return Outcome::refused;
        const auto before = actor.GetActorValue(health);
        if (!std::isfinite(before)) return Outcome::failed;
        const float max_damage = std::max(0.0F, before - 1.0F);
        if (max_damage < kRise) return Outcome::refused;
        const float applied_damage = std::min(amount, max_damage);
        if (!std::isfinite(applied_damage) || applied_damage < kRise) return Outcome::refused;
        actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, health, -applied_damage);
        const auto after = actor.GetActorValue(health);
        if (!std::isfinite(after) || before - after < kRise) return Outcome::failed;
        if (actual_delta) *actual_delta = before - after;
        return Outcome::applied;
    }

    static Outcome drain_ap_value(RE::Actor& actor, const RE::ActorValueInfo& ap, float amount,
                                  float* actual_delta = nullptr) {
        if (!std::isfinite(amount) || amount <= 0.0F) return Outcome::refused;
        const auto before = actor.GetActorValue(ap);
        if (!std::isfinite(before)) return Outcome::failed;
        if (before < kRise) return Outcome::refused;
        const float drain = std::min(amount, before);
        if (!std::isfinite(drain) || drain < kRise) return Outcome::refused;
        actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, ap, -drain);
        const auto after = actor.GetActorValue(ap);
        if (!std::isfinite(after) || before - after < kRise) return Outcome::failed;
        if (actual_delta) *actual_delta = before - after;
        return Outcome::applied;
    }

    static Outcome trigger_stagger(RE::Actor& actor, float magnitude) {
        if (!std::isfinite(magnitude)) return Outcome::refused;
        const float clamped = std::clamp(magnitude, 0.1F, 1.0F);
        (void)actor.SetGraphVariableFloat(RE::BSFixedString{"staggerMagnitude"}, clamped);
        (void)actor.SetGraphVariableFloat(RE::BSFixedString{"staggerDirection"}, 0.0F);
        return actor.NotifyAnimationGraphImpl(RE::BSFixedString{"staggerStart"}) ? Outcome::applied : Outcome::failed;
    }

    static Outcome clear_negative_av_modifiers(RE::Actor& actor, const RE::ActorValueInfo& info) {
        bool cleared = false;
        const float dmg = actor.GetModifier(RE::ACTOR_VALUE_MODIFIER::kDamage, info);
        if (std::isfinite(dmg) && dmg < -kRise) {
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, info, -dmg);
            cleared = true;
        }
        const float tmp = actor.GetModifier(RE::ACTOR_VALUE_MODIFIER::kTemporary, info);
        if (std::isfinite(tmp) && tmp < -kRise) {
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, info, -tmp);
            cleared = true;
        }
        return cleared ? Outcome::applied : Outcome::refused;
    }

    static Outcome disarm_weapon(RE::Actor& actor, std::uint32_t slot) {
        auto* equip_mgr = RE::ActorEquipManager::GetSingleton();
        if (!equip_mgr || !actor.inventoryList) return Outcome::failed;
        RE::BGSObjectInstance equipped{nullptr, nullptr};
        actor.GetEquippedItem(&equipped, RE::BGSEquipIndex{slot});
        if (!equipped.object || !equipped.object->Is(RE::ENUM_FORM_ID::kWEAP)) return Outcome::refused;

        std::uint32_t stack_index = 0xFFFFFFFFU;
        bool quest_bound = false;
        {
            const TryReadLock lock{actor.inventoryList->rwLock};
            if (!lock.owns_lock()) return Outcome::failed;
            std::size_t inspected = 0;
            for (auto& entry : actor.inventoryList->data) {
                if (++inspected > maximum_inventory_entries) break;
                if (entry.object != equipped.object) continue;
                std::uint32_t idx = 0;
                for (auto stack = entry.stackData; stack && idx < 64; stack = stack->nextStack, ++idx) {
                    if (!stack->IsEquipped()) continue;
                    quest_bound = entry.IsQuestObject(idx);
                    stack_index = idx;
                    break;
                }
                break;
            }
        }
        if (quest_bound) return Outcome::refused;
        const bool ok = equip_mgr->UnequipObject(&actor, &equipped, 1, nullptr, stack_index, false, false, true, true, nullptr);
        RE::BGSObjectInstance after{nullptr, nullptr};
        actor.GetEquippedItem(&after, RE::BGSEquipIndex{slot});
        if (after.object != equipped.object) return Outcome::applied;
        return ok ? Outcome::applied : Outcome::failed;
    }

    static Outcome unequip_slot(RE::Actor& actor, std::uint32_t slot) {
        auto* equip_mgr = RE::ActorEquipManager::GetSingleton();
        if (!equip_mgr || !actor.inventoryList) return Outcome::failed;

        RE::TESBoundObject* chosen_object = nullptr;
        RE::BSTSmartPointer<RE::ExtraDataList> chosen_extra{};
        std::uint32_t chosen_stack = 0;
        const bool biped_mode = slot >= 30U && slot <= 61U;
        const std::uint32_t slot_mask = biped_mode ? (1U << (slot - 30U)) : 0U;

        {
            const TryReadLock lock{actor.inventoryList->rwLock};
            if (!lock.owns_lock()) return Outcome::failed;
            std::size_t inspected = 0;
            std::uint32_t equipped_ordinal = 0;
            RE::TESBoundObject* fallback_object = nullptr;
            RE::BSTSmartPointer<RE::ExtraDataList> fallback_extra{};
            std::uint32_t fallback_stack = 0;

            for (auto& entry : actor.inventoryList->data) {
                if (++inspected > maximum_inventory_entries) break;
                if (!entry.object || (!entry.object->Is(RE::ENUM_FORM_ID::kARMO) && !entry.object->Is(RE::ENUM_FORM_ID::kWEAP)))
                    continue;
                std::uint32_t idx = 0;
                for (auto stack = entry.stackData; stack && idx < 64; stack = stack->nextStack, ++idx) {
                    if (!stack->IsEquipped() || entry.IsQuestObject(idx)) continue;
                    ++equipped_ordinal;
                    if (!fallback_object) {
                        fallback_object = entry.object;
                        fallback_extra = stack->extra;
                        fallback_stack = idx;
                    }
                    if (biped_mode) {
                        if (auto* armor = entry.object->As<RE::TESObjectARMO>();
                            armor && (armor->bipedModelData.bipedObjectSlots & slot_mask) != 0U) {
                            chosen_object = entry.object;
                            chosen_extra = stack->extra;
                            chosen_stack = idx;
                            break;
                        }
                    } else if (equipped_ordinal == slot) {
                        chosen_object = entry.object;
                        chosen_extra = stack->extra;
                        chosen_stack = idx;
                        break;
                    }
                }
                if (chosen_object) break;
            }
            if (!chosen_object) {
                chosen_object = fallback_object;
                chosen_extra = fallback_extra;
                chosen_stack = fallback_stack;
            }
        }
        if (!chosen_object) return Outcome::refused;
        const auto metadata = inventory_metadata(*chosen_object, chosen_extra);
        const RE::BGSObjectInstance instance{chosen_object, metadata ? metadata->instance.get() : nullptr};
        const bool ok = equip_mgr->UnequipObject(&actor, &instance, 1, nullptr, chosen_stack, false, false, true, true, nullptr);
        return ok ? Outcome::applied : Outcome::failed;
    }

public:
    static Outcome execute_effect(RE::Actor& actor, RE::PlayerCharacter& player, const RE::ActorValue& values,
                                  const NamedStep& step) {
        const auto* spec = find_effect(step.effect);
        if (!spec || !valid_value(*spec, static_cast<double>(step.value)) ||
            !valid_duration(*spec, step.duration) || !valid_direction(*spec, step.direction) ||
            !valid_axis(*spec, step.axis))
            return Outcome::refused;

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
        case EffectId::restore_ap: {
            if (!values.actionPoints) return Outcome::failed;
            const float current = actor.GetActorValue(*values.actionPoints);
            const float permanent = actor.GetPermanentActorValue(*values.actionPoints);
            if (!std::isfinite(current) || !std::isfinite(permanent)) return Outcome::failed;
            if (current >= permanent) return Outcome::refused;
            return restore_av(actor, *values.actionPoints, value);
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
        case EffectId::add_rads: {
            if (!values.rads) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.rads);
            if (!std::isfinite(before) || before >= kMaxActorValueMagnitude) return Outcome::failed;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, *values.rads, value);
            const auto after = actor.GetActorValue(*values.rads);
            return std::isfinite(after) && after - before >= kRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::neutralize_poison: {
            if (!values.poisonResistance) return Outcome::failed;
            return clear_negative_av_modifiers(actor, *values.poisonResistance);
        }
        case EffectId::extinguish: {
            if (!values.fireResistance) return Outcome::failed;
            return clear_negative_av_modifiers(actor, *values.fireResistance);
        }
        case EffectId::injure: {
            if (!values.health) return Outcome::failed;
            const auto result = damage_health_nonlethal(actor, *values.health, value);
            if (result == Outcome::applied) (void)trigger_stagger(actor, 0.25F);
            return result;
        }
        case EffectId::poison:
        case EffectId::burning: {
            if (!values.health) return Outcome::failed;
            return damage_health_nonlethal(actor, *values.health, value);
        }
        case EffectId::shock:
        case EffectId::frost: {
            if (!values.health) return Outcome::failed;
            const auto hp = damage_health_nonlethal(actor, *values.health, value);
            auto ap = Outcome::refused;
            if (values.actionPoints) ap = drain_ap_value(actor, *values.actionPoints, value);
            return (hp == Outcome::applied || ap == Outcome::applied) ? Outcome::applied
                 : (hp == Outcome::failed && ap == Outcome::failed)   ? Outcome::failed
                                                                      : Outcome::refused;
        }
        case EffectId::drain_ap: {
            if (!values.actionPoints) return Outcome::failed;
            return drain_ap_value(actor, *values.actionPoints, value);
        }
        case EffectId::absorb_health: {
            if (!values.health) return Outcome::failed;
            float drained = 0.0F;
            const auto result = damage_health_nonlethal(actor, *values.health, value, &drained);
            if (result == Outcome::applied && std::isfinite(drained) && drained > 0.0F) {
                player.RestoreActorValue(*values.health, drained);
            }
            return result;
        }
        case EffectId::absorb_ap: {
            if (!values.actionPoints) return Outcome::failed;
            float drained = 0.0F;
            const auto result = drain_ap_value(actor, *values.actionPoints, value, &drained);
            if (result == Outcome::applied && std::isfinite(drained) && drained > 0.0F) {
                player.RestoreActorValue(*values.actionPoints, drained);
            }
            return result;
        }
        case EffectId::stagger: {
            return trigger_stagger(actor, value);
        }
        case EffectId::knockdown: {
            return trigger_stagger(actor, 1.0F);
        }
        case EffectId::paralysis: {
            if (!values.paralysis) return trigger_stagger(actor, 1.0F);
            const auto before = actor.GetActorValue(*values.paralysis);
            if (!std::isfinite(before)) return Outcome::failed;
            if (before >= 1.0F) return Outcome::refused;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.paralysis, 1.0F);
            const auto after = actor.GetActorValue(*values.paralysis);
            return std::isfinite(after) && after >= 1.0F ? Outcome::applied : Outcome::failed;
        }
        case EffectId::release_paralysis: {
            if (!values.paralysis) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.paralysis);
            if (!std::isfinite(before) || before <= 0.0F) return Outcome::refused;
            const float tmp = actor.GetModifier(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.paralysis);
            if (std::isfinite(tmp) && tmp > 0.0F) {
                actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.paralysis, -tmp);
            }
            const float dmg = actor.GetModifier(RE::ACTOR_VALUE_MODIFIER::kDamage, *values.paralysis);
            if (std::isfinite(dmg) && dmg > 0.0F) {
                actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, *values.paralysis, -dmg);
            }
            const auto after = actor.GetActorValue(*values.paralysis);
            return std::isfinite(after) && after < before ? Outcome::applied : Outcome::failed;
        }
        case EffectId::kill: {
            if (actor.IsDead(false)) return Outcome::refused;
            if (actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kEssential, RE::Actor::BOOL_FLAGS::kProtected))
                return Outcome::refused;
            float hp = 100.0F;
            if (values.health) {
                const float raw_hp = actor.GetActorValue(*values.health);
                if (std::isfinite(raw_hp)) {
                    hp = std::clamp(raw_hp, 1.0F, kMaxActorValueMagnitude);
                }
            }
            actor.KillImpl(&player, hp + 1.0F, true, false);
            return actor.IsDead(false) ? Outcome::applied : Outcome::refused;
        }
        case EffectId::slow: {
            if (!values.speedMult) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.speedMult);
            if (!std::isfinite(before)) return Outcome::failed;
            const float max_drop = std::max(0.0F, before - 10.0F);
            if (max_drop < kRise) return Outcome::refused;
            const float drop = std::min(value, max_drop);
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.speedMult, -drop);
            const auto after = actor.GetActorValue(*values.speedMult);
            return std::isfinite(after) && before - after >= kRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::haste: {
            if (!values.speedMult) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.speedMult);
            if (!std::isfinite(before) || before >= kMaxActorValueMagnitude) return Outcome::failed;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.speedMult, value);
            const auto after = actor.GetActorValue(*values.speedMult);
            return std::isfinite(after) && after - before >= kRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::fortify_armor: {
            if (!values.damageResistance) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.damageResistance);
            if (!std::isfinite(before) || before >= kMaxActorValueMagnitude) return Outcome::failed;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.damageResistance, value);
            const auto after = actor.GetActorValue(*values.damageResistance);
            return std::isfinite(after) && after - before >= kRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::weaken_armor: {
            if (!values.damageResistance) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.damageResistance);
            if (!std::isfinite(before)) return Outcome::failed;
            const float drop = std::min(value, std::max(0.0F, before));
            if (drop < kRise) return Outcome::refused;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.damageResistance, -drop);
            const auto after = actor.GetActorValue(*values.damageResistance);
            return std::isfinite(after) && before - after >= kRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::fortify_weapon: {
            const auto* av = values.attackDamageMult ? values.attackDamageMult : values.meleeDamage;
            if (!av) return Outcome::failed;
            const auto before = actor.GetActorValue(*av);
            if (!std::isfinite(before) || before >= kMaxActorValueMagnitude) return Outcome::failed;
            const float delta = av == values.attackDamageMult ? (value / 100.0F) : value;
            if (!std::isfinite(delta)) return Outcome::refused;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *av, delta);
            const auto after = actor.GetActorValue(*av);
            return std::isfinite(after) && after - before >= kMultRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::weaken_weapon: {
            const auto* av = values.attackDamageMult ? values.attackDamageMult : values.meleeDamage;
            if (!av) return Outcome::failed;
            const auto before = actor.GetActorValue(*av);
            if (!std::isfinite(before)) return Outcome::failed;
            const float requested = av == values.attackDamageMult ? (value / 100.0F) : value;
            const float floor_val = av == values.attackDamageMult ? 0.1F : 0.0F;
            const float drop = std::min(requested, std::max(0.0F, before - floor_val));
            if (!std::isfinite(drop) || drop < kMultRise) return Outcome::refused;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *av, -drop);
            const auto after = actor.GetActorValue(*av);
            return std::isfinite(after) && before - after >= kMultRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::calm: {
            const bool was_fighting = actor.IsInCombat();
            if (was_fighting) actor.StopCombat();
            bool lowered_aggression = false;
            if (values.aggression) {
                const auto aggr = actor.GetActorValue(*values.aggression);
                if (std::isfinite(aggr) && aggr > 0.0F) {
                    actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.aggression, -aggr);
                    const auto after = actor.GetActorValue(*values.aggression);
                    lowered_aggression = std::isfinite(after) && after < aggr;
                }
            }
            if (was_fighting && !actor.IsInCombat()) return Outcome::applied;
            if (lowered_aggression) return Outcome::applied;
            return was_fighting ? Outcome::failed : Outcome::refused;
        }
        case EffectId::fear: {
            if (values.confidence) {
                const auto conf = actor.GetActorValue(*values.confidence);
                if (std::isfinite(conf) && conf > 0.0F) {
                    actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.confidence, -conf);
                }
            }
            const float flee_distance = 512.0F + static_cast<float>(std::min(step.duration, kMaxDuration)) * 16.0F;
            actor.InitiateFlee(&player, true, true, actor.IsInCombat(), nullptr, nullptr, 0.0F, flee_distance);
            return Outcome::applied;
        }
        case EffectId::frenzy: {
            if (!values.aggression) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.aggression);
            if (!std::isfinite(before)) return Outcome::failed;
            const float boost = std::clamp(value / 25.0F, 1.0F, 3.0F);
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.aggression, boost);
            actor.UpdateCombatControllerSettings();
            const auto after = actor.GetActorValue(*values.aggression);
            return std::isfinite(after) && after > before ? Outcome::applied : Outcome::failed;
        }
        case EffectId::disarm: {
            return disarm_weapon(actor, static_cast<std::uint32_t>(value));
        }
        case EffectId::unequip: {
            return unequip_slot(actor, static_cast<std::uint32_t>(value));
        }
        case EffectId::push: {
            const auto start = actor.GetPosition();
            const auto from = player.GetPosition();
            const float h = player.GetHeading();
            if (!finite_point(start) || !finite_point(from) || !std::isfinite(h)) return Outcome::failed;
            const auto dir = direction_vector(step.direction, h, start.x - from.x, start.y - from.y, true);
            if (!dir) return Outcome::refused;
            const float distance = value * 16.0F;
            const float dz = std::clamp((*dir)[2] * distance, -kMaxVerticalDisplacement, kMaxVerticalDisplacement);
            const RE::NiPoint3 dest{start.x + (*dir)[0] * distance, start.y + (*dir)[1] * distance, start.z + dz};
            if (!finite_point(dest)) return Outcome::failed;
            actor.SetPosition(dest, true);
            (void)trigger_stagger(actor, std::clamp(value / 10.0F, 0.2F, 1.0F));
            const auto now = actor.GetPosition();
            if (!finite_point(now)) return Outcome::failed;
            const float moved = std::sqrt((now.x - start.x) * (now.x - start.x) +
                                          (now.y - start.y) * (now.y - start.y) +
                                          (now.z - start.z) * (now.z - start.z));
            return std::isfinite(moved) && moved >= 1.0F ? Outcome::applied : Outcome::failed;
        }
        case EffectId::rotate: {
            if (!std::isfinite(value) || std::abs(value) < 0.01F) return Outcome::refused;
            const auto before_angles = actor.data.angle;
            if (!finite_point(before_angles)) return Outcome::failed;
            const float radians = value * kDegToRad;
            if (!std::isfinite(radians)) return Outcome::refused;
            const std::string_view axis = step.axis.empty() ? "z" : std::string_view{step.axis};
            if (axis == "z") {
                const float before = actor.GetHeading();
                if (!std::isfinite(before)) return Outcome::failed;
                const float next = before + radians;
                if (!std::isfinite(next)) return Outcome::failed;
                actor.SetHeading(next);
                const RE::NiPoint3 angles{before_angles.x, before_angles.y, next};
                actor.SetAngleOnReference(angles);
                const float after = actor.GetHeading();
                return std::isfinite(after) && std::abs(after - before) >= 0.001F ? Outcome::applied : Outcome::failed;
            }
            RE::NiPoint3 angles = before_angles;
            if (axis == "x") {
                angles.x += radians;
            } else if (axis == "y") {
                angles.y += radians;
            } else {
                return Outcome::refused;
            }
            if (!finite_point(angles)) return Outcome::failed;
            actor.SetAngleOnReference(angles);
            const auto after_angles = actor.data.angle;
            if (!finite_point(after_angles)) return Outcome::failed;
            const float delta = axis == "x" ? std::abs(after_angles.x - before_angles.x)
                                            : std::abs(after_angles.y - before_angles.y);
            return std::isfinite(delta) && delta >= 0.001F ? Outcome::applied : Outcome::failed;
        }
        case EffectId::move: {
            const auto start = actor.GetPosition();
            const auto from = player.GetPosition();
            const float h = player.GetHeading();
            if (!finite_point(start) || !finite_point(from) || !std::isfinite(h)) return Outcome::failed;
            const auto dir = direction_vector(step.direction, h, start.x - from.x, start.y - from.y, false);
            if (!dir) return Outcome::refused;
            const float dist = std::clamp(value, 1.0F, 256.0F);
            const float dz = std::clamp((*dir)[2] * dist, -kMaxVerticalDisplacement, kMaxVerticalDisplacement);
            const RE::NiPoint3 dest{start.x + (*dir)[0] * dist, start.y + (*dir)[1] * dist, start.z + dz};
            if (!finite_point(dest)) return Outcome::failed;
            actor.SetPosition(dest, true);
            const auto now = actor.GetPosition();
            if (!finite_point(now)) return Outcome::failed;
            const float moved = std::sqrt((now.x - start.x) * (now.x - start.x) +
                                          (now.y - start.y) * (now.y - start.y) +
                                          (now.z - start.z) * (now.z - start.z));
            return std::isfinite(moved) && moved >= 1.0F ? Outcome::applied : Outcome::failed;
        }
        case EffectId::observe: {
            return Outcome::applied;
        }
        }
        return Outcome::refused;
    }

    static Outcome execute_effect(RE::Actor& actor, RE::PlayerCharacter& player, const RE::ActorValue& values,
                                  EffectId effect, float value) {
        return execute_effect(actor, player, values, NamedStep{effect, value});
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
        const bool hostile = actor.GetHostileToActor(player);
        const bool any_hostile_allowed = std::ranges::any_of(steps, [](const NamedStep& s) {
            const auto* spec = find_effect(s.effect);
            return spec && spec->allow_hostile;
        });
        if (hostile && !any_hostile_allowed) return {Status::rejected, "the NPC is hostile"};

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
                if (!spec || (hostile && !spec->allow_hostile)) {
                    outcome = Outcome::refused;
                } else {
                    try {
                        outcome = execute_effect(actor, *player, *values, step);
                    } catch (...) {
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
            steps.push_back(NamedStep{step.effect, step.value, step.needs, step.duration, step.direction, step.axis});
        }
        return apply_steps(actor, request, steps);
    }
#endif
};

}  // namespace synth::adapters::commonlib
