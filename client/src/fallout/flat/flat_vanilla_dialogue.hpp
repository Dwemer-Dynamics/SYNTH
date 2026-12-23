#pragma once

#if !defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)
#error "Vanilla dialogue observation requires the independently audited flat 1.11.240 ABI"
#endif

#include "fallout/commonlib_capture.hpp"
#include "fallout/flat/flat_silent_lines.hpp"
#include "fallout/flat/flat_speech_exclusion.hpp"
#include "core/event_witness.hpp"
#include "protocol/json.hpp"

#include <RE/D/DIALOGUE_SUBTYPE.h>
#include <RE/D/DIALOGUE_TYPE.h>
#include <RE/T/TESTopic.h>
#include <RE/T/TESTopicInfo.h>

#include <array>
#include <cmath>
#include <cstring>
#include <optional>
#include <string_view>
#include <vector>

namespace synth::adapters {

// Read-only game-pump sampler of the NPC line Fallout itself selected for subtitle display. Audited
// 1.11.240 (docs/design/VANILLA-DIALOGUE-WITNESSES.md): selection RVA 107E520 picks one in-range priority
// entry, stores its handle in currentSpeaker and publishes that entry's text through the source
// display value (+30/+38, active +40, spin lock +48) under the manager write lock. Retained or
// out-of-range entries are never treated as spoken; only the entry matching both currentSpeaker
// and the source text, backed by an INFO and the speaker's dialogue sound the audio manager reports as
// playing (not proof of audibility), qualifies. Text scans are bounded under the native locks.
// SYNTH writes only the HUD sink, never this source. No hooks, writes, waits or engine pointers escape.
class FlatVanillaDialogue final {
public:
    // excluded: a positively read line whose speaker is the player or not an actor; it ends NPC residency.
    enum class Status : unsigned char { unavailable, absent, excluded, present };
    struct Sample final {
        Status status{Status::unavailable};
        bool partial{}; // A missing half of a subtitle cannot establish silence between quest lines.
        unsigned player_info{}; // Identity only, never forwarded as an NPC line.
        std::string player_text; // The player's line on screen, for Voice My Dialogue Choices only.
        bool player_goodbye{}; // That line belongs to a goodbye topic.
        bool eligible{}; // A present but ineligible line still occupies residency; it is never delivered.
        core::DialogueLine line;
        std::string_view topic_kind{"misc"};
        std::string dub_voice; // Empty on any conflict or incomplete source evidence.
        std::optional<bool> silent; // Voice Silent Game Lines only: whether the line has no voice; empty when unknown.
    };
    struct Witnesses final {
        std::vector<core::ActorSnapshot> actors; // Speaker first, then witnesses.
        core::DialogueLine line;
        std::vector<core::WitnessIdentity> witnesses;
        core::SceneIdentity scene; // The speaker's physical cell as copied during collection.
        bool interior{};
    };

    [[nodiscard]] static bool supported() {
        if (attempted_) return verified_;
        attempted_ = true;
        const auto module = REX::FModule::GetExecutingModule();
        if (module.GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) return false;
        const auto base = module.GetBaseAddress();
        // Selection entry: takes the manager lock and reads the array size; clear entry: the source display layout.
        constexpr std::array<unsigned char, 32> selection{
            0x41,0x55,0x48,0x83,0xEC,0x60,0x4C,0x8B,0xE9,0x48,0x8D,0x0D,0x68,0x50,0x29,0x02,
            0xE8,0x4B,0xAF,0x5D,0x00,0x41,0x83,0x7D,0x18,0x00,0xC6,0x44,0x24,0x70,0x01,0x0F};
        constexpr std::array<unsigned char, 32> clear{
            0x40,0x53,0x48,0x83,0xEC,0x20,0x48,0x8D,0x59,0x20,0x48,0x89,0x7C,0x24,0x38,0x48,
            0x8B,0xF9,0x48,0x8B,0xCB,0xE8,0x86,0xE7,0x1A,0xFF,0x80,0x7F,0x18,0x00,0x74,0x28};
        REL::Relocation<RE::SubtitleManager**> singleton{RE::ID::SubtitleManager::Singleton};
        REL::Relocation<RE::BSReadWriteLock*> lock{RE::ID::SubtitleManager::RWLock};
        if (singleton.address() != base + 0x30E8B08 || lock.address() != base + 0x3313598 ||
            std::memcmp(reinterpret_cast<const void*>(base + 0x107E520), selection.data(), selection.size()) != 0 ||
            std::memcmp(reinterpret_cast<const void*>(base + 0x107EF20), clear.data(), clear.size()) != 0) {
            REX::WARN("SYNTH vanilla dialogue unavailable: subtitle manager ABI differs from the audited 1.11.240 build");
            return false;
        }
        verified_ = true;
        return true;
    }

    // Use Fallout's type/subtype pair. Some detection transitions describe combat.
    [[nodiscard]] static constexpr std::string_view topic_kind(RE::DIALOGUE_TYPE type, RE::DIALOGUE_SUBTYPE subtype) noexcept {
        using Type = RE::DIALOGUE_TYPE;
        using Sub = RE::DIALOGUE_SUBTYPE;
        switch (type) {
        case Type::kCombat:
            switch (subtype) {
            case Sub::kCombat_Attack:
            case Sub::kCombat_Power_Attack:
            case Sub::kCombat_Bash:
            case Sub::kCombat_Hit:
            case Sub::kCombat_Flee:
            case Sub::kCombat_Bleed_Out:
            case Sub::kCombat_Avoid_Threat:
            case Sub::kCombat_Death:
            case Sub::kCombat_Block:
            case Sub::kCombat_Taunt:
            case Sub::kCombat_Ally_Killed:
            case Sub::kCombat_Yield:
            case Sub::kCombat_Accept_Yield:
                return "combat";
            default: return "misc";
            }
        case Type::kDetection:
            switch (subtype) {
            case Sub::kDetection_Alert_To_Combat:
            case Sub::kDetection_Normal_To_Combat:
            case Sub::kDetection_Combat_To_Normal:
            case Sub::kDetection_Combat_To_Lost:
            case Sub::kDetection_Lost_To_Combat:
            case Sub::kDetection_Detect_Friend_Die:
                return "combat";
            case Sub::kDetection_Normal_To_Alert:
            case Sub::kDetection_Alert_To_Normal:
            case Sub::kDetection_Lost_To_Normal:
                return "detection";
            default: return "misc";
            }
        case Type::kMiscellaneous:
            switch (subtype) {
            case Sub::kMisc_Observe_Combat:
            case Sub::kMisc_Combat_Grunt:
            case Sub::kMisc_Player_Action_Swing_Melee_Weapon:
            case Sub::kMisc_Player_Action_Shoot_Bow:
                return "combat";
            case Sub::kMisc_Corpse:
            case Sub::kMisc_Pursue_Idle:
                return "detection";
            case Sub::kMisc_Hello:
            case Sub::kMisc_Goodbye:
                return "hello";
            default: return "misc";
            }
        case Type::kPlayerDialogue:
            return subtype == Sub::kPlayerDialogue_Force_Greet ? "hello" : "misc";
        case Type::kSceneDialogue:
            return subtype == Sub::kSceneDialogue_Custom ? "scene" : "misc";
        default: return "misc";
        }
    }

    // One nonblocking manager read lease and one source spin-lock attempt. Contention is unavailable, never absence.
    [[nodiscard]] static Sample sample(bool check_dub = false, bool check_silent = false) {
        using Display = RE::BSTValueEventSource<RE::HUDSubtitleDisplayEvent>;
        static_assert(offsetof(RE::SubtitleManager, subtitlePriorityArray) == 0x08);
        static_assert(offsetof(RE::SubtitleManager, currentSpeaker) == 0x20);
        static_assert(offsetof(RE::SubtitleManager, subtitleDisplayData) == 0x28);
        static_assert(offsetof(Display, optionalValue) == 0x08 && offsetof(Display, dataLock) == 0x20);
        Sample result;
        if (!supported() || !commonlib::world_ready_for_capture()) return result;
        auto* manager = RE::SubtitleManager::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!manager || !player) return result;
        decltype(manager->currentSpeaker) handle;
        const RE::TESTopicInfo* info{};
        {
            const commonlib::TryReadLock lease{RE::SubtitleManager::GetRWLock()};
            if (!lease.owns_lock()) return result;
            const auto current = manager->currentSpeaker;
            commonlib::TrySpinLock display{manager->subtitleDisplayData.dataLock};
            if (!display.owns_lock()) return result;
            const auto& shown = manager->subtitleDisplayData.optionalValue;
            if (!current || !shown) {
                result.partial = current || shown;
                result.status = Status::absent;
                return result;
            }
            const auto text = bounded(shown->subtitleText.c_str());
            const auto& entries = manager->subtitlePriorityArray;
            if (!text || text->empty() || entries.size() > 32) return result; // Oversized is unavailable, never absence.
            const RE::SubtitleInfo* selected{};
            for (const auto& entry : entries) {
                if (entry.speaker != current || bounded(entry.subtitleText.c_str()) != text) continue;
                if (selected) return result; // Two candidates for one displayed line are ambiguous.
                selected = &entry;
            }
            // A stale source value after a settings change matches no current entry: unavailable, not absence.
            if (!selected || !selected->topicInfo) return result;
            info = selected->topicInfo;
            if (info->GetFormType() != RE::ENUM_FORM_ID::kINFO) return result;
            result.line.text.assign(*text);
            result.line.topic_info_form_id = info->GetFormID();
            handle = current; // Copied under the leases; native file and handle lookups run after both are released.
        }
        result.line.topic_info_plugin = commonlib::origin_plugin(*info);
        const RE::NiPointer<RE::TESObjectREFR> speaker = handle.get();
        if (!speaker) return result; // An unresolved handle is unknown, not a known non-NPC line.
        auto* actor = speaker->As<RE::Actor>();
        if (!actor || actor == player) {
            // Player-voiced or non-actor lines are outside this slice, but they are a positive transition.
            if (actor == player) {
                result.player_info = info->GetFormID();
                result.player_text = std::move(result.line.text);
                const auto* topic = info->parentTopic;
                result.player_goodbye = topic && topic->GetFormType() == RE::ENUM_FORM_ID::kDIAL &&
                    static_cast<RE::DIALOGUE_SUBTYPE>(topic->data.subtype) == RE::DIALOGUE_SUBTYPE::kMisc_Goodbye;
            }
            result.status = Status::excluded;
            result.line = {};
            return result;
        }
        result.line.speaker.form_id = actor->GetFormID();
        result.line.speaker.origin_plugin = commonlib::origin_plugin(*actor);
        result.line.speaker.display_name = commonlib::bounded_label(actor->GetDisplayFullName());
        try { result.line.speaker.playthrough_id = commonlib::playthrough_id(); }
        catch (const std::runtime_error&) { return Sample{}; }
        const bool exact = !check_dub || std::ranges::none_of(result.line.text,
            [](unsigned char c) { return c < 0x20; });
        for (auto& character : result.line.text) if (static_cast<unsigned char>(character) < 0x20) character = ' ';
        if (!json::detail::valid_utf8(result.line.text) || !result.line.valid()) return Sample{};
        result.status = Status::present;
        const auto* cell = actor->GetParentCell();
        const bool nearby = cell && cell == player->GetParentCell() && eligible(*actor) &&
            !iequals(result.line.topic_info_plugin, "SYNTH.esp") && result.line.speaker.form_id >> 24 != 0xFF;
        if (check_silent && nearby)
            result.silent = FlatSilentLines::silent(*actor, const_cast<RE::TESTopicInfo&>(*info), result.line.text,
                                                    FlatSilentLines::Clock::now());
        const bool local = nearby && FlatRechatExclusion::owned_speaker() != result.line.speaker.form_id &&
            FlatSpeechExclusion::owned_speaker() != result.line.speaker.form_id;
        result.eligible = local && FlatSpeechExclusion::native_dialogue_playing(*actor);
        if (check_dub && exact && local && !result.eligible && player_dialogue_open() &&
            FlatSpeechExclusion::permits_dub(*actor) && FlatRechatExclusion::permits_dub(*actor)) {
            const auto* npc = actor->GetNPC();
            if (npc && npc->voiceType) {
                const auto voice = bounded(npc->voiceType->formEditorID.c_str());
                if (voice) result.dub_voice.assign(*voice);
            }
        }
        if (result.eligible) {
            static_assert(offsetof(RE::TESTopicInfo, parentTopic) == 0x20);
            static_assert(offsetof(RE::TESTopic, data) == 0x30);
            const auto* topic = info->parentTopic;
            if (topic && topic->GetFormType() == RE::ENUM_FORM_ID::kDIAL) {
                result.topic_kind = topic_kind(static_cast<RE::DIALOGUE_TYPE>(topic->data.type),
                    static_cast<RE::DIALOGUE_SUBTYPE>(topic->data.subtype));
            }
        }
        return result;
    }

    // Game thread: the player's own dialogue menu is open, so lines now are spoken to the player, not overheard.
    [[nodiscard]] static bool player_dialogue_open() {
        const auto* ui = RE::UI::GetSingleton();
        return ui && ui->GetMenuOpen<RE::DialogueMenu>();
    }

    // Only on a new eligible observation, in the same pump. Exact speaker cell, live NPCs within the policy
    // radius of the actual speaker; an over-budget or unresolvable scene grants nothing.
    [[nodiscard]] static std::optional<Witnesses> witnesses(const core::DialogueLine& line) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* speaker = RE::TESForm::GetFormByID<RE::Actor>(line.speaker.form_id);
        auto* lists = RE::ProcessLists::GetSingleton();
        if (!player || !speaker || !lists || speaker == player || !eligible(*speaker) ||
            commonlib::origin_plugin(*speaker) != line.speaker.origin_plugin) return std::nullopt;
        const auto* cell = speaker->GetParentCell();
        if (!cell || cell != player->GetParentCell() || lists->highActorHandles.size() > 64) return std::nullopt;
        const auto interior = cell->IsInterior();
        const auto* space = !interior ? cell->worldSpace : nullptr;
        const auto* cell_file = cell->GetFile(0);
        const auto* space_file = space ? space->GetFile(0) : nullptr;
        core::SceneIdentity scene{cell->GetFormID(), space ? space->GetFormID() : 0,
            cell_file ? std::string{cell_file->GetFilename()} : std::string{},
            space_file ? std::string{space_file->GetFilename()} : std::string{}};
        if (!scene.valid(interior)) return std::nullopt;
        const auto origin = commonlib::point(speaker->GetPosition());
        Witnesses result;
        try {
            const auto& playthrough = line.speaker.playthrough_id;
            result.actors.push_back(commonlib::actor_snapshot(*speaker, playthrough, player, false, false));
            for (const auto& handle : lists->highActorHandles) {
                const auto actor = handle.get();
                if (!actor || actor.get() == speaker || actor.get() == player || !eligible(*actor) ||
                    actor->GetParentCell() != cell || actor->GetFormID() >> 24 == 0xFF) continue;
                const auto position = commonlib::point(actor->GetPosition());
                const auto dx = position.x - origin.x, dy = position.y - origin.y, dz = position.z - origin.z;
                const auto distance = std::sqrt(dx * dx + dy * dy + dz * dz);
                if (!std::isfinite(distance) || distance > core::EventWitnessSet::radius) continue;
                if (result.actors.size() > core::EventWitnessSet::capacity) return std::nullopt;
                result.actors.push_back(commonlib::actor_snapshot(*actor, playthrough, player, false, false));
            }
        } catch (const std::exception&) {
            return std::nullopt;
        }
        const auto identity = [](const core::ActorSnapshot& actor) {
            return core::WitnessIdentity{actor.form_id(), actor.origin_plugin(), actor.playthrough_id(), actor.name()};
        };
        result.scene = std::move(scene);
        result.interior = interior;
        result.line = line;
        result.line.speaker = identity(result.actors.front());
        if (result.line.speaker.form_id != line.speaker.form_id || result.line.speaker.origin_plugin != line.speaker.origin_plugin)
            return std::nullopt;
        for (std::size_t i = 1; i < result.actors.size(); ++i) result.witnesses.push_back(identity(result.actors[i]));
        return result;
    }

private:
    // Reads at most maximum_text_bytes + 1 bytes; nullopt when longer. Nothing is allocated here.
    [[nodiscard]] static std::optional<std::string_view> bounded(const char* text) noexcept {
        if (!text) return std::string_view{};
        const auto size = ::strnlen(text, core::DialogueLine::maximum_text_bytes + 1);
        if (size > core::DialogueLine::maximum_text_bytes) return std::nullopt;
        return std::string_view{text, size};
    }
    [[nodiscard]] static bool eligible(RE::Actor& actor) {
        return !actor.IsDead(false) && !actor.IsDisabled() && !actor.IsDeleted() && actor.Get3D() && actor.currentProcess;
    }
    [[nodiscard]] static bool iequals(std::string_view a, std::string_view b) noexcept {
        return a.size() == b.size() && std::equal(a.begin(), a.end(), b.begin(), [](unsigned char x, unsigned char y) {
            return (x >= 'A' && x <= 'Z' ? x + 32 : x) == (y >= 'A' && y <= 'Z' ? y + 32 : y);
        });
    }
    static inline bool attempted_{}, verified_{};
};

} // namespace synth::adapters
