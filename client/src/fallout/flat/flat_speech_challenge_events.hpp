#pragma once

#if !defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)
#error "Speech challenge events read flat 1.11.240 INFO conditions; VR never compiles them"
#endif

#include "fallout/commonlib_capture.hpp"
#include "core/event_witness.hpp"
#include "core/world_event.hpp"

#include <RE/C/Calendar.h>
#include <RE/E/ENUM_COMPARISON_CONDITION.h>
#include <RE/S/SCRIPT_OUTPUT.h>
#include <RE/T/TESConditionItem.h>
#include <RE/T/TESTopic.h>
#include <RE/T/TESTopicInfo.h>

#include <algorithm>
#include <array>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <map>
#include <optional>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters {

using namespace std::literals;

// Flat-only observer for player_speech_challenge (context.world_events.speech.v1): a Charisma speech challenge the
// player passed or failed. Fallout4.esm keeps the challenge level (INCC) on the player's choice INFO, which SYNTH never
// samples, and the result on the NPC's reply INFO as a GetSpeechChallengeSuccessLevel condition (== 1 success, == 0
// failure; about 750 vanilla INFOs). So, on the game pump:
//
// - note() runs once per new eligible NPC line from FlatVanillaDialogue and reads that INFO's own condition list. One
//   success or failure condition (AND, a literal value) makes one event naming the speaker; anything else is ignored.
// - A reply with no conditions at all is a failure only when it is the topic's lone fallback: every other INFO in its
//   topic is a success reply, the topic holds at most 16 INFOs and the reply borrows no shared response. Five
//   Fallout4.esm replies that also answer a non-challenge choice are skipped by ID; the rest of the pattern is a
//   failure line in 170 vanilla topics.
// - Lines for settle after a reset or a loading screen are dropped, and one INFO sends at most once per game hour.
// - poll() drains what waits into the world event batch as it has room.
//
// Engine reads are plain member reads of one INFO and its topic; no address IDs, hooks or writes. Never compiled for VR.
class FlatSpeechChallengeEvents final {
public:
    // Not granted, turned off, a new save or session retirement: forget the settle, dedupe and anything waiting.
    static void reset() noexcept {
        pending_.clear();
        recent_.clear();
        settled_ = false;
    }

    // Game pump only, after the server's speech_events grant: starts the load settle and appends what waits.
    static void poll(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto* ui = RE::UI::GetSingleton();
        if (!ui) return;
        if (!settled_ || ui->GetMenuOpen("LoadingMenu"sv)) {
            pending_.clear();
            settled_ = true;
            settle_until_ = now + settle;
        }
        while (!pending_.empty() && out.size() < core::world_event_capacity) {
            out.push_back(std::move(pending_.front()));
            pending_.pop_front();
        }
    }

    // Game pump only: one new eligible NPC line. Keeps an event when its INFO carries a speech challenge result.
    static void note(const core::DialogueLine& line, core::SnapshotClock::time_point now) {
        if (!settled_ || now < settle_until_ || pending_.size() >= core::world_event_capacity) return;
        auto* info = RE::TESForm::GetFormByID<RE::TESTopicInfo>(line.topic_info_form_id);
        if (!info || info->GetFormType() != RE::ENUM_FORM_ID::kINFO) return;
        auto outcome = result(*info);
        if (!outcome && fallback_failure(*info)) outcome = core::WorldSpeechOutcome::failed;
        if (!outcome) return;
        const auto* calendar = RE::Calendar::GetSingleton();
        const double hours = calendar ? static_cast<double>(calendar->GetHoursPassed()) : 0.0;
        if (const auto last = recent_.find(line.topic_info_form_id);
            last != recent_.end() && hours >= last->second && hours - last->second < quiet_hours) {
            REX::INFO("SYNTH speech challenge: info {:08X} repeated within a game hour, skipped", line.topic_info_form_id);
            return;
        }
        core::WorldEvent event;
        event.kind = core::WorldEventKind::player_speech_challenge;
        event.actor = core::WorldForm{line.speaker.form_id, line.speaker.origin_plugin,
            core::bound_reading_title(line.speaker.display_name)};
        event.outcome = *outcome;
        event.observed_at = now;
        event.serial = 1;  // Placeholder so valid() can judge the rest; the session stamps the real serial.
        if (!event.valid()) {
            REX::INFO("SYNTH speech challenge: info {:08X} speaker {:08X} has no usable name, skipped",
                line.topic_info_form_id, line.speaker.form_id);
            return;
        }
        event.serial = 0;
        recent_[line.topic_info_form_id] = hours;
        pending_.push_back(std::move(event));
        REX::INFO("SYNTH speech challenge: info {:08X} speaker {:08X} {}", line.topic_info_form_id, line.speaker.form_id,
            core::world_speech_outcome_name(*outcome));
    }

private:
    static constexpr auto settle = 10s;
    static constexpr double quiet_hours = 1.0;
    static constexpr std::size_t condition_limit = 64;
    static constexpr std::uint32_t topic_info_limit = 16;

    // The INFO's own GetSpeechChallengeSuccessLevel conditions, read as one result; none, OR-joined, global-valued or
    // contradicting ones give nothing.
    [[nodiscard]] static std::optional<core::WorldSpeechOutcome> result(const RE::TESTopicInfo& info) {
        static_assert(offsetof(RE::TESTopicInfo, objConditions) == 0x38);
        static_assert(offsetof(RE::TESConditionItem, data) == 0x08);
        static_assert(offsetof(RE::CONDITION_ITEM_DATA, functionData) == 0x10);
        using Compare = RE::ENUM_COMPARISON_CONDITION;
        std::optional<core::WorldSpeechOutcome> found;
        std::size_t seen = 0;
        for (const auto* item = info.objConditions.head; item; item = item->next) {
            if (++seen > condition_limit) return std::nullopt;
            const auto& data = item->data;
            if (data.functionData.function.get() != RE::SCRIPT_OUTPUT::kScript_GetSpeechChallengeSuccessLevel) continue;
            if (data.compareOr || data.valueIsGlobal) return std::nullopt;
            const float value = data.value;
            const auto compare = static_cast<Compare>(data.condition);
            std::optional<core::WorldSpeechOutcome> this_one;
            if ((compare == Compare::kEqual && value == 1.0f) || (compare == Compare::kGreaterThanEqual && value == 1.0f) ||
                (compare == Compare::kGreaterThan && value == 0.0f) || (compare == Compare::kNotEqual && value == 0.0f))
                this_one = core::WorldSpeechOutcome::succeeded;
            else if ((compare == Compare::kEqual && value == 0.0f) || (compare == Compare::kNotEqual && value == 1.0f) ||
                     (compare == Compare::kLessThan && value == 1.0f) || (compare == Compare::kLessThanEqual && value == 0.0f))
                this_one = core::WorldSpeechOutcome::failed;
            if (!this_one || (found && *found != *this_one)) return std::nullopt;
            found = this_one;
        }
        return found;
    }

    // True when an INFO with no conditions is its topic's lone fallback after success replies (see the class note).
    // An unloaded sibling, a listed or shared reply, or any other kind of sibling gives false.
    [[nodiscard]] static bool fallback_failure(const RE::TESTopicInfo& info) {
        static_assert(offsetof(RE::TESTopicInfo, parentTopic) == 0x20 && offsetof(RE::TESTopicInfo, dataInfo) == 0x30);
        static_assert(offsetof(RE::TESTopic, topicInfos) == 0x50 && offsetof(RE::TESTopic, numTopicInfos) == 0x60);
        // Fallout4.esm fallbacks that also answer a non-challenge player choice in the same topic.
        static constexpr std::array<std::uint32_t, 5> shared_replies{
            0x00078798, 0x0008EA2C, 0x0008EA66, 0x00091B7C, 0x001655CA};
        if (info.objConditions.head || info.dataInfo) return false;
        if (std::ranges::find(shared_replies, info.GetFormID()) != shared_replies.end()) return false;
        const auto* topic = info.parentTopic;
        if (!topic || topic->GetFormType() != RE::ENUM_FORM_ID::kDIAL || !topic->topicInfos ||
            topic->numTopicInfos < 2 || topic->numTopicInfos > topic_info_limit)
            return false;
        bool self = false;
        for (std::uint32_t i = 0; i < topic->numTopicInfos; ++i) {
            const auto* sibling = topic->topicInfos[i];
            if (!sibling) return false;
            if (sibling == &info) {
                self = true;
                continue;
            }
            if (sibling->GetFormType() != RE::ENUM_FORM_ID::kINFO ||
                result(*sibling) != core::WorldSpeechOutcome::succeeded)
                return false;
        }
        return self;
    }

    static inline std::deque<core::WorldEvent> pending_;
    static inline std::map<std::uint32_t, double> recent_;
    static inline bool settled_{};
    static inline core::SnapshotClock::time_point settle_until_{};
};

}  // namespace synth::adapters
