#pragma once
#include "fallout/commonlib_actions.hpp"
#include "presentation/dialogue_presentation.hpp"
#include <bit>
#include <chrono>
#include <unordered_map>

namespace synth::adapters::commonlib {
// Gesture idles (speech.gesture.v1, flat only). When a line whose caption carries a gesture starts playing or reading,
// its speaker plays that Fallout4.esm idle through SYNTHWait.GestureByFormIds (Actor.PlayIdle). At most one gesture per
// line and one per NPC every 10 s. A dead, unloaded, fighting, seated, busy or scene-held speaker is skipped. The VM sees
// only form IDs. In-game playback is unproven: an idle the behaviour graph refuses simply does not play.
class FlatGesture final {
    static constexpr auto kCooldown = std::chrono::seconds{10};
    inline static std::weak_ptr<const presentation::DialogueCaption> last_;
    inline static std::unordered_map<std::uint32_t, core::SnapshotClock::time_point> recent_;

    // Null when the speaker can gesture now; otherwise why not.
    static const char* refusal(const presentation::DialogueCaption::Gesture& gesture) {
        if (gesture.speaker_form_id == 0 || gesture.speaker_form_id == 0x14 || gesture.idle_form_id == 0 || menu_mode_active())
            return "owner or menu state";
        if (gesture.playthrough_id != playthrough_id()) return "playthrough changed";
        auto* speaker = RE::TESForm::GetFormByID<RE::Actor>(gesture.speaker_form_id);
        if (!speaker || speaker == RE::PlayerCharacter::GetSingleton() ||
            !plugin_name_equal(origin_plugin(*speaker), gesture.speaker_plugin))
            return "live speaker identity changed";
        if (speaker->IsDeleted() || speaker->IsDisabled() || speaker->IsDead(false) || !speaker->Get3D())
            return "speaker unavailable";
        const auto scene_flags = static_cast<std::uint32_t>(RE::Actor::BOOL_FLAGS::kScenePackage) |
            static_cast<std::uint32_t>(RE::Actor::BOOL_FLAGS::kIsInKillMove);
        if (!speaker->currentProcess || speaker->IsInCombat() || speaker->DoGetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal ||
            speaker->knockState != 0 || speaker->flyState != 0 || speaker->staggered || speaker->inSyncAnim ||
            speaker->interactingState != RE::INTERACTING_STATE::kNotInteracting || (speaker->niFlags.flags & scene_flags) != 0)
            return "speaker fighting, seated, busy or in a scene";
        return nullptr;
    }

public:
    // Game thread, once per frame, with the caption presented now.
    static void pump(const presentation::DialogueCaptions::Caption& caption, std::uint64_t generation, bool enabled, bool paused) {
        if (!caption || !caption->gesture || !enabled || paused || caption->generation != generation ||
            caption->cancellation.is_cancelled() || caption->scene_rejected() || caption == last_.lock()) return;
        const auto state = caption->delivery->load(std::memory_order_acquire);
        if (state != presentation::DialogueDelivery::playing && state != presentation::DialogueDelivery::reading) return;
        last_ = caption;
        const auto& gesture = *caption->gesture;
        const auto now = core::SnapshotClock::now();
        if (const auto found = recent_.find(gesture.speaker_form_id); found != recent_.end() && now - found->second < kCooldown)
            return;
        if (const auto* reason = refusal(gesture)) {
            REX::INFO("SYNTH gesture: {} on {:08X} skipped: {}", gesture.cue, gesture.speaker_form_id, reason);
            return;
        }
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        if (!vm || !vm->DispatchStaticCall("SYNTHWait", "GestureByFormIds", callback,
                std::bit_cast<std::int32_t>(gesture.speaker_form_id), std::bit_cast<std::int32_t>(gesture.idle_form_id))) {
            REX::WARN("SYNTH gesture: script dispatch rejected; check SYNTHWait.pex");
            return;
        }
        std::erase_if(recent_, [&](const auto& entry) { return now - entry.second >= kCooldown; });
        recent_[gesture.speaker_form_id] = now;
        REX::INFO("SYNTH gesture: {} on {:08X} (Fallout4.esm idle {:06X})", gesture.cue, gesture.speaker_form_id,
                  gesture.idle_form_id);
    }
};
}  // namespace synth::adapters::commonlib
