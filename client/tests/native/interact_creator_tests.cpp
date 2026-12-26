#include "client/menu_bridge_codec.hpp"
#include "client/menu_creator.hpp"
#include "client/npc_action.hpp"
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "fallout/flat/flat_interact_recipe.hpp"
#include "features/npcs/CharacterPlacement.h"
#include "net/game_rpc.hpp"
#include "net/game_rpc_reads.hpp"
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
    CHECK(Recipe::kEffects.size() == 3U);

    struct ExpectedSpec {
        std::string_view name;
        float min_val;
        float max_val;
        bool whole;
    };
    const std::array<ExpectedSpec, 3> expected{{
        {"heal", 1.0F, 100.0F, false},
        {"restore_limbs", 1.0F, 100.0F, false},
        {"cure_rads", 1.0F, 100.0F, false},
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
        CHECK(Recipe::valid_effect_step(exp.name, 12.5));
        CHECK(!Recipe::valid_effect_step(exp.name, static_cast<double>(exp.min_val) - 1.0));
        CHECK(!Recipe::valid_effect_step(exp.name, static_cast<double>(exp.max_val) + 1.0));
        CHECK(!Recipe::valid_effect_step(exp.name, std::numeric_limits<double>::quiet_NaN()));
        CHECK(!Recipe::valid_effect_step(exp.name, std::numeric_limits<double>::infinity()));
        CHECK(!Recipe::valid_effect_step(exp.name, -std::numeric_limits<double>::infinity()));

        const auto step = Recipe::make_step(exp.name, exp.min_val);
        CHECK(step.has_value() && step->effect == spec->id && step->value == exp.min_val);
    }

    // Non-restorative effects are excluded from recipes until InteractPlanner/InteractRuns is ported.
    for (const std::string_view disallowed :
         {"injure", "poison", "burning", "shock", "frost", "kill", "push", "rotate", "move",
          "observe", "calm", "fear", "frenzy", "disarm", "unequip", "add_rads", "restore_ap",
          "paralysis", "knockdown", "stagger", "revive"}) {
        CHECK(Recipe::find_effect(disallowed) == nullptr);
        CHECK(!Recipe::valid_effect_step(disallowed, 1.0));
        CHECK(!Recipe::make_step(disallowed, 1.0).has_value());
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
    FakeCreatorOwner owner;
    CHECK(!creator.active() && !creator.spawning());

    // Non-spawn request does not mark spawning().
    creator.start(owner, Codec::CreatorAction{1, "list", "{}"}, wheel);
    CHECK(creator.active() && !creator.spawning());
    owner.callback(200, R"({"profiles":[]})");
    std::vector<std::string> replies;
    creator.poll(codec, replies);
    CHECK(replies.size() == 1 && !creator.active() && !creator.spawning());

    // Spawn request grants a one-use CharacterPlacement ticket and marks spawning() true until completed.
    replies.clear();
    creator.start(owner, Codec::CreatorAction{2, "spawn", R"({"id":7})"}, wheel);
    CHECK(creator.active() && creator.spawning());
    CHECK(!owner.last_ticket.empty());
    using Book = synth::CharacterPlacement;
    auto& book = Book::get();
    const auto deadline = Book::Clock::now() + MenuCreator::LONG_WAIT;
    CHECK(book.acquire(owner.last_ticket, deadline) == Book::Admission::accepted);
    CHECK(book.acquire(owner.last_ticket, deadline) == Book::Admission::invalid);
    book.grant("simultaneous");
    CHECK(book.acquire("simultaneous", deadline) == Book::Admission::busy);

    // Once the server finishes (after Papyrus placement + finish()), spawning() drops immediately.
    owner.callback(200, R"({"confirmed":true,"actor":"0xFF001234"})");
    CHECK(!creator.spawning());
    CHECK(!book.owns(owner.last_ticket));
    creator.poll(codec, replies);
    CHECK(replies.size() == 1 && !creator.active());
    const auto parsed = synth::json::parse(replies[0]);
    CHECK(parsed.find("type")->as_string() == "creatorReply");
    CHECK(parsed.find("request")->as_uint64() == 2);
    CHECK(parsed.find("status")->as_uint64() == 200);
    CHECK(parsed.find("body")->find("confirmed")->as_bool() == true);

    // Rejected spawn never holds spawning() open and answers immediately with status 0.
    replies.clear();
    owner.accept = false;
    creator.start(owner, Codec::CreatorAction{3, "spawn", R"({"id":8})"}, wheel);
    CHECK(book.acquire(owner.last_ticket, deadline) == Book::Admission::invalid);
    CHECK(creator.active() && !creator.spawning());
    creator.poll(codec, replies);
    CHECK(replies.size() == 1 && !creator.active());
    CHECK(synth::json::parse(replies[0]).find("status")->as_uint64() == 0);

    // Closing / back() clears spawning() cleanly.
    owner.accept = true;
    creator.start(owner, Codec::CreatorAction{4, "spawn", R"({"id":9})"}, wheel);
    CHECK(creator.spawning());
    creator.back();
    CHECK(!creator.active() && !creator.spawning());
    CHECK(book.acquire(owner.last_ticket, deadline) == Book::Admission::invalid);

    // Revocation also stops a queued script. An issued PlaceAtMe keeps its late receipt for retry.
    book.grant("before");
    CHECK(book.acquire("before", deadline) == Book::Admission::accepted);
    const auto before = book.begin("key");
    book.cancelPending();
    CHECK(before && !book.claimPlacement(*before));
    book.grant("after");
    CHECK(book.acquire("after", deadline) == Book::Admission::accepted);
    const auto after = book.begin("key");
    CHECK(after && book.claimPlacement(*after));
    book.cancelPending();
    book.grant("retry");
    CHECK(book.acquire("retry", deadline) == Book::Admission::busy);
    book.finished(*after, 0xFF009900);
    CHECK(book.placed("key") == 0xFF009900);
    book.reset();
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

void test_interact_recipe_wire_three_restore_effects() {
    using synth::json::Value;
    using synth::runtime::RuntimeActionName;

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

    const auto make_recipe_args = [](std::string_view effect, double value) {
        return Value{Value::Object{
            {"recipe", std::string{"synth:test"}},
            {"revision", std::uint64_t{1}},
            {"steps", Value::Array{Value{Value::Object{
                {"effect", std::string{effect}},
                {"value", value},
                {"requires", Value::Array{}},
            }}}},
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

    // Every one of the three Fallout 4 restorative recipe effects parses and prepares cleanly on a calm NPC.
    for (const auto& spec : Recipe::kEffects) {
        const auto args = make_recipe_args(spec.name, 50.0);
        const auto parsed = synth::client::interact_recipe_steps(args);
        CHECK(parsed.has_value() && parsed->size() == 1U);
        CHECK((*parsed)[0].effect == spec.id && (*parsed)[0].value == 50.0F);

        const auto req = synth::client::prepare_npc_action(scene, make_action("0x0001A4D7", args), owner_tok.token(), deadline);
        CHECK(req.name == RuntimeActionName::interact_recipe);
        CHECK(req.recipe_steps.size() == 1U && req.recipe_steps[0].effect == spec.id);

        // Hostile NPCs are always refused for restorative recipes.
        bool threw = false;
        try {
            (void)synth::client::prepare_npc_action(scene, make_action("0x0001A4D8", args), owner_tok.token(), deadline);
        } catch (const std::invalid_argument&) {
            threw = true;
        }
        CHECK(threw);

        // Out-of-bounds values are rejected.
        CHECK(!synth::client::interact_recipe_steps(make_recipe_args(spec.name, 0.0)).has_value());
        CHECK(!synth::client::interact_recipe_steps(make_recipe_args(spec.name, 100.5)).has_value());
    }

    // Non-recipe effects and extra step fields (duration, direction, axis) are rejected on the wire.
    for (const std::string_view disallowed : {"poison", "injure", "kill", "push", "rotate", "move", "observe", "revive"}) {
        CHECK(!synth::client::interact_recipe_steps(make_recipe_args(disallowed, 10.0)).has_value());
    }
    for (const auto& [extra_key, extra_val] : std::array<std::pair<std::string, Value>, 3>{{
             {"duration", Value{std::uint64_t{10}}},
             {"direction", Value{std::string{"away"}}},
             {"axis", Value{std::string{"z"}}},
         }}) {
        Value::Object bad_step{
            {"effect", std::string{"heal"}}, {"value", 25.0}, {"requires", Value::Array{}}, {extra_key, extra_val}
        };
        Value bad_args{Value::Object{
            {"recipe", std::string{"synth:test"}}, {"revision", std::uint64_t{1}},
            {"steps", Value::Array{Value{std::move(bad_step)}}}
        }};
        CHECK(!synth::client::interact_recipe_steps(bad_args).has_value());
    }

    // Duplicate requires indices are rejected.
    {
        Value dup_req_args{Value::Object{
            {"recipe", std::string{"synth:test"}}, {"revision", std::uint64_t{1}},
            {"steps", Value::Array{
                Value{Value::Object{{"effect", std::string{"heal"}}, {"value", 10.0}, {"requires", Value::Array{}}}},
                Value{Value::Object{{"effect", std::string{"cure_rads"}}, {"value", 25.0}, {"requires", Value::Array{Value{std::uint64_t{0}}, Value{std::uint64_t{0}}}}}}
            }}
        }};
        CHECK(!synth::client::interact_recipe_steps(dup_req_args).has_value());
    }

    // Multi-step restore chain (heal -> restore_limbs -> cure_rads) parses cleanly.
    const Value chain_args{Value::Object{
        {"recipe", std::string{"synth:triage"}},
        {"revision", std::uint64_t{65537}},
        {"steps", Value::Array{
            Value{Value::Object{{"effect", std::string{"heal"}}, {"value", 25.0}, {"requires", Value::Array{}}}},
            Value{Value::Object{{"effect", std::string{"restore_limbs"}}, {"value", 30.0}, {"requires", Value::Array{Value{std::uint64_t{0}}}}}},
            Value{Value::Object{{"effect", std::string{"cure_rads"}}, {"value", 50.0}, {"requires", Value::Array{Value{std::uint64_t{0}}, Value{std::uint64_t{1}}}}}},
        }},
    }};
    const auto chain = synth::client::interact_recipe_steps(chain_args);
    CHECK(chain.has_value() && chain->size() == 3U);
    CHECK((*chain)[0].effect == Recipe::EffectId::heal && (*chain)[0].value == 25.0F);
    CHECK((*chain)[1].effect == Recipe::EffectId::restore_limbs && (*chain)[1].needs == std::vector<std::size_t>{0});
    CHECK((*chain)[2].effect == Recipe::EffectId::cure_rads && (*chain)[2].value == 50.0F &&
          (*chain)[2].needs == (std::vector<std::size_t>{0, 1}));
}

void test_character_spawn_rpc_fields_and_marker_validation() {
    using synth::CharacterPlacement;
    using synth::NpcTravel;
    using synth::transport::GameReadStatus;
    using synth::transport::GameRpcReads;
    using synth::transport::RpcRequest;
    using synth::transport::game_rpc_methods;
    using synth::transport::parse_rpc_frame;
    using synth::transport::game_rpc_detail::character_spawn_request;

    const std::string session = "session:flat:7f3a";
    const std::string req_id = "3f2a9c1e-5b7d-4e8f-9a10-2b3c4d5e6f70";

    // 1. Legacy 8-key frame without location/destination remains valid.
    {
        const std::string frame =
            R"({"schema":"synth.rpc.v1","type":"request","id":31,"method":"character.spawn","params":{)"
            R"("playthrough_id":"playthrough-7f3a","session_id":"session:flat:7f3a",)"
            R"("request_id":"3f2a9c1e-5b7d-4e8f-9a10-2b3c4d5e6f70","creation_key":"8d1e2f30-4a5b-4c6d-8e7f-90a1b2c3d4e5",)"
            R"("name":"Mags Kowalski","allow_new":true,)"
            R"("character":{"face":"18B5F7","race":"human","sex":"female","protection":"normal","disposition":"friendly"},)"
            R"("items":[{"id":"0E7475","count":1,"equip":true}]},"deadline_ms":6000})";
        const auto parsed = parse_rpc_frame(frame);
        CHECK(parsed.has_value() && std::holds_alternative<RpcRequest>(*parsed));
        const auto& rpc = std::get<RpcRequest>(*parsed);
        const auto req = character_spawn_request(rpc.params, session);
        CHECK(req.has_value());
        CHECK(!req->location.has_value());
        CHECK(!req->destination.has_value());
    }

    // 2. Full 10-key frame with exact {plugin, baseid} location & destination passes parse_rpc_frame and parser.
    {
        const std::string frame =
            R"({"schema":"synth.rpc.v1","type":"request","id":32,"method":"character.spawn","params":{)"
            R"("playthrough_id":"playthrough-7f3a","session_id":"session:flat:7f3a",)"
            R"("request_id":"3f2a9c1e-5b7d-4e8f-9a10-2b3c4d5e6f70","creation_key":"8d1e2f30-4a5b-4c6d-8e7f-90a1b2c3d4e5",)"
            R"("name":"Mags Kowalski","allow_new":true,)"
            R"("character":{"face":"18B5F7","race":"human","sex":"female","protection":"normal","disposition":"friendly"},)"
            R"("items":[{"id":"0E7475","count":1,"equip":true}],)"
            R"("location":{"plugin":"Fallout4.esm","baseid":"00002CEF"},)"
            R"("destination":{"plugin":"Fallout4.esm","baseid":"0000395C"}},"deadline_ms":6000})";
        const auto parsed = parse_rpc_frame(frame);
        CHECK(parsed.has_value() && std::holds_alternative<RpcRequest>(*parsed));
        const auto& rpc = std::get<RpcRequest>(*parsed);
        const auto req = character_spawn_request(rpc.params, session);
        CHECK(req.has_value());
        CHECK(req->location.has_value() && req->location->isFormRef());
        CHECK(req->location->plugin == "Fallout4.esm" && req->location->localFormId == 0x002CEF);
        CHECK(req->destination.has_value() && req->destination->isFormRef());
        CHECK(req->destination->plugin == "Fallout4.esm" && req->destination->localFormId == 0x00395C);
    }

    // 3. Explicit nulls for location/destination parse cleanly.
    {
        const std::string frame =
            R"({"schema":"synth.rpc.v1","type":"request","id":33,"method":"character.spawn","params":{)"
            R"("playthrough_id":"playthrough-7f3a","session_id":"session:flat:7f3a",)"
            R"("request_id":"3f2a9c1e-5b7d-4e8f-9a10-2b3c4d5e6f70","creation_key":"8d1e2f30-4a5b-4c6d-8e7f-90a1b2c3d4e5",)"
            R"("name":"Mags Kowalski","allow_new":true,)"
            R"("character":{"face":"18B5F7","race":"human","sex":"female","protection":"normal","disposition":"friendly"},)"
            R"("items":[],"location":null,"destination":null},"deadline_ms":6000})";
        const auto parsed = parse_rpc_frame(frame);
        CHECK(parsed.has_value() && std::holds_alternative<RpcRequest>(*parsed));
        const auto req = character_spawn_request(std::get<RpcRequest>(*parsed).params, session);
        CHECK(req.has_value());
        CHECK(!req->location.has_value());
        CHECK(!req->destination.has_value());
    }

    // 4. Invalid location, destination, wire slugs, background, and unknown keys are strictly rejected.
    const std::string base_prefix =
        R"({"playthrough_id":"playthrough-7f3a","session_id":"session:flat:7f3a",)"
        R"("request_id":"3f2a9c1e-5b7d-4e8f-9a10-2b3c4d5e6f70","creation_key":"8d1e2f30-4a5b-4c6d-8e7f-90a1b2c3d4e5",)"
        R"("name":"Mags Kowalski","allow_new":true,)"
        R"("character":{"face":"18B5F7","race":"human","sex":"female","protection":"normal","disposition":"hostile"},"items":[])";
    const std::array<std::string, 11> bad_tails{{
        R"(,"location":{"plugin":"Fallout4.esm","baseid":"00000000"}})",
        R"(,"location":{"plugin":"Fallout4.esm","baseid":"01002CEF"}})",
        R"(,"location":{"plugin":"../bad.esm","baseid":"00002CEF"}})",
        R"(,"location":{"plugin":"Fallout4.esm","baseid":"00002cef"}})",
        R"(,"location":{"plugin":"Fallout4.esm","baseid":"00002CEF","extra":1}})",
        R"(,"location":"sanctuary_hills"})",
        R"(,"destination":{"plugin":"SYNTH.esp","baseid":"00002CEF"}})",
        R"(,"destination":"diamond_city"})",
        R"(,"destination":""})",
        R"(,"background":true})",
        R"(,"extra_key":true})",
    }};
    for (const auto& tail : bad_tails) {
        const auto val = synth::json::parse(base_prefix + tail);
        CHECK(!character_spawn_request(val, session).has_value());
    }

    // 5. End-to-end ordered placement: Start Location -> Disposition -> Travel To (awaited real results) + Retry Spawn preserves failure.
    {
        CharacterPlacement::get().reset();
        NpcTravel::get().reset();
        std::vector<std::string> order;
        bool refuse_marker = false;
        std::optional<std::int32_t> travel_code = NpcTravel::SCRIPT_DONE;
        std::optional<bool> disposition_ok = true;

        GameRpcReads reads;
        reads.session_id = session;
        reads.spawn.start = [&](CharacterPlacement::Request req, std::chrono::milliseconds)
            -> std::pair<GameReadStatus, CharacterPlacement::Start> {
            order.push_back("start");
            if (const auto existing = CharacterPlacement::get().placed(req.creationKey); existing != 0) {
                return {GameReadStatus::ok, {existing, {}, {}}};
            }
            if (refuse_marker) return {GameReadStatus::ok, {0, {}, "invalid_params"}};
            auto ticket = CharacterPlacement::get().begin(req.creationKey);
            CHECK(ticket.has_value());
            CharacterPlacement::get().finished(*ticket, 0xFF001234);
            return {GameReadStatus::ok, {0, std::move(*ticket), {}}};
        };
        reads.spawn.finish = [&](CharacterPlacement::Request req, std::uint32_t actor, bool, std::chrono::milliseconds)
            -> std::pair<GameReadStatus, std::optional<CharacterPlacement::Receipt>> {
            order.push_back("finish");
            if (const auto done = CharacterPlacement::get().claimCompletion(req.creationKey)) {
                return {GameReadStatus::ok, CharacterPlacement::Receipt{actor, *done, {}, false}};
            }
            CHECK(req.disposition != CharacterPlacement::Disposition::NEUTRAL);
            order.push_back("disposition");
            auto step = CharacterPlacement::get().beginStep();
            CHECK(step.has_value());
            if (disposition_ok) CharacterPlacement::get().finishStep(*step, *disposition_ok);
            return {GameReadStatus::ok, CharacterPlacement::Receipt{actor, true, *step, req.destination.has_value()}};
        };
        reads.spawn.start_travel = [&](const CharacterPlacement::Request& req, std::uint32_t actor, std::chrono::milliseconds)
            -> std::pair<GameReadStatus, std::optional<std::string>> {
            order.push_back("travel_start");
            CHECK(req.destination.has_value());
            if (req.disposition == CharacterPlacement::Disposition::HOSTILE) return {GameReadStatus::ok, std::nullopt};
            auto ticket = NpcTravel::get().begin(actor, NpcTravel::Action::PLACE);
            CHECK(ticket.has_value());
            if (travel_code) NpcTravel::get().finished(*ticket, *travel_code, 0);
            return {GameReadStatus::ok, std::move(ticket)};
        };

        const auto table = game_rpc_methods({"0.1.0", "flat", "1.11.240"}, std::move(reads));
        const auto params = synth::json::parse(
            base_prefix +
            R"(,"location":{"plugin":"Fallout4.esm","baseid":"0001F228"},"destination":{"plugin":"Fallout4.esm","baseid":"00002CEF"}})");

        // 5a. Marker missing -> refused before placing anything.
        refuse_marker = true;
        CharacterPlacement::get().grant(req_id);
        const auto refused = table.handle("character.spawn", params);
        CHECK(!refused.ok && refused.error == "invalid_params");
        CHECK(order == (std::vector<std::string>{"start"}));

        // 5b. Hostile starts combat. Travel refuses before dispatch and the RPC reports a partial placement.
        refuse_marker = false;
        travel_code = NpcTravel::SCRIPT_BLOCKED;
        disposition_ok = true;
        order.clear();
        CharacterPlacement::get().grant(req_id);
        const auto partial = table.handle("character.spawn", params);
        CHECK(partial.ok);
        CHECK(partial.result.find("rid")->as_string() == "0xFF001234");
        CHECK(partial.result.find("complete")->as_bool() == false);
        CHECK(partial.result.find("repeated")->as_bool() == false);
        CHECK(order == (std::vector<std::string>{"start", "finish", "disposition", "travel_start"}));

        // 5c. Retry Spawn MUST preserve the first real complete=false (never hide failure as complete=true).
        order.clear();
        CharacterPlacement::get().grant(req_id);
        const auto retried = table.handle("character.spawn", params);
        CHECK(retried.ok);
        CHECK(retried.result.find("rid")->as_string() == "0xFF001234");
        CHECK(retried.result.find("complete")->as_bool() == false);
        CHECK(retried.result.find("repeated")->as_bool() == true);
        CHECK(order == (std::vector<std::string>{"start", "finish"}));

        auto friendly_json = synth::json::write(params);
        friendly_json.replace(friendly_json.find("hostile"), 7, "friendly");
        const auto friendly = synth::json::parse(friendly_json);
        for (const bool answered : {false, true}) {
            CharacterPlacement::get().reset();
            disposition_ok = answered ? std::optional<bool>{true} : std::nullopt;
            order.clear();
            CharacterPlacement::get().grant(req_id);
            const auto failed = table.handle("character.spawn", friendly, std::chrono::milliseconds{100});
            CHECK(failed.ok && !failed.result.find("complete")->as_bool());
            CHECK(order.back() == (answered ? "travel_start" : "disposition"));
        }

        // 5d. Friendly + Start Location + Travel To succeeds and stays successful on retry.
        CharacterPlacement::get().reset();
        NpcTravel::get().reset();
        travel_code = NpcTravel::SCRIPT_DONE;
        disposition_ok = true;
        order.clear();
        CharacterPlacement::get().grant(req_id);
        const auto full = table.handle("character.spawn", friendly);
        CHECK(full.ok);
        CHECK(full.result.find("complete")->as_bool() == true);
        CHECK(full.result.find("repeated")->as_bool() == false);
        CHECK(order == (std::vector<std::string>{"start", "finish", "disposition", "travel_start"}));

        order.clear();
        CharacterPlacement::get().grant(req_id);
        const auto full_retry = table.handle("character.spawn", friendly);
        CHECK(full_retry.ok);
        CHECK(full_retry.result.find("complete")->as_bool() == true);
        CHECK(full_retry.result.find("repeated")->as_bool() == true);
        CHECK(order == (std::vector<std::string>{"start", "finish"}));

        // 5e. Disposition step failure -> complete=false and preserved on retry.
        CharacterPlacement::get().reset();
        NpcTravel::get().reset();
        travel_code = NpcTravel::SCRIPT_DONE;
        disposition_ok = false;
        CharacterPlacement::get().grant(req_id);
        const auto disp_fail = table.handle("character.spawn", friendly);
        CHECK(disp_fail.ok && disp_fail.result.find("complete")->as_bool() == false);
        CharacterPlacement::get().grant(req_id);
        const auto disp_retry = table.handle("character.spawn", friendly);
        CHECK(disp_retry.ok && disp_retry.result.find("complete")->as_bool() == false &&
              disp_retry.result.find("repeated")->as_bool() == true);

        // An unanswered travel ticket cannot turn into success on retry.
        CharacterPlacement::get().reset();
        NpcTravel::get().reset();
        travel_code.reset();
        disposition_ok = true;
        order.clear();
        CharacterPlacement::get().grant(req_id);
        const auto expired = table.handle("character.spawn", friendly, std::chrono::milliseconds{100});
        CHECK(expired.ok && !expired.result.find("complete")->as_bool());
        CHECK(order == (std::vector<std::string>{"start", "finish", "disposition", "travel_start"}));
        CharacterPlacement::get().grant(req_id);
        const auto after_timeout = table.handle("character.spawn", friendly);
        CHECK(after_timeout.ok && !after_timeout.result.find("complete")->as_bool() && after_timeout.result.find("repeated")->as_bool());

        CharacterPlacement::get().reset();
        NpcTravel::get().reset();
    }
}

}  // namespace

int main() {
    test_interact_no_hardcoded_defaults_and_chim4_parity();
    test_fallout4_interact_effect_registry();
    test_map_tiles_utilities_bridge();
    test_menu_creator_spawn_and_timeouts();
    test_interact_large_inventory_serialization();
    test_interact_recipe_wire_three_restore_effects();
    test_character_spawn_rpc_fields_and_marker_validation();
    std::cout << "interact-creator tests passed (" << assertions << " assertions)\n";
    return 0;
}
