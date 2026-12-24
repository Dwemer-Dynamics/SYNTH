// Deterministic engine-free C++23 unit tests for Background Life combat encounters & plain-stack loot (A108-5).

#include "fallout/flat/FlatBglEncounters.h"
#include "features/bgl/BglPage.h"
#include "net/game_rpc.hpp"
#include "net/game_rpc_reads.hpp"

#include <cmath>
#include <cstdio>
#include <cstdlib>
#include <iostream>
#include <map>
#include <string>
#include <vector>

namespace {

int failures = 0;

void check(bool condition, const char* expr, int line) {
    if (!condition) {
        std::cerr << "FAIL line " << line << ": " << expr << "\n";
        ++failures;
    }
}

#define CHECK(expr) check(static_cast<bool>(expr), #expr, __LINE__)

using namespace synth::bgl_encounters;
using synth::json::Value;

struct FakeActor final {
    std::uint32_t form_id{};
    std::string plugin{"Fallout4.esm"};
    std::uint32_t local_id{};
    bool eligible{true};
    bool dead{};
    int level{10};
    float current_hp{100.0F};
    float max_hp{100.0F};
    bool same_area{true};
    float distance_to_anchor{128.0F};
    int caps{50};
    std::map<std::uint32_t, ScannedItem> inventory;
};

class FakeWorld final : public WorldAdapter {
public:
    std::string playthrough{"pt-commonwealth-1"};
    std::int64_t gamets{5'000'000};
    std::map<std::uint32_t, FakeActor> actors;
    std::map<std::uint32_t, std::pair<std::string, std::uint32_t>> items;
    int kill_calls{};
    int damage_calls{};
    int transfer_calls{};
    float last_kill_damage{};
    float last_damage_delta{};
    bool sabotage_transfer{};

    void add_actor(FakeActor actor) {
        actors[actor.form_id] = std::move(actor);
    }

    void add_item(std::uint32_t form_id, std::string plugin, std::uint32_t local_id) {
        items[form_id] = {std::move(plugin), local_id};
    }

    std::optional<std::string> current_playthrough() override {
        return playthrough;
    }

    std::optional<std::int64_t> current_gamets() override {
        return gamets;
    }

    std::optional<ResolvedActor> resolve_participant(const ActorRef& ref) override {
        for (const auto& [id, actor] : actors) {
            if (actor.local_id == ref.local_id && same_plugin(actor.plugin, ref.plugin)) {
                if (!actor.eligible) return std::nullopt;
                return ResolvedActor{id, actor.dead, actor.level};
            }
        }
        return std::nullopt;
    }

    std::optional<ResolvedItem> resolve_item(const ItemRef& ref) override {
        for (const auto& [id, meta] : items) {
            if (meta.second == ref.local_id && same_plugin(meta.first, ref.plugin)) {
                return ResolvedItem{id};
            }
        }
        return std::nullopt;
    }

    bool are_nearby(std::uint32_t first, std::uint32_t second) override {
        const auto a = actors.find(first);
        const auto b = actors.find(second);
        if (a == actors.end() || b == actors.end()) return false;
        if (first == second) return true;
        return a->second.same_area && b->second.same_area &&
               std::abs(a->second.distance_to_anchor - b->second.distance_to_anchor) <= MAX_ENCOUNTER_DISTANCE;
    }

    std::optional<float> distance_between(std::uint32_t first, std::uint32_t second) override {
        if (first == second) return 0.0F;
        const auto a = actors.find(first);
        const auto b = actors.find(second);
        if (a == actors.end() || b == actors.end()) return std::nullopt;
        return std::abs(a->second.distance_to_anchor - b->second.distance_to_anchor);
    }

    std::optional<ActorHealth> read_health(std::uint32_t id) override {
        const auto found = actors.find(id);
        if (found == actors.end()) return std::nullopt;
        return ActorHealth{found->second.current_hp, found->second.max_hp};
    }

    bool is_dead(std::uint32_t id) override {
        const auto found = actors.find(id);
        return found != actors.end() && found->second.dead;
    }

    InventoryScan scan_inventory(std::uint32_t id) override {
        InventoryScan scan;
        const auto found = actors.find(id);
        if (found == actors.end()) return scan;
        scan.caps = found->second.caps;
        for (const auto& [item_id, entry] : found->second.inventory) {
            (void)item_id;
            scan.items.push_back(entry);
        }
        return scan;
    }

    void kill_actor(std::uint32_t id, float damage) override {
        ++kill_calls;
        last_kill_damage = damage;
        if (const auto found = actors.find(id); found != actors.end()) {
            found->second.current_hp = 0.0F;
            found->second.dead = true;
        }
    }

    void damage_actor(std::uint32_t id, float delta) override {
        ++damage_calls;
        last_damage_delta = delta;
        if (const auto found = actors.find(id); found != actors.end()) {
            found->second.current_hp += delta;
        }
    }

    int count_plain_item(std::uint32_t actor_id, std::uint32_t item_id) override {
        const auto a = actors.find(actor_id);
        if (a == actors.end()) return -1;
        const auto found = a->second.inventory.find(item_id);
        if (found == a->second.inventory.end() || found->second.count == 0) return 0;
        return found->second.plain_eligible ? found->second.count : -1;
    }

    void transfer_item(std::uint32_t source_id, std::uint32_t recipient_id, std::uint32_t item_id, int count) override {
        ++transfer_calls;
        if (sabotage_transfer) return;
        auto& src = actors.at(source_id).inventory.at(item_id);
        src.count -= count;
        auto& dst_inv = actors.at(recipient_id).inventory;
        if (const auto existing = dst_inv.find(item_id); existing != dst_inv.end()) {
            existing->second.count += count;
        } else {
            auto copy = src;
            copy.count = count;
            dst_inv[item_id] = std::move(copy);
        }
    }
};

std::string make_uuid(std::uint32_t seq) {
    char buf[37]{};
    std::snprintf(buf, sizeof(buf), "11111111-2222-4333-8444-%012u", seq);
    return buf;
}

Value actor_json(std::string refid) {
    return Value{Value::Object{{"plugin", "Fallout4.esm"}, {"refid", std::move(refid)}}};
}

Value item_json(std::string baseid) {
    return Value{Value::Object{{"plugin", "Fallout4.esm"}, {"baseid", std::move(baseid)}}};
}

Value observe_params(std::string session_id, std::string request_id, Value::Array actors) {
    return Value{Value::Object{
        {"playthrough_id", "pt-commonwealth-1"},
        {"session_id", std::move(session_id)},
        {"request_id", std::move(request_id)},
        {"actors", std::move(actors)},
    }};
}

Value apply_params(std::string session_id, std::string op_id, std::string obs_id,
                   std::string actor_ref, std::string other_ref, std::string outcome, bool allowed) {
    return Value{Value::Object{
        {"playthrough_id", "pt-commonwealth-1"},
        {"session_id", std::move(session_id)},
        {"operation_id", std::move(op_id)},
        {"observation_id", std::move(obs_id)},
        {"actor", actor_json(std::move(actor_ref))},
        {"other", actor_json(std::move(other_ref))},
        {"outcome", std::move(outcome)},
        {"allowed", allowed},
    }};
}

Value loot_params(std::string session_id, std::string op_id, std::string obs_id,
                  std::string source_ref, std::string recipient_ref, std::string item_id, int count, bool allowed) {
    return Value{Value::Object{
        {"playthrough_id", "pt-commonwealth-1"},
        {"session_id", std::move(session_id)},
        {"operation_id", std::move(op_id)},
        {"observation_id", std::move(obs_id)},
        {"source", actor_json(std::move(source_ref))},
        {"recipient", actor_json(std::move(recipient_ref))},
        {"item", item_json(std::move(item_id))},
        {"count", static_cast<std::uint64_t>(count)},
        {"allowed", allowed},
    }};
}

FakeWorld make_two_actor_world() {
    FakeWorld world;
    FakeActor a;
    a.form_id = 0x0001A4D7U;
    a.local_id = 0x0001A4D7U;
    a.distance_to_anchor = 0.0F;
    a.caps = 120;
    a.inventory[0x00023736U] = ScannedItem{0x00023736U, 0x00023736U, "Fallout4.esm", "Stimpak", 5, false, false, true};
    a.inventory[0x00048220U] = ScannedItem{0x00048220U, 0x00048220U, "Fallout4.esm", "Laser Musket", 1, true, false, false};

    FakeActor b;
    b.form_id = 0x0002F1FU;
    b.local_id = 0x0002F1FU;
    b.distance_to_anchor = 250.0F;
    b.caps = 40;
    b.inventory[0x00023736U] = ScannedItem{0x00023736U, 0x00023736U, "Fallout4.esm", "Stimpak", 3, false, false, true};
    b.inventory[0x0001F66AU] = ScannedItem{0x0001F66AU, 0x0001F66AU, "Fallout4.esm", "10mm Round", 20, false, false, true};
    b.inventory[0x00099999U] = ScannedItem{0x00099999U, 0x00099999U, "Fallout4.esm", "Modded Rifle", 1, false, false, false};

    world.add_actor(std::move(a));
    world.add_actor(std::move(b));
    world.add_item(0x00023736U, "Fallout4.esm", 0x00023736U);
    world.add_item(0x0001F66AU, "Fallout4.esm", 0x0001F66AU);
    world.add_item(0x00048220U, "Fallout4.esm", 0x00048220U);
    world.add_item(0x00099999U, "Fallout4.esm", 0x00099999U);
    return world;
}

void test_eligibility_math_and_plain_stack_filters() {
    // Nonlethal HP floor and never-heal semantics.
    CHECK(std::abs(nonlethal_target_health(100.0F, 100.0F, "minor_wound") - 65.0F) < 0.001F);
    CHECK(std::abs(nonlethal_target_health(100.0F, 100.0F, "serious_wound") - 35.0F) < 0.001F);
    CHECK(std::abs(nonlethal_target_health(100.0F, 100.0F, "incapacitated") - 10.0F) < 0.001F);
    // Floor at 1.0f for low max HP.
    CHECK(std::abs(nonlethal_target_health(5.0F, 5.0F, "incapacitated") - 1.0F) < 0.001F);
    // Never heal an already-wounded actor.
    CHECK(std::abs(nonlethal_target_health(20.0F, 100.0F, "minor_wound") - 20.0F) < 0.001F);
    CHECK(std::abs(nonlethal_target_health(0.5F, 5.0F, "incapacitated") - 0.5F) < 0.001F);
    CHECK(std::abs(nonlethal_target_health(80.0F, 100.0F, "unhurt") - 80.0F) < 0.001F);

    // Plain-stack loot filters.
    PlainStackTraits plain{true, false, 0x00023736U, false, false, false, false, false};
    CHECK(is_plain_lootable_stack(plain));
    { auto t = plain; t.form_id = CAPS_FORM_ID; CHECK(!is_plain_lootable_stack(t)); }
    { auto t = plain; t.is_key = true; CHECK(!is_plain_lootable_stack(t)); }
    { auto t = plain; t.is_leveled_item = true; CHECK(!is_plain_lootable_stack(t)); }
    { auto t = plain; t.playable = false; CHECK(!is_plain_lootable_stack(t)); }
    { auto t = plain; t.deleted = true; CHECK(!is_plain_lootable_stack(t)); }
    { auto t = plain; t.equipped = true; CHECK(!is_plain_lootable_stack(t)); }
    { auto t = plain; t.quest_object = true; CHECK(!is_plain_lootable_stack(t)); }
    { auto t = plain; t.has_non_count_extra = true; CHECK(!is_plain_lootable_stack(t)); }

    // Participant eligibility filters.
    ActorEligibilityTraits ok{};
    ok.has_base = true;
    ok.enrolled_in_bgl = true;
    ok.has_3d = true;
    ok.has_parent_cell = true;
    CHECK(is_eligible_participant(ok));
    { auto e = ok; e.has_base = false; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.enrolled_in_bgl = false; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.is_player = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.is_child = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.is_disabled = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.is_deleted = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.has_3d = false; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.has_parent_cell = false; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.is_in_combat = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.has_current_scene = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.is_player_teammate = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.is_commanded = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.actor_essential = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.actor_protected = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.base_essential = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.base_protected = true; CHECK(!is_eligible_participant(e)); }
    { auto e = ok; e.has_alias_instance_array = true; CHECK(!is_eligible_participant(e)); }

    // Proximity rules.
    CHECK(are_nearby_coords(true, false, 0.0F));
    CHECK(are_nearby_coords(false, true, 4096.0F));
    CHECK(!are_nearby_coords(false, true, 4096.1F));
    CHECK(!are_nearby_coords(false, false, 10.0F));

    // Local ref & UUID parsing.
    CHECK(parse_local_ref("0001A4D7") == 0x0001A4D7U);
    CHECK(parse_local_ref("0x0001A4D7") == 0x0001A4D7U);
    CHECK(!parse_local_ref("00000000").has_value());
    CHECK(!parse_local_ref("FF01A4D7").has_value());
    CHECK(!parse_local_ref("0001a4d7").has_value());
    CHECK(is_valid_uuid("11111111-2222-4333-8444-555555555555"));
    CHECK(!is_valid_uuid("11111111-2222-4333-8444-55555555555G"));
    CHECK(!is_valid_uuid("12345"));
}

void test_exact_string_observation_id_and_six_hour_expiry() {
    EncounterEngine engine;
    auto world = make_two_actor_world();
    const std::string obs_id = "00000000-0000-4000-8000-000000000001";
    const auto obs = engine.handle(
        METHOD_OBSERVE,
        observe_params("sess-1", obs_id, {actor_json("0001A4D7"), actor_json("00002F1F")}),
        world);
    CHECK(obs.ok);
    CHECK(obs.result.as_object().size() == 5);
    CHECK(obs.result.find("gamets")->as_int64() == 5'000'000);
    const auto& rows = obs.result.find("actors")->as_array();
    CHECK(rows.size() == 2);
    CHECK(rows[0].find("status")->as_string() == "observed");
    CHECK(rows[0].find("inventory")->find("caps")->as_uint64() == 120);
    CHECK(rows[0].find("equipment")->as_array().size() == 1);
    // Modded rifle on actor B is skipped and sets truncated=true.
    CHECK(rows[1].find("inventory")->find("truncated")->as_bool());

    // Wrong observation_id string must NOT match or mutate.
    const auto mismatch = engine.handle(
        METHOD_APPLY,
        apply_params("sess-1", make_uuid(10), "00000000-0000-4000-8000-000000000002",
                     "0001A4D7", "00002F1F", "minor_wound", true),
        world);
    CHECK(mismatch.ok);
    CHECK(mismatch.result.find("status")->as_string() == "failed");
    CHECK(!mismatch.result.find("mutated")->as_bool());
    CHECK(world.damage_calls == 0);

    // 1 gamet past 6 game hours (2,500,001) must expire and refuse mutation.
    world.gamets = 5'000'000 + SIX_HOURS_GAMETS + 1;
    const auto expired = engine.handle(
        METHOD_APPLY,
        apply_params("sess-1", make_uuid(11), obs_id, "0001A4D7", "00002F1F", "minor_wound", true),
        world);
    CHECK(expired.ok);
    CHECK(expired.result.find("status")->as_string() == "failed");
    CHECK(world.damage_calls == 0);

    // Clock rewind before observation timestamp must fail.
    world.gamets = 4'999'999;
    const auto rewound = engine.handle(
        METHOD_APPLY,
        apply_params("sess-1", make_uuid(12), obs_id, "0001A4D7", "00002F1F", "minor_wound", true),
        world);
    CHECK(rewound.ok);
    CHECK(rewound.result.find("status")->as_string() == "failed");
    CHECK(world.damage_calls == 0);

    // Exact 6-hour boundary (2,500,000 gamets) succeeds and verifies exact 15-key schema.
    world.gamets = 5'000'000 + SIX_HOURS_GAMETS;
    const auto exact = engine.handle(
        METHOD_APPLY,
        apply_params("sess-1", make_uuid(13), obs_id, "0001A4D7", "00002F1F", "minor_wound", true),
        world);
    CHECK(exact.ok);
    CHECK(exact.result.as_object().size() == 15);
    CHECK(exact.result.find("outcome") == nullptr);
    CHECK(exact.result.find("allowed") == nullptr);
    CHECK(exact.result.find("status")->as_string() == "applied");
    CHECK(exact.result.find("reason")->is_null());
    CHECK(exact.result.find("mutated")->as_bool());
    CHECK(!exact.result.find("repeat")->as_bool());
    CHECK(world.damage_calls == 1);
    CHECK(std::abs(world.last_damage_delta - (-35.0F)) < 0.001F);
}

void test_allowed_false_receipt_only_and_loot_transfer() {
    EncounterEngine engine;
    auto world = make_two_actor_world();
    const std::string obs_id = make_uuid(100);
    CHECK(engine.handle(METHOD_OBSERVE,
                        observe_params("sess-2", obs_id, {actor_json("0001A4D7"), actor_json("00002F1F")}),
                        world).ok);

    // Brand-new apply with allowed=false MUST NOT mutate.
    const auto denied_new = engine.handle(
        METHOD_APPLY,
        apply_params("sess-2", make_uuid(101), obs_id, "0001A4D7", "00002F1F", "serious_wound", false),
        world);
    CHECK(denied_new.ok);
    CHECK(denied_new.result.find("status")->as_string() == "failed");
    CHECK(!denied_new.result.find("mutated")->as_bool());
    CHECK(world.damage_calls == 0);

    // Apply both actors legally: A unhurt (winner), B dead (loser).
    const std::string op_a = make_uuid(102);
    const std::string op_b = make_uuid(103);
    const auto app_a = engine.handle(
        METHOD_APPLY,
        apply_params("sess-2", op_a, obs_id, "0001A4D7", "00002F1F", "unhurt", true),
        world);
    CHECK(app_a.ok && app_a.result.find("status")->as_string() == "applied");
    CHECK(!app_a.result.find("mutated")->as_bool());

    const auto app_b = engine.handle(
        METHOD_APPLY,
        apply_params("sess-2", op_b, obs_id, "00002F1F", "0001A4D7", "dead", true),
        world);
    CHECK(app_b.ok && app_b.result.find("status")->as_string() == "applied");
    CHECK(app_b.result.find("dead")->as_bool());
    CHECK(app_b.result.find("mutated")->as_bool());
    CHECK(world.kill_calls == 1);
    CHECK(std::abs(world.last_kill_damage - 101.0F) < 0.001F);

    // Replay op_b with allowed=false MUST return recorded applied receipt with repeat=true and zero new mutation.
    const auto replay_b = engine.handle(
        METHOD_APPLY,
        apply_params("sess-2", op_b, obs_id, "00002F1F", "0001A4D7", "dead", false),
        world);
    CHECK(replay_b.ok);
    CHECK(replay_b.result.find("status")->as_string() == "applied");
    CHECK(replay_b.result.find("repeat")->as_bool());
    CHECK(world.kill_calls == 1);

    // Replaying op_b with a changed outcome MUST fail with invalid_params.
    const auto mutated_op = engine.handle(
        METHOD_APPLY,
        apply_params("sess-2", op_b, obs_id, "00002F1F", "0001A4D7", "incapacitated", true),
        world);
    CHECK(!mutated_op.ok && mutated_op.error == "invalid_params");

    // Loot transfer with allowed=false on a fresh operation_id MUST NOT transfer.
    const auto denied_loot = engine.handle(
        METHOD_LOOT,
        loot_params("sess-2", make_uuid(104), obs_id, "00002F1F", "0001A4D7", "00023736", 2, false),
        world);
    CHECK(denied_loot.ok);
    CHECK(denied_loot.result.find("status")->as_string() == "unknown");
    CHECK(denied_loot.result.find("applied_count")->is_null());
    CHECK(world.transfer_calls == 0);

    // Non-plain (modded) item cannot be looted even with allowed=true.
    const auto modded_loot = engine.handle(
        METHOD_LOOT,
        loot_params("sess-2", make_uuid(105), obs_id, "00002F1F", "0001A4D7", "00099999", 1, true),
        world);
    CHECK(modded_loot.ok && modded_loot.result.find("status")->as_string() == "unknown");
    CHECK(world.transfer_calls == 0);

    // Plain stack transfer succeeds and verifies exact before/after counts & 14-key schema.
    const std::string loot_op = make_uuid(106);
    const auto ok_loot = engine.handle(
        METHOD_LOOT,
        loot_params("sess-2", loot_op, obs_id, "00002F1F", "0001A4D7", "00023736", 2, true),
        world);
    CHECK(ok_loot.ok);
    CHECK(ok_loot.result.as_object().size() == 14);
    CHECK(ok_loot.result.find("count") == nullptr);
    CHECK(ok_loot.result.find("allowed") == nullptr);
    CHECK(ok_loot.result.find("status")->as_string() == "applied");
    CHECK(ok_loot.result.find("requested_count")->as_uint64() == 2);
    CHECK(ok_loot.result.find("applied_count")->as_uint64() == 2);
    CHECK(!ok_loot.result.find("repeat")->as_bool());
    CHECK(ok_loot.result.find("source_count")->find("before")->as_uint64() == 3);
    CHECK(ok_loot.result.find("source_count")->find("after")->as_uint64() == 1);
    CHECK(ok_loot.result.find("recipient_count")->find("before")->as_uint64() == 5);
    CHECK(ok_loot.result.find("recipient_count")->find("after")->as_uint64() == 7);
    CHECK(world.transfer_calls == 1);

    // Replay loot_op with allowed=false returns recorded applied receipt with repeat=true, no second transfer.
    const auto replay_loot = engine.handle(
        METHOD_LOOT,
        loot_params("sess-2", loot_op, obs_id, "00002F1F", "0001A4D7", "00023736", 2, false),
        world);
    CHECK(replay_loot.ok);
    CHECK(replay_loot.result.find("status")->as_string() == "applied");
    CHECK(replay_loot.result.find("repeat")->as_bool());
    CHECK(world.transfer_calls == 1);

    // Second transfer of the same item under a new operation_id in the same observation is rejected.
    const auto dup_item = engine.handle(
        METHOD_LOOT,
        loot_params("sess-2", make_uuid(107), obs_id, "00002F1F", "0001A4D7", "00023736", 1, true),
        world);
    CHECK(dup_item.ok && dup_item.result.find("status")->as_string() == "unknown");
    CHECK(world.transfer_calls == 1);

    // Sabotaged transfer (counts don't move) records status=unknown with witnessed unchanged counts.
    world.sabotage_transfer = true;
    const auto failed_loot = engine.handle(
        METHOD_LOOT,
        loot_params("sess-2", make_uuid(108), obs_id, "00002F1F", "0001A4D7", "0001F66A", 5, true),
        world);
    CHECK(failed_loot.ok);
    CHECK(failed_loot.result.find("status")->as_string() == "unknown");
    CHECK(failed_loot.result.find("applied_count")->is_null());
    CHECK(failed_loot.result.find("source_count")->find("before")->as_uint64() == 20);
    CHECK(failed_loot.result.find("source_count")->find("after")->as_uint64() == 20);
}

void test_bounds_and_session_reset() {
    EncounterEngine engine;
    auto world = make_two_actor_world();

    // 65 observations -> cap at 64, evicting #1.
    for (std::uint32_t i = 1; i <= 65; ++i) {
        const auto res = engine.handle(
            METHOD_OBSERVE,
            observe_params("sess-bounds", make_uuid(i), {actor_json("0001A4D7"), actor_json("00002F1F")}),
            world);
        CHECK(res.ok);
    }
    CHECK(engine.observation_count() == MAX_OBSERVATIONS);

    // Observation #1 was evicted -> cannot apply against it.
    const auto evicted = engine.handle(
        METHOD_APPLY,
        apply_params("sess-bounds", make_uuid(5000), make_uuid(1), "0001A4D7", "00002F1F", "unhurt", true),
        world);
    CHECK(evicted.ok && evicted.result.find("status")->as_string() == "failed");

    // Observation #2 is still present -> apply succeeds.
    const auto kept = engine.handle(
        METHOD_APPLY,
        apply_params("sess-bounds", make_uuid(5001), make_uuid(2), "0001A4D7", "00002F1F", "unhurt", true),
        world);
    CHECK(kept.ok && kept.result.find("status")->as_string() == "applied");

    // Fill receipts to MAX_RECEIPTS (2048); we already stored 2 receipts above.
    for (std::uint32_t i = 2; i < MAX_RECEIPTS; ++i) {
        const auto r = engine.handle(
            METHOD_APPLY,
            apply_params("sess-bounds", make_uuid(10000 + i), make_uuid(65), "0001A4D7", "00002F1F", "unhurt", false),
            world);
        CHECK(r.ok);
    }
    CHECK(engine.receipt_count() == MAX_RECEIPTS);

    // 2049th receipt MUST NOT evict or mutate.
    const auto full = engine.handle(
        METHOD_APPLY,
        apply_params("sess-bounds", make_uuid(99999), make_uuid(65), "0001A4D7", "00002F1F", "minor_wound", true),
        world);
    CHECK(full.ok && full.result.find("status")->as_string() == "failed");
    CHECK(engine.receipt_count() == MAX_RECEIPTS);
    CHECK(world.damage_calls == 0);

    // Existing receipt #5001 was NOT evicted and still replays with repeat=true.
    const auto still_there = engine.handle(
        METHOD_APPLY,
        apply_params("sess-bounds", make_uuid(5001), make_uuid(2), "0001A4D7", "00002F1F", "unhurt", false),
        world);
    CHECK(still_there.ok && still_there.result.find("status")->as_string() == "applied");
    CHECK(still_there.result.find("repeat")->as_bool());

    // Changing session_id clears observations & receipts.
    const auto new_sess = engine.handle(
        METHOD_OBSERVE,
        observe_params("sess-next", make_uuid(70000), {actor_json("0001A4D7"), actor_json("00002F1F")}),
        world);
    CHECK(new_sess.ok);
    CHECK(engine.session_id() == "sess-next");
    CHECK(engine.observation_count() == 1);
    CHECK(engine.receipt_count() == 0);

    // Explicit reset clears everything.
    engine.reset();
    CHECK(engine.session_id().empty());
    CHECK(engine.observation_count() == 0);
    CHECK(engine.receipt_count() == 0);
}

void test_rpc_frames_vr_rejection_and_bgl_page() {
    // 9-property bgl.encounter.loot frame parses cleanly.
    const std::string loot_frame =
        R"({"schema":"synth.rpc.v1","type":"request","id":42,"method":"bgl.encounter.loot","deadline_ms":3000,"params":{)"
        R"("playthrough_id":"pt-1","session_id":"sess-1","operation_id":"11111111-2222-4333-8444-555555555555",)"
        R"("observation_id":"11111111-2222-4333-8444-555555555556","source":{"plugin":"Fallout4.esm","refid":"00002F1F"},)"
        R"("recipient":{"plugin":"Fallout4.esm","refid":"0001A4D7"},"item":{"plugin":"Fallout4.esm","baseid":"00023736"},)"
        R"("count":2,"allowed":true}})";
    const auto parsed = synth::transport::parse_rpc_frame(loot_frame);
    CHECK(parsed.has_value());
    CHECK(std::holds_alternative<synth::transport::RpcRequest>(*parsed));
    CHECK(std::get<synth::transport::RpcRequest>(*parsed).method == "bgl.encounter.loot");

    EncounterEngine engine;
    auto world = make_two_actor_world();
    auto runner = [&](std::string_view method, const Value& params, std::chrono::milliseconds)
        -> std::pair<synth::transport::GameReadStatus, std::optional<synth::runtime::IFalloutRuntime::BglEncounterOutcome>> {
        auto out = engine.handle(method, params, world);
        return {synth::transport::GameReadStatus::ok,
                synth::runtime::IFalloutRuntime::BglEncounterOutcome{out.ok, std::move(out.result), std::move(out.error)}};
    };

    // VR table MUST reject all 3 bgl.encounter.* methods with method_unavailable and omit them from session.info.
    synth::transport::GameRpcReads vr_reads;
    vr_reads.session_id = "sess-vr";
    vr_reads.encounters = runner;
    const auto vr_table = synth::transport::game_rpc_methods({"0.1.0", "vr", "1.2.72"}, std::move(vr_reads));
    const auto vr_methods = synth::json::write(*vr_table.handle("session.info", Value{Value::Object{}}).result.find("methods"));
    CHECK(vr_methods.find("bgl.encounter") == std::string::npos);
    CHECK(vr_table.handle("bgl.encounter.observe", Value{Value::Object{}}).error == "method_unavailable");
    CHECK(vr_table.handle("bgl.encounter.apply", Value{Value::Object{}}).error == "method_unavailable");
    CHECK(vr_table.handle("bgl.encounter.loot", Value{Value::Object{}}).error == "method_unavailable");

    // Flat table advertises all 3 methods, rejects mismatched session_id, and dispatches valid calls.
    synth::transport::GameRpcReads flat_reads;
    flat_reads.session_id = "sess-flat";
    flat_reads.encounters = runner;
    const auto flat_table = synth::transport::game_rpc_methods({"0.1.0", "flat", "1.11.240"}, std::move(flat_reads));
    const auto flat_methods = synth::json::write(*flat_table.handle("session.info", Value{Value::Object{}}).result.find("methods"));
    CHECK(flat_methods.find("\"bgl.encounter.observe\"") != std::string::npos);
    CHECK(flat_methods.find("\"bgl.encounter.apply\"") != std::string::npos);
    CHECK(flat_methods.find("\"bgl.encounter.loot\"") != std::string::npos);

    const auto wrong_sess = flat_table.handle(
        "bgl.encounter.observe",
        observe_params("sess-other", make_uuid(801), {actor_json("0001A4D7")}));
    CHECK(!wrong_sess.ok && wrong_sess.error == "invalid_params");

    const auto good_flat = flat_table.handle(
        "bgl.encounter.observe",
        observe_params("sess-flat", make_uuid(802), {actor_json("0001A4D7"), actor_json("00002F1F")}));
    CHECK(good_flat.ok);

    // BglPage::decode accepts "encounter" history kind cleanly.
    const std::string rev(64, 'a');
    const Value expected{Value::Object{
        {"type", "bgl.page.v1"}, {"session_id", "sess-flat"}, {"playthrough_id", "pt-commonwealth-1"},
        {"context_request_id", "ctx-1"}, {"generation", std::uint64_t{1}}, {"context_sequence", std::uint64_t{1}},
        {"opening", std::uint64_t{1}}, {"request_id", std::uint64_t{1}}, {"page", std::uint64_t{0}},
        {"actor", std::string(64, 'b')}, {"revision", ""},
    }};
    const Value body{Value::Object{
        {"ok", true},
        {"type", "bgl.page.v1.result"},
        {"request", expected},
        {"revision", rev},
        {"more", false},
        {"rows", Value::Array{Value{Value::Object{
            {"kind", "encounter"},
            {"date", "Oct 23, 2287"},
            {"title", "Skirmish at Diamond City"},
            {"text", "Settled a dispute in the alley."},
        }}}},
    }};
    const auto page = synth::BglPage::decode(synth::json::write(body), expected);
    CHECK(page.rows.size() == 1);
    CHECK(page.rows[0].find("kind")->as_string() == "encounter");

    // 6 actors x 16 max-length items must stay within the hard 16,384-byte RPC frame budget and flag truncation.
    FakeWorld big_world;
    big_world.gamets = 6'000'000;
    const std::string long_plugin = "VeryLongModPluginNameForTestingFrameBudgetLimits.esp";
    const std::string long_item_name(120, 'X');
    Value::Array six_actors;
    for (std::uint32_t i = 0; i < 6; ++i) {
        const std::uint32_t fid = 0x00010000U + i;
        FakeActor fa;
        fa.form_id = fid;
        fa.local_id = fid;
        fa.level = 20;
        fa.current_hp = 100.0F;
        fa.max_hp = 100.0F;
        for (std::uint32_t j = 0; j < 16; ++j) {
            const std::uint32_t item_id = 0x00050000U + i * 100U + j;
            fa.inventory[item_id] = ScannedItem{item_id, item_id, long_plugin, long_item_name + std::to_string(j), 1, (j % 2) == 0, false, true};
        }
        big_world.actors[fid] = std::move(fa);
        six_actors.push_back(actor_json(format_local_ref(fid)));
    }
    EncounterEngine big_engine;
    const auto big_obs = big_engine.handle(METHOD_OBSERVE, observe_params("sess-big", make_uuid(900), std::move(six_actors)), big_world);
    CHECK(big_obs.ok);
    const auto rpc_res = synth::transport::RpcResult::success(big_obs.result);
    const auto frame = synth::transport::rpc_response_frame(4'294'967'295U, rpc_res);
    CHECK(frame.size() <= synth::transport::maximum_rpc_frame_bytes);
    bool saw_truncated = false;
    for (const auto& row : big_obs.result.find("actors")->as_array()) {
        if (row.find("inventory")->find("truncated")->as_bool()) saw_truncated = true;
    }
    CHECK(saw_truncated);
}

}  // namespace

int main() {
    test_eligibility_math_and_plain_stack_filters();
    test_exact_string_observation_id_and_six_hour_expiry();
    test_allowed_false_receipt_only_and_loot_transfer();
    test_bounds_and_session_reset();
    test_rpc_frames_vr_rejection_and_bgl_page();
    if (failures != 0) {
        std::cerr << failures << " bgl_encounters_test checks failed\n";
        return EXIT_FAILURE;
    }
    return EXIT_SUCCESS;
}
