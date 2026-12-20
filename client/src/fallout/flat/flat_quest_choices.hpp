#pragma once

#include "core/quest_choices.hpp"
#include "fallout/flat/flat_vanilla_dialogue.hpp"
#include <RE/B/BGSScene.h>
#include <RE/B/BGSSceneActionPlayerDialogue.h>
#include <RE/D/DialogueMenu.h>
#include <RE/M/MenuTopicManager.h>
#include <RE/T/TESResponse.h>

namespace synth::adapters {

// Only simple, unconditional pairs are identifiable without rerunning the engine's
// conditions or guessing which member of a group won. Never write dialogue input.
class FlatQuestChoices final {
    using Choices = core::QuestChoices;

    static RE::TESTopicInfo* single(RE::TESTopic* topic, RE::TESQuest* quest) {
        if (!topic || topic->ownerQuest != quest || topic->IsDeleted() || topic->numTopicInfos != 1 ||
            !topic->topicInfos || topic->subtypeKeyword) return nullptr;
        auto* info = topic->topicInfos[0];
        using Flag = RE::TOPIC_INFO_DATA::TOPIC_INFO_FLAGS;
        if (!info || !info->GetFormID() || info->IsDeleted() || info->parentTopic != topic ||
            info->objConditions.head || info->dataInfo || info->IsRandom() || info->IsRandomEnd() ||
            info->IsSayOnce() || info->IsForceGreet() || info->resetGlobal || info->data.timeUntilReset ||
            (info->GetFormFlags() & RE::TESTopicInfo::kInfoGroup) ||
            info->data.flags.any(Flag::kInfoRefusal, Flag::kRequirePlayerActivation, Flag::kHasCapsData) ||
            !info->responses.head || info->responses.head->pNext) return nullptr;
        return info;
    }

    // Sample the stock hints once. A caption is only UI evidence, never proof of an INFO.
    static void readButtons(const RE::DialogueMenu& menu, Choices::Scene& scene) {
        using Value = Scaleform::GFx::Value;
        Value fade;
        if (!menu.menuObj.IsDisplayObject() || !menu.menuObj.GetMember("FadeHolder_mc", &fade) ||
            !fade.IsDisplayObject()) return;

        // The stock menu builds its hint list in player response order. Avoid the
        // private list and the unspecified order of the native shader targets.
        constexpr const char* names[]{"Positive", "Negative", "Neutral", "Question"};
        Value captions[4];
        bool disabled[4]{};
        for (unsigned i = 0; i < 4; ++i) {
            Value animation, holder, hint, visible, blocked;
            if (!fade.GetMember(names[i], &animation) || !animation.IsDisplayObject() ||
                !animation.GetMember("Holder", &holder) || !holder.IsDisplayObject() ||
                !holder.GetMember("Button_mc", &hint) || !hint.IsDisplayObject()) return;
            // Only the visibility getter tolerates an unbound hint.
            if (!hint.GetMember("ButtonVisible", &visible) || !visible.IsBoolean() || !visible.GetBoolean() ||
                !hint.GetMember("ButtonText", &captions[i]) || !captions[i].IsString() || !captions[i].GetString() ||
                !hint.GetMember("ButtonDisabled", &blocked) || !blocked.IsBoolean()) return;
            disabled[i] = blocked.GetBoolean();
        }
        for (auto& option : scene.options) {
            if (option.slot >= 4 || option.words != captions[option.slot].GetString()) continue;
            const auto matches = std::ranges::count_if(captions, [&](const Value& caption) {
                return option.words == caption.GetString();
            });
            if (matches == 1 && std::ranges::count(scene.options, option.words, &Choices::Option::words) == 1)
                option.button = !disabled[option.slot];
        }
    }

    static Choices::Scene capture() {
        if (!FlatVanillaDialogue::supported() || !commonlib::world_ready_for_capture() ||
            !FlatVanillaDialogue::player_dialogue_open()) return {};
        using namespace std::literals;
        auto* manager = RE::MenuTopicManager::GetSingleton();
        if (!manager || !manager->menuOpen || manager->shutMenu || manager->shuttingDown) return {};
        const auto ref = manager->speaker.get();
        auto* actor = ref ? ref->As<RE::Actor>() : nullptr;
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!actor || actor == player || actor->IsDeleted() || actor->IsDisabled() || !actor->Get3D() ||
            actor->IsDead(false) || player->IsDead(false) || actor->IsInCombat() || player->IsInCombat() ||
            actor->GetParentCell() != player->GetParentCell()) return {};
        auto* scene = actor->GetCurrentScene();
        if (!scene || !scene->parentQuest || scene->parentQuest->IsDeleted() || scene->actions.size() > 128) return {};
        auto* quest = scene->parentQuest;
        constexpr auto blocked = static_cast<std::uint16_t>(RE::QuestFlag::kCompleted) |
            static_cast<std::uint16_t>(RE::QuestFlag::kFailed) | static_cast<std::uint16_t>(RE::QuestFlag::kStageWait);
        if ((quest->data.flags & blocked) || !(quest->data.flags & static_cast<std::uint16_t>(RE::QuestFlag::kEnabled))) return {};
        Choices::Scene out{actor->GetFormID(), player->GetParentCell()->GetFormID(), scene->GetFormID(),
            quest->GetFormID(), scene->currentActivePhase, quest->currentStage, 0, {}};
        auto* ui = RE::UI::GetSingleton();
        if (!ui) return {};
        const auto menu = ui->GetMenu<RE::DialogueMenu>();
        if (!menu || ui->GetMenuOpen("LoadingMenu"sv)) return {};
        if (!menu->areButtonsShown) return out;
        if (!manager->allowInput || !menu->inputEventHandlingEnabled) return {};
        RE::BGSSceneActionPlayerDialogue* choice{};
        for (auto* action : scene->actions) {
            if (!action || action->GetActionType() != RE::SCENE_ACTION_TYPE::kPlayerDialogue ||
                action->status.get() != RE::BGSSceneAction::Status::kRunning) continue;
            if (choice) return {};
            choice = static_cast<RE::BGSSceneActionPlayerDialogue*>(action);
        }
        if (!choice || choice->flags.any(RE::BGSSceneAction::Flag::kUseDialogueSubtype,
            RE::BGSSceneAction::Flag::kPlayerUseDialogueSubtypePositive, RE::BGSSceneAction::Flag::kPlayerUseDialogueSubtypeNegative,
            RE::BGSSceneAction::Flag::kPlayerUseDialogueSubtypeNeutral, RE::BGSSceneAction::Flag::kPlayerUseDialogueSubtypeQuestion)) return {};
        out.action = choice->uniqueID;
        for (unsigned i = 0; i < 4; ++i) {
            if (choice->pResponseSubtypeKeywords[i] || choice->pNPCResponseSubtypeKeywords[i]) continue;
            auto* info = single(choice->responseTopics[i], quest);
            auto* reply = single(choice->pNPCResponseTopics[i], quest);
            if (!info || !reply || info == reply ||
                info->GetChallengeLevel() != RE::TESTopicInfo::CHARISMA_CHALLENGE_DIFFICULTY::kNone) continue;
            const std::string_view words = info->responses.head->responseText;
            if (words.empty() || words.size() > 240 || !json::detail::valid_utf8(words) ||
                std::ranges::any_of(words, [](unsigned char c) { return c < 32 || c == 127 || c == '<'; })) continue;
            for (unsigned j = 0; j < 4; ++j)
                if (i != j && (choice->responseTopics[j] == info->parentTopic ||
                    choice->pNPCResponseTopics[j] == reply->parentTopic)) return {};
            unsigned nextScene{};
            if (reply->IsStartSceneOnEnd() && !info->IsStartSceneOnEnd()) {
                auto* next = reply->GetScene();
                if (next && next != scene && !next->IsDeleted() && next->parentQuest == quest)
                    nextScene = next->GetFormID();
            }
            out.options.push_back({i, info->GetFormID(), reply->GetFormID(), std::string(words),
                nextScene, {}});
        }
        if (!out.options.empty()) readButtons(*menu, out);
        return out.options.empty() ? Choices::Scene{} : out;
    }

public:
    static void sample(Choices::Clock::time_point now, std::uint64_t generation, const FlatVanillaDialogue::Sample& line) {
        auto scene = capture();
        const auto reply = line.status == FlatVanillaDialogue::Status::present && line.eligible &&
            line.line.speaker.form_id == scene.speaker ? line.line.topic_info_form_id : 0u;
        // Do not interpret another speaker, an ineligible line or an unreadable sample as silence.
        const bool ambiguous = line.partial ||
            (line.status != FlatVanillaDialogue::Status::absent && !line.player_info && !reply);
        try {
            core::quest_choices.publish(now, generation, commonlib::playthrough_id(), std::move(scene), line.player_info, reply, ambiguous);
        } catch (const std::runtime_error&) {
            core::quest_choices.cancel();
        }
    }
};

} // namespace synth::adapters
