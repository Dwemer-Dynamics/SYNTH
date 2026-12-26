#pragma once

#include "context/context.hpp"
#include "core/config.hpp"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <cctype>
#include <functional>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::targeting {

// Reject actors whose current native state cannot safely support a dialogue turn.
[[nodiscard]] inline bool dialogue_actor_available(const core::ActorSnapshot& actor) noexcept {
    if (!actor.alive() || actor.disabled()) return false;

    const auto& life_state = actor.life_state();
    if (life_state == "dying" || life_state == "dead" || life_state == "unconscious" ||
        life_state == "reanimate" || life_state == "recycle" ||
        life_state == "essential_down" || life_state == "bleedout") {
        return false;
    }

    // Restraint blocks locomotion, not conversation; Wait Here actors must remain targetable.
    const auto& posture = actor.posture();
    return posture != "want_to_sleep" && posture != "waiting_for_sleep" &&
           posture != "sleeping";
}

// Case-insensitive race EditorID fallback for synthetic snapshots where Actor::IsChild() was not populated.
[[nodiscard]] inline bool race_contains_child_ci(std::string_view race_editor_id) noexcept {
    constexpr std::string_view needle{"child"};
    if (race_editor_id.size() < needle.size()) return false;
    for (std::size_t i = 0; i + needle.size() <= race_editor_id.size(); ++i) {
        bool match = true;
        for (std::size_t j = 0; j < needle.size(); ++j) {
            const auto ch = static_cast<unsigned char>(race_editor_id[i + j]);
            if (static_cast<char>(std::tolower(ch)) != needle[j]) {
                match = false;
                break;
            }
        }
        if (match) return true;
    }
    return false;
}

[[nodiscard]] inline bool is_child_actor(const core::ActorSnapshot& actor) noexcept {
    return actor.is_child() || race_contains_child_ci(actor.race());
}

[[nodiscard]] inline bool child_activation_allowed(const core::ActorSnapshot& actor,
                                                   config::ChildActivationMode mode,
                                                   bool automatic) noexcept {
    if (!is_child_actor(actor)) return true;
    if (mode == config::ChildActivationMode::automatic) return true;
    if (mode == config::ChildActivationMode::manual) return !automatic;
    return false;
}

// Keep automatic activation conservative while allowing Fallout's conversational actor classes.
[[nodiscard]] inline bool automatic_actor_class_supported(std::string_view race_editor_id,
                                                          bool include_creatures) {
    if (include_creatures) return true;
    std::string race{race_editor_id};
    std::ranges::transform(race, race.begin(), [](const unsigned char value) {
        return static_cast<char>(std::tolower(value));
    });
    // Native robot race IDs do not consistently contain "robot". These are the
    // same conversational classes supported by NPC exchanges, not every creature.
    if (race.find("feral") != std::string::npos) return false;
    return race.find("human") != std::string::npos ||
           race.find("ghoul") != std::string::npos ||
           race.find("supermutant") != std::string::npos ||
           race.find("synth") != std::string::npos ||
           race.find("robot") != std::string::npos ||
           race.find("handy") != std::string::npos ||
           race.find("protectron") != std::string::npos ||
           race.find("assaultron") != std::string::npos ||
           race.find("eyebot") != std::string::npos ||
           race.find("sentrybot") != std::string::npos;
}

[[nodiscard]] inline bool is_known_creature_race(std::string_view lower_race) noexcept {
    static constexpr std::string_view kCreatureTokens[] = {
        "feral", "dog", "hound", "brahmin", "radstag", "molerat", "deathclaw", "mirelurk",
        "bloatfly", "bloodbug", "radroach", "radscorpion", "stingwing", "yaoguai", "yao_guai",
        "cat", "gorilla", "behemoth", "radrat", "gatorclaw", "brahmiluff", "fogcrawler",
        "gulper", "angler", "hermitcrab", "ant", "cricket", "bloodworm", "creature", "animal",
        "beast", "bird", "crow", "gull", "chicken", "rabbit", "gazelle", "fox", "wolf",
        "radchicken", "radrabbit", "vertibird", "turret", "libertyprime"
    };
    return std::ranges::any_of(kCreatureTokens, [&](std::string_view tok) {
        return lower_race.find(tok) != std::string_view::npos;
    });
}

// Discovery mode (0 = Auto, 1 = Manual, 2 = Off) for automatic NPC activation.
// Order: NamedOnly (IsUnique), then specific kind (Follower -> Child -> Feral/Creature -> Ghoul ->
// Synth -> SuperMutant -> Robot -> Human -> Creature -> unmatched Off), then Guards (only raises mode).
// Manual activation is unaffected by Off.
[[nodiscard]] inline std::uint8_t discovery_mode(const core::ActorSnapshot& actor,
                                                 const config::ActivationConfig& activation,
                                                 const config::ExtendedMcmConfig& extended) {
    constexpr std::uint8_t kAuto = 0;
    constexpr std::uint8_t kOff = 2;
    if (extended.activate_named_only && !actor.is_unique()) return kOff;

    std::string race{actor.race()};
    std::ranges::transform(race, race.begin(), [](unsigned char c) { return static_cast<char>(std::tolower(c)); });
    const std::uint8_t creatures_mode = activation.include_creatures ? kAuto : extended.activate_creatures_mode;

    std::uint8_t mode = kOff;
    if (actor.teammate() || actor.companion_faction().value_or(false)) {
        mode = extended.activate_followers;
    } else if (is_child_actor(actor)) {
        mode = static_cast<std::uint8_t>(activation.children_mode);
    } else if (race.empty()) {
        mode = kOff;
    } else if (race.find("feral") != std::string::npos) {
        mode = creatures_mode;
    } else if (race.find("ghoul") != std::string::npos) {
        mode = extended.activate_ghouls;
    } else if (race.find("synth") != std::string::npos) {
        mode = extended.activate_synths;
    } else if (race.find("supermutant") != std::string::npos) {
        mode = extended.activate_super_mutants;
    } else if (race.find("robot") != std::string::npos || race.find("handy") != std::string::npos ||
               race.find("protectron") != std::string::npos || race.find("assaultron") != std::string::npos ||
               race.find("eyebot") != std::string::npos || race.find("sentrybot") != std::string::npos) {
        mode = extended.activate_robots;
    } else if (race.find("human") != std::string::npos) {
        mode = extended.activate_humanoids;
    } else if (is_known_creature_race(race)) {
        mode = creatures_mode;
    }

    if (extended.activate_guards > mode && actor.is_guard()) {
        mode = extended.activate_guards;
    }
    return mode;
}

[[nodiscard]] inline bool extended_activation_allowed(const core::ActorSnapshot& actor,
                                                      const config::ActivationConfig& activation,
                                                      const config::ExtendedMcmConfig& extended,
                                                      bool automatic) {
    // Manual activation always works even when the category's discovery mode is Off.
    if (!automatic) return true;
    return discovery_mode(actor, activation, extended) == 0;
}

struct Ray final {
    core::Vec3 origin;
    core::UnitVector3 direction;
};

[[nodiscard]] inline core::Vec3 subtract(core::Vec3 left, core::Vec3 right) noexcept {
    return {left.x - right.x, left.y - right.y, left.z - right.z};
}

[[nodiscard]] inline double dot(core::Vec3 left, core::Vec3 right) noexcept {
    return left.x * right.x + left.y * right.y + left.z * right.z;
}

[[nodiscard]] inline double distance(core::Vec3 left, core::Vec3 right) noexcept {
    const auto delta = subtract(left, right);
    return std::hypot(delta.x, delta.y, delta.z);
}

struct RayGeometry final {
    double along{};
    double perpendicular{};
};

[[nodiscard]] inline RayGeometry geometry_to(const Ray& ray, core::Vec3 point) noexcept {
    const auto relative = subtract(point, ray.origin);
    const auto along = dot(relative, ray.direction.value());
    const auto squared = dot(relative, relative) - along * along;
    return {along, std::sqrt(std::max(0.0, squared))};
}

enum class TargetingStatus : unsigned char {
    selected,
    no_candidate,
    unavailable_pose,
    stale_pose,
    identity_mismatch,
};

struct TargetingResult final {
    TargetingStatus status{TargetingStatus::no_candidate};
    std::optional<context::TargetContext> target;
};

struct SelectionBounds final {
    double maximum_distance{4096.0};
    double maximum_ray_radius{75.0};

    void validate() const {
        if (!std::isfinite(maximum_distance) || maximum_distance <= 0.0 ||
            !std::isfinite(maximum_ray_radius) || maximum_ray_radius < 0.0) {
            throw std::invalid_argument{"target selection bounds are invalid"};
        }
    }
};

// Scale hearing radius proportionally by speech mode
// (whisper = 0.35x, close = 0.20x, normal = 1.0x, shout = 2.0x) and halve when sneaking.
[[nodiscard]] inline double conversation_range(double base, std::string_view mode, bool sneaking = false) noexcept {
    double scale = 1.0;
    if (mode == "WHISPER" || mode == "whisper") {
        scale = 0.35;
    } else if (mode == "CLOSE" || mode == "close") {
        scale = 0.20;
    } else if (mode == "SHOUT" || mode == "shout") {
        scale = 2.0;
    }
    const double range = base * scale;
    return sneaking ? range * 0.5 : range;
}

// Unknown LOS is not proof of long-range hearing. Close proximity does not require looking.
[[nodiscard]] inline bool nearby_conversation_audible(double range, double proximity,
    double actor_distance, std::optional<bool> line_of_sight) noexcept {
    return std::isfinite(actor_distance) && actor_distance >= 0 && actor_distance <= range &&
        (actor_distance <= proximity || line_of_sight.value_or(false));
}

// Wall-occlusion hearing: within half the hearing radius NPCs always hear even
// through walls; between half and full radius a clear line of sight (has_los) is required.
// Unsampled has_los (nullopt, e.g. VR/offline) preserves proximity hearing up to range.
[[nodiscard]] inline bool player_speech_audible(double range, double actor_distance,
                                                std::optional<bool> has_los = std::nullopt) noexcept {
    return std::isfinite(range) && range > 0 && std::isfinite(actor_distance) &&
        actor_distance >= 0 && actor_distance <= range &&
        (actor_distance <= range * 0.5 || has_los.value_or(true));
}

[[nodiscard]] inline bool snapshot_identity_matches(const core::RuntimeSnapshot& snapshot,
                                                    const context::PlaythroughIdentity& playthrough) {
    return std::ranges::all_of(snapshot.actors(), [&](const core::ActorSnapshot& actor) {
        return actor.playthrough_id() == playthrough.value();
    });
}

[[nodiscard]] inline TargetingResult select_by_ray(
    const core::RuntimeSnapshot& snapshot,
    const context::PlaythroughIdentity& playthrough,
    const Ray& ray,
    SelectionBounds bounds = {},
    const std::function<bool(const core::ActorSnapshot&)>& eligible = {}) {
    bounds.validate();
    if (!snapshot_identity_matches(snapshot, playthrough)) {
        return {.status = TargetingStatus::identity_mismatch, .target = std::nullopt};
    }

    const core::ActorSnapshot* best{};
    RayGeometry best_geometry{};
    for (const auto& actor : snapshot.actors()) {
        if (eligible && !eligible(actor)) {
            continue;
        }
        const auto geometry = geometry_to(ray, actor.position());
        if (geometry.along < 0.0 || geometry.along > bounds.maximum_distance ||
            geometry.perpendicular > bounds.maximum_ray_radius) {
            continue;
        }
        if (best == nullptr || geometry.perpendicular < best_geometry.perpendicular ||
            (geometry.perpendicular == best_geometry.perpendicular && geometry.along < best_geometry.along) ||
            (geometry.perpendicular == best_geometry.perpendicular && geometry.along == best_geometry.along &&
             context::identity_of(actor) < context::identity_of(*best))) {
            best = &actor;
            best_geometry = geometry;
        }
    }
    if (best == nullptr) {
        return {.status = TargetingStatus::no_candidate, .target = std::nullopt};
    }
    return {.status = TargetingStatus::selected,
            .target = context::TargetContext{context::identity_of(*best),
                                             best->name(),
                                             best->position(),
                                             distance(ray.origin, best->position()),
                                             snapshot.generation(),
                                             snapshot.frame()}};
}

[[nodiscard]] inline TargetingResult select_nearest(
    const core::RuntimeSnapshot& snapshot,
    const context::PlaythroughIdentity& playthrough,
    core::Vec3 origin,
    double maximum_distance,
    const std::function<bool(const core::ActorSnapshot&)>& eligible = {}) {
    if (!origin.finite() || !std::isfinite(maximum_distance) || maximum_distance <= 0.0) {
        throw std::invalid_argument{"nearest selection bounds are invalid"};
    }
    if (!snapshot_identity_matches(snapshot, playthrough)) {
        return {.status = TargetingStatus::identity_mismatch, .target = std::nullopt};
    }
    const core::ActorSnapshot* best{};
    double best_distance{};
    for (const auto& actor : snapshot.actors()) {
        if (eligible && !eligible(actor)) {
            continue;
        }
        const auto candidate_distance = distance(origin, actor.position());
        if (candidate_distance > maximum_distance) {
            continue;
        }
        if (best == nullptr || candidate_distance < best_distance ||
            (candidate_distance == best_distance && context::identity_of(actor) < context::identity_of(*best))) {
            best = &actor;
            best_distance = candidate_distance;
        }
    }
    if (best == nullptr) {
        return {.status = TargetingStatus::no_candidate, .target = std::nullopt};
    }
    return {.status = TargetingStatus::selected,
            .target = context::TargetContext{context::identity_of(*best), best->name(), best->position(),
                                             best_distance, snapshot.generation(), snapshot.frame()}};
}

[[nodiscard]] inline TargetingResult select_flat_crosshair(
    const core::RuntimeSnapshot& snapshot,
    const context::PlaythroughIdentity& playthrough,
    SelectionBounds bounds = {},
    const std::function<bool(const core::ActorSnapshot&)>& eligible = {}) {
    if (snapshot.variant() != core::RuntimeVariant::flat) {
        return {.status = TargetingStatus::unavailable_pose, .target = std::nullopt};
    }
    bounds.validate();
    if (!snapshot_identity_matches(snapshot, playthrough))
        return {.status = TargetingStatus::identity_mismatch, .target = std::nullopt};
    const auto picked = snapshot.picked_actor_form_id();
    if (!picked || *picked == 0) return {};
    const auto found = std::ranges::find_if(snapshot.actors(), [&](const auto& actor) {
        return actor.form_id() == *picked;
    });
    if (found == snapshot.actors().end() || (eligible && !eligible(*found))) return {};
    const auto range = distance(snapshot.player_pose().position(), found->position());
    if (range > bounds.maximum_distance) return {};
    return {.status = TargetingStatus::selected,
            .target = context::TargetContext{context::identity_of(*found), found->name(), found->position(),
                                             range, snapshot.generation(), snapshot.frame()}};
}

[[nodiscard]] inline TargetingResult select_vr_hmd_gaze(
    const core::RuntimeSnapshot& snapshot,
    const context::PlaythroughIdentity& playthrough,
    core::SnapshotClock::time_point now,
    SelectionBounds bounds = {},
    const std::function<bool(const core::ActorSnapshot&)>& eligible = {}) {
    if (snapshot.variant() != core::RuntimeVariant::vr || !snapshot.hmd_pose()) {
        return {.status = TargetingStatus::unavailable_pose, .target = std::nullopt};
    }
    if (!snapshot.hmd_pose()->fresh_at(now) || snapshot.hmd_pose()->frame() != snapshot.frame()) {
        return {.status = TargetingStatus::stale_pose, .target = std::nullopt};
    }
    const auto& pose = snapshot.hmd_pose()->pose();
    return select_by_ray(snapshot, playthrough, Ray{pose.position(), pose.forward()}, bounds, eligible);
}

enum class Hand : unsigned char { left, right };

class ControllerRay final {
public:
    ControllerRay(Hand hand, core::TimedPose pose, bool ray_capable)
        : hand_{hand}, pose_{std::move(pose)}, ray_capable_{ray_capable} {}

    [[nodiscard]] Hand hand() const noexcept { return hand_; }
    [[nodiscard]] const core::TimedPose& pose() const noexcept { return pose_; }
    [[nodiscard]] bool ray_capable() const noexcept { return ray_capable_; }

private:
    Hand hand_;
    core::TimedPose pose_;
    bool ray_capable_;
};

[[nodiscard]] inline TargetingResult select_vr_controller_ray(
    const core::RuntimeSnapshot& snapshot,
    const context::PlaythroughIdentity& playthrough,
    const std::optional<ControllerRay>& controller,
    core::SnapshotClock::time_point now,
    SelectionBounds bounds = {},
    const std::function<bool(const core::ActorSnapshot&)>& eligible = {}) {
    if (snapshot.variant() != core::RuntimeVariant::vr || !controller || !controller->ray_capable()) {
        return {.status = TargetingStatus::unavailable_pose, .target = std::nullopt};
    }
    if (!controller->pose().fresh_at(now) || controller->pose().frame() != snapshot.frame()) {
        return {.status = TargetingStatus::stale_pose, .target = std::nullopt};
    }
    const auto& pose = controller->pose().pose();
    return select_by_ray(snapshot, playthrough, Ray{pose.position(), pose.forward()}, bounds, eligible);
}

[[nodiscard]] inline TargetingResult select_vr_controller_ray(
    const core::RuntimeSnapshot& snapshot,
    const context::PlaythroughIdentity& playthrough,
    Hand hand,
    core::SnapshotClock::time_point now,
    SelectionBounds bounds = {},
    const std::function<bool(const core::ActorSnapshot&)>& eligible = {}) {
    const auto& pose = hand == Hand::left ? snapshot.left_controller_pose()
                                         : snapshot.right_controller_pose();
    if (!pose) {
        return {.status = TargetingStatus::unavailable_pose, .target = std::nullopt};
    }
    return select_vr_controller_ray(snapshot, playthrough,
                                    ControllerRay{hand, *pose, true}, now, bounds, eligible);
}

// VR direct intent. Automatic keeps the right ray, then gaze. A chosen pointer goes first, then gaze, then the
// other hand; Headset tries gaze, then the right and left rays.
[[nodiscard]] inline TargetingResult select_vr_pointed(
    const core::RuntimeSnapshot& snapshot, const context::PlaythroughIdentity& playthrough,
    core::SnapshotClock::time_point now, SelectionBounds bounds,
    const std::function<bool(const core::ActorSnapshot&)>& eligible, config::VrVoiceTarget aim) {
    using Aim = config::VrVoiceTarget;
    const auto ray = [&](Hand hand) { return select_vr_controller_ray(snapshot, playthrough, hand, now, bounds, eligible); };
    const auto gaze = [&] { return select_vr_hmd_gaze(snapshot, playthrough, now, bounds, eligible); };
    auto selected = aim == Aim::headset ? gaze() : ray(aim == Aim::left ? Hand::left : Hand::right);
    if (!selected.target) selected = aim == Aim::headset ? ray(Hand::right) : gaze();
    if (!selected.target && aim != Aim::automatic) selected = ray(aim == Aim::left ? Hand::right : Hand::left);
    return selected;
}

// Exact opening address ("Nick, wait"): the line starts with the full name, or its first word of at least three
// letters, ASCII case-insensitive, followed by , : ! ? or the end. A non-ASCII name never matches.
[[nodiscard]] inline bool opens_with_address(std::string_view line, std::string_view name) noexcept {
    const auto trim = [](std::string_view value) {
        const auto begin = value.find_first_not_of(" \t\r\n");
        if (begin == std::string_view::npos) return std::string_view{};
        return value.substr(begin, value.find_last_not_of(" \t\r\n") - begin + 1);
    };
    line = trim(line);
    name = trim(name);
    if (name.empty() || std::ranges::any_of(name, [](unsigned char ch) { return ch >= 0x80; })) return false;
    const auto addressed = [&](std::string_view token) {
        if (token.size() > line.size()) return false;
        for (std::size_t index = 0; index < token.size(); ++index) {
            if (std::tolower(static_cast<unsigned char>(line[index])) != std::tolower(static_cast<unsigned char>(token[index])))
                return false;
        }
        return token.size() == line.size() || std::string_view{",:!?"}.find(line[token.size()]) != std::string_view::npos;
    };
    if (addressed(name)) return true;
    const auto first = name.substr(0, name.find(' '));
    const auto letters = std::ranges::count_if(first, [](unsigned char ch) { return std::isalpha(ch) != 0; });
    return first.size() < name.size() && letters >= 3 && addressed(first);
}

// Direct intent wins; only conversation input may fall back to a nearby listener.
[[nodiscard]] inline TargetingResult select_conversation(
    const core::RuntimeSnapshot& snapshot, const context::PlaythroughIdentity& playthrough,
    core::SnapshotClock::time_point now, SelectionBounds bounds,
    const std::function<bool(const core::ActorSnapshot&)>& direct_eligible,
    const std::function<bool(const core::ActorSnapshot&)>& nearby_eligible, bool* nearby = nullptr,
    config::VrVoiceTarget aim = config::VrVoiceTarget::automatic) {
    if (nearby) *nearby = false;
    auto origin = snapshot.player_pose().position();
    TargetingResult selected;
    if (snapshot.variant() == core::RuntimeVariant::flat) {
        selected = select_flat_crosshair(snapshot, playthrough, bounds, direct_eligible);
    } else {
        if (!snapshot.hmd_pose()) return {.status = TargetingStatus::unavailable_pose, .target = std::nullopt};
        if (!snapshot.hmd_pose()->fresh_at(now) || snapshot.hmd_pose()->frame() != snapshot.frame())
            return {.status = TargetingStatus::stale_pose, .target = std::nullopt};
        origin = snapshot.hmd_pose()->pose().position();
        selected = select_vr_pointed(snapshot, playthrough, now, bounds, direct_eligible, aim);
    }
    if (selected.target || selected.status == TargetingStatus::identity_mismatch) return selected;
    selected = select_nearest(snapshot, playthrough, origin, bounds.maximum_distance, nearby_eligible);
    if (nearby) *nearby = selected.target.has_value();
    return selected;
}

[[nodiscard]] inline context::AudienceContext build_audience(
    const core::RuntimeSnapshot& snapshot,
    const context::PlaythroughIdentity& playthrough,
    core::Vec3 origin,
    double maximum_distance,
    std::size_t capacity) {
    if (capacity == 0) {
        throw std::invalid_argument{"audience capacity must be positive"};
    }
    if (!snapshot_identity_matches(snapshot, playthrough)) {
        throw std::invalid_argument{"audience playthrough identity mismatch"};
    }
    std::vector<context::TargetContext> members;
    members.reserve(std::min(capacity, snapshot.actors().size()));
    for (const auto& actor : snapshot.actors()) {
        const auto candidate_distance = distance(origin, actor.position());
        if (candidate_distance <= maximum_distance) {
            members.emplace_back(context::identity_of(actor), actor.name(), actor.position(), candidate_distance,
                                 snapshot.generation(), snapshot.frame());
        }
    }
    std::ranges::sort(members, [](const auto& left, const auto& right) {
        return left.distance() < right.distance() ||
               (left.distance() == right.distance() && left.identity() < right.identity());
    });
    if (members.size() > capacity) {
        members.erase(members.begin() + static_cast<std::ptrdiff_t>(capacity), members.end());
    }
    std::ranges::sort(members, [](const auto& left, const auto& right) {
        return left.identity() < right.identity();
    });
    return context::AudienceContext{capacity, std::move(members)};
}

// Reserve packet capacity for the addressed actor before nearby bystanders. Pointers stay snapshot-owned.
// An absent, STANDARD or SHOUT mode keeps the caller's hearing distance. WHISPER and CLOSE narrow speech
// to the established mode radius around the player pose (halved while sneaking) and require captured
// conversation-area proof.
// WHISPER is the addressed actor only and is empty without one; neither mode substitutes another hearer
// for a selected actor that is unavailable or outside the radius. In every mode a bystander must share the
// player's conversation area (one interior cell, or the same exterior worldspace), and when more than fit
// the nearest bystanders are kept. A STANDARD or SHOUT bystander beyond half the distance whose flat wall ray
// was blocked (hearing_path_clear false) does not hear; the addressed actor is never filtered by it.
[[nodiscard]] inline std::vector<const core::ActorSnapshot*> context_participants(
    const core::RuntimeSnapshot& snapshot, double hearing_distance,
    const std::function<bool(const core::ActorSnapshot&)>& selected = {}, std::string_view mode = {}) {
    if (!std::isfinite(hearing_distance) || hearing_distance < 0.0)
        throw std::invalid_argument{"context hearing distance is invalid"};
    const bool whisper = mode == "WHISPER", narrow = whisper || mode == "CLOSE";
    if (narrow) hearing_distance = conversation_range(hearing_distance, mode, snapshot.player().sneaking());
    std::vector<const core::ActorSnapshot*> result;
    result.reserve(16);
    const auto eligible = [&](const core::ActorSnapshot& actor) {
        return actor.playthrough_id() == snapshot.player().playthrough_id() && dialogue_actor_available(actor) &&
            (!narrow || actor.conversation_area_available());
    };
    const bool addressed = selected && !selected(snapshot.player());
    if (whisper && !addressed) return result;
    if (addressed) {
        const auto found = std::ranges::find_if(snapshot.actors(), [&](const auto& actor) {
            return selected(actor) && eligible(actor);
        });
        if (found == snapshot.actors().end())
            throw std::invalid_argument{"selected actor is absent or unavailable in the owned snapshot"};
        if (narrow && distance(snapshot.player_pose().position(), found->position()) > hearing_distance)
            throw std::invalid_argument{"selected actor is outside the narrow speech radius"};
        result.push_back(&*found);
    }
    if (whisper) return result;
    std::vector<std::pair<double, const core::ActorSnapshot*>> bystanders;
    for (const auto& actor : snapshot.actors()) {
        const auto range = distance(snapshot.player_pose().position(), actor.position());
        if (!eligible(actor) || !actor.conversation_area_available() || (selected && selected(actor)) ||
            !player_speech_audible(hearing_distance, range, actor.hearing_path_clear())) continue;
        bystanders.emplace_back(range, &actor);
    }
    std::ranges::stable_sort(bystanders, {}, &std::pair<double, const core::ActorSnapshot*>::first);
    for (const auto& bystander : bystanders) {
        if (result.size() == 16) break;
        result.push_back(bystander.second);
    }
    return result;
}

}  // namespace synth::targeting
