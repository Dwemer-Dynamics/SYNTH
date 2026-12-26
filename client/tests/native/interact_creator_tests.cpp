#include "client/menu_bridge_codec.hpp"
#include "client/menu_creator.hpp"
#include "client/npc_action.hpp"
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "fallout/flat/flat_interact_recipe.hpp"
#include "features/npcs/CharacterPlacement.h"
#include "protocol/json.hpp"

#include <array>
#include <chrono>
#include <cmath>
#include <functional>
#include <iostream>
#include <limits>
#include <stdexcept>
#include <string>
#include <string_view>
#include <vector>

namespace {

int assertions = 0;

#define CHECK(condition)                                                                        \
    do {                                                                                        \
        ++assertions;                                                                           \
        if (!(condition)) {                                                                     \
            throw std::runtime_error{std::string{"CHECK failed: "} + #condition + " at " +     \
                                     __FILE__ + ":" + std::to_string(__LINE__)};                \
        }                                                                                       \
    } while (false)

using Codec = synth::client::MenuBridgeCodec;
using Host = Codec::HostAction;
using Utility = Codec::UtilityAction;
using Recipe = synth::adapters::commonlib::FlatInteractRecipe;
using synth::core::ActorSnapshot;
using synth::core::Game;
using synth::core::InventoryItemSnapshot;
using synth::core::RuntimeGeneration;
using synth::core::RuntimeSnapshot;
using synth::core::RuntimeVariant;
using synth::core::SceneIdentity;
using synth::core::SnapshotClock;
using synth::core::UnitVector3;
using synth::core::WorldPose;
using synth::core::WorldState;

RuntimeSnapshot make_scene(RuntimeGeneration gen, std::uint32_t cell = 0x100, std::string save = "save-interact") {
    ActorSnapshot player{0x14, "Nate", {0, 0, 0}, "Fallout4.esm", save};
    ActorSnapshot npc{0x1A4D7, "Preston", {10, 0, 0}, "Fallout4.esm", save, true};
    WorldState world{"Sanctuary", "SanctuaryExt", "Commonwealth", "Clear", false, 100,
                     SceneIdentity{cell, 0x3C, "Fallout4.esm", "Fallout4.esm"}};
    WorldPose pose{{0, 0, 0}, UnitVector3::from({0, 1, 0}), UnitVector3::from({0, 0, 1})};
    return RuntimeSnapshot{Game::fallout4, RuntimeVariant::flat, gen, 1, SnapshotClock::now(),
                           pose, std::nullopt, std::nullopt, std::nullopt, std::move(player), {npc}, 100, world};
}

std::string make_cmd(std::string_view action, std::uint64_t opening, std::uint64_t req,
                     std::string_view extra = "", std::string_view tok = "tok-ic",
                     std::string_view gen = "42") {
    return std::string{R"({"version":1,"page":"1-2-3-4","token":")"} + std::string{tok} +
        R"(","generation":")" + std::string{gen} + R"(","opening":")" + std::to_string(opening) +
        R"(","request":)" + std::to_string(req) + R"(,"action":")" + std::string{action} +
        "\"" + std::string{extra} + "}";
}

constexpr std::string_view kReadyMsg = R"({"version":1,"page":"1-2-3-4","action":"ready","nonce":"n1"})";

void test_interact_no_hardcoded_defaults_and_chim4_parity() {
    const auto gen = RuntimeGeneration::from_value(42);
    synth::core::CancellationSource owner{gen};
    const auto scene = make_scene(gen);
    const std::array<Codec::Row, 1> rows{{{0x1A4D7, "Preston", "Companion", true, 120}}};

    // CHIM 4 parity: NEVER invent hardcoded default quick actions.
    CHECK(Codec::default_interact_actions(true, true).empty());
    CHECK(Codec::default_interact_actions(false, true).empty());
    CHECK(Codec::default_interact_actions(true, false).empty());
    CHECK(Codec::default_interact_actions(false, false).empty());
    for (const std::string_view invented :
         {"examine", "greet", "check_health", "offer_help", "follow_me", "wait_here", "trade", "inspect"}) {
        CHECK(Codec::interact_action_prompt(invented).empty());
    }

    // Token grammar matches CHIM 4 interact.js TOKEN = /^[A-Za-z0-9_.:-]{1,64}$/.
    CHECK(Codec::valid_interact_action("synth:mend"));
    CHECK(Codec::valid_interact_action("synth:radaway"));
    CHECK(Codec::valid_interact_action("plugin.action-1_v2"));
    CHECK(!Codec::valid_interact_action(""));
    CHECK(!Codec::valid_interact_action("bad space"));
    CHECK(!Codec::valid_interact_action("bad/slash"));
    CHECK(!Codec::valid_interact_action(std::string(65, 'a')));

    Codec codec;
    CHECK(codec.ready(kReadyMsg, "n1"));
    Codec::Permissions perms{};
    perms.chat = true;
    perms.wait_here = true;
    perms.follow_player = true;
    CHECK(!codec.open(scene, owner.token(), "tok-ic", rows, perms, true).empty());
    const auto opening = codec.opening().serial;

    const auto avail_raw = codec.interactState("available");
    const auto avail = synth::json::parse(avail_raw);
    CHECK(avail.find("type")->as_string() == "interactState");
    CHECK(avail.find("state")->as_string() == "available");
    CHECK(avail.find("actions") == nullptr);

    // interactState("choose") with empty actions omits "actions" completely (CHIM 4 1:1).
    synth::core::MenuBridge::InteractRows transfer_rows{
        InventoryItemSnapshot{0x00023736, "Fallout4.esm", "Stimpak", 3, 48, 0.1, 0x30, false}
    };
    synth::core::MenuBridge::InteractRows extra_rows{
        InventoryItemSnapshot{0x0001F66A, "Fallout4.esm", "Desk Fan", 1, 12, 3.0, 0x23, false}
    };
    const auto choose_empty_raw = codec.interactState("choose", transfer_rows, 0, extra_rows);
    const auto choose_empty = synth::json::parse(choose_empty_raw);
    CHECK(choose_empty.find("state")->as_string() == "choose");
    const auto& items = choose_empty.find("items")->as_array();
    CHECK(items.size() == 2);
    CHECK(items[0].find("name")->as_string() == "Stimpak");
    CHECK(items[0].find("transfer")->as_bool() == true);
    CHECK(items[1].find("name")->as_string() == "Desk Fan");
    CHECK(items[1].find("transfer")->as_bool() == false);
    CHECK(choose_empty.find("actions") == nullptr);

    // When no server actions were offered, ALL invented quick action IDs are rejected.
    for (const std::string_view invented :
         {"examine", "greet", "check_health", "offer_help", "follow_me", "wait_here", "trade", "inspect"}) {
        const std::string extra = std::string{R"(,"id":")"} + std::string{invented} + "\"";
        CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 1, extra)).has_value());
    }

    // Describe What You Do + optional item + amount works with row 0 ("No Item") and item rows.
    const auto desc0 = codec.selectDescribe(
        make_cmd("describe", opening, 1, R"(,"row":0,"amount":1,"text":"Checks their pulse")"));
    CHECK(desc0.has_value() && desc0->request == 1 && desc0->row == 0 && desc0->amount == 1 &&
          desc0->text == "Checks their pulse");
    const auto desc1 = codec.selectDescribe(
        make_cmd("describe", opening, 2, R"(,"row":1,"amount":2,"text":"Applies a Stimpak")"));
    CHECK(desc1.has_value() && desc1->request == 2 && desc1->row == 1 && desc1->amount == 2 &&
          desc1->text == "Applies a Stimpak");
    // Missing row field must be rejected (never coerced to 0).
    CHECK(!codec.selectDescribe(make_cmd("describe", opening, 3, R"(,"amount":1,"text":"No row")")).has_value());

    // When real server-supplied actions/recipes are passed, ONLY those offered IDs are emitted and accepted.
    const std::array<Codec::InteractQuickAction, 3> server_actions{{
        {"synth:mend", "Mend", "Restores Health and mends crippled limbs"},
        {"synth:radaway", "RadAway", "Removes Rads"},
        {"synth:mend", "Duplicate Ignored", "Duplicate IDs must be skipped"},
    }};
    const auto choose_srv_raw = codec.interactState("choose", transfer_rows, 0, extra_rows, server_actions);
    const auto choose_srv = synth::json::parse(choose_srv_raw);
    const auto* actions_node = choose_srv.find("actions");
    CHECK(actions_node != nullptr && actions_node->is_array());
    CHECK(actions_node->as_array().size() == 2);
    CHECK(actions_node->as_array()[0].find("id")->as_string() == "synth:mend");
    CHECK(actions_node->as_array()[0].find("label")->as_string() == "Mend");
    CHECK(actions_node->as_array()[1].find("id")->as_string() == "synth:radaway");

    // Offered ID succeeds; unoffered/invented/malformed/replayed IDs are rejected.
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 3, R"(,"id":"follow_me")")).has_value());
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 3, R"(,"id":"synth:mend","extra":1)")).has_value());
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 3, R"(,"id":"synth:mend")", "wrong-tok")).has_value());

    const auto act1 = codec.selectInteractAction(make_cmd("interactAction", opening, 3, R"(,"id":"synth:mend")"));
    CHECK(act1.has_value() && act1->request == 3 && act1->id == "synth:mend");
    // Replayed request ID is rejected.
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 3, R"(,"id":"synth:radaway")")).has_value());
    const auto act2 = codec.selectInteractAction(make_cmd("interactAction", opening, 4, R"(,"id":"synth:radaway")"));
    CHECK(act2.has_value() && act2->request == 4 && act2->id == "synth:radaway");

    // codec.command() never maps invented follow_me/wait_here to HostAction and only accepts offered IDs.
    {
        Codec c2;
        CHECK(c2.ready(kReadyMsg, "n1"));
        CHECK(!c2.open(scene, owner.token(), "tok-ic", rows, perms, true).empty());
        const auto op = c2.opening().serial;

        const auto follow_ev = c2.command(scene, make_cmd("interactAction", op, 1, R"(,"id":"follow_me")"));
        CHECK(!follow_ev.closed && follow_ev.host == Host::none && !follow_ev.interact_action.has_value());

        const auto wait_ev = c2.command(scene, make_cmd("interactAction", op, 2, R"(,"id":"wait_here")"));
        CHECK(!wait_ev.closed && wait_ev.host == Host::none && !wait_ev.interact_action.has_value());

        const std::array<Codec::InteractQuickAction, 1> offered{{{"synth:splint", "Splint", "Mends crippled limbs"}}};
        CHECK(!c2.interactState("choose", {}, 0, {}, offered).empty());
        const auto srv_ev = c2.command(scene, make_cmd("interactAction", op, 3, R"(,"id":"synth:splint")"));
        CHECK(!srv_ev.closed && srv_ev.host == Host::none);
        CHECK(srv_ev.interact_action.has_value() && srv_ev.interact_action->id == "synth:splint");
    }
}

void test_fallout4_interact_effect_registry() {
    CHECK(Recipe::kEffects.size() == 35U);

    struct ExpectedSpec {
        std::string_view name;
        float min_val;
        float max_val;
        bool whole;
    };
    const std::array<ExpectedSpec, 35> expected{{
        {"heal", 1.0F, 100.0F, false},
        {"restore_limbs", 1.0F, 100.0F, false},
        {"restore_ap", 1.0F, 100.0F, false},
        {"cure_rads", 1.0F, 100.0F, false},
        {"add_rads", 1.0F, 100.0F, false},
        {"neutralize_poison", 0.0F, 0.0F, true},
        {"extinguish", 0.0F, 0.0F, true},
        {"injure", 1.0F, 100.0F, false},
        {"poison", 1.0F, 10.0F, false},
        {"burning", 1.0F, 10.0F, false},
        {"shock", 1.0F, 10.0F, false},
        {"frost", 1.0F, 10.0F, false},
        {"drain_ap", 1.0F, 10.0F, false},
        {"absorb_health", 1.0F, 10.0F, false},
        {"absorb_ap", 1.0F, 10.0F, false},
        {"stagger", 0.0F, 1.0F, false},
        {"knockdown", 1.0F, 1.0F, true},
        {"paralysis", 1.0F, 1.0F, true},
        {"release_paralysis", 0.0F, 0.0F, true},
        {"kill", 0.0F, 0.0F, true},
        {"slow", 1.0F, 50.0F, false},
        {"haste", 1.0F, 50.0F, false},
        {"fortify_armor", 1.0F, 100.0F, false},
        {"weaken_armor", 1.0F, 100.0F, false},
        {"fortify_weapon", 1.0F, 50.0F, false},
        {"weaken_weapon", 1.0F, 50.0F, false},
        {"calm", 1.0F, 100.0F, false},
        {"fear", 1.0F, 100.0F, false},
        {"frenzy", 1.0F, 100.0F, false},
        {"disarm", 0.0F, 1.0F, true},
        {"unequip", 1.0F, 100.0F, true},
        {"push", 1.0F, 10.0F, false},
        {"rotate", -180.0F, 180.0F, false},
        {"move", 1.0F, 256.0F, false},
        {"observe", 0.0F, 0.0F, true},
    }};

    for (const auto& exp : expected) {
        const auto* spec = Recipe::find_effect(exp.name);
        CHECK(spec != nullptr);
        CHECK(spec->min_value == exp.min_val);
        CHECK(spec->max_value == exp.max_val);
        CHECK(spec->whole == exp.whole);
        CHECK(Recipe::find_effect(spec->id) == spec);

        CHECK(Recipe::valid_effect_step(exp.name, exp.min_val));
        CHECK(Recipe::valid_effect_step(exp.name, exp.max_val));
        CHECK(!Recipe::valid_effect_step(exp.name, static_cast<double>(exp.min_val) - 1.0));
        CHECK(!Recipe::valid_effect_step(exp.name, static_cast<double>(exp.max_val) + 1.0));
        CHECK(!Recipe::valid_effect_step(exp.name, std::numeric_limits<double>::quiet_NaN()));
        CHECK(!Recipe::valid_effect_step(exp.name, std::numeric_limits<double>::infinity()));

        if (exp.max_val > exp.min_val) {
            const double frac = static_cast<double>(exp.min_val) + 0.5;
            CHECK(Recipe::valid_effect_step(exp.name, frac) == !exp.whole);
        }

        const auto step = Recipe::make_step(exp.name, exp.min_val);
        CHECK(step.has_value() && step->effect == spec->id && step->value == exp.min_val);
    }

    // Skyrim-only magic/undead effects are intentionally omitted from Fallout 4.
    for (const std::string_view skyrim_only :
         {"soul_trap", "reanimate", "banish", "turn_undead", "ethereal",
          "restore_magicka", "drain_magicka", "absorb_magicka", "cast_selected_magic", "magic", "dispel"}) {
        CHECK(Recipe::find_effect(skyrim_only) == nullptr);
        CHECK(!Recipe::valid_effect_step(skyrim_only, 1.0));
        CHECK(!Recipe::make_step(skyrim_only, 1.0).has_value());
    }
}

void test_map_tiles_utilities_bridge() {
    const auto gen = RuntimeGeneration::from_value(42);
    synth::core::CancellationSource owner{gen};
    const auto scene = make_scene(gen);
    const std::array<Codec::Row, 1> rows{{{0x1A4D7, "Preston", "Companion", true, 120}}};

    // Without map_tiles permission: capability omitted, commands refused, state suppressed.
    {
        Codec codec;
        CHECK(codec.ready(kReadyMsg, "n1"));
        Codec::Permissions perms{};
        perms.dashboard = true;
        perms.voice_ticket = 7;
        perms.map_tiles = false;
        const auto opened = synth::json::parse(codec.open(scene, owner.token(), "tok-ic", rows, perms, true));
        const auto& caps = opened.find("capabilities")->as_array();
        for (const auto& c : caps) CHECK(c.as_string() != "mapTiles");
        const auto op = codec.opening().serial;
        const auto ev = codec.command(scene, make_cmd("mapTilesStart", op, 1));
        CHECK(ev.utility == Utility::none && !ev.closed);
        CHECK(codec.map_tiles_state({true, 10, 100, 10, 5, "Building..."}).empty());
    }

    // With map_tiles permission: capability advertised, start/stop keep Utilities open, state deduplicates & resends.
    {
        Codec codec;
        CHECK(codec.ready(kReadyMsg, "n1"));
        Codec::Permissions perms{};
        perms.chat = true;
        perms.dashboard = true;
        perms.voice_ticket = 7;
        perms.map_tiles = true;
        const auto opened = synth::json::parse(codec.open(scene, owner.token(), "tok-ic", rows, perms, true));
        const auto& caps = opened.find("capabilities")->as_array();
        bool has_map_tiles = false;
        for (const auto& c : caps) {
            if (c.as_string() == "mapTiles") has_map_tiles = true;
        }
        CHECK(has_map_tiles);

        const auto op = codec.opening().serial;
        // Extra fields rejected.
        CHECK(codec.command(scene, make_cmd("mapTilesStart", op, 1, R"(,"extra":true)")).utility == Utility::none);
        // Start keeps Utilities open!
        const auto start_ev = codec.command(scene, make_cmd("mapTilesStart", op, 2));
        CHECK(start_ev.utility == Utility::map_tiles_start && !start_ev.closed);
        CHECK(codec.opening().serial == op);
        // Stop keeps Utilities open!
        const auto stop_ev = codec.command(scene, make_cmd("mapTilesStop", op, 3));
        CHECK(stop_ev.utility == Utility::map_tiles_stop && !stop_ev.closed);
        CHECK(codec.opening().serial == op);

        // mapTilesState wire format and deduplication.
        const Codec::MapTilesState st1{true, 120, 1560, 120, 64, "Built 120 of 1560 tiles..."};
        const auto raw1 = codec.map_tiles_state(st1);
        CHECK(!raw1.empty());
        const auto parsed1 = synth::json::parse(raw1);
        CHECK(parsed1.find("version")->as_uint64() == 1);
        CHECK(parsed1.find("type")->as_string() == "mapTilesState");
        CHECK(parsed1.find("page")->as_string() == "1-2-3-4");
        CHECK(parsed1.find("opening")->as_string() == std::to_string(op));
        CHECK(parsed1.find("token")->as_string() == "tok-ic");
        CHECK(parsed1.find("generation")->as_string() == "42");
        CHECK(parsed1.find("running")->as_bool() == true);
        CHECK(parsed1.find("done")->as_uint64() == 120);
        CHECK(parsed1.find("total")->as_uint64() == 1560);
        CHECK(parsed1.find("ready")->as_uint64() == 120);
        CHECK(parsed1.find("uploaded")->as_uint64() == 64);
        CHECK(parsed1.find("message")->as_string() == "Built 120 of 1560 tiles...");

        // Identical state is deduplicated.
        CHECK(codec.map_tiles_state(st1).empty());
        // Resend forces re-emission.
        codec.map_tiles_resend();
        CHECK(!codec.map_tiles_state(st1).empty());
        // Changed state emits.
        const Codec::MapTilesState st2{false, 1560, 1560, 1560, 1560, "Done: 1560 tiles ready."};
        const auto raw2 = codec.map_tiles_state(st2);
        CHECK(!raw2.empty());
        CHECK(synth::json::parse(raw2).find("running")->as_bool() == false);

        // Commands and state are suppressed once in chat.
        const auto chat_ev = codec.command(scene, make_cmd("chat", op, 4));
        CHECK(!chat_ev.closed && codec.in_chat());
        CHECK(codec.command(scene, make_cmd("mapTilesStart", codec.opening().serial, 5)).utility == Utility::none);
        codec.map_tiles_resend();
        CHECK(codec.map_tiles_state(st2).empty());
    }
}

struct FakeCreatorOwner final {
    bool accept{true};
    std::string last_ticket;
    std::string last_operation;
    std::string last_payload;
    std::function<void(int, std::string)> callback;

    bool creator_request(std::string ticket, const std::string& operation, const std::string& payload,
                         std::function<void(int, std::string)> publish) {
        last_ticket = std::move(ticket);
        last_operation = operation;
        last_payload = payload;
        if (!accept) return false;
        callback = std::move(publish);
        return true;
    }
};

void test_menu_creator_spawn_and_timeouts() {
    using synth::client::MenuCreator;
    static_assert(MenuCreator::WAIT == std::chrono::seconds{12});
    static_assert(MenuCreator::LONG_WAIT == std::chrono::seconds{25});
    static_assert(MenuCreator::wait_for("list") == std::chrono::seconds{12});
    static_assert(MenuCreator::wait_for("catalog") == std::chrono::seconds{12});
    static_assert(MenuCreator::wait_for("spawn") == std::chrono::seconds{25});
    static_assert(MenuCreator::wait_for("generate") == std::chrono::seconds{25});

    synth::CharacterPlacement::get().reset();
    const auto gen = RuntimeGeneration::from_value(42);
    synth::core::CancellationSource owner_tok{gen};
    const auto scene = make_scene(gen);
    const std::array<Codec::Row, 1> rows{{{0x1A4D7, "Preston", "Companion", true, 120}}};

    Codec codec;
    CHECK(codec.ready(kReadyMsg, "n1"));
    Codec::Permissions perms{};
    perms.character_creator = true;
    CHECK(!codec.open(scene, owner_tok.token(), "tok-ic", rows, perms, true).empty());
    const auto wheel = codec.opening();

    MenuCreator creator;
    FakeCreatorOwner fake;
    CHECK(!creator.active() && !creator.spawning());

    // Non-spawn request does not mark spawning().
    creator.start(fake, Codec::CreatorAction{1, "list", "{}"}, wheel);
    CHECK(creator.active() && !creator.spawning());
    fake.callback(200, R"({"profiles":[]})");
    std::vector<std::string> replies;
    creator.poll(codec, replies);
    CHECK(replies.size() == 1 && !creator.active() && !creator.spawning());

    // Spawn request grants a one-use CharacterPlacement ticket and marks spawning() true until completed.
    replies.clear();
    creator.start(fake, Codec::CreatorAction{2, "spawn", R"({"id":7})"}, wheel);
    CHECK(creator.active() && creator.spawning());
    CHECK(!fake.last_ticket.empty());
    CHECK(synth::CharacterPlacement::get().consume(fake.last_ticket));
    CHECK(!synth::CharacterPlacement::get().consume(fake.last_ticket));

    // Once the server finishes (after Papyrus placement + finish()), spawning() drops immediately.
    fake.callback(200, R"({"confirmed":true,"actor":"0xFF001234"})");
    CHECK(!creator.spawning());
    creator.poll(codec, replies);
    CHECK(replies.size() == 1 && !creator.active());
    const auto parsed = synth::json::parse(replies[0]);
    CHECK(parsed.find("type")->as_string() == "creatorReply");
    CHECK(parsed.find("request")->as_uint64() == 2);
    CHECK(parsed.find("status")->as_uint64() == 200);
    CHECK(parsed.find("body")->find("confirmed")->as_bool() == true);

    // Rejected spawn never holds spawning() open and answers immediately with status 0.
    replies.clear();
    fake.accept = false;
    creator.start(fake, Codec::CreatorAction{3, "spawn", R"({"id":8})"}, wheel);
    CHECK(creator.active() && !creator.spawning());
    creator.poll(codec, replies);
    CHECK(replies.size() == 1 && !creator.active());
    CHECK(synth::json::parse(replies[0]).find("status")->as_uint64() == 0);

    // Closing / back() clears spawning() cleanly.
    fake.accept = true;
    creator.start(fake, Codec::CreatorAction{4, "spawn", R"({"id":9})"}, wheel);
    CHECK(creator.spawning());
    creator.back();
    CHECK(!creator.active() && !creator.spawning());
    synth::CharacterPlacement::get().reset();
}

void test_interact_large_inventory_serialization() {
    const auto gen = RuntimeGeneration::from_value(42);
    synth::core::CancellationSource owner_tok{gen};
    const auto scene = make_scene(gen);
    const std::array<Codec::Row, 1> rows{{{0x1A4D7, "Preston", "Companion", true, 120}}};

    Codec codec;
    CHECK(codec.ready(kReadyMsg, "n1"));
    Codec::Permissions perms{};
    perms.chat = true;
    perms.follow_player = true;
    perms.wait_here = true;
    CHECK(!codec.open(scene, owner_tok.token(), "tok-ic", rows, perms, true).empty());

    synth::core::MenuBridge::InteractRows extras;
    extras.reserve(512);
    for (std::uint32_t i = 0; i < 512; ++i) {
        synth::core::InventoryItemSnapshot item{};
        item.form_id = 0x10000U + i;
        item.origin_plugin = "Fallout4.esm";
        item.display_name = "Wasteland Item " + std::to_string(i);
        item.form_type = 0x23;
        item.count = 1;
        item.value = 5;
        extras.push_back(std::move(item));
    }
    const auto actions = Codec::default_interact_actions(true, true);
    CHECK(actions.empty());
    const auto raw = codec.interactState("choose", {}, 0, extras, actions);
    CHECK(!raw.empty());
    const auto parsed = synth::json::parse(raw, {262144, 8, 32768, 512, 512});
    CHECK(parsed.find("state")->as_string() == "choose");
    CHECK(parsed.find("items")->as_array().size() == 512U);
    CHECK(parsed.find("actions") == nullptr);
}

void test_interact_recipe_wire_all_35_effects_and_step_fields() {
    using synth::json::Value;
    using synth::runtime::RuntimeActionName;
    using synth::runtime::RuntimeActionRequest;

    const auto gen = RuntimeGeneration::from_value(42);
    synth::core::CancellationSource owner_tok{gen};
    const auto now = SnapshotClock::now();
    const auto deadline = now + std::chrono::seconds{30};

    ActorSnapshot player{0x14, "Nate", {0, 0, 0}, "Fallout4.esm", "save-wire"};
    ActorSnapshot calm_npc{0x1A4D7, "Preston", {10, 0, 0}, "Fallout4.esm", "save-wire", true, false, false, false, false};
    ActorSnapshot hostile_npc{0x1A4D8, "Raider", {12, 0, 0}, "Fallout4.esm", "save-wire", true, false, true, true, false};
    WorldState world{"Sanctuary", "SanctuaryExt", "Commonwealth", "Clear", false, 100,
                     SceneIdentity{0x100, 0x3C, "Fallout4.esm", "Fallout4.esm"}};
    WorldPose pose{{0, 0, 0}, UnitVector3::from({0, 1, 0}), UnitVector3::from({0, 0, 1})};
    RuntimeSnapshot scene{Game::fallout4, RuntimeVariant::flat, gen, 1, now,
                          pose, std::nullopt, std::nullopt, std::nullopt,
                          player, {calm_npc, hostile_npc}, 100, world};

    const auto make_recipe_args = [](std::string_view effect, double value,
                                     std::optional<std::uint32_t> duration = std::nullopt,
                                     std::optional<std::string> direction = std::nullopt,
                                     std::optional<std::string> axis = std::nullopt) {
        Value::Object step{
            {"effect", std::string{effect}},
            {"value", value},
            {"requires", Value::Array{}},
        };
        if (duration) step.emplace_back("duration", static_cast<std::uint64_t>(*duration));
        if (direction) step.emplace_back("direction", *direction);
        if (axis) step.emplace_back("axis", *axis);
        return Value{Value::Object{
            {"recipe", std::string{"synth:test"}},
            {"revision", std::uint64_t{1}},
            {"steps", Value::Array{Value{std::move(step)}}},
        }};
    };

    const auto make_action = [&](std::string_view actor_id, Value args) {
        synth::protocol_native::Action act{};
        act.action_id = "act-interact-wire";
        act.idempotency_key = "idem-interact-wire";
        act.name = "interact_recipe";
        act.capability = "action.interact_recipe";
        act.actor = {std::string{actor_id}, "Fallout4.esm", "save-wire"};
        act.arguments = std::move(args);
        act.deadline_ms = 30000;
        return act;
    };

    // Every one of the 35 Fallout 4 Interact effects parses and prepares cleanly end-to-end.
    for (const auto& spec : Recipe::kEffects) {
        const auto dur = spec.timed ? std::optional<std::uint32_t>{15U} : std::nullopt;
        const auto dir = spec.directional ? std::optional<std::string>{"left"} : std::nullopt;
        const auto ax = spec.axial ? std::optional<std::string>{"z"} : std::nullopt;

        const auto args = make_recipe_args(spec.name, static_cast<double>(spec.min_value), dur, dir, ax);
        const auto parsed = synth::client::interact_recipe_steps(args);
        CHECK(parsed.has_value());
        CHECK(parsed->size() == 1U);
        CHECK((*parsed)[0].effect == spec.id);
        CHECK((*parsed)[0].value == spec.min_value);
        CHECK((*parsed)[0].duration == (spec.timed ? 15U : 0U));
        CHECK((*parsed)[0].direction == (spec.directional ? "left" : ""));
        CHECK((*parsed)[0].axis == (spec.axial ? "z" : ""));

        // Prepare end-to-end on a calm NPC.
        const auto req = synth::client::prepare_npc_action(scene, make_action("0x0001A4D7", args), owner_tok.token(), deadline);
        CHECK(req.name == RuntimeActionName::interact_recipe);
        CHECK(req.recipe_steps.size() == 1U);
        CHECK(req.recipe_steps[0].effect == spec.id);
        CHECK(req.recipe_steps[0].duration == (spec.timed ? 15U : 0U));
        CHECK(req.recipe_steps[0].direction == (spec.directional ? "left" : ""));
        CHECK(req.recipe_steps[0].axis == (spec.axial ? "z" : ""));

        // Explicit default optional fields (0 / "" / "") are also accepted on every effect.
        const auto explicit_defaults = make_recipe_args(spec.name, static_cast<double>(spec.max_value), 0U, std::string{""}, std::string{""});
        CHECK(synth::client::interact_recipe_steps(explicit_defaults).has_value());

        // Hostile NPC admission mirrors spec.allow_hostile.
        bool threw = false;
        try {
            const auto hostile_req = synth::client::prepare_npc_action(
                scene, make_action("0x0001A4D8", args), owner_tok.token(), deadline);
            CHECK(hostile_req.recipe_steps[0].effect == spec.id);
        } catch (const std::invalid_argument&) {
            threw = true;
        }
        CHECK(threw == !spec.allow_hostile);

        // Bounds & optional field rejection checks.
        CHECK(!synth::client::interact_recipe_steps(make_recipe_args(spec.name, static_cast<double>(spec.min_value) - 1.0)).has_value());
        CHECK(!synth::client::interact_recipe_steps(make_recipe_args(spec.name, static_cast<double>(spec.max_value) + 1.0)).has_value());
        if (!spec.timed) {
            CHECK(!synth::client::interact_recipe_steps(make_recipe_args(spec.name, static_cast<double>(spec.min_value), 5U)).has_value());
        } else {
            CHECK(!synth::client::interact_recipe_steps(make_recipe_args(spec.name, static_cast<double>(spec.min_value), 61U)).has_value());
        }
        if (!spec.directional) {
            CHECK(!synth::client::interact_recipe_steps(make_recipe_args(spec.name, static_cast<double>(spec.min_value), std::nullopt, std::string{"away"})).has_value());
        }
        if (!spec.axial) {
            CHECK(!synth::client::interact_recipe_steps(make_recipe_args(spec.name, static_cast<double>(spec.min_value), std::nullopt, std::nullopt, std::string{"z"})).has_value());
        }
    }

    // Invalid direction, invalid axis, unknown key, unknown effect, duplicate requires, and non-finite values are rejected.
    CHECK(!synth::client::interact_recipe_steps(make_recipe_args("push", 3.0, std::nullopt, std::string{"north"})).has_value());
    CHECK(!synth::client::interact_recipe_steps(make_recipe_args("move", 20.0, std::nullopt, std::string{"diagonal"})).has_value());
    CHECK(!synth::client::interact_recipe_steps(make_recipe_args("rotate", 90.0, std::nullopt, std::nullopt, std::string{"w"})).has_value());
    CHECK(!synth::client::interact_recipe_steps(make_recipe_args("soul_trap", 1.0)).has_value());
    CHECK(!synth::client::interact_recipe_steps(make_recipe_args("unequip", 30.5)).has_value());
    // Non-finite values are rejected by both runtime::valid_interact_value and FlatInteractRecipe::make_step.
    for (const auto& spec : Recipe::kEffects) {
        CHECK(!synth::runtime::valid_interact_value(spec, std::numeric_limits<double>::quiet_NaN()));
        CHECK(!synth::runtime::valid_interact_value(spec, std::numeric_limits<double>::infinity()));
        CHECK(!synth::runtime::valid_interact_value(spec, -std::numeric_limits<double>::infinity()));
        CHECK(!Recipe::make_step(spec.name, std::numeric_limits<double>::quiet_NaN()).has_value());
        CHECK(!Recipe::make_step(spec.name, std::numeric_limits<double>::infinity()).has_value());
    }
    {
        Value::Object bad_key_step{
            {"effect", std::string{"heal"}}, {"value", 10.0}, {"requires", Value::Array{}}, {"extra", 1.0}
        };
        Value bad_args{Value::Object{
            {"recipe", std::string{"synth:test"}}, {"revision", std::uint64_t{1}},
            {"steps", Value::Array{Value{std::move(bad_key_step)}}}
        }};
        CHECK(!synth::client::interact_recipe_steps(bad_args).has_value());
    }
    {
        Value dup_req_args{Value::Object{
            {"recipe", std::string{"synth:test"}}, {"revision", std::uint64_t{1}},
            {"steps", Value::Array{
                Value{Value::Object{{"effect", std::string{"heal"}}, {"value", 10.0}, {"requires", Value::Array{}}}},
                Value{Value::Object{{"effect", std::string{"observe"}}, {"value", 0.0}, {"requires", Value::Array{Value{std::uint64_t{0}}, Value{std::uint64_t{0}}}}}}
            }}
        }};
        CHECK(!synth::client::interact_recipe_steps(dup_req_args).has_value());
    }

    // 5-step multi-effect chain with duration, direction, axis, and dependencies round-trips cleanly.
    const Value chain_args{Value::Object{
        {"recipe", std::string{"synth:tactical"}},
        {"revision", std::uint64_t{65537}},
        {"steps", Value::Array{
            Value{Value::Object{{"effect", std::string{"poison"}}, {"value", 5.0}, {"requires", Value::Array{}}, {"duration", std::uint64_t{20}}}},
            Value{Value::Object{{"effect", std::string{"push"}}, {"value", 4.0}, {"requires", Value::Array{Value{std::uint64_t{0}}}}, {"direction", std::string{"away"}}}},
            Value{Value::Object{{"effect", std::string{"rotate"}}, {"value", -90.0}, {"requires", Value::Array{Value{std::uint64_t{0}}, Value{std::uint64_t{1}}}}, {"axis", std::string{"z"}}}},
            Value{Value::Object{{"effect", std::string{"move"}}, {"value", 64.0}, {"requires", Value::Array{Value{std::uint64_t{2}}}}, {"direction", std::string{"right"}}}},
            Value{Value::Object{{"effect", std::string{"observe"}}, {"value", 0.0}, {"requires", Value::Array{Value{std::uint64_t{3}}}}}},
        }},
    }};
    const auto chain = synth::client::interact_recipe_steps(chain_args);
    CHECK(chain.has_value() && chain->size() == 5U);
    CHECK((*chain)[0].effect == Recipe::EffectId::poison && (*chain)[0].duration == 20U);
    CHECK((*chain)[1].effect == Recipe::EffectId::push && (*chain)[1].direction == "away" && (*chain)[1].needs == std::vector<std::size_t>{0});
    CHECK((*chain)[2].effect == Recipe::EffectId::rotate && (*chain)[2].value == -90.0F && (*chain)[2].axis == "z" && (*chain)[2].needs == (std::vector<std::size_t>{0, 1}));
    CHECK((*chain)[3].effect == Recipe::EffectId::move && (*chain)[3].direction == "right");
    CHECK((*chain)[4].effect == Recipe::EffectId::observe && (*chain)[4].value == 0.0F);

    // Direction vector math and std::isfinite guards.
    for (const std::string_view dir : synth::runtime::kInteractDirections) {
        const auto v = Recipe::direction_vector(dir, 0.0F, 10.0F, 0.0F, true);
        CHECK(v.has_value());
        CHECK(std::isfinite((*v)[0]) && std::isfinite((*v)[1]) && std::isfinite((*v)[2]));
        const float len = std::sqrt((*v)[0] * (*v)[0] + (*v)[1] * (*v)[1] + (*v)[2] * (*v)[2]);
        CHECK(std::abs(len - 1.0F) < 0.001F);
    }
    const auto toward = Recipe::direction_vector("toward", 0.0F, 10.0F, 0.0F, true);
    CHECK(toward.has_value() && (*toward)[0] < -0.99F && std::abs((*toward)[1]) < 0.001F);
    const auto up = Recipe::direction_vector("up", 0.0F, 10.0F, 0.0F, false);
    CHECK(up.has_value() && (*up)[2] > 0.99F);
    CHECK(!Recipe::direction_vector("bogus", 0.0F, 10.0F, 0.0F, false).has_value());
    CHECK(!Recipe::direction_vector("away", std::numeric_limits<float>::quiet_NaN(), 10.0F, 0.0F, true).has_value());
    CHECK(!Recipe::direction_vector("away", 0.0F, std::numeric_limits<float>::infinity(), 0.0F, true).has_value());
    CHECK(!Recipe::make_step("poison", 5.0, {}, 61U).has_value());
    CHECK(!Recipe::make_step("heal", 10.0, {}, 5U).has_value());
    CHECK(!Recipe::make_step("heal", 10.0, {}, 0U, "left").has_value());
    CHECK(!Recipe::make_step("heal", 10.0, {}, 0U, "", "z").has_value());
    CHECK(Recipe::make_step("rotate", 45.0, {}, 0U, "", "x").has_value());
}

void test_utilities_keep_open_codec() {
    const auto gen = RuntimeGeneration::from_value(42);
    synth::core::CancellationSource owner{gen};
    const auto scene = make_scene(gen);
    const std::array<Codec::Row, 1> rows{{{0x1A4D7, "Preston", "Companion", true, 120}}};

    Codec codec;
    CHECK(codec.ready(kReadyMsg, "n1"));
    Codec::Permissions perms{};
    perms.dashboard = true;
    perms.voice_ticket = 9;
    perms.locations = true;
    perms.initialize = true;
    perms.quest_stop = true;
    perms.map_tiles = true;
    CHECK(!codec.open(scene, owner.token(), "tok-ic", rows, perms, true).empty());
    const auto op = codec.opening().serial;
    CHECK(op != 0);

    // Every long-running Utilities action keeps the Utilities view open (no revoke()) so live progress bars update.
    const auto v_start = codec.command(scene, make_cmd("voiceImport", op, 1));
    CHECK(!v_start.closed && v_start.voice.has_value() && !v_start.voice->cancel && v_start.voice->ticket == 9);
    CHECK(codec.opening().serial == op && codec.voice_ticket() == 9);

    // Live voiceProgress emits on the same opening right after voiceImport.
    synth::voice::Progress vp{};
    vp.phase = synth::voice::Progress::Phase::running;
    vp.ready = 12;
    vp.total = 40;
    CHECK(!codec.voice_progress(9, vp).empty());

    const auto v_stop = codec.command(scene, make_cmd("voiceCancel", op, 2));
    CHECK(!v_stop.closed && v_stop.voice.has_value() && v_stop.voice->cancel && v_stop.voice->ticket == 9);
    CHECK(codec.opening().serial == op);

    const auto loc_start = codec.command(scene, make_cmd("locationsExport", op, 3));
    CHECK(!loc_start.closed && loc_start.utility == Utility::locations_start);
    CHECK(codec.opening().serial == op);

    synth::utilities::LocationReadback lp{};
    lp.phase = synth::utilities::LocationReadback::Phase::sending;
    lp.total = 100;
    lp.sent = 25;
    CHECK(!codec.location_progress(lp).empty());

    const auto loc_stop = codec.command(scene, make_cmd("locationsStop", op, 4));
    CHECK(!loc_stop.closed && loc_stop.utility == Utility::locations_stop);
    CHECK(codec.opening().serial == op);

    const auto init_start = codec.command(scene, make_cmd("initializeStart", op, 5));
    CHECK(!init_start.closed && init_start.utility == Utility::initialize_start);
    CHECK(codec.opening().serial == op);

    synth::utilities::InitializeReadback ip{};
    ip.available = true;
    ip.running = true;
    ip.step = 1;
    ip.steps = 3;
    CHECK(!codec.initialize_progress(ip).empty());

    const auto init_stop = codec.command(scene, make_cmd("initializeStop", op, 6));
    CHECK(!init_stop.closed && init_stop.utility == Utility::initialize_stop);
    CHECK(codec.opening().serial == op);

    const auto q_stop = codec.command(scene, make_cmd("questsStopAll", op, 7));
    CHECK(!q_stop.closed && q_stop.utility == Utility::quests_stop);
    CHECK(codec.opening().serial == op);

    synth::utilities::QuestStopReadback qp{};
    qp.phase = synth::utilities::QuestStopReadback::Phase::stopped;
    qp.stopped = 2;
    CHECK(!codec.quest_stop_state(qp).empty());

    // Explicit close still revokes cleanly.
    const auto close_ev = codec.command(scene, make_cmd("close", op, 8));
    CHECK(close_ev.closed && codec.opening().serial == 0);
}

}  // namespace

int main() {
    test_interact_no_hardcoded_defaults_and_chim4_parity();
    test_fallout4_interact_effect_registry();
    test_map_tiles_utilities_bridge();
    test_menu_creator_spawn_and_timeouts();
    test_interact_large_inventory_serialization();
    test_interact_recipe_wire_all_35_effects_and_step_fields();
    test_utilities_keep_open_codec();
    std::cout << "interact-creator tests passed (" << assertions << " assertions)\n";
    return 0;
}
