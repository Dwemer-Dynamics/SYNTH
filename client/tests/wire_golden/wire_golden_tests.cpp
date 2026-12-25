// Wire golden-byte gate (R01). Every client->server v2 fixture is rebuilt through the production encoders from the
// fixture's own values and must match the contract twice: semantically against the shared protocol fixture, and byte
// for byte against the fixture itself (when the encoder writes it verbatim) or against the committed golden copy in
// tests/wire_golden/golden/. Every server->client fixture is decoded by the production decoders and the decoded state
// is compared with tests/wire_golden/decoded/. A moved or refactored codec that changes one byte fails here.
//
// Intentional wire changes: rerun with SYNTH_UPDATE_GOLDEN=1, review the golden diff, and update the protocol fixture
// and its server peer in the same change.
#include "protocol/item_describe_codec.hpp"
#include "protocol/player_menu_voice_codec.hpp"
#include "protocol/silent_line_codec.hpp"
#include "protocol/v1_codec.hpp"
#include "net/game_rpc.hpp"
#include "net/notify_wake.hpp"

#include <algorithm>
#include <cstdlib>
#include <filesystem>
#include <fstream>
#include <functional>
#include <iterator>
#include <iostream>
#include <map>
#include <sstream>

namespace {

namespace fs = std::filesystem;
namespace pn = synth::protocol_native;
namespace json = synth::json;
namespace core = synth::core;
namespace rt = synth::runtime;

fs::path root;
fs::path repo_root;  // holds the shared protocol/ tree, one level above root (client/)
bool update_golden = false;
int failures = 0, byte_exact = 0, golden_matched = 0, golden_written = 0, decoded_matched = 0;
std::map<std::string, int> covered;  // message type -> fixtures checked

void fail(const std::string& what) {
    ++failures;
    std::cerr << "FAIL: " << what << '\n';
}

std::string read_file(const fs::path& path) {
    std::ifstream in{path, std::ios::binary};
    if (!in) throw std::runtime_error{"cannot read " + path.generic_string()};
    return std::string{std::istreambuf_iterator<char>{in}, {}};
}
void write_file(const fs::path& path, const std::string& bytes) {
    fs::create_directories(path.parent_path());
    std::ofstream out{path, std::ios::binary};
    out << bytes;
}

// ---------------------------------------------------------------------------------------------------------------
// Semantic comparison: objects by key (order-free), arrays in order, numbers by value. Bytes are pinned separately.
bool numeric_equal(const json::Value& a, const json::Value& b) {
    const auto integral = [](const json::Value& v, long double& out) {
        if (const auto* u = std::get_if<std::uint64_t>(&v.storage())) { out = static_cast<long double>(*u); return true; }
        if (const auto* s = std::get_if<std::int64_t>(&v.storage())) { out = static_cast<long double>(*s); return true; }
        out = static_cast<long double>(v.as_double());
        return false;
    };
    long double x{}, y{};
    integral(a, x);
    integral(b, y);
    return x == y;
}
std::string same(const json::Value& a, const json::Value& b, const std::string& path = "$") {
    if (a.is_number() && b.is_number()) return numeric_equal(a, b) ? std::string{} : path + " number";
    if (a.storage().index() != b.storage().index()) return path + " type";
    if (a.is_object()) {
        const auto& x = a.as_object();
        const auto& y = b.as_object();
        if (x.size() != y.size()) {
            std::string keys;
            for (const auto& [k, v] : x) if (!b.find(k)) keys += " +" + k;
            for (const auto& [k, v] : y) if (!a.find(k)) keys += " -" + k;
            return path + " keys" + keys;
        }
        for (const auto& [key, value] : x) {
            const auto* other = b.find(key);
            if (!other) return path + "." + key + " missing";
            if (auto diff = same(value, *other, path + "." + key); !diff.empty()) return diff;
        }
        return {};
    }
    if (a.is_array()) {
        const auto& x = a.as_array();
        const auto& y = b.as_array();
        if (x.size() != y.size()) return path + " length";
        for (std::size_t i = 0; i < x.size(); ++i)
            if (auto diff = same(x[i], y[i], path + "[" + std::to_string(i) + "]"); !diff.empty()) return diff;
        return {};
    }
    return a == b ? std::string{} : path + " value";
}

std::size_t first_difference(const std::string& a, const std::string& b) {
    std::size_t i = 0;
    while (i < a.size() && i < b.size() && a[i] == b[i]) ++i;
    return i;
}
std::string around(const std::string& text, std::size_t at) {
    const auto begin = at > 40 ? at - 40 : 0;
    return text.substr(begin, 80);
}

// Exact bytes: the fixture itself when the encoder reproduces it verbatim, else the committed golden copy.
void pin_bytes(const std::string& rel, const std::string& fixture_bytes, const std::string& encoded) {
    const auto golden = root / "tests/wire_golden/golden" / rel;
    if (encoded == fixture_bytes) {
        ++byte_exact;
        if (fs::exists(golden)) {
            if (update_golden) fs::remove(golden);
            else fail(rel + ": encoder now matches the fixture verbatim; remove stale " + golden.generic_string());
        }
        return;
    }
    if (update_golden) {
        if (!fs::exists(golden) || read_file(golden) != encoded) { write_file(golden, encoded); ++golden_written; }
        return;
    }
    if (!fs::exists(golden)) { fail(rel + ": no golden bytes at " + golden.generic_string()); return; }
    const auto expected = read_file(golden);
    if (expected != encoded) {
        const auto at = first_difference(expected, encoded);
        fail(rel + ": encoded bytes changed at offset " + std::to_string(at) + "\n  golden:  " + around(expected, at) +
             "\n  encoded: " + around(encoded, at));
        return;
    }
    ++golden_matched;
}

// ---------------------------------------------------------------------------------------------------------------
// Readers for fixture values (the fixed inputs).
const json::Value& req(const json::Value& v, std::string_view key) { return pn::required(v, key); }
const json::Value* opt(const json::Value& v, std::string_view key) {
    const auto* found = v.find(key);
    return found && !found->is_null() ? found : nullptr;
}
std::string str(const json::Value& v, std::string_view key) { return req(v, key).as_string(); }
std::string str_or(const json::Value& v, std::string_view key) { const auto* f = opt(v, key); return f ? f->as_string() : std::string{}; }
std::uint64_t u64(const json::Value& v) {
    if (const auto* u = std::get_if<std::uint64_t>(&v.storage())) return *u;
    if (const auto* s = std::get_if<std::int64_t>(&v.storage()); s && *s >= 0) return static_cast<std::uint64_t>(*s);
    const auto d = v.as_double();
    if (d < 0 || d != static_cast<double>(static_cast<std::uint64_t>(d))) throw std::invalid_argument{"not an unsigned integer"};
    return static_cast<std::uint64_t>(d);
}
std::uint64_t u64(const json::Value& v, std::string_view key) { return u64(req(v, key)); }
std::int64_t i64(const json::Value& v, std::string_view key) {
    const auto& n = req(v, key);
    if (const auto* s = std::get_if<std::int64_t>(&n.storage())) return *s;
    return static_cast<std::int64_t>(u64(n));
}
double dbl(const json::Value& v, std::string_view key) { return req(v, key).as_double(); }
bool boolean(const json::Value& v, std::string_view key) { return req(v, key).as_bool(); }
std::uint32_t form(const std::string& text) {
    if (!text.starts_with("0x")) throw std::invalid_argument{"form id"};
    return static_cast<std::uint32_t>(std::stoul(text.substr(2), nullptr, 16));
}

pn::Identity identity(const json::Value& v) {
    return {str(v, "form_id"), str(v, "origin_plugin"), str(v, "playthrough_id"), str_or(v, "display_name"), str_or(v, "runtime_actor_id")};
}
std::vector<pn::Identity> identities(const json::Value& v) {
    std::vector<pn::Identity> out;
    for (const auto& item : v.as_array()) out.push_back(identity(item));
    return out;
}
pn::Media media(const json::Value& v) {
    return {str(v, "media_id"), str(v, "content_type"), str(v, "sha256"), u64(v, "size")};
}

pn::EventContext envelope(const json::Value& f) {
    pn::EventContext c;
    c.session_id = str(f, "session_id");
    c.request_id = str(f, "request_id");
    c.turn_id = str(f, "turn_id");
    c.runtime_variant = str(f, "runtime_variant");
    c.client_version = str_or(f, "client_version");
    c.runtime_version = str_or(f, "runtime_version");
    c.generation = u64(f, "generation");
    if (const auto* caps = opt(f, "capabilities")) for (const auto& cap : caps->as_array()) c.capabilities.push_back(cap.as_string());
    c.protocol_version = u64(f, "protocol_version");
    if (const auto* seq = opt(f, "context_sequence")) c.context_sequence = u64(*seq);
    if (const auto* payload = opt(f, "payload")) c.conversation_id = str_or(*payload, "conversation_id");
    return c;
}

// ---------------------------------------------------------------------------------------------------------------
// Context payload readers (actor_state_value, world_state_value, ... in reverse).
pn::ActorState actor_state(const json::Value& v) {
    pn::ActorState s;
    s.actor = identity(req(v, "actor"));
    s.base_form_id = str(v, "base_form_id");
    s.base_origin_plugin = str(v, "base_origin_plugin");
    const auto& p = req(v, "position");
    s.x = dbl(p, "x"); s.y = dbl(p, "y"); s.z = dbl(p, "z");
    s.distance = dbl(v, "distance");
    s.alive = boolean(v, "alive"); s.disabled = boolean(v, "disabled"); s.in_combat = boolean(v, "in_combat");
    s.hostile_to_player = boolean(v, "hostile_to_player"); s.sneaking = boolean(v, "sneaking");
    s.level = u64(v, "level");
    s.race = str(v, "race"); s.sex = str(v, "sex"); s.voice_type = str(v, "voice_type");
    s.teammate = boolean(v, "teammate");
    s.health_percent = dbl(v, "health_percent"); s.action_points_percent = dbl(v, "action_points_percent");
    s.health_percent_available = boolean(v, "health_percent_available");
    s.action_points_percent_available = boolean(v, "action_points_percent_available");
    for (const auto& i : req(v, "inventory").as_array())
        s.inventory.push_back({str(i, "form_id"), str(i, "origin_plugin"), str(i, "display_name"), u64(i, "count"),
                               u64(i, "form_type"), i64(i, "value"), dbl(i, "weight"), boolean(i, "equipped")});
    s.inventory_observation = str(v, "inventory_observation");
    s.line_of_sight = str(v, "line_of_sight");
    for (const auto& i : req(v, "factions").as_array())
        s.factions.push_back({str(i, "form_id"), str(i, "origin_plugin"), str(i, "display_name"), str(i, "editor_id"), i64(i, "rank")});
    s.faction_observation = str(v, "faction_observation");
    s.faction_completeness = str(v, "faction_completeness");
    s.life_state = str(v, "life_state"); s.posture = str(v, "posture");
    s.weapon_drawn = boolean(v, "weapon_drawn"); s.movement_speed = dbl(v, "movement_speed");
    s.sprinting = boolean(v, "sprinting"); s.talking_to_player = boolean(v, "talking_to_player");
    s.in_power_armor = boolean(v, "in_power_armor");
    const auto& pkg = req(v, "current_package");
    s.current_package = {boolean(pkg, "available"), str(pkg, "form_id"), str(pkg, "origin_plugin"), str(pkg, "display_name"),
                         str(pkg, "editor_id")};
    if (const auto* stats = opt(v, "actor_stats")) {
        core::ActorStats out{};
        if (str(*stats, "observation") != "unavailable") {
            constexpr std::array names{"strength", "perception", "endurance", "charisma", "intelligence", "agility", "luck"};
            const auto& special = req(*stats, "special");
            for (std::size_t i = 0; i < names.size(); ++i)
                if (const auto* pair = opt(special, names[i])) out[i] = core::ActorStatValue{dbl(*pair, "base"), dbl(*pair, "current")};
        }
        s.actor_stats = out;
    }
    if (const auto* cond = opt(v, "actor_condition")) {
        core::ActorCondition c;
        c.observed = str(*cond, "observation") == "observed";
        if (c.observed) {
            if (const auto* rad = opt(*cond, "radiation_percent")) c.radiation_percent = rad->as_double();
            const auto entries = [](const json::Value& list) {
                std::vector<core::ActorConditionEntry> out;
                for (const auto& e : list.as_array()) {
                    const auto* kind = opt(e, "kind");
                    out.push_back({form(str(e, "form_id")), str(e, "origin_plugin"), str(e, "name"), kind && kind->as_string() == "chem"});
                }
                return out;
            };
            c.addictions = entries(req(*cond, "addictions"));
            c.effects = entries(req(*cond, "effects"));
            constexpr std::array limbs{"head", "torso", "left_arm", "right_arm", "left_leg", "right_leg"};
            for (const auto& limb : req(*cond, "crippled_limbs").as_array())
                for (std::size_t i = 0; i < limbs.size(); ++i)
                    if (limb.as_string() == limbs[i]) c.crippled_limbs.push_back(static_cast<core::ActorCondition::Limb>(i));
            c.truncated = boolean(*cond, "truncated");
            if (const auto* survival = opt(*cond, "survival")) {
                core::SurvivalNeeds needs;
                needs.active = boolean(*survival, "active");
                const auto tier = [&](std::string_view key) -> std::optional<std::uint8_t> {
                    const auto* value = opt(*survival, key);
                    return value ? std::optional<std::uint8_t>{static_cast<std::uint8_t>(value->as_double())} : std::nullopt;
                };
                if (needs.active) { needs.hunger = tier("hunger"); needs.thirst = tier("thirst"); needs.sleep = tier("sleep"); }
                c.survival = needs;
            }
        }
        s.actor_condition = c;
    }
    if (const auto* target = opt(v, "combat_target")) {
        pn::CombatTargetState t;
        t.observation = str(*target, "observation");
        if (const auto* actor = opt(*target, "actor")) t.actor = identity(*actor);
        t.race = str(*target, "race");
        s.combat_target = t;
    }
    if (const auto* contacts = opt(v, "combat_contacts")) {
        std::vector<pn::CombatContactState> out;
        for (const auto& c : contacts->as_array())
            out.push_back({identity(req(c, "actor")), identity(req(c, "target")), str(c, "race"), dbl(c, "distance"),
                           boolean(c, "hostile"), boolean(c, "in_combat"), str(c, "line_of_sight")});
        s.combat_contacts = out;
    }
    if (const auto* held = opt(v, "conversation_held")) s.conversation_held = held->as_bool();
    if (const auto* held = opt(v, "wait_held")) s.wait_held = held->as_bool();
    if (const auto* aware = opt(v, "enemy_awareness")) {
        pn::EnemyAwarenessState a;
        for (const auto& c : req(*aware, "current").as_array())
            a.current.push_back({identity(req(c, "actor")), str(c, "race"), dbl(c, "distance"), boolean(c, "hostile"),
                                 boolean(c, "in_combat"), str(c, "line_of_sight")});
        for (const auto& r : req(*aware, "recent").as_array())
            a.recent.push_back({identity(req(r, "actor")), str(r, "race"), str(r, "observation"), u64(r, "age_ms")});
        s.enemy_awareness = a;
    }
    return s;
}

pn::WorldState world_state(const json::Value& v) {
    pn::WorldState w{str(v, "location"), str(v, "cell"), str(v, "worldspace"), str(v, "weather"), boolean(v, "interior"),
                     u64(v, "game_time_ticks"), std::nullopt, std::nullopt, std::nullopt};
    if (const auto* scene = opt(v, "scene")) {
        core::SceneIdentity s;
        const auto& cell = req(*scene, "cell");
        s.cell_form_id = form(str(cell, "form_id"));
        s.cell_origin_plugin = str(cell, "origin_plugin");
        if (const auto* ws = opt(*scene, "worldspace")) {
            s.worldspace_form_id = form(str(*ws, "form_id"));
            s.worldspace_origin_plugin = str(*ws, "origin_plugin");
        }
        w.scene = s;
    }
    if (const auto* ref = opt(v, "location_ref")) w.location_ref = core::LocationIdentity{form(str(*ref, "form_id")), str(*ref, "origin_plugin")};
    if (const auto* anc = opt(v, "location_ancestry")) {
        core::LocationAncestry a;
        for (const auto& e : req(*anc, "chain").as_array())
            a.chain.push_back({str(e, "origin_plugin"), form(str(e, "local_form_id")), str(e, "display_name")});
        const auto end = str(*anc, "end");
        a.end = end == "root" ? core::LocationAncestryEnd::root : end == "cycle" ? core::LocationAncestryEnd::cycle
            : end == "depth_limit" ? core::LocationAncestryEnd::depth_limit : core::LocationAncestryEnd::unresolved;
        w.location_ancestry = a;
    }
    w.radstorm = opt(v, "radstorm") && boolean(v, "radstorm");
    return w;
}

pn::QuestState quest_state(const json::Value& v) {
    pn::QuestState q;
    q.form_id = str(v, "form_id"); q.origin_plugin = str(v, "origin_plugin");
    q.display_name = str(v, "display_name"); q.editor_id = str(v, "editor_id");
    q.current_stage = u64(v, "current_stage"); q.active_objectives = u64(v, "active_objectives");
    for (const auto& o : req(v, "objectives").as_array()) q.objectives.push_back(o.as_string());
    q.objectives_observation = str(v, "objectives_observation");
    if (const auto* tracked = opt(v, "tracked")) q.tracked = tracked->as_bool();
    return q;
}

std::optional<std::string> plugin_or_empty(const json::Value& v, std::string_view key) {
    auto value = str(v, key);
    if (value.empty()) return std::nullopt;
    return value;
}
pn::NearbyItemState nearby_item(const json::Value& v) {
    pn::NearbyItemState n;
    n.reference_id = str(v, "reference_id"); n.base_form_id = str(v, "base_form_id"); n.cell_form_id = str(v, "cell_form_id");
    n.reference_origin_plugin = plugin_or_empty(v, "reference_origin_plugin");
    n.base_origin_plugin = str(v, "base_origin_plugin"); n.cell_origin_plugin = str(v, "cell_origin_plugin");
    n.display_name = str(v, "display_name");
    const auto& p = req(v, "position");
    n.x = dbl(p, "x"); n.y = dbl(p, "y"); n.z = dbl(p, "z");
    n.distance = dbl(v, "distance"); n.weight = dbl(v, "weight");
    n.count = u64(v, "count"); n.form_type = u64(v, "form_type"); n.value = i64(v, "value");
    n.stealing = boolean(v, "stealing"); n.looking_at = boolean(v, "looking_at"); n.held = boolean(v, "held");
    return n;
}
pn::PointOfInterestState point_of_interest(const json::Value& v) {
    pn::PointOfInterestState n;
    n.reference_id = str(v, "reference_id"); n.base_form_id = str(v, "base_form_id"); n.cell_form_id = str(v, "cell_form_id");
    n.reference_origin_plugin = plugin_or_empty(v, "reference_origin_plugin");
    n.base_origin_plugin = str(v, "base_origin_plugin"); n.cell_origin_plugin = str(v, "cell_origin_plugin");
    n.display_name = str(v, "display_name"); n.kind = str(v, "kind");
    const auto& p = req(v, "position");
    n.x = dbl(p, "x"); n.y = dbl(p, "y"); n.z = dbl(p, "z");
    n.distance = dbl(v, "distance");
    n.locked = boolean(v, "locked"); n.looking_at = boolean(v, "looking_at");
    return n;
}

std::uint64_t serial_after(const std::string& id, std::string_view prefix) {
    if (!id.starts_with(prefix)) throw std::invalid_argument{"unexpected event id " + id};
    return std::stoull(id.substr(prefix.size()));
}

// A fixed capture instant: the encoders only ever see differences between captured times.
const core::SnapshotClock::time_point epoch{std::chrono::hours{24}};

pn::NativePlayerEvent player_event(const json::Value& v, const pn::EventContext& c, const pn::Identity& player) {
    pn::NativePlayerEvent e;
    auto& t = e.transition;
    t.serial = serial_after(str(v, "event_id"), "player:");
    const auto kind = str(v, "kind");
    t.kind = kind == "level_up" ? core::PlayerEventKind::level_up :
             kind == "combat_end" ? core::PlayerEventKind::combat_end : core::PlayerEventKind::party_changed;
    const auto sample = [&](const json::Value& s, core::SnapshotClock::time_point at) {
        return core::PlayerEventSample{core::RuntimeGeneration::from_value(c.generation),
            c.runtime_variant == "vr" ? core::RuntimeVariant::vr : core::RuntimeVariant::flat, form(player.form_id),
            player.origin_plugin, player.playthrough_id, at, u64(s, "game_time_ticks"), static_cast<std::int16_t>(u64(s, "level")),
            boolean(s, "in_combat")};
    };
    const auto after_at = epoch + std::chrono::milliseconds{u64(v, "interval_ms")};
    t.before = sample(req(v, "before"), epoch);
    t.after = sample(req(v, "after"), after_at);
    if (const auto* list = opt(v, "participants"))
        for (const auto& p : list->as_array())
            t.participants.push_back({form(str(p, "form_id")), str(p, "origin_plugin"), str(p, "playthrough_id"),
                                      u64(p, "observed_game_time_ticks"), after_at});
    for (const auto& [field, members] : {std::pair{"joined", &t.joined}, std::pair{"left", &t.left}})
        if (const auto* list = opt(v, field))
            for (const auto& m : list->as_array())
                members->push_back({form(str(m, "form_id")), str(m, "origin_plugin"), str(m, "playthrough_id"), str(m, "display_name")});
    e.age_ms = u64(v, "age_ms");
    return e;
}

pn::NativeQuestBatch quest_events(const json::Value& v) {
    pn::NativeQuestBatch b;
    b.batch_id = str(v, "batch_id");
    for (const auto& e : req(v, "events").as_array()) {
        const auto kind = str(e, "kind");
        core::QuestEvent q;
        q.kind = kind == "stage" ? core::QuestEventKind::stage : kind == "started" ? core::QuestEventKind::started : core::QuestEventKind::stopped;
        q.form_id = form(str(e, "form_id"));
        q.stage = static_cast<std::uint16_t>(u64(e, "stage"));
        q.item = static_cast<std::uint8_t>(u64(e, "item"));
        q.failed = boolean(e, "failed");
        b.events.push_back({q, str(e, "origin_plugin"), u64(e, "visibility_sequence")});
    }
    return b;
}

synth::context::ActorIdentity actor_identity(const json::Value& v) {
    return synth::context::identity_of(core::ActorSnapshot{form(str(v, "form_id")), "Actor", {}, str(v, "origin_plugin"),
                                                           str(v, "playthrough_id")});
}
pn::NativeActorBatch actor_events(const json::Value& v, const pn::EventContext& c, const pn::Identity& player) {
    auto capture = std::make_shared<synth::client::BoundActorEventScene>();
    capture->session_id = c.session_id;
    capture->native_epoch = 1;
    const core::WorldPose pose{{}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})};
    capture->scene = std::make_shared<const core::RuntimeSnapshot>(core::Game::fallout4,
        c.runtime_variant == "vr" ? core::RuntimeVariant::vr : core::RuntimeVariant::flat,
        core::RuntimeGeneration::from_value(c.generation), 1, epoch, pose, std::nullopt, std::nullopt, std::nullopt,
        core::ActorSnapshot{form(player.form_id), player.display_name.empty() ? "Player" : player.display_name, {}, player.origin_plugin,
                            player.playthrough_id},
        std::vector<core::ActorSnapshot>{}, 42);
    for (const auto& e : req(v, "events").as_array()) {
        const auto kind = str(e, "kind");
        synth::client::BoundActorEvent bound{{}, actor_identity(req(e, "actor")), std::nullopt, std::nullopt,
            str(e, "player_knowledge") == "player_equipment" ? synth::client::ActorEventKnowledge::player_equipment
                                                             : synth::client::ActorEventKnowledge::unavailable};
        auto& evidence = bound.evidence;
        evidence.kind = kind == "death" ? core::ActorEventKind::death : kind == "resurrected" ? core::ActorEventKind::resurrected
            : kind == "equipped" ? core::ActorEventKind::equipped : core::ActorEventKind::unequipped;
        evidence.actor = form(str(req(e, "actor"), "form_id"));
        if (const auto* other = opt(e, "other_form_id")) evidence.other_actor = form(other->as_string());
        if (const auto* other = opt(e, "other_actor")) bound.other = actor_identity(*other);
        if (const auto* item = opt(e, "item")) {
            bound.item = synth::client::ActorEventItem{form(str(*item, "form_id")), str(*item, "origin_plugin"), str(*item, "display_name"),
                                                       static_cast<std::uint16_t>(u64(*item, "form_type"))};
            evidence.base_object = bound.item->form_id;
        }
        if (const auto* original = opt(e, "original_reference")) evidence.original_reference = form(original->as_string());
        evidence.unique_id = static_cast<std::uint16_t>(u64(e, "unique_id"));
        evidence.observed_at = epoch - std::chrono::milliseconds{u64(e, "capture_delay_ms")};
        capture->events.push_back(std::move(bound));
    }
    return pn::NativeActorBatch{serial_after(str(v, "batch_id"), "actor:"), u64(v, "age_ms"), capture};
}

core::WitnessIdentity witness(const json::Value& v) {
    return {form(str(v, "form_id")), str(v, "origin_plugin"), str(v, "playthrough_id"), str_or(v, "display_name")};
}
pn::NativeDialogueObservation observed_dialogue(const json::Value& v) {
    pn::NativeDialogueObservation o;
    o.observation.serial = serial_after(str(v, "observation_id"), "dialogue:");
    o.observation.line.speaker = witness(req(v, "speaker"));
    const auto& info = req(v, "topic_info");
    o.observation.line.topic_info_form_id = form(str(info, "form_id"));
    o.observation.line.topic_info_plugin = str(info, "origin_plugin");
    o.observation.line.text = str(v, "text");
    if (opt(v, "topic_kind")) o.topic_kind = str(v, "topic_kind");
    const auto& w = req(v, "witnesses");
    auto& set = o.observation.witnesses;
    set.frame = u64(w, "frame");
    set.game_time_ticks = u64(w, "game_time_ticks");
    const auto& scene = req(w, "scene");
    set.scene.cell_form_id = form(str(req(scene, "cell"), "form_id"));
    set.scene.cell_origin_plugin = str(req(scene, "cell"), "origin_plugin");
    if (const auto* ws = opt(scene, "worldspace")) {
        set.scene.worldspace_form_id = form(str(*ws, "form_id"));
        set.scene.worldspace_origin_plugin = str(*ws, "origin_plugin");
    } else {
        set.interior = true;
    }
    for (const auto& actor : req(w, "actors").as_array()) set.actors.push_back(witness(actor));
    o.age_ms = u64(w, "age_ms");
    return o;
}

pn::NativeReadingEvent reading_event(const json::Value& v) {
    pn::NativeReadingEvent r;
    r.event.serial = serial_after(str(v, "event_id"), "reading:");
    const auto kind = str(v, "kind");
    for (auto k : {core::ReadingKind::book, core::ReadingKind::magazine, core::ReadingKind::holotape, core::ReadingKind::terminal})
        if (core::reading_kind_name(k) == kind) r.event.kind = k;
    r.event.title = str(v, "title");
    r.event.form_id = form(str(req(v, "source"), "form_id"));
    r.event.origin_plugin = str(req(v, "source"), "origin_plugin");
    r.event.text = str_or(v, "text");
    r.event.text_truncated = boolean(v, "text_truncated");
    r.age_ms = u64(v, "age_ms");
    return r;
}

std::vector<pn::NativeWorldEvent> world_events(const json::Value& list) {
    const auto named = [](const json::Value& v) {
        return core::WorldForm{form(str(v, "form_id")), str(v, "origin_plugin"), str(v, "display_name")};
    };
    const auto stacks = [&](const json::Value& v) {
        std::vector<core::WorldStack> result;
        for (const auto& s : v.as_array()) result.push_back({named(s), static_cast<std::uint32_t>(u64(s, "count"))});
        return result;
    };
    std::vector<pn::NativeWorldEvent> result;
    for (const auto& v : list.as_array()) {
        pn::NativeWorldEvent w;
        auto& e = w.event;
        e.serial = serial_after(str(v, "event_id"), "world:");
        const auto kind = str(v, "kind");
        for (auto k : {core::WorldEventKind::crime_witnessed, core::WorldEventKind::fast_travel, core::WorldEventKind::furniture_used,
                       core::WorldEventKind::item_picked_up, core::WorldEventKind::container_exchange, core::WorldEventKind::downed,
                       core::WorldEventKind::mod_event, core::WorldEventKind::lock_picked, core::WorldEventKind::terminal_hacked,
                       core::WorldEventKind::items_crafted, core::WorldEventKind::location_cleared,
                       core::WorldEventKind::settlement_built, core::WorldEventKind::items_harvested,
                       core::WorldEventKind::player_addicted,
                       core::WorldEventKind::object_activated, core::WorldEventKind::player_perk_gained,
                       core::WorldEventKind::player_illness, core::WorldEventKind::player_magazine_read,
                       core::WorldEventKind::player_speech_challenge, core::WorldEventKind::location_discovered,
                       core::WorldEventKind::weather_radstorm_started, core::WorldEventKind::weather_radstorm_ended})
            if (core::world_event_kind_name(k) == kind) e.kind = k;
        if (const auto* a = opt(v, "actor")) e.actor = named(*a);
        if (const auto* o = opt(v, "object")) e.object = named(*o);
        if (opt(v, "count")) e.count = static_cast<std::uint32_t>(u64(v, "count"));
        if (opt(v, "rank")) e.rank = static_cast<std::uint32_t>(u64(v, "rank"));
        if (opt(v, "outcome"))
            e.outcome = str(v, "outcome") == "succeeded" ? core::WorldSpeechOutcome::succeeded : core::WorldSpeechOutcome::failed;
        if (const auto* g = opt(v, "given")) e.given = stacks(*g);
        if (const auto* t = opt(v, "taken")) e.taken = stacks(*t);
        if (const auto* i = opt(v, "items")) e.items = stacks(*i);
        if (opt(v, "truncated")) e.truncated = boolean(v, "truncated");
        if (const auto* crime = opt(v, "crime"))
            for (auto k : {core::WorldCrimeKind::murder, core::WorldCrimeKind::assault, core::WorldCrimeKind::theft, core::WorldCrimeKind::pickpocket})
                if (core::world_crime_name(k) == crime->as_string()) e.crime = k;
        if (const auto* list_of = opt(v, "witnesses")) for (const auto& x : list_of->as_array()) e.witnesses.push_back(named(x));
        if (opt(v, "game_hours")) e.game_hours = dbl(v, "game_hours");
        if (e.kind == core::WorldEventKind::mod_event) {
            e.source = str(v, "source");
            e.name = str(v, "name");
            e.text = str(v, "text");
        }
        e.destination = str_or(v, "destination");
        w.age_ms = u64(v, "age_ms");
        result.push_back(std::move(w));
    }
    return result;
}

std::string encode_context(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    const auto player = identity(req(p, "player"));
    std::optional<pn::Identity> target;
    if (const auto* t = opt(p, "target")) target = identity(*t);
    std::vector<pn::ActorState> states;
    if (const auto* list = opt(p, "actor_states")) for (const auto& s : list->as_array()) states.push_back(actor_state(s));
    std::optional<pn::WorldState> world;
    if (const auto* w = opt(p, "world")) world = world_state(*w);
    std::vector<pn::QuestState> quests;
    for (const auto& q : req(p, "active_quests").as_array()) quests.push_back(quest_state(q));
    std::vector<pn::NearbyItemState> items;
    for (const auto& i : req(p, "nearby_items").as_array()) items.push_back(nearby_item(i));
    std::vector<pn::PointOfInterestState> pois;
    for (const auto& i : req(p, "points_of_interest").as_array()) pois.push_back(point_of_interest(i));
    std::optional<core::SavedContext> loaded;
    if (const auto* l = opt(p, "loaded_context"))
        loaded = core::SavedContext{str(*l, "playthrough_id"), str(*l, "session_id"), u64(*l, "generation"), u64(*l, "context_sequence")};
    std::optional<pn::NativeQuestBatch> quest_batch;
    if (const auto* q = opt(p, "quest_events")) quest_batch = quest_events(*q);
    std::optional<pn::NativePlayerEvent> player_evt;
    if (const auto* e = opt(p, "player_event")) player_evt = player_event(*e, c, player);
    std::optional<pn::NativeActorBatch> actor_batch;
    if (const auto* e = opt(p, "actor_events")) actor_batch = actor_events(*e, c, player);
    std::optional<pn::NativeDialogueObservation> dialogue;
    if (const auto* d = opt(p, "observed_dialogue")) dialogue = observed_dialogue(*d);
    std::optional<pn::NativeReadingEvent> reading;
    if (const auto* r = opt(p, "reading_event")) reading = reading_event(*r);
    std::vector<pn::NativeWorldEvent> world_list;
    if (const auto* w = opt(p, "world_events")) world_list = world_events(*w);
    std::optional<pn::Settlements> settlements;
    if (const auto* s = opt(p, "settlements")) {
        const auto place = [](const json::Value& v) {
            const auto& ref = req(v, "location_ref");
            return pn::SettlementRef{str(v, "name"), str(ref, "form_id"), str(ref, "origin_plugin")};
        };
        settlements.emplace();
        for (const auto& owned : req(*s, "owned").as_array()) settlements->owned.push_back(place(owned));
        if (const auto* here = opt(*s, "current"))
            settlements->current = pn::SettlementRatings{place(*here), static_cast<std::uint32_t>(u64(*here, "population")),
                static_cast<std::uint32_t>(u64(*here, "happiness")), static_cast<std::uint32_t>(u64(*here, "food")),
                static_cast<std::uint32_t>(u64(*here, "water")), static_cast<std::uint32_t>(u64(*here, "defense")),
                static_cast<std::uint32_t>(u64(*here, "beds"))};
    }
    std::optional<pn::MerchantStock> merchant_stock;
    if (const auto* ms = opt(p, "merchant_stock")) {
        merchant_stock.emplace();
        merchant_stock->actor = identity(req(*ms, "actor"));
        merchant_stock->caps = static_cast<std::uint32_t>(u64(*ms, "caps"));
        merchant_stock->observation = str(*ms, "observation");
        for (const auto& item : req(*ms, "items").as_array()) {
            merchant_stock->items.push_back(pn::MerchantStockItem{
                str(item, "form_id"), str(item, "origin_plugin"), str(item, "display_name"),
                static_cast<std::uint16_t>(u64(item, "form_type")),
                static_cast<std::uint32_t>(u64(item, "count")),
                static_cast<std::uint32_t>(u64(item, "value"))});
        }
    }
    std::vector<core::FactionStanding> standalone_standing;
    if (const auto* ps = opt(p, "player_standing")) {
        for (const auto& row : req(*ps, "factions").as_array()) {
            const auto name = str(row, "faction");
            core::FactionStanding entry{};
            if (name == "brotherhood_of_steel") entry.faction = core::StandingFaction::brotherhood_of_steel;
            else if (name == "institute") entry.faction = core::StandingFaction::institute;
            else if (name == "railroad") entry.faction = core::StandingFaction::railroad;
            else if (name == "minutemen") entry.faction = core::StandingFaction::minutemen;
            else throw std::invalid_argument{"unknown standing faction " + name};
            if (const auto* member = opt(row, "member")) entry.member = member->as_bool();
            if (const auto* rank = opt(row, "rank")) entry.rank = static_cast<std::uint8_t>(u64(*rank));
            entry.hostile = boolean(row, "hostile");
            standalone_standing.push_back(entry);
        }
    }
    std::optional<pn::PowerArmorDetail> power_armor_detail;
    if (const auto* pa = opt(p, "power_armor_detail")) {
        power_armor_detail.emplace();
        power_armor_detail->observation = str(*pa, "observation");
        if (const auto* model = opt(*pa, "suit_model")) power_armor_detail->suit_model = model->as_string();
        if (const auto* paint = opt(*pa, "paint")) power_armor_detail->paint = paint->as_string();
        if (const auto* pct = opt(*pa, "fusion_core_percent"))
            power_armor_detail->fusion_core_percent = static_cast<std::uint8_t>(u64(*pa, "fusion_core_percent"));
        if (const auto* carried = opt(*pa, "fusion_cores_carried"))
            power_armor_detail->fusion_cores_carried = static_cast<std::uint16_t>(u64(*pa, "fusion_cores_carried"));
        power_armor_detail->equipped_pieces = static_cast<std::uint8_t>(u64(*pa, "equipped_pieces"));
        for (const auto& s : req(*pa, "broken_pieces").as_array()) power_armor_detail->broken_pieces.push_back(s.as_string());
        for (const auto& s : req(*pa, "damaged_pieces").as_array()) power_armor_detail->damaged_pieces.push_back(s.as_string());
    }
    std::optional<pn::PlayerStats> player_stats;
    if (const auto* ps = opt(p, "player_stats")) {
        player_stats.emplace();
        player_stats->observation = str(*ps, "observation");
        const auto& counters = req(*ps, "counters");
        for (const auto& [k, v] : counters.as_object()) {
            (void)v;
            const auto raw = u64(counters, k);
            if (raw > core::PlayerStatsLimits::max_counter_value)
                throw std::invalid_argument{"player_stats counter out of range"};
            player_stats->counters.emplace_back(k, static_cast<std::uint32_t>(raw));
        }
    }
    return pn::encode_context(c, str(p, "playthrough_id"), u64(p, "snapshot_sequence"), player, target, identities(req(p, "audience")),
        states, world, quests, items, pois, loaded, str_or(p, "active_quests_observation"), str_or(p, "nearby_items_observation"),
        str_or(p, "points_of_interest_observation"), str_or(p, "audience_observation"), quest_batch, player_evt, actor_batch, dialogue,
        reading, world_list, std::nullopt, {}, std::nullopt, settlements, merchant_stock, standalone_standing,
        power_armor_detail, player_stats);
}

// ---------------------------------------------------------------------------------------------------------------
// Other event payloads.
pn::ControlSelection control_selection(const json::Value& p) {
    pn::ControlSelection s;
    if (const auto* control = opt(p, "control")) {
        s.mode = str(*control, "mode");
        s.model_slot = u64(*control, "model_slot");
    }
    if (const auto* intent = opt(p, "audience_intent"); intent && intent->as_string() == "everyone") {
        s.audience = pn::AudienceIntent::everyone;
        s.audience_reset_epoch = u64(p, "audience_reset_epoch");
    }
    return s;
}

pn::ActionInventoryObservation action_inventory(const json::Value& v) {
    pn::ActionInventoryObservation o;
    o.actor = identity(req(v, "actor"));
    for (const auto& i : req(v, "items").as_array())
        o.items.push_back({str(i, "form_id"), str(i, "origin_plugin"), str(i, "display_name"), u64(i, "count"), u64(i, "form_type"),
                           i64(i, "value"), dbl(i, "weight"), boolean(i, "equipped")});
    o.observation = str(v, "observation");
    return o;
}
std::string encode_action_result(const json::Value& f, const pn::EventContext& c) {
    const auto& r = req(req(f, "payload"), "result");
    pn::ActionResultEvent e{c.session_id, c.request_id, c.turn_id, c.runtime_variant, c.client_version, c.runtime_version, c.generation,
                            c.capabilities, str(r, "action_id"), str(r, "idempotency_key"), str(r, "status"), str(r, "detail"),
                            c.protocol_version, c.context_sequence, std::nullopt, std::nullopt};
    if (const auto* recipient = opt(r, "recipient_inventory"))
        e.transfer = pn::ActionTransferObservation{action_inventory(req(r, "inventory")), action_inventory(*recipient)};
    else if (const auto* inv = opt(r, "inventory"))
        e.inventory = action_inventory(*inv);
    if (const auto* receipt = opt(r, "receipt")) e.receipt = pn::ActionReceipt{str(*receipt, "outcome"), str_or(*receipt, "reason")};
    e.confirm = str(r, "schema") == "synth.action.confirm-result.v2";
    return pn::encode_action_result(e);
}

core::PluginForm plugin_form(const json::Value& v) { return {str(v, "origin_plugin"), form(str(v, "local_form_id"))}; }
std::string encode_location_catalog(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    pn::LocationCatalogRequest r;
    r.mode = str(p, "mode") == "batch" ? pn::LocationCatalogMode::batch : pn::LocationCatalogMode::upsert;
    r.playthrough_id = str(p, "playthrough_id");
    if (r.mode == pn::LocationCatalogMode::batch) {
        r.export_id = str(p, "export_id");
        r.sequence = u64(p, "sequence");
        r.final = boolean(p, "final");
    }
    for (const auto& l : req(p, "locations").as_array()) {
        core::CatalogLocation loc;
        loc.ref = plugin_form(req(l, "ref"));
        loc.name = str(l, "name");
        loc.editor_id = str_or(l, "editor_id");
        if (const auto* parent = opt(l, "parent_ref")) loc.parent = plugin_form(*parent);
        for (const auto& k : req(l, "keywords").as_array()) loc.keywords.push_back(k.as_string());
        if (const auto* cleared = opt(l, "cleared")) loc.cleared = cleared->as_bool();
        if (const auto* discovered = opt(l, "discovered")) loc.discovered = discovered->as_bool();
        for (const auto& m : req(l, "markers").as_array()) {
            core::CatalogMarker marker;
            for (auto t : {core::CatalogMarkerType::location_center, core::CatalogMarkerType::inside_entrance,
                           core::CatalogMarkerType::outside_entrance, core::CatalogMarkerType::boss_treasure,
                           core::CatalogMarkerType::map_marker, core::CatalogMarkerType::world_marker, core::CatalogMarkerType::workshop})
                if (str(m, "type") == core::catalog_marker_name(t)) marker.type = t;
            marker.ref = plugin_form(req(m, "ref"));
            if (const auto* cell = opt(m, "cell_ref")) marker.cell = plugin_form(*cell);
            marker.interior = boolean(m, "interior");
            if (const auto* ws = opt(m, "worldspace")) {
                core::CatalogWorldspace w;
                w.ref = plugin_form(req(*ws, "ref"));
                w.editor_id = str_or(*ws, "editor_id");
                w.name = str_or(*ws, "name");
                if (const auto* parent = opt(*ws, "parent_ref")) w.parent = plugin_form(*parent);
                w.uses_parent_map = boolean(*ws, "uses_parent_map");
                marker.worldspace = w;
            }
            const auto& pos = req(m, "position");
            marker.position = {dbl(pos, "x"), dbl(pos, "y"), dbl(pos, "z")};
            marker.disabled = boolean(m, "disabled");
            loc.markers.push_back(std::move(marker));
        }
        r.locations.push_back(std::move(loc));
    }
    return pn::encode_location_catalog(c, r);
}

pn::NarratorObjectRef narrator_object(const json::Value& v) { return pn::narrator_object(v); }

std::string encode_narrator_command(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    const auto action = str(p, "action");
    const auto kind = action == "state" ? pn::NarratorAction::state : action == "select" ? pn::NarratorAction::select
        : action == "transcript" ? pn::NarratorAction::transcript : action == "bind_object" ? pn::NarratorAction::bind_object
        : action == "retire" ? pn::NarratorAction::retire : action == "accept_offer" ? pn::NarratorAction::accept_offer
        : action == "decline_offer" ? pn::NarratorAction::decline_offer : action == "read" ? pn::NarratorAction::read
        : pn::NarratorAction::cancel;
    std::optional<pn::NarratorObjectRef> object;
    if (const auto* o = opt(p, "object")) object = narrator_object(*o);
    return pn::encode_narrator_command(c, kind, str_or(p, "definition_id"), str_or(p, "cursor"), object,
                                       opt(p, "offer_id") ? u64(p, "offer_id") : 0, str_or(p, "op"));
}
std::string encode_narrator_turn(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    const auto kind = str(p, "kind");
    pn::NarratorTurn t;
    t.kind = kind == "typed" ? pn::NarratorTurnKind::typed : kind == "voice" ? pn::NarratorTurnKind::voice
        : kind == "trigger" ? pn::NarratorTurnKind::trigger : pn::NarratorTurnKind::scene;
    t.definition_id = str(p, "definition_id");
    t.state_id = u64(p, "state_id");
    t.text = str_or(p, "text");
    if (const auto* m = opt(p, "media")) t.media = media(*m);
    if (const auto* o = opt(p, "object")) t.object = narrator_object(*o);
    t.object_name = str_or(p, "object_name");
    t.addressed = opt(p, "addressed") && boolean(p, "addressed");
    t.group = opt(p, "group") && boolean(p, "group");
    t.speaker_choice = opt(p, "speaker_choice") && boolean(p, "speaker_choice");
    if (const auto* cue = opt(p, "trigger"))
        t.trigger = pn::NarratorTrigger{str(*cue, "kind"), str_or(*cue, "title"), str_or(*cue, "text"), opt(*cue, "hours") ? dbl(*cue, "hours") : 0.0};
    return pn::encode_narrator_turn(c, t);
}
std::string encode_narrator_receipt(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    const auto outcome = str(p, "outcome");
    pn::NarratorReceipt r{str(p, "narrator_request_id"), {str(p, "definition_id"), u64(p, "revision_id"), {}}, u64(p, "parent_state_id"),
        outcome == "audio_completed" ? pn::NarratorReceiptOutcome::audio_completed
        : outcome == "interrupted" ? pn::NarratorReceiptOutcome::interrupted : pn::NarratorReceiptOutcome::failed};
    return pn::encode_narrator_receipt(c, r);
}

std::string encode_speech_receipt(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    const auto outcome = str(p, "outcome");
    pn::SpeechReceipt r{str(p, "dialogue_request_id"), str(p, "line_id"), identity(req(p, "character")), pn::SpeechReceiptOutcome::failed};
    if (outcome == "audio_completed") r.outcome = pn::SpeechReceiptOutcome::audio_completed;
    else if (outcome == "text_presented") r.outcome = pn::SpeechReceiptOutcome::text_presented;
    else if (outcome == "interrupted") r.outcome = pn::SpeechReceiptOutcome::interrupted;
    else if (outcome == "skipped") r.outcome = pn::SpeechReceiptOutcome::skipped;
    return pn::encode_speech_receipt(c, r);
}

// The progress event names only the task id and revision; the rest of the descriptor is any valid task.
std::string encode_social_task_progress(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    rt::SocialTaskCommand command;
    command.task.task_id = str(p, "task_id");
    command.task.revision = u64(p, "expected_revision");
    command.task.performer = {0x0001CA7D, "Fallout4.esm", "save-001"};
    command.task.recipient = {0x0001CA7E, "Fallout4.esm", "save-001"};
    command.task.topic = "the water pump";
    command.task.when = "now";
    command.task.status = "ready";
    command.execution_id = str(p, "execution_id");
    const auto phase = str(p, "phase");
    command.kind = phase == "started" ? rt::SocialTaskCommandKind::claim : phase == "arrived" ? rt::SocialTaskCommandKind::arrived
        : phase == "spoken" ? rt::SocialTaskCommandKind::spoken : phase == "failed" ? rt::SocialTaskCommandKind::failed
        : rt::SocialTaskCommandKind::cancelled;
    if (const auto* proof = opt(p, "proof")) {
        command.proof_request_id = str(*proof, "request_id");
        command.proof_line_id = str(*proof, "line_id");
    }
    return pn::encode_social_task_progress(c, command);
}

std::string encode_trigger(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    const auto ou64 = [&](std::string_view key) -> std::optional<std::uint64_t> {
        if (const auto* v = opt(p, key)) return u64(*v);
        return std::nullopt;
    };
    const auto ostr = [&](std::string_view key) -> std::optional<std::string> {
        if (const auto* v = opt(p, key)) return v->as_string();
        return std::nullopt;
    };
    std::optional<std::uint64_t> player_serial;
    if (const auto* id = opt(p, "event_id"))
        player_serial = serial_after(id->as_string(), str(p, "kind") == "world_reaction" ? "world:"
                                                      : str(p, "kind") == "overheard_reaction" ? "dialogue:" : "player:");
    std::optional<pn::RechatParent> parent;
    if (const auto* r = opt(p, "reply_to_request_id")) parent = pn::RechatParent{r->as_string(), str(p, "reply_to_line_id"), ou64("scene_context_sequence")};
    std::vector<pn::Identity> candidates;
    if (const auto* list = opt(p, "candidates")) candidates = identities(*list);
    return pn::encode_trigger(c, str(p, "kind"), identity(req(p, "actor")), ou64("game_time_ticks"), ostr("instruction"), ostr("text"),
                              ostr("capture_id"), ou64("previous_context_sequence"), player_serial, parent, candidates, ostr("performer_role"));
}

std::string encode_diary(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    const auto reason = str(p, "reason");
    return pn::encode_diary_request(c, pn::DiaryRequest{identities(req(p, "actors")), boolean(p, "include_player"), boolean(p, "include_narrator"),
        reason == "sleep" ? pn::DiaryReason::sleep : reason == "wait" ? pn::DiaryReason::wait : pn::DiaryReason::manual});
}

std::string encode_cancel(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    if (str_or(p, "scope") == "conversation") {
        const auto reason = str(p, "reason");
        const auto r = reason == "dialogue_closed" ? pn::ConversationCancelReason::dialogue_closed
            : reason == "conversation_reset" ? pn::ConversationCancelReason::conversation_reset
            : reason == "superseded" ? pn::ConversationCancelReason::superseded : pn::ConversationCancelReason::player_cancel;
        auto unbound = c;
        unbound.conversation_id.clear();
        return pn::encode_conversation_cancel(unbound, str(p, "conversation_id"), r);
    }
    return pn::encode_cancel(c, str(p, "cancel_request_id"));
}

std::string encode_init(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    std::vector<pn::LoadedPlugin> plugins;
    if (const auto* list = opt(p, "plugins"))
        for (const auto& i : list->as_array())
            plugins.push_back({str(i, "plugin_name"), str(i, "formid_prefix"), boolean(i, "is_light"),
                               static_cast<std::uint16_t>(u64(i, "compile_index")), static_cast<std::uint16_t>(u64(i, "small_file_compile_index")),
                               static_cast<std::uint16_t>(u64(i, "partial_index"))});
    std::vector<pn::PluginActionDeclaration> actions;
    if (const auto* list = opt(p, "plugin_actions"))
        for (const auto& item : list->as_array()) {
            pn::PluginActionDeclaration action{str(item, "id"), str(item, "description"), std::nullopt};
            if (const auto* argument = opt(item, "argument")) action.argument = argument->as_string();
            actions.push_back(std::move(action));
        }
    const auto* hmd = opt(p, "hmd_pose_fresh");
    return pn::encode_init(c, str(p, "locale"), hmd && hmd->as_bool(), plugins, actions);
}

std::string encode_visual(const json::Value& f) {
    pn::EventContext c;
    c.session_id = str(f, "session_id"); c.request_id = str(f, "request_id"); c.turn_id = str(f, "turn_id");
    c.runtime_variant = str(f, "runtime_variant"); c.generation = u64(f, "generation");
    c.protocol_version = u64(f, "protocol_version");
    if (const auto* seq = opt(f, "context_sequence")) c.context_sequence = u64(*seq);
    const auto& w = req(f, "world");
    pn::WorldState world{str(w, "location"), "", str(w, "worldspace"), str(w, "weather"), boolean(w, "interior"), u64(w, "game_time_ticks"),
                         std::nullopt, std::nullopt, std::nullopt};
    std::optional<pn::Identity> subject;
    if (const auto* s = opt(f, "subject")) subject = identity(*s);
    return pn::encode_visual_capture(c, str(f, "capture_id"), str(f, "interaction_mode"), str(f, "perspective"), media(req(f, "media")),
                                     world, subject, identities(req(f, "nearby_actors")),
                                     opt(f, "action_id") ? str(f, "action_id") : std::string{},
                                     opt(f, "only_if_missing") && boolean(f, "only_if_missing"));
}

// Runtime actors (P04): plugin-local references, ids and registrations rebuilt from the fixture's own values.
synth::core::PlaythroughUuid runtime_id(const json::Value& v, std::string_view key) {
    const auto id = synth::core::parse_runtime_actor_id(str(v, key));
    if (!id) throw std::invalid_argument{"runtime actor id"};
    return *id;
}
std::optional<synth::core::PluginLocal> plugin_local(const json::Value& v, std::string_view key) {
    const auto* ref = opt(v, key);
    if (!ref) return std::nullopt;
    return synth::core::PluginLocal{str(*ref, "plugin"), static_cast<std::uint32_t>(std::stoul(str(*ref, "local_id"), nullptr, 16))};
}
synth::core::RuntimeActorRegistration runtime_registration(const json::Value& a) {
    synth::core::RuntimeActorRegistration r;
    r.id = runtime_id(a, "runtime_actor_id");
    auto& d = r.details;
    d.form_id = form(str(a, "form_id")); d.name = str(a, "name");
    if (const auto* sex = opt(a, "sex")) d.sex = sex->as_string();  // absent: the struct default, "unknown"
    d.race = plugin_local(a, "race"); d.base = plugin_local(a, "base"); d.template_root = plugin_local(a, "template");
    if (const auto* fp = opt(a, "fingerprint")) {
        const auto& hex = fp->as_string();
        if (hex.size() != 64) throw std::invalid_argument{"fingerprint"};
        std::array<std::uint8_t, 32> bytes{};
        for (std::size_t i = 0; i < bytes.size(); ++i) bytes[i] = static_cast<std::uint8_t>(std::stoul(hex.substr(i * 2, 2), nullptr, 16));
        d.fingerprint = bytes;
    }
    if (const auto* hint = opt(a, "claim_hint")) r.claim_hint = form(str(*hint, "last_form_id"));
    const auto& spawn = req(a, "spawn");
    d.spawn_kind = str(spawn, "kind");
    d.cell = plugin_local(spawn, "cell"); d.worldspace = plugin_local(spawn, "worldspace"); d.location = plugin_local(spawn, "location");
    if (opt(a, "gamets")) d.gamets = u64(a, "gamets");  // absent: 0, which the encoder still sends
    return r;
}
std::string encode_runtime_actor_register(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    std::vector<synth::core::RuntimeActorRegistration> registrations;
    if (const auto* one = opt(p, "actor")) registrations.push_back(runtime_registration(*one));
    else for (const auto& a : req(p, "actors").as_array()) registrations.push_back(runtime_registration(a));
    return pn::encode_runtime_actor_register(c, str(p, "playthrough_id"), registrations);
}
std::string encode_runtime_actor_retire(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    return pn::encode_runtime_actor_retire(c, str(p, "playthrough_id"),
                                           synth::core::RuntimeActorRetirement{runtime_id(p, "runtime_actor_id"), str(p, "reason")});
}
std::string encode_runtime_actor_sync(const json::Value& f, const pn::EventContext& c) {
    const auto& p = req(f, "payload");
    std::vector<std::pair<synth::core::PlaythroughUuid, std::uint32_t>> actors;
    for (const auto& a : req(p, "actors").as_array()) actors.emplace_back(runtime_id(a, "runtime_actor_id"), form(str(a, "form_id")));
    return pn::encode_runtime_actor_sync(c, str(p, "playthrough_id"), actors);
}

using Encoder = std::function<std::string(const json::Value&, const pn::EventContext&)>;
const std::map<std::string, Encoder>& encoders() {
    static const std::map<std::string, Encoder> table{
        {"init", encode_init},
        {"context", encode_context},
        {"input_text", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             const auto* intent = opt(p, "intent");
             const auto* role = opt(p, "performer_role");
             return pn::encode_input_text(c, str(p, "text"), control_selection(p),
                                          intent && intent->as_string() == "conversation" ? pn::TextIntent::conversation : pn::TextIntent::unmarked,
                                          false, nullptr,
                                          role ? std::optional<std::string>{role->as_string()} : std::nullopt);
         }},
        {"input_audio", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             const auto* candidates = opt(p, "name_candidates");
             const auto* role = opt(p, "performer_role");
             return pn::encode_input_audio(c, media(req(p, "media")), control_selection(p),
                                           candidates ? identities(*candidates) : std::vector<pn::Identity>{},
                                           role ? std::optional<std::string>{role->as_string()} : std::nullopt);
         }},
        {"control", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             return pn::encode_control(c, str(p, "setting"), str(p, "value"));
         }},
        {"activate", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             return pn::encode_activate(c, identity(req(p, "actor")), str(p, "source"));
         }},
        {"trigger", encode_trigger},
        {"profile_refresh", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             const auto* requested = opt(p, "requested");
             return pn::encode_profile_refresh(c, identities(req(p, "actors")), boolean(p, "include_narrator"),
                                               requested && requested->as_bool());
         }},
        {"diary_request", encode_diary},
        {"cancel", encode_cancel},
        {"halt", [](const json::Value&, const pn::EventContext& c) { return pn::encode_halt(c); }},
        {"action_result", encode_action_result},
        {"speech_receipt", encode_speech_receipt},
        {"location_catalog", encode_location_catalog},
        {"runtime_actor_register", encode_runtime_actor_register},
        {"runtime_actor_retire", encode_runtime_actor_retire},
        {"runtime_actor_sync", encode_runtime_actor_sync},
        {"save_created", [](const json::Value& f, const pn::EventContext& c) {
             return pn::encode_save_created(c, str(req(f, "payload"), "playthrough_id"));
         }},
        {"save_rollback", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             const auto* through = opt(p, "through");
             return pn::encode_save_rollback(c, str(p, "playthrough_id"), str(p, "decision"), through ? u64(*through) : 0);
         }},
        {"narrator_command", encode_narrator_command},
        {"narrator_turn", encode_narrator_turn},
        {"narrator_receipt", encode_narrator_receipt},
        {"social_task_progress", encode_social_task_progress},
        {"note_read", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             return pn::encode_note_read(c, {form(str(req(p, "book"), "form_id")), str(p, "body")});
         }},
        {"note_share", [](const json::Value& f, const pn::EventContext& c) { return pn::encode_note_share(c, str(req(f, "payload"), "mode")); }},
        {"npc_hypnosis", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             std::optional<pn::NpcHypnosisUndo> undo;
             if (const auto* u = opt(p, "undo")) undo = pn::NpcHypnosisUndo{u64(*u, "revision_id"), u64(*u, "expected_revision")};
             return pn::encode_npc_hypnosis(c, identity(req(p, "actor")), str_or(p, "instruction"), undo);
         }},
        {"npc_add", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             if (str(p, "action") == "list") return pn::encode_npc_add_list(c, str(p, "playthrough_id"));
             const auto* priv = opt(p, "private");
             return pn::encode_npc_add_register(c, str(p, "playthrough_id"), identity(req(p, "actor")),
                                                pn::narrator_object(req(p, "binding")), str_or(p, "bio"),
                                                priv != nullptr && priv->as_bool(), str_or(p, "voice_id"));
         }},
        {"place_name", [](const json::Value& f, const pn::EventContext& c) {
             const auto& p = req(f, "payload");
             if (p.find("action") != nullptr) return pn::encode_place_action(c, p.as_object());
             return pn::encode_place_name(c, str(p, "name"), str_or(p, "description"));
         }},
    };
    return table;
}

// Valid fixtures the C++ client never sends: shapes the server accepts from other senders or older clients. Each one
// is listed so a new client encoder for it (or a fixture that silently stops being encodable) is noticed.
const std::map<std::string, std::string>& not_client_emitted() {
    static const std::map<std::string, std::string> table{
        {"valid/cancel-request-extended.json", "request-scoped cancel with a reason: server-accepted, the client sends the legacy form"},
        {"valid/social-task-request.json", "social_task_request: no C++ encoder; the server derives tasks from player text"},
        {"valid/social-task-on-return.json", "social_task_request: no C++ encoder; the server derives tasks from player text"},
        {"valid/narrator-command-transcript-object.json", "transcript with a definition_id: server-accepted, the encoder refuses it"},
    };
    return table;
}

// Fixtures the encoder reproduces except for one documented difference. The difference itself is asserted, so it
// cannot grow or vanish silently, and the encoder's bytes are still pinned by the golden copy.
const std::map<std::string, std::string>& documented_deltas() {
    static const std::map<std::string, std::string> table{
        {"valid/context-location-ancestry.json", "$.payload keys -actor_states"},  // the encoder omits an empty actor_states
        {"valid/context-settlements.json", "$.payload keys -actor_states"},  // the encoder omits an empty actor_states
        {"valid/context-settlements-vr.json", "$.payload keys -actor_states"},  // the encoder omits an empty actor_states
        {"valid/context-runtime-actor.json", "$.payload.audience[1] keys -reference_kind"},  // placed actors stay untyped v1 identities
        // The client always sends sex and gamets and has no previous_name (server-side only).
        {"valid/runtime-actor-register-batch.json", "$.payload.actors[1] keys +sex +gamets -previous_name"},
        {"valid/init-private-narrator.json", "$.payload keys +hmd_pose_fresh"},     // a VR init always carries hmd_pose_fresh
        {"valid/location-catalog-batch.json", "$.payload.locations[0].markers[0].worldspace keys -parent_ref"},  // null parent omitted
        {"valid/visual-context-capture.json", "$.visual_key value"},                // the client sends an empty visual_key
    };
    return table;
}

void check_client_fixture(const std::string& rel) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures" / rel);
    const auto fixture = json::parse(bytes);
    std::string type;
    if (const auto* t = fixture.find("type")) type = t->as_string();
    else type = str(fixture, "schema");
    if (const auto skip = not_client_emitted().find(rel); skip != not_client_emitted().end()) {
        covered["(not client-emitted) " + type]++;
        return;
    }
    std::string encoded;
    try {
        if (type == "synth.visual_context.capture.v2") encoded = encode_visual(fixture);
        else {
            const auto encoder = encoders().find(type);
            if (encoder == encoders().end()) { fail(rel + ": no golden encoder for message type " + type); return; }
            encoded = encoder->second(fixture, envelope(fixture));
        }
    } catch (const std::exception& error) {
        fail(rel + ": production encoder refused the fixture inputs: " + error.what());
        return;
    }
    json::Value produced;
    try { produced = json::parse(encoded); } catch (const std::exception& error) { fail(rel + ": encoder emitted invalid JSON: " + error.what()); return; }
    const auto diff = same(produced, fixture);
    if (const auto delta = documented_deltas().find(rel); delta != documented_deltas().end()) {
        if (diff != delta->second) { fail(rel + ": documented delta '" + delta->second + "' is now '" + diff + "'"); return; }
    } else if (!diff.empty()) {
        fail(rel + ": encoded message differs from the fixture at " + diff);
        return;
    }
    pin_bytes("protocol/v2/fixtures/" + rel, bytes, encoded);
    covered[type]++;
}

// RPC frames the client writes: hello and response (ok/error). Response results come from the read handlers; the
// frame bytes around them are the codec's.
void check_rpc_frame(const std::string& rel) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures/notify" / rel);
    const auto fixture = json::parse(bytes);
    const auto type = str(fixture, "type");
    std::string encoded;
    if (type == "hello") {
        encoded = synth::transport::rpc_hello_frame({str(fixture, "session_id"), str(fixture, "token"), {}});
    } else {
        const auto id = static_cast<std::uint32_t>(u64(fixture, "id"));
        encoded = boolean(fixture, "ok") ? synth::transport::rpc_response_frame(id, synth::transport::RpcResult::success(req(fixture, "result")))
                                         : synth::transport::rpc_response_frame(id, synth::transport::RpcResult::failure(str(fixture, "error")));
    }
    if (const auto diff = same(json::parse(encoded), fixture); !diff.empty()) { fail(rel + ": rpc frame differs at " + diff); return; }
    pin_bytes("protocol/v2/fixtures/notify/" + rel, bytes, encoded);
    covered["rpc." + type]++;
}

// The Spectator policy read and acknowledgement the client posts (POST /api/v1/spectator/sync).
void check_spectator_sync(const std::string& rel) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures/notify" / rel);
    const auto fixture = json::parse(bytes);
    const auto encoded = pn::encode_spectator_sync(str(fixture, "session_id"), u64(fixture, "generation"), str(fixture, "epoch"),
        std::stoull(str(fixture, "applied_revision")));
    if (const auto diff = same(json::parse(encoded), fixture); !diff.empty()) { fail(rel + ": spectator sync differs at " + diff); return; }
    pin_bytes("protocol/v2/fixtures/notify/" + rel, bytes, encoded);
    covered["spectator.sync"]++;
}

// The acknowledgement the client posts (POST /api/v1/messages/ack).
void check_message_ack(const std::string& rel) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures/notify" / rel);
    const auto fixture = json::parse(bytes);
    std::vector<std::string> requests;
    std::vector<std::uint64_t> messages;
    if (const auto* ids = opt(fixture, "request_ids")) for (const auto& id : ids->as_array()) requests.push_back(id.as_string());
    if (const auto* ids = opt(fixture, "message_ids")) for (const auto& id : ids->as_array()) messages.push_back(u64(id));
    const auto encoded = pn::encode_message_ack(str(fixture, "session_id"), requests, messages);
    if (const auto diff = same(json::parse(encoded), fixture); !diff.empty()) { fail(rel + ": message ack differs at " + diff); return; }
    pin_bytes("protocol/v2/fixtures/notify/" + rel, bytes, encoded);
    covered["message.ack"]++;
}

// Automatic item descriptions the client posts (POST /api/v1/items/describe).
void check_item_describe(const std::string& rel) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures/notify" / rel);
    const auto fixture = json::parse(bytes);
    const auto hex = [](const std::string& text) {
        if (text.size() != 8) throw std::invalid_argument{"item form hex"};
        return static_cast<std::uint32_t>(std::stoul(text, nullptr, 16));
    };
    pn::ItemDescribeRequest request;
    request.plugin = str(fixture, "plugin");
    request.local_form_id = hex(str(fixture, "local_form_id"));
    request.runtime_form_id = hex(str(fixture, "runtime_form_id"));
    request.item.name = str(fixture, "name");
    request.item.form_type = str(fixture, "form_type");
    request.item.game_text = str_or(fixture, "game_text");
    if (opt(fixture, "value")) request.item.value = i64(fixture, "value");
    if (opt(fixture, "weight")) request.item.weight = dbl(fixture, "weight");
    if (opt(fixture, "damage")) request.item.damage = dbl(fixture, "damage");
    if (opt(fixture, "armor_rating")) request.item.armor_rating = static_cast<std::uint32_t>(u64(fixture, "armor_rating"));
    request.item.ammo = str_or(fixture, "ammo");
    if (const auto* effects = opt(fixture, "effects")) {
        for (const auto& entry : effects->as_array()) {
            core::ItemTextEffect effect;
            effect.name = str(entry, "name");
            if (opt(entry, "magnitude")) effect.magnitude = dbl(entry, "magnitude");
            if (opt(entry, "duration")) effect.duration = static_cast<std::uint32_t>(u64(entry, "duration"));
            request.item.effects.push_back(std::move(effect));
        }
    }
    const auto encoded = pn::encode_item_describe(str(fixture, "session_id"), u64(fixture, "generation"), request);
    if (const auto diff = same(json::parse(encoded), fixture); !diff.empty()) { fail(rel + ": item describe differs at " + diff); return; }
    pin_bytes("protocol/v2/fixtures/notify/" + rel, bytes, encoded);
    covered["item.describe"]++;
}

// Voice Silent Game Lines request the client posts (POST /api/v1/npc/silent-line).
void check_silent_line(const std::string& rel) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures/notify" / rel);
    const auto fixture = json::parse(bytes);
    pn::SilentLineRequest request{form(str(fixture, "form_id")), str(fixture, "origin_plugin"),
        str(fixture, "playthrough_id"), str(fixture, "text")};
    const auto encoded = pn::encode_silent_line(str(fixture, "session_id"), u64(fixture, "generation"), request);
    if (const auto diff = same(json::parse(encoded), fixture); !diff.empty()) { fail(rel + ": silent line differs at " + diff); return; }
    pin_bytes("protocol/v2/fixtures/notify/" + rel, bytes, encoded);
    covered["npc_voice.silent_line"]++;
}

// Player Menu Voice request the client posts (POST /api/v1/player/menu-voice).
void check_player_menu_voice(const std::string& rel) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures/notify" / rel);
    const auto fixture = json::parse(bytes);
    pn::PlayerMenuVoiceRequest request;
    request.probe = str(fixture, "kind") == "probe";
    if (!request.probe) {
        const auto text = str(fixture, "info_form_id");
        if (text.size() != 8) throw std::invalid_argument{"player menu voice info form hex"};
        request.info_form_id = static_cast<std::uint32_t>(std::stoul(text, nullptr, 16));
        request.text = str(fixture, "text");
        request.goodbye = boolean(fixture, "goodbye");
    }
    const auto encoded = pn::encode_player_menu_voice(str(fixture, "session_id"), u64(fixture, "generation"), request);
    if (const auto diff = same(json::parse(encoded), fixture); !diff.empty()) { fail(rel + ": player menu voice differs at " + diff); return; }
    pin_bytes("protocol/v2/fixtures/notify/" + rel, bytes, encoded);
    covered["player_voice.menu_line"]++;
}

// ---------------------------------------------------------------------------------------------------------------
// Decoders: a canonical description of everything the production decoder kept, pinned per fixture.
json::Value describe(const pn::Identity& v) {
    return json::Value{pn::object({{"form_id", v.form_id}, {"origin_plugin", v.origin_plugin}, {"playthrough_id", v.playthrough_id},
                                   {"display_name", v.display_name}})};
}
json::Value describe(const std::optional<pn::Media>& v) {
    if (!v) return {};
    return json::Value{pn::object({{"media_id", v->media_id}, {"content_type", v->content_type}, {"sha256", v->sha256}, {"size", v->size}})};
}
json::Value describe(const pn::Speech& v) {
    return json::Value{pn::object({{"utterance_id", v.utterance_id}, {"cache_key", v.cache_key}, {"status", v.status},
                                   {"deadline_ms", v.deadline_ms}, {"media", describe(v.media)}, {"message_id", v.message_id}})};
}
json::Value describe(const pn::NarratorRef& v) {
    return json::Value{pn::object({{"definition_id", v.definition_id}, {"revision_id", v.revision_id}, {"display_name", v.display_name}})};
}
json::Value describe_refs(const std::vector<pn::NarratorRef>& refs) {
    json::Value::Array out;
    for (const auto& r : refs) out.push_back(describe(r));
    return json::Value{std::move(out)};
}
json::Value describe(const rt::RuntimeActorIdentity& v) {
    return json::Value{pn::object({{"form_id", std::uint64_t{v.form_id}}, {"origin_plugin", v.origin_plugin}, {"playthrough_id", v.playthrough_id}})};
}
// The runtime_actor_result detail as the client's own parser reads it; null for any other status.
json::Value runtime_actor_result_value(const pn::Status& status) {
    const auto result = pn::runtime_actor_result(status);
    if (!result) return json::Value{};
    return json::Value{pn::object({{"operation", result->operation}, {"runtime_actor_id", result->runtime_actor_id},
                                   {"status", result->status}, {"reason", result->reason}, {"actor_ref", result->actor_ref}})};
}
json::Value describe(const pn::Payload& payload) {
    return std::visit([](const auto& p) -> json::Value {
        using T = std::decay_t<decltype(p)>;
        if constexpr (std::is_same_v<T, pn::Start>) {
            auto description = pn::object({{"kind", "start"}, {"server_version", p.server_version}, {"conversation_id", p.conversation_id}});
            if (p.music_performance) description.emplace_back("music_performance", true);
            return json::Value{std::move(description)};
        } else if constexpr (std::is_same_v<T, pn::Dialogue>) {
            json::Value speaker;
            if (const auto* id = std::get_if<pn::Identity>(&p.speaker)) speaker = describe(*id);
            else {
                const auto& n = std::get<pn::Narrator>(p.speaker);
                speaker = json::Value{pn::object({{"narrator_id", n.id}, {"display_name", n.display_name}})};
            }
            auto description = pn::object({{"kind", "dialogue"}, {"speaker", speaker}, {"text", p.text}, {"media", describe(p.media)},
                {"speech", p.speech ? describe(*p.speech) : json::Value{}}, {"listener", p.listener ? describe(*p.listener) : json::Value{}},
                {"native_turn", p.native_turn}, {"receipt_required", p.receipt_required}});
            // Only a player-directed Spectator line has a revision; every older golden stays as it was.
            if (p.spectator_revision) description.emplace_back("spectator_revision", *p.spectator_revision);
            // Only a line whose gesture decoded shows one; a malformed gesture is dropped and the line still delivers.
            if (p.gesture)
                description.emplace_back("gesture", json::Value{pn::object({{"cue", p.gesture->cue},
                    {"idle_form_id", std::uint64_t{p.gesture->idle_form_id}}})});
            if (p.music_song_intro) description.emplace_back("music_song_intro", true);
            if (p.music_song) description.emplace_back("music_song", true);
            if (p.expression) {
                auto expr = pn::object({{"emotion", p.expression->emotion}, {"strength", static_cast<double>(p.expression->strength)},
                    {"clear_on_end", p.expression->clear_on_end}});
                if (!p.expression->name.empty()) expr.emplace_back("name", p.expression->name);
                description.emplace_back("expression", json::Value{std::move(expr)});
            }
            if (!p.action_feedback.empty()) description.emplace_back("action_feedback", p.action_feedback);
            if (!p.action_feedback_item.empty()) description.emplace_back("action_feedback_item", p.action_feedback_item);
            return json::Value{std::move(description)};
        } else if constexpr (std::is_same_v<T, pn::Action>) {
            auto description = pn::object({{"kind", "action"}, {"action_id", p.action_id}, {"idempotency_key", p.idempotency_key},
                {"name", p.name}, {"capability", p.capability}, {"actor", describe(p.actor)},
                {"target", p.target ? describe(*p.target) : json::Value{}}, {"arguments", p.arguments}, {"deadline_ms", p.deadline_ms},
                {"reply_line_id", p.reply_line_id}});
            // Only a player-confirmed action has a box; every older golden stays as it was.
            if (p.confirmation)
                description.emplace_back("confirmation", json::Value{pn::object({{"mode", p.confirmation->mode}, {"summary", p.confirmation->summary}})});
            // Only a group companion order is marked; every older golden stays as it was.
            if (p.group) description.emplace_back("group", true);
            return json::Value{std::move(description)};
        } else if constexpr (std::is_same_v<T, pn::Status>) {
            json::Value audience, sync;
            if (p.control_audience) audience = json::Value{pn::object({{"everyone", p.control_audience->everyone}, {"reset_epoch", p.control_audience->reset_epoch}})};
            if (p.location_sync) sync = json::Value{pn::object({{"needs_sync", p.location_sync->needs_sync},
                {"reason", std::uint64_t{static_cast<unsigned>(p.location_sync->reason)}}})};
            auto description = pn::object({{"kind", "status"}, {"code", p.code}, {"detail", p.detail}, {"rechat_scene", p.rechat_scene},
                {"combat_targets", p.combat_targets}, {"ambient_npc", p.ambient_npc}, {"combat_contacts", p.combat_contacts},
                {"enemy_awareness", p.enemy_awareness}, {"social_tasks", p.social_tasks}, {"native_turn", p.native_turn},
                {"actor_stats", p.actor_stats}, {"companion_combat_comments", p.companion_combat_comments},
                {"location_ancestry", p.location_ancestry}, {"private_narrator", p.private_narrator}, {"observed_dialogue", p.observed_dialogue},
                {"control_audience", audience}, {"delivery_receipts", p.delivery_receipts}, {"narrator_object", p.narrator_object},
                {"actor_condition", p.actor_condition}, {"trade_confirmation", p.trade_confirmation}, {"reading_events", p.reading_events},
                {"conversation", p.conversation}, {"location_catalog", p.location_catalog}, {"location_sync", sync},
                {"notify_wake_port", std::uint64_t{p.notify_wake_port}}, {"rpc_game_token", p.rpc_game_token},
                {"runtime_actors", p.runtime_actors}, {"runtime_actor_result", runtime_actor_result_value(p)}});
            if (p.plugin_actions) description.emplace_back("plugin_actions", true);
            if (p.action_before_reply) description.emplace_back("action_before_reply", true);
            // Only an init that granted /place records it; every older status golden stays as it was.
            if (p.place_names) description.emplace_back("place_names", true);
            // Only an init that granted background place looks records them; every older status golden stays as it was.
            if (p.isolated_render) description.emplace_back("isolated_render", true);
            if (p.place_vision) description.emplace_back("place_vision", true);
            if (p.place_vision_known) {
                json::Value::Array keys;
                for (const auto& key : *p.place_vision_known) keys.emplace_back(key);
                description.emplace_back("place_vision_known", json::Value{std::move(keys)});
            }
            if (p.npc_vision) description.emplace_back("npc_vision", true);
            if (p.npc_vision_known) {
                json::Value::Array keys;
                for (const auto& key : *p.npc_vision_known) keys.emplace_back(key);
                description.emplace_back("npc_vision_known", json::Value{std::move(keys)});
            }
            if (p.npc_view) description.emplace_back("npc_view", true);
            if (p.spectator) description.emplace_back("spectator", json::Value{pn::object({{"epoch", p.spectator->epoch},
                {"revision", p.spectator->revision}, {"enabled", p.spectator->enabled}, {"binding", p.spectator->binding}})});
            if (p.npc_schedules) {
                json::Value::Array schedules;
                for (const auto& entry : *p.npc_schedules)
                    schedules.emplace_back(pn::object({{"schedule_id", entry.schedule_id}, {"revision", entry.revision},
                        {"actor", describe(entry.actor)}, {"sleep", entry.sleep}, {"start_minute", std::uint64_t{entry.start_minute}},
                        {"end_minute", std::uint64_t{entry.end_minute}}, {"location_form_id", entry.location_form_id},
                        {"location_origin_plugin", entry.location_origin_plugin}}));
                description.emplace_back("npc_schedules", json::Value{std::move(schedules)});
            }
            if (p.authored_quest_notices) {
                json::Value::Array notices;
                for (const auto& notice : *p.authored_quest_notices)
                    notices.emplace_back(pn::object({{"id", notice.id}, {"text", notice.text}}));
                description.emplace_back("authored_quest_notices", json::Value{std::move(notices)});
            }
            // The client checks the nested offer separately after decoding the status envelope.
            if (p.code == "save_rollback_offered") {
                const auto offer = pn::save_rollback_offer(p);
                if (!offer) throw std::invalid_argument{"invalid save rollback offer"};
                description.emplace_back("rollback_offer", json::Value{pn::object({{"events", offer->events}, {"through", offer->through}})});
            }
            // Only an init that granted player_confirm records it; every older status golden stays as it was.
            if (p.player_confirm) description.emplace_back("player_confirm", true);
            // Only an init that granted world events records it; every older status golden stays as it was.
            if (p.world_events) description.emplace_back("world_events", true);
            // Only an init that granted event comments records it; every older status golden stays as it was.
            if (p.event_comments) description.emplace_back("event_comments", true);
            // Only an init that granted readable notes records it; every older status golden stays as it was.
            if (p.readable_notes) description.emplace_back("readable_notes", true);
            // Only an init that advertised the 256-entry capability list records it; every older status golden stays as it was.
            if (p.capabilities_max) description.emplace_back("capabilities_max", std::uint64_t{p.capabilities_max});
            // Only a voice name-addressing answer records its retarget; every older status golden stays as it was.
            if (p.speech_retarget) description.emplace_back("speech_retarget", json::Value{pn::object({
                {"target", describe(p.speech_retarget->target)}, {"transcript", p.speech_retarget->transcript}})});
            if (p.music_performance) description.emplace_back("music_performance", true);
            if (p.settlements) description.emplace_back("settlements", true);
            if (p.merchant_stock) description.emplace_back("merchant_stock", true);
            if (p.power_armor_detail) description.emplace_back("power_armor_detail", true);
            if (p.player_stats) description.emplace_back("player_stats", true);
            return json::Value{std::move(description)};
        } else if constexpr (std::is_same_v<T, pn::End>) {
            return json::Value{pn::object({{"kind", "end"}, {"status", p.status}})};
        } else if constexpr (std::is_same_v<T, pn::SocialTaskOffer>) {
            const auto& t = p.task;
            json::Value location;
            if (t.location_ref) location = json::Value{pn::object({{"form_id", std::uint64_t{t.location_ref->form_id}}, {"origin_plugin", t.location_ref->origin_plugin}})};
            return json::Value{pn::object({{"kind", "social_task"}, {"task_id", t.task_id}, {"revision", t.revision},
                {"performer", describe(t.performer)}, {"recipient", describe(t.recipient)}, {"topic", t.topic}, {"when", t.when},
                {"location_name", t.location_name}, {"status", t.status}, {"location_ref", location},
                {"execution_id", t.execution_id ? json::Value{*t.execution_id} : json::Value{}}, {"performer_name", t.performer_name},
                {"recipient_name", t.recipient_name}})};
        } else if constexpr (std::is_same_v<T, pn::NarratorReply>) {
            return json::Value{pn::object({{"kind", "narrator_reply"}, {"narrator", describe(p.narrator)}, {"parent_state_id", p.parent_state_id},
                {"text", p.text}, {"speech", describe(p.speech)}})};
        } else {
            json::Value::Array transcript, objects;
            for (const auto& e : p.transcript)
                transcript.push_back(json::Value{pn::object({{"narrator", e.narrator}, {"display_name", e.display_name}, {"text", e.text}})});
            for (const auto& o : p.objects)
                objects.push_back(json::Value{pn::object({{"definition_id", o.definition_id}, {"object", pn::narrator_object_value(o.object)}})});
            auto description = pn::object({{"kind", "narrator_state"}, {"state_id", p.state_id},
                {"selected", p.selected ? describe(*p.selected) : json::Value{}}, {"definitions", describe_refs(p.definitions)},
                {"transcript", json::Value{std::move(transcript)}}, {"available", describe_refs(p.available)}, {"next_cursor", p.next_cursor},
                {"object_definitions", describe_refs(p.object_definitions)}, {"objects", json::Value{std::move(objects)}}});
            if (p.triggers_known) {
                json::Value::Array triggers;
                for (const auto& trigger : p.triggers) triggers.emplace_back(trigger);
                description.emplace_back("triggers", json::Value{std::move(triggers)});
            }
            if (!p.addressed_id.empty()) description.emplace_back("addressed_id", p.addressed_id);
            if (!p.chorus.empty()) {
                json::Value::Array chorus;
                for (const auto& member : p.chorus) chorus.emplace_back(member);
                description.emplace_back("chorus", json::Value{std::move(chorus)});
                description.emplace_back("routed_id", p.routed_id);
                description.emplace_back("via", p.via);
            }
            if (p.offer)
                description.emplace_back("offer", json::Value{pn::object({{"offer_id", p.offer->offer_id},
                    {"narrator", describe(p.offer->narrator)}})});
            return json::Value{std::move(description)};
        }
    }, payload);
}
json::Value describe(const pn::Line& line) {
    auto fields = pn::object({{"line_id", line.line_id}, {"request_id", line.request_id}, {"turn_id", line.turn_id},
        {"runtime_variant", line.runtime_variant}, {"generation", line.generation}, {"protocol_version", line.protocol_version},
        {"context_sequence", line.context_sequence}, {"payload", describe(line.payload)}});
    // Only an action.before_reply.v1 line carries it, so every other decoded golden stays unchanged.
    if (line.before_reply) fields.emplace_back("before_reply", true);
    return json::Value{std::move(fields)};
}
json::Value describe(const pn::TtsStatus& v) {
    return json::Value{pn::object({{"cache_key", v.cache_key}, {"status", v.status}, {"error_code", v.error_code}, {"media", describe(v.media)}})};
}

// One entry per line (or per file for single-document fixtures): the decoded state, or the refusal.
template <class Decode>
json::Value decode_entry(Decode&& decode) {
    try {
        return json::Value{pn::object({{"accepted", true}, {"decoded", decode()}})};
    } catch (const std::exception& error) {
        return json::Value{pn::object({{"accepted", false}, {"error", std::string{error.what()}}})};
    }
}

void pin_decoded(const std::string& rel, const json::Value& description, bool expect_valid, const std::string& kind) {
    const auto text = json::write(description) + "\n";
    const auto path = root / "tests/wire_golden/decoded" / (rel + ".decoded.json");
    // Validity follows the fixture directory: every valid entry decodes, and an invalid fixture has a refusal.
    bool any_refused = false, all_accepted = true;
    for (const auto& entry : description.as_array()) {
        const bool ok = req(entry, "accepted").as_bool();
        any_refused = any_refused || !ok;
        all_accepted = all_accepted && ok;
    }
    if (expect_valid && !all_accepted) fail(rel + ": production decoder refused a valid fixture: " + json::write(description));
    covered["decode." + kind]++;
    if (update_golden) {
        if (!fs::exists(path) || read_file(path) != text) { write_file(path, text); ++golden_written; }
        return;
    }
    if (!fs::exists(path)) { fail(rel + ": no decoded golden at " + path.generic_string()); return; }
    if (read_file(path) != text) {
        const auto expected = read_file(path);
        const auto at = first_difference(expected, text);
        fail(rel + ": decoded state changed at offset " + std::to_string(at) + "\n  golden:  " + around(expected, at) + "\n  decoded: " + around(text, at));
        return;
    }
    (void)any_refused;
    ++decoded_matched;
}

void check_response(const std::string& rel, bool valid) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures" / rel);
    json::Value::Array entries;
    std::istringstream lines{bytes};
    for (std::string line; std::getline(lines, line);) {
        if (line.empty()) continue;
        entries.push_back(decode_entry([&] { return describe(pn::decode_line(line)); }));
    }
    pin_decoded("protocol/v2/fixtures/" + rel, json::Value{std::move(entries)}, valid, "response_line");
}

void check_notify_inbound(const std::string& rel, bool valid) {
    const auto bytes = read_file(repo_root / "protocol/v2/fixtures/notify" / rel);
    std::string kind;
    json::Value entry;
    try {
        const auto doc = json::parse(bytes);
        if (const auto* schema = doc.find("schema"); schema && schema->is_string()) kind = schema->as_string();
    } catch (...) {
        kind = "unparsed";
    }
    // Frames are single compact lines on the wire; fixtures may be pretty, so decode the compact form.
    std::string compact;
    try { compact = json::write(json::parse(bytes)); } catch (...) { compact = bytes; }
    if (kind == "synth.message.v1") {
        entry = decode_entry([&] {
            const auto r = pn::decode_message_result(compact);
            return json::Value{pn::object({{"message_id", r.message_id}, {"status", r.status}, {"message_type", r.message_type},
                {"session_id", r.session_id}, {"request_id", r.request_id}, {"generation", r.generation},
                {"payload", r.payload ? describe(*r.payload) : json::Value{}}})};
        });
        kind = "message_result";
    } else if (kind == "synth.message.replay.v1") {
        entry = decode_entry([&] {
            const auto r = pn::decode_message_replay(compact);
            json::Value::Array messages;
            for (const auto& m : r.messages)
                messages.emplace_back(pn::object({{"message_id", m.message_id}, {"message_type", m.message_type},
                    {"line", describe(pn::decode_line(m.wire))}}));
            return json::Value{pn::object({{"session_id", r.session_id}, {"request_id", r.request_id},
                {"request_state", r.request_state}, {"messages", json::Value{std::move(messages)}}})};
        });
        kind = "message_replay";
    } else if (kind == "synth.spectator.state.v1") {
        entry = decode_entry([&] {
            const auto r = pn::decode_spectator_state(compact);
            return json::Value{pn::object({{"epoch", r.epoch}, {"revision", r.revision}, {"enabled", r.enabled},
                {"applied_revision", r.applied_revision ? json::Value{*r.applied_revision} : json::Value{}}})};
        });
        kind = "spectator_state";
    } else if (kind == "synth.item.describe.result.v1") {
        entry = decode_entry([&] {
            return json::Value{pn::object({{"outcome", pn::decode_item_describe_result(compact)}})};
        });
        kind = "item_describe_result";
    } else if (kind == "synth.npc_voice.silent_line.result.v1") {
        entry = decode_entry([&] {
            return json::Value{pn::object({{"outcome", pn::decode_silent_line_result(compact)}})};
        });
        kind = "npc_silent_line_result";
    } else if (kind == "synth.player_voice.menu_line.result.v1") {
        entry = decode_entry([&] {
            const auto r = pn::decode_player_menu_voice_result(compact);
            return json::Value{pn::object({{"outcome", r.outcome}, {"skip_goodbye", r.skip_goodbye}})};
        });
        kind = "player_menu_voice_result";
    } else if (kind == "synth.notify.hint.v1") {
        entry = decode_entry([&] {
            const auto hint = synth::transport::parse_notify_frame(compact);
            if (!hint) throw std::invalid_argument{"notify hint refused"};
            return json::Value{pn::object({{"kind", std::uint64_t{static_cast<unsigned>(hint->kind)}}, {"message_id", hint->message_id},
                {"topic", std::uint64_t{static_cast<unsigned>(hint->topic)}}})};
        });
        kind = "notify_hint";
    } else {
        entry = decode_entry([&] {
            const auto frame = synth::transport::parse_rpc_frame(compact);
            if (!frame) throw std::invalid_argument{"rpc frame refused"};
            if (std::holds_alternative<synth::transport::RpcHelloAck>(*frame)) return json::Value{pn::object({{"type", "hello_ack"}})};
            const auto& r = std::get<synth::transport::RpcRequest>(*frame);
            return json::Value{pn::object({{"type", "request"}, {"id", std::uint64_t{r.id}}, {"method", r.method}, {"params", r.params},
                {"deadline_ms", std::uint64_t{r.deadline_ms}}})};
        });
        kind = "rpc_server_frame";
    }
    pin_decoded("protocol/v2/fixtures/notify/" + rel, json::Value{json::Value::Array{std::move(entry)}}, valid, kind);
}

std::vector<std::string> list(const fs::path& dir, std::string_view extension) {
    std::vector<std::string> names;
    for (const auto& entry : fs::directory_iterator{dir})
        if (entry.is_regular_file() && entry.path().extension() == extension) names.push_back(entry.path().filename().string());
    std::ranges::sort(names);
    return names;
}

// Goldens with no fixture left behind them would hide a deleted contract case.
void check_orphans() {
    for (const auto* sub : {"tests/wire_golden/golden", "tests/wire_golden/decoded"}) {
        const auto dir = root / sub;
        if (!fs::exists(dir)) continue;
        for (const auto& entry : fs::recursive_directory_iterator{dir}) {
            if (!entry.is_regular_file()) continue;
            auto rel = fs::relative(entry.path(), dir).generic_string();
            if (rel.ends_with(".decoded.json")) rel.resize(rel.size() - std::string_view{".decoded.json"}.size());
            if (!fs::exists(repo_root / rel)) {
                if (update_golden) fs::remove(entry.path());
                else fail(std::string{sub} + "/" + fs::relative(entry.path(), dir).generic_string() + " has no fixture");
            }
        }
    }
}

void check_object_npc_settings_and_wake() {
    const auto make_status = [](std::string code, std::string detail) {
        pn::Status s;
        s.code = std::move(code);
        s.detail = std::move(detail);
        return s;
    };
    const std::string base_binding = R"({"ref_plugin":"Fallout4.esm","ref_id":"0x0001F2A3","base_plugin":"Fallout4.esm","base_id":"0x00059B02"})";

    // Absent talk_while_carried defaults to true.
    for (const char* code : {"object_npc_registered", "object_npc_listed"}) {
        const auto omitted = pn::object_npc_entry(make_status(code, R"({"binding":)" + base_binding + R"(,"name":"Skully"})"));
        if (!omitted || !omitted->talk_while_carried || omitted->is_private)
            fail(std::string{code} + ": omitted talk_while_carried did not default to true");

        const auto enabled = pn::object_npc_entry(make_status(code, R"({"binding":)" + base_binding + R"(,"name":"Skully","talk_while_carried":true})"));
        if (!enabled || !enabled->talk_while_carried)
            fail(std::string{code} + ": talk_while_carried=true failed");

        const auto disabled = pn::object_npc_entry(make_status(code, R"({"binding":)" + base_binding + R"(,"name":"Skully","private":true,"talk_while_carried":false})"));
        if (!disabled || disabled->talk_while_carried || !disabled->is_private)
            fail(std::string{code} + ": talk_while_carried=false failed");

        for (const char* bad : {R"("no")", "0", "1", "null", "[]"}) {
            const auto rejected = pn::object_npc_entry(make_status(code, R"({"binding":)" + base_binding + R"(,"name":"Skully","talk_while_carried":)" + bad + "}"));
            if (rejected.has_value())
                fail(std::string{code} + ": non-bool talk_while_carried=" + bad + " was accepted");
        }
    }

    // Wake topic object_npc.settings_changed decodes cleanly; extra fields are rejected.
    const auto wake = synth::transport::parse_notify_frame(
        R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"object_npc.settings_changed"})");
    if (!wake || wake->kind != synth::transport::HintKind::wake ||
        wake->topic != synth::transport::WakeTopic::object_npc_settings)
        fail("notify wake object_npc.settings_changed failed to decode");
    if (synth::transport::parse_notify_frame(
            R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"object_npc.settings_changed","extra":true})").has_value())
        fail("notify wake object_npc.settings_changed with extra key was accepted");
    covered["decode.object_npc_settings_and_wake"]++;
}

}  // namespace

int main(int argc, char** argv) {
    root = argc > 1 ? fs::path{argv[1]} : fs::current_path();
    repo_root = root / "..";
    const char* update = std::getenv("SYNTH_UPDATE_GOLDEN");
    update_golden = update && std::string_view{update} == "1";
    const auto v2 = repo_root / "protocol/v2/fixtures";
    try {
        int client_fixtures = 0;
        for (const auto& name : list(v2 / "valid", ".json")) { check_client_fixture("valid/" + name); ++client_fixtures; }
        for (const auto& name : list(v2 / "valid", ".ndjson")) check_response("valid/" + name, true);
        for (const auto& name : list(v2 / "invalid", ".ndjson")) check_response("invalid/" + name, false);
        for (const auto& name : list(v2 / "notify/valid", ".json")) {
            const auto doc = json::parse(read_file(v2 / "notify/valid" / name));
            const auto* type = doc.find("type");
            const bool client_frame = type && type->is_string() && (type->as_string() == "hello" || type->as_string() == "response");
            const auto* schema = doc.find("schema");
            if (schema && schema->is_string() && schema->as_string() == "synth.message.ack.v1") check_message_ack("valid/" + name);
            else if (schema && schema->is_string() && schema->as_string() == "synth.spectator.sync.v1") check_spectator_sync("valid/" + name);
            else if (schema && schema->is_string() && schema->as_string() == "synth.item.describe.v1") check_item_describe("valid/" + name);
            else if (schema && schema->is_string() && schema->as_string() == "synth.npc_voice.silent_line.v1") check_silent_line("valid/" + name);
            else if (schema && schema->is_string() && schema->as_string() == "synth.player_voice.menu_line.v1") check_player_menu_voice("valid/" + name);
            else if (client_frame) check_rpc_frame("valid/" + name);
            else check_notify_inbound("valid/" + name, true);
        }
        for (const auto& name : list(v2 / "notify/invalid", ".json")) {
            const auto doc_text = read_file(v2 / "notify/invalid" / name);
            std::string type, schema;
            try {
                const auto doc = json::parse(doc_text);
                if (const auto* t = doc.find("type"); t && t->is_string()) type = t->as_string();
                if (const auto* s = doc.find("schema"); s && s->is_string()) schema = s->as_string();
            } catch (...) {}
            // Invalid client-written frames have no encoder path to refuse them; the server tests own those.
            if (type == "hello" || type == "response" || schema == "synth.message.ack.v1" || schema == "synth.spectator.sync.v1" ||
                schema == "synth.item.describe.v1" || schema == "synth.npc_voice.silent_line.v1" || schema == "synth.player_voice.menu_line.v1") continue;
            check_notify_inbound("invalid/" + name, false);
        }
        check_orphans();
        check_object_npc_settings_and_wake();
        std::cout << "client fixtures: " << client_fixtures << ", byte-exact: " << byte_exact << ", golden matched: " << golden_matched
                  << ", decoded matched: " << decoded_matched << ", written: " << golden_written << '\n';
        for (const auto& [type, count] : covered) std::cout << "  " << type << ": " << count << '\n';
    } catch (const std::exception& error) {
        fail(std::string{"unexpected: "} + error.what());
    }
    if (failures) std::cerr << failures << " wire golden check(s) failed\n";
    return failures ? 1 : 0;
}
