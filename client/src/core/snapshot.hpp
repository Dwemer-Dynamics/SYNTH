#pragma once

#include "generation.hpp"
#include "runtime_identity.hpp"
#include "combat_target.hpp"
#include "combat_contacts.hpp"
#include "enemy_awareness.hpp"

#include <algorithm>
#include <array>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <memory>
#include <optional>
#include <stdexcept>
#include <string>
#include <utility>
#include <vector>

namespace synth::core {

struct Vec3 final {
    double x{};
    double y{};
    double z{};

    [[nodiscard]] bool finite() const noexcept {
        return std::isfinite(x) && std::isfinite(y) && std::isfinite(z);
    }

    auto operator<=>(const Vec3&) const = default;
};

class UnitVector3 final {
public:
    [[nodiscard]] static UnitVector3 from(Vec3 value) {
        if (!value.finite()) {
            throw std::invalid_argument{"direction must be finite"};
        }
        const auto magnitude = std::hypot(value.x, value.y, value.z);
        if (!std::isfinite(magnitude) || magnitude <= 0.0) {
            throw std::invalid_argument{"direction must be nonzero"};
        }
        return UnitVector3{{value.x / magnitude, value.y / magnitude, value.z / magnitude}};
    }

    [[nodiscard]] constexpr const Vec3& value() const noexcept { return value_; }

    auto operator<=>(const UnitVector3&) const = default;

private:
    explicit constexpr UnitVector3(Vec3 value) noexcept : value_{value} {}
    Vec3 value_;
};

class WorldPose final {
public:
    WorldPose(Vec3 position, UnitVector3 forward, UnitVector3 up)
        : position_{position}, forward_{forward}, up_{up} {
        if (!position.finite()) {
            throw std::invalid_argument{"position must be finite"};
        }
    }

    [[nodiscard]] const Vec3& position() const noexcept { return position_; }
    [[nodiscard]] const UnitVector3& forward() const noexcept { return forward_; }
    [[nodiscard]] const UnitVector3& up() const noexcept { return up_; }

private:
    Vec3 position_;
    UnitVector3 forward_;
    UnitVector3 up_;
};

using SnapshotClock = std::chrono::steady_clock;

class TimedPose final {
public:
    TimedPose(WorldPose pose,
              SnapshotClock::time_point captured_at,
              SnapshotClock::duration maximum_age,
              std::uint64_t frame)
        : pose_{std::move(pose)},
          captured_at_{captured_at},
          maximum_age_{maximum_age},
          frame_{frame} {
        if (maximum_age < SnapshotClock::duration::zero()) {
            throw std::invalid_argument{"pose maximum age cannot be negative"};
        }
    }

    [[nodiscard]] const WorldPose& pose() const noexcept { return pose_; }
    [[nodiscard]] SnapshotClock::time_point captured_at() const noexcept { return captured_at_; }
    [[nodiscard]] SnapshotClock::duration maximum_age() const noexcept { return maximum_age_; }
    [[nodiscard]] std::uint64_t frame() const noexcept { return frame_; }

    [[nodiscard]] bool fresh_at(SnapshotClock::time_point now) const noexcept {
        return now >= captured_at_ && now - captured_at_ <= maximum_age_;
    }

private:
    WorldPose pose_;
    SnapshotClock::time_point captured_at_;
    SnapshotClock::duration maximum_age_;
    std::uint64_t frame_;
};

enum class PoseCapability : unsigned char {
    unavailable,
    fresh,
    stale,
};

enum class RuntimeCapability : unsigned char {
    notifications,
    hmd_pose,
    controller_pose,
    semantic_input,
};

// Physical scene identity is copied on the game thread; display labels never grant scene ownership.
struct SceneIdentity final {
    std::uint32_t cell_form_id{}, worldspace_form_id{};
    std::string cell_origin_plugin, worldspace_origin_plugin;

    [[nodiscard]] bool valid(bool interior) const noexcept {
        return cell_form_id != 0 && !cell_origin_plugin.empty() &&
            (interior ? worldspace_form_id == 0 && worldspace_origin_plugin.empty()
                      : worldspace_form_id != 0 && !worldspace_origin_plugin.empty());
    }
    bool operator==(const SceneIdentity&) const = default;
};

struct LocationIdentity final {
    std::uint32_t form_id{};
    std::string origin_plugin;

    [[nodiscard]] bool valid() const noexcept {
        return form_id != 0 && !origin_plugin.empty() && origin_plugin.size() <= 255 &&
            origin_plugin.find_first_of("/\\") == std::string::npos;
    }
    bool operator==(const LocationIdentity&) const = default;
};

// A BGSLocation named by its defining plugin and the FormID local to that plugin, decoded through
// the loaded plugin manifest. Unlike LocationIdentity it does not change with the load order.
struct LocalLocationIdentity final {
    std::string origin_plugin;
    std::uint32_t local_form_id{};
    std::string display_name;

    [[nodiscard]] bool same_form(const LocalLocationIdentity& other) const noexcept {
        return local_form_id == other.local_form_id && origin_plugin.size() == other.origin_plugin.size() &&
            std::ranges::equal(origin_plugin, other.origin_plugin, [](unsigned char left, unsigned char right) {
                return (left >= 'A' && left <= 'Z' ? left + 32 : left) == (right >= 'A' && right <= 'Z' ? right + 32 : right);
            });
    }
    bool operator==(const LocalLocationIdentity&) const = default;
};

inline constexpr std::size_t maximum_location_ancestry = 8;

// Why the parentLoc walk stopped. Only root proves the chain is complete; the other ends say that
// the next parent exists but is not exported, so a reader must never guess past the last entry.
enum class LocationAncestryEnd : unsigned char {
    root,
    unresolved,
    cycle,
    depth_limit,
};

// The player's current BGSLocation followed by its parentLoc chain, nearest first. Copied on the game
// thread; it describes where the captured scene is, not what any NPC knows.
struct LocationAncestry final {
    std::vector<LocalLocationIdentity> chain;
    LocationAncestryEnd end{LocationAncestryEnd::unresolved};

    [[nodiscard]] bool valid() const noexcept {
        if (chain.empty() || chain.size() > maximum_location_ancestry ||
            (end == LocationAncestryEnd::depth_limit && chain.size() != maximum_location_ancestry)) return false;
        for (std::size_t index = 0; index < chain.size(); ++index) {
            const auto& entry = chain[index];
            if (entry.local_form_id == 0 || entry.local_form_id > 0x00FFFFFFU || entry.origin_plugin.empty() ||
                entry.origin_plugin.size() > 255 || entry.origin_plugin.find_first_of("/\\") != std::string::npos ||
                entry.display_name.size() > 255) return false;
            for (std::size_t prior = 0; prior < index; ++prior) {
                if (chain[prior].same_form(entry)) return false;
            }
        }
        return true;
    }
    // The first entry is the same form as the runtime location_ref sent beside it.
    [[nodiscard]] bool valid_for(const LocationIdentity& current) const noexcept {
        if (!valid() || !current.valid() || (current.form_id >> 24) == 0xFFU) return false;
        const auto local = (current.form_id >> 24) == 0xFEU ? current.form_id & 0x0FFFU : current.form_id & 0x00FFFFFFU;
        return chain.front().origin_plugin == current.origin_plugin && chain.front().local_form_id == local;
    }
    bool operator==(const LocationAncestry&) const = default;
};

// The player's live standing with one of the four major Fallout4.esm factions (context.player_standing.v1).
// An empty optional was not readable on this runtime.
enum class StandingFaction : std::uint8_t { brotherhood_of_steel, institute, railroad, minutemen };

struct FactionStanding final {
    StandingFaction faction{};
    std::optional<bool> member;
    // Brotherhood of Steel only: the BoSPlayerRank global.
    std::optional<std::uint8_t> rank;
    bool hostile{};
};

[[nodiscard]] constexpr std::string_view standing_faction_name(StandingFaction faction) noexcept {
    switch (faction) {
    case StandingFaction::brotherhood_of_steel: return "brotherhood_of_steel";
    case StandingFaction::institute: return "institute";
    case StandingFaction::railroad: return "railroad";
    case StandingFaction::minutemen: return "minutemen";
    }
    return {};
}

struct WorldState final {
    std::string location;
    std::string cell;
    std::string worldspace;
    std::string weather;
    bool interior{};
    std::uint64_t game_time_ticks{};
    std::optional<SceneIdentity> scene;
    std::optional<LocationIdentity> location_ref;
    std::optional<LocationAncestry> location_ancestry;
    bool radstorm{};  // Outdoors under one of the radstorm weathers in core/radstorm_weather.hpp.
    // The player's live faction standing, read with the scene; empty on bootstrap and isolated captures.
    std::vector<FactionStanding> player_standing;
};

struct LoadedPlugin final {
    std::string name;
    bool light{};
    std::uint16_t compile_index{};
    std::uint16_t small_file_compile_index{};
    std::uint16_t partial_index{};
    std::string form_id_prefix;
};

// Decodes a runtime FormID only through the loaded plugin that defines it. A plugin missing from the
// manifest, a prefix that is not that plugin's full or light slot, or a runtime-created form is unresolved.
[[nodiscard]] inline std::optional<std::uint32_t> plugin_local_form_id(
    std::uint32_t runtime_form_id, const std::string& origin_plugin, const std::vector<LoadedPlugin>& plugins) {
    if (origin_plugin.empty()) return std::nullopt;
    const auto plugin = std::ranges::find(plugins, origin_plugin, &LoadedPlugin::name);
    if (plugin == plugins.end()) return std::nullopt;
    std::uint32_t local{};
    if (plugin->light) {
        if (plugin->partial_index > 0x0FFFU || (runtime_form_id >> 12) != (0xFE000U | plugin->partial_index))
            return std::nullopt;
        local = runtime_form_id & 0x0FFFU;
    } else {
        if (plugin->compile_index >= 0xFEU || (runtime_form_id >> 24) != plugin->compile_index) return std::nullopt;
        local = runtime_form_id & 0x00FFFFFFU;
    }
    if (local == 0) return std::nullopt;
    return local;
}

struct InventoryItemSnapshot final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string display_name;
    std::uint32_t count{};
    std::int32_t value{};
    double weight{};
    std::uint16_t form_type{};
    bool equipped{};
    // Flat only: runtime FormIDs of the mods fitted to an equipped weapon or armor instance; empty means unknown.
    std::vector<std::uint32_t> mod_form_ids;

    [[nodiscard]] bool valid() const noexcept {
        return form_id != 0 && !origin_plugin.empty() && origin_plugin.size() <= 255 && mod_form_ids.size() <= 32 &&
               origin_plugin.find_first_of("/\\") == std::string::npos &&
               (origin_plugin.ends_with(".esm") || origin_plugin.ends_with(".esp") ||
                origin_plugin.ends_with(".esl")) &&
               !display_name.empty() && display_name.size() <= 255 && count > 0 &&
               std::isfinite(weight) && weight >= 0.0 && weight <= 100000.0;
    }
};

struct VrQuestJournal final {
    bool active{};
    // Each row is a Papyrus objective index and its directly observed state.
    std::vector<std::pair<std::uint16_t, std::string>> rows;
    bool operator==(const VrQuestJournal&) const = default;
};

struct QuestSnapshot final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string display_name;
    std::string editor_id;
    std::uint16_t current_stage{};
    std::uint16_t active_objectives{};
    std::vector<std::string> objectives;
    std::string objectives_observation{"partial"};
    std::optional<bool> tracked;  // Unavailable is distinct from explicitly untracked.

    std::optional<VrQuestJournal> vr_journal{};

    bool operator==(const QuestSnapshot&) const = default;

    [[nodiscard]] bool valid() const noexcept {
        return form_id != 0 && !origin_plugin.empty() && origin_plugin.size() <= 255 &&
               origin_plugin.find_first_of("/\\") == std::string::npos &&
               (origin_plugin.ends_with(".esm") || origin_plugin.ends_with(".esp") ||
                origin_plugin.ends_with(".esl")) &&
               !display_name.empty() && display_name.size() <= 255 && editor_id.size() <= 255 &&
               objectives.size() <= 8 &&
               (objectives_observation == "complete" || objectives_observation == "partial" ||
                objectives_observation == "unavailable") &&
               (objectives_observation != "unavailable" || (objectives.empty() && active_objectives == 0)) &&
               std::ranges::all_of(objectives, [](const auto& objective) {
                   return !objective.empty() && objective.size() <= 255;
               });
    }
};

struct NearbyItemSnapshot final {
    std::uint32_t reference_id{}, base_form_id{}, cell_form_id{};
    std::optional<std::string> reference_origin_plugin;
    std::string base_origin_plugin, cell_origin_plugin, display_name;
    Vec3 position;
    double distance{}, weight{};
    std::uint32_t count{1};
    std::int32_t value{};
    std::uint16_t form_type{};
    bool stealing{}, looking_at{}, held{};

    [[nodiscard]] bool valid() const noexcept {
        const auto valid_plugin = [](const std::string& plugin) {
            return !plugin.empty() && plugin.size() <= 255 &&
                   plugin.find_first_of("/\\") == std::string::npos &&
                   (plugin.ends_with(".esm") || plugin.ends_with(".esp") ||
                    plugin.ends_with(".esl"));
        };
        return reference_id != 0 && base_form_id != 0 && cell_form_id != 0 &&
               (!reference_origin_plugin || valid_plugin(*reference_origin_plugin)) &&
               valid_plugin(base_origin_plugin) && valid_plugin(cell_origin_plugin) &&
               !display_name.empty() && display_name.size() <= 255 && position.finite() &&
               std::isfinite(distance) && distance >= 0.0 && distance <= 1000000.0 &&
               count > 0 && std::isfinite(weight) && weight >= 0.0 && weight <= 100000.0;
    }
};

struct PointOfInterestSnapshot final {
    std::uint32_t reference_id{}, base_form_id{}, cell_form_id{};
    std::optional<std::string> reference_origin_plugin;
    std::string base_origin_plugin, cell_origin_plugin, display_name, kind;
    Vec3 position;
    double distance{};
    bool locked{}, looking_at{};

    [[nodiscard]] bool valid() const noexcept {
        const auto valid_plugin = [](const std::string& plugin) {
            return !plugin.empty() && plugin.size() <= 255 &&
                   plugin.find_first_of("/\\") == std::string::npos &&
                   (plugin.ends_with(".esm") || plugin.ends_with(".esp") ||
                    plugin.ends_with(".esl"));
        };
        static constexpr std::array kinds{
            std::string_view{"door"}, std::string_view{"container"},
            std::string_view{"activator"}, std::string_view{"flora"},
            std::string_view{"furniture"}, std::string_view{"terminal"},
            std::string_view{"map_marker"},
        };
        return reference_id != 0 && base_form_id != 0 && cell_form_id != 0 &&
               (!reference_origin_plugin || valid_plugin(*reference_origin_plugin)) &&
               valid_plugin(base_origin_plugin) && valid_plugin(cell_origin_plugin) &&
               !display_name.empty() && display_name.size() <= 255 &&
               std::ranges::find(kinds, kind) != kinds.end() && position.finite() &&
               std::isfinite(distance) && distance >= 0.0 && distance <= 1000000.0;
    }
};

struct FactionMembershipSnapshot final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string display_name;
    std::string editor_id;
    std::int16_t rank{};

    [[nodiscard]] bool valid() const noexcept {
        const auto valid_plugin = !origin_plugin.empty() && origin_plugin.size() <= 255 &&
                                  origin_plugin.find_first_of("/\\") == std::string::npos &&
                                  (origin_plugin.ends_with(".esm") ||
                                   origin_plugin.ends_with(".esp") ||
                                   origin_plugin.ends_with(".esl"));
        return form_id != 0 && valid_plugin && !display_name.empty() &&
               display_name.size() <= 255 && editor_id.size() <= 255 &&
               rank >= 0 && rank <= 127;
    }
};

struct PackageSnapshot final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string display_name;
    std::string editor_id;

    [[nodiscard]] bool valid() const noexcept {
        const auto valid_plugin = !origin_plugin.empty() && origin_plugin.size() <= 255 &&
                                  origin_plugin.find_first_of("/\\") == std::string::npos &&
                                  (origin_plugin.ends_with(".esm") ||
                                   origin_plugin.ends_with(".esp") ||
                                   origin_plugin.ends_with(".esl"));
        return form_id != 0 && valid_plugin && !display_name.empty() &&
               display_name.size() <= 255 && editor_id.size() <= 255;
    }
};

// Copied engine base/current SPECIAL pairs, in SPECIAL order. A missing pair is unknown, not zero.
struct ActorStatValue final {
    double base{}, current{};
    [[nodiscard]] bool valid() const noexcept {
        return std::isfinite(base) && std::isfinite(current) && std::abs(base)<=1000000 && std::abs(current)<=1000000;
    }
};
using ActorStats = std::array<std::optional<ActorStatValue>, 7>;

// One copied, named condition entry: an exact form identity plus a short display name.
struct ActorConditionEntry final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string name;
    bool chem{};  // meaningful only for active effects: an alchemy-item source rather than another effect
    // Longest prefix of at most `limit` bytes that ends on a code-point boundary.
    [[nodiscard]] static std::string truncate_name(std::string name, std::size_t limit = 64) {
        if (name.size() <= limit) return name;
        std::size_t cut = limit;
        while (cut > 0 && (static_cast<unsigned char>(name[cut]) & 0xC0) == 0x80) --cut;
        name.resize(cut);
        return name;
    }
    // The plugin suffix is compared without regard to case: the game reports the file name as installed.
    [[nodiscard]] bool valid() const noexcept {
        const auto suffix_is = [this](const char* wanted) {
            if (origin_plugin.size() < 4) return false;
            for (std::size_t i = 0; i < 4; ++i) {
                const auto c = static_cast<unsigned char>(origin_plugin[origin_plugin.size() - 4 + i]);
                if ((c >= 'A' && c <= 'Z' ? c + 32 : c) != static_cast<unsigned char>(wanted[i])) return false;
            }
            return true;
        };
        return form_id != 0 && !origin_plugin.empty() && origin_plugin.size() <= 255 &&
               origin_plugin.find_first_of("/\\") == std::string::npos &&
               (suffix_is(".esm") || suffix_is(".esp") || suffix_is(".esl")) &&
               !name.empty() && name.size() <= 64;
    }
};

// The player's Survival-mode needs (context.actor_condition.survival.v1), read only for the player. Inactive carries no
// tiers. Each tier is the Fallout4.esm tier index (hunger and thirst 0..5, sleep 0..6); nullopt when unreadable.
struct SurvivalNeeds final {
    static constexpr std::uint8_t max_need_tier = 5;
    static constexpr std::uint8_t max_sleep_tier = 6;
    bool active{};
    std::optional<std::uint8_t> hunger;
    std::optional<std::uint8_t> thirst;
    std::optional<std::uint8_t> sleep;
    [[nodiscard]] bool valid() const noexcept {
        if (!active) return !hunger && !thirst && !sleep;
        return (!hunger || *hunger <= max_need_tier) && (!thirst || *thirst <= max_need_tier) &&
               (!sleep || *sleep <= max_sleep_tier);
    }
};

// Condition facts read once with the deep actor capture. The lists are bounded; `truncated` means a cap, an
// unreadable entry or a lost record can hide members. Empty lists with truncated=false mean none were found.
struct ActorCondition final {
    enum class Limb : std::uint8_t { head, torso, left_arm, right_arm, left_leg, right_leg };
    static constexpr std::size_t max_entries = 8;
    static constexpr std::size_t max_limbs = 6;
    bool observed{};
    std::optional<double> radiation_percent;  // radiation actor value / permanent health, 0..100; unverified against the HUD
    std::vector<ActorConditionEntry> addictions;
    std::vector<ActorConditionEntry> effects;
    std::vector<Limb> crippled_limbs;
    bool truncated{};
    std::optional<SurvivalNeeds> survival;  // player only; nullopt when not read
    [[nodiscard]] bool valid() const noexcept {
        if (!observed) return !radiation_percent && addictions.empty() && effects.empty() && crippled_limbs.empty() && !truncated &&
                              !survival;
        if (survival && !survival->valid()) return false;
        if (radiation_percent && (!std::isfinite(*radiation_percent) || *radiation_percent < 0.0 || *radiation_percent > 100.0)) return false;
        if (addictions.size() > max_entries || effects.size() > max_entries || crippled_limbs.size() > max_limbs) return false;
        for (const auto& entry : addictions) if (!entry.valid()) return false;
        for (const auto& entry : effects) if (!entry.valid()) return false;
        for (std::size_t i = 0; i < crippled_limbs.size(); ++i)
            for (std::size_t j = i + 1; j < crippled_limbs.size(); ++j) if (crippled_limbs[i] == crippled_limbs[j]) return false;
        return true;
    }
};

class ActorSnapshot final {
public:
    ActorSnapshot(std::uint32_t form_id,
                  std::string name,
                  Vec3 position,
                  std::string origin_plugin = "Fallout4.esm",
                  std::string playthrough_id = "unknown",
                  bool alive = true,
                  bool disabled = false,
                  bool in_combat = false,
                  bool hostile_to_player = false,
                  bool sneaking = false,
                  std::int16_t level = 1,
                  std::string race = {},
                  std::string sex = {},
                  std::string voice_type = {},
                  bool teammate = false,
                  double health_percent = 100.0,
                  double action_points_percent = 100.0,
                  std::vector<InventoryItemSnapshot> inventory = {},
                  std::optional<bool> line_of_sight = std::nullopt,
                  std::vector<FactionMembershipSnapshot> factions = {},
                  std::string faction_observation = "unavailable",
                  std::string life_state = "unknown",
                  std::string posture = "unknown",
                  bool weapon_drawn = false,
                  double movement_speed = 0.0,
                  bool sprinting = false,
                  bool talking_to_player = false,
                  bool in_power_armor = false,
                  std::optional<PackageSnapshot> current_package = std::nullopt,
                  std::uint32_t base_form_id = 0,
                  std::string base_origin_plugin = {},
                  std::string inventory_observation = "unavailable",
                  std::string faction_completeness = {},
                  bool health_percent_available = false,
                  bool action_points_percent_available = false,
                  bool conversation_area_available = false,
                  CombatTargetSnapshot combat_target = {},
                  std::vector<CombatContactSnapshot> combat_contacts = {},
                  EnemyAwarenessSnapshot enemy_awareness = {}, bool conversation_held = false,
                  std::optional<bool> wait_held = std::nullopt)
        : form_id_{form_id},
          name_{std::move(name)},
          position_{position},
          origin_plugin_{std::move(origin_plugin)},
          playthrough_id_{std::move(playthrough_id)},
          alive_{alive},
          disabled_{disabled},
          in_combat_{in_combat},
          hostile_to_player_{hostile_to_player},
          sneaking_{sneaking},
          level_{level},
          race_{std::move(race)},
          sex_{std::move(sex)},
          voice_type_{std::move(voice_type)},
          teammate_{teammate},
          health_percent_{health_percent},
          action_points_percent_{action_points_percent},
          inventory_{std::move(inventory)},
          line_of_sight_{line_of_sight},
          factions_{std::move(factions)},
          faction_observation_{std::move(faction_observation)},
          life_state_{std::move(life_state)},
          posture_{std::move(posture)},
          weapon_drawn_{weapon_drawn},
          movement_speed_{movement_speed},
          sprinting_{sprinting},
          talking_to_player_{talking_to_player},
          in_power_armor_{in_power_armor},
          current_package_{std::move(current_package)},
          base_form_id_{base_form_id == 0 ? form_id : base_form_id},
          base_origin_plugin_{base_origin_plugin.empty() ? origin_plugin_ : std::move(base_origin_plugin)},
          inventory_observation_{std::move(inventory_observation)},
          faction_completeness_{faction_completeness.empty()
              ? (faction_observation_ == "unavailable" ? "unavailable" : "partial")
              : std::move(faction_completeness)},
          health_percent_available_{health_percent_available},
          action_points_percent_available_{action_points_percent_available},
          conversation_area_available_{conversation_area_available},
          combat_target_{std::move(combat_target)}, combat_contacts_{std::move(combat_contacts)}, enemy_awareness_{std::move(enemy_awareness)}, conversation_held_{conversation_held}, wait_held_{wait_held} {
        const auto valid_plugin = !origin_plugin_.empty() && origin_plugin_.size() <= 255 &&
                                  origin_plugin_.find_first_of("/\\") == std::string::npos &&
                                  (origin_plugin_.ends_with(".esm") || origin_plugin_.ends_with(".esp") ||
                                   origin_plugin_.ends_with(".esl"));
        const auto valid_base_plugin = !base_origin_plugin_.empty() && base_origin_plugin_.size() <= 255 &&
                                       base_origin_plugin_.find_first_of("/\\") == std::string::npos &&
                                       (base_origin_plugin_.ends_with(".esm") ||
                                        base_origin_plugin_.ends_with(".esp") ||
                                        base_origin_plugin_.ends_with(".esl"));
        if (form_id == 0 || name_.empty() || name_.size() > 255 || !position_.finite() ||
            !valid_plugin || base_form_id_ == 0 || !valid_base_plugin ||
            playthrough_id_.empty() || playthrough_id_.size() > 128 || level_ < 1 ||
            race_.size() > 255 || sex_.size() > 16 || voice_type_.size() > 255 ||
            !std::isfinite(health_percent_) || health_percent_ < 0.0 || health_percent_ > 100.0 ||
            !std::isfinite(action_points_percent_) || action_points_percent_ < 0.0 ||
            action_points_percent_ > 100.0 || inventory_.size() > 512 ||
            !std::ranges::all_of(inventory_, &InventoryItemSnapshot::valid) ||
            (inventory_observation_ != "complete" && inventory_observation_ != "partial" &&
             inventory_observation_ != "unavailable") ||
            (inventory_observation_ == "unavailable" && !inventory_.empty()) ||
            factions_.size() > 32 ||
            !std::ranges::all_of(factions_, &FactionMembershipSnapshot::valid) ||
            (faction_observation_ != "effective" &&
             faction_observation_ != "base_only" &&
             faction_observation_ != "unavailable") ||
            (faction_completeness_ != "complete" && faction_completeness_ != "partial" &&
             faction_completeness_ != "unavailable") ||
            ((faction_observation_ == "unavailable") != (faction_completeness_ == "unavailable")) ||
            (faction_completeness_ == "unavailable" && !factions_.empty()) ||
            !valid_life_state(life_state_) || !valid_posture(posture_) ||
            !std::isfinite(movement_speed_) || movement_speed_ < 0.0 ||
            movement_speed_ > 100000.0 ||
            (current_package_ && !current_package_->valid()) ||
            !combat_target_.valid_for(form_id_, origin_plugin_, playthrough_id_, alive_, disabled_, in_combat_) ||
            !valid_combat_contacts(combat_contacts_,form_id_,origin_plugin_,playthrough_id_,alive_,disabled_) ||
            !valid_enemy_awareness(enemy_awareness_,form_id_,playthrough_id_,alive_,disabled_)) {
            throw std::invalid_argument{"actor snapshot fields are invalid"};
        }
    }

    [[nodiscard]] std::uint32_t form_id() const noexcept { return form_id_; }
    [[nodiscard]] const std::string& name() const noexcept { return name_; }
    [[nodiscard]] const Vec3& position() const noexcept { return position_; }
    [[nodiscard]] const std::string& origin_plugin() const noexcept { return origin_plugin_; }
    [[nodiscard]] std::uint32_t base_form_id() const noexcept { return base_form_id_; }
    [[nodiscard]] const std::string& base_origin_plugin() const noexcept { return base_origin_plugin_; }
    [[nodiscard]] const std::string& playthrough_id() const noexcept { return playthrough_id_; }
    [[nodiscard]] bool alive() const noexcept { return alive_; }
    [[nodiscard]] bool disabled() const noexcept { return disabled_; }
    [[nodiscard]] bool in_combat() const noexcept { return in_combat_; }
    [[nodiscard]] bool hostile_to_player() const noexcept { return hostile_to_player_; }
    [[nodiscard]] bool sneaking() const noexcept { return sneaking_; }
    [[nodiscard]] std::int16_t level() const noexcept { return level_; }
    [[nodiscard]] const std::string& race() const noexcept { return race_; }
    [[nodiscard]] const std::string& sex() const noexcept { return sex_; }
    [[nodiscard]] const std::string& voice_type() const noexcept { return voice_type_; }
    [[nodiscard]] bool teammate() const noexcept { return teammate_; }
    [[nodiscard]] double health_percent() const noexcept { return health_percent_; }
    [[nodiscard]] double action_points_percent() const noexcept { return action_points_percent_; }
    [[nodiscard]] bool health_percent_available() const noexcept { return health_percent_available_; }
    [[nodiscard]] bool action_points_percent_available() const noexcept { return action_points_percent_available_; }
    // Opaque continuity token for consecutive loaded observations. Never serialized or resolved by workers.
    [[nodiscard]] std::uint32_t observation_handle() const noexcept { return observation_handle_; }
    [[nodiscard]] ActorSnapshot with_observation_handle(std::uint32_t token) && noexcept {
        observation_handle_ = token;
        return std::move(*this);
    }
    [[nodiscard]] const ActorStats& actor_stats() const noexcept { return actor_stats_; }
    [[nodiscard]] const std::optional<ActorCondition>& actor_condition() const noexcept { return actor_condition_; }
    [[nodiscard]] ActorSnapshot with_actor_condition(ActorCondition condition) const & {
        if (!condition.valid()) throw std::invalid_argument{"invalid actor condition"};
        auto result=*this;result.actor_condition_=std::move(condition);return result;
    }
    [[nodiscard]] ActorSnapshot with_actor_condition(ActorCondition condition) && {
        if (!condition.valid()) throw std::invalid_argument{"invalid actor condition"};
        actor_condition_ = std::move(condition); return std::move(*this);
    }
    // Attach only copied, bounded engine reads; the enclosing snapshot owns their identity and generation.
    [[nodiscard]] ActorSnapshot with_actor_stats(ActorStats stats) const & {
        for (const auto& value:stats) if (value && !value->valid()) throw std::invalid_argument{"invalid actor stats"};
        auto result=*this;result.actor_stats_=std::move(stats);return result;
    }
    [[nodiscard]] ActorSnapshot with_actor_stats(ActorStats stats) && {
        for (const auto& value:stats) if (value && !value->valid()) throw std::invalid_argument{"invalid actor stats"};
        actor_stats_=std::move(stats);return std::move(*this);
    }
    // Flat shallow read of Fallout4.esm CurrentCompanionFaction; nullopt when it could not be read. Not published.
    [[nodiscard]] std::optional<bool> companion_faction() const noexcept { return companion_faction_; }
    [[nodiscard]] ActorSnapshot with_companion_faction(std::optional<bool> member) && {
        companion_faction_ = member; return std::move(*this);
    }
    [[nodiscard]] const std::vector<InventoryItemSnapshot>& inventory() const noexcept {
        return inventory_;
    }
    [[nodiscard]] const std::string& inventory_observation() const noexcept {
        return inventory_observation_;
    }
    [[nodiscard]] const std::optional<bool>& line_of_sight() const noexcept {
        return line_of_sight_;
    }
    [[nodiscard]] bool conversation_area_available() const noexcept { return conversation_area_available_; }
    // Flat hearing-only wall ray, separate from line_of_sight: false only when a wall was hit between the player's
    // and this actor's head. nullopt (not sampled, VR, offline) keeps today's hearing. Not published.
    [[nodiscard]] std::optional<bool> hearing_path_clear() const noexcept { return hearing_path_clear_; }
    [[nodiscard]] ActorSnapshot with_hearing_path_clear(std::optional<bool> clear) && {
        hearing_path_clear_ = clear; return std::move(*this);
    }
    [[nodiscard]] const CombatTargetSnapshot& combat_target() const noexcept { return combat_target_; }
    [[nodiscard]] const std::vector<CombatContactSnapshot>& combat_contacts() const noexcept { return combat_contacts_; }

    [[nodiscard]] bool conversation_held() const noexcept { return conversation_held_; }
    [[nodiscard]] std::optional<bool> wait_held() const noexcept { return wait_held_; }
    [[nodiscard]] const EnemyAwarenessSnapshot& enemy_awareness() const noexcept { return enemy_awareness_; }
    [[nodiscard]] ActorSnapshot with_enemy_awareness(EnemyAwarenessSnapshot value) const {
        if (!valid_enemy_awareness(value,form_id_,playthrough_id_,alive_,disabled_))
            throw std::invalid_argument{"invalid enemy awareness"};
        auto result=*this;result.enemy_awareness_=std::move(value);return result;
    }

    [[nodiscard]] ActorSnapshot with_combat_contacts(std::vector<CombatContactSnapshot> contacts) const {
        if (!valid_combat_contacts(contacts,form_id_,origin_plugin_,playthrough_id_,alive_,disabled_))
            throw std::invalid_argument{"invalid visual combat contacts"};
        auto result=*this;
        result.combat_contacts_=std::move(contacts);
        return result;
    }

    [[nodiscard]] ActorSnapshot with_combat_target(CombatTargetSnapshot observation) const {
        if (!observation.valid_for(form_id_, origin_plugin_, playthrough_id_, alive_, disabled_, in_combat_))
            throw std::invalid_argument{"invalid combat target for captured actor"};
        auto result = *this;
        result.combat_target_ = std::move(observation);
        return result;
    }
    [[nodiscard]] const std::vector<FactionMembershipSnapshot>& factions() const noexcept {
        return factions_;
    }
    [[nodiscard]] const std::string& faction_observation() const noexcept {
        return faction_observation_;
    }
    [[nodiscard]] const std::string& faction_completeness() const noexcept {
        return faction_completeness_;
    }
    [[nodiscard]] const std::string& life_state() const noexcept { return life_state_; }
    [[nodiscard]] const std::string& posture() const noexcept { return posture_; }
    [[nodiscard]] bool weapon_drawn() const noexcept { return weapon_drawn_; }
    [[nodiscard]] double movement_speed() const noexcept { return movement_speed_; }
    [[nodiscard]] bool sprinting() const noexcept { return sprinting_; }
    [[nodiscard]] bool talking_to_player() const noexcept { return talking_to_player_; }
    [[nodiscard]] bool in_power_armor() const noexcept { return in_power_armor_; }
    [[nodiscard]] bool is_child() const noexcept { return is_child_; }
    [[nodiscard]] ActorSnapshot with_is_child(bool value) const & {
        auto result = *this;
        result.is_child_ = value;
        return result;
    }
    [[nodiscard]] ActorSnapshot with_is_child(bool value) && noexcept {
        is_child_ = value;
        return std::move(*this);
    }
    [[nodiscard]] bool is_unique() const noexcept { return is_unique_; }
    [[nodiscard]] ActorSnapshot with_is_unique(bool value) const & {
        auto result = *this;
        result.is_unique_ = value;
        return result;
    }
    [[nodiscard]] ActorSnapshot with_is_unique(bool value) && noexcept {
        is_unique_ = value;
        return std::move(*this);
    }
    [[nodiscard]] bool is_guard() const noexcept { return is_guard_; }
    [[nodiscard]] ActorSnapshot with_is_guard(bool value) const & {
        auto result = *this;
        result.is_guard_ = value;
        return result;
    }
    [[nodiscard]] ActorSnapshot with_is_guard(bool value) && noexcept {
        is_guard_ = value;
        return std::move(*this);
    }
    [[nodiscard]] const std::optional<PackageSnapshot>& current_package() const noexcept {
        return current_package_;
    }

    // Copy only validated inventory rows and quality; retain every original identity and non-inventory fact.
    [[nodiscard]] ActorSnapshot with_inventory(std::vector<InventoryItemSnapshot> items, std::string observation) const {
        if (items.size()>512 || !std::ranges::all_of(items,&InventoryItemSnapshot::valid) ||
            (observation!="complete" && observation!="partial" && observation!="unavailable") ||
            (observation=="unavailable" && !items.empty())) throw std::invalid_argument{"invalid inventory observation"};
        auto result=*this;
        result.inventory_=std::move(items);result.inventory_observation_=std::move(observation);
        return result;
    }

    // Inventory enrichment preserves every other fact and rejects a different actor/base/playthrough.
    [[nodiscard]] ActorSnapshot with_inventory_from(const ActorSnapshot& observed) const {
        if (form_id_ != observed.form_id_ || origin_plugin_ != observed.origin_plugin_ ||
            playthrough_id_ != observed.playthrough_id_ || base_form_id_ != observed.base_form_id_ ||
            base_origin_plugin_ != observed.base_origin_plugin_)
            throw std::invalid_argument{"actor detail identity changed"};
        auto result = *this;
        result.inventory_ = observed.inventory_;
        result.inventory_observation_ = observed.inventory_observation_;
        return result;
    }

    // Merge bounded deep evidence without changing the selection facts frozen earlier in this frame.
    [[nodiscard]] ActorSnapshot with_details_from(const ActorSnapshot& observed) const {
        auto result = with_inventory_from(observed);
        result.factions_ = observed.factions_;
        result.faction_observation_ = observed.faction_observation_;
        result.faction_completeness_ = observed.faction_completeness_;
        result.current_package_ = observed.current_package_;
        result.actor_stats_ = observed.actor_stats_;
        result.actor_condition_ = observed.actor_condition_;
        // Selection facts remain frozen; a combat transition during enrichment cannot attest a current opponent.
        result.combat_target_ = in_combat_ == observed.in_combat_ && alive_ == observed.alive_ && disabled_ == observed.disabled_
            ? observed.combat_target_ : CombatTargetSnapshot{};
        result.combat_contacts_ = alive_ == observed.alive_ && disabled_ == observed.disabled_
            ? observed.combat_contacts_ : std::vector<CombatContactSnapshot>{};
        result.enemy_awareness_ = alive_ == observed.alive_ && disabled_ == observed.disabled_
            ? observed.enemy_awareness_ : EnemyAwarenessSnapshot{};
        return result;
    }

private:
    [[nodiscard]] static bool valid_life_state(const std::string& value) noexcept {
        static constexpr std::array states{
            std::string_view{"alive"}, std::string_view{"dying"},
            std::string_view{"dead"}, std::string_view{"unconscious"},
            std::string_view{"reanimate"}, std::string_view{"recycle"},
            std::string_view{"restrained"}, std::string_view{"essential_down"},
            std::string_view{"bleedout"}, std::string_view{"unknown"},
        };
        return std::ranges::find(states, value) != states.end();
    }

    [[nodiscard]] static bool valid_posture(const std::string& value) noexcept {
        static constexpr std::array states{
            std::string_view{"normal"}, std::string_view{"want_to_sit"},
            std::string_view{"waiting_for_sit"}, std::string_view{"sitting"},
            std::string_view{"want_to_stand"}, std::string_view{"want_to_sleep"},
            std::string_view{"waiting_for_sleep"}, std::string_view{"sleeping"},
            std::string_view{"want_to_wake"}, std::string_view{"unknown"},
        };
        return std::ranges::find(states, value) != states.end();
    }

    std::uint32_t form_id_;
    std::string name_;
    Vec3 position_;
    std::string origin_plugin_;
    std::string playthrough_id_;
    bool alive_;
    bool disabled_;
    bool in_combat_;
    bool hostile_to_player_;
    bool sneaking_;
    std::int16_t level_;
    std::string race_;
    std::string sex_;
    std::string voice_type_;
    bool teammate_;
    double health_percent_;
    double action_points_percent_;
    std::vector<InventoryItemSnapshot> inventory_;
    std::optional<bool> line_of_sight_;
    std::vector<FactionMembershipSnapshot> factions_;
    std::string faction_observation_;
    std::string life_state_;
    std::string posture_;
    bool weapon_drawn_;
    double movement_speed_;
    bool sprinting_;
    bool talking_to_player_;
    bool in_power_armor_;
    std::optional<PackageSnapshot> current_package_;
    std::uint32_t base_form_id_;
    std::string base_origin_plugin_;
    std::string inventory_observation_;
    std::string faction_completeness_;
    bool health_percent_available_;
    bool action_points_percent_available_;
    bool conversation_area_available_;
    CombatTargetSnapshot combat_target_;
    std::vector<CombatContactSnapshot> combat_contacts_;
    EnemyAwarenessSnapshot enemy_awareness_;
    bool conversation_held_{};
    std::optional<bool> wait_held_;
    ActorStats actor_stats_{};
    std::uint32_t observation_handle_{};
    std::optional<ActorCondition> actor_condition_;
    std::optional<bool> companion_faction_;
    std::optional<bool> hearing_path_clear_;
    bool is_child_{false};
    bool is_unique_{false};
    bool is_guard_{false};
};

class RuntimeSnapshot final {
public:
    RuntimeSnapshot(Game game,
                    RuntimeVariant variant,
                    RuntimeGeneration generation,
                    std::uint64_t frame,
                    SnapshotClock::time_point captured_at,
                    WorldPose player_pose,
                    std::optional<TimedPose> hmd_pose,
                    std::optional<TimedPose> left_controller_pose,
                    std::optional<TimedPose> right_controller_pose,
                    ActorSnapshot player,
                    std::vector<ActorSnapshot> actors,
                    std::uint64_t game_time_ticks = 0,
                    std::optional<WorldState> world = std::nullopt,
                    std::vector<LoadedPlugin> loaded_plugins = {},
                    std::vector<QuestSnapshot> active_quests = {},
                    std::vector<NearbyItemSnapshot> nearby_items = {},
                    std::vector<PointOfInterestSnapshot> points_of_interest = {},
                    std::string active_quests_observation = {},
                    std::string nearby_items_observation = {},
                    std::string points_of_interest_observation = {},
                    std::string actors_observation = {})
        : game_{game},
          variant_{variant},
          generation_{generation},
          frame_{frame},
          captured_at_{captured_at},
          player_pose_{std::move(player_pose)},
          hmd_pose_{std::move(hmd_pose)},
          left_controller_pose_{std::move(left_controller_pose)},
          right_controller_pose_{std::move(right_controller_pose)},
          player_{std::move(player)},
          actors_{std::move(actors)},
          game_time_ticks_{game_time_ticks},
          world_{std::move(world)},
          loaded_plugins_{std::move(loaded_plugins)},
          active_quests_{std::move(active_quests)},
          nearby_items_{std::move(nearby_items)},
          points_of_interest_{std::move(points_of_interest)},
          active_quests_observation_{active_quests_observation.empty()
              ? (active_quests_.empty() ? "unavailable" : "partial") : std::move(active_quests_observation)},
          nearby_items_observation_{nearby_items_observation.empty()
              ? (nearby_items_.empty() ? "unavailable" : "partial") : std::move(nearby_items_observation)},
          points_of_interest_observation_{points_of_interest_observation.empty()
              ? (points_of_interest_.empty() ? "unavailable" : "partial") : std::move(points_of_interest_observation)},
          actors_observation_{actors_observation.empty()
              ? (actors_.empty() ? "unavailable" : "partial") : std::move(actors_observation)} {
        if (!valid_collection_observation(actors_observation_, actors_.empty()) || actors_observation_ == "cached")
            throw std::invalid_argument{"snapshot actor observation is invalid"};
        if (!generation.valid()) {
            throw std::invalid_argument{"snapshot generation must be valid"};
        }
        if (variant == RuntimeVariant::flat && hmd_pose_) {
            throw std::invalid_argument{"flat runtime snapshot cannot contain an HMD pose"};
        }
        if (variant == RuntimeVariant::flat && (left_controller_pose_ || right_controller_pose_)) {
            throw std::invalid_argument{"flat runtime snapshot cannot contain controller poses"};
        }
        if (active_quests_.size() > 16 ||
            !std::ranges::all_of(active_quests_, &QuestSnapshot::valid) ||
            (active_quests_observation_ != "complete" && active_quests_observation_ != "partial" &&
             active_quests_observation_ != "cached" && active_quests_observation_ != "unavailable") ||
            (active_quests_observation_ == "unavailable" && !active_quests_.empty())) {
            throw std::invalid_argument{"snapshot active quests are invalid"};
        }
        if (nearby_items_.size() > 32 ||
            !std::ranges::all_of(nearby_items_, &NearbyItemSnapshot::valid) ||
            !valid_collection_observation(nearby_items_observation_, nearby_items_.empty())) {
            throw std::invalid_argument{"snapshot nearby items are invalid"};
        }
        if (points_of_interest_.size() > 16 ||
            !std::ranges::all_of(points_of_interest_, &PointOfInterestSnapshot::valid) ||
            !valid_collection_observation(points_of_interest_observation_, points_of_interest_.empty())) {
            throw std::invalid_argument{"snapshot points of interest are invalid"};
        }
    }

    [[nodiscard]] Game game() const noexcept { return game_; }
    [[nodiscard]] RuntimeVariant variant() const noexcept { return variant_; }
    [[nodiscard]] RuntimeGeneration generation() const noexcept { return generation_; }
    [[nodiscard]] std::uint64_t frame() const noexcept { return frame_; }
    [[nodiscard]] SnapshotClock::time_point captured_at() const noexcept { return captured_at_; }
    [[nodiscard]] const WorldPose& player_pose() const noexcept { return player_pose_; }
    [[nodiscard]] const std::optional<TimedPose>& hmd_pose() const noexcept { return hmd_pose_; }
    [[nodiscard]] const std::optional<TimedPose>& left_controller_pose() const noexcept {
        return left_controller_pose_;
    }
    [[nodiscard]] const std::optional<TimedPose>& right_controller_pose() const noexcept {
        return right_controller_pose_;
    }
    [[nodiscard]] const ActorSnapshot& player() const noexcept { return player_; }
    [[nodiscard]] const std::vector<ActorSnapshot>& actors() const noexcept { return actors_; }
    [[nodiscard]] const std::string& actors_observation() const noexcept { return actors_observation_; }
    // nullopt: unavailable; zero: observed without an eligible actor; otherwise exact captured form.
    [[nodiscard]] std::optional<std::uint32_t> picked_actor_form_id() const noexcept { return picked_actor_form_id_; }
    [[nodiscard]] std::uint64_t game_time_ticks() const noexcept { return game_time_ticks_; }
    [[nodiscard]] const std::optional<WorldState>& world() const noexcept { return world_; }
    [[nodiscard]] const std::vector<LoadedPlugin>& loaded_plugins() const noexcept {
        return loaded_plugins_;
    }
    [[nodiscard]] const std::vector<QuestSnapshot>& active_quests() const noexcept {
        return active_quests_;
    }
    [[nodiscard]] const std::string& active_quests_observation() const noexcept {
        return active_quests_observation_;
    }
    [[nodiscard]] const std::vector<NearbyItemSnapshot>& nearby_items() const noexcept {
        return nearby_items_;
    }
    [[nodiscard]] const std::string& nearby_items_observation() const noexcept { return nearby_items_observation_; }
    [[nodiscard]] const std::string& points_of_interest_observation() const noexcept { return points_of_interest_observation_; }

    // Event identities replace discovery once; this copied subset never claims a complete nearby audience.
    [[nodiscard]] RuntimeSnapshot with_event_actors(std::vector<ActorSnapshot> actors) const {
        if (variant_!=RuntimeVariant::flat || actors.size()>64) throw std::invalid_argument{"invalid actor event scene"};
        for (std::size_t i=0;i<actors.size();++i) {
            if (actors[i].form_id()==player_.form_id() || actors[i].playthrough_id()!=player_.playthrough_id())
                throw std::invalid_argument{"actor event scene owner mismatch"};
            for (std::size_t j=0;j<i;++j) if (actors[j].form_id()==actors[i].form_id())
                throw std::invalid_argument{"duplicate actor event identity"};
        }
        auto result=*this;
        result.actors_=std::move(actors);result.actors_observation_="partial";result.picked_actor_form_id_.reset();
        return result;
    }

    // Reserve an exact caller-named NPC without expanding the bounded scene or mutating its original owner.
    [[nodiscard]] RuntimeSnapshot with_requested_actor(const ActorSnapshot& observed) const {
        if (observed.form_id() == player_.form_id() || observed.playthrough_id() != player_.playthrough_id())
            throw std::invalid_argument{"requested actor has a different scene owner"};
        auto result = *this;
        const auto found = std::ranges::find_if(result.actors_, [&](const auto& actor) {
            return actor.form_id() == observed.form_id();
        });
        if (found != result.actors_.end()) {
            if (found->origin_plugin() != observed.origin_plugin() || found->playthrough_id() != observed.playthrough_id() ||
                found->base_form_id() != observed.base_form_id() || found->base_origin_plugin() != observed.base_origin_plugin())
                throw std::invalid_argument{"requested actor identity changed during capture"};
            result.actors_.erase(found);
        }
        else result.actors_observation_ = "partial";
        if (result.actors_.size() >= 64) {
            result.actors_observation_ = "partial";
            result.actors_.erase(result.actors_.begin() + 63, result.actors_.end());
        }
        result.actors_.insert(result.actors_.begin(), observed);
        return result;
    }

    // Native flat picking is independent of discovery, including targets outside its retained audience.
    [[nodiscard]] RuntimeSnapshot with_picked_actor(const std::optional<ActorSnapshot>& observed) const {
        if (variant_ != RuntimeVariant::flat) throw std::invalid_argument{"flat pick on a VR snapshot"};
        auto result = observed ? with_requested_actor(*observed) : *this;
        result.picked_actor_form_id_ = observed ? observed->form_id() : 0;
        return result;
    }

    // The runtime adapter must bind this inventory-only observation to the same player and capture frame.
    [[nodiscard]] RuntimeSnapshot with_player_inventory(const ActorSnapshot& observed) const {
        auto result = *this;
        result.player_ = player_.with_inventory_from(observed);
        return result;
    }

    // An action continuation may replace inventory only for one exact NPC already in its original scene.
    [[nodiscard]] RuntimeSnapshot with_actor_inventory(std::uint32_t form_id, const std::string& plugin,
        const std::string& playthrough, std::vector<InventoryItemSnapshot> items, std::string observation) const {
        auto result=*this;
        ActorSnapshot* found=nullptr;
        for (auto& actor:result.actors_) {
            if (actor.form_id()!=form_id || actor.origin_plugin()!=plugin || actor.playthrough_id()!=playthrough) continue;
            if (found) throw std::invalid_argument{"ambiguous inventory actor"};
            found=&actor;
        }
        if (!found || form_id==player_.form_id() || playthrough!=player_.playthrough_id())
            throw std::invalid_argument{"inventory actor is not in the original NPC scene"};
        *found=found->with_inventory(std::move(items),std::move(observation));
        return result;
    }

    // Only an existing NPC can be enriched; player/deep-load capture remains a separate guarded path.
    [[nodiscard]] RuntimeSnapshot with_actor_details(std::uint32_t selected_form_id, const ActorSnapshot& observed) const {
        auto result = *this;
        const auto found = std::ranges::find_if(result.actors_, [&](const auto& actor) {
            return actor.form_id() == selected_form_id;
        });
        if (found == result.actors_.end()) throw std::invalid_argument{"actor detail owner is absent"};
        *found = found->with_details_from(observed);
        return result;
    }
    [[nodiscard]] const std::vector<PointOfInterestSnapshot>& points_of_interest() const noexcept {
        return points_of_interest_;
    }

    [[nodiscard]] PoseCapability hmd_pose_capability(SnapshotClock::time_point now) const noexcept {
        if (!hmd_pose_) {
            return PoseCapability::unavailable;
        }
        return hmd_pose_->fresh_at(now) ? PoseCapability::fresh : PoseCapability::stale;
    }

    [[nodiscard]] const WorldPose* effective_listener_pose(
        SnapshotClock::time_point now) const noexcept {
        if (variant_ == RuntimeVariant::vr) {
            if (!hmd_pose_ || !hmd_pose_->fresh_at(now)) {
                return nullptr;
            }
            return &hmd_pose_->pose();
        }
        return &player_pose_;
    }

private:
    Game game_;
    RuntimeVariant variant_;
    RuntimeGeneration generation_;
    std::uint64_t frame_;
    SnapshotClock::time_point captured_at_;
    WorldPose player_pose_;
    std::optional<TimedPose> hmd_pose_;
    std::optional<TimedPose> left_controller_pose_;
    std::optional<TimedPose> right_controller_pose_;
    ActorSnapshot player_;
    std::vector<ActorSnapshot> actors_;
    std::uint64_t game_time_ticks_{};
    std::optional<WorldState> world_;
    std::vector<LoadedPlugin> loaded_plugins_;
    std::vector<QuestSnapshot> active_quests_;
    std::vector<NearbyItemSnapshot> nearby_items_;
    std::vector<PointOfInterestSnapshot> points_of_interest_;
    std::string active_quests_observation_;
    std::string nearby_items_observation_;
    std::string points_of_interest_observation_;
    std::string actors_observation_;
    std::optional<std::uint32_t> picked_actor_form_id_;

    // A missing collection is unknown unless its producer attests an observed empty list.
    static bool valid_collection_observation(std::string_view quality, bool empty) noexcept {
        return quality == "complete" || quality == "partial" || quality == "cached" ||
               (quality == "unavailable" && empty);
    }
};

}  // namespace synth::core
