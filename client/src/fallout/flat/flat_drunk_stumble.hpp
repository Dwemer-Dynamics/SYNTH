// Flat game-thread owner of optional standing drunk idles. No engine object survives a frame.
#pragma once

#include "client/actor_locks.hpp"
#include "fallout/commonlib_actions.hpp"
#include "presentation/dialogue_presentation.hpp"

#include <random>

namespace synth::adapters::commonlib {
class FlatDrunkStumble final {
    using Clock = core::SnapshotClock;
    struct Entry {
        integration::PromptTarget speaker;
        std::uint64_t sequence, until;
        Clock::time_point next;
    };
    inline static std::vector<Entry> entries_;
    // Keep sequence ownership after a sober reply retires its timer. Eviction drops no stale-write guard.
    inline static std::vector<std::pair<std::uint32_t, std::uint64_t>> latest_;
    inline static std::uint64_t retired_through_{};
    inline static std::uint64_t generation_{}, last_ticks_{};
    inline static Clock::time_point poll_{};

    // Spread out nearby speakers and never catch up missed attempts.
    static Clock::time_point next_attempt(Clock::time_point now) {
        static std::minstd_rand random{static_cast<unsigned>(now.time_since_epoch().count())};
        return now + std::chrono::seconds{std::uniform_int_distribution<int>{20, 50}(random)};
    }

    // An ordinary sober reply revokes the prior expiry. Repeated lines keep the existing cooldown.
    static void observe(const presentation::DialogueCaption& line, Clock::time_point now, std::uint64_t ticks) {
        if (!line.drunk_until_ticks || !line.admission || !line.admission->original ||
            line.admission->actors.empty() || !line.context_sequence) return;
        const auto& speaker = line.admission->actors.front();
        if (!speaker.form_id || speaker.form_id == 0x14 || speaker.form_id >= 0xFF000000 ||
            !speaker.base_form_id || speaker.origin_plugin.empty() || speaker.base_origin_plugin.empty()) return;
        const auto sequence = line.context_sequence;
        auto recent = std::ranges::find_if(latest_, [&](const auto& item) { return item.first == speaker.form_id; });
        if (recent != latest_.end()) {
            if (sequence < recent->second) return;
            recent->second = sequence;
        } else {
            if (sequence <= retired_through_) return;
            if (latest_.size() >= 64) {
                const auto oldest = std::ranges::min_element(latest_, {}, [](const auto& item) { return item.second; });
                retired_through_ = std::max(retired_through_, oldest->second);
                latest_.erase(oldest);
            }
            latest_.emplace_back(speaker.form_id, sequence);
        }
        const auto found = std::ranges::find_if(entries_, [&](const auto& entry) {
            return entry.speaker.form_id == speaker.form_id;
        });
        if (found != entries_.end() && found->sequence > line.context_sequence) return;
        const auto start = line.admission->original->game_time_ticks();
        const auto until = *line.drunk_until_ticks;
        if (!start || ticks < start || until <= ticks || until - start > 10'000'000) {
            if (found != entries_.end()) entries_.erase(found);
            return;
        }
        if (found != entries_.end()) {
            *found = {speaker, line.context_sequence, until, found->next};
        } else {
            if (entries_.size() >= 16) entries_.erase(entries_.begin());
            entries_.push_back({speaker, line.context_sequence, until, next_attempt(now)});
        }
    }

    // Allow bipedal humanoid races (Human, Ghoul, Synth — e.g. Hancock, Nick Valentine) via ActorTypeNPC
    // keyword instead of restricting strictly to 0x13746 HumanRace.
    [[nodiscard]] static bool is_bipedal_humanoid(const RE::Actor& actor) {
        if (!actor.race) return false;
        if (actor.race->HasKeywordString("ActorTypeNPC")) return true;
        if (const auto* npc = actor.GetNPC(); npc && npc->HasKeywordString("ActorTypeNPC")) return true;
        const auto race_id = actor.race->GetFormID();
        return race_id == 0x00013746U || race_id == 0x000EAFB6U || // HumanRace, GhoulRace
               race_id == 0x000E8D09U || race_id == 0x0010BD65U;   // SynthGen1Race, SynthGen2Race
    }

    // The reviewed Fallout4.esm standing idle only. Leave combat, movement, scenes and other idles alone.
    static void attempt(RE::Actor& actor, RE::PlayerCharacter& player) {
        const auto* process = actor.currentProcess ? actor.currentProcess->middleHigh : nullptr;
        const bool in_scene_or_killmove = actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage) ||
            actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kSceneHeadtrackRotation) ||
            actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kIsInKillMove);
        if (!process || process->currentIdle || process->furnitureIdle || process->currentFurniture ||
            client::ActorLocks::get().animation_busy_or_contended(actor.GetFormID(), generation_) ||
            process->occupiedFurniture || process->reservationSlot >= 0 || !actor.GetParentCell() ||
            actor.GetParentCell() != player.GetParentCell() || player.IsDead(false) || player.IsInCombat() ||
            !(actor.GetPosition().GetDistance(player.GetPosition()) <= 3000.0F) ||
            actor.IsInCombat() || (conversation_hold_observer && conversation_hold_observer(actor.GetFormID())) ||
            actor.GetCurrentScene() || actor.IsTalking() || actor.talkingToPlayer ||
            actor.DoGetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal || actor.lifeState != 0 ||
            actor.knockState || actor.flyState || actor.meleeAttackState || actor.staggered || actor.inSyncAnim ||
            actor.interactingState != RE::INTERACTING_STATE::kNotInteracting || in_scene_or_killmove ||
            actor.weaponState != RE::WEAPON_STATE::kSheathed || actor.IsSwimming() || actor.DoGetSprinting() ||
            !(std::abs(actor.DoGetCurrentSpeed()) <= 0.1F) || RE::PowerArmor::ActorInPowerArmor(actor)) return;
        auto* idle = RE::TESForm::GetFormByID<RE::TESIdleForm>(0x00083BE2);
        if (!idle || idle->IsDeleted() || idle->parentIdle || !plugin_name_equal(origin_plugin(*idle), "Fallout4.esm") ||
            std::string_view{idle->animEventName} != "IdleDrunkSlower" || !actor.CanUseIdle(idle)) return;
        const bool accepted = actor.currentProcess->PlayIdle(actor, idle, nullptr);
        REX::INFO("SYNTH drunk idle: actor={:08X} accepted={}", actor.GetFormID(), accepted);
    }

public:
    // Poll once a second while tracking speakers, but admit short captions on their first presented frame.
    static void pump(const presentation::DialogueCaptions::Caption& caption, std::uint64_t generation,
                     bool enabled, bool paused, bool playing) {
        if (!enabled || generation_ != generation) {
            entries_.clear();
            latest_.clear();
            retired_through_ = 0;
            generation_ = generation;
            last_ticks_ = 0;
        }
        if (!enabled || paused || !generation) return;
        const auto now = Clock::now();
        const bool fresh = caption && caption->drunk_until_ticks && !caption->stumble_observed &&
            caption->generation == generation && !caption->cancellation.is_cancelled() && !caption->scene_rejected();
        if (!fresh && (entries_.empty() || now < poll_)) return;
        const auto ticks = game_time_ticks();
        if (!ticks || ticks < last_ticks_) entries_.clear();
        last_ticks_ = ticks;
        if (!ticks) return;
        if (fresh) {
            const auto state = caption->delivery->load(std::memory_order_acquire);
            if (state == presentation::DialogueDelivery::playing || state == presentation::DialogueDelivery::reading) {
                caption->stumble_observed = true;
                observe(*caption, now, ticks);
            }
        }
        if (entries_.empty() || now < poll_) return;
        poll_ = now + std::chrono::seconds{1};
        auto* player = RE::PlayerCharacter::GetSingleton();
        std::string save;
        try {
            save = playthrough_id();
        } catch (const std::runtime_error&) {
            // The save manager may retire before the next generation is visible.
            entries_.clear();
            return;
        }
        // Validate ownership before any idle attempt. Keep the cooldown even on a busy frame.
        for (auto it = entries_.begin(); it != entries_.end();) {
            auto& entry = *it;
            const auto& owner = entry.speaker;
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(owner.form_id);
            if (!player || owner.session.is_cancelled() || ticks >= entry.until || save != owner.playthrough_id ||
                !actor || actor == player || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead(false) ||
                !actor->Get3D() || !is_bipedal_humanoid(*actor) ||
                !plugin_name_equal(origin_plugin(*actor), owner.origin_plugin)) {
                it = entries_.erase(it);
                continue;
            }
            auto* npc = actor->GetNPC();
            if (!npc || npc->GetFormID() != owner.base_form_id ||
                !plugin_name_equal(origin_plugin(*npc), owner.base_origin_plugin)) {
                it = entries_.erase(it);
                continue;
            }
            if (now >= entry.next) {
                entry.next = next_attempt(now);
                if (!caption && !playing && !menu_mode_active()) attempt(*actor, *player);
            }
            ++it;
        }
    }
};
}  // namespace synth::adapters::commonlib
