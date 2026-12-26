// Flat game-thread dialogue gestures. Resolve the retained speaker again at presentation.
#pragma once
#include "client/actor_locks.hpp"
#include "client/mouth_busy.hpp"
#include "fallout/commonlib_actions.hpp"
#include "fallout/flat/flat_speech_exclusion.hpp"
#include "presentation/dialogue_presentation.hpp"
#include <algorithm>
#include <cctype>
#include <chrono>
#include <span>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

namespace synth::adapters::commonlib {
class FlatGesture final {
    using Caption = presentation::DialogueCaptions::Caption;
    using Gesture = presentation::DialogueCaption::Gesture;
    static constexpr auto kCooldown = std::chrono::seconds{10};
    inline static std::uint64_t generation_{};
    inline static std::unordered_map<std::uint32_t, core::SnapshotClock::time_point> recent_, toasts_;

    // A valid wire form alone does not authorize an arbitrary idle.
    static bool reviewed(const Gesture& gesture) {
        if (gesture.idle_plugin != "Fallout4.esm") return false;
        switch (gesture.idle_form_id) {
        case 0x038C7B: return gesture.cue == "positive_response";
        case 0x038C7A: return gesture.cue == "negative_response";
        case 0x038C7C: return gesture.cue == "shrug";
        case 0x118013: return gesture.cue == "laugh";
        case 0x1E81AC: return gesture.cue == "hand_on_chin";
        case 0x1793E3: return gesture.cue == "point_far";
        case 0x1793E4: return gesture.cue == "point_left";
        case 0x1793E5: return gesture.cue == "point_right";
        case 0x1793E6: return gesture.cue == "point_back";
        case 0x1BA665: return gesture.cue == "greet";
        case 0x1793E7: return gesture.cue == "salute";
        case 0x10BA3A: return gesture.cue == "toast";
        case 0x141F3C: return gesture.cue == "applause";
        case 0x10F9C0: return gesture.cue == "triumph";
        case 0x189201: return gesture.cue == "admire";
        case 0x218566: return gesture.cue == "explain";
        default: return false;
        }
    }

    // An imported idle (speech.gesture.custom.v1) by plugin and local FormID, with `idle` set when it is playable. It must
    // work like the reviewed ones: a one-shot of the same human behaviour graph, with no parent branch or conditions, whose
    // file is a third-person human clip. Both the graph and the one-shot events are read from the reviewed records.
    static std::string_view inspect(std::string_view plugin, std::uint32_t local, RE::TESIdleForm*& idle) {
        idle = nullptr;
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data) return "plugin_missing";
        const auto* file = data->LookupModByName(plugin);
        if (!file || file->compileIndex == 0xFF) return "plugin_missing";
        const auto form_id = data->LookupFormID(local, plugin);
        auto* form = form_id ? RE::TESForm::GetFormByID(form_id) : nullptr;
        if (!form || form->IsDeleted() || !plugin_name_equal(origin_plugin(*form), plugin)) return "record_missing";
        auto* candidate = form->As<RE::TESIdleForm>();
        if (!candidate) return "not_idle";
        // HeadShakeYes, PointForward and IdleCheeringStanding: dyn_Activation, dyn_Flavor and dyn_DoNotInterrupt.
        bool one_shot{}, human{};
        for (const auto stock_id : {0x038C7BU, 0x1793E3U, 0x10BA3AU}) {
            const auto* stock = RE::TESForm::GetFormByID<RE::TESIdleForm>(stock_id);
            if (!stock || stock->behaviorGraphName.empty() || stock->animEventName.empty()) continue;
            human = human || plugin_name_equal(candidate->behaviorGraphName.c_str(), stock->behaviorGraphName.c_str());
            one_shot = one_shot || plugin_name_equal(candidate->animEventName.c_str(), stock->animEventName.c_str());
        }
        std::string path{candidate->animFileName.c_str()};
        std::ranges::transform(path, path.begin(), [](unsigned char ch) {
            return ch == '/' ? '\\' : static_cast<char>(std::tolower(ch));
        });
        if (!human || !one_shot || candidate->parentIdle || candidate->conditions.head ||
            !(path.starts_with("$(subgraph)\\") || path.contains("\\character\\animations\\"))) return "not_playable";
        idle = candidate;
        return "ok";
    }

    // Allow bipedal humanoid races (Human, Ghoul, Synth — e.g. Hancock, Nick Valentine, Curie) via ActorTypeNPC
    // keyword and canonical Fallout4.esm humanoid race FormIDs. attempt() also verifies actor.CanUseIdle(idle).
    [[nodiscard]] static bool is_bipedal_humanoid(const RE::Actor& actor) {
        if (!actor.race) return false;
        const auto race_id = actor.race->GetFormID();
        if (race_id == 0x00013746U || race_id == 0x000EAFB6U || // HumanRace, GhoulRace
            race_id == 0x000E8D09U || race_id == 0x0010BD65U) { // SynthGen1Race, SynthGen2Race
            return true;
        }
        if (actor.race->HasKeywordString("ActorTypeNPC")) return true;
        if (const auto* npc = actor.GetNPC(); npc && npc->HasKeywordString("ActorTypeNPC")) return true;
        return false;
    }

    // Refuse replaced bases, other saves, dynamic references and native scene or mouth owners.
    static RE::Actor* resolve(const presentation::DialogueCaption& line) {
        const auto& gesture = *line.gesture;
        const auto& owner = line.admission->actors.front();
        if (!owner.form_id || owner.form_id == 0x14 || owner.form_id >= 0xFF000000 || !owner.base_form_id ||
            owner.origin_plugin.empty() || owner.base_origin_plugin.empty() || owner.playthrough_id.empty() ||
            owner.form_id != gesture.speaker_form_id || owner.origin_plugin != gesture.speaker_plugin ||
            owner.playthrough_id != gesture.playthrough_id || !owner.session.same_owner(line.cancellation) ||
            client::MouthBusy::get().busy_or_contended(owner.form_id, line.generation) ||
            client::ActorLocks::get().animation_busy_or_contended(owner.form_id, line.generation)) return nullptr;
        try {
            if (owner.playthrough_id != playthrough_id()) return nullptr;
        } catch (const std::runtime_error&) {
            return nullptr;  // Save manager retired during the transition.
        }
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(owner.form_id);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!actor || !player || actor == player || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead(false) ||
            !actor->Get3D() || !is_bipedal_humanoid(*actor) ||
            !actor->currentProcess || !actor->currentProcess->middleHigh || !actor->GetParentCell() ||
            actor->GetParentCell() != player->GetParentCell() || player->IsDead(false) || player->IsInCombat() ||
            !(actor->GetPosition().GetDistance(player->GetPosition()) <= 3000.0F) ||
            !plugin_name_equal(origin_plugin(*actor), owner.origin_plugin)) return nullptr;
        auto* npc = actor->GetNPC();
        if (!npc || npc->GetFormID() != owner.base_form_id ||
            !plugin_name_equal(origin_plugin(*npc), owner.base_origin_plugin)) return nullptr;
        const bool in_scene_or_killmove = actor->boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage) ||
            actor->boolFlags.any(RE::Actor::BOOL_FLAGS::kSceneHeadtrackRotation) ||
            actor->boolFlags.any(RE::Actor::BOOL_FLAGS::kIsInKillMove);
        if (actor->IsInCombat() || actor->GetCurrentScene() || actor->IsTalking() || actor->talkingToPlayer ||
            !FlatSpeechExclusion::dialogue_check_available() || FlatSpeechExclusion::native_dialogue_playing(*actor) ||
            actor->lifeState || actor->knockState ||
            actor->flyState || actor->staggered || actor->inSyncAnim || actor->meleeAttackState ||
            actor->DoGetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal || in_scene_or_killmove ||
            actor->interactingState != RE::INTERACTING_STATE::kNotInteracting ||
            RE::PowerArmor::ActorInPowerArmor(*actor)) return nullptr;
        return actor;
    }

    // Submit once synchronously. Never queue a VM task that can outlive cancellation or stop someone else's idle.
    static void attempt(RE::Actor& actor, const presentation::DialogueCaption& line) {
        const auto& gesture = *line.gesture;
        const auto now = core::SnapshotClock::now();
        std::erase_if(recent_, [&](const auto& entry) { return now - entry.second >= kCooldown; });
        const bool toast = gesture.cue == "toast";
        if (toast) {
            std::erase_if(toasts_, [&](const auto& entry) { return now - entry.second >= std::chrono::seconds{60}; });
            if (toasts_.contains(gesture.speaker_form_id) || toasts_.size() >= 64) return;
        }
        const auto* process = actor.currentProcess->middleHigh;
        if (recent_.contains(gesture.speaker_form_id) || recent_.size() >= 64 || process->currentIdle ||
            process->furnitureIdle || process->currentFurniture || process->occupiedFurniture ||
            process->reservationSlot >= 0 || actor.weaponState != RE::WEAPON_STATE::kSheathed ||
            actor.IsSwimming() || actor.DoGetSprinting() || !(std::abs(actor.DoGetCurrentSpeed()) <= 0.1F)) return;
        const bool stock = reviewed(gesture);
        RE::TESIdleForm* idle{};
        if (stock) idle = RE::TESForm::GetFormByID<RE::TESIdleForm>(gesture.idle_form_id);
        else inspect(gesture.idle_plugin, gesture.idle_form_id, idle);
        // The wire pair authorizes a standing cheer. Prefer the standalone beer animation when installed.
        std::string_view plugin = gesture.idle_plugin;
        if (toast && stock) {
            auto* data = RE::TESDataHandler::GetSingleton();
            if (auto* chug = data ? data->LookupForm<RE::TESIdleForm>(0x04B661, "DLCNukaWorld.esm") : nullptr) {
                idle = chug;
                plugin = "DLCNukaWorld.esm";
            }
        }
        if (!idle || idle->IsDeleted() || !plugin_name_equal(origin_plugin(*idle), plugin) ||
            (idle->parentIdle && !(stock && gesture.cue == "laugh")) || !actor.CanUseIdle(idle) ||
            line.cancellation.is_cancelled() || !line.scene_ready(core::SnapshotClock::now())) return;
        recent_[gesture.speaker_form_id] = now;
        if (toast) toasts_[gesture.speaker_form_id] = now;
        const bool accepted = actor.currentProcess->PlayIdle(actor, idle, nullptr);
        REX::INFO("SYNTH gesture: {} on {:08X} accepted={}", gesture.cue, gesture.speaker_form_id, accepted);
    }

public:
    // Game RPC gesture.check: for each local FormID of `plugin`, whether an NPC can play it as an imported gesture.
    static std::vector<std::string_view> check(std::string_view plugin, std::span<const std::uint32_t> local_ids) {
        std::vector<std::string_view> states;
        RE::TESIdleForm* idle{};
        for (const auto local : local_ids) states.push_back(inspect(plugin, local, idle));
        return states;
    }
    // The one-shot idle and optional per-frame mouth accent share the same live speaker checks.
    static Caption pump(const Caption& caption, std::uint64_t generation, bool enabled, bool paused,
                        bool expressions, bool caption_accepted) {
        if (!enabled || generation_ != generation) {
            recent_.clear();
            toasts_.clear();
            generation_ = generation;
        }
        if (!enabled || paused || !caption || !caption->gesture || (caption->gesture_attempted && !expressions) ||
            !generation || caption->generation != generation || caption->cancellation.generation().value() != generation ||
            caption->cancellation.is_cancelled() || !caption->admission || !caption->admission->original ||
            caption->admission->original->generation().value() != generation ||
            caption->admission->original->variant() != core::RuntimeVariant::flat ||
            caption->admission->actors.empty() || !caption->scene_ready(core::SnapshotClock::now()) ||
            menu_mode_active()) return {};
        const auto state = caption->delivery->load(std::memory_order_acquire);
        if (state != presentation::DialogueDelivery::playing &&
            !(caption_accepted && state == presentation::DialogueDelivery::reading)) return {};
        const bool first = !std::exchange(caption->gesture_attempted, true);
        auto* actor = resolve(*caption);
        if (!actor) return {};
        if (first) attempt(*actor, *caption);
        return expressions ? caption : Caption{};
    }
};
}  // namespace synth::adapters::commonlib
