#pragma once

#include "fallout/detail/runtime_base.hpp"
#include "core/actor_discovery_scan.hpp"
#include "core/player_event_sampler.hpp"
#include "core/radstorm_weather.hpp"

#include <F4SE/F4SE.h>
#include <RE/Fallout.h>
#if defined(SYNTH_WITH_F4SEVR)
#include "fallout/vr/VrJournal.h"
#include "fallout/vr/VrCombatAwareness.h"
#include "core/vr_native_context.hpp"
#include <spdlog/spdlog.h>
#else
#include "fallout/flat/flat_picked_reference.hpp"
#include <RE/Q/QuestFlag.h>
#endif
#include "fallout/commonlib_save_context.hpp"

#include <algorithm>
#include <array>
#include <bit>
#include <cstddef>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <cstring>
#include <iomanip>
#include <limits>
#include <optional>
#include <sstream>
#include <stdexcept>
#include <string>
#include <type_traits>
#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace synth::adapters::commonlib {

inline std::function<bool(std::uint32_t)> conversation_hold_observer;
inline std::function<std::optional<bool>(std::uint32_t)> explicit_wait_observer;
inline constexpr std::size_t maximum_nearby_actors = 64;
// Flat and VR share these caps; inventory_snapshot holds every read to the same time budget on both.
inline constexpr std::size_t maximum_inventory_items = 512;
inline constexpr std::size_t maximum_inventory_copies = 512;
inline constexpr std::size_t maximum_inventory_entries = 1024;
inline constexpr std::size_t maximum_cell_references = 512;
inline constexpr std::size_t maximum_nearby_items = 32;
inline constexpr std::size_t maximum_points_of_interest = 16;
inline constexpr std::size_t maximum_factions_per_actor = 32;
inline constexpr std::size_t maximum_faction_source_entries = 512;
inline constexpr std::size_t maximum_extra_data_entries = 512;

class TrySpinLock final {
public:
    explicit TrySpinLock(RE::BSSpinLock& lock) noexcept : lock_{lock} {
#if defined(SYNTH_WITH_F4SEVR)
        owns_ = lock_.try_lock();
#else
        // Pinned CommonLibF4 maps BSSpinLock::try_lock to the RW write-lock routine
        // (ID 2267902), leaving 0x80000000 after spin unlock. Match the verified
        // flat engine's owner/count ABI with a single nonblocking 0 -> 1 attempt.
        static_assert(sizeof(RE::BSSpinLock) == 8 && alignof(RE::BSSpinLock) >= 4);
        auto* bytes = reinterpret_cast<std::byte*>(&lock_);
        auto& owner = *reinterpret_cast<std::uint32_t*>(bytes);
        auto& count = *reinterpret_cast<volatile std::uint32_t*>(bytes + 4);
        REX::TAtomicRef owner_ref{owner};
        REX::TAtomicRef count_ref{count};
        const auto thread = REX::W32::GetCurrentThreadId();
        if (owner_ref == thread) {
            ++count_ref;
            owns_ = true;
        } else {
            std::uint32_t expected{};
            owns_ = count_ref.compare_exchange_strong(expected, 1);
            if (owns_) owner_ref = thread;
        }
#endif
    }
    ~TrySpinLock() {
        if (owns_) lock_.unlock();
    }

    TrySpinLock(const TrySpinLock&) = delete;
    TrySpinLock& operator=(const TrySpinLock&) = delete;

    [[nodiscard]] bool owns_lock() const noexcept { return owns_; }

private:
    RE::BSSpinLock& lock_;
    bool owns_{};
};

class TryReadLock final {
public:
    explicit TryReadLock(RE::BSReadWriteLock& lock) noexcept
        : lock_{lock} {
#if defined(SYNTH_WITH_F4SEVR)
        owns_ = lock_.try_lock_read();
#else
        // The exact flat try_lock_read has an unbounded CAS retry under reader contention.
        // Match its owner/count ABI, but make only one attempt and defer on any contention.
        static_assert(sizeof(RE::BSReadWriteLock) == 8 && alignof(RE::BSReadWriteLock) >= 4);
        auto* bytes = reinterpret_cast<std::byte*>(&lock_);
        auto& owner = *reinterpret_cast<std::uint32_t*>(bytes);
        auto& count = *reinterpret_cast<volatile std::uint32_t*>(bytes + 4);
        REX::TAtomicRef owner_ref{owner};
        REX::TAtomicRef count_ref{count};
        auto expected = static_cast<std::uint32_t>(count_ref);
        const auto thread = REX::W32::GetCurrentThreadId();
        if ((expected & 0xF0000000U) != 0 && (expected & 0xF0000000U) != 0x80000000U) return;
        if ((expected & 0xF0000000U) != 0 && owner_ref != thread) return;
        if ((expected & 0x0FFFFFFFU) == 0x0FFFFFFFU) return;
        owns_ = count_ref.compare_exchange_strong(expected, expected + 1);
#endif
    }
    ~TryReadLock() {
        if (owns_) lock_.unlock_read();
    }

    TryReadLock(const TryReadLock&) = delete;
    TryReadLock& operator=(const TryReadLock&) = delete;

    [[nodiscard]] bool owns_lock() const noexcept { return owns_; }

private:
    RE::BSReadWriteLock& lock_;
    bool owns_{};
};

[[nodiscard]] inline bool menu_mode_active() noexcept {
    const auto* ui = RE::UI::GetSingleton();
    return ui != nullptr && ui->menuMode != 0;
}

[[nodiscard]] inline std::uint32_t synth_own_pause_count() noexcept {
    const auto* ui = RE::UI::GetSingleton();
    if (ui == nullptr) return 0;
    std::uint32_t count = 0;
    if (ui->GetMenuOpen(RE::BSFixedString{"SYNTHPause"})) ++count;
    if (ui->GetMenuOpen(RE::BSFixedString{"SYNTHInteractPause"})) ++count;
    return count;
}

[[nodiscard]] inline bool external_menu_mode_active() noexcept {
    const auto* ui = RE::UI::GetSingleton();
    return ui != nullptr && ui->menuMode > synth_own_pause_count();
}

[[nodiscard]] inline bool player_in_combat() noexcept {
    const auto* player = RE::PlayerCharacter::GetSingleton();
    return player != nullptr && player->IsInCombat();
}

// Deep context capture is safe only after the loaded save has published its world objects.
[[nodiscard]] inline bool world_ready_for_capture() noexcept {
    const auto* player = RE::PlayerCharacter::GetSingleton();
    const auto* camera = RE::PlayerCamera::GetSingleton();
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    return player != nullptr && player->GetParentCell() != nullptr && player->Get3D() != nullptr &&
           camera != nullptr && camera->cameraRoot != nullptr && manager != nullptr &&
           manager->currentPlayerID != 0 && save_context_store.identity_ready();
}

[[nodiscard]] inline std::string bounded_label(const char* value) {
    if (value == nullptr) return {};
    std::string result{value};
    if (result.size() > 255) result.resize(255);
    result.erase(std::remove_if(result.begin(), result.end(), [](unsigned char character) {
                     return character < 0x20 && character != '\t';
                 }),
                 result.end());
    return result;
}

[[nodiscard]] inline std::string form_fallback(const RE::TESForm& form) {
    auto label = bounded_label(form.GetFormEditorID());
    if (!label.empty()) return label;
    std::ostringstream value;
    value << "0x" << std::uppercase << std::hex << std::setw(8) << std::setfill('0')
          << form.GetFormID();
    return value.str();
}

// A missing definition or invalid denominator is unavailable, not a full actor value.
[[nodiscard]] inline std::optional<double> actor_value_percent(const RE::Actor& actor,
                                                const RE::ActorValueInfo* value) {
    if (value == nullptr) return std::nullopt;
    const auto current = static_cast<double>(actor.GetActorValue(*value));
    const auto maximum = static_cast<double>(actor.GetPermanentActorValue(*value));
    if (!std::isfinite(current) || !std::isfinite(maximum) || maximum <= 0.0) return std::nullopt;
    return std::clamp((current / maximum) * 100.0, 0.0, 100.0);
}

[[nodiscard]] inline std::uint64_t game_time_ticks() noexcept {
    const auto* calendar = RE::Calendar::GetSingleton();
    if (calendar == nullptr) return 0;
    const auto hours = static_cast<double>(calendar->GetHoursPassed());
    if (!std::isfinite(hours) || hours <= 0.0) return 0;
    return static_cast<std::uint64_t>(std::llround(hours * (10'000'000.0 / 24.0)));
}

// Game thread only. Reads the declared BGSLocation::parentLoc member of each pinned adapter (no
// relocation). Every entry is decoded through the same plugin manifest the snapshot carries; the walk
// stops explicitly at the root, an undecodable parent, a repeated location or the depth bound.
[[nodiscard]] inline std::optional<core::LocationAncestry> location_ancestry(
    const RE::BGSLocation& current, const std::vector<core::LoadedPlugin>& plugins) {
    core::LocationAncestry result;
    std::array<const RE::BGSLocation*, core::maximum_location_ancestry> visited{};
    for (const RE::BGSLocation* location = &current;;) {
        if (location == nullptr) {
            result.end = core::LocationAncestryEnd::root;
            break;
        }
        if (std::ranges::find(visited.begin(), visited.begin() + result.chain.size(), location) !=
            visited.begin() + result.chain.size()) {
            result.end = core::LocationAncestryEnd::cycle;
            break;
        }
        if (result.chain.size() == core::maximum_location_ancestry) {
            result.end = core::LocationAncestryEnd::depth_limit;
            break;
        }
        const auto* file = location->GetFile(0);
        auto plugin = file ? std::string{file->GetFilename()} : std::string{};
        const auto local = core::plugin_local_form_id(location->GetFormID(), plugin, plugins);
        if (!local) {
            result.end = core::LocationAncestryEnd::unresolved;
            break;
        }
        core::LocalLocationIdentity entry{std::move(plugin), *local, bounded_label(location->GetFullName())};
        if (std::ranges::any_of(result.chain, [&](const auto& prior) { return prior.same_form(entry); })) {
            result.end = core::LocationAncestryEnd::cycle;
            break;
        }
        visited[result.chain.size()] = location;
        result.chain.push_back(std::move(entry));
        location = location->parentLoc;
    }
    if (!result.valid()) return std::nullopt;
    return result;
}

// Whether a weather is one of the listed radstorms, matched by its defining plugin and plugin-local FormID.
[[nodiscard]] inline bool radstorm_weather(const RE::TESWeather& weather) {
    const auto* file = weather.GetFile(0);
    if (file == nullptr) return false;
    const auto id = weather.GetFormID();
    const auto local = (id >> 24) == 0xFEU ? id & 0x0FFFU : id & 0x00FFFFFFU;
    return core::radstorm_weather(file->GetFilename(), local);
}

[[nodiscard]] inline std::optional<core::WorldState> world_state(
    RE::PlayerCharacter& player, std::uint64_t ticks, const std::vector<core::LoadedPlugin>& plugins) {
    auto* cell = player.GetParentCell();
    if (cell == nullptr || ticks == 0) return std::nullopt;
    const auto interior = cell->IsInterior();
    auto* current_location = player.GetCurrentLocation();
    auto location = current_location == nullptr
                        ? std::string{}
                        : bounded_label(current_location->GetFullName());
    auto cell_name = bounded_label(cell->GetFullName());
    std::string worldspace;
    if (!interior && cell->worldSpace != nullptr) {
        worldspace = bounded_label(cell->worldSpace->GetFullName());
        if (worldspace.empty()) worldspace = form_fallback(*cell->worldSpace);
    }
    if (cell_name.empty()) cell_name = form_fallback(*cell);
    if (location.empty()) location = !worldspace.empty() ? worldspace : cell_name;
    std::string weather;
    bool radstorm = false;
    if (!interior) {
        if (const auto* sky = RE::Sky::GetSingleton(); sky != nullptr && sky->currentWeather != nullptr) {
            weather = form_fallback(*sky->currentWeather);
            radstorm = radstorm_weather(*sky->currentWeather);
        }
    }
    const auto* cell_file = cell->GetFile(0);
    const auto* space = !interior ? cell->worldSpace : nullptr;
    const auto* space_file = space ? space->GetFile(0) : nullptr;
    core::SceneIdentity scene{cell->GetFormID(), space ? space->GetFormID() : 0,
        cell_file ? std::string{cell_file->GetFilename()} : std::string{},
        space_file ? std::string{space_file->GetFilename()} : std::string{}};
    const auto* location_file = current_location ? current_location->GetFile(0) : nullptr;
    core::LocationIdentity location_ref{current_location ? current_location->GetFormID() : 0,
        location_file ? std::string{location_file->GetFilename()} : std::string{}};
    // Ancestry exists only beside a valid runtime identity for the same first form.
    std::optional<core::LocationAncestry> ancestry;
    if (location_ref.valid()) ancestry = location_ancestry(*current_location, plugins);
    if (ancestry && !ancestry->valid_for(location_ref)) ancestry.reset();
    return core::WorldState{std::move(location), std::move(cell_name), std::move(worldspace),
                            std::move(weather), interior, ticks,
                            scene.valid(interior) ? std::optional{std::move(scene)} : std::nullopt,
                            location_ref.valid() ? std::optional{std::move(location_ref)} : std::nullopt,
                            std::move(ancestry), radstorm};
}

[[nodiscard]] inline std::vector<core::LoadedPlugin> loaded_plugins() {
    auto* handler = RE::TESDataHandler::GetSingleton();
    if (handler == nullptr) return {};
#ifdef SYNTH_WITH_F4SEVR
    const auto* collection = handler->GetCompiledFileCollection();
#else
    const auto* collection = &handler->compiledFileCollection;
#endif
    if (collection == nullptr) return {};
    std::vector<core::LoadedPlugin> result;
    result.reserve(std::min<std::size_t>(
        collection->files.size() + collection->smallFiles.size(), 512));
    const auto append = [&](const auto& files, bool light) {
        for (const auto* file : files) {
            if (file == nullptr || result.size() == 512) break;
            auto name = bounded_label(file->GetFilename().data());
            if (name.empty() || name.find_first_of("/\\") != std::string::npos) continue;
            const auto compile_index = static_cast<std::uint16_t>(file->GetCompileIndex());
            const auto small_index = file->GetSmallFileCompileIndex();
            std::ostringstream prefix;
            prefix << std::uppercase << std::hex << std::setfill('0');
            if (light) {
                prefix << "FE" << std::setw(3) << (small_index & 0x0FFF);
            } else {
                prefix << std::setw(2) << (compile_index & 0x00FF);
            }
            result.push_back(core::LoadedPlugin{
                std::move(name), light, compile_index, small_index,
                light ? static_cast<std::uint16_t>(small_index & 0x0FFF) : compile_index,
                prefix.str()});
        }
    };
    append(collection->files, false);
    append(collection->smallFiles, true);
    std::ranges::sort(result, [](const auto& left, const auto& right) {
        if (left.light != right.light) return !left.light;
        if (left.partial_index != right.partial_index) return left.partial_index < right.partial_index;
        return left.name < right.name;
    });
    return result;
}

[[nodiscard]] inline core::Vec3 point(const RE::NiPoint3& value) noexcept {
    return {value.x, value.y, value.z};
}

[[nodiscard]] inline core::WorldPose pose(const RE::NiTransform& transform) {
    const auto forward = transform.rotate * RE::NiPoint3{0.0F, 1.0F, 0.0F};
    const auto up = transform.rotate * RE::NiPoint3{0.0F, 0.0F, 1.0F};
    return {point(transform.translate), core::UnitVector3::from(point(forward)),
            core::UnitVector3::from(point(up))};
}

[[nodiscard]] inline core::WorldPose actor_pose(const RE::Actor& actor) {
    const auto position = actor.GetPosition();
    const auto yaw = static_cast<double>(actor.data.angle.z);
    return {point(position), core::UnitVector3::from({std::sin(yaw), std::cos(yaw), 0.0}),
            core::UnitVector3::from({0.0, 0.0, 1.0})};
}

// currentPlayerID is engine readiness only; the identity is the UUID resolved by NewGame or PostLoadGame.
[[nodiscard]] inline std::string playthrough_id() {
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    if (manager == nullptr || manager->currentPlayerID == 0) {
        throw std::runtime_error{"Fallout 4 has not published a stable player/save identity yet"};
    }
    auto identity = save_context_store.playthrough_id();
    if (!identity) throw std::runtime_error{"SYNTH has not resolved this playthrough's identity yet"};
    return std::move(*identity);
}

[[nodiscard]] inline std::string origin_plugin(const RE::TESObjectREFR& reference) {
    const auto* file = reference.GetFile(0);
    if (file == nullptr) {
        const auto* base = reference.GetObjectReference();
        file = base == nullptr ? nullptr : base->GetFile(0);
    }
    return file == nullptr ? std::string{} : std::string{file->GetFilename()};
}

[[nodiscard]] inline std::string origin_plugin(const RE::TESForm& form) {
    const auto* file = form.GetFile(0);
    return file == nullptr ? std::string{} : std::string{file->GetFilename()};
}

// Condition facts for the deep actor capture (game thread only). Everything is copied and bounded: no pointer
// survives the call. An unreadable definition or entry, a cap, or an unsupported lane marks the result
// truncated instead of reporting "none". Radiation is the radiation actor value over the permanent health
// value; neither it nor the limb rule has been compared with the HUD in game.
inline constexpr std::size_t maximum_active_effect_nodes = 256;
// Numeric SPEL type for addictions; the pinned CommonLibF4 only forward-declares MagicSystem::SpellType.
inline constexpr std::int32_t addiction_spell_type = 10;

[[nodiscard]] inline std::string condition_name(const RE::TESForm& form) {
    const auto full = RE::TESFullName::GetFullName(form);
    auto name = bounded_label(std::string{full}.c_str());
    if (name.empty()) name = form_fallback(form);
    return core::ActorConditionEntry::truncate_name(std::move(name));
}

// The player's Survival needs. Survival mode is difficulty 6 (kTrueSurvival), which HC_ManagerScript watches through
// OnDifficultyChanged. The tiers are the Fallout4.esm actor values that script sets to the tier index:
// HC_HungerEffect 0x00000855 (HC_HE_Fed 0x861 = 0 .. HC_HE_Starving 0x866 = 5), HC_ThirstEffect 0x00000868
// (HC_TE_Hydrated 0x870 = 0 .. HC_TE_SeverelyDehyrdated 0x86F = 5) and HC_SleepEffect 0x00000828
// (HC_SE_WellRestedORLoversEmbrace 0x82A = 0 .. HC_SE_Incapacitated 0x82F = 6). VR reads only while its difficulty
// function is mapped; otherwise nothing is reported.
[[nodiscard]] inline std::optional<core::SurvivalNeeds> survival_needs_snapshot(RE::Actor& actor) {
#if defined(SYNTH_WITH_F4SEVR)
    if (!core::vr_native_context::survival_needs.load(std::memory_order_acquire)) return std::nullopt;
#endif
    auto* player = RE::PlayerCharacter::GetSingleton();
    if (player == nullptr || static_cast<RE::Actor*>(player) != &actor) return std::nullopt;
    core::SurvivalNeeds needs;
    needs.active = static_cast<std::int32_t>(player->GetDifficultyLevel()) == 6;
    if (!needs.active) return needs;
    const auto tier = [&actor](std::uint32_t form_id, std::uint8_t maximum) -> std::optional<std::uint8_t> {
        const auto* info = RE::TESForm::GetFormByID<RE::ActorValueInfo>(form_id);
        if (info == nullptr) return std::nullopt;
        const auto value = static_cast<double>(actor.GetActorValue(*info));
        if (!std::isfinite(value) || value < 0.0 || value > maximum) return std::nullopt;
        return static_cast<std::uint8_t>(std::lround(value));
    };
    needs.hunger = tier(0x00000855, core::SurvivalNeeds::max_need_tier);
    needs.thirst = tier(0x00000868, core::SurvivalNeeds::max_need_tier);
    needs.sleep = tier(0x00000828, core::SurvivalNeeds::max_sleep_tier);
    return needs;
}

[[nodiscard]] inline core::ActorCondition actor_condition_snapshot(RE::Actor& actor, const RE::ActorValue* values) {
    core::ActorCondition result;
    if (values == nullptr) return result;
    result.observed = true;
    result.survival = survival_needs_snapshot(actor);
    const auto* health = values->health;
    if (values->rads != nullptr && health != nullptr) {
        const auto rads = static_cast<double>(actor.GetActorValue(*values->rads));
        const auto maximum = static_cast<double>(actor.GetPermanentActorValue(*health));
        if (std::isfinite(rads) && std::isfinite(maximum) && maximum > 0.0)
            result.radiation_percent = std::clamp(rads / maximum * 100.0, 0.0, 100.0);
    }
    using Limb = core::ActorCondition::Limb;
    const std::array<std::pair<const RE::ActorValueInfo*, Limb>, 6> limbs{{
        {values->perceptionCondition, Limb::head}, {values->enduranceCondition, Limb::torso},
        {values->leftAttackCondition, Limb::left_arm}, {values->rightAttackCondition, Limb::right_arm},
        {values->leftMobiltyCondition, Limb::left_leg}, {values->rightMobilityCondition, Limb::right_leg}}};
    for (const auto& [definition, limb] : limbs) {
        if (definition == nullptr) { result.truncated = true; continue; }
        const auto base = static_cast<double>(actor.GetBaseActorValue(*definition));
        const auto current = static_cast<double>(actor.GetActorValue(*definition));
        if (!std::isfinite(base) || !std::isfinite(current)) { result.truncated = true; continue; }
        // A limb the actor does not have has no base condition; only a limb driven to zero is crippled.
        if (base > 0.0 && current <= 0.0) result.crippled_limbs.push_back(limb);
    }
#if defined(SYNTH_WITH_F4SEVR)
    // The VR adapter has not been verified for the active-effect list; never claim there are none.
    result.truncated = true;
#else
    auto* effects = static_cast<RE::MagicTarget&>(actor).GetActiveEffectList();
    if (effects == nullptr) { result.truncated = true; return result; }
    if (effects->data.size() > maximum_active_effect_nodes) result.truncated = true;
    std::vector<std::uint32_t> seen;
    std::size_t inspected = 0;
    for (const auto& node : effects->data) {
        if (++inspected > maximum_active_effect_nodes) { result.truncated = true; break; }
        const auto* effect = node.get();
        if (effect == nullptr || effect->spell == nullptr || effect->effect == nullptr) { result.truncated = true; continue; }
        using Flags = RE::ActiveEffect::Flags;
        if (effect->flags.any(Flags::kInactive, Flags::kDispelled, Flags::kWornOff, Flags::kRemovedEffects)) continue;
        const auto* setting = effect->effect->effectSetting;
        using SettingFlag = RE::EffectSetting::EffectSettingData::Flag;
        if (setting != nullptr && setting->data.flags.any(SettingFlag::kHideInUI)) continue;
        const auto& source = *effect->spell;
        const auto form_id = source.GetFormID();
        if (std::ranges::find(seen, form_id) != seen.end()) continue;
        seen.push_back(form_id);
        auto plugin = origin_plugin(source);
        if (plugin.empty()) { result.truncated = true; continue; }
        const bool addiction = static_cast<std::int32_t>(source.GetSpellType()) == addiction_spell_type;
        core::ActorConditionEntry entry{form_id, std::move(plugin), condition_name(source),
            !addiction && source.GetFormType() == RE::ENUM_FORM_ID::kALCH && !source.IsFood()};
        // Capture never throws: an entry the contract would refuse is skipped and the lists marked incomplete.
        if (!entry.valid()) { result.truncated = true; continue; }
        auto& target = addiction ? result.addictions : result.effects;
        if (target.size() >= core::ActorCondition::max_entries) { result.truncated = true; continue; }
        target.push_back(std::move(entry));
    }
#endif
    return result;
}

#if defined(SYNTH_WITH_F4SEVR)
// Missing VR mappings abort a normal relocation. Inspect the loaded library once before capture.
// IDs below are the VR SDK dependencies of sound categories, the bhkWorld ray and inventory reads, never executable offsets.
inline bool vr_voice_handles{}, vr_speech_categories{}, vr_speech_ray{}, vr_inventory_ready{};
inline void check_vr_capture_support() {
    const REL::Offset2ID mappings{};
    const auto mapped = [&](std::uint64_t id) {
        return std::ranges::any_of(mappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; });
    };
    // Display name and instance data are needed even when equipment actions are unavailable.
    vr_inventory_ready = mapped(277641) && mapped(491493);
    vr_voice_handles = mapped(901626) && mapped(967277);
    vr_speech_categories = mapped(484974);
    vr_speech_ray = mapped(1326073) && mapped(526783) && mapped(747470) && mapped(547249) &&
                    mapped(476687) && mapped(863406);
    // PlayerCharacter::GetDifficultyLevel for the player's Survival needs (context.actor_condition.survival.v1).
    core::vr_native_context::survival_needs.store(mapped(922962), std::memory_order_release);
}
#endif

struct SpeechCategories {
    RE::BGSSoundCategory* master{};
    RE::BGSSoundCategory* voice{};
    RE::BGSSoundCategory* music{};
};

// Resolve only on the game thread. Never retain category pointers between pumps.
[[nodiscard]] inline SpeechCategories speech_categories() {
#if defined(SYNTH_WITH_F4SEVR)
    auto* defaults = RE::BGSDefaultObjectManager::GetSingleton();
#else
    // The flat singleton call faulted on 1.11.240 and the DOBJ form array was empty.
    // Look up Fallout4.esm's DOBJ record directly to respect category remapping when available.
    auto* defaults = RE::TESForm::GetFormByID<RE::BGSDefaultObjectManager>(0x00000800);
#endif
    SpeechCategories categories;
    if (defaults) {
        categories.master = defaults->GetDefaultObject<RE::BGSSoundCategory>(RE::DEFAULT_OBJECT::kMasterSoundCategory);
        categories.voice = defaults->GetDefaultObject<RE::BGSSoundCategory>(RE::DEFAULT_OBJECT::kDialogueVoiceCategory);
        categories.music = defaults->GetDefaultObject<RE::BGSSoundCategory>(RE::DEFAULT_OBJECT::kMusicSoundCategory);
    }
#if !defined(SYNTH_WITH_F4SEVR)
    else {
        // Fallout4.esm DOBJ DNAM keys MTSC, DDSC and MDSC reference these SNCT forms.
        const auto category = [](std::uint32_t id) {
            auto* form = RE::TESForm::GetFormByID<RE::BGSSoundCategory>(id);
            return form && !form->IsDeleted() ? form : nullptr;
        };
        categories = {category(0x000EB803), category(0x000876BB), category(0x00071E64)};
    }
    const auto id = [](auto* form) -> std::uint32_t { return form ? form->GetFormID() : 0; };
    const std::array ids{id(categories.master), id(categories.voice), id(categories.music)};
    static std::optional<std::array<std::uint32_t, 3>> reported;
    if (reported != ids) {
        reported = ids;
        REX::INFO("SYNTH speech mix: {} master={:08X} voice={:08X} music={:08X}",
                  defaults ? "DOBJ" : "SNCT", ids[0], ids[1], ids[2]);
    }
#endif
    return categories;
}

// Read local multipliers once, even if a replacement dialogue chain cycles or omits Master.
[[nodiscard]] inline float speech_gain() {
    const auto categories = speech_categories();
    auto* master = categories.master;
    auto* voice = categories.voice;
    const auto gain = [](const RE::BGSSoundCategory* category) {
        if (!category || !std::isfinite(category->volumeMult) || category->volumeMult < 0.0F) return 1.0F;
        return category->CategoryMute() ? 0.0F : std::min(1.0F, category->volumeMult);
    };
    float result = gain(master);
    std::array<RE::BGSSoundCategory*, 8> visited{};
    for (auto& entry : visited) {
        if (!voice || voice == master || std::ranges::find(visited, voice) != visited.end()) break;
        entry = voice;
        result *= gain(voice);
        voice = voice->parentCategory;
    }
    return result;
}

// Only the game pump owns this attenuation. Never write volumeMult or hold a form pointer across frames.
inline void duck_music(bool wanted) {
    static std::uint32_t owner{};
    static std::uint16_t original{}, applied{};
    static bool yielded{};
    if (!wanted) yielded = false;
    if ((!wanted && !owner) || yielded) return;
    // Restore the original form even when the default category is temporarily unavailable or replaced.
    auto* music = owner ? RE::TESForm::GetFormByID<RE::BGSSoundCategory>(owner) : nullptr;
    if (!owner) music = speech_categories().music;
    if (!music || !music->GetFormID()) return;
    // The SDK exposes an opaque FadeType. Use the value-initialized channel for both operations.
    constexpr RE::BSISoundCategoryUtils::FadeType channel{};
    const auto current = music->GetCategoryAttenuation(channel);
    if (owner) {
        if (current != applied) {
            owner = 0;
            yielded = wanted;
        } else if (!wanted) {
            music->SetCategoryAttenuation(channel, original);
            if (music->GetCategoryAttenuation(channel) != applied) owner = 0;
        }
        return;
    }
    original = current;
    applied = static_cast<std::uint16_t>(std::min(65535U, current + 600U));
    if (original == applied) return;
    music->SetCategoryAttenuation(channel, applied);
    owner = music->GetFormID();
}

#if defined(SYNTH_WITH_F4SEVR)
// Start at the effective headset position. The VR world API acquires its own read lock.
[[nodiscard]] inline bool vr_speech_obstructed(RE::TESObjectCELL& cell, const RE::NiPoint3& start,
                                                RE::PlayerCharacter& player, RE::Actor& speaker) {
    if (!vr_speech_ray) return false;
    auto* world = cell.GetbhkWorld();
    const auto end = speaker.GetLookingAtLocation();
    if (!world || !point(start).finite() || !point(end).finite()) return false;
    RE::bhkPickData pick;
    pick.SetStartEnd(start, end);
    pick.collisionFilter.filter = static_cast<std::uint32_t>(RE::COL_LAYER::kLineOfSight);
    if (!world->PickObject(pick)) return false;
    const auto fraction = pick.GetHitFraction();
    if (!std::isfinite(fraction) || fraction < 0.0F || fraction >= 0.97F) return false;
    auto* hit = pick.GetNiAVObject();
    if (!hit) return false;
    const std::array roots{player.Get3D(false), player.Get3D(true), speaker.Get3D()};
    for (unsigned depth = 0; hit && depth < 64; ++depth, hit = hit->parent)
        if (std::ranges::find(roots, hit) != roots.end()) return false;
    return true;
}
#else
[[nodiscard]] inline bool hearing_ray_clear(RE::TESObjectCELL&, RE::PlayerCharacter&, RE::Actor&) noexcept;
#endif

// Lightweight active-clip capture. A loaded actor in the player's current physical area is required;
// the immutable dialogue snapshot never substitutes for a missing current speaker or camera.
[[nodiscard]] inline std::optional<runtime::RuntimeSpeechSpatial> speech_spatial_snapshot(
    const runtime::RuntimeSpeechOwner& owner, bool muffle) {
#if !defined(SYNTH_WITH_F4SEVR)
    const auto capture_owner = FlatPickedReference::stamp();
#endif
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    auto* player = RE::PlayerCharacter::GetSingleton();
    const auto* camera = RE::PlayerCamera::GetSingleton();
    const auto active_playthrough = save_context_store.playthrough_id();
    if (!manager || manager->currentPlayerID == 0 || !player || !player->Get3D() || !camera || !camera->cameraRoot ||
        owner.cancellation.is_cancelled() || !active_playthrough ||
        owner.speaker.playthrough_id != *active_playthrough || menu_mode_active()) return {};
    if (owner.object_speaker) {
        auto* player_cell = player->GetParentCell();
        if (!player_cell) return {};
        core::Vec3 speaker_pos{};
        if (owner.object_carried) {
            speaker_pos = point(player->GetPosition());
        } else {
            const auto location_id = owner.object_location_form_id != 0 ? owner.object_location_form_id : owner.speaker.form_id;
            if (location_id == 0 || location_id == 0x14) return {};
            auto* ref = RE::TESForm::GetFormByID<RE::TESObjectREFR>(location_id);
            if (!ref || ref == player || ref->IsDeleted() || ref->IsDisabled()) return {};
            const auto* ref_cell = ref->GetParentCell();
            if (!ref_cell || (player_cell != ref_cell && (player_cell->IsInterior() || ref_cell->IsInterior() ||
                !player_cell->worldSpace || player_cell->worldSpace != ref_cell->worldSpace))) return {};
            speaker_pos = point(ref->GetPosition());
        }
        try {
            auto result = runtime::RuntimeSpeechSpatial{speaker_pos, pose(camera->cameraRoot->world), player_cell->IsInterior()};
            if (!result.speaker_position.finite() || owner.cancellation.is_cancelled()) return {};
            if (muffle && player->boolFlags.any(RE::Actor::BOOL_FLAGS::kUnderwater)) result.muffle = 1.0F;
#if !defined(SYNTH_WITH_F4SEVR)
            if (capture_owner != FlatPickedReference::stamp()) return {};
#endif
            return result;
        } catch (const std::invalid_argument&) { return {}; }
    }
    auto* actor = RE::TESForm::GetFormByID<RE::Actor>(owner.speaker.form_id);
    if (!actor || actor == player || actor->IsDead(false) || actor->IsDisabled() || actor->IsDeleted() || !actor->Get3D() ||
        origin_plugin(*actor) != owner.speaker.origin_plugin) return {};
    auto* player_cell = player->GetParentCell();
    const auto* actor_cell = actor->GetParentCell();
    if (!player_cell || !actor_cell || (player_cell != actor_cell && (player_cell->IsInterior() || actor_cell->IsInterior() ||
        !player_cell->worldSpace || player_cell->worldSpace != actor_cell->worldSpace))) return {};
    try {
        auto result = runtime::RuntimeSpeechSpatial{point(actor->GetPosition()), pose(camera->cameraRoot->world), player_cell->IsInterior()};
        if (!result.speaker_position.finite() || owner.cancellation.is_cancelled()) return {};
        if (muffle) {
            static std::uint64_t generation{};
            static std::uint32_t speaker{};
            static core::SnapshotClock::time_point next{};
            static bool obstructed{};
            const auto now = core::SnapshotClock::now();
            if (speaker != owner.speaker.form_id || generation != owner.generation || now >= next) {
                generation = owner.generation;
                speaker = owner.speaker.form_id;
                next = now + std::chrono::milliseconds{250};
#if defined(SYNTH_WITH_F4SEVR)
                obstructed = vr_speech_obstructed(*player_cell, camera->cameraRoot->world.translate, *player, *actor);
#else
                obstructed = !hearing_ray_clear(*player_cell, *player, *actor);
#endif
            }
            const bool submerged = player->boolFlags.any(RE::Actor::BOOL_FLAGS::kUnderwater) ||
                                   actor->boolFlags.any(RE::Actor::BOOL_FLAGS::kUnderwater);
            result.muffle = submerged ? 1.0F : obstructed ? 0.5F : 0.0F;
        }
#if !defined(SYNTH_WITH_F4SEVR)
        if (capture_owner != FlatPickedReference::stamp()) return {};
#endif
        return result;
    } catch (const std::invalid_argument&) { return {}; }
}

#if defined(SYNTH_WITH_F4SEVR)
// Each VR lane pins its own live handle. Yield to native dialogue without touching sound or scene state.
inline bool maintain_vr_voice(RE::ActorHandle& retained, const std::optional<runtime::RuntimeSpeechOwner>& owner,
                              bool discard) {
    if (discard || !owner) {
        retained.reset();
        return true;
    }
    if (owner->object_speaker) {
        retained.reset();
        return !owner->cancellation.is_cancelled();
    }
    if (!vr_voice_handles || owner->speaker.form_id == 0x14 || owner->cancellation.is_cancelled() ||
        owner->speaker.playthrough_id != playthrough_id()) return false;
    auto* actor = RE::TESForm::GetFormByID<RE::Actor>(owner->speaker.form_id);
    if (!actor || actor == RE::PlayerCharacter::GetSingleton() || actor->IsDeleted() || actor->IsDisabled() ||
        !actor->Get3D() || !actor->currentProcess || actor->IsDead(false) ||
        origin_plugin(*actor) != owner->speaker.origin_plugin) return false;
    if (!retained) retained = actor;
    const auto live = retained.get();
    return live && live.get() == actor && !live->IsTalking() && !live->talkingToPlayer &&
        !live->GetCurrentScene() && !owner->cancellation.is_cancelled();
}
#endif

// One guarded scalar read; do not add discovery, inventory, quests, camera or deep actor capture here.
[[nodiscard]] inline std::optional<core::PlayerEventSample> player_event_sample(
    const runtime::IFalloutRuntime& runtime, core::SnapshotClock::time_point now) {
    runtime.assert_game_thread();
    const auto generation = runtime.generation();
    auto* player = RE::PlayerCharacter::GetSingleton();
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    if (player == nullptr || player->GetFormID() != 0x14 || manager == nullptr ||
        manager->currentPlayerID == 0 || player->IsDead(false) || player->IsDisabled()) return {};
    const auto level = player->GetLevel();
    const auto ticks = game_time_ticks();
    if (level < 1 || ticks == 0) return {};
    auto plugin = origin_plugin(*player);
    if (plugin.empty()) plugin = "Fallout4.esm";
    core::PlayerEventSample sample{generation, runtime.variant(), player->GetFormID(), std::move(plugin),
        playthrough_id(), now, ticks, level, player->IsInCombat()};
    return runtime.generation() == generation ? std::optional{std::move(sample)} : std::nullopt;
}

struct FactionCapture {
    std::vector<core::FactionMembershipSnapshot> factions;
    std::string observation{"unavailable"};
    std::string completeness{"unavailable"};
};

#if !defined(SYNTH_WITH_F4SEVR)
// Flat only: copy the actor's runtime faction rank changes under one nonblocking read lease. False when the
// list is contended, missing or capped, so the caller cannot attest membership.
[[nodiscard]] inline bool
copy_faction_changes(const RE::Actor& actor, std::vector<std::pair<RE::TESFaction*, std::int16_t>>& changes_copy) {
    if (actor.extraList != nullptr) {
        // GetByType takes a blocking lock and releases it before callers read its result.
        // Hold one nonblocking read lease while copying; resolve names only after release.
        const TryReadLock lock{actor.extraList->extraRWLock};
        if (!lock.owns_lock()) return false;
        if (actor.extraList->extraData.HasType(RE::ExtraFactionChanges::TYPE)) {
            // The pinned flat BaseExtraList is standard-layout: head, tail, flags.
            // Copy its private first pointer without aliasing or importing a VR layout.
            static_assert(std::is_standard_layout_v<RE::BaseExtraList> &&
                          std::is_trivially_copyable_v<RE::BaseExtraList>);
            static_assert(sizeof(RE::BaseExtraList) == 3 * sizeof(void*));
            RE::BSExtraData* entry{};
            std::memcpy(&entry, &actor.extraList->extraData, sizeof(entry));
            const RE::ExtraFactionChanges* changes{};
            for (std::size_t inspected = 0; entry != nullptr && inspected < maximum_extra_data_entries;
                 entry = entry->next, ++inspected) {
                if (entry->GetExtraType() == RE::ExtraFactionChanges::TYPE) {
                    changes = static_cast<const RE::ExtraFactionChanges*>(entry);
                    break;
                }
            }
            // A flagged-but-missing record or a capped/cyclic chain cannot attest membership.
            if (changes == nullptr) return false;
            if (changes->factionChanges.size() > maximum_faction_source_entries) return false;
            changes_copy.reserve(changes->factionChanges.size());
            for (const auto& membership : changes->factionChanges) {
                changes_copy.emplace_back(membership.faction, static_cast<std::int16_t>(membership.rank));
            }
        }
    }
    return true;
}

// Flat only, shallow: Fallout4.esm CurrentCompanionFaction (00023C01) at rank >= 0, with no name reads.
// nullopt when membership cannot be read, so a party member is not taken as having left.
[[nodiscard]] inline std::optional<bool> current_companion_faction(const RE::Actor& actor, const RE::TESNPC* npc) {
    constexpr std::uint32_t current_companion_faction_id = 0x00023C01U;
    if (npc == nullptr || npc->factions.size() > maximum_faction_source_entries) return std::nullopt;
    std::vector<std::pair<RE::TESFaction*, std::int16_t>> changes;
    if (!copy_faction_changes(actor, changes)) return std::nullopt;
    std::optional<std::int16_t> rank;
    for (const auto& membership : npc->factions)
        if (membership.faction != nullptr && membership.faction->GetFormID() == current_companion_faction_id)
            rank = static_cast<std::int16_t>(membership.rank);
    for (const auto& [faction, changed] : changes)
        if (faction != nullptr && faction->GetFormID() == current_companion_faction_id) rank = changed;
    return rank.has_value() && *rank >= 0;
}

// Shallow guard faction membership check (DEFAULT_OBJECT::kGuardFaction, fallback IsGuardFaction 00000018).
[[nodiscard]] inline bool guard_faction_member(const RE::Actor& actor, const RE::TESNPC* npc) {
    if (npc == nullptr || npc->factions.size() > maximum_faction_source_entries) return false;
    std::uint32_t guard_faction_id = 0x00000018U;
    if (const auto* dobj = RE::BGSDefaultObjectManager::GetSingleton()) {
        if (const auto* guard = dobj->GetDefaultObject<RE::TESFaction>(RE::DEFAULT_OBJECT::kGuardFaction)) {
            guard_faction_id = guard->GetFormID();
        }
    }
    std::vector<std::pair<RE::TESFaction*, std::int16_t>> changes;
    if (!copy_faction_changes(actor, changes)) return false;
    std::optional<std::int16_t> rank;
    for (const auto& membership : npc->factions)
        if (membership.faction != nullptr && membership.faction->GetFormID() == guard_faction_id)
            rank = static_cast<std::int16_t>(membership.rank);
    for (const auto& [faction, changed] : changes)
        if (faction != nullptr && faction->GetFormID() == guard_faction_id) rank = changed;
    return rank.has_value() && *rank >= 0;
}
#else
[[nodiscard]] inline bool guard_faction_member(const RE::Actor&, const RE::TESNPC* npc) {
    constexpr std::uint32_t guard_faction_id = 0x00000018U;
    if (npc == nullptr || npc->factions.size() > maximum_faction_source_entries) return false;
    for (const auto& membership : npc->factions)
        if (membership.faction != nullptr && membership.faction->GetFormID() == guard_faction_id && membership.rank >= 0)
            return true;
    return false;
}
#endif

// Copy ranks without waiting on actor extra data or repeatedly querying live membership.
[[nodiscard]] inline FactionCapture
faction_memberships(const RE::Actor& actor, const RE::TESNPC* npc) {
    if (npc == nullptr) return {{}, "unavailable"};
    if (npc->factions.size() > maximum_faction_source_entries) return {{}, "unavailable"};

    std::vector<std::pair<RE::TESFaction*, std::int16_t>> changes_copy;
#if !defined(SYNTH_WITH_F4SEVR)
    if (!copy_faction_changes(actor, changes_copy)) return {{}, "unavailable"};
#else
    (void)actor;
#endif

    std::unordered_map<std::uint32_t, core::FactionMembershipSnapshot> memberships;
    bool complete = true;
    const auto assign = [&](RE::TESFaction* faction, std::int16_t rank) {
        if (faction == nullptr) { complete = false; return; }
        if (rank < 0) {
            memberships.erase(faction->GetFormID());
            return;
        }
        auto plugin = origin_plugin(*faction);
        if (plugin.empty()) { complete = false; return; }
        auto name = bounded_label(faction->GetFullName());
        if (name.empty()) name = form_fallback(*faction);
        memberships.insert_or_assign(
            faction->GetFormID(),
            core::FactionMembershipSnapshot{
                faction->GetFormID(), std::move(plugin), std::move(name),
                bounded_label(faction->GetFormEditorID()), rank});
    };

    for (const auto& membership : npc->factions) {
        assign(membership.faction, static_cast<std::int16_t>(membership.rank));
    }
    // Runtime rank changes override the base record, including negative-rank removals.
    for (const auto& [faction, rank] : changes_copy) {
        assign(faction, rank);
    }

    std::vector<core::FactionMembershipSnapshot> result;
    result.reserve(std::min(memberships.size(), maximum_factions_per_actor));
    for (auto& [form_id, membership] : memberships) {
        (void)form_id;
        result.push_back(std::move(membership));
    }
    std::ranges::sort(result, [](const auto& left, const auto& right) {
        if (left.rank != right.rank) return left.rank > right.rank;
        if (left.origin_plugin != right.origin_plugin) {
            return left.origin_plugin < right.origin_plugin;
        }
        return left.form_id < right.form_id;
    });
    if (result.size() > maximum_factions_per_actor) {
        result.resize(maximum_factions_per_actor);
        complete = false;
    }
#if defined(SYNTH_WITH_F4SEVR)
    return {std::move(result), "base_only", complete ? "complete" : "partial"};
#else
    return {std::move(result), "effective", complete ? "complete" : "partial"};
#endif
}

// True when the faction's reaction list holds an enemy reaction toward the other faction (Faction.SetEnemy).
// Bounded; a malformed list reads as no reaction. Non-const: the pinned flat const BSSimpleList::begin() returns nothing.
[[nodiscard]] inline bool enemy_reaction(RE::TESFaction& faction, std::uint32_t other_id) {
    std::size_t inspected{};
    for (auto* reaction : faction.reactionList) {
        if (++inspected > maximum_faction_source_entries) return false;
        if (reaction != nullptr && reaction->form != nullptr && reaction->form->GetFormID() == other_id)
            return reaction->fightReaction == RE::FIGHT_REACTION::kEnemy;
    }
    return false;
}

// The player's live standing with the four major Fallout4.esm factions: a fixed list, never a faction scan.
// Hostile is the runtime player-enemy flag (Faction.SetPlayerEnemy; bit 3, never set in any Fallout4.esm FACT record)
// or an enemy reaction either way with PlayerFaction 0001C21C (Faction.SetEnemy). The Brotherhood's rank is the
// BoSPlayerRank global 0010E36E. Member is flat only: VR cannot copy the player's runtime faction changes.
[[nodiscard]] inline std::vector<core::FactionStanding> player_standing(const RE::Actor& player) {
    constexpr std::uint32_t player_faction_id = 0x0001C21CU;
    constexpr std::uint32_t player_enemy_flag = 1U << 3;
    constexpr std::uint32_t bos_player_rank_id = 0x0010E36EU;
    constexpr std::array<std::pair<core::StandingFaction, std::uint32_t>, 4> factions{{
        {core::StandingFaction::brotherhood_of_steel, 0x0005DE41U}, {core::StandingFaction::institute, 0x0005E558U},
        {core::StandingFaction::railroad, 0x000994F6U}, {core::StandingFaction::minutemen, 0x00068043U}}};
    auto* player_faction = RE::TESForm::GetFormByID<RE::TESFaction>(player_faction_id);
#if !defined(SYNTH_WITH_F4SEVR)
    const auto* npc = player.GetNPC();
    std::vector<std::pair<RE::TESFaction*, std::int16_t>> changes;
    const bool members = npc != nullptr && npc->factions.size() <= maximum_faction_source_entries &&
                         copy_faction_changes(player, changes);
#else
    (void)player;
#endif
    std::vector<core::FactionStanding> result;
    for (const auto& [name, form_id] : factions) {
        auto* faction = RE::TESForm::GetFormByID<RE::TESFaction>(form_id);
        if (faction == nullptr) continue;
        core::FactionStanding standing{name};
        standing.hostile = (faction->data.flags & player_enemy_flag) != 0 || enemy_reaction(*faction, player_faction_id) ||
                           (player_faction != nullptr && enemy_reaction(*player_faction, form_id));
#if !defined(SYNTH_WITH_F4SEVR)
        if (members) {
            std::optional<std::int16_t> rank;
            for (const auto& membership : npc->factions)
                if (membership.faction != nullptr && membership.faction->GetFormID() == form_id)
                    rank = static_cast<std::int16_t>(membership.rank);
            for (const auto& [changed, value] : changes)
                if (changed != nullptr && changed->GetFormID() == form_id) rank = value;
            standing.member = rank.has_value() && *rank >= 0;
        }
#endif
        if (name == core::StandingFaction::brotherhood_of_steel) {
            const auto* global = RE::TESForm::GetFormByID<RE::TESGlobal>(bos_player_rank_id);
            const auto value = global == nullptr ? -1.0F : global->GetValue();
            if (std::isfinite(value) && value >= 0.0F && value <= 15.0F)
                standing.rank = static_cast<std::uint8_t>(value);
        }
        result.push_back(standing);
    }
    return result;
}

[[nodiscard]] inline std::string life_state(const RE::Actor& actor) {
#if defined(SYNTH_WITH_F4SEVR)
    switch (static_cast<RE::LIFE_STATE>(actor.lifeState)) {
        case RE::LIFE_STATE::kAlive: return "alive";
        case RE::LIFE_STATE::kDying: return "dying";
        case RE::LIFE_STATE::kDead: return "dead";
        case RE::LIFE_STATE::kUnconscious: return "unconscious";
        case RE::LIFE_STATE::kReanimate: return "reanimate";
        case RE::LIFE_STATE::kRecycle: return "recycle";
        case RE::LIFE_STATE::kRestrained: return "restrained";
        case RE::LIFE_STATE::kEssentialDown: return "essential_down";
        case RE::LIFE_STATE::kBleedout: return "bleedout";
    }
#else
    switch (static_cast<RE::ACTOR_LIFE_STATE>(actor.lifeState)) {
        case RE::ACTOR_LIFE_STATE::kAlive: return "alive";
        case RE::ACTOR_LIFE_STATE::kDying: return "dying";
        case RE::ACTOR_LIFE_STATE::kDead: return "dead";
        case RE::ACTOR_LIFE_STATE::kUnconscious: return "unconscious";
        case RE::ACTOR_LIFE_STATE::kReanimate: return "reanimate";
        case RE::ACTOR_LIFE_STATE::kRecycle: return "recycle";
        case RE::ACTOR_LIFE_STATE::kRestrained: return "restrained";
        case RE::ACTOR_LIFE_STATE::kEssentialDown: return "essential_down";
        case RE::ACTOR_LIFE_STATE::kBleedout: return "bleedout";
    }
#endif
    return "unknown";
}

[[nodiscard]] inline std::string posture(const RE::Actor& actor) {
    switch (actor.DoGetSitSleepState()) {
        case RE::SIT_SLEEP_STATE::kNormal: return "normal";
        case RE::SIT_SLEEP_STATE::kWantToSit: return "want_to_sit";
        case RE::SIT_SLEEP_STATE::kWaitingForSitAnim: return "waiting_for_sit";
        case RE::SIT_SLEEP_STATE::kIsSitting: return "sitting";
        case RE::SIT_SLEEP_STATE::kWantToStand: return "want_to_stand";
        case RE::SIT_SLEEP_STATE::kWantToSleep: return "want_to_sleep";
        case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim: return "waiting_for_sleep";
        case RE::SIT_SLEEP_STATE::kIsSleeping: return "sleeping";
        case RE::SIT_SLEEP_STATE::kWantToWake: return "want_to_wake";
    }
    return "unknown";
}

#if !defined(SYNTH_WITH_F4SEVR)
// Pin under the owning ActorPackage lock; metadata and final native deletion run after unlock.
class FlatPackageReadLease final {
public:
    FlatPackageReadLease() = default;
    ~FlatPackageReadLease() {
        if (package_ == nullptr) return;
        REX::TAtomicRef count{package_->refCount};
        // Flat 1.11.240 releases +0xC4 and deletes only runtime-created packages (flag 0x800).
        // IsCreated() tests the form ID instead and is not the native package deletion rule.
        if (--count == 0 && (package_->data.packFlags & 0x800U) != 0) delete package_;
    }
    FlatPackageReadLease(const FlatPackageReadLease&) = delete;
    FlatPackageReadLease& operator=(const FlatPackageReadLease&) = delete;

    [[nodiscard]] bool try_acquire(RE::TESPackage* package) noexcept {
        static_assert(offsetof(RE::TESPackage, refCount) == 0xC4);
        static_assert(offsetof(RE::TESPackage, data) == 0x20);
        if (package == nullptr || package_ != nullptr) return false;
        REX::TAtomicRef count{package->refCount};
        auto expected = static_cast<std::uint32_t>(count);
        if (expected == 0 || expected == std::numeric_limits<std::uint32_t>::max()) return false;
        if (!count.compare_exchange_strong(expected, expected + 1)) return false;
        package_ = package;
        return true;
    }

private:
    RE::TESPackage* package_{};
};
#endif

[[nodiscard]] inline std::optional<core::PackageSnapshot> current_package(RE::Actor& actor) {
    auto* process = actor.currentProcess;
    if (process == nullptr) return std::nullopt;
    RE::TESPackage* package{};
#if !defined(SYNTH_WITH_F4SEVR)
    FlatPackageReadLease lease;
#endif
    {
#if !defined(SYNTH_WITH_F4SEVR)
        // Flat's running-package selector gives a non-null run-once package precedence.
        // Keep that observation locked through fallback; a busy override is unknown, not absent.
        std::optional<TrySpinLock> run_once_lock;
        if (process->middleHigh != nullptr) {
            auto& run_once = process->middleHigh->runOncePackage;
            run_once_lock.emplace(run_once.packageLock);
            if (!run_once_lock->owns_lock()) return std::nullopt;
            package = run_once.package;
        }
#endif
        std::optional<TrySpinLock> current_lock;
        if (package == nullptr) {
            current_lock.emplace(process->currentPackage.packageLock);
            if (!current_lock->owns_lock()) return std::nullopt;
            package = process->currentPackage.package;
        }
#if !defined(SYNTH_WITH_F4SEVR)
        if (!lease.try_acquire(package)) return std::nullopt;
#endif
    }
    if (package == nullptr) return std::nullopt;
    auto plugin = origin_plugin(*package);
    if (plugin.empty()) return std::nullopt;
    auto editor = bounded_label(package->GetFormEditorID());
    auto name = editor;
    if (name.empty()) name = form_fallback(*package);
    return core::PackageSnapshot{
        package->GetFormID(), std::move(plugin), std::move(name), std::move(editor)};
}

#if !defined(SYNTH_WITH_F4SEVR)
// Read an already-owned flat string without the engine's unbounded shallow-entry walk or pool mutation.
template <class String>
[[nodiscard]] inline std::optional<std::string> inventory_label(const String& text) {
    static_assert(std::is_standard_layout_v<String> && sizeof(String) == sizeof(void*));
    const RE::BSStringPool::Entry* entry{};
    std::memcpy(&entry, &text, sizeof(entry));
    for (std::size_t inspected = 0; entry != nullptr && inspected < 8; ++inspected) {
        if (entry->shallow()) {
            entry = entry->_right;
            if (entry == nullptr) return std::nullopt;
            continue;
        }
        if (entry->wide()) return std::nullopt;
        std::array<char, 256> copy{};
        std::copy_n(reinterpret_cast<const char*>(entry + 1),
                    std::min<std::size_t>(entry->_length, copy.size() - 1), copy.data());
        return bounded_label(copy.data());
    }
    if (entry != nullptr) return std::nullopt;
    return std::string{};
}

struct InventoryMetadata final {
    std::string name;
    RE::BSTSmartPointer<RE::TBO_InstanceData> instance;
    std::uint32_t reference_count{1};
    std::optional<std::uint32_t> reference_loaded_ammo;
    // Weapons and armor only: runtime FormIDs of the enabled fitted mods; empty means none read.
    std::vector<std::uint32_t> mods;
};

// Both native item getters take blocking extra-data locks; copy cached names and pin instances instead.
[[nodiscard]] inline std::optional<InventoryMetadata> inventory_metadata(
    RE::TESBoundObject& object, const RE::BSTSmartPointer<RE::ExtraDataList>& extra,
    std::uintptr_t count_vtable = 0, std::uintptr_t ammo_vtable = 0) {
    InventoryMetadata metadata;
    if (ammo_vtable != 0) metadata.reference_loaded_ammo = 0;
    if (extra != nullptr) {
        const TryReadLock lock{extra->extraRWLock};
        if (!lock.owns_lock()) return std::nullopt;
        static_assert(std::is_standard_layout_v<RE::BaseExtraList> &&
                      std::is_trivially_copyable_v<RE::BaseExtraList>);
        static_assert(sizeof(RE::BaseExtraList) == 3 * sizeof(void*));
        RE::BSExtraData* entry{};
        std::memcpy(&entry, &extra->extraData, sizeof(entry));
        const RE::ExtraTextDisplayData* text{};
        const RE::ExtraInstanceData* instance{};
        const RE::BSExtraData* count{};
        const RE::BSExtraData* ammo{};
        const RE::BGSObjectInstanceExtra* mods{};
        bool ambiguous_mods{};
        for (std::size_t inspected = 0; entry != nullptr && inspected < maximum_extra_data_entries;
             entry = entry->next, ++inspected) {
            if (entry->GetExtraType() == RE::ExtraTextDisplayData::TYPE) {
                if (text != nullptr) return std::nullopt;
                text = static_cast<const RE::ExtraTextDisplayData*>(entry);
            } else if (entry->GetExtraType() == RE::ExtraInstanceData::TYPE) {
                if (instance != nullptr) return std::nullopt;
                instance = static_cast<const RE::ExtraInstanceData*>(entry);
            } else if (count_vtable != 0 && entry->GetExtraType() == RE::EXTRA_DATA_TYPE::kCount) {
                if (count != nullptr) return std::nullopt;
                count = entry;
            } else if (ammo_vtable != 0 && entry->GetExtraType() == RE::EXTRA_DATA_TYPE::kAmmo) {
                if (ammo != nullptr) return std::nullopt;
                ammo = entry;
            } else if (entry->GetExtraType() == RE::BGSObjectInstanceExtra::TYPE &&
                       (object.Is(RE::ENUM_FORM_ID::kWEAP) || object.Is(RE::ENUM_FORM_ID::kARMO))) {
                // A second mod list is unexpected: report no mods rather than guess which one applies.
                ambiguous_mods = mods != nullptr;
                mods = static_cast<const RE::BGSObjectInstanceExtra*>(entry);
            }
        }
        if (entry != nullptr) return std::nullopt;
        if (extra->extraData.HasType(RE::ExtraTextDisplayData::TYPE) != (text != nullptr) ||
            extra->extraData.HasType(RE::ExtraInstanceData::TYPE) != (instance != nullptr)) return std::nullopt;
        if (count_vtable != 0) {
            if (extra->extraData.HasType(RE::EXTRA_DATA_TYPE::kCount) != (count != nullptr)) return std::nullopt;
            if (count != nullptr) {
                // Flat 1.11.240 count getter reads unsigned WORD at +0x18; an absent count means one.
                // Validate the native type before copying under the same read lease. See WORLD-ITEM-CAPTURE.md.
                static_assert(sizeof(RE::BSExtraData) == 0x18);
                std::uintptr_t observed_vtable{};
                std::memcpy(&observed_vtable, count, sizeof(observed_vtable));
                if (observed_vtable != count_vtable) return std::nullopt;
                std::uint16_t value{};
                std::memcpy(&value, reinterpret_cast<const std::byte*>(count) + 0x18, sizeof(value));
                if (value == 0) return std::nullopt;
                metadata.reference_count = value;
            }
        }
        if (ammo_vtable != 0) {
            if (extra->extraData.HasType(RE::EXTRA_DATA_TYPE::kAmmo) != (ammo != nullptr)) return std::nullopt;
            if (ammo != nullptr) {
                // Flat 1.11.240 getter28DAF0 reads DWORD+18. Absence is zero, unlike a failed read.
                std::uintptr_t observed_vtable{};
                std::memcpy(&observed_vtable, ammo, sizeof(observed_vtable));
                if (observed_vtable != ammo_vtable) return std::nullopt;
                std::uint32_t value{};
                std::memcpy(&value, reinterpret_cast<const std::byte*>(ammo) + 0x18, sizeof(value));
                metadata.reference_loaded_ammo = value;
            }
        }
        if (text != nullptr) {
            auto name = inventory_label(text->displayName);
            // An unresolved generated/quest name is not the base name. Let a later capture retry it.
            if (!name || name->empty()) return std::nullopt;
            metadata.name = std::move(*name);
        }
        if (instance != nullptr) {
            if (instance->base != nullptr && instance->base != &object) return std::nullopt;
            metadata.instance = instance->data;
        }
        // Copy the fitted mod list under the same read lease. BSTDataBuffer<1> holds `size` payload bytes followed by
        // one block header (size:24, id:8); block 0 is the ObjectIndexData array. An unreadable list only omits mods.
        if (mods != nullptr && !ambiguous_mods && mods->values != nullptr) {
            constexpr std::uint32_t row_size = sizeof(RE::BGSMod::ObjectIndexData);
            static_assert(row_size == 8);
            const auto* buffer = mods->values->buffer;
            const auto bytes = mods->values->size;
            if (buffer != nullptr && bytes != 0 && bytes <= 64 * row_size) {
                std::uint32_t header{};
                std::memcpy(&header, buffer + bytes, sizeof(header));
                const auto block_bytes = header & 0x00FFFFFFU;
                if ((header >> 24) == 0 && block_bytes <= bytes && block_bytes % row_size == 0) {
                    for (std::uint32_t offset = 0; offset < block_bytes && metadata.mods.size() < 32; offset += row_size) {
                        RE::BGSMod::ObjectIndexData row{};
                        std::memcpy(&row, buffer + offset, row_size);
                        if (row.objectID == 0 || row.disabled != 0 ||
                            std::ranges::find(metadata.mods, row.objectID) != metadata.mods.end()) continue;
                        metadata.mods.push_back(row.objectID);
                    }
                }
            }
        }
    }
    if (metadata.name.empty()) {
        if (const auto* full = object.As<RE::TESFullName>()) {
            auto name = inventory_label(full->fullName);
            if (!name) return std::nullopt;
            metadata.name = std::move(*name);
        }
        if (metadata.name.empty()) metadata.name = form_fallback(object);
    }
    return metadata;
}

struct InventoryStatistics final {
    double weight{};
    std::int32_t value{};
};

// Preserve effective engine stats (including Survival weight) without admitting recursive recipe valuation.
[[nodiscard]] inline std::optional<InventoryStatistics> inventory_statistics(
    RE::TESBoundObject& object, const RE::TBO_InstanceData* instance) {
    const auto type = object.GetFormType();
    if (type == RE::ENUM_FORM_ID::kCOBJ) return std::nullopt;
    if (const auto* magic = object.As<RE::MagicItem>()) {
        // These inventory magic classes have audited no-actor cost paths on flat 1.11.240.
        if (type != RE::ENUM_FORM_ID::kALCH && type != RE::ENUM_FORM_ID::kINGR &&
            type != RE::ENUM_FORM_ID::kSCRL) return std::nullopt;
        const auto* data = magic->GetData();
        if (data == nullptr) return std::nullopt;
        if ((data->flags & 1U) == 0) {
            if (magic->listOfEffects.size() > 128 ||
                (!magic->listOfEffects.empty() && magic->listOfEffects.data() == nullptr)) return std::nullopt;
            for (const auto* effect : magic->listOfEffects) {
                if (effect == nullptr || effect->effectSetting == nullptr || !std::isfinite(effect->rawCost))
                    return std::nullopt;
            }
        }
    }
    const auto weight = static_cast<double>(RE::TESWeightForm::GetFormWeight(&object, instance));
    // CommonLib exposes an unsigned return although the native routine uses signed -1 for no value component.
    const auto value = std::bit_cast<std::int32_t>(RE::TESValueForm::GetFormValue(&object, instance));
    if (!std::isfinite(weight) || weight > 100000.0 || (weight < 0.0 && weight != -1.0) || value < -1)
        return std::nullopt;
    // Only the engine's actual no-component sentinel becomes zero, never a skipped query.
    return InventoryStatistics{std::max(0.0, weight), std::max<std::int32_t>(0, value)};
}
#endif

// Copy bounded inventory structure under one try-lock, then resolve metadata without holding that engine lock.
// A nonzero equipped_limit keeps only equipped weapons and armor, at most that many, and is always partial.
template <class Clock = core::SnapshotClock>
[[nodiscard]] inline std::pair<std::vector<core::InventoryItemSnapshot>, std::string> inventory_snapshot(
    RE::TESObjectREFR& actor, typename Clock::time_point deadline = Clock::time_point::max(),
    std::size_t equipped_limit = 0) {
#if defined(SYNTH_WITH_F4SEVR)
    if (!vr_inventory_ready) return {{}, "unavailable"};
#endif
    if (actor.inventoryList == nullptr) return {{}, "unavailable"};
    // One read, one frame: at most 500 us under the list lock, then 2 ms naming rows (plus the one admitted row).
    // Running out of budget makes the read partial; callers that act on an inventory require complete.
    const auto started = Clock::now();
    if (started >= deadline) return {{}, "unavailable"};
    const auto structure_deadline = std::min(started + std::chrono::microseconds{500}, deadline);
    const auto metadata_deadline = std::min(started + std::chrono::milliseconds{2}, deadline);
    struct ItemCopy final {
        RE::BGSInventoryItem item;
        std::uint32_t count{};
        bool equipped{};
#if !defined(SYNTH_WITH_F4SEVR)
        RE::BSTSmartPointer<RE::ExtraDataList> extra;
#endif
    };
    // Each copied item retains the particular stack supplying its count/equipped/name/instance state.
    // Never retain references into the inventory vector or cache these copies across frames.
    static_assert(std::is_copy_constructible_v<RE::BGSInventoryItem>);
    std::vector<ItemCopy> copies;
    copies.reserve(maximum_inventory_copies);
    std::string observation{"complete"};
    {
        const TryReadLock lock{actor.inventoryList->rwLock};
        if (!lock.owns_lock()) return {{}, "unavailable"};
        std::size_t inspected{};
        for (const auto& item : actor.inventoryList->data) {
            if (inspected++ == maximum_inventory_entries) { observation = "partial"; break; }
            if (Clock::now() >= structure_deadline) { observation = "partial"; break; }
            if (item.object == nullptr || item.stackData == nullptr) {
                observation = "partial";
                continue;
            }
            // Stack accessors are inline field reads in both pinned runtime libraries.
            // Do not call item/name/instance engine routines inside this critical section.
            const auto first_copy=copies.size();
            std::size_t stacks{};
            auto stack = item.stackData;
            for (; stack != nullptr && stacks < 64; stack = stack->nextStack, ++stacks) {
                if (Clock::now() >= structure_deadline) { observation = "partial"; break; }
                const auto count=stack->GetCount();
                if (count==0) continue;
                if (count>2147483647U) { observation="partial";continue; }
                if (copies.size()==maximum_inventory_copies) { observation="partial";break; }
                if (equipped_limit != 0 && (!stack->IsEquipped() ||
                    !(item.object->Is(RE::ENUM_FORM_ID::kWEAP) || item.object->Is(RE::ENUM_FORM_ID::kARMO)))) continue;
                auto observed=item;
                // Metadata index zero now refers to this retained stack, not the original first stack.
                observed.stackData=stack;
                copies.push_back({std::move(observed),count,stack->IsEquipped()});
#if !defined(SYNTH_WITH_F4SEVR)
                copies.back().extra = stack->extra;
#endif
            }
            if (stack != nullptr) {
                observation="partial";
                copies.resize(first_copy); // A truncated/cyclic chain must not manufacture repeated instance rows.
                if (stacks<64) break; // The shared row/time budget was exhausted, not the per-item stack limit.
            }
        }
    }
    // Prioritize the actual equipped stacks before the wire cap, without calling metadata under the list lock.
    std::stable_sort(copies.begin(),copies.end(),[](const auto& left,const auto& right) {return left.equipped && !right.equipped;});
    // An equipped-only sample keeps weapons ahead of armor pieces when its small cap is reached.
    if (equipped_limit != 0)
        std::ranges::stable_partition(copies,[](const auto& copy) {return copy.item.object->Is(RE::ENUM_FORM_ID::kWEAP);});
    std::vector<core::InventoryItemSnapshot> result;
    result.reserve(std::min(copies.size(), maximum_inventory_items));
    for (auto& copy : copies) {
        if (result.size() == (equipped_limit != 0 ? equipped_limit : maximum_inventory_items)) { observation = "partial"; break; }
        // Work-admission deadline, not preemption: finish an admitted bounded row, then stop.
        // Retained native copies live only in this call; never join rows captured in different frames.
        if (Clock::now() >= metadata_deadline) { observation = "partial"; break; }
        auto& item = copy.item;
        auto plugin = origin_plugin(*item.object);
        if (plugin.empty()) { observation = "partial"; continue; }
#if !defined(SYNTH_WITH_F4SEVR)
        auto metadata = inventory_metadata(*item.object, copy.extra);
        if (!metadata) { observation = "partial"; continue; }
        auto name = std::move(metadata->name);
        auto* instance = metadata->instance.get();
#else
        auto name = bounded_label(item.GetDisplayFullName(static_cast<std::uint32_t>(0)));
        if (name.empty()) name = form_fallback(*item.object);
        auto* instance = item.GetInstanceData(0);
#endif
        // Base instances are embedded in the form, not separately owned heap objects.
        // Only ExtraInstanceData::data is retained by an intrusive smart pointer.
        if (instance == nullptr) instance = const_cast<RE::TBO_InstanceData*>(item.object->GetBaseInstanceData());
#if !defined(SYNTH_WITH_F4SEVR)
        const auto statistics = inventory_statistics(*item.object, instance);
        if (!statistics) { observation = "partial"; continue; }
        const auto raw_weight = statistics->weight;
        const auto raw_value = statistics->value;
#else
        const auto raw_weight = instance == nullptr ? 0.0 : static_cast<double>(instance->GetWeight());
        const auto raw_value = instance == nullptr ? 0 : instance->GetValue();
#endif
        core::InventoryItemSnapshot captured{
            item.object->GetFormID(), std::move(plugin), std::move(name), copy.count,
            std::max<std::int32_t>(0, raw_value),
            std::isfinite(raw_weight) && raw_weight > 0.0 ? raw_weight : 0.0,
            static_cast<std::uint16_t>(item.object->GetFormType()), copy.equipped};
#if !defined(SYNTH_WITH_F4SEVR)
        if (copy.equipped) captured.mod_form_ids = std::move(metadata->mods);
#endif
        if (!captured.valid()) { observation = "partial"; continue; }
        result.push_back(std::move(captured));
    }
    std::ranges::sort(result, [](const auto& left, const auto& right) {
        if (left.equipped != right.equipped) return left.equipped;
        if (left.display_name != right.display_name) return left.display_name < right.display_name;
        return left.form_id < right.form_id;
    });
    if (equipped_limit != 0 && observation == "complete") observation = "partial"; // Carried items were omitted.
    return {std::move(result), std::move(observation)};
}

struct QuestCapture final {
    std::vector<core::QuestSnapshot> quests;
    std::string observation{"unavailable"};
};

// Copy bounded quest evidence under a try-lock; skipped/opaque state never means observed empty.
[[nodiscard]] inline QuestCapture active_quest_snapshot(RE::PlayerCharacter& player) {
    QuestCapture captured;
    const TrySpinLock lock{player.questTargetLock};
    if (!lock.owns_lock()) return captured;
    captured.observation = "complete";
    std::vector<RE::TESQuest*> quests;
    quests.reserve(16);
    const auto remember = [&](RE::TESQuest* quest) {
        if (quest == nullptr) { captured.observation = "partial"; return; }
        if (std::ranges::find(quests, quest) != quests.end()) return;
        if (quests.size() == 16) { captured.observation = "partial"; return; }
        quests.push_back(quest);
    };
    std::size_t inspected{};
    for (const auto& entry : player.questTargets) {
        if (inspected++ == 128) { captured.observation = "partial"; break; }
        remember(entry.first);
    }
#if !defined(SYNTH_WITH_F4SEVR)
    inspected = 0;
    for (const auto& instance : player.objectives) {
        if (inspected++ == 256) { captured.observation = "partial"; break; }
        if (instance.enstanceState == RE::QUEST_OBJECTIVE_STATE::kDisplayed) {
            if (instance.objective == nullptr) { captured.observation = "partial"; continue; }
            remember(instance.objective->ownerQuest);
        }
    }
#else
    // VR targets are partial. Only the optional VM observer can witness a displayed objective.
    captured.observation = "partial";
#endif
    for (auto* quest : quests) {
        auto plugin = origin_plugin(*quest);
        if (plugin.empty()) { captured.observation = "partial"; continue; }
        auto editor_id = bounded_label(quest->formEditorID.c_str());
        auto name = bounded_label(quest->TESFullName::GetFullName());
        if (name.empty()) name = editor_id;
        if (name.empty()) name = form_fallback(*quest);
        std::uint16_t active_objectives{};
        std::vector<std::string> objective_texts;
        std::string objective_observation{"unavailable"};
#if !defined(SYNTH_WITH_F4SEVR)
        objective_observation = "complete";
        inspected = 0;
        for (const auto& instance : player.objectives) {
            if (inspected++ == 256) { objective_observation = "partial"; break; }
            if (instance.enstanceState != RE::QUEST_OBJECTIVE_STATE::kDisplayed) continue;
            if (instance.objective == nullptr) { objective_observation = "partial"; continue; }
            if (instance.objective->ownerQuest != quest) continue;
            ++active_objectives;
            auto text = bounded_label(instance.objective->displayText.c_str());
            if (text.empty()) { objective_observation = "partial"; continue; }
            if (std::ranges::find(objective_texts, text) != objective_texts.end()) continue;
            if (objective_texts.size() == 8) { objective_observation = "partial"; continue; }
            if (text.size() == 255) objective_observation = "partial";
            objective_texts.push_back(std::move(text));
        }
#endif
        core::QuestSnapshot value{
            quest->GetFormID(), std::move(plugin), std::move(name), std::move(editor_id),
            quest->currentStage, active_objectives, std::move(objective_texts),
            std::move(objective_observation)};
#if !defined(SYNTH_WITH_F4SEVR)
        // Pinned flat QUEST_DATA::flags kActive (0x800) means tracked, not merely displayed.
        static_assert(offsetof(RE::QUEST_DATA, flags) == 4);
        static_assert(static_cast<std::uint16_t>(RE::QuestFlag::kActive) == 0x800);
        value.tracked = (quest->data.flags & static_cast<std::uint16_t>(RE::QuestFlag::kActive)) != 0;
#endif
        if (!value.valid()) { captured.observation = "partial"; continue; }
        captured.quests.push_back(std::move(value));
    }
    std::ranges::sort(captured.quests, [](const auto& left, const auto& right) {
        if (left.display_name != right.display_name) return left.display_name < right.display_name;
        return left.form_id < right.form_id;
    });
#if defined(SYNTH_WITH_F4SEVR)
    vrJournal.capture(captured.quests, core::SnapshotClock::now());
#endif
    return captured;
}

struct NearbyReferenceSnapshots final {
    std::vector<core::NearbyItemSnapshot> items;
    std::vector<core::PointOfInterestSnapshot> points_of_interest;
    std::string items_observation{"unavailable"};
    std::string points_of_interest_observation{"unavailable"};
};

inline constexpr double object_look_ray_distance = 1024.0;
inline constexpr auto recent_aimed_object_lifetime = std::chrono::seconds{5};

namespace object_probe {

// Templated member probes keep MSVC /permissive- compliant across CommonLibF4 and CommonLibF4VR.
template <class Light>
[[nodiscard]] inline bool light_is_carryable(const Light* light) noexcept {
    if (!light) return false;
    if constexpr (requires { light->data.flags.underlying(); }) {
        return (static_cast<std::uint32_t>(light->data.flags.underlying()) & 0x02U) != 0U;
    } else if constexpr (requires { static_cast<std::uint32_t>(light->data.flags); }) {
        return (static_cast<std::uint32_t>(light->data.flags) & 0x02U) != 0U;
    }
    return false;
}

template <class BoundObj>
[[nodiscard]] inline bool base_has_display_name(const BoundObj* base) noexcept {
    if (!base) return false;
    if constexpr (requires { base->template As<RE::TESFullName>(); }) {
        if (const auto* full = base->template As<RE::TESFullName>()) {
            const char* text = full->GetFullName();
            return text != nullptr && text[0] != '\0';
        }
    }
    return false;
}

template <class Node>
[[nodiscard]] inline bool read_world_bound_sphere(const Node* node, core::Vec3& center_out, double& radius_out) noexcept {
    if (!node) return false;
    if constexpr (requires { node->worldBound.center; node->worldBound.fRadius; }) {
        const core::Vec3 center{static_cast<double>(node->worldBound.center.x),
                                static_cast<double>(node->worldBound.center.y),
                                static_cast<double>(node->worldBound.center.z)};
        const double radius = static_cast<double>(node->worldBound.fRadius);
        if (center.finite() && std::isfinite(radius) && radius >= 0.0) {
            center_out = center;
            radius_out = std::max(radius, 8.0);
            return true;
        }
    }
    return false;
}

}  // namespace object_probe

// Game-thread only: remembers the last aimed non-actor object for 5 seconds so opening the Item NPC panel
// or Chat right after looking slightly away still offers it first.
class RecentAimedObjectCache final {
public:
    void record(std::uint32_t form_id, std::uint32_t cell_id,
                core::SnapshotClock::time_point now = core::SnapshotClock::now()) noexcept {
        if (form_id == 0 || cell_id == 0) return;
        form_id_ = form_id;
        cell_id_ = cell_id;
        seen_at_ = now;
    }

    [[nodiscard]] std::optional<std::uint32_t> recent(
        std::uint32_t cell_id, core::SnapshotClock::time_point now = core::SnapshotClock::now()) const noexcept {
        if (form_id_ == 0 || cell_id == 0 || cell_id_ != cell_id) return std::nullopt;
        if (now < seen_at_ || now - seen_at_ >= recent_aimed_object_lifetime) return std::nullopt;
        return form_id_;
    }

    void clear() noexcept {
        form_id_ = 0;
        cell_id_ = 0;
        seen_at_ = {};
    }

private:
    std::uint32_t form_id_{};
    std::uint32_t cell_id_{};
    core::SnapshotClock::time_point seen_at_{};
};

[[nodiscard]] inline RecentAimedObjectCache& recent_aimed_object_cache() noexcept {
    static RecentAimedObjectCache cache;
    return cache;
}

[[nodiscard]] inline bool is_nearby_item_type(RE::ENUM_FORM_ID type) noexcept {
    switch (type) {
        case RE::ENUM_FORM_ID::kARMO:
        case RE::ENUM_FORM_ID::kBOOK:
        case RE::ENUM_FORM_ID::kINGR:
        case RE::ENUM_FORM_ID::kMISC:
        case RE::ENUM_FORM_ID::kWEAP:
        case RE::ENUM_FORM_ID::kAMMO:
        case RE::ENUM_FORM_ID::kKEYM:
        case RE::ENUM_FORM_ID::kALCH:
        case RE::ENUM_FORM_ID::kNOTE:
        case RE::ENUM_FORM_ID::kLIGH:
            return true;
        default:
            return false;
    }
}

[[nodiscard]] inline bool is_carryable_nearby_item(const RE::TESBoundObject& base, RE::ENUM_FORM_ID type) noexcept {
    if (!is_nearby_item_type(type)) return false;
    if (type == RE::ENUM_FORM_ID::kLIGH) {
        return object_probe::light_is_carryable(base.As<RE::TESObjectLIGH>());
    }
    return true;
}

[[nodiscard]] inline std::string point_of_interest_kind(const RE::TESObjectREFR& reference,
                                                        RE::ENUM_FORM_ID type) {
    if (reference.extraList != nullptr && reference.extraList->HasType<RE::ExtraMapMarker>()) {
        return "map_marker";
    }
    switch (type) {
        case RE::ENUM_FORM_ID::kDOOR: return "door";
        case RE::ENUM_FORM_ID::kCONT: return "container";
        case RE::ENUM_FORM_ID::kACTI:
        case RE::ENUM_FORM_ID::kTACT: return "activator";
        case RE::ENUM_FORM_ID::kFLOR: return "flora";
        case RE::ENUM_FORM_ID::kFURN: return "furniture";
        case RE::ENUM_FORM_ID::kTERM: return "terminal";
        case RE::ENUM_FORM_ID::kMSTT:
        case RE::ENUM_FORM_ID::kLIGH:
            return object_probe::base_has_display_name(reference.GetObjectReference()) ? "activator" : std::string{};
        default: return {};
    }
}

[[nodiscard]] inline NearbyReferenceSnapshots nearby_reference_snapshots(
    RE::PlayerCharacter& player,
    const core::WorldPose& observer) {
    auto* cell = player.GetParentCell();
    if (cell == nullptr || cell->GetFormID() == 0) return {};
    auto cell_plugin = origin_plugin(*cell);
    if (cell_plugin.empty()) return {};

    std::vector<RE::NiPointer<RE::TESObjectREFR>> references;
    NearbyReferenceSnapshots result;
    {
        const TrySpinLock lock{cell->spinLock};
        if (!lock.owns_lock()) return {};
        result.items_observation = result.points_of_interest_observation = "complete";
        references.reserve(std::min<std::size_t>(cell->references.size(), maximum_cell_references));
        std::size_t inspected{};
        for (const auto& reference : cell->references) {
            if (inspected++ == maximum_cell_references) {
                result.items_observation = result.points_of_interest_observation = "partial";
                break;
            }
            if (reference != nullptr) references.push_back(reference);
        }
    }

    struct Candidate final {
        double distance{};
        std::uint32_t form_id{};
        bool prioritized{};
        std::optional<core::NearbyItemSnapshot> item;
        std::optional<core::PointOfInterestSnapshot> point_of_interest;
    };
    std::vector<Candidate> candidates;
    candidates.reserve(references.size());
    const auto grabbed = player.grabbedObject.get();
#if !defined(SYNTH_WITH_F4SEVR)
    const auto picked_ref_id = FlatPickedReference::read().value_or(0);
#else
    const std::uint32_t picked_ref_id = 0;
#endif
    std::uint32_t ray_hit_form_id{};
    double best_ray_along = object_look_ray_distance;
    bool picked_hit_object{};
    for (auto& reference : references) {
        if (reference == nullptr || reference.get() == &player || reference->GetFormID() == 0 ||
            reference->IsDeleted() || reference->IsDisabled()) {
            continue;
        }
        auto* base = reference->GetObjectReference();
        if (base == nullptr || base->GetFormID() == 0) {
            result.items_observation = result.points_of_interest_observation = "partial";
            continue;
        }
        const auto type = base->GetFormType();
        const bool is_item = is_carryable_nearby_item(*base, type);
        // Item rows take precedence and need no map-marker query (that getter takes a blocking extra-data lock).
        const auto poi_kind = is_item ? std::string{} : point_of_interest_kind(*reference, type);
        if (!is_item && poi_kind.empty()) continue;
        auto base_plugin = origin_plugin(*base);
        if (base_plugin.empty()) {
            if (is_item) result.items_observation = "partial";
            else result.points_of_interest_observation = "partial";
            continue;
        }
        std::optional<std::string> reference_plugin;
        if (const auto* file = reference->GetFile(0); file != nullptr) {
            auto candidate = bounded_label(file->GetFilename().data());
            if (!candidate.empty()) reference_plugin = std::move(candidate);
        }
        const auto position = point(reference->GetPosition());
        const auto delta = core::Vec3{position.x - observer.position().x,
                                      position.y - observer.position().y,
                                      position.z - observer.position().z};
        const auto distance = std::hypot(delta.x, delta.y, delta.z);
        if (!std::isfinite(distance)) {
            if (is_item) result.items_observation = "partial";
            else result.points_of_interest_observation = "partial";
            continue;
        }
        if (distance > 4096.0) continue;
        const auto along = delta.x * observer.forward().value().x +
                           delta.y * observer.forward().value().y +
                           delta.z * observer.forward().value().z;
        const auto perpendicular = std::sqrt(std::max(0.0, distance * distance - along * along));
        bool looking_at = along >= 0.0 && perpendicular <= 75.0;
        const auto ref_id = reference->GetFormID();
        if (picked_ref_id != 0 && ref_id == picked_ref_id) {
            looking_at = true;
            picked_hit_object = true;
        } else if (distance <= object_look_ray_distance && (is_item || (poi_kind != "door" && poi_kind != "map_marker"))) {
            core::Vec3 bound_center = position;
            double bound_radius = 8.0;
            (void)object_probe::read_world_bound_sphere(reference->Get3D(), bound_center, bound_radius);
            const core::Vec3 to_center{bound_center.x - observer.position().x,
                                       bound_center.y - observer.position().y,
                                       bound_center.z - observer.position().z};
            const double ray_along = to_center.x * observer.forward().value().x +
                                     to_center.y * observer.forward().value().y +
                                     to_center.z * observer.forward().value().z;
            if (ray_along > 0.0 && ray_along < best_ray_along) {
                const double dist_sq = to_center.x * to_center.x + to_center.y * to_center.y + to_center.z * to_center.z;
                const double ray_perp = std::sqrt(std::max(0.0, dist_sq - ray_along * ray_along));
                if (ray_perp <= bound_radius) {
                    best_ray_along = ray_along;
                    ray_hit_form_id = ref_id;
                }
            }
        }

        if (is_item) {
#if !defined(SYNTH_WITH_F4SEVR)
            static REL::Relocation<std::uintptr_t> count_vtable{RE::VTABLE::ExtraCount[0]};
            auto metadata = inventory_metadata(*base, reference->extraList, count_vtable.address());
            if (!metadata) { result.items_observation = "partial"; continue; }
            auto statistics = inventory_statistics(*base, metadata->instance.get());
            if (!statistics) { result.items_observation = "partial"; continue; }
            auto name = std::move(metadata->name);
            const auto count = metadata->reference_count;
            const auto weight = statistics->weight;
            const auto value = statistics->value;
#else
            auto name = bounded_label(reference->GetDisplayFullName());
            if (name.empty()) name = form_fallback(*base);
            auto* instance = const_cast<RE::TBO_InstanceData*>(base->GetBaseInstanceData());
            const auto raw_weight = instance == nullptr ? 0.0 : static_cast<double>(instance->GetWeight());
            const auto raw_value = instance == nullptr ? 0 : instance->GetValue();
            const std::uint32_t count = 1;
            const auto weight = std::isfinite(raw_weight) && raw_weight > 0.0 ? raw_weight : 0.0;
            const auto value = std::max<std::int32_t>(0, raw_value);
#endif
            const bool is_held = grabbed != nullptr && grabbed.get() == reference.get();
            candidates.push_back(Candidate{
                distance, ref_id, is_held || (picked_ref_id != 0 && ref_id == picked_ref_id),
                core::NearbyItemSnapshot{
                    ref_id, base->GetFormID(), cell->GetFormID(),
                    std::move(reference_plugin), std::move(base_plugin), cell_plugin,
                    std::move(name), position, distance,
                    weight, count, value,
                    static_cast<std::uint16_t>(type), reference->IsCrimeToActivate(),
                    looking_at, is_held},
                std::nullopt});
        } else {
            auto name = bounded_label(reference->GetDisplayFullName());
            if (name.empty()) name = form_fallback(*base);
            auto* lock = reference->GetLock();
            const auto locked = lock != nullptr &&
                                lock->GetLockLevel(reference.get()) != RE::LOCK_LEVEL::kUnlocked;
            candidates.push_back(Candidate{
                distance, ref_id, picked_ref_id != 0 && ref_id == picked_ref_id, std::nullopt,
                core::PointOfInterestSnapshot{
                    ref_id, base->GetFormID(), cell->GetFormID(),
                    std::move(reference_plugin), std::move(base_plugin), cell_plugin,
                    std::move(name), poi_kind, position, distance, locked, looking_at}});
        }
    }
    const auto now = core::SnapshotClock::now();
    std::uint32_t aimed_id = picked_hit_object ? picked_ref_id : ray_hit_form_id;
    if (aimed_id != 0) {
        recent_aimed_object_cache().record(aimed_id, cell->GetFormID(), now);
    } else if (const auto remembered = recent_aimed_object_cache().recent(cell->GetFormID(), now)) {
        aimed_id = *remembered;
    }
    if (aimed_id != 0) {
        for (auto& candidate : candidates) {
            if (candidate.form_id != aimed_id || candidate.distance > object_look_ray_distance) continue;
            candidate.prioritized = true;
            if (candidate.item) candidate.item->looking_at = true;
            if (candidate.point_of_interest) candidate.point_of_interest->looking_at = true;
        }
    }
    std::ranges::sort(candidates, [](const Candidate& left, const Candidate& right) {
        if (left.prioritized != right.prioritized) return left.prioritized;
        return left.distance < right.distance;
    });
    for (auto& candidate : candidates) {
        if (candidate.item) {
            if (result.items.size() < maximum_nearby_items && candidate.item->valid())
                result.items.push_back(std::move(*candidate.item));
            else result.items_observation = "partial";
        } else if (candidate.point_of_interest) {
            if (result.points_of_interest.size() < maximum_points_of_interest && candidate.point_of_interest->valid())
                result.points_of_interest.push_back(std::move(*candidate.point_of_interest));
            else result.points_of_interest_observation = "partial";
        }
    }
    return result;
}

// A bounded game-thread read of this actor's target, independent of the player's hostile actor list.
// Resolve one pinned-runtime handle and copy identity only; never scan or deep-capture its inventory.
[[nodiscard]] inline core::CombatTargetSnapshot combat_target_snapshot(const RE::Actor& owner,
                                                                       const std::string& playthrough) {
    if (owner.IsDead(false) || const_cast<RE::Actor&>(owner).IsDisabled()) return {};
    if (!owner.IsInCombat()) return {"none", std::nullopt};
    const auto handle = owner.currentCombatTarget;
    if (!handle) return {"none", std::nullopt};
    const auto target = handle.get();
    if (!target || target.get() == &owner || target->IsDead(false) || target->IsDisabled() ||
        target->IsDeleted() || !target->Get3D()) return {};
    // A combat-active player can retain a friendly focus handle. Only this owner's
    // hostile relation attests that its selected handle is an opponent.
    if (!const_cast<RE::Actor&>(owner).GetHostileToActor(target.get())) return {};
    const auto* owner_cell = owner.GetParentCell();
    const auto* target_cell = target->GetParentCell();
    if (!owner_cell || !target_cell || (owner_cell != target_cell &&
        (owner_cell->IsInterior() || target_cell->IsInterior() || !owner_cell->worldSpace ||
         owner_cell->worldSpace != target_cell->worldSpace))) return {};
    auto plugin = origin_plugin(*target);
    if (plugin.empty() && target->GetFormID() == 0x14) plugin = "Fallout4.esm";
    auto name = bounded_label(target->GetDisplayFullName());
    if (name.empty()) return {};  // An editor/form fallback is not a displayed opponent name.
    auto race = target->race ? bounded_label(target->race->GetFullName()) : std::string{};
    if (race.empty() && target->race) race = bounded_label(target->race->formEditorID.c_str());
    core::CombatantIdentity identity{target->GetFormID(), std::move(plugin), playthrough, std::move(name), std::move(race)};
    if (!identity.valid() || owner.currentCombatTarget != handle || !owner.IsInCombat()) return {};
    return {"identified", std::move(identity)};
}

// This NPC's own visual detection of the target now: line of sight, a positive visual level and a visible target.
// VR reads it through VrCombatAwareness, only while [VRContext] CombatAwareness is on and its IDs are mapped.
[[nodiscard]] inline bool visually_detects(RE::Actor& observer, RE::Actor& target) {
#if defined(SYNTH_WITH_F4SEVR)
    return VrCombatAwareness::sees(observer, target);
#else
    RE::DetectionData detection{};
    observer.CalculateDetectionFormula(&target, &detection);
    return detection.LOS && detection.detectionLevel.visualLevel > 0 && !detection.targetInvisible;
#endif
}

// Selected-speaker visual evidence (flat, and VR behind [VRContext] CombatAwareness). Hostile discovery supplies
// candidates, not knowledge; this NPC must visually detect each live incoming attacker now.
[[nodiscard]] inline std::vector<core::CombatContactSnapshot> combat_contacts_snapshot(
    const RE::Actor& observer, const std::string& playthrough, RE::PlayerCharacter* player) {
    std::vector<core::CombatContactSnapshot> result;
#if defined(SYNTH_WITH_F4SEVR)
    if (!VrCombatAwareness::ready()) return result;
#endif
    if (!player || &observer == player || observer.IsDead(false) ||
        const_cast<RE::Actor&>(observer).IsDisabled() || !observer.Get3D() ||
        (!observer.IsInCombat() && !player->IsInCombat())) return result;
    auto* lists=RE::ProcessLists::GetSingleton();
    if (!lists) return result;
    RE::BSScrapArray<RE::ActorHandle> candidates;
    (void)lists->AreHostileActorsNear(&candidates);
    const auto copy_identity=[&](const RE::Actor& value) {
        auto plugin=origin_plugin(value);
        if (plugin.empty() && value.GetFormID()==0x14) plugin="Fallout4.esm";
        auto race=value.race ? bounded_label(value.race->formEditorID.c_str()) : std::string{};
        return core::CombatantIdentity{value.GetFormID(),std::move(plugin),playthrough,
            bounded_label(const_cast<RE::Actor&>(value).GetDisplayFullName()),std::move(race)};
    };
    const auto same_area=[&](const RE::Actor& value) {
        const auto* a=observer.GetParentCell(); const auto* b=value.GetParentCell();
        return a && b && (a==b || (!a->IsInterior() && !b->IsInterior() && a->worldSpace && a->worldSpace==b->worldSpace));
    };
    const auto observer_position=point(observer.GetPosition());
    std::size_t inspected{};
    for (const auto& handle:candidates) {
        if (++inspected>64 || result.size()==8) break;
        const auto attacker=handle.get();
        if (!attacker || attacker.get()==&observer || attacker.get()==player || attacker->IsDead(false) ||
            attacker->IsDisabled() || attacker->IsDeleted() || !attacker->Get3D() ||
            !attacker->IsInCombat() || !same_area(*attacker)) continue;
        const auto incoming=attacker->currentCombatTarget;
        const auto target=incoming.get();
        if (!target || (target.get()!=&observer && target.get()!=player) ||
            !attacker->GetHostileToActor(target.get())) continue;
        const auto position=point(attacker->GetPosition());
        const auto dx=position.x-observer_position.x,dy=position.y-observer_position.y,dz=position.z-observer_position.z;
        const auto distance=std::sqrt(dx*dx+dy*dy+dz*dz);
        if (!std::isfinite(distance) || distance>2000.0) continue;
        if (!visually_detects(const_cast<RE::Actor&>(observer),*attacker)) continue;
        core::CombatContactSnapshot contact{copy_identity(*attacker),copy_identity(*target),distance,true,true,true};
        if (!contact.valid_for(observer.GetFormID(),origin_plugin(observer),playthrough,true,false) ||
            attacker->currentCombatTarget!=incoming || !attacker->IsInCombat() || attacker->IsDead(false)) continue;
        if (std::ranges::any_of(result,[&](const auto& item) { return item.actor.form_id==contact.actor.form_id &&
            item.actor.origin_plugin==contact.actor.origin_plugin; })) continue;
        result.push_back(std::move(contact));
    }
    return result;
}

// Broader nearby enemy observations (flat, and VR behind [VRContext] CombatAwareness), always owned by this selected NPC.
// Process-list handles are discovery candidates only: every accepted actor needs positive NPC visual detection.
[[nodiscard]] inline core::EnemyAwarenessSnapshot enemy_awareness_snapshot(
    const RE::Actor& observer,const std::string& playthrough,RE::PlayerCharacter* player) {
    core::EnemyAwarenessSnapshot result;
#if defined(SYNTH_WITH_F4SEVR)
    if (!VrCombatAwareness::ready()) return result;
#endif
    if (!player || &observer==player || observer.IsDead(false) ||
        const_cast<RE::Actor&>(observer).IsDisabled() || !observer.Get3D()) return result;
    auto* lists=RE::ProcessLists::GetSingleton();
    if (!lists) return result;
    result.available=true;
    const auto observer_position=point(observer.GetPosition());
    const auto copy_identity=[&](const RE::Actor& value) {
        auto plugin=origin_plugin(value);
        auto race=value.race ? bounded_label(value.race->formEditorID.c_str()) : std::string{};
        return core::CombatantIdentity{value.GetFormID(),std::move(plugin),playthrough,
            bounded_label(const_cast<RE::Actor&>(value).GetDisplayFullName()),std::move(race)};
    };
    const auto same_area=[&](const RE::Actor& value) {
        const auto* a=observer.GetParentCell();const auto* b=value.GetParentCell();
        return a && b && (a==b || (!a->IsInterior() && !b->IsInterior() && a->worldSpace && a->worldSpace==b->worldSpace));
    };
    const auto consider=[&](const auto& handle) {
        const auto actor=handle.get();
        if (!actor || actor.get()==&observer || actor.get()==player || actor->IsDisabled() || actor->IsDeleted() ||
            !actor->Get3D() || !same_area(*actor)) return;
        const auto position=point(actor->GetPosition());
        const auto dx=position.x-observer_position.x,dy=position.y-observer_position.y,dz=position.z-observer_position.z;
        const auto distance=std::sqrt(dx*dx+dy*dy+dz*dz);
        if (!std::isfinite(distance) || distance>2000.0) return;
        if (!visually_detects(const_cast<RE::Actor&>(observer),*actor)) return;
        auto identity=copy_identity(*actor);
        if (!identity.valid()) return;
        if (actor->IsDead(false)) {
            if (result.observed_dead.size()<8 && !std::ranges::any_of(result.observed_dead,[&](const auto& old){return core::same_enemy(old,identity);}))
                result.observed_dead.push_back(std::move(identity));
            return;
        }
        bool hostile=actor->GetHostileToActor(const_cast<RE::Actor*>(&observer)) || actor->GetHostileToActor(player);
        if (!hostile && actor->IsInCombat()) {
            const auto target=actor->currentCombatTarget.get();
            // The copied teammate flag is the same pinned native IsPlayerTeammate bit used in actor_snapshot.
            hostile=target && target.get()!=actor.get() && !target->IsDead(false) && !target->IsDisabled() &&
                !target->IsDeleted() && target->Get3D() && same_area(*target) &&
                (target->niFlags.flags & (1u<<26))!=0 && actor->GetHostileToActor(target.get());
        }
        if (!hostile || result.current.size()==8 ||
            std::ranges::any_of(result.current,[&](const auto& old){return core::same_enemy(old.actor,identity);})) return;
        result.current.push_back({std::move(identity),distance,true,actor->IsInCombat(),true});
    };
    // Do not make a follower's already selected combat target wait for the rotating process window.
    // Discovery near the player supplies handles only; consider() still requires THIS NPC's positive
    // visual detection and all ordinary liveness, distance, identity and hostile-relation checks.
    std::array<RE::ActorHandle,8> priority{};
    std::size_t priority_size{};
    const auto prioritize=[&](const RE::ActorHandle& handle) {
        if (!handle || priority_size==priority.size() ||
            std::find(priority.begin(),priority.begin()+priority_size,handle)!=priority.begin()+priority_size) return;
        priority[priority_size++]=handle;
    };
    prioritize(observer.currentCombatTarget);
    RE::BSScrapArray<RE::ActorHandle> discovered;
    (void)lists->AreHostileActorsNear(&discovered);
    for (const auto& handle:discovered) {
        if (priority_size==priority.size()) break;
        prioritize(handle);
    }
    // Keep the combined priority and rotating process scan within the same 64-inspection budget.
    const std::array<std::size_t,4> sizes{lists->highActorHandles.size(),lists->middleHighActorHandles.size(),
        lists->middleLowActorHandles.size(),lists->lowActorHandles.size()};
    const auto epoch=static_cast<std::uint64_t>(std::chrono::duration_cast<std::chrono::seconds>(core::SnapshotClock::now().time_since_epoch()).count());
    const auto handle_at=[&](std::size_t tier,std::size_t index)->RE::ActorHandle {
        switch (tier) {
        case 0: return lists->highActorHandles[static_cast<decltype(lists->highActorHandles.size())>(index)];
        case 1: return lists->middleHighActorHandles[static_cast<decltype(lists->middleHighActorHandles.size())>(index)];
        case 2: return lists->middleLowActorHandles[static_cast<decltype(lists->middleLowActorHandles.size())>(index)];
        default: return lists->lowActorHandles[static_cast<decltype(lists->lowActorHandles.size())>(index)];
        }
    };
    core::visit_enemy_awareness_candidates<RE::ActorHandle>(
        std::span<const RE::ActorHandle>{priority.data(),priority_size},sizes,epoch,handle_at,consider);
    return result;
}

// Capture only the known observer's bounded evidence; no inventory, faction, quest or world snapshot.
[[nodiscard]] inline core::EnemyAwarenessSnapshot background_enemy_awareness(const core::CombatantIdentity& owner) {
#if defined(SYNTH_WITH_F4SEVR)
    if (!VrCombatAwareness::ready()) return {};
#endif
    if (owner.playthrough_id!=playthrough_id() || menu_mode_active()) return {};
    auto* player=RE::PlayerCharacter::GetSingleton();
    auto* actor=RE::TESForm::GetFormByID<RE::Actor>(owner.form_id);
    if (!player || !actor || actor==player || actor->IsDead(false) || actor->IsDisabled() || actor->IsDeleted() ||
        !actor->Get3D() || origin_plugin(*actor)!=owner.origin_plugin) return {};
    const auto* a=actor->GetParentCell();const auto* b=player->GetParentCell();
    if (!a || !b || (a!=b && (a->IsInterior() || b->IsInterior() || !a->worldSpace || a->worldSpace!=b->worldSpace))) return {};
    return enemy_awareness_snapshot(*actor,owner.playthrough_id,player);
}

[[nodiscard]] inline core::ActorSnapshot actor_snapshot(const RE::Actor& actor,
                                                        const std::string& playthrough,
                                                        RE::PlayerCharacter* player,
                                                        bool include_inventory = false,
                                                        bool include_details = true,
                                                        [[maybe_unused]] std::uint32_t observation_handle = 0) {
    const auto* display = const_cast<RE::Actor&>(actor).GetDisplayFullName();
    const auto name = display == nullptr || *display == '\0' ? std::string{"Unnamed actor"}
                                                              : std::string{display};
    auto plugin = origin_plugin(actor);
    if (plugin.empty() && actor.GetFormID() == 0x14) {
        plugin = "Fallout4.esm";
    }
    auto& mutable_actor = const_cast<RE::Actor&>(actor);
    auto race = actor.race == nullptr ? std::string{}
                                      : bounded_label(actor.race->formEditorID.c_str());
    if (race.empty() && actor.race != nullptr) race = bounded_label(actor.race->GetFullName());
    if (race.empty() && actor.race != nullptr) race = form_fallback(*actor.race);
    auto* npc = actor.GetNPC();
    const auto base_form_id = npc == nullptr ? actor.GetFormID() : npc->GetFormID();
    auto base_plugin = npc == nullptr ? plugin : origin_plugin(*npc);
#if defined(SYNTH_WITH_F4SEVR)
    // Ordinary snapshots can use reference defaults. A return needs the actual base and its plugin.
    if (!npc || !base_form_id || base_plugin.empty()) observation_handle = 0;
#endif
    if (base_plugin.empty()) base_plugin = plugin;
    std::string sex;
    std::string voice_type;
    if (npc != nullptr) {
        const auto actor_sex = npc->GetSex();
        sex = actor_sex == RE::SEX::kFemale ? "female"
              : actor_sex == RE::SEX::kMale ? "male"
                                             : "unknown";
        if (npc->voiceType != nullptr) {
            voice_type = bounded_label(npc->voiceType->formEditorID.c_str());
            if (voice_type.empty()) voice_type = form_fallback(*npc->voiceType);
        }
    }
    std::vector<core::FactionMembershipSnapshot> factions;
    std::string faction_observation{"unavailable"};
    std::string faction_completeness{"unavailable"};
    if (include_details) {
        auto captured_factions = faction_memberships(actor, npc);
        factions = std::move(captured_factions.factions);
        faction_observation = std::move(captured_factions.observation);
        faction_completeness = std::move(captured_factions.completeness);
    }
    // identity.runtime_actors: a runtime (0xFF) follower or workshop settler is asked to be named; the game thread names
    // it in the runtime actor pump. Fallout4.esm WorkshopNPCFaction (000337F3) marks a settler.
    if (include_details && (actor.GetFormID() >> 24) == 0xFF) {
        const bool settler = std::ranges::any_of(factions, [](const core::FactionMembershipSnapshot& faction) {
            return faction.form_id == 0x000337F3U && faction.origin_plugin == "Fallout4.esm"; });
        if (settler || (actor.niFlags.flags & (1u << 26)) != 0) (void)core::runtime_actor_store().want(actor.GetFormID());
    }
    const auto actor_life_state = life_state(actor);
    const auto actor_posture = posture(actor);
    const auto raw_movement_speed = static_cast<double>(actor.DoGetCurrentSpeed());
    const auto movement_speed = std::isfinite(raw_movement_speed)
                                    ? std::clamp(raw_movement_speed, 0.0, 100000.0)
                                    : 0.0;
    auto package = include_details ? current_package(mutable_actor)
                                   : std::optional<core::PackageSnapshot>{};
    const auto* actor_values = RE::ActorValue::GetSingleton();
    const auto health = actor_value_percent(actor, actor_values == nullptr ? nullptr : actor_values->health);
    const auto action_points = actor_value_percent(actor, actor_values == nullptr ? nullptr : actor_values->actionPoints);
    auto inventory = include_inventory ? inventory_snapshot(mutable_actor)
        : std::pair<std::vector<core::InventoryItemSnapshot>, std::string>{{}, "unavailable"};
    // Copied conversation admission only; use the same area rule as requested_actor_snapshot.
    const auto* player_cell = player ? player->GetParentCell() : nullptr;
    const auto* actor_cell = actor.GetParentCell();
    const bool conversation_area = player_cell && actor_cell && mutable_actor.Get3D() &&
        !mutable_actor.IsDeleted() && (player_cell == actor_cell ||
        (!player_cell->IsInterior() && !actor_cell->IsInterior() && player_cell->worldSpace &&
         player_cell->worldSpace == actor_cell->worldSpace));
    auto captured = core::ActorSnapshot{actor.GetFormID(), name, point(actor.GetPosition()), std::move(plugin), playthrough,
            !actor.IsDead(false), mutable_actor.IsDisabled(), actor.IsInCombat(),
            player != nullptr && &actor != player && mutable_actor.GetHostileToActor(player),
            mutable_actor.IsSneaking(), std::max<std::int16_t>(1, mutable_actor.GetLevel()),
            std::move(race), std::move(sex), std::move(voice_type),
            (actor.niFlags.flags & (1u << 26)) != 0,
            health.value_or(0.0), action_points.value_or(0.0),
            std::move(inventory.first),
            std::nullopt, std::move(factions), std::move(faction_observation),
            actor_life_state, actor_posture, actor.GetWeaponMagicDrawn(), movement_speed,
            actor.DoGetSprinting(), actor.talkingToPlayer != 0,
            RE::PowerArmor::ActorInPowerArmor(actor), std::move(package), base_form_id,
            std::move(base_plugin), std::move(inventory.second), std::move(faction_completeness),
            health.has_value(), action_points.has_value(), conversation_area,
            combat_target_snapshot(actor, playthrough),
            include_details ? combat_contacts_snapshot(actor,playthrough,player) : std::vector<core::CombatContactSnapshot>{},
            include_details ? enemy_awareness_snapshot(actor,playthrough,player) : core::EnemyAwarenessSnapshot{},
            conversation_hold_observer && conversation_hold_observer(actor.GetFormID()),
            explicit_wait_observer ? explicit_wait_observer(actor.GetFormID()) : std::nullopt};
    // Deep capture only: no additional actor-value reads in the shallow discovery scan.
    core::ActorStats stats{};
    if (include_details && actor_values) {
        const std::array<const RE::ActorValueInfo*,7> definitions{actor_values->strength,actor_values->perception,
            actor_values->endurance,actor_values->charisma,actor_values->intelligence,actor_values->agility,actor_values->luck};
        for (std::size_t index=0;index<definitions.size();++index) if (definitions[index]) {
            const core::ActorStatValue pair{actor.GetBaseActorValue(*definitions[index]),actor.GetActorValue(*definitions[index])};
            if (pair.valid()) stats[index]=pair;
        }
    }
    auto with_stats = std::move(captured)
        .with_actor_stats(std::move(stats))
        .with_is_child(actor.IsChild())
        .with_is_unique(npc != nullptr && npc->IsUnique())
        .with_is_guard(guard_faction_member(actor, npc));
#if defined(SYNTH_WITH_F4SEVR)
    if (observation_handle) with_stats = std::move(with_stats).with_observation_handle(observation_handle);
#else
    with_stats = std::move(with_stats).with_companion_faction(current_companion_faction(actor, npc));
#endif
    // Deep capture only; one bounded read set per selected actor, never in the shallow discovery scan.
    if (!include_details) return with_stats;
    auto condition = actor_condition_snapshot(mutable_actor, actor_values);
    // A throw here would abort the whole actor capture on the game thread; an invalid read is simply unobserved.
    if (!condition.valid()) condition = core::ActorCondition{};
    return std::move(with_stats).with_actor_condition(std::move(condition));
}

// Resolve a caller-named loaded actor even when process-list discovery omitted it from the nearest 64.
[[nodiscard]] inline std::optional<core::ActorSnapshot> requested_actor_snapshot(
    std::uint32_t form_id, const std::string& playthrough) {
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    if (manager == nullptr || manager->currentPlayerID == 0 || playthrough != playthrough_id()) return {};
    auto* player = RE::PlayerCharacter::GetSingleton();
    auto* actor = RE::TESForm::GetFormByID<RE::Actor>(form_id);
    if (player == nullptr || actor == nullptr || actor == player || !actor->Get3D()) return {};
    const auto* player_cell = player->GetParentCell();
    const auto* actor_cell = actor->GetParentCell();
    if (!player_cell || !actor_cell) return {};
    if (player_cell != actor_cell && (player_cell->IsInterior() || actor_cell->IsInterior() ||
        !player_cell->worldSpace || player_cell->worldSpace != actor_cell->worldSpace)) return {};
    return actor_snapshot(*actor, playthrough, player, false, false);
}

// Status-bearing exact-actor lookup for a retained conversation. Missing save/player/cell/3D prerequisites, an
// unresolved form or a different identity behind the same form are unavailable; only the exact actor observed
// dead, disabled, deleted or in a different interior/worldspace than the player is departed.
[[nodiscard]] inline runtime::RuntimeConversationActorStatus conversation_actor_presence(
    const runtime::RuntimeConversationActorRequest& request) {
    using Status = runtime::RuntimeConversationActorStatus;
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    if (manager == nullptr || manager->currentPlayerID == 0 || request.playthrough_id != playthrough_id()) return Status::unavailable;
    auto* player = RE::PlayerCharacter::GetSingleton();
    auto* actor = RE::TESForm::GetFormByID<RE::Actor>(request.form_id);
    if (player == nullptr || actor == nullptr || actor == player || origin_plugin(*actor) != request.origin_plugin)
        return Status::unavailable;
    auto* npc = actor->GetNPC();
    if (npc == nullptr || npc->GetFormID() != request.base_form_id || origin_plugin(*npc) != request.base_origin_plugin)
        return Status::unavailable;
    // Scene prerequisites come before any conclusive departure, so a missing cell never reads as departed.
    const auto* player_cell = player->GetParentCell();
    const auto* actor_cell = actor->GetParentCell();
    if (!player_cell || !actor_cell) return Status::unavailable;
    if (actor->IsDead(false) || actor->IsDisabled() || actor->IsDeleted()) return Status::departed;
    if (player_cell != actor_cell) {
        if (player_cell->IsInterior() || actor_cell->IsInterior()) return Status::departed;
        if (!player_cell->worldSpace || !actor_cell->worldSpace) return Status::unavailable;
        if (player_cell->worldSpace != actor_cell->worldSpace) return Status::departed;
    }
    return actor->Get3D() ? Status::present : Status::unavailable;
}

#if !defined(SYNTH_WITH_F4SEVR)
// Request-only player inventory capture; the caller preserves all original player facts and fences the native epoch.
[[nodiscard]] inline std::optional<core::ActorSnapshot> selected_player_inventory(const core::ActorSnapshot& selected) {
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    auto* player = RE::PlayerCharacter::GetSingleton();
    if (manager == nullptr || manager->currentPlayerID == 0 || player == nullptr ||
        selected.form_id() != 0x14 || selected.playthrough_id() != playthrough_id() || external_menu_mode_active()) return {};
    return actor_snapshot(*player, selected.playthrough_id(), player, true, false);
}
#endif

// Re-resolve only the selected same-frame NPC. No discovery scan or nearest-actor substitution.
[[nodiscard]] inline std::optional<core::ActorSnapshot> selected_actor_details(const core::ActorSnapshot& selected) {
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    if (manager == nullptr || manager->currentPlayerID == 0 || selected.playthrough_id() != playthrough_id()) return {};
    auto* player = RE::PlayerCharacter::GetSingleton();
    auto* actor = RE::TESForm::GetFormByID<RE::Actor>(selected.form_id());
    if (player == nullptr || actor == nullptr || actor == player || actor->IsDead(false) || actor->IsDisabled() ||
        origin_plugin(*actor) != selected.origin_plugin()) return {};
    auto* npc = actor->GetNPC();
    if (npc == nullptr || npc->GetFormID() != selected.base_form_id() || origin_plugin(*npc) != selected.base_origin_plugin()) return {};
    const auto started = core::SnapshotClock::now();
    auto observed = actor_snapshot(*actor, selected.playthrough_id(), player, true, true);
    const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(core::SnapshotClock::now() - started);
#if defined(SYNTH_WITH_F4SEVR)
    spdlog::info("SYNTH selected actor capture: form {:08X}, inventory {}, factions {} / {}, {} ms",
#else
    REX::INFO("SYNTH selected actor capture: form {:08X}, inventory {}, factions {} / {}, {} ms",
#endif
        selected.form_id(), observed.inventory_observation(), observed.faction_observation(),
        observed.faction_completeness(), elapsed.count());
    return observed;
}

#if !defined(SYNTH_WITH_F4SEVR)
// context.nearby_equipment.v1, game thread: the four nearest present NPCs other than the player and the selected actor
// get an equipped-only inventory (at most six worn or wielded items) through the same try-locked read, all inside one
// 2 ms budget. An actor that cannot be read, or shows no such gear, keeps its unavailable inventory.
[[nodiscard]] inline core::RuntimeSnapshot with_nearby_equipment(const core::RuntimeSnapshot& scene, std::uint32_t selected_form_id) {
    auto result = scene;
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    auto* player = RE::PlayerCharacter::GetSingleton();
    if (manager == nullptr || manager->currentPlayerID == 0 || player == nullptr ||
        scene.player().playthrough_id() != playthrough_id()) return result;
    const auto& origin = scene.player_pose().position();
    const auto distance_squared = [&](const core::ActorSnapshot* actor) {
        const auto dx = actor->position().x - origin.x, dy = actor->position().y - origin.y, dz = actor->position().z - origin.z;
        return dx * dx + dy * dy + dz * dz;
    };
    std::vector<const core::ActorSnapshot*> nearest;
    for (const auto& actor : scene.actors()) {
        if (actor.form_id() != selected_form_id && actor.form_id() != player->GetFormID() && actor.alive() && !actor.disabled() &&
            actor.conversation_area_available() && actor.inventory_observation() == "unavailable") nearest.push_back(&actor);
    }
    const auto count = std::min<std::size_t>(nearest.size(), 4);
    std::ranges::partial_sort(nearest, nearest.begin() + static_cast<std::ptrdiff_t>(count), {}, distance_squared);
    const auto deadline = core::SnapshotClock::now() + std::chrono::milliseconds{2};
    for (std::size_t index = 0; index < count; ++index) {
        const auto& selected = *nearest[index];
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(selected.form_id());
        if (actor == nullptr || actor == player || actor->IsDead(false) || actor->IsDisabled() || actor->IsDeleted() ||
            !actor->Get3D() || origin_plugin(*actor) != selected.origin_plugin()) continue;
        auto [items, observation] = inventory_snapshot(*actor, deadline, 6);
        if (items.empty() || observation != "partial") continue;
        try {
            result = result.with_actor_inventory(selected.form_id(), selected.origin_plugin(), selected.playthrough_id(),
                std::move(items), std::move(observation));
        } catch (const std::invalid_argument&) {
            continue; // An ambiguous or invalid sample is dropped whole.
        }
    }
    return result;
}
#endif

struct NearbyActorSnapshots final {
    std::vector<core::ActorSnapshot> actors;
    std::string observation{"unavailable"};
};

// Rolling discovery retains numeric aged handles, never engine references.
struct NearbyActorDiscovery final {
    core::ActorDiscoveryScan scan;
    std::array<std::uint32_t, maximum_nearby_actors> handles{};
    std::size_t count{};
};

[[nodiscard]] inline NearbyActorSnapshots nearby_actors(
    const RE::PlayerCharacter& player,
    const std::string& playthrough,
    NearbyActorDiscovery* discovery) {
    const auto* lists = RE::ProcessLists::GetSingleton();
    if (lists == nullptr || discovery == nullptr) {
        if (discovery) *discovery = {};
        return {};
    }
    NearbyActorSnapshots captured{{}, "complete"};

    struct Candidate final {
        double distance_squared{};
        std::uint32_t form_id{};
        RE::NiPointer<RE::Actor> reference;
        std::uint32_t handle{};
    };
    std::vector<Candidate> candidates;
    candidates.reserve(maximum_nearby_actors);
    std::unordered_set<std::uint32_t> retained;
    retained.reserve(maximum_nearby_actors);
    const auto nearer = [](const Candidate& left, const Candidate& right) {
        if (left.distance_squared != right.distance_squared) {
            return left.distance_squared < right.distance_squared;
        }
        return left.form_id < right.form_id;
    };
    const auto player_position = point(player.GetPosition());
    const auto consider = [&](const auto& handle) {
        auto actor = handle.get();
        if (!actor) { captured.observation = "partial"; return; }
        const auto form_id = actor->GetFormID();
        if (form_id == 0) { captured.observation = "partial"; return; }
        if (form_id == player.GetFormID() || retained.contains(form_id)) return;
        const auto actor_position = point(actor->GetPosition());
        const auto delta = core::Vec3{actor_position.x - player_position.x,
                                      actor_position.y - player_position.y,
                                      actor_position.z - player_position.z};
        const auto distance_squared = delta.x * delta.x + delta.y * delta.y + delta.z * delta.z;
        if (!std::isfinite(distance_squared)) { captured.observation = "partial"; return; }
        Candidate candidate{distance_squared, form_id, std::move(actor)};
        auto copied_handle = handle;
#if defined(SYNTH_WITH_F4SEVR)
        candidate.handle = copied_handle.native_handle();
#else
        candidate.handle = copied_handle.get_handle();
#endif
        // Keep the farthest retained actor at the heap root; all positions
        // are read again on this capture, including previously discovered actors.
        if (candidates.size() == maximum_nearby_actors) {
            captured.observation = "partial";
            if (!nearer(candidate, candidates.front())) return;
            auto identity = retained.extract(candidates.front().form_id);
            identity.value() = form_id;
            retained.insert(std::move(identity));
            std::pop_heap(candidates.begin(), candidates.end(), nearer);
            candidates.pop_back();
        } else {
            retained.insert(form_id);
        }
        candidates.push_back(std::move(candidate));
        std::push_heap(candidates.begin(), candidates.end(), nearer);
    };
#if defined(SYNTH_WITH_F4SEVR)
    // VR pointing selects among current actors, so the engine-bounded high tier is read whole on every
    // capture; only the three farther tiers share the rolling budget.
    const std::array<std::size_t, 4> sizes{0, lists->middleHighActorHandles.size(),
                                         lists->middleLowActorHandles.size(), lists->lowActorHandles.size()};
#else
    const std::array<std::size_t, 4> sizes{lists->highActorHandles.size(), lists->middleHighActorHandles.size(),
                                         lists->middleLowActorHandles.size(), lists->lowActorHandles.size()};
#endif
    const auto slices = discovery->scan.next(sizes);
    bool complete = true;
    for (std::size_t tier = 0; tier < 4; ++tier) if (slices[tier].count != sizes[tier]) complete = false;
    if (!complete) {
        captured.observation = "partial";
        for (std::size_t i = 0; i < discovery->count; ++i) {
            RE::ActorHandle handle;
            static_assert(sizeof(handle) == sizeof(std::uint32_t));
            std::memcpy(static_cast<void*>(&handle), &discovery->handles[i], sizeof(handle));
            consider(handle);
        }
    }
    discovery->count = 0;
    const auto scan = [&](const auto& handles, const core::ActorDiscoverySlice slice) {
        auto index = slice.begin;
        for (std::size_t i = 0; i < slice.count; ++i) {
            consider(handles[static_cast<decltype(handles.size())>(index)]);
            if (++index == handles.size()) index = 0;
        }
    };
#if defined(SYNTH_WITH_F4SEVR)
    for (const auto& handle : lists->highActorHandles) consider(handle);
#else
    scan(lists->highActorHandles, slices[0]);
#endif
    scan(lists->middleHighActorHandles, slices[1]);
    scan(lists->middleLowActorHandles, slices[2]);
    scan(lists->lowActorHandles, slices[3]);

    std::sort_heap(candidates.begin(), candidates.end(), nearer);
    auto& result = captured.actors;
    result.reserve(candidates.size());
    for (std::size_t index = 0; index < candidates.size(); ++index) {
        auto& candidate = candidates[index];
        if (candidate.reference == nullptr) { captured.observation = "partial"; continue; }
        try {
            result.push_back(actor_snapshot(*candidate.reference, playthrough,
                                            const_cast<RE::PlayerCharacter*>(&player),
                                            false, false, candidate.handle));
            discovery->handles[discovery->count++] = candidate.handle;
        } catch (const std::invalid_argument&) {
            // Dynamic references without a safe canonical plugin identity are not exposed.
            captured.observation = "partial";
        }
    }
    return captured;
}

[[nodiscard]] inline RE::NiAVObject* named_node(RE::NiAVObject* root,
                                                std::initializer_list<const char*> names) {
    if (root == nullptr) {
        return nullptr;
    }
    for (const auto* name : names) {
        if (auto* found = root->GetObjectByName(RE::BSFixedString{name}); found != nullptr) {
            return found;
        }
    }
    return nullptr;
}

#if !defined(SYNTH_WITH_F4SEVR)
// A94-3 [SpatialAudio] WallsBlockHearing and the base hearing distances, copied from the session configuration
// once per game-thread frame. Off by default; the hearing ray is unverified in game.
struct FlatHearingWalls final {
    bool enabled{};
    std::uint32_t interior_distance{1050};
    std::uint32_t exterior_distance{1750};
};
inline FlatHearingWalls flat_hearing_walls;

struct HearingPathSample final {
    bool clear{true};
    core::SnapshotClock::time_point at{};
};

// Cast head to head without a view cone. Failed queries and actor hits leave speech clear.
[[nodiscard]] inline bool hearing_ray_clear(RE::TESObjectCELL& cell, RE::PlayerCharacter& player, RE::Actor& listener) noexcept {
    try {
        const auto start = player.GetLookingAtLocation();
        const auto end = listener.GetLookingAtLocation();
        if (!point(start).finite() || !point(end).finite()) return true;
        RE::bhkPickData pick;
        pick.SetStartEnd(start, end);
        RE::CFilter filter{};
        filter.SetCollisionLayer(RE::COL_LAYER::kLOS);
        pick.castQuery.m_filterData.m_collisionFilterInfo = filter.filter;
        (void)cell.Pick(pick);
        if (pick.pickFailed || !pick.HasHit()) return true;
        const auto fraction = pick.GetHitFraction();
        if (!std::isfinite(fraction) || fraction < 0.0F || fraction >= 0.97F) return true;
        // A physics hit can lack a scene object. Resolving one can fault inside the engine.
        // Only known environmental layers establish obstruction. Actor and unknown layers fail open.
        const auto hit = pick.result.hitBodyInfo.shapeCollisionFilterInfo.val();
        if (hit.QNoCollision()) return true;
        switch (hit.GetCollisionLayer()) {
        case RE::COL_LAYER::kStatic:
        case RE::COL_LAYER::kAnimStatic:
        case RE::COL_LAYER::kTerrain:
        case RE::COL_LAYER::kGround:
        case RE::COL_LAYER::kTransparent:
        case RE::COL_LAYER::kProps:
        case RE::COL_LAYER::kClutterLarge:
        case RE::COL_LAYER::kInvisibleWall:
            return false;
        default:
            return true;
        }
    } catch (...) {
        return true;
    }
}

// A94-3, game thread: fill hearing_path_clear for captured actors in the player's area between half and twice (Shout)
// the base hearing distance, nearest first. Each actor is sampled at most once a second and a capture casts at
// most 16 new rays; an unsampled actor stays nullopt, which keeps today's hearing.
inline void sample_hearing_paths(std::vector<core::ActorSnapshot>& actors, RE::PlayerCharacter& player,
                                 const core::Vec3& origin, core::SnapshotClock::time_point now,
                                 std::unordered_map<std::uint32_t, HearingPathSample>& cache) {
    if (!flat_hearing_walls.enabled) { cache.clear(); return; }
    std::erase_if(cache, [&](const auto& entry) {
        return now < entry.second.at || now - entry.second.at >= std::chrono::seconds{1};
    });
    auto* cell = player.GetParentCell();
    if (cell == nullptr) return;
    const double base = cell->IsInterior() ? flat_hearing_walls.interior_distance : flat_hearing_walls.exterior_distance;
    std::vector<std::pair<double, std::size_t>> band;
    for (std::size_t index = 0; index < actors.size(); ++index) {
        const auto& actor = actors[index];
        if (!actor.conversation_area_available() || !actor.alive() || actor.disabled()) continue;
        const auto dx = actor.position().x - origin.x, dy = actor.position().y - origin.y, dz = actor.position().z - origin.z;
        const auto range = std::sqrt(dx * dx + dy * dy + dz * dz);
        if (std::isfinite(range) && range > base * 0.5 && range <= base * 2.0) band.emplace_back(range, index);
    }
    if (band.empty()) return;
    std::ranges::sort(band);
    std::size_t rays = 0;
    for (const auto& [range, index] : band) {
        auto& actor = actors[index];
        std::optional<bool> clear;
        if (const auto cached = cache.find(actor.form_id()); cached != cache.end()) {
            clear = cached->second.clear;
        } else if (rays < 16) {
            auto* reference = RE::TESForm::GetFormByID<RE::Actor>(actor.form_id());
            if (reference == nullptr || reference == &player || reference->IsDeleted() || !reference->Get3D()) continue;
            ++rays;
            clear = hearing_ray_clear(*cell, player, *reference);
            cache[actor.form_id()] = {*clear, now};
        }
        if (clear) actor = std::move(actor).with_hearing_path_clear(clear);
    }
}

struct FlatCaptureCache final {
    std::string playthrough;
    std::uint32_t cell_form_id{};
    std::vector<core::LoadedPlugin> loaded_plugins;
    QuestCapture active_quests;
    core::SnapshotClock::time_point next_quest_capture{};
    NearbyReferenceSnapshots nearby_references;
    NearbyActorDiscovery actor_discovery;
    std::unordered_map<std::uint32_t, HearingPathSample> hearing_paths;
};

inline FlatCaptureCache flat_capture_cache;

// A load boundary invalidates every pointer-derived context domain. The next
// bootstrap capture rebuilds only immutable identity before networking starts.
inline void reset_flat_capture_cache() noexcept {
    flat_capture_cache = {};
}

[[nodiscard]] inline const char* capture_purpose_name(
    runtime::RuntimeCapturePurpose purpose) noexcept {
    switch (purpose) {
        case runtime::RuntimeCapturePurpose::bootstrap: return "bootstrap";
        case runtime::RuntimeCapturePurpose::dialogue: return "dialogue";
        case runtime::RuntimeCapturePurpose::background: return "background";
        case runtime::RuntimeCapturePurpose::actor_events: return "actor_events";
        case runtime::RuntimeCapturePurpose::player_inventory: return "player_inventory";
    }
    return "unknown";
}

// Build a cheap connection snapshot first. Automatic background cadence stays
// on shallow actor data; deep player/inventory reads during the first cadence
// after a save load can wait on engine-owned state and freeze Fallout. Explicit
// dialogue captures refresh the bounded environment cache before a request.
[[nodiscard]] inline detail::CapturedRuntimeValues capture_flat(
    core::SnapshotClock::time_point now,
    runtime::RuntimeCapturePurpose purpose = runtime::RuntimeCapturePurpose::dialogue) {
    const auto started_at = std::chrono::steady_clock::now();
    const auto capture_owner = FlatPickedReference::stamp();
    const auto actor_events = purpose == runtime::RuntimeCapturePurpose::actor_events;
    const auto player_inventory = purpose == runtime::RuntimeCapturePurpose::player_inventory;
    const auto isolated = actor_events || player_inventory;
    auto* player = RE::PlayerCharacter::GetSingleton();
    auto* camera = RE::PlayerCamera::GetSingleton();
    if (player == nullptr || camera == nullptr || !camera->cameraRoot) {
        throw std::runtime_error{"Fallout 4 player camera is unavailable"};
    }
    const auto playthrough = playthrough_id();
    const auto ticks = game_time_ticks();
    const auto camera_pose = pose(camera->cameraRoot->world);
    if (flat_capture_cache.playthrough != playthrough) {
        reset_flat_capture_cache();
        flat_capture_cache.playthrough = playthrough;
    }
    if (flat_capture_cache.loaded_plugins.empty()) {
        flat_capture_cache.loaded_plugins = loaded_plugins();
    }
    const auto* cell = player->GetParentCell();
    const auto cell_form_id = cell == nullptr ? 0 : cell->GetFormID();
    if (flat_capture_cache.cell_form_id != cell_form_id) {
        flat_capture_cache.cell_form_id = cell_form_id;
        flat_capture_cache.nearby_references = {};
        flat_capture_cache.actor_discovery = {};
    }

    NearbyActorSnapshots actors;
    const auto bootstrap = purpose == runtime::RuntimeCapturePurpose::bootstrap;
    const auto dialogue = purpose == runtime::RuntimeCapturePurpose::dialogue;
    if (dialogue) REX::INFO("SYNTH capture: dialogue beginning nearby actors");
    if (!bootstrap && !isolated) {
        actors = nearby_actors(*player, playthrough, &flat_capture_cache.actor_discovery);
        sample_hearing_paths(actors.actors, *player, camera_pose.position(), now, flat_capture_cache.hearing_paths);
    }

    const char* refreshed_domain = "none";
    if (bootstrap) flat_capture_cache.next_quest_capture = now + std::chrono::seconds{5};
    const auto refresh_quests = !isolated && (dialogue || (!bootstrap && now >= flat_capture_cache.next_quest_capture));
    if (refresh_quests) {
        // Existing bounded, try-lock collector only; never add deep player or nearby-reference reads to cadence.
        flat_capture_cache.active_quests = active_quest_snapshot(*player);
        flat_capture_cache.next_quest_capture = now + std::chrono::seconds{5};
        refreshed_domain = "quest_journal";
    }
    if (purpose == runtime::RuntimeCapturePurpose::dialogue) {
        REX::INFO("SYNTH capture: dialogue quests returned; beginning nearby references");
        flat_capture_cache.nearby_references =
            nearby_reference_snapshots(*player, camera_pose);
        refreshed_domain = "dialogue_context";
    }

    if (dialogue) REX::INFO("SYNTH capture: dialogue references returned; beginning player/world");

    // Only the audited inventory collector is enabled, never deep faction/package reads.
    // No cross-frame inventory cache: every dialogue owns a fresh observation or explicit unavailability.
    // Under SYNTHPause (Prisma Chatbox), external_menu_mode_active() is false while menu_mode_active() is true,
    // so Prisma Chat turns still capture the player's live inventory without capturing during external game menus.
    const bool allow_player_inventory = (dialogue || player_inventory) && !external_menu_mode_active();
    auto player_state = allow_player_inventory && menu_mode_active()
        ? actor_snapshot(*player, playthrough, player, true, false)
        : actor_snapshot(*player, playthrough, player, (dialogue || player_inventory) && !menu_mode_active(), false);
    // Dialogue only: the player's condition, the same bounded read the responder gets. Faction, combat, awareness
    // and package reads stay off for the player.
    if (dialogue) {
        auto condition = actor_condition_snapshot(*player, RE::ActorValue::GetSingleton());
        if (!condition.valid()) condition = core::ActorCondition{};
        player_state = std::move(player_state).with_actor_condition(std::move(condition));
    }

    auto values = detail::CapturedRuntimeValues{
        camera_pose, std::nullopt, std::nullopt, std::nullopt,
        std::move(player_state),
        std::move(actors.actors), ticks, world_state(*player, ticks, flat_capture_cache.loaded_plugins),
        flat_capture_cache.loaded_plugins, flat_capture_cache.active_quests.quests,
        flat_capture_cache.nearby_references.items,
        flat_capture_cache.nearby_references.points_of_interest,
        refresh_quests || flat_capture_cache.active_quests.observation == "unavailable"
            ? flat_capture_cache.active_quests.observation : "cached",
        dialogue || flat_capture_cache.nearby_references.items_observation == "unavailable"
            ? flat_capture_cache.nearby_references.items_observation : "cached",
        dialogue || flat_capture_cache.nearby_references.points_of_interest_observation == "unavailable"
            ? flat_capture_cache.nearby_references.points_of_interest_observation : "cached",
        std::move(actors.observation)};
    // The player's faction standing rides with the scene (context.player_standing.v1); a separate fixed-list read.
    if (!bootstrap && !isolated && values.world) values.world->player_standing = player_standing(*player);
    if (!bootstrap && !isolated && !menu_mode_active()) {
        const auto pick_owner = FlatPickedReference::stamp();
        const auto raw_handle = FlatPickedReference::read();
        values.picked_observed = raw_handle.has_value();
        if (raw_handle && *raw_handle != 0) {
            // CommonLib's handle has no raw-value constructor. Its sole 32-bit field
            // is copied into a local handle, then resolved only on this game-pump lane.
            RE::ObjectRefHandle handle;
            static_assert(sizeof(handle) == sizeof(std::uint32_t));
            std::memcpy(static_cast<void*>(&handle), &*raw_handle, sizeof(handle));
            auto reference = handle.get();
            if (reference && reference->As<RE::Actor>()) {
                try { values.picked_actor = requested_actor_snapshot(reference->GetFormID(), playthrough); }
                catch (const std::invalid_argument&) { values.picked_actor.reset(); }
            }
        }
        if (pick_owner != FlatPickedReference::stamp()) {
            values.picked_observed = false;
            values.picked_actor.reset();
        }
    }
    const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(
        std::chrono::steady_clock::now() - started_at);
    if (dialogue) REX::INFO("SYNTH capture: dialogue complete in {} ms", elapsed.count());
    if (elapsed >= std::chrono::milliseconds{33}) {
        REX::WARN("SYNTH capture: {} took {} ms; refreshed {}", capture_purpose_name(purpose),
                  elapsed.count(), refreshed_domain);
    } else if (bootstrap) {
        REX::INFO("SYNTH capture: bootstrap complete in {} ms", elapsed.count());
    }

    // F4SE invalidates this epoch immediately, before its deferred runtime-generation update.
    if (FlatPickedReference::stamp() != capture_owner) {
        reset_flat_capture_cache();
        throw std::runtime_error{"Fallout 4 capture crossed a native load boundary"};
    }
    return values;
}
#endif

// VR capture cache, game pump only. Mirrors FlatCaptureCache: caches loaded_plugins per lifetime/playthrough,
// active_quests on a 5s cadence, cell-scoped nearby_references and rolling actor discovery, and takes the fast
// isolated path on actor_events captures.
struct VrCaptureCache final {
    std::uint64_t lifetime{};
    std::string playthrough;
    std::uint32_t cell_form_id{};
    std::vector<core::LoadedPlugin> loaded_plugins;
    QuestCapture active_quests;
    core::SnapshotClock::time_point next_quest_capture{};
    NearbyReferenceSnapshots nearby_references;
    NearbyActorDiscovery actor_discovery;
};

inline VrCaptureCache vr_capture_cache;

inline void reset_vr_capture_cache() noexcept {
    vr_capture_cache = {};
}

[[nodiscard]] inline detail::CapturedRuntimeValues capture_vr(
    core::SnapshotClock::time_point now,
    runtime::RuntimeCapturePurpose purpose = runtime::RuntimeCapturePurpose::dialogue) {
    auto* player = RE::PlayerCharacter::GetSingleton();
    auto* camera = RE::PlayerCamera::GetSingleton();
    if (player == nullptr || camera == nullptr || !camera->cameraRoot) {
        throw std::runtime_error{"Fallout 4 VR HMD camera is unavailable"};
    }
    const auto playthrough = playthrough_id();
    const auto ticks = game_time_ticks();
    auto* root = player->Get3D();
    auto* left = named_node(root, {"SecondaryWandNode", "SecondaryWand"});
    auto* right = named_node(root, {"PrimaryWandNode", "PrimaryWand"});
    const auto hmd_pose = pose(camera->cameraRoot->world);
    const auto bootstrap = purpose == runtime::RuntimeCapturePurpose::bootstrap;
    const auto dialogue = purpose == runtime::RuntimeCapturePurpose::dialogue;
    const auto isolated = purpose == runtime::RuntimeCapturePurpose::actor_events ||
                          purpose == runtime::RuntimeCapturePurpose::player_inventory;
    const auto lifetime = save_context_store.lifetime();
    if (vr_capture_cache.lifetime != lifetime || vr_capture_cache.playthrough != playthrough) {
        reset_vr_capture_cache();
        vr_capture_cache.lifetime = lifetime;
        vr_capture_cache.playthrough = playthrough;
    }
    if (vr_capture_cache.loaded_plugins.empty()) {
        vr_capture_cache.loaded_plugins = loaded_plugins();
    }
    const auto* cell = player->GetParentCell();
    const auto cell_form_id = cell == nullptr ? 0 : cell->GetFormID();
    if (vr_capture_cache.cell_form_id != cell_form_id) {
        vr_capture_cache.cell_form_id = cell_form_id;
        vr_capture_cache.nearby_references = {};
        vr_capture_cache.actor_discovery = {};
    }

    NearbyActorSnapshots actors;
    if (!bootstrap && !isolated) {
        actors = nearby_actors(*player, playthrough, &vr_capture_cache.actor_discovery);
    }

    if (bootstrap) vr_capture_cache.next_quest_capture = now + std::chrono::seconds{5};
    const bool refresh_quests = !isolated && (dialogue || (!bootstrap && now >= vr_capture_cache.next_quest_capture));
    if (refresh_quests) {
        vr_capture_cache.active_quests = active_quest_snapshot(*player);
        vr_capture_cache.next_quest_capture = now + std::chrono::seconds{5};
    }
    if (dialogue) {
        vr_capture_cache.nearby_references = nearby_reference_snapshots(*player, hmd_pose);
    }

    auto world = world_state(*player, ticks, vr_capture_cache.loaded_plugins);
    // The player's faction standing rides with the scene (context.player_standing.v1); VR reads no membership.
    if (!bootstrap && !isolated && world) world->player_standing = player_standing(*player);
    return {actor_pose(*player), hmd_pose,
            left == nullptr ? std::nullopt : std::optional{pose(left->world)},
            right == nullptr ? std::nullopt : std::optional{pose(right->world)},
            actor_snapshot(*player, playthrough, player, dialogue && !external_menu_mode_active(), !bootstrap && !isolated),
            std::move(actors.actors),
            ticks, std::move(world), vr_capture_cache.loaded_plugins,
            vr_capture_cache.active_quests.quests,
            vr_capture_cache.nearby_references.items,
            vr_capture_cache.nearby_references.points_of_interest,
            refresh_quests || vr_capture_cache.active_quests.observation == "unavailable"
                ? vr_capture_cache.active_quests.observation : "cached",
            dialogue || vr_capture_cache.nearby_references.items_observation == "unavailable"
                ? vr_capture_cache.nearby_references.items_observation : "cached",
            dialogue || vr_capture_cache.nearby_references.points_of_interest_observation == "unavailable"
                ? vr_capture_cache.nearby_references.points_of_interest_observation : "cached",
            std::move(actors.observation)};
}

}  // namespace synth::adapters::commonlib
