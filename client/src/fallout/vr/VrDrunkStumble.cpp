#include "fallout/vr/VrDrunkStumble.h"
#include "client/actor_locks.hpp"
#include "fallout/commonlib_actions.hpp"
#include "fallout/commonlib_capture.hpp"
#include "core/vr_native_context.hpp"

#include <F4SE/F4SE.h>
#include <RE/Fallout.h>
#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <chrono>
#include <cmath>
#include <random>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters {

namespace {

using Clock = core::SnapshotClock;

struct Entry final {
    integration::PromptTarget speaker;
    std::uint64_t sequence{};
    std::uint64_t until{};
    Clock::time_point next{};
};

std::vector<Entry> entries_;
std::vector<std::pair<std::uint32_t, std::uint64_t>> latest_;
std::uint64_t retired_through_{};
std::uint64_t generation_{};
std::uint64_t last_ticks_{};
Clock::time_point poll_at_{};

Clock::time_point next_attempt(Clock::time_point now) {
    static std::minstd_rand random{static_cast<unsigned>(now.time_since_epoch().count())};
    return now + std::chrono::seconds{std::uniform_int_distribution<int>{20, 50}(random)};
}

void observe_caption(const presentation::DialogueCaption& line, Clock::time_point now, std::uint64_t ticks) {
    if (!line.drunk_until_ticks || !line.admission || !line.admission->original ||
        line.admission->actors.empty() || !line.context_sequence)
        return;
    const auto& speaker = line.admission->actors.front();
    if (!speaker.form_id || speaker.form_id == 0x14u || speaker.form_id >= 0xFF000000u ||
        !speaker.base_form_id || speaker.origin_plugin.empty() || speaker.base_origin_plugin.empty())
        return;
    const auto sequence = line.context_sequence;
    auto recent = std::ranges::find_if(latest_, [&](const auto& item) { return item.first == speaker.form_id; });
    if (recent != latest_.end()) {
        if (sequence < recent->second) return;
        recent->second = sequence;
    } else {
        if (sequence <= retired_through_) return;
        if (latest_.size() >= 64) {
            const auto oldest = std::ranges::min_element(latest_, {}, [](const auto& item) { return item.second; });
            retired_through_ = (std::max)(retired_through_, oldest->second);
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
    if (!start || ticks < start || until <= ticks || until - start > 10'000'000ULL) {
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

// Reviewed Fallout4.esm standing drunk idle only. Uses verified VR IDs + vfuncs (never dereferences middleHigh).
void attempt_idle(RE::Actor& actor, RE::PlayerCharacter& player) {
    if (!actor.currentProcess || actor.currentProcess->GetOccupiedFurniture()) return;
    if (!actor.GetParentCell() || actor.GetParentCell() != player.GetParentCell() ||
        player.IsDead(false) || player.IsInCombat() ||
        !(actor.GetPosition().GetDistance(player.GetPosition()) <= 3000.0F) ||
        actor.IsInCombat() ||
        client::ActorLocks::get().is_animation_busy(actor.GetFormID(), generation_) ||
        (commonlib::conversation_hold_observer && commonlib::conversation_hold_observer(actor.GetFormID())) ||
        actor.GetCurrentScene() || actor.IsTalking() || actor.talkingToPlayer ||
        actor.DoGetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal || actor.lifeState != 0 ||
        actor.knockState || actor.flyState || actor.meleeAttackState || actor.staggered || actor.inSyncAnim ||
        actor.interactingState != RE::INTERACTING_STATE::kNotInteracting ||
        actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage,
                            RE::Actor::BOOL_FLAGS::kSceneHeadtrackRotation,
                            RE::Actor::BOOL_FLAGS::kIsInKillMove,
                            RE::Actor::BOOL_FLAGS::kUnderwater) ||
        actor.weaponState != RE::WEAPON_STATE::kSheathed || actor.DoGetSprinting() ||
        !(std::abs(actor.DoGetCurrentSpeed()) <= 0.1F) || RE::PowerArmor::ActorInPowerArmor(actor))
        return;
    auto* idle = RE::TESForm::GetFormByID<RE::TESIdleForm>(0x00083BE2u);
    if (!idle || idle->IsDeleted() || idle->parentIdle ||
        !commonlib::plugin_name_equal(commonlib::origin_plugin(*idle), "Fallout4.esm") ||
        std::string_view{idle->animEventName} != "IdleDrunkSlower" || !actor.CanUseIdle(idle))
        return;
    const bool accepted = actor.currentProcess->PlayIdle(actor, idle, nullptr);
    spdlog::info("SYNTHVR drunk idle: actor={:08X} accepted={}", actor.GetFormID(), accepted);
}

}  // namespace

void VrDrunkStumble::check_mappings() {
    const REL::Offset2ID mappings{};
    // Verified VR Address Library v1.14.0 IDs:
    // 1223707 Actor::CanUseIdle, 1446774 AIProcess::SetupSpecialIdle, 1162965 AIProcess::GetOccupiedFurniture,
    // 1176757 PowerArmor::ActorInPowerArmor, plus PlayerCharacter (303410), TESForm map/lock (422985, 691815,
    // 1573164), TESForm::GetFile (1376557), Calendar (1444952), UI::GetSingleton (548587).
    constexpr std::array<std::uint64_t, 11> ids{
        1223707u, 1446774u, 1162965u, 1176757u, 303410u, 422985u, 691815u, 1573164u, 1376557u, 1444952u, 548587u};
    const bool ok = std::ranges::all_of(ids, [&](std::uint64_t id) {
        return std::ranges::any_of(mappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; });
    });
    mapped_.store(ok, std::memory_order_release);
    core::vr_native_context::drunk_stumble.store(ok, std::memory_order_release);
    if (!ok) spdlog::warn("SYNTHVR drunk stumble unavailable: the VR address data lacks one of its IDs");
}

void VrDrunkStumble::pump(const presentation::DialogueCaptions::Caption& caption, std::uint64_t generation,
                          bool enabled, bool paused, bool playing) {
    if (!enabled || !mapped() || generation_ != generation) {
        entries_.clear();
        latest_.clear();
        retired_through_ = 0;
        generation_ = generation;
        last_ticks_ = 0;
    }
    if (!enabled || !mapped() || paused || !generation) return;
    const auto now = Clock::now();
    const bool fresh = caption && caption->drunk_until_ticks && !caption->stumble_observed &&
        caption->generation == generation && !caption->cancellation.is_cancelled() && !caption->scene_rejected();
    if (!fresh && (entries_.empty() || now < poll_at_)) return;
    const auto ticks = commonlib::game_time_ticks();
    if (!ticks || ticks < last_ticks_) entries_.clear();
    last_ticks_ = ticks;
    if (!ticks) return;
    if (fresh) {
        const auto state = caption->delivery->load(std::memory_order_acquire);
        if (state == presentation::DialogueDelivery::playing || state == presentation::DialogueDelivery::reading) {
            caption->stumble_observed = true;
            observe_caption(*caption, now, ticks);
        }
    }
    if (entries_.empty() || now < poll_at_) return;
    poll_at_ = now + std::chrono::seconds{1};
    auto* player = RE::PlayerCharacter::GetSingleton();
    std::string save;
    try {
        save = commonlib::playthrough_id();
    } catch (const std::runtime_error&) {
        entries_.clear();
        return;
    }
    for (auto it = entries_.begin(); it != entries_.end();) {
        auto& entry = *it;
        const auto& owner = entry.speaker;
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(owner.form_id);
        if (!player || owner.session.is_cancelled() || ticks >= entry.until || save != owner.playthrough_id ||
            !actor || actor == player || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead(false) ||
            !actor->Get3D() || !actor->race || actor->race->GetFormID() != 0x13746u ||
            !commonlib::plugin_name_equal(commonlib::origin_plugin(*actor), owner.origin_plugin)) {
            it = entries_.erase(it);
            continue;
        }
        auto* npc = actor->GetNPC();
        if (!npc || npc->GetFormID() != owner.base_form_id ||
            !commonlib::plugin_name_equal(commonlib::origin_plugin(*npc), owner.base_origin_plugin)) {
            it = entries_.erase(it);
            continue;
        }
        if (now >= entry.next) {
            entry.next = next_attempt(now);
            if (!caption && !playing && !commonlib::menu_mode_active()) attempt_idle(*actor, *player);
        }
        ++it;
    }
}

}  // namespace synth::adapters
