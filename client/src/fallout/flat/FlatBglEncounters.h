#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "protocol/json.hpp"

#include <algorithm>
#include <climits>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <deque>
#include <map>
#include <mutex>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <utility>
#include <variant>
#include <vector>

// Flat-only Background Life combat encounter observation, outcome application, and plain-stack loot transfer.
// Engine-free core (validation, state machine, bounds, math, and eligibility filters) lives here so deterministic
// unit tests exercise the exact production logic; CommonLibF4 hooks live in FlatBglEncounters.cpp.
namespace synth::bgl_encounters {

inline constexpr std::int64_t GAMETS_PER_DAY = 10'000'000;
inline constexpr std::int64_t SIX_HOURS_GAMETS = 2'500'000;
inline constexpr std::size_t MAX_OBSERVATIONS = 64;
inline constexpr std::size_t MAX_RECEIPTS = 2048;
inline constexpr std::size_t MAX_ACTORS_PER_OBSERVE = 6;
inline constexpr std::size_t MAX_ITEMS_PER_ACTOR = 16;
inline constexpr std::size_t MAX_ITEM_NAME_BYTES = 160;
inline constexpr int MAX_LOOT_COUNT = 999;
inline constexpr float MAX_ENCOUNTER_DISTANCE = 4096.0F;
inline constexpr std::uint32_t CAPS_FORM_ID = 0x0000000FU;

inline constexpr std::string_view METHOD_OBSERVE = "bgl.encounter.observe";
inline constexpr std::string_view METHOD_APPLY = "bgl.encounter.apply";
inline constexpr std::string_view METHOD_LOOT = "bgl.encounter.loot";

struct ActorRef final {
    std::string plugin;
    std::string refid;
    std::uint32_t local_id{};
};

struct ItemRef final {
    std::string plugin;
    std::string baseid;
    std::uint32_t local_id{};
};

struct ActorHealth final {
    float current{};
    float maximum{};
};

struct PlainStackTraits final {
    bool playable{};
    bool deleted{};
    std::uint32_t form_id{};
    bool is_key{};
    bool is_leveled_item{};
    bool equipped{};
    bool quest_object{};
    bool has_non_count_extra{};
};

struct ActorEligibilityTraits final {
    bool has_base{};
    bool enrolled_in_bgl{true};
    bool is_player{};
    bool is_child{};
    bool is_disabled{};
    bool is_deleted{};
    bool has_3d{};
    bool has_parent_cell{};
    bool is_in_combat{};
    bool has_current_scene{};
    bool is_player_teammate{};
    bool is_commanded{};
    bool actor_essential{};
    bool actor_protected{};
    bool base_essential{};
    bool base_protected{};
    bool has_alias_instance_array{};
};

struct ScannedItem final {
    std::uint32_t form_id{};
    std::uint32_t local_id{};
    std::string plugin;
    std::string name;
    int count{};
    bool equipped{};
    bool quest_item{};
    bool plain_eligible{};
};

struct InventoryScan final {
    int caps{};
    bool truncated{};
    std::vector<ScannedItem> items;
};

struct ResolvedActor final {
    std::uint32_t form_id{};
    bool is_dead{};
    int level{};
};

struct ResolvedItem final {
    std::uint32_t form_id{};
};

[[nodiscard]] inline bool is_valid_uuid(std::string_view value) noexcept {
    if (value.size() != 36) return false;
    for (std::size_t i = 0; i < value.size(); ++i) {
        const char c = value[i];
        if (i == 8 || i == 13 || i == 18 || i == 23) {
            if (c != '-') return false;
        } else if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'))) {
            return false;
        }
    }
    return true;
}

[[nodiscard]] inline bool is_valid_scoped_id(std::string_view value) noexcept {
    return !value.empty() && value.size() <= 128;
}

[[nodiscard]] inline bool same_plugin(std::string_view left, std::string_view right) noexcept {
    if (left.size() != right.size()) return false;
    for (std::size_t i = 0; i < left.size(); ++i) {
        const auto lower = [](char c) noexcept {
            return c >= 'A' && c <= 'Z' ? static_cast<char>(c - 'A' + 'a') : c;
        };
        if (lower(left[i]) != lower(right[i])) return false;
    }
    return true;
}

[[nodiscard]] inline bool is_valid_plugin(std::string_view plugin) noexcept {
    if (plugin.size() < 5 || plugin.size() > 255) return false;
    for (const unsigned char c : plugin) {
        if (c == '/' || c == '\\' || c <= 0x1FU || c == 0x7FU) return false;
    }
    const auto ext = plugin.substr(plugin.size() - 4);
    return same_plugin(ext, ".esm") || same_plugin(ext, ".esp") || same_plugin(ext, ".esl");
}

// Matches ^(?:0x)?00(?!000000)[0-9A-F]{6}$ from protocol/v2/schemas/rpc-frame.schema.json.
[[nodiscard]] inline std::optional<std::uint32_t> parse_local_ref(std::string_view text) noexcept {
    if (text.size() == 10 && text.starts_with("0x")) {
        text.remove_prefix(2);
    } else if (text.size() != 8) {
        return std::nullopt;
    }
    if (text[0] != '0' || text[1] != '0') return std::nullopt;
    std::uint32_t value = 0;
    for (std::size_t i = 2; i < 8; ++i) {
        const char c = text[i];
        value <<= 4;
        if (c >= '0' && c <= '9') value |= static_cast<std::uint32_t>(c - '0');
        else if (c >= 'A' && c <= 'F') value |= static_cast<std::uint32_t>(c - 'A' + 10);
        else return std::nullopt;
    }
    if (value == 0 || value > 0x00FFFFFFU) return std::nullopt;
    return value;
}

[[nodiscard]] inline bool is_valid_outcome(std::string_view outcome) noexcept {
    return outcome == "unhurt" || outcome == "minor_wound" || outcome == "serious_wound" ||
           outcome == "incapacitated" || outcome == "surrendered" || outcome == "escaped" ||
           outcome == "dead";
}

[[nodiscard]] inline std::string format_rid(std::uint32_t form_id) {
    char buffer[11]{};
    std::snprintf(buffer, sizeof(buffer), "0x%08X", form_id);
    return buffer;
}

[[nodiscard]] inline std::string format_local_ref(std::uint32_t local_id) {
    char buffer[9]{};
    std::snprintf(buffer, sizeof(buffer), "%08X", local_id & 0x00FFFFFFU);
    return buffer;
}

[[nodiscard]] inline std::string clean_item_name(std::string_view raw) {
    std::string out;
    out.reserve((std::min)(raw.size(), MAX_ITEM_NAME_BYTES));
    for (const unsigned char c : raw) {
        if (c < 0x20U || c == 0x7FU) continue;
        out.push_back(static_cast<char>(c));
    }
    while (!out.empty() && out.front() == ' ') out.erase(out.begin());
    while (!out.empty() && out.back() == ' ') out.pop_back();
    if (out.size() > MAX_ITEM_NAME_BYTES) {
        std::size_t end = MAX_ITEM_NAME_BYTES;
        while (end > 0 && (static_cast<unsigned char>(out[end]) & 0xC0U) == 0x80U) --end;
        out.resize(end);
    }
    return out;
}

[[nodiscard]] inline bool same_actor_ref(const ActorRef& left, const ActorRef& right) noexcept {
    return left.local_id == right.local_id && same_plugin(left.plugin, right.plugin);
}

[[nodiscard]] inline bool is_eligible_participant(const ActorEligibilityTraits& traits) noexcept {
    return traits.has_base && traits.enrolled_in_bgl && !traits.is_player && !traits.is_child &&
           !traits.is_disabled && !traits.is_deleted && traits.has_3d && traits.has_parent_cell &&
           !traits.is_in_combat && !traits.has_current_scene && !traits.is_player_teammate &&
           !traits.is_commanded && !traits.actor_essential && !traits.actor_protected &&
           !traits.base_essential && !traits.base_protected && !traits.has_alias_instance_array;
}

[[nodiscard]] inline bool are_nearby_coords(bool same_cell, bool same_worldspace, float distance) noexcept {
    return (same_cell || same_worldspace) && std::isfinite(distance) &&
           distance >= 0.0F && distance <= MAX_ENCOUNTER_DISTANCE;
}

[[nodiscard]] inline bool is_plain_lootable_stack(const PlainStackTraits& traits) noexcept {
    return traits.playable && !traits.deleted && traits.form_id != CAPS_FORM_ID &&
           !traits.is_key && !traits.is_leveled_item && !traits.equipped &&
           !traits.quest_object && !traits.has_non_count_extra;
}

// Nonlethal HP math: floors at 1.0f and never heals an already-wounded actor.
[[nodiscard]] inline float nonlethal_target_health(float current, float maximum, std::string_view outcome) noexcept {
    if (outcome == "minor_wound") {
        return (std::min)(current, (std::max)(1.0F, maximum * 0.65F));
    }
    if (outcome == "serious_wound") {
        return (std::min)(current, (std::max)(1.0F, maximum * 0.35F));
    }
    if (outcome == "incapacitated") {
        return (std::min)(current, (std::max)(1.0F, maximum * 0.10F));
    }
    return current;
}

class WorldAdapter {
public:
    virtual ~WorldAdapter() = default;

    [[nodiscard]] virtual std::optional<std::string> current_playthrough() = 0;
    [[nodiscard]] virtual std::optional<std::int64_t> current_gamets() = 0;
    [[nodiscard]] virtual std::optional<ResolvedActor> resolve_participant(const ActorRef& ref) = 0;
    [[nodiscard]] virtual std::optional<ResolvedItem> resolve_item(const ItemRef& ref) = 0;
    [[nodiscard]] virtual bool are_nearby(std::uint32_t first_form_id, std::uint32_t second_form_id) = 0;
    [[nodiscard]] virtual std::optional<float> distance_between(std::uint32_t first_form_id, std::uint32_t second_form_id) = 0;
    [[nodiscard]] virtual std::optional<ActorHealth> read_health(std::uint32_t actor_form_id) = 0;
    [[nodiscard]] virtual bool is_dead(std::uint32_t actor_form_id) = 0;
    [[nodiscard]] virtual InventoryScan scan_inventory(std::uint32_t actor_form_id) = 0;
    virtual void kill_actor(std::uint32_t actor_form_id, float damage) = 0;
    virtual void damage_actor(std::uint32_t actor_form_id, float delta) = 0;
    [[nodiscard]] virtual int count_plain_item(std::uint32_t actor_form_id, std::uint32_t item_form_id) = 0;
    virtual void transfer_item(std::uint32_t source_form_id, std::uint32_t recipient_form_id,
                               std::uint32_t item_form_id, int count) = 0;
};

struct Outcome final {
    bool ok{};
    json::Value result{json::Value::Object{}};
    std::string error;

    [[nodiscard]] static Outcome success(json::Value value) {
        return Outcome{true, std::move(value), {}};
    }
    [[nodiscard]] static Outcome failure(std::string code) {
        return Outcome{false, json::Value::Object{}, std::move(code)};
    }
};

class EncounterEngine final {
public:
    [[nodiscard]] Outcome handle(std::string_view method, const json::Value& params, WorldAdapter& world) {
        if (!params.is_object()) return Outcome::failure("invalid_params");
        if (method == METHOD_OBSERVE) return handle_observe(params, world);
        if (method == METHOD_APPLY) return handle_apply(params, world);
        if (method == METHOD_LOOT) return handle_loot(params, world);
        return Outcome::failure("method_unavailable");
    }

    void reset() noexcept {
        const std::scoped_lock lock{mutex_};
        session_ = Session{};
    }

    [[nodiscard]] std::string session_id() const {
        const std::scoped_lock lock{mutex_};
        return session_.id;
    }

    [[nodiscard]] std::size_t observation_count() const {
        const std::scoped_lock lock{mutex_};
        return session_.observations.size();
    }

    [[nodiscard]] std::size_t receipt_count() const {
        const std::scoped_lock lock{mutex_};
        return session_.receipts.size();
    }

private:
    struct Observation final {
        std::string id;
        std::int64_t time{};
        std::uint32_t anchor{};
        std::map<std::uint32_t, std::set<std::uint32_t>> belongings;
        std::map<std::uint32_t, std::string> outcomes;
        std::set<std::uint32_t> transferred;
    };

    struct Receipt final {
        json::Value request;
        json::Value result;
    };

    struct Session final {
        std::string id;
        std::deque<Observation> observations;
        std::map<std::string, Receipt> receipts;
    };

    [[nodiscard]] static bool only_keys(const json::Value& obj, std::initializer_list<std::string_view> allowed) {
        if (!obj.is_object() || obj.as_object().size() != allowed.size()) return false;
        for (const auto& [key, value] : obj.as_object()) {
            (void)value;
            if (std::ranges::find(allowed, std::string_view{key}) == allowed.end()) return false;
        }
        return true;
    }

    [[nodiscard]] static std::optional<ActorRef> parse_actor_ref(const json::Value* value) {
        if (!value || !only_keys(*value, {"plugin", "refid"})) return std::nullopt;
        const auto* plugin = value->find("plugin");
        const auto* refid = value->find("refid");
        if (!plugin || !plugin->is_string() || !refid || !refid->is_string()) return std::nullopt;
        if (!is_valid_plugin(plugin->as_string())) return std::nullopt;
        const auto local = parse_local_ref(refid->as_string());
        if (!local) return std::nullopt;
        return ActorRef{plugin->as_string(), refid->as_string(), *local};
    }

    [[nodiscard]] static std::optional<ItemRef> parse_item_ref(const json::Value* value) {
        if (!value || !only_keys(*value, {"plugin", "baseid"})) return std::nullopt;
        const auto* plugin = value->find("plugin");
        const auto* baseid = value->find("baseid");
        if (!plugin || !plugin->is_string() || !baseid || !baseid->is_string()) return std::nullopt;
        if (!is_valid_plugin(plugin->as_string())) return std::nullopt;
        const auto local = parse_local_ref(baseid->as_string());
        if (!local) return std::nullopt;
        return ItemRef{plugin->as_string(), baseid->as_string(), *local};
    }

    [[nodiscard]] static json::Value encode_actor_ref(const ActorRef& ref) {
        return json::Value{json::Value::Object{{"plugin", ref.plugin}, {"refid", ref.refid}}};
    }

    [[nodiscard]] static json::Value encode_item_ref(const ItemRef& ref) {
        return json::Value{json::Value::Object{{"plugin", ref.plugin}, {"baseid", ref.baseid}}};
    }

    [[nodiscard]] static json::Value::Object set_field(json::Value::Object object, std::string_view key, json::Value value) {
        for (auto& [k, v] : object) {
            if (k == key) {
                v = std::move(value);
                return object;
            }
        }
        object.emplace_back(std::string{key}, std::move(value));
        return object;
    }

    [[nodiscard]] static bool validate_scope(const std::string& playthrough_id, WorldAdapter& world, std::int64_t& out_now) {
        const auto live_pt = world.current_playthrough();
        if (!live_pt || *live_pt != playthrough_id) return false;
        const auto now = world.current_gamets();
        if (!now || *now < 1 || *now > 9'007'199'254'740'991LL) return false;
        out_now = *now;
        return true;
    }

    void bind_session_locked(const std::string& session_id) {
        if (session_.id != session_id) {
            session_ = Session{};
            session_.id = session_id;
        }
    }

    [[nodiscard]] Outcome handle_observe(const json::Value& params, WorldAdapter& world) {
        if (!only_keys(params, {"playthrough_id", "session_id", "request_id", "actors"})) {
            return Outcome::failure("invalid_params");
        }
        const auto* playthrough = params.find("playthrough_id");
        const auto* session_id = params.find("session_id");
        const auto* request_id = params.find("request_id");
        const auto* actors_val = params.find("actors");
        if (!playthrough || !playthrough->is_string() || !is_valid_scoped_id(playthrough->as_string()) ||
            !session_id || !session_id->is_string() || !is_valid_scoped_id(session_id->as_string()) ||
            !request_id || !request_id->is_string() || !is_valid_uuid(request_id->as_string()) ||
            !actors_val || !actors_val->is_array() || actors_val->as_array().empty() ||
            actors_val->as_array().size() > MAX_ACTORS_PER_OBSERVE) {
            return Outcome::failure("invalid_params");
        }
        std::vector<ActorRef> actors;
        actors.reserve(actors_val->as_array().size());
        for (const auto& entry : actors_val->as_array()) {
            auto parsed = parse_actor_ref(&entry);
            if (!parsed) return Outcome::failure("invalid_params");
            actors.push_back(std::move(*parsed));
        }

        std::int64_t now = 0;
        if (!validate_scope(playthrough->as_string(), world, now)) {
            return Outcome::failure("failed");
        }

        const std::scoped_lock lock{mutex_};
        bind_session_locked(session_id->as_string());

        Observation sample;
        sample.id = request_id->as_string();
        sample.time = now;

        const auto anchor = world.resolve_participant(actors.front());
        struct BuiltRow {
            bool observed{false};
            std::uint32_t form_id{0};
            json::Value::Object base;
            int caps{0};
            bool truncated{false};
            std::vector<ScannedItem> candidates;
            json::Value::Array items;
            json::Value::Array worn;
        };
        std::vector<BuiltRow> built;
        built.reserve(actors.size());

        for (const auto& key : actors) {
            const auto actor = world.resolve_participant(key);
            const auto health = actor ? world.read_health(actor->form_id) : std::nullopt;
            const bool is_nearby = anchor && actor && world.are_nearby(anchor->form_id, actor->form_id);
            const bool healthy_or_dead = actor && (actor->is_dead ||
                (health && std::isfinite(health->current) && std::isfinite(health->maximum) &&
                 health->current > 0.0F && health->maximum > 0.0F));
            if (!anchor || !actor || !is_nearby || !healthy_or_dead) {
                BuiltRow unavailable;
                unavailable.base = json::Value::Object{
                    {"plugin", key.plugin},
                    {"refid", key.refid},
                    {"status", "unavailable"},
                    {"reason", "not_loaded"},
                };
                built.push_back(std::move(unavailable));
                continue;
            }

            BuiltRow entry_row;
            entry_row.observed = true;
            entry_row.form_id = actor->form_id;
            entry_row.base = json::Value::Object{
                {"plugin", key.plugin},
                {"refid", key.refid},
                {"status", "observed"},
                {"rid", format_rid(actor->form_id)},
                {"is_dead", actor->is_dead},
                {"in_party", false},
                {"is_essential", false},
                {"is_protected", false},
                {"level", static_cast<std::uint64_t>((std::max)(0, actor->level))},
            };

            if (!actor->is_dead && !anchor->is_dead) {
                sample.anchor = anchor->form_id;
                sample.belongings.try_emplace(actor->form_id);
                const auto dist = world.distance_between(actor->form_id, anchor->form_id);
                const double anchor_dist = (dist && std::isfinite(*dist) && *dist >= 0.0F)
                    ? static_cast<double>(*dist) : 0.0;
                entry_row.base.emplace_back("anchor_distance", anchor_dist);
                entry_row.base.emplace_back("health", json::Value::Object{
                    {"current", static_cast<double>(health->current)},
                    {"maximum", static_cast<double>(health->maximum)},
                });
            }

            auto scan = world.scan_inventory(actor->form_id);
            entry_row.caps = (std::max)(0, scan.caps);
            entry_row.truncated = scan.truncated;
            entry_row.candidates = std::move(scan.items);
            built.push_back(std::move(entry_row));
        }

        auto assemble_rows = [](const std::vector<BuiltRow>& source) -> json::Value::Array {
            json::Value::Array out;
            out.reserve(source.size());
            for (const auto& r : source) {
                json::Value::Object obj = r.base;
                if (r.observed) {
                    obj.emplace_back("inventory", json::Value::Object{
                        {"items", r.items},
                        {"caps", static_cast<std::uint64_t>(r.caps)},
                        {"truncated", r.truncated},
                    });
                    obj.emplace_back("equipment", r.worn);
                }
                out.emplace_back(std::move(obj));
            }
            return out;
        };

        // Enforce the 16,288-byte RPC result budget across all observed actors so the frame
        // never exceeds the hard 16,384-byte rpc.game WebSocket limit.
        constexpr std::size_t MAX_OBSERVE_RESULT_BYTES = 16'288;
        const json::Value empty_envelope{json::Value::Object{
            {"playthrough_id", playthrough->as_string()},
            {"session_id", session_id->as_string()},
            {"request_id", request_id->as_string()},
            {"gamets", now},
            {"actors", assemble_rows(built)},
        }};
        std::size_t used_bytes = json::write(empty_envelope).size();

        for (auto& r : built) {
            if (!r.observed) continue;
            for (const auto& entry : r.candidates) {
                if (entry.count <= 0) continue;
                const auto name = clean_item_name(entry.name);
                if (r.items.size() >= MAX_ITEMS_PER_ACTOR || !is_valid_plugin(entry.plugin) ||
                    name.empty() || (entry.form_id >> 24) == 0xFFU || entry.local_id == 0) {
                    r.truncated = true;
                    continue;
                }
                if (!entry.equipped && !entry.plain_eligible) {
                    r.truncated = true;
                    continue;
                }
                const auto base_id = format_local_ref(entry.local_id);
                json::Value item_val{json::Value::Object{
                    {"plugin", entry.plugin},
                    {"base_id", base_id},
                    {"count", static_cast<std::uint64_t>(entry.count)},
                    {"name", name},
                    {"equipped", entry.equipped},
                    {"is_quest_item", entry.quest_item},
                }};
                std::size_t delta = json::write(item_val).size() + (r.items.empty() ? 0 : 1);
                std::optional<json::Value> worn_val;
                if (entry.equipped) {
                    worn_val.emplace(json::Value::Object{
                        {"plugin", entry.plugin},
                        {"base_id", base_id},
                        {"count", static_cast<std::uint64_t>(entry.count)},
                    });
                    delta += json::write(*worn_val).size() + (r.worn.empty() ? 0 : 1);
                }
                if (used_bytes + delta > MAX_OBSERVE_RESULT_BYTES) {
                    r.truncated = true;
                    continue;
                }
                used_bytes += delta;
                if (worn_val) {
                    r.worn.push_back(std::move(*worn_val));
                } else if (sample.belongings.contains(r.form_id)) {
                    sample.belongings.at(r.form_id).insert(entry.form_id);
                }
                r.items.push_back(std::move(item_val));
            }
        }

        if (actors.size() == 2 && sample.belongings.size() == 2) {
            session_.observations.push_back(std::move(sample));
            if (session_.observations.size() > MAX_OBSERVATIONS) {
                session_.observations.pop_front();
            }
        }

        return Outcome::success(json::Value{json::Value::Object{
            {"playthrough_id", playthrough->as_string()},
            {"session_id", session_id->as_string()},
            {"request_id", request_id->as_string()},
            {"gamets", now},
            {"actors", assemble_rows(built)},
        }});
    }

    [[nodiscard]] Outcome handle_apply(const json::Value& params, WorldAdapter& world) {
        if (!only_keys(params, {"playthrough_id", "session_id", "operation_id", "observation_id",
                                "actor", "other", "outcome", "allowed"})) {
            return Outcome::failure("invalid_params");
        }
        const auto* playthrough = params.find("playthrough_id");
        const auto* session_id = params.find("session_id");
        const auto* operation_id = params.find("operation_id");
        const auto* observation_id = params.find("observation_id");
        const auto* outcome_val = params.find("outcome");
        const auto* allowed_val = params.find("allowed");
        const auto actor_ref = parse_actor_ref(params.find("actor"));
        const auto other_ref = parse_actor_ref(params.find("other"));
        if (!playthrough || !playthrough->is_string() || !is_valid_scoped_id(playthrough->as_string()) ||
            !session_id || !session_id->is_string() || !is_valid_scoped_id(session_id->as_string()) ||
            !operation_id || !operation_id->is_string() || !is_valid_uuid(operation_id->as_string()) ||
            !observation_id || !observation_id->is_string() || !is_valid_uuid(observation_id->as_string()) ||
            !outcome_val || !outcome_val->is_string() || !is_valid_outcome(outcome_val->as_string()) ||
            !allowed_val || !allowed_val->is_bool() ||
            !actor_ref || !other_ref || same_actor_ref(*actor_ref, *other_ref)) {
            return Outcome::failure("invalid_params");
        }

        std::int64_t now = 0;
        if (!validate_scope(playthrough->as_string(), world, now)) {
            return Outcome::failure("failed");
        }

        const auto op_id = operation_id->as_string();
        const auto obs_id = observation_id->as_string();
        const auto outcome_str = outcome_val->as_string();
        const bool allowed = allowed_val->as_bool();

        json::Value canonical_request{json::Value::Object{
            {"playthrough_id", playthrough->as_string()},
            {"session_id", session_id->as_string()},
            {"operation_id", op_id},
            {"observation_id", obs_id},
            {"actor", encode_actor_ref(*actor_ref)},
            {"other", encode_actor_ref(*other_ref)},
            {"outcome", outcome_str},
        }};

        const std::scoped_lock lock{mutex_};
        bind_session_locked(session_id->as_string());

        if (const auto saved = session_.receipts.find(op_id); saved != session_.receipts.end()) {
            if (saved->second.request != canonical_request) {
                return Outcome::failure("invalid_params");
            }
            auto repeat = saved->second.result.as_object();
            repeat = set_field(std::move(repeat), "repeat", true);
            return Outcome::success(json::Value{std::move(repeat)});
        }

        json::Value::Object initial{
            {"playthrough_id", playthrough->as_string()},
            {"session_id", session_id->as_string()},
            {"operation_id", op_id},
            {"observation_id", obs_id},
            {"gamets", now},
            {"actor", encode_actor_ref(*actor_ref)},
            {"other", encode_actor_ref(*other_ref)},
            {"intended_outcome", outcome_str},
            {"applied_outcome", outcome_str},
            {"status", "failed"},
            {"downgraded", false},
            {"repeat", false},
            {"mutated", false},
            {"dead", false},
            {"reason", "target_changed"},
        };

        if (session_.receipts.size() >= MAX_RECEIPTS) {
            return Outcome::success(json::Value{std::move(initial)});
        }

        auto& stored = session_.receipts
            .emplace(op_id, Receipt{std::move(canonical_request), json::Value{std::move(initial)}})
            .first->second.result;

        if (allowed) {
            for (auto& sample : session_.observations) {
                // Exact UTF-8 string comparison (never integer parse).
                if (sample.id == obs_id && now >= sample.time && now - sample.time <= SIX_HOURS_GAMETS) {
                    apply_outcome_locked(*actor_ref, *other_ref, outcome_str, sample, stored, world);
                    break;
                }
            }
        }

        return Outcome::success(stored);
    }

    void apply_outcome_locked(const ActorRef& actor_ref, const ActorRef& other_ref, const std::string& outcome,
                              Observation& sample, json::Value& reply_value, WorldAdapter& world) {
        const auto actor = world.resolve_participant(actor_ref);
        const auto other = world.resolve_participant(other_ref);
        if (!actor || !other || actor->form_id == other->form_id || actor->is_dead ||
            !world.are_nearby(actor->form_id, other->form_id)) {
            return;
        }
        const auto id = actor->form_id;
        const auto peer = other->form_id;
        if (!sample.belongings.contains(id) || !sample.belongings.contains(peer) || sample.outcomes.contains(id) ||
            (id != sample.anchor && peer != sample.anchor) ||
            (!sample.outcomes.empty() && !sample.outcomes.contains(peer)) ||
            other->is_dead != (sample.outcomes.contains(peer) && sample.outcomes.at(peer) == "dead")) {
            return;
        }
        const auto health = world.read_health(id);
        if (!health || !std::isfinite(health->current) || !std::isfinite(health->maximum) ||
            health->current <= 0.0F || health->current > 1'000'000.0F || health->maximum <= 0.0F) {
            return;
        }

        float target = health->current;
        if (outcome == "dead") {
            world.kill_actor(id, health->current + 1.0F);
        } else if (outcome == "minor_wound" || outcome == "serious_wound" || outcome == "incapacitated") {
            target = nonlethal_target_health(health->current, health->maximum, outcome);
            if (target < health->current) {
                world.damage_actor(id, target - health->current);
            }
        } else if (outcome != "unhurt" && outcome != "escaped" && outcome != "surrendered") {
            return;
        }

        const auto after_health = world.read_health(id);
        const float after = after_health ? after_health->current : 0.0F;
        const bool dead = world.is_dead(id);
        const bool applied = outcome == "dead"
            ? dead
            : (!dead && std::isfinite(after) && after > 0.0F && std::abs(after - target) < 0.01F);

        auto reply = reply_value.as_object();
        reply = set_field(std::move(reply), "mutated", dead || (after != health->current));
        reply = set_field(std::move(reply), "dead", dead);
        reply = set_field(std::move(reply), "reason", "not_exact");
        if (applied) {
            sample.outcomes.emplace(id, outcome);
            reply = set_field(std::move(reply), "status", "applied");
            reply = set_field(std::move(reply), "reason", nullptr);
        }
        reply_value = json::Value{std::move(reply)};
    }

    [[nodiscard]] Outcome handle_loot(const json::Value& params, WorldAdapter& world) {
        if (!only_keys(params, {"playthrough_id", "session_id", "operation_id", "observation_id",
                                "source", "recipient", "item", "count", "allowed"})) {
            return Outcome::failure("invalid_params");
        }
        const auto* playthrough = params.find("playthrough_id");
        const auto* session_id = params.find("session_id");
        const auto* operation_id = params.find("operation_id");
        const auto* observation_id = params.find("observation_id");
        const auto* count_val = params.find("count");
        const auto* allowed_val = params.find("allowed");
        const auto source_ref = parse_actor_ref(params.find("source"));
        const auto recipient_ref = parse_actor_ref(params.find("recipient"));
        const auto item_ref = parse_item_ref(params.find("item"));
        const auto* count_u64 = count_val ? std::get_if<std::uint64_t>(&count_val->storage()) : nullptr;
        const auto* count_i64 = count_val ? std::get_if<std::int64_t>(&count_val->storage()) : nullptr;
        std::int64_t count_parsed = -1;
        if (count_u64 && *count_u64 <= static_cast<std::uint64_t>(MAX_LOOT_COUNT)) {
            count_parsed = static_cast<std::int64_t>(*count_u64);
        } else if (count_i64 && *count_i64 >= 1 && *count_i64 <= MAX_LOOT_COUNT) {
            count_parsed = *count_i64;
        }
        if (!playthrough || !playthrough->is_string() || !is_valid_scoped_id(playthrough->as_string()) ||
            !session_id || !session_id->is_string() || !is_valid_scoped_id(session_id->as_string()) ||
            !operation_id || !operation_id->is_string() || !is_valid_uuid(operation_id->as_string()) ||
            !observation_id || !observation_id->is_string() || !is_valid_uuid(observation_id->as_string()) ||
            !source_ref || !recipient_ref || same_actor_ref(*source_ref, *recipient_ref) ||
            !item_ref || count_parsed < 1 || count_parsed > MAX_LOOT_COUNT ||
            !allowed_val || !allowed_val->is_bool()) {
            return Outcome::failure("invalid_params");
        }

        std::int64_t now = 0;
        if (!validate_scope(playthrough->as_string(), world, now)) {
            return Outcome::failure("failed");
        }

        const auto op_id = operation_id->as_string();
        const auto obs_id = observation_id->as_string();
        const int count = static_cast<int>(count_parsed);
        const bool allowed = allowed_val->as_bool();

        json::Value canonical_request{json::Value::Object{
            {"playthrough_id", playthrough->as_string()},
            {"session_id", session_id->as_string()},
            {"operation_id", op_id},
            {"observation_id", obs_id},
            {"source", encode_actor_ref(*source_ref)},
            {"recipient", encode_actor_ref(*recipient_ref)},
            {"item", encode_item_ref(*item_ref)},
            {"count", static_cast<std::uint64_t>(count)},
        }};

        const std::scoped_lock lock{mutex_};
        bind_session_locked(session_id->as_string());

        if (const auto saved = session_.receipts.find(op_id); saved != session_.receipts.end()) {
            if (saved->second.request != canonical_request) {
                return Outcome::failure("invalid_params");
            }
            auto repeat = saved->second.result.as_object();
            repeat = set_field(std::move(repeat), "repeat", true);
            return Outcome::success(json::Value{std::move(repeat)});
        }

        const json::Value unknown_witness{json::Value::Object{{"before", nullptr}, {"after", nullptr}}};
        json::Value::Object initial{
            {"playthrough_id", playthrough->as_string()},
            {"session_id", session_id->as_string()},
            {"operation_id", op_id},
            {"observation_id", obs_id},
            {"gamets", now},
            {"source", encode_actor_ref(*source_ref)},
            {"recipient", encode_actor_ref(*recipient_ref)},
            {"item", encode_item_ref(*item_ref)},
            {"requested_count", static_cast<std::uint64_t>(count)},
            {"applied_count", nullptr},
            {"status", "unknown"},
            {"repeat", false},
            {"source_count", unknown_witness},
            {"recipient_count", unknown_witness},
        };

        if (session_.receipts.size() >= MAX_RECEIPTS) {
            return Outcome::success(json::Value{std::move(initial)});
        }

        auto& stored = session_.receipts
            .emplace(op_id, Receipt{std::move(canonical_request), json::Value{std::move(initial)}})
            .first->second.result;

        if (allowed) {
            for (auto& sample : session_.observations) {
                // Exact UTF-8 string comparison (never integer parse).
                if (sample.id == obs_id && now >= sample.time && now - sample.time <= SIX_HOURS_GAMETS) {
                    apply_loot_locked(*source_ref, *recipient_ref, *item_ref, count, sample, stored, world);
                    break;
                }
            }
        }

        return Outcome::success(stored);
    }

    void apply_loot_locked(const ActorRef& source_ref, const ActorRef& recipient_ref, const ItemRef& item_ref,
                           int count, Observation& sample, json::Value& reply_value, WorldAdapter& world) {
        const auto source = world.resolve_participant(source_ref);
        const auto recipient = world.resolve_participant(recipient_ref);
        const auto item = world.resolve_item(item_ref);
        if (!source || !recipient || source->form_id == recipient->form_id || !item || recipient->is_dead ||
            !world.are_nearby(source->form_id, recipient->form_id) ||
            !sample.outcomes.contains(source->form_id) || !sample.outcomes.contains(recipient->form_id) ||
            !sample.belongings.contains(source->form_id) ||
            !sample.belongings.at(source->form_id).contains(item->form_id)) {
            return;
        }
        const auto& outcome = sample.outcomes.at(source->form_id);
        if ((outcome != "dead" && outcome != "incapacitated" && outcome != "surrendered") ||
            (outcome == "dead") != source->is_dead) {
            return;
        }
        const int from = world.count_plain_item(source->form_id, item->form_id);
        const int to = world.count_plain_item(recipient->form_id, item->form_id);
        if (count < 1 || count > MAX_LOOT_COUNT || from < count || to < 0 || to > INT_MAX - count ||
            !sample.transferred.insert(item->form_id).second) {
            return;
        }

        world.transfer_item(source->form_id, recipient->form_id, item->form_id, count);
        const int remaining = world.count_plain_item(source->form_id, item->form_id);
        const int received = world.count_plain_item(recipient->form_id, item->form_id);
        if (remaining < 0 || received < 0) {
            return;
        }

        auto reply = reply_value.as_object();
        reply = set_field(std::move(reply), "source_count",
                          json::Value{json::Value::Object{
                              {"before", static_cast<std::uint64_t>(from)},
                              {"after", static_cast<std::uint64_t>(remaining)},
                          }});
        reply = set_field(std::move(reply), "recipient_count",
                          json::Value{json::Value::Object{
                              {"before", static_cast<std::uint64_t>(to)},
                              {"after", static_cast<std::uint64_t>(received)},
                          }});
        if (from - remaining == count && received - to == count) {
            reply = set_field(std::move(reply), "applied_count", static_cast<std::uint64_t>(count));
            reply = set_field(std::move(reply), "status", "applied");
        }
        reply_value = json::Value{std::move(reply)};
    }

    mutable std::mutex mutex_;
    Session session_;
};

}  // namespace synth::bgl_encounters

namespace synth {

// Flat game-thread entry point wired by FlatFalloutRuntime and reset on session retirement/invalidation.
class FlatBglEncounters final {
public:
    static bgl_encounters::Outcome handle(std::string_view method, const json::Value& params);
    static void reset() noexcept;
};

}  // namespace synth

#endif  // !defined(SYNTH_WITH_F4SEVR)
