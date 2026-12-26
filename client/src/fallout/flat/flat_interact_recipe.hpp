#pragma once

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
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
#include <vector>

namespace synth::adapters::commonlib {

// Fallout 4 Interact effect catalog and native executor (CHIM 4 InteractEffects parity).
// The effect table and bounds mirror server/managers/InteractManager/InteractEffects.php 1:1
// and are available in both headless native tests and the Flat F4SE plugin build.
class FlatInteractRecipe final {
public:
    enum class EffectId : std::uint8_t {
        // Restorative / Survival
        heal,
        restore_limbs,
        restore_ap,
        cure_rads,
        add_rads,
        neutralize_poison,
        extinguish,
        // Damage / Elemental / Combat
        injure,
        poison,
        burning,
        shock,
        frost,
        drain_ap,
        absorb_health,
        absorb_ap,
        stagger,
        knockdown,
        paralysis,
        release_paralysis,
        kill,
        // Buffs / Debuffs
        slow,
        haste,
        fortify_armor,
        weaken_armor,
        fortify_weapon,
        weaken_weapon,
        // AI / Behavioral / Social
        calm,
        fear,
        frenzy,
        // Equipment / Physical
        disarm,
        unequip,
        push,
        rotate,
        move,
        observe,
    };

    enum class Category : std::uint8_t {
        restorative,
        combat,
        buff_debuff,
        social_ai,
        equipment,
        physical,
    };

    struct EffectSpec final {
        EffectId id;
        std::string_view name;
        float min_value;
        float max_value;
        bool whole;
        Category category;
        bool allow_hostile;
    };

    struct NamedStep final {
        EffectId effect{EffectId::observe};
        float value{0.0F};
        std::vector<std::size_t> needs{};
    };

    enum class Outcome : unsigned char { applied, failed, refused, skipped };

    static constexpr std::array<EffectSpec, 35> kEffects{{
        // Restorative / Survival
        {EffectId::heal, "heal", 1.0F, 100.0F, false, Category::restorative, false},
        {EffectId::restore_limbs, "restore_limbs", 1.0F, 100.0F, false, Category::restorative, false},
        {EffectId::restore_ap, "restore_ap", 1.0F, 100.0F, false, Category::restorative, false},
        {EffectId::cure_rads, "cure_rads", 1.0F, 100.0F, false, Category::restorative, false},
        {EffectId::add_rads, "add_rads", 1.0F, 100.0F, false, Category::restorative, true},
        {EffectId::neutralize_poison, "neutralize_poison", 0.0F, 0.0F, true, Category::restorative, false},
        {EffectId::extinguish, "extinguish", 0.0F, 0.0F, true, Category::restorative, false},
        // Damage / Elemental / Combat
        {EffectId::injure, "injure", 1.0F, 100.0F, false, Category::combat, true},
        {EffectId::poison, "poison", 1.0F, 10.0F, false, Category::combat, true},
        {EffectId::burning, "burning", 1.0F, 10.0F, false, Category::combat, true},
        {EffectId::shock, "shock", 1.0F, 10.0F, false, Category::combat, true},
        {EffectId::frost, "frost", 1.0F, 10.0F, false, Category::combat, true},
        {EffectId::drain_ap, "drain_ap", 1.0F, 10.0F, false, Category::combat, true},
        {EffectId::absorb_health, "absorb_health", 1.0F, 10.0F, false, Category::combat, true},
        {EffectId::absorb_ap, "absorb_ap", 1.0F, 10.0F, false, Category::combat, true},
        {EffectId::stagger, "stagger", 0.0F, 1.0F, false, Category::combat, true},
        {EffectId::knockdown, "knockdown", 1.0F, 1.0F, true, Category::combat, true},
        {EffectId::paralysis, "paralysis", 1.0F, 1.0F, true, Category::combat, true},
        {EffectId::release_paralysis, "release_paralysis", 0.0F, 0.0F, true, Category::combat, false},
        {EffectId::kill, "kill", 0.0F, 0.0F, true, Category::combat, true},
        // Buffs / Debuffs
        {EffectId::slow, "slow", 1.0F, 50.0F, false, Category::buff_debuff, true},
        {EffectId::haste, "haste", 1.0F, 50.0F, false, Category::buff_debuff, false},
        {EffectId::fortify_armor, "fortify_armor", 1.0F, 100.0F, false, Category::buff_debuff, false},
        {EffectId::weaken_armor, "weaken_armor", 1.0F, 100.0F, false, Category::buff_debuff, true},
        {EffectId::fortify_weapon, "fortify_weapon", 1.0F, 50.0F, false, Category::buff_debuff, false},
        {EffectId::weaken_weapon, "weaken_weapon", 1.0F, 50.0F, false, Category::buff_debuff, true},
        // AI / Behavioral / Social
        {EffectId::calm, "calm", 1.0F, 100.0F, false, Category::social_ai, true},
        {EffectId::fear, "fear", 1.0F, 100.0F, false, Category::social_ai, true},
        {EffectId::frenzy, "frenzy", 1.0F, 100.0F, false, Category::social_ai, true},
        // Equipment / Physical
        {EffectId::disarm, "disarm", 0.0F, 1.0F, true, Category::equipment, true},
        {EffectId::unequip, "unequip", 1.0F, 100.0F, true, Category::equipment, true},
        {EffectId::push, "push", 1.0F, 10.0F, false, Category::physical, true},
        {EffectId::rotate, "rotate", -180.0F, 180.0F, false, Category::physical, true},
        {EffectId::move, "move", 1.0F, 256.0F, false, Category::physical, true},
        {EffectId::observe, "observe", 0.0F, 0.0F, true, Category::physical, true},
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
    static constexpr float kMultRise = 0.005F;
    static constexpr float kPi = 3.14159265358979323846F;
    static constexpr float kDegToRad = kPi / 180.0F;

    static Outcome restore_av(RE::Actor& actor, const RE::ActorValueInfo& value, float amount) {
        const auto before = actor.GetActorValue(value);
        if (!std::isfinite(before)) return Outcome::failed;
        actor.RestoreActorValue(value, amount);
        const auto after = actor.GetActorValue(value);
        return std::isfinite(after) && after - before >= kRise ? Outcome::applied : Outcome::failed;
    }

    static Outcome damage_health_nonlethal(RE::Actor& actor, const RE::ActorValueInfo& health, float amount,
                                           float* actual_delta = nullptr) {
        const auto before = actor.GetActorValue(health);
        if (!std::isfinite(before)) return Outcome::failed;
        const float max_damage = std::max(0.0F, before - 1.0F);
        if (max_damage < kRise) return Outcome::refused;
        const float applied_damage = std::min(amount, max_damage);
        actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, health, -applied_damage);
        const auto after = actor.GetActorValue(health);
        if (!std::isfinite(after) || before - after < kRise) return Outcome::failed;
        if (actual_delta) *actual_delta = before - after;
        return Outcome::applied;
    }

    static Outcome drain_ap_value(RE::Actor& actor, const RE::ActorValueInfo& ap, float amount,
                                  float* actual_delta = nullptr) {
        const auto before = actor.GetActorValue(ap);
        if (!std::isfinite(before)) return Outcome::failed;
        if (before < kRise) return Outcome::refused;
        const float drain = std::min(amount, before);
        actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, ap, -drain);
        const auto after = actor.GetActorValue(ap);
        if (!std::isfinite(after) || before - after < kRise) return Outcome::failed;
        if (actual_delta) *actual_delta = before - after;
        return Outcome::applied;
    }

    static Outcome trigger_stagger(RE::Actor& actor, float magnitude) {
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
                                  EffectId effect, float value) {
        const auto* spec = find_effect(effect);
        if (!spec || !valid_value(*spec, static_cast<double>(value))) return Outcome::refused;

        switch (effect) {
        case EffectId::heal: {
            if (!values.health) return Outcome::failed;
            if (actor.GetActorValue(*values.health) >= actor.GetPermanentActorValue(*values.health)) return Outcome::refused;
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
                if (!limb || !(actor.GetBaseActorValue(*limb) > 0.0F) || !(actor.GetActorValue(*limb) <= 0.0F)) continue;
                const auto one = restore_av(actor, *limb, value);
                if (outcome != Outcome::applied) outcome = one;
            }
            return outcome;
        }
        case EffectId::restore_ap: {
            if (!values.actionPoints) return Outcome::failed;
            if (actor.GetActorValue(*values.actionPoints) >= actor.GetPermanentActorValue(*values.actionPoints))
                return Outcome::refused;
            return restore_av(actor, *values.actionPoints, value);
        }
        case EffectId::cure_rads: {
            if (!values.rads) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.rads);
            if (!std::isfinite(before)) return Outcome::failed;
            if (before < kRise) return Outcome::refused;
            const float delta = std::min(before, value);
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, *values.rads, -delta);
            const auto after = actor.GetActorValue(*values.rads);
            return std::isfinite(after) && before - after >= kRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::add_rads: {
            if (!values.rads) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.rads);
            if (!std::isfinite(before)) return Outcome::failed;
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
            if (result == Outcome::applied && drained > 0.0F) {
                player.RestoreActorValue(*values.health, drained);
            }
            return result;
        }
        case EffectId::absorb_ap: {
            if (!values.actionPoints) return Outcome::failed;
            float drained = 0.0F;
            const auto result = drain_ap_value(actor, *values.actionPoints, value, &drained);
            if (result == Outcome::applied && drained > 0.0F) {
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
            const float hp = values.health ? std::max(actor.GetActorValue(*values.health), 1.0F) : 100.0F;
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
            if (!std::isfinite(before)) return Outcome::failed;
            actor.ModActorValue(RE::ACTOR_VALUE_MODIFIER::kTemporary, *values.speedMult, value);
            const auto after = actor.GetActorValue(*values.speedMult);
            return std::isfinite(after) && after - before >= kRise ? Outcome::applied : Outcome::failed;
        }
        case EffectId::fortify_armor: {
            if (!values.damageResistance) return Outcome::failed;
            const auto before = actor.GetActorValue(*values.damageResistance);
            if (!std::isfinite(before)) return Outcome::failed;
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
            if (!std::isfinite(before)) return Outcome::failed;
            const float delta = av == values.attackDamageMult ? (value / 100.0F) : value;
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
            if (drop < kMultRise) return Outcome::refused;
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
                    lowered_aggression = actor.GetActorValue(*values.aggression) < aggr;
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
            actor.InitiateFlee(&player, true, true, actor.IsInCombat(), nullptr, nullptr, 0.0F, 512.0F);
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
            float dx = start.x - from.x;
            float dy = start.y - from.y;
            const float len = std::hypot(dx, dy);
            if (!std::isfinite(len) || len < 0.01F) {
                const float h = player.GetHeading();
                dx = std::sin(h);
                dy = std::cos(h);
            } else {
                dx /= len;
                dy /= len;
            }
            const float distance = value * 16.0F;
            const RE::NiPoint3 dest{start.x + dx * distance, start.y + dy * distance, start.z};
            actor.SetPosition(dest, true);
            (void)trigger_stagger(actor, std::clamp(value / 10.0F, 0.2F, 1.0F));
            const auto now = actor.GetPosition();
            return std::hypot(now.x - start.x, now.y - start.y) >= 1.0F ? Outcome::applied : Outcome::failed;
        }
        case EffectId::rotate: {
            if (std::abs(value) < 0.01F) return Outcome::refused;
            const float before = actor.GetHeading();
            if (!std::isfinite(before)) return Outcome::failed;
            const float next = before + value * kDegToRad;
            actor.SetHeading(next);
            const RE::NiPoint3 angles{actor.data.angle.x, actor.data.angle.y, next};
            actor.SetAngleOnReference(angles);
            return std::abs(actor.GetHeading() - before) >= 0.001F ? Outcome::applied : Outcome::failed;
        }
        case EffectId::move: {
            const auto start = actor.GetPosition();
            const float h = player.GetHeading();
            const float dist = std::clamp(value, 1.0F, 256.0F);
            const RE::NiPoint3 dest{start.x + std::sin(h) * dist, start.y + std::cos(h) * dist, start.z};
            actor.SetPosition(dest, true);
            const auto now = actor.GetPosition();
            return std::hypot(now.x - start.x, now.y - start.y) >= 1.0F ? Outcome::applied : Outcome::failed;
        }
        case EffectId::observe: {
            return Outcome::applied;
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
                    outcome = execute_effect(actor, *player, *values, step.effect, step.value);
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
            const auto id = step.effect == Step::Effect::heal ? EffectId::heal : EffectId::restore_limbs;
            steps.push_back(NamedStep{id, step.value, step.needs});
        }
        return apply_steps(actor, request, steps);
    }
#endif
};

}  // namespace synth::adapters::commonlib
