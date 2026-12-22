#pragma once
// Player-confirmed actions (action.player_confirm): binding, the confirm state machine, the one-box prompt and the
// receipts every outcome sends. Reuses the confirmed-sale scene (trade_cases.hpp): the Sole Survivor and Preston Garvey.
#include "actions/player_confirm.hpp"
#include "protocol/v1_codec.hpp"
#include "trade_cases.hpp"

#include <atomic>
#include <chrono>
#include <future>
#include <optional>
#include <stdexcept>
#include <string>
#include <thread>
#include <vector>

namespace synth::tests {

namespace confirm_detail {
namespace confirm = actions::confirm;
using trade_detail::Scene;

inline const protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save-a", "Sole Survivor"};
inline const protocol_native::Identity preston{"0x0001A4D7", "Fallout4.esm", "save-a", "Preston Garvey"};

inline protocol_native::Action action(const char* name, const char* arguments, std::optional<protocol_native::Identity> target = std::nullopt,
                                      const char* summary = "Sole Survivor receives 100 caps.") {
    protocol_native::Action value{"action:confirm", "idem:confirm", name, std::string{"action."} + name, player, std::move(target),
                                  json::parse(arguments), 60000, {}};
    value.confirmation = protocol_native::ActionConfirmation{"player_confirm", summary};
    return value;
}

// Fake seams: the scene answers captures, `answer` answers the box, and every game-thread run is recorded.
struct Io final {
    Scene& scene;
    confirm::Answer answer{confirm::Answer::yes};
    std::function<void()> before_answer;   // the world changes while the box is open
    std::optional<runtime::RuntimeActionResult> result{runtime::RuntimeActionResult{runtime::RuntimeActionStatus::succeeded, "ok"}};
    std::vector<runtime::RuntimeActionRequest> runs;
    int asked{};

    confirm::Io bind() {
        confirm::Io io;
        io.ask = [this](const confirm::Binding&) { ++asked; if (before_answer) before_answer(); return answer; };
        io.capture = [this] { return scene.snapshot(); };
        io.execute = [this](const runtime::RuntimeActionRequest& request) { runs.push_back(request); return result; };
        return io;
    }
};

inline confirm::Outcome expect_outcome(const char* status, const char* outcome, const char* reason) {
    return {status, reason[0] ? reason : outcome, {outcome, reason}};
}
}  // namespace confirm_detail

inline int player_confirm_checks() {
    using namespace confirm_detail;
    int checks{};
    const auto check = [&](bool value, const char* reason) { ++checks; if (!value) throw std::runtime_error(reason); };
    core::CancellationSource session{core::RuntimeGeneration::initial()};
    const auto token = session.token();
    const auto later = std::chrono::steady_clock::now() + std::chrono::seconds{30};
    const auto refused_bind = [&](const Scene& scene, const protocol_native::Action& value, const char* why) {
        bool threw{};
        try { (void)confirm::bind(*scene.snapshot(), value); } catch (const std::invalid_argument&) { threw = true; }
        check(threw, why);
    };

    // Binding: the player is the actor, the target (when named) is the subject, and the scene is kept.
    {
        Scene scene;
        const auto caps = confirm::bind(*scene.snapshot(), action("spawn_caps", R"({"amount":100,"target_name":"Sole Survivor"})"));
        check(caps.subject.form_id == 0x14 && caps.amount == 100 && caps.summary == "Sole Survivor receives 100 caps.", "spawn_caps lost its binding");
        check(caps.cell == "Sanctuary" && caps.scene && caps.generation == scene.generation, "spawn_caps lost its scene");
        const auto kill = confirm::bind(*scene.snapshot(), action("kill_target", R"({"target_name":"Preston Garvey"})", preston, "Preston Garvey is killed."));
        check(kill.subject.form_id == 0x1A4D7 && kill.player.form_id == 0x14, "kill_target lost its target");
        const auto item = confirm::bind(*scene.snapshot(), action("spawn_item", R"({"item":"Nuka-Cola","item_form_id":"0x00022F75","amount":2})"));
        check(item.form == 0x22F75 && item.amount == 2, "spawn_item lost its form or count");
        const auto move = confirm::bind(*scene.snapshot(), action("teleport_actor", R"({"location":"Diamond City","location_form_id":"0x0001F228"})"));
        check(move.form == 0x1F228 && move.subject.form_id == 0x14, "teleport_actor lost its destination");
        const auto director = confirm::bind(*scene.snapshot(), action("director_command", R"({"instruction":"A storm rolls in."})"));
        check(!confirm::request_for(director, token, later), "director_command must run nothing in the game");
        const auto request = confirm::request_for(kill, token, later);
        check(request && request->name == runtime::RuntimeActionName::kill_target && request->actor.form_id == 0x1A4D7 &&
              request->action_id == "action:confirm", "kill_target request lost its target");

        refused_bind(scene, action("spawn_caps", R"({})"), "spawn_caps without an amount");
        refused_bind(scene, action("spawn_caps", R"({"amount":1000001})"), "spawn_caps over the limit");
        refused_bind(scene, action("spawn_item", R"({"item":"Nuka-Cola"})"), "spawn_item without a form");
        refused_bind(scene, action("spawn_item", R"({"item":"Nuka-Cola","item_form_id":"0x00022F75","amount":101})"), "spawn_item over 100");
        refused_bind(scene, action("teleport_actor", R"({"location":"Diamond City"})"), "teleport_actor without a destination form");
        refused_bind(scene, action("kill_target", R"({})"), "kill_target without a target");
        auto npc_actor = action("spawn_caps", R"({"amount":1})"); npc_actor.actor = preston;
        refused_bind(scene, npc_actor, "an NPC actor was accepted");
        auto unconfirmed = action("spawn_caps", R"({"amount":1})"); unconfirmed.confirmation.reset();
        refused_bind(scene, unconfirmed, "an action without a box was accepted");
        auto barter = action("barter", R"({})");
        refused_bind(scene, barter, "a non-confirm action was accepted");
        Scene absent; absent.npc_present = false;
        refused_bind(absent, action("kill_target", R"({})", preston), "an absent target was bound");
        Scene vr; vr.lane = core::RuntimeVariant::vr;
        check(confirm::bind(*vr.snapshot(), action("spawn_caps", R"({"amount":1})")).name == "spawn_caps", "VR refused a confirm action");
    }

    // Yes runs the action once, on the bound subject, and is the only applied outcome.
    {
        Scene scene;
        Io io{scene};
        const auto bound = confirm::bind(*scene.snapshot(), action("spawn_caps", R"({"amount":100})"));
        const auto done = confirm::run(bound, io.bind(), token, later);
        check(done && done->status == "succeeded" && done->receipt == protocol_native::ActionReceipt{"applied", "command_run"}, "Yes was not applied");
        check(io.asked == 1 && io.runs.size() == 1 && io.runs[0].name == runtime::RuntimeActionName::spawn_caps && io.runs[0].amount == 100 &&
              io.runs[0].actor.form_id == 0x14, "Yes did not run exactly the bound action");
    }
    // DirectorCommand: Yes is applied with nothing run in the game.
    {
        Scene scene;
        Io io{scene};
        const auto bound = confirm::bind(*scene.snapshot(), action("director_command", R"({"instruction":"A storm rolls in."})"));
        const auto done = confirm::run(bound, io.bind(), token, later);
        check(done && *done == expect_outcome("succeeded", "applied", "command_run") && io.runs.empty(), "director_command ran in the game");
    }
    // Cancel (and a closed box, which the window answers as Cancel) runs nothing.
    {
        Scene scene;
        Io io{scene};
        io.answer = confirm::Answer::cancel;
        const auto bound = confirm::bind(*scene.snapshot(), action("kill_target", R"({})", preston));
        const auto done = confirm::run(bound, io.bind(), token, later);
        check(done && *done == expect_outcome("cancelled", "cancelled", "player_cancel") && io.runs.empty(), "Cancel ran or lost its reason");
    }
    // Every other answer maps to its closed reason and runs nothing.
    {
        const std::vector<std::pair<confirm::Answer, confirm::Outcome>> table{
            {confirm::Answer::new_line, expect_outcome("cancelled", "cancelled", "new_line")},
            {confirm::Answer::push_to_talk, expect_outcome("cancelled", "cancelled", "push_to_talk")},
            {confirm::Answer::interrupted, expect_outcome("cancelled", "cancelled", "interrupted")},
            {confirm::Answer::replaced, expect_outcome("cancelled", "cancelled", "replaced")},
            {confirm::Answer::expired, expect_outcome("timed_out", "expired", "expired")},
            {confirm::Answer::unavailable, expect_outcome("unavailable", "refused", "confirm_unavailable")},
        };
        for (const auto& [answer, expected] : table) {
            Scene scene;
            Io io{scene};
            io.answer = answer;
            const auto bound = confirm::bind(*scene.snapshot(), action("spawn_caps", R"({"amount":5})"));
            const auto done = confirm::run(bound, io.bind(), token, later);
            check(done && *done == expected && io.runs.empty(), "an unanswered box ran or lost its reason");
        }
        Scene scene;
        Io io{scene};
        io.answer = confirm::Answer::withdrawn;
        const auto bound = confirm::bind(*scene.snapshot(), action("spawn_caps", R"({"amount":5})"));
        check(!confirm::run(bound, io.bind(), token, later) && io.runs.empty(), "a retired session answered or ran");
    }
    // A changed scene or actor before the box: dropped with no box. After Yes: nothing runs.
    {
        Scene scene;
        Io io{scene};
        const auto bound = confirm::bind(*scene.snapshot(), action("kill_target", R"({})", preston));
        scene.cell = 0x2000;
        auto done = confirm::run(bound, io.bind(), token, later);
        check(done && *done == expect_outcome("rejected", "refused", "binding_mismatch") && io.asked == 0, "a moved scene still asked");
        scene.cell = 0x1000;
        scene.npc_alive = false;
        done = confirm::run(bound, io.bind(), token, later);
        check(done && done->receipt.reason == "binding_mismatch" && io.asked == 0, "a dead target still asked");
        scene.npc_alive = true;
        io.before_answer = [&] { scene.npc_present = false; };
        done = confirm::run(bound, io.bind(), token, later);
        check(done && done->receipt.reason == "binding_mismatch" && io.asked == 1 && io.runs.empty(), "Yes ran on an actor that left");
    }
    // A generation change (load, new game) is superseded and never asked.
    {
        Scene scene;
        Io io{scene};
        const auto bound = confirm::bind(*scene.snapshot(), action("spawn_caps", R"({"amount":5})"));
        scene.generation = core::RuntimeGeneration::from_value(scene.generation.value() + 1);
        const auto done = confirm::run(bound, io.bind(), token, later);
        check(done && *done == expect_outcome("rejected", "refused", "superseded") && io.asked == 0 && io.runs.empty(), "a new generation asked or ran");
    }
    // The game's report after Yes keeps the closed codes.
    {
        const auto report = [&](std::optional<runtime::RuntimeActionResult> result) {
            Scene scene;
            Io io{scene};
            io.result = std::move(result);
            return *confirm::run(confirm::bind(*scene.snapshot(), action("kill_target", R"({})", preston)), io.bind(), token, later);
        };
        check(report(runtime::RuntimeActionResult{runtime::RuntimeActionStatus::rejected, "essential"}).receipt ==
              protocol_native::ActionReceipt{"refused", "command_refused"}, "a refusal lost its code");
        check(report(runtime::RuntimeActionResult{runtime::RuntimeActionStatus::failed, "x"}).receipt == protocol_native::ActionReceipt{"failed", ""},
              "a failure carried a reason");
        check(report(std::nullopt).receipt == protocol_native::ActionReceipt{"unknown", ""}, "an unobserved run was not unknown");
        check(report(runtime::RuntimeActionResult{runtime::RuntimeActionStatus::timed_out, "late"}).status == "timed_out", "a late run lost its status");
        const auto past = std::chrono::steady_clock::now() - std::chrono::seconds{1};
        Scene scene;
        Io io{scene};
        const auto done = confirm::run(confirm::bind(*scene.snapshot(), action("spawn_caps", R"({"amount":5})")), io.bind(), token, past);
        check(done && done->receipt.outcome == "expired" && io.runs.empty(), "an expired Yes ran");
    }

    // The prompt: one box; answers by token; interruption, replacement, timeout and retirement.
    {
        confirm::Prompt prompt;
        std::atomic_bool terminal{};
        check(prompt.ask("x", token, terminal) == confirm::Answer::unavailable, "a prompt without a presenter asked");
        prompt.set_installed(true);
        const auto wait_open = [&] {
            for (int i = 0; i < 400 && !prompt.view(); ++i) std::this_thread::sleep_for(std::chrono::milliseconds{5});
            return prompt.view();
        };
        auto first = std::async(std::launch::async, [&] { return prompt.ask("first", token, terminal); });
        const auto shown = wait_open();
        check(shown && shown->body == "first", "the box did not show its summary");
        check(!prompt.answer(shown->token + 1, true), "a stale token answered");
        check(prompt.answer(shown->token, false) && !prompt.answer(shown->token, true), "an answer was taken twice");
        check(first.get() == confirm::Answer::cancel && !prompt.is_open(), "Cancel did not close the box");

        auto yes = std::async(std::launch::async, [&] { return prompt.ask("yes", token, terminal); });
        check(prompt.answer(wait_open()->token, true) && yes.get() == confirm::Answer::yes, "Yes was lost");

        for (const auto reason : {confirm::Interrupt::new_line, confirm::Interrupt::push_to_talk, confirm::Interrupt::interrupted}) {
            auto open = std::async(std::launch::async, [&] { return prompt.ask("speech", token, terminal); });
            (void)wait_open();
            prompt.interrupt(reason);
            check(open.get() == confirm::answer_for(reason), "an interruption lost its reason");
        }

        auto older = std::async(std::launch::async, [&] { return prompt.ask("older", token, terminal); });
        const auto first_box = wait_open();
        auto newer = std::async(std::launch::async, [&] { return prompt.ask("newer", token, terminal); });
        check(older.get() == confirm::Answer::replaced, "a newer box did not replace the older");
        const auto second_box = wait_open();
        check(second_box && second_box->body == "newer" && second_box->token != first_box->token, "the replacement is not on screen");
        check(!prompt.answer(first_box->token, true), "the replaced box still took a Yes");
        check(prompt.answer(second_box->token, true) && newer.get() == confirm::Answer::yes, "the replacement lost its answer");

        check(prompt.ask("late", token, terminal, std::chrono::milliseconds{30}) == confirm::Answer::expired && !prompt.is_open(),
              "the box did not expire");
        core::CancellationSource retiring{core::RuntimeGeneration::initial()};
        auto retire = std::async(std::launch::async, [&] { return prompt.ask("retire", retiring.token(), terminal); });
        (void)wait_open();
        retiring.cancel();
        check(retire.get() == confirm::Answer::withdrawn, "a retired session's box was not withdrawn");
        auto halted = std::async(std::launch::async, [&] { return prompt.ask("halt", token, terminal); });
        (void)wait_open();
        terminal.store(true);
        check(halted.get() == confirm::Answer::withdrawn, "a halted session's box was not withdrawn");
    }

    // Every outcome is an encodable confirm result; the encoder refuses contradictions and receipts on v1.
    {
        const std::vector<std::string> capabilities{"dialogue.turn_ownership", "action.player_confirm", "action.spawn_caps"};
        const auto encode = [&](const confirm::Outcome& outcome, bool confirm_result = true, std::string variant = "flat") {
            protocol_native::ActionResultEvent event{"session", "req", "turn", std::move(variant), "0.1.0", "1.11.240", 2, capabilities,
                                                     "action:confirm", "idem:confirm", outcome.status, outcome.detail, 2, 7};
            event.receipt = outcome.receipt;
            event.confirm = confirm_result;
            return protocol_native::encode_action_result(event);
        };
        const auto refuses = [&](auto&& call) { try { (void)call(); } catch (const std::invalid_argument&) { return true; } return false; };
        for (const auto answer : {confirm::Answer::cancel, confirm::Answer::new_line, confirm::Answer::push_to_talk, confirm::Answer::interrupted,
                                  confirm::Answer::replaced, confirm::Answer::expired, confirm::Answer::unavailable})
            check(!refuses([&] { return encode(*confirm::outcome_for(answer)); }), "an answer's receipt did not encode");
        check(!refuses([&] { return encode(confirm::applied()); }), "applied did not encode");
        check(!refuses([&] { return encode(confirm::refused("binding_mismatch")); }), "binding_mismatch did not encode");
        check(refuses([&] { return encode({"succeeded", "x", {"cancelled", "player_cancel"}}); }), "succeeded without applied encoded");
        check(refuses([&] { return encode({"failed", "x", {"applied", "command_run"}}); }), "applied without succeeded encoded");
        check(refuses([&] { return encode({"failed", "x", {"failed", "player_cancel"}}); }), "failed with a reason encoded");
        check(refuses([&] { return encode({"cancelled", "x", {"cancelled", "cooldown"}}); }), "a foreign reason encoded");
        check(refuses([&] { return encode(confirm::applied(), true, "vr"); }), "a VR confirm result encoded");
        check(refuses([&] { return encode(confirm::applied(), false); }), "a v1 result carried a receipt");
        protocol_native::ActionResultEvent no_capability{"session", "req", "turn", "flat", "0.1.0", "1.11.240", 2, {"dialogue.turn_ownership"},
                                                         "a", "b", "succeeded", "x", 2, 7};
        no_capability.receipt = protocol_native::ActionReceipt{"applied", "command_run"};
        no_capability.confirm = true;
        check(refuses([&] { return protocol_native::encode_action_result(no_capability); }), "an unnegotiated confirm result encoded");
    }
    return checks;
}

}  // namespace synth::tests
