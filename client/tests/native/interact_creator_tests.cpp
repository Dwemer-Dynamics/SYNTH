#include "client/menu_bridge_codec.hpp"
#include "client/menu_creator.hpp"
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "features/npcs/CharacterPlacement.h"
#include "protocol/json.hpp"

#include <array>
#include <chrono>
#include <functional>
#include <iostream>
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

void test_interact_actions_and_state() {
    const auto gen = RuntimeGeneration::from_value(42);
    synth::core::CancellationSource owner{gen};
    const auto scene = make_scene(gen);
    const std::array<Codec::Row, 1> rows{{{0x1A4D7, "Preston", "Companion", true, 120}}};

    // Default quick actions respect follow/wait permissions.
    const auto all_actions = Codec::default_interact_actions(true, true);
    CHECK(all_actions.size() == 6);
    CHECK(all_actions[0].id == "examine");
    CHECK(all_actions[1].id == "greet");
    CHECK(all_actions[2].id == "check_health");
    CHECK(all_actions[3].id == "offer_help");
    CHECK(all_actions[4].id == "follow_me");
    CHECK(all_actions[5].id == "wait_here");
    for (const auto& act : all_actions) {
        CHECK(!act.label.empty());
        CHECK(!act.description.empty());
        CHECK(Codec::valid_interact_action(act.id));
    }
    CHECK(!Codec::valid_interact_action("unknown_action"));
    CHECK(!Codec::interact_action_prompt("examine").empty());
    CHECK(!Codec::interact_action_prompt("greet").empty());
    CHECK(!Codec::interact_action_prompt("check_health").empty());
    CHECK(!Codec::interact_action_prompt("offer_help").empty());
    CHECK(Codec::interact_action_prompt("follow_me").empty());
    CHECK(Codec::interact_action_prompt("wait_here").empty());

    const auto no_follow = Codec::default_interact_actions(false, true);
    CHECK(no_follow.size() == 5);
    for (const auto& act : no_follow) CHECK(act.id != "follow_me");

    // interactState("choose") serializes transfer rows, describe-only rows, and quick actions.
    Codec codec;
    CHECK(codec.ready(kReadyMsg, "n1"));
    Codec::Permissions perms{};
    perms.chat = true;
    perms.wait_here = true;
    perms.follow_player = false;
    CHECK(!codec.open(scene, owner.token(), "tok-ic", rows, perms, true).empty());
    const auto opening = codec.opening().serial;

    const auto avail_raw = codec.interactState("available");
    const auto avail = synth::json::parse(avail_raw);
    CHECK(avail.find("type")->as_string() == "interactState");
    CHECK(avail.find("state")->as_string() == "available");
    CHECK(avail.find("actions") == nullptr);

    synth::core::MenuBridge::InteractRows transfer_rows{
        InventoryItemSnapshot{0x00023736, "Fallout4.esm", "Stimpak", 3, 48, 0.1, 0x30, false}
    };
    synth::core::MenuBridge::InteractRows extra_rows{
        InventoryItemSnapshot{0x0001F66A, "Fallout4.esm", "Desk Fan", 1, 12, 3.0, 0x23, false}
    };
    const auto choose_raw = codec.interactState("choose", transfer_rows, 0, extra_rows, no_follow);
    const auto choose = synth::json::parse(choose_raw);
    CHECK(choose.find("state")->as_string() == "choose");
    const auto& items = choose.find("items")->as_array();
    CHECK(items.size() == 2);
    CHECK(items[0].find("name")->as_string() == "Stimpak");
    CHECK(items[0].find("transfer")->as_bool() == true);
    CHECK(items[1].find("name")->as_string() == "Desk Fan");
    CHECK(items[1].find("transfer")->as_bool() == false);
    const auto& actions_arr = choose.find("actions")->as_array();
    CHECK(actions_arr.size() == 5);
    CHECK(actions_arr[0].find("id")->as_string() == "examine");
    CHECK(actions_arr[0].find("label")->as_string() == "Examine closely");
    CHECK(!actions_arr[0].find("description")->as_string().empty());

    // selectInteractAction validates 8-key envelope, action allowlist, permissions, and monotonic request IDs.
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 1, R"(,"id":"bogus")")).has_value());
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 1, R"(,"id":"follow_me")")).has_value());
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 1, R"(,"id":"examine","extra":1)")).has_value());
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 1, R"(,"id":"examine")", "wrong-tok")).has_value());

    const auto act1 = codec.selectInteractAction(make_cmd("interactAction", opening, 1, R"(,"id":"examine")"));
    CHECK(act1.has_value() && act1->request == 1 && act1->id == "examine");
    // Replayed request ID is rejected.
    CHECK(!codec.selectInteractAction(make_cmd("interactAction", opening, 1, R"(,"id":"greet")")).has_value());
    const auto act2 = codec.selectInteractAction(make_cmd("interactAction", opening, 2, R"(,"id":"wait_here")"));
    CHECK(act2.has_value() && act2->request == 2 && act2->id == "wait_here");

    // selectDescribe accepts row 0 ("No Item") and item rows.
    const auto desc = codec.selectDescribe(
        make_cmd("describe", opening, 3, R"(,"row":0,"amount":1,"text":"Waves hello")"));
    CHECK(desc.has_value() && desc->request == 3 && desc->row == 0 && desc->amount == 1 && desc->text == "Waves hello");
    // Missing row field must be rejected (never coerced to 0).
    CHECK(!codec.selectDescribe(make_cmd("describe", opening, 4, R"(,"amount":1,"text":"No row")")).has_value());

    // codec.command() routes follow_me / wait_here to HostAction (closing menu) and descriptive actions keep-open.
    {
        Codec c2;
        CHECK(c2.ready(kReadyMsg, "n1"));
        Codec::Permissions p2{};
        p2.chat = true;
        p2.wait_here = true;
        p2.follow_player = true;
        CHECK(!c2.open(scene, owner.token(), "tok-ic", rows, p2, true).empty());
        const auto op = c2.opening().serial;

        const auto desc_ev = c2.command(scene, make_cmd("interactAction", op, 1, R"(,"id":"offer_help")"));
        CHECK(!desc_ev.closed && desc_ev.host == Host::none);
        CHECK(desc_ev.interact_action.has_value() && desc_ev.interact_action->id == "offer_help");

        const auto follow_ev = c2.command(scene, make_cmd("interactAction", op, 2, R"(,"id":"follow_me")"));
        CHECK(follow_ev.closed && follow_ev.host == Host::follow_player);
    }
    {
        Codec c3;
        CHECK(c3.ready(kReadyMsg, "n1"));
        Codec::Permissions p3{};
        p3.chat = true;
        p3.wait_here = true;
        CHECK(!c3.open(scene, owner.token(), "tok-ic", rows, p3, true).empty());
        const auto op = c3.opening().serial;
        const auto wait_ev = c3.command(scene, make_cmd("interactAction", op, 1, R"(,"id":"wait_here")"));
        CHECK(wait_ev.closed && wait_ev.host == Host::wait_here);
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
    extras.reserve(300);
    for (std::uint32_t i = 0; i < 300; ++i) {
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
    const auto raw = codec.interactState("choose", {}, 0, extras, actions);
    CHECK(!raw.empty());
    const auto parsed = synth::json::parse(raw, {262144, 8, 32768, 512, 512});
    CHECK(parsed.find("state")->as_string() == "choose");
    CHECK(parsed.find("items")->as_array().size() == 300U);
    CHECK(parsed.find("actions")->as_array().size() == actions.size());
}

}  // namespace

int main() {
    test_interact_actions_and_state();
    test_map_tiles_utilities_bridge();
    test_menu_creator_spawn_and_timeouts();
    test_interact_large_inventory_serialization();
    std::cout << "interact-creator tests passed (" << assertions << " assertions)\n";
    return 0;
}
