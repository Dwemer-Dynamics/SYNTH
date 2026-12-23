#pragma once

#include <algorithm>
#include <array>
#include <cctype>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <vector>

#if defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)
#include "fallout/commonlib_capture.hpp"
#include <F4SE/F4SE.h>
#include <RE/Fallout.h>
#if !defined(SYNTH_WITH_F4SEVR)
#include <RE/T/TESFurniture.h>
#endif
#endif

namespace synth::fallout::music {

// Wire role emitted in payload.performer_role when music.performance.v1 is advertised.
// Role `none` means the actor failed the hard physical safety gate and must omit performer_role.
enum class PerformerRole : unsigned char { none, other, musician };

[[nodiscard]] inline std::optional<std::string> performer_role_wire(PerformerRole role) {
    switch (role) {
        case PerformerRole::musician: return std::string{"musician"};
        case PerformerRole::other: return std::string{"other"};
        case PerformerRole::none: break;
    }
    return std::nullopt;
}

// Pure snapshot of physical eligibility for starting a Fallout 4 musical performance.
struct SafetyInput final {
    bool non_player{};
    bool loaded_3d{};
    bool not_deleted{};
    bool not_disabled{};
    bool same_cell{};
    bool actor_alive{};
    bool player_alive{};
    bool actor_not_bleeding_out{};
    bool player_not_bleeding_out{};
    bool actor_not_in_combat{};
    bool player_not_in_combat{};
    bool non_hostile{};
    bool weapon_sheathed{};
    bool not_swimming{};
    bool not_sprinting{};
    bool not_knocked_down{};
    bool not_staggered{};
    bool not_in_kill_move{};
    bool not_in_power_armor{};
    bool life_state_alive{};
    bool normal_posture{};
    bool occupying_ordinary_furniture{};
    bool occupying_stage_furniture{};
};

// Pure snapshot of live continuity checks evaluated during song playback ticks.
struct ContinueSafetyInput final {
    bool non_player{};
    bool loaded_3d{};
    bool not_deleted{};
    bool not_disabled{};
    bool same_cell{};
    bool actor_alive{};
    bool player_alive{};
    bool actor_not_bleeding_out{};
    bool player_not_bleeding_out{};
    bool actor_not_in_combat{};
    bool player_not_in_combat{};
    bool non_hostile{};
    bool weapon_sheathed{};
    bool not_in_power_armor{};
    bool not_knocked_down{};
};

struct MusicianSignals final {
    bool class_faction_keyword_match{};
    bool carried_instrument_match{};
};

namespace detail {

[[nodiscard]] inline std::string to_ascii_lower(std::string_view input) {
    std::string out;
    out.reserve(input.size());
    for (const unsigned char ch : input) {
        out.push_back(static_cast<char>(std::tolower(ch)));
    }
    return out;
}

[[nodiscard]] inline bool contains_ci(std::string_view haystack_lower, std::string_view needle_lower) noexcept {
    return !needle_lower.empty() && haystack_lower.find(needle_lower) != std::string_view::npos;
}

// Splits identifiers on punctuation, spaces, underscores, and CamelCase boundaries so short
// tokens like the internal mod-compat token never false-positive inside unrelated words
// (such as "bombardier" or "starboard").
[[nodiscard]] inline bool contains_word_token(std::string_view raw, std::string_view target_lower) {
    if (raw.empty() || target_lower.empty()) return false;
    std::size_t i = 0;
    while (i < raw.size()) {
        while (i < raw.size() && !std::isalnum(static_cast<unsigned char>(raw[i]))) ++i;
        if (i >= raw.size()) break;
        const std::size_t start = i;
        ++i;
        while (i < raw.size() && std::isalnum(static_cast<unsigned char>(raw[i]))) {
            const auto prev = static_cast<unsigned char>(raw[i - 1]);
            const auto cur = static_cast<unsigned char>(raw[i]);
            if (std::islower(prev) && std::isupper(cur)) break;
            if (std::isalpha(prev) && std::isdigit(cur)) break;
            if (std::isdigit(prev) && std::isalpha(cur)) break;
            ++i;
        }
        const auto token = to_ascii_lower(raw.substr(start, i - start));
        if (token == target_lower) return true;
    }
    return false;
}

inline constexpr std::array<std::string_view, 3> explicit_music_keywords{
    "musicinstrument",
    "synthinstrument",
    "instrument_music",
};

inline constexpr std::array<std::string_view, 9> instrument_exclusions{
    "microscope",
    "medical",
    "surgical",
    "ear examiner",
    "drum magazine",
    "drumlin",
    "submachine",
    "toy",
    "broken",
};

inline constexpr std::array<std::string_view, 16> instrument_tokens{
    "harmonica",
    "acoustic guitar",
    "guitar",
    "banjo",
    "violin",
    "fiddle",
    "trumpet",
    "saxophone",
    "flute",
    "accordion",
    "ukulele",
    "mandolin",
    "musical instrument",
    "instrument_music",
    "musicinstrument",
    "synthinstrument",
};

inline constexpr std::array<std::string_view, 6> stage_furniture_exclusions{
    "microscope",
    "medical",
    "surgical",
    "ear examiner",
    "toy",
    "broken",
};

inline constexpr std::array<std::string_view, 11> stage_furniture_tokens{
    "microphone",
    "micstand",
    "mic_stand",
    "singing",
    "singer",
    "stage",
    "guitar",
    "piano",
    "jukebox_stage",
    "instrument",
    "thirdrail",
};

[[nodiscard]] inline bool has_explicit_music_keyword(std::string_view editor_id,
                                                     std::span<const std::string_view> keyword_editor_ids) {
    const auto ed = to_ascii_lower(editor_id);
    for (const auto kw : explicit_music_keywords) {
        if (contains_ci(ed, kw)) return true;
    }
    for (const auto candidate : keyword_editor_ids) {
        const auto lower = to_ascii_lower(candidate);
        for (const auto kw : explicit_music_keywords) {
            if (contains_ci(lower, kw)) return true;
        }
    }
    return false;
}

}  // namespace detail

// Hard Physical Safety Gate: actor must be physically free, healthy, calm, and in normal posture,
// with Option B's Flat stage/microphone/instrument furniture posture exemption.
[[nodiscard]] inline bool is_physically_safe(const SafetyInput& in) noexcept {
    if (!in.non_player || !in.loaded_3d || !in.not_deleted || !in.not_disabled || !in.same_cell ||
        !in.actor_alive || !in.player_alive || !in.actor_not_bleeding_out || !in.player_not_bleeding_out ||
        !in.actor_not_in_combat || !in.player_not_in_combat || !in.non_hostile || !in.weapon_sheathed ||
        !in.not_swimming || !in.not_sprinting || !in.not_knocked_down || !in.not_staggered ||
        !in.not_in_kill_move || !in.not_in_power_armor || !in.life_state_alive) {
        return false;
    }
    if (in.occupying_stage_furniture) return true;
    return in.normal_posture && !in.occupying_ordinary_furniture;
}

// Live continuity gate checked during playback pump ticks.
[[nodiscard]] inline bool can_continue_performance(const ContinueSafetyInput& in) noexcept {
    return in.non_player && in.loaded_3d && in.not_deleted && in.not_disabled && in.same_cell &&
           in.actor_alive && in.player_alive && in.actor_not_bleeding_out && in.player_not_bleeding_out &&
           in.actor_not_in_combat && in.player_not_in_combat && in.non_hostile &&
           in.weapon_sheathed && in.not_in_power_armor && in.not_knocked_down;
}

// Layer 3a: Case-insensitive class, faction, or actor keyword editor-ID match.
[[nodiscard]] inline bool is_class_faction_keyword_musician(std::string_view token) {
    if (token.empty()) return false;
    const auto lower = detail::to_ascii_lower(token);
    constexpr std::array<std::string_view, 5> primary_tokens{
        "musician",
        "singer",
        "vocalist",
        "songwriter",
        "performer",
    };
    for (const auto expected : primary_tokens) {
        if (detail::contains_ci(lower, expected)) return true;
    }
    // Internal mod-compat token only (for third-party Fallout 4 NPC classes/factions/keywords);
    // never surfaced in protocol, schemas, comments, or UI.
    if (detail::contains_word_token(token, "bard")) return true;
    return false;
}

// Layer 3b: Carried musical instrument matcher (Option B) with explicit Fallout 4 junk/weapon exclusions.
[[nodiscard]] inline bool is_musical_instrument_item(std::string_view editor_id,
                                                     std::string_view display_name,
                                                     std::span<const std::string_view> keyword_editor_ids = {}) {
    if (detail::has_explicit_music_keyword(editor_id, keyword_editor_ids)) return true;
    const auto ed = detail::to_ascii_lower(editor_id);
    const auto name = detail::to_ascii_lower(display_name);
    for (const auto excluded : detail::instrument_exclusions) {
        if (detail::contains_ci(ed, excluded) || detail::contains_ci(name, excluded)) return false;
    }
    for (const auto token : detail::instrument_tokens) {
        if (detail::contains_ci(ed, token) || detail::contains_ci(name, token)) return true;
    }
    for (const auto kw : keyword_editor_ids) {
        const auto lower = detail::to_ascii_lower(kw);
        for (const auto token : detail::instrument_tokens) {
            if (detail::contains_ci(lower, token)) return true;
        }
    }
    return false;
}

// Layer 3c: Flat stage / microphone / instrument furniture matcher (Option B).
// Grants both posture exemption and musician performer_role.
[[nodiscard]] inline bool is_stage_furniture(std::string_view editor_id,
                                             std::string_view display_name,
                                             std::span<const std::string_view> keyword_editor_ids = {}) {
    if (detail::has_explicit_music_keyword(editor_id, keyword_editor_ids)) return true;
    const auto ed = detail::to_ascii_lower(editor_id);
    const auto name = detail::to_ascii_lower(display_name);
    for (const auto excluded : detail::stage_furniture_exclusions) {
        if (detail::contains_ci(ed, excluded) || detail::contains_ci(name, excluded)) return false;
    }
    for (const auto token : detail::stage_furniture_tokens) {
        if (detail::contains_ci(ed, token) || detail::contains_ci(name, token)) return true;
    }
    for (const auto kw : keyword_editor_ids) {
        const auto lower = detail::to_ascii_lower(kw);
        for (const auto token : detail::stage_furniture_tokens) {
            if (detail::contains_ci(lower, token)) return true;
        }
    }
    return false;
}

// Combined Option B classifier: never returns musician or other when physical safety fails.
[[nodiscard]] inline PerformerRole classify_performer(const SafetyInput& safety,
                                                      const MusicianSignals& signals) noexcept {
    if (!is_physically_safe(safety)) return PerformerRole::none;
    if (safety.occupying_stage_furniture || signals.class_faction_keyword_match ||
        signals.carried_instrument_match) {
        return PerformerRole::musician;
    }
    return PerformerRole::other;
}

#if defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)

namespace detail {

inline constexpr std::size_t max_keywords_scanned = 64;

template <class Form>
inline void collect_keyword_editor_ids(const Form* form, std::vector<std::string>& storage) {
    if (form == nullptr) return;
    if constexpr (requires { form->ForEachKeyword([](RE::BGSKeyword*) { return RE::BSContainer::ForEachResult::kContinue; }); }) {
        const_cast<Form*>(form)->ForEachKeyword([&](RE::BGSKeyword* keyword) {
            if (storage.size() >= max_keywords_scanned) return RE::BSContainer::ForEachResult::kStop;
            if (keyword != nullptr) {
                auto ed = adapters::commonlib::bounded_label(keyword->formEditorID.c_str());
                if (!ed.empty()) storage.push_back(std::move(ed));
            }
            return RE::BSContainer::ForEachResult::kContinue;
        });
    } else if constexpr (requires { form->keywords; form->numKeywords; }) {
        if (form->keywords == nullptr) return;
        const auto count = std::min<std::size_t>(form->numKeywords, max_keywords_scanned);
        for (std::size_t i = 0; i < count; ++i) {
            const auto* keyword = form->keywords[i];
            if (keyword == nullptr) continue;
            auto ed = adapters::commonlib::bounded_label(keyword->formEditorID.c_str());
            if (!ed.empty()) storage.push_back(std::move(ed));
        }
    }
}

template <class ActorT>
[[nodiscard]] inline bool actor_in_kill_move(const ActorT& actor) noexcept {
    if constexpr (requires { actor.boolFlags; ActorT::BOOL_FLAGS::kIsInKillMove; }) {
        return actor.boolFlags.any(ActorT::BOOL_FLAGS::kIsInKillMove);
    } else if constexpr (requires { actor.niFlags.flags; ActorT::BOOL_FLAGS::kIsInKillMove; }) {
        return (actor.niFlags.flags & static_cast<std::uint32_t>(ActorT::BOOL_FLAGS::kIsInKillMove)) != 0;
    } else {
        return false;
    }
}

template <class ActorT>
[[nodiscard]] inline bool actor_is_swimming(const ActorT& actor) noexcept {
    if constexpr (requires(ActorT& mutable_actor) { mutable_actor.IsSwimming(); }) {
        return const_cast<ActorT&>(actor).IsSwimming();
    } else if constexpr (requires { actor.boolFlags; ActorT::BOOL_FLAGS::kUnderwater; }) {
        return actor.boolFlags.any(ActorT::BOOL_FLAGS::kUnderwater);
    } else {
        return false;
    }
}

template <class ActorT>
[[nodiscard]] inline bool actor_weapon_sheathed(const ActorT& actor) noexcept {
    if (actor.GetWeaponMagicDrawn()) return false;
    if constexpr (requires { actor.weaponState; }) {
        return actor.weaponState == RE::WEAPON_STATE::kSheathed;
    } else {
        return true;
    }
}

template <class ActorT>
[[nodiscard]] inline bool actor_staggered(const ActorT& actor) noexcept {
    if constexpr (requires { actor.staggered; }) {
        return actor.staggered != 0;
    } else {
        return false;
    }
}

template <class ActorT>
[[nodiscard]] inline bool actor_in_sync_anim(const ActorT& actor) noexcept {
    if constexpr (requires { actor.inSyncAnim; }) {
        return actor.inSyncAnim != 0;
    } else {
        return false;
    }
}

template <class NpcT>
[[nodiscard]] inline const RE::TESClass* npc_class_of(const NpcT* npc) noexcept {
    if (npc == nullptr) return nullptr;
    if constexpr (requires { npc->cl; }) {
        return npc->cl;
    } else if constexpr (requires { npc->npcClass; }) {
        return npc->npcClass;
    } else {
        return nullptr;
    }
}

[[nodiscard]] inline bool actor_is_bleeding_out(const RE::Actor& actor) noexcept {
#if defined(SYNTH_WITH_F4SEVR)
    const auto state = static_cast<RE::LIFE_STATE>(actor.lifeState);
    return state == RE::LIFE_STATE::kBleedout || state == RE::LIFE_STATE::kEssentialDown;
#else
    const auto state = static_cast<RE::ACTOR_LIFE_STATE>(actor.lifeState);
    return state == RE::ACTOR_LIFE_STATE::kBleedout || state == RE::ACTOR_LIFE_STATE::kEssentialDown;
#endif
}

[[nodiscard]] inline bool inspect_class_faction_keywords(RE::Actor& actor) {
    const auto* npc = actor.GetNPC();
    if (npc == nullptr) return false;
    // Class editor ID / full name
    const RE::TESClass* npc_class = npc_class_of(npc);
    if (npc_class != nullptr) {
        if (is_class_faction_keyword_musician(adapters::commonlib::bounded_label(npc_class->GetFormEditorID()))) return true;
        if (is_class_faction_keyword_musician(adapters::commonlib::bounded_label(npc_class->GetFullName()))) return true;
    }
    // Effective (Flat) or base (VR) factions via bounded commonlib_capture helper.
    const auto factions = adapters::commonlib::faction_memberships(actor, npc);
    for (const auto& membership : factions.factions) {
        if (is_class_faction_keyword_musician(membership.editor_id) ||
            is_class_faction_keyword_musician(membership.display_name)) {
            return true;
        }
    }
    // Actor base NPC keywords.
    std::vector<std::string> keywords;
    collect_keyword_editor_ids(npc, keywords);
    for (const auto& kw : keywords) {
        if (is_class_faction_keyword_musician(kw)) return true;
    }
    return false;
}

[[nodiscard]] inline bool inspect_carried_instruments(RE::Actor& actor) {
#if defined(SYNTH_WITH_F4SEVR)
    if (!adapters::commonlib::vr_inventory_ready) return false;
#endif
    if (actor.inventoryList == nullptr) return false;
    std::vector<RE::TESBoundObject*> objects;
    {
        const adapters::commonlib::TryReadLock lock{actor.inventoryList->rwLock};
        if (!lock.owns_lock()) return false;
        std::size_t inspected = 0;
        for (const auto& entry : actor.inventoryList->data) {
            if (++inspected > adapters::commonlib::maximum_inventory_entries) break;
            if (entry.object == nullptr) continue;
            // Skip stacks with zero or negative total count when stack list is present.
            if (entry.stackData != nullptr) {
                std::int64_t total_count = 0;
                for (const auto* stack = entry.stackData.get(); stack != nullptr; stack = stack->nextStack.get()) {
                    total_count += stack->count;
                }
                if (total_count <= 0) continue;
            }
            objects.push_back(entry.object);
        }
    }
    for (auto* object : objects) {
        if (object == nullptr || object->IsDeleted()) continue;
        const auto ed = adapters::commonlib::bounded_label(object->GetFormEditorID());
        const auto full_name = RE::TESFullName::GetFullName(*object);
        const auto display = adapters::commonlib::bounded_label(std::string{full_name}.c_str());
        std::vector<std::string> keyword_storage;
        if (const auto* kw_form = object->As<RE::BGSKeywordForm>()) {
            collect_keyword_editor_ids(kw_form, keyword_storage);
        }
        std::vector<std::string_view> keyword_views;
        keyword_views.reserve(keyword_storage.size());
        for (const auto& kw : keyword_storage) keyword_views.emplace_back(kw);
        if (is_musical_instrument_item(ed, display, keyword_views)) return true;
    }
    return false;
}

#if !defined(SYNTH_WITH_F4SEVR)
// Flat-only Layer 3c: inspect middleHigh furniture handles without ever leaking Flat offsets to VR.
struct FlatFurnitureProbe final {
    bool occupying_ordinary{};
    bool occupying_stage{};
};

[[nodiscard]] inline FlatFurnitureProbe inspect_flat_furniture(RE::Actor& actor) {
    FlatFurnitureProbe result;
    const auto* middle_high = actor.currentProcess ? actor.currentProcess->middleHigh : nullptr;
    if (middle_high == nullptr) return result;
    const auto check_handle = [&](const RE::ObjectRefHandle& handle) {
        if (!handle) return;
        const auto ref = handle.get();
        if (!ref || ref->IsDeleted() || ref->IsDisabled()) return;
        auto* base = ref->GetObjectReference();
        auto* furniture = base ? base->As<RE::TESFurniture>() : nullptr;
        if (furniture == nullptr) {
            result.occupying_ordinary = true;
            return;
        }
        const auto ed = adapters::commonlib::bounded_label(furniture->GetFormEditorID());
        const auto display = adapters::commonlib::bounded_label(furniture->GetFullName());
        std::vector<std::string> keyword_storage;
        collect_keyword_editor_ids(furniture, keyword_storage);
        std::vector<std::string_view> keyword_views;
        keyword_views.reserve(keyword_storage.size());
        for (const auto& kw : keyword_storage) keyword_views.emplace_back(kw);
        if (is_stage_furniture(ed, display, keyword_views)) {
            result.occupying_stage = true;
        } else {
            result.occupying_ordinary = true;
        }
    };
    check_handle(middle_high->occupiedFurniture);
    if (!result.occupying_stage) check_handle(middle_high->currentFurniture);
    if (result.occupying_stage) result.occupying_ordinary = false;
    return result;
}
#endif

}  // namespace detail

// Game-thread continuity probe for live spatial song playback interruption.
[[nodiscard]] inline bool can_continue_performance(RE::Actor* actor) noexcept {
    try {
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (actor == nullptr || player == nullptr) return false;
        const auto* actor_cell = actor->GetParentCell();
        const auto* player_cell = player->GetParentCell();
        const ContinueSafetyInput input{
            .non_player = actor != player && actor->GetFormID() != 0x14,
            .loaded_3d = actor->Get3D() != nullptr && player->Get3D() != nullptr,
            .not_deleted = !actor->IsDeleted() && !player->IsDeleted(),
            .not_disabled = !actor->IsDisabled() && !player->IsDisabled(),
            .same_cell = actor_cell != nullptr && player_cell != nullptr && actor_cell == player_cell,
            .actor_alive = !actor->IsDead(false) && actor->lifeState == 0,
            .player_alive = !player->IsDead(false) && player->lifeState == 0,
            .actor_not_bleeding_out = !detail::actor_is_bleeding_out(*actor),
            .player_not_bleeding_out = !detail::actor_is_bleeding_out(*player),
            .actor_not_in_combat = !actor->IsInCombat(),
            .player_not_in_combat = !player->IsInCombat(),
            .non_hostile = !actor->GetHostileToActor(player),
            .weapon_sheathed = detail::actor_weapon_sheathed(*actor),
            .not_in_power_armor = !RE::PowerArmor::ActorInPowerArmor(*actor),
            .not_knocked_down = actor->knockState == 0,
        };
        return can_continue_performance(input);
    } catch (...) {
        return false;
    }
}

[[nodiscard]] inline bool can_continue_performance(std::uint32_t form_id) noexcept {
    if (form_id == 0 || form_id == 0x14) return false;
    auto* actor = RE::TESForm::GetFormByID<RE::Actor>(form_id);
    return can_continue_performance(actor);
}

// Game-thread Option B Fallout 4 performer role probe.
[[nodiscard]] inline PerformerRole probe_performer_role(RE::Actor* actor) noexcept {
    try {
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (actor == nullptr || player == nullptr) return PerformerRole::none;
        const auto* actor_cell = actor->GetParentCell();
        const auto* player_cell = player->GetParentCell();
        const bool normal_posture = actor->DoGetSitSleepState() == RE::SIT_SLEEP_STATE::kNormal;
        bool occupying_ordinary_furniture = false;
        bool occupying_stage_furniture = false;
#if !defined(SYNTH_WITH_F4SEVR)
        const auto furniture = detail::inspect_flat_furniture(*actor);
        occupying_ordinary_furniture = furniture.occupying_ordinary;
        occupying_stage_furniture = furniture.occupying_stage;
#endif
        const SafetyInput safety{
            .non_player = actor != player && actor->GetFormID() != 0x14,
            .loaded_3d = actor->Get3D() != nullptr && player->Get3D() != nullptr,
            .not_deleted = !actor->IsDeleted() && !player->IsDeleted(),
            .not_disabled = !actor->IsDisabled() && !player->IsDisabled(),
            .same_cell = actor_cell != nullptr && player_cell != nullptr && actor_cell == player_cell,
            .actor_alive = !actor->IsDead(false),
            .player_alive = !player->IsDead(false),
            .actor_not_bleeding_out = !detail::actor_is_bleeding_out(*actor),
            .player_not_bleeding_out = !detail::actor_is_bleeding_out(*player),
            .actor_not_in_combat = !actor->IsInCombat(),
            .player_not_in_combat = !player->IsInCombat(),
            .non_hostile = !actor->GetHostileToActor(player),
            .weapon_sheathed = detail::actor_weapon_sheathed(*actor),
            .not_swimming = !detail::actor_is_swimming(*actor),
            .not_sprinting = !actor->DoGetSprinting(),
            .not_knocked_down = actor->knockState == 0,
            .not_staggered = !detail::actor_staggered(*actor) && !detail::actor_in_sync_anim(*actor),
            .not_in_kill_move = !detail::actor_in_kill_move(*actor),
            .not_in_power_armor = !RE::PowerArmor::ActorInPowerArmor(*actor),
            .life_state_alive = actor->lifeState == 0 && player->lifeState == 0,
            .normal_posture = normal_posture,
            .occupying_ordinary_furniture = occupying_ordinary_furniture,
            .occupying_stage_furniture = occupying_stage_furniture,
        };
        if (!is_physically_safe(safety)) return PerformerRole::none;
        MusicianSignals signals{};
        if (!occupying_stage_furniture) {
            signals.class_faction_keyword_match = detail::inspect_class_faction_keywords(*actor);
            if (!signals.class_faction_keyword_match) {
                signals.carried_instrument_match = detail::inspect_carried_instruments(*actor);
            }
        }
        return classify_performer(safety, signals);
    } catch (...) {
        return PerformerRole::none;
    }
}

[[nodiscard]] inline std::optional<std::string> probe_performer_role_wire(std::uint32_t form_id) noexcept {
    if (form_id == 0 || form_id == 0x14) return std::nullopt;
    auto* actor = RE::TESForm::GetFormByID<RE::Actor>(form_id);
    return performer_role_wire(probe_performer_role(actor));
}

#endif  // defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)

}  // namespace synth::fallout::music
